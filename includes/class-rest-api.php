<?php
/**
 * Endpoints REST de Gestión – Conector (/wp-json/gestion/v1).
 *
 * @package Gestion_Conector
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registra y atiende los endpoints del conector.
 */
class Gestion_Conector_Rest_Api {

	public const NAMESPACE        = 'gestion/v1';
	public const META_ID_VENTA    = '_gestion_id_venta';
	private const METODOS_VALIDOS = [ 'efectivo', 'tarjeta' ];
	private const LOCK_VENTAS     = 'gestion_ventas';
	private const LOCK_TIMEOUT    = 5;

	private Gestion_Conector_Ajustes $ajustes;

	/**
	 * Constructor.
	 *
	 * @param Gestion_Conector_Ajustes $ajustes Instancia de ajustes del plugin.
	 */
	public function __construct( Gestion_Conector_Ajustes $ajustes ) {
		$this->ajustes = $ajustes;
	}

	/**
	 * Registra el hook de la API REST.
	 */
	public function registrar(): void {
		add_action( 'rest_api_init', [ $this, 'registrar_rutas' ] );
	}

	/**
	 * Declara las rutas REST bajo gestion/v1.
	 */
	public function registrar_rutas(): void {
		register_rest_route(
			self::NAMESPACE,
			'/manifest',
			[
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => [ $this, 'obtener_manifiesto' ],
				'permission_callback' => [ $this, 'verificar_permisos' ],
			]
		);

		register_rest_route(
			self::NAMESPACE,
			'/ventas',
			[
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => [ $this, 'registrar_venta' ],
				'permission_callback' => [ $this, 'verificar_permisos' ],
			]
		);
	}

	/**
	 * Verifica autenticación y capacidad manage_woocommerce.
	 *
	 * @return true|WP_Error
	 */
	public function verificar_permisos(): bool|WP_Error {
		if ( ! is_user_logged_in() ) {
			return new WP_Error(
				'gestion_no_autenticado',
				'Se requiere autenticación.',
				[ 'status' => 401 ]
			);
		}

		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return new WP_Error(
				'gestion_sin_permisos',
				'No tienes permisos para acceder a este recurso.',
				[ 'status' => 403 ]
			);
		}

		return true;
	}

	/**
	 * GET /wp-json/gestion/v1/manifest
	 *
	 * @return WP_REST_Response
	 */
	public function obtener_manifiesto(): WP_REST_Response {
		$configuracion = $this->ajustes->obtener_configuracion();

		$atributos_por_clave = [];
		foreach ( wc_get_attribute_taxonomies() as $atributo ) {
			$clave                         = wc_attribute_taxonomy_name( $atributo->attribute_name );
			$atributos_por_clave[ $clave ] = $atributo;
		}

		$categorias_salida = [];

		foreach ( $configuracion['categorias'] as $cat_id => $datos_cat ) {
			if ( empty( $datos_cat['habilitada'] ) ) {
				continue;
			}

			$termino = get_term( (int) $cat_id, 'product_cat' );
			if ( ! $termino instanceof WP_Term ) {
				continue;
			}

			$campos         = [];
			$attrs_config   = $datos_cat['atributos'] ?? [];

			if ( is_array( $attrs_config ) ) {
				foreach ( $attrs_config as $clave => $datos_attr ) {
					if ( empty( $datos_attr['activo'] ) || ! isset( $atributos_por_clave[ $clave ] ) ) {
						continue;
					}

					$atributo = $atributos_por_clave[ $clave ];
					$opciones = [];

					$terminos_attr = get_terms(
						[
							'taxonomy'   => $clave,
							'hide_empty' => false,
							'orderby'    => 'name',
							'order'      => 'ASC',
						]
					);

					if ( ! is_wp_error( $terminos_attr ) && is_array( $terminos_attr ) ) {
						foreach ( $terminos_attr as $term_attr ) {
							$opciones[] = [
								'id'     => (int) $term_attr->term_id,
								'nombre' => html_entity_decode( $term_attr->name, ENT_QUOTES, 'UTF-8' ),
							];
						}
					}

					$campos[] = [
						'clave'       => $clave,
						'etiqueta'    => html_entity_decode( $atributo->attribute_label, ENT_QUOTES, 'UTF-8' ),
						'tipo'        => 'seleccion',
						'obligatorio' => ! empty( $datos_attr['obligatorio'] ),
						'opciones'    => $opciones,
					];
				}
			}

			$categorias_salida[] = [
				'id'     => (int) $termino->term_id,
				'nombre' => html_entity_decode( $termino->name, ENT_QUOTES, 'UTF-8' ),
				'padre'  => (int) $termino->parent,
				'campos' => $campos,
			];
		}

		$respuesta = [
			'version'    => 1,
			'tienda'     => [
				'nombre' => html_entity_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES, 'UTF-8' ),
				'moneda' => get_woocommerce_currency(),
			],
			'categorias' => $categorias_salida,
		];

		return new WP_REST_Response( $respuesta, 200 );
	}

	/**
	 * POST /wp-json/gestion/v1/ventas
	 *
	 * @param WP_REST_Request $request Solicitud REST.
	 * @return WP_REST_Response|WP_Error
	 */
	public function registrar_venta( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$datos = $request->get_json_params();
		if ( ! is_array( $datos ) || array_is_list( $datos ) ) {
			return new WP_Error(
				'gestion_payload_invalido',
				'El cuerpo de la solicitud debe ser un objeto JSON válido.',
				[ 'status' => 400 ]
			);
		}

		$id_venta = isset( $datos['id_venta'] ) && is_string( $datos['id_venta'] )
			? trim( sanitize_text_field( $datos['id_venta'] ) )
			: '';

		if ( '' === $id_venta ) {
			return new WP_Error(
				'gestion_id_venta_requerido',
				'El campo id_venta es obligatorio.',
				[ 'status' => 400 ]
			);
		}

		$metodo_pago = isset( $datos['metodo_pago'] ) && is_string( $datos['metodo_pago'] )
			? trim( sanitize_key( $datos['metodo_pago'] ) )
			: '';

		if ( ! in_array( $metodo_pago, self::METODOS_VALIDOS, true ) ) {
			return new WP_Error(
				'gestion_metodo_pago_invalido',
				'El campo metodo_pago debe ser "efectivo" o "tarjeta".',
				[ 'status' => 400 ]
			);
		}

		$items_entrada = $datos['items'] ?? null;
		if ( ! is_array( $items_entrada ) || empty( $items_entrada ) || ! array_is_list( $items_entrada ) ) {
			return new WP_Error(
				'gestion_items_requeridos',
				'Debes enviar al menos un ítem en la venta.',
				[ 'status' => 400 ]
			);
		}

		// Validar formato de ítems y acumular cantidades por producto.
		$cantidades_por_producto = [];
		$items_normalizados      = [];

		foreach ( $items_entrada as $item ) {
			if ( ! is_array( $item ) || array_is_list( $item ) ) {
				return new WP_Error(
					'gestion_item_invalido',
					'Cada ítem debe ser un objeto con product_id y cantidad.',
					[ 'status' => 400 ]
				);
			}

			$product_id = array_key_exists( 'product_id', $item ) ? $this->parsear_entero_positivo( $item['product_id'] ) : null;
			$cantidad   = array_key_exists( 'cantidad', $item ) ? $this->parsear_entero_positivo( $item['cantidad'] ) : null;

			if ( null === $product_id || null === $cantidad ) {
				return new WP_Error(
					'gestion_item_invalido',
					'Cada ítem debe indicar un product_id y una cantidad enteros positivos.',
					[ 'status' => 400 ]
				);
			}

			$cantidades_por_producto[ $product_id ] = ( $cantidades_por_producto[ $product_id ] ?? 0 ) + $cantidad;
			$items_normalizados[]                   = [
				'product_id' => $product_id,
				'cantidad'   => $cantidad,
			];
		}

		global $wpdb;

		// shortcut: serializa todas las ventas con un único bloqueo MySQL; cambiar a bloqueo por id_venta/producto si aumenta la concurrencia en caja.
		$bloqueo_obtenido = $wpdb->get_var(
			$wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', self::LOCK_VENTAS, self::LOCK_TIMEOUT )
		);

		if ( '1' !== (string) $bloqueo_obtenido ) {
			return new WP_Error(
				'gestion_bloqueo_ocupado',
				'Hay otra venta en proceso en este momento. Intenta nuevamente en unos segundos.',
				[ 'status' => 503 ]
			);
		}

		try {
			// Idempotencia: buscar si ya existe un pedido con este id_venta.
			$pedido_existente = $this->buscar_pedido_por_id_venta( $id_venta );
			if ( $pedido_existente instanceof WC_Order ) {
				$product_ids = [];
				foreach ( $pedido_existente->get_items() as $item ) {
					if ( $item instanceof WC_Order_Item_Product ) {
						$pid = $item->get_variation_id() > 0 ? $item->get_variation_id() : $item->get_product_id();
						if ( $pid > 0 ) {
							$product_ids[] = $pid;
						}
					}
				}

				return new WP_REST_Response(
					[
						'pedido_id' => $pedido_existente->get_id(),
						'duplicado' => true,
						'stock'     => $this->obtener_stock_actual( array_values( array_unique( $product_ids ) ) ),
					],
					200
				);
			}

			// Validar existencia, estado, tipo y stock antes de crear el pedido.
			$productos = [];
			foreach ( $cantidades_por_producto as $product_id => $cantidad_total ) {
				wc_delete_product_transients( $product_id );
				$producto = wc_get_product( $product_id );
				if ( ! $producto instanceof WC_Product || 'publish' !== $producto->get_status() ) {
					return new WP_Error(
						'gestion_producto_no_encontrado',
						sprintf( 'El producto %d no existe o no está publicado.', $product_id ),
						[ 'status' => 404 ]
					);
				}

				if ( ! $producto->is_type( [ 'simple', 'variation' ] ) ) {
					return new WP_Error(
						'gestion_producto_no_soportado',
						sprintf( 'El producto %d no se puede vender directamente; usa un producto simple o una variación.', $product_id ),
						[ 'status' => 400 ]
					);
				}

				if ( $producto->is_type( 'variation' ) ) {
					$padre = wc_get_product( $producto->get_parent_id() );
					if ( ! $padre instanceof WC_Product || 'publish' !== $padre->get_status() ) {
						return new WP_Error(
							'gestion_producto_no_encontrado',
							sprintf( 'El producto %d no existe o no está publicado.', $product_id ),
							[ 'status' => 404 ]
						);
					}
				}

				if ( $producto->managing_stock() ) {
					$disponible = (int) $producto->get_stock_quantity();
					if ( $disponible < $cantidad_total ) {
						return new WP_Error(
							'gestion_stock_insuficiente',
							sprintf(
								'Stock insuficiente para el producto %d (disponible: %d, solicitado: %d).',
								$product_id,
								$disponible,
								$cantidad_total
							),
							[ 'status' => 409 ]
						);
					}
				} elseif ( ! $producto->is_in_stock() ) {
					return new WP_Error(
						'gestion_stock_insuficiente',
						sprintf( 'El producto %d está sin stock.', $product_id ),
						[ 'status' => 409 ]
					);
				}

				$productos[ $product_id ] = $producto;
			}

			// Crear el pedido en WooCommerce.
			$pedido = wc_create_order(
				[
					'created_via' => 'gestion',
				]
			);

			if ( is_wp_error( $pedido ) ) {
				return new WP_Error(
					'gestion_error_crear_pedido',
					'No se pudo crear el pedido en WooCommerce.',
					[ 'status' => 500 ]
				);
			}

			foreach ( $items_normalizados as $item ) {
				$pedido->add_product( $productos[ $item['product_id'] ], $item['cantidad'] );
			}

			$titulo_pago = 'efectivo' === $metodo_pago ? 'Efectivo (local)' : 'Tarjeta (local)';
			$pedido->set_payment_method( 'gestion_' . $metodo_pago );
			$pedido->set_payment_method_title( $titulo_pago );
			$pedido->update_meta_data( self::META_ID_VENTA, $id_venta );
			$pedido->update_meta_data( '_gestion_metodo_pago', $metodo_pago );
			$pedido->calculate_totals();
			$pedido->save();

			// Pasar a completed para que WooCommerce ejecute el descuento nativo de stock.
			$pedido->update_status( 'completed', 'Venta registrada en local desde Gestión.' );

			return new WP_REST_Response(
				[
					'pedido_id' => $pedido->get_id(),
					'duplicado' => false,
					'stock'     => $this->obtener_stock_actual( array_keys( $cantidades_por_producto ) ),
				],
				201
			);
		} finally {
			$wpdb->get_var(
				$wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', self::LOCK_VENTAS )
			);
		}
	}

	/**
	 * Valida y convierte un valor a entero positivo estricto (int > 0 o string de solo dígitos > 0).
	 *
	 * @param mixed $valor Valor recibido en el JSON.
	 * @return int|null
	 */
	private function parsear_entero_positivo( mixed $valor ): ?int {
		if ( is_int( $valor ) ) {
			return $valor > 0 ? $valor : null;
		}

		if ( is_string( $valor ) && 1 === preg_match( '/^[0-9]+$/', $valor ) ) {
			$sin_ceros = ltrim( $valor, '0' );
			if ( '' === $sin_ceros ) {
				return null;
			}

			$entero = filter_var( $sin_ceros, FILTER_VALIDATE_INT );
			return is_int( $entero ) && $entero > 0 ? $entero : null;
		}

		return null;
	}

	/**
	 * Busca un pedido existente por el metadato id_venta (compatible con HPOS y posts).
	 *
	 * @param string $id_venta Identificador único de la venta.
	 * @return WC_Order|null
	 */
	private function buscar_pedido_por_id_venta( string $id_venta ): ?WC_Order {
		$pedidos = wc_get_orders(
			[
				'limit'      => 1,
				'status'     => array_keys( wc_get_order_statuses() ),
				// meta_key y meta_value funcionan en HPOS y en el almacenamiento clásico; meta_query, solo en HPOS.
				'meta_key'   => self::META_ID_VENTA,
				'meta_value' => $id_venta,
			]
		);

		if ( is_array( $pedidos ) && ! empty( $pedidos ) && $pedidos[0] instanceof WC_Order ) {
			return $pedidos[0];
		}

		return null;
	}

	/**
	 * Consulta el stock actual de los productos indicados.
	 *
	 * @param list<int> $product_ids IDs de producto.
	 * @return list<array{product_id: int, stock: int|null}>
	 */
	private function obtener_stock_actual( array $product_ids ): array {
		$resultado = [];

		foreach ( $product_ids as $product_id ) {
			wc_delete_product_transients( $product_id );
			$producto = wc_get_product( $product_id );
			$stock    = ( $producto instanceof WC_Product && $producto->managing_stock() )
				? (int) $producto->get_stock_quantity()
				: null;

			$resultado[] = [
				'product_id' => (int) $product_id,
				'stock'      => $stock,
			];
		}

		return $resultado;
	}
}
