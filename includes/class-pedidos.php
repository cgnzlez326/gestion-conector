<?php
/**
 * Endpoints REST para gestión de pedidos de la web (/wp-json/gestion/v1/pedidos).
 *
 * @package Gestion_Conector
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registra y atiende las rutas REST de pedidos web.
 */
class Gestion_Conector_Pedidos {

	private const POR_PAGINA           = 20;
	private const LOCK_TIMEOUT         = 5;
	private const BOLETA_MAX_BYTES     = 5242880; // 5 MB.
	private const ETAPAS_VALIDAS       = [ 'por_confirmar', 'por_preparar', 'por_retirar', 'entregados' ];
	private const ESTADOS_EXCLUIDOS    = [ 'checkout-draft', 'trash', 'auto-draft' ];
	private const META_SEGUIMIENTO     = '_gestion_seguimiento';
	private const META_BOLETA_ENVIADA  = '_gestion_boleta_enviada_el';
	private const META_BOLETA_ARCHIVO  = '_gestion_boleta_archivo';
	private const META_BOLETA_HASH     = '_gestion_boleta_hash';

	private Gestion_Conector_Rest_Api $rest_api;
	private Gestion_Conector_Ajustes $ajustes;

	/**
	 * Constructor.
	 *
	 * @param Gestion_Conector_Rest_Api     $rest_api Instancia principal REST para reutilizar permisos y namespace.
	 * @param Gestion_Conector_Ajustes|null $ajustes  Instancia de ajustes del plugin.
	 */
	public function __construct( Gestion_Conector_Rest_Api $rest_api, ?Gestion_Conector_Ajustes $ajustes = null ) {
		$this->rest_api = $rest_api;
		$this->ajustes  = $ajustes ?? new Gestion_Conector_Ajustes();
	}

	/**
	 * Registra el hook de la API REST.
	 */
	public function registrar(): void {
		add_action( 'rest_api_init', [ $this, 'registrar_rutas' ] );
		add_filter( 'woocommerce_order_data_store_cpt_get_orders_query', [ self::class, 'excluir_ventas_local_cpt' ], 10, 2 );
		add_action( 'woocommerce_email_after_order_table', [ $this, 'mostrar_seguimiento_en_correo' ], 15, 4 );
	}

	/**
	 * Muestra el número de seguimiento propio del conector en correos al cliente cuando la tienda no usa extensión.
	 *
	 * @param mixed $order         Pedido de WooCommerce.
	 * @param mixed $sent_to_admin Si el correo es administrativo.
	 * @param mixed $plain_text    Si la salida es texto plano.
	 * @param mixed $email         Instancia WC_Email opcional.
	 */
	public function mostrar_seguimiento_en_correo( mixed $order, mixed $sent_to_admin, mixed $plain_text, mixed $email = null ): void {
		if ( $sent_to_admin || ! $order instanceof WC_Order ) {
			return;
		}
		if ( $order->has_status( [ 'cancelled', 'failed', 'refunded' ] ) ) {
			return;
		}
		if ( $email instanceof WC_Email && 'customer_note' === $email->id ) {
			return;
		}

		$numero = trim( (string) $order->get_meta( self::META_SEGUIMIENTO, true ) );
		if ( '' === $numero ) {
			return;
		}

		if ( $plain_text ) {
			/* translators: %s: número de seguimiento. */
			echo "\n" . esc_html( sprintf( __( 'Número de seguimiento: %s', 'gestion-conector' ), $numero ) ) . "\n";
			return;
		}

		echo '<p><strong>' . esc_html__( 'Número de seguimiento:', 'gestion-conector' ) . '</strong> ' . esc_html( $numero ) . '</p>';
	}

	/**
	 * Declara las rutas REST de pedidos bajo gestion/v1.
	 */
	public function registrar_rutas(): void {
		$namespace = Gestion_Conector_Rest_Api::NAMESPACE;
		$permiso   = [ $this->rest_api, 'verificar_permisos' ];

		register_rest_route(
			$namespace,
			'/pedidos',
			[
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => [ $this, 'listar_pedidos' ],
				'permission_callback' => $permiso,
			]
		);

		register_rest_route(
			$namespace,
			'/pedidos/(?P<id>\d+)',
			[
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => [ $this, 'obtener_pedido' ],
				'permission_callback' => $permiso,
			]
		);

		register_rest_route(
			$namespace,
			'/pedidos/(?P<id>\d+)/confirmar-pago',
			[
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => [ $this, 'confirmar_pago' ],
				'permission_callback' => $permiso,
			]
		);

		register_rest_route(
			$namespace,
			'/pedidos/(?P<id>\d+)/cancelar',
			[
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => [ $this, 'cancelar_pedido' ],
				'permission_callback' => $permiso,
			]
		);

		register_rest_route(
			$namespace,
			'/pedidos/(?P<id>\d+)/seguimiento',
			[
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => [ $this, 'registrar_seguimiento' ],
				'permission_callback' => $permiso,
			]
		);

		register_rest_route(
			$namespace,
			'/pedidos/(?P<id>\d+)/listo-retiro',
			[
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => [ $this, 'marcar_listo_retiro' ],
				'permission_callback' => $permiso,
			]
		);

		register_rest_route(
			$namespace,
			'/pedidos/(?P<id>\d+)/entregado',
			[
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => [ $this, 'marcar_entregado' ],
				'permission_callback' => $permiso,
			]
		);

		register_rest_route(
			$namespace,
			'/pedidos/(?P<id>\d+)/boleta',
			[
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => [ $this, 'enviar_boleta' ],
				'permission_callback' => $permiso,
			]
		);
	}

	/**
	 * GET /wp-json/gestion/v1/pedidos?etapa=...&pagina=1
	 *
	 * @param WP_REST_Request $request Solicitud REST.
	 * @return WP_REST_Response|WP_Error
	 */
	public function listar_pedidos( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$etapa_raw = $request->get_param( 'etapa' );
		$etapa     = is_string( $etapa_raw ) ? trim( $etapa_raw ) : '';

		if ( ! in_array( $etapa, self::ETAPAS_VALIDAS, true ) ) {
			return new WP_Error(
				'gestion_etapa_invalida',
				'El parámetro etapa es obligatorio y debe ser por_confirmar, por_preparar, por_retirar o entregados.',
				[ 'status' => 400 ]
			);
		}

		$pagina_raw = $request->get_param( 'pagina' );
		if ( null === $pagina_raw || '' === $pagina_raw ) {
			$pagina = 1;
		} else {
			$pagina = $this->parsear_entero_positivo( $pagina_raw );
			if ( null === $pagina ) {
				return new WP_Error(
					'gestion_pagina_invalida',
					'El parámetro pagina debe ser un entero positivo.',
					[ 'status' => 400 ]
				);
			}
		}

		$flujo   = $this->obtener_flujo();
		$estados = $this->estados_para_etapa( $etapa, $flujo );

		if ( empty( $estados ) ) {
			$total   = 0;
			$paginas = 0;
			$pedidos = [];
		} else {
			$orden = in_array( $etapa, [ 'por_confirmar', 'por_preparar' ], true ) ? 'ASC' : 'DESC';
			$args  = $this->construir_args_consulta_web(
				[
					'status'   => $estados,
					'limit'    => self::POR_PAGINA,
					'page'     => $pagina,
					'orderby'  => 'date',
					'order'    => $orden,
					'paginate' => true,
				]
			);

			$resultado = wc_get_orders( $args );
			$total     = isset( $resultado->total ) ? (int) $resultado->total : 0;
			$paginas   = isset( $resultado->max_num_pages ) ? (int) $resultado->max_num_pages : 0;
			$ordenes   = isset( $resultado->orders ) && is_array( $resultado->orders ) ? $resultado->orders : [];

			$pedidos = [];
			foreach ( $ordenes as $orden_wc ) {
				if ( $orden_wc instanceof WC_Order ) {
					$pedidos[] = $this->serializar_pedido( $orden_wc, $flujo, false );
				}
			}
		}

		$conteos = [];
		foreach ( [ 'por_confirmar', 'por_preparar', 'por_retirar' ] as $etapa_conteo ) {
			if ( $etapa_conteo === $etapa ) {
				$conteos[ $etapa_conteo ] = $total;
			} else {
				$conteos[ $etapa_conteo ] = $this->contar_pedidos_etapa( $etapa_conteo, $flujo );
			}
		}

		return new WP_REST_Response(
			[
				'pagina'  => $pagina,
				'paginas' => $paginas,
				'total'   => $total,
				'conteos' => $conteos,
				'pedidos' => $pedidos,
			],
			200
		);
	}

	/**
	 * GET /wp-json/gestion/v1/pedidos/{id}
	 *
	 * @param WP_REST_Request $request Solicitud REST.
	 * @return WP_REST_Response|WP_Error
	 */
	public function obtener_pedido( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$order_id = (int) $request->get_param( 'id' );
		$order    = $this->obtener_pedido_web( $order_id );

		if ( ! $order instanceof WC_Order ) {
			return $this->error_no_encontrado();
		}

		$flujo = $this->obtener_flujo();
		return new WP_REST_Response( $this->serializar_pedido( $order, $flujo ), 200 );
	}

	/**
	 * POST /wp-json/gestion/v1/pedidos/{id}/confirmar-pago
	 *
	 * @param WP_REST_Request $request Solicitud REST.
	 * @return WP_REST_Response|WP_Error
	 */
	public function confirmar_pago( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$order_id = (int) $request->get_param( 'id' );

		return $this->ejecutar_con_bloqueo(
			$order_id,
			function ( WC_Order $order ): WP_REST_Response|WP_Error {
				$flujo            = $this->obtener_flujo();
				$es_transferencia = $this->es_transferencia( $order );
				$esta_pagado      = $order->is_paid();

				if ( ! $es_transferencia ) {
					return $this->error_conflicto( 'Solo se puede confirmar pago en pedidos por transferencia.' );
				}

				if ( $esta_pagado ) {
					return new WP_REST_Response(
						[
							'repetido' => true,
							'pedido'   => $this->serializar_pedido( $order, $flujo ),
						],
						200
					);
				}

				if ( ! $order->has_status( 'on-hold' ) ) {
					return $this->error_conflicto( 'El pedido no está en espera de confirmación de pago.' );
				}

				$order->payment_complete();

				$actualizado = $this->releer_pedido_sin_cache( $order->get_id() );
				if ( ! $actualizado instanceof WC_Order || ! $actualizado->is_paid() ) {
					return $this->error_sin_cambio();
				}
				$actualizado->add_order_note( 'Pago por transferencia confirmado desde Gestión.' );

				return new WP_REST_Response(
					[
						'repetido' => false,
						'pedido'   => $this->serializar_pedido( $actualizado, $flujo ),
					],
					200
				);
			}
		);
	}

	/**
	 * POST /wp-json/gestion/v1/pedidos/{id}/cancelar
	 *
	 * @param WP_REST_Request $request Solicitud REST.
	 * @return WP_REST_Response|WP_Error
	 */
	public function cancelar_pedido( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$order_id = (int) $request->get_param( 'id' );

		return $this->ejecutar_con_bloqueo(
			$order_id,
			function ( WC_Order $order ): WP_REST_Response|WP_Error {
				$flujo = $this->obtener_flujo();

				if ( ! $this->es_transferencia( $order ) ) {
					return $this->error_conflicto( 'Solo se pueden cancelar pedidos por transferencia.' );
				}

				if ( $order->has_status( 'cancelled' ) ) {
					return new WP_REST_Response(
						[
							'repetido' => true,
							'pedido'   => $this->serializar_pedido( $order, $flujo ),
						],
						200
					);
				}

				if ( $order->is_paid() || ! $order->has_status( 'on-hold' ) ) {
					return $this->error_conflicto( 'Solo se puede cancelar un pedido por transferencia sin pagar en espera de confirmación.' );
				}

				$order->update_status( 'cancelled', 'Pedido cancelado desde Gestión.' );
				$actualizado = $this->releer_pedido_sin_cache( $order->get_id() );
				if ( ! $actualizado instanceof WC_Order || ! $actualizado->has_status( 'cancelled' ) ) {
					return $this->error_sin_cambio();
				}

				return new WP_REST_Response(
					[
						'repetido' => false,
						'pedido'   => $this->serializar_pedido( $actualizado, $flujo ),
					],
					200
				);
			}
		);
	}

	/**
	 * POST /wp-json/gestion/v1/pedidos/{id}/seguimiento
	 *
	 * @param WP_REST_Request $request Solicitud REST.
	 * @return WP_REST_Response|WP_Error
	 */
	public function registrar_seguimiento( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$numero = $this->extraer_numero_seguimiento( $request );
		if ( is_wp_error( $numero ) ) {
			return $numero;
		}

		$boleta_validada = $this->extraer_boleta_opcional( $request );
		if ( is_wp_error( $boleta_validada ) ) {
			return $boleta_validada;
		}

		$order_id = (int) $request->get_param( 'id' );

		return $this->ejecutar_con_bloqueo(
			$order_id,
			function ( WC_Order $order ) use ( $numero, $boleta_validada ): WP_REST_Response|WP_Error {
				$flujo              = $this->obtener_flujo();
				$entrega_raw        = $this->resolver_entrega( $order );
				$seguimiento_actual = $entrega_raw['entrega']['seguimiento'];
				$esta_completado    = $order->has_status( 'completed' );

				if ( ! $order->is_paid() || ! $entrega_raw['admite_seguimiento'] || ( $esta_completado && null === $seguimiento_actual ) ) {
					return $this->error_conflicto( 'El pedido no admite registrar seguimiento en su estado o modalidad actual.' );
				}

				$enviar_boleta = $this->resolver_boleta_en_despacho( $order, $boleta_validada );
				if ( is_wp_error( $enviar_boleta ) ) {
					return $enviar_boleta;
				}

				$era_processing          = $order->has_status( 'processing' );
				$mismo_numero            = is_array( $seguimiento_actual ) && isset( $seguimiento_actual['numero'] ) && $seguimiento_actual['numero'] === $numero;
				$reintento_cambio_estado = $era_processing && $mismo_numero;

				if ( ! $enviar_boleta && $mismo_numero && ! $reintento_cambio_estado ) {
					return new WP_REST_Response(
						[
							'repetido' => true,
							'pedido'   => $this->serializar_pedido( $order, $flujo ),
						],
						200
					);
				}

				$despacho = $this->ejecutar_despacho(
					$order,
					$boleta_validada,
					$enviar_boleta,
					function () use ( $order, $flujo, $numero, $era_processing, $reintento_cambio_estado ): WC_Order|WP_Error {
						if ( $reintento_cambio_estado ) {
							$estado_destino = ! empty( $flujo['despachado'] ) ? $flujo['despachado'][0] : 'completed';
							$order->update_status( $estado_destino, 'Pedido despachado desde Gestión.' );
							$actualizado = $this->releer_pedido_sin_cache( $order->get_id() );
							if ( ! $actualizado instanceof WC_Order || ! $actualizado->has_status( $estado_destino ) ) {
								return $this->error_sin_cambio();
							}
							return $actualizado;
						}

						$resultado = apply_filters( 'gestion_conector_registrar_seguimiento', null, $order, $numero );
						if ( is_wp_error( $resultado ) ) {
							return $resultado;
						}

						if ( null === $resultado ) {
							$order->update_meta_data( self::META_SEGUIMIENTO, $numero );
							$order->save();
							$order->add_order_note( sprintf( 'Seguimiento registrado desde Gestión: %s.', $numero ) );

							if ( $era_processing ) {
								$estado_destino = ! empty( $flujo['despachado'] ) ? $flujo['despachado'][0] : 'completed';
								$order->update_status( $estado_destino, 'Pedido despachado desde Gestión.' );
								$actualizado = $this->releer_pedido_sin_cache( $order->get_id() );
								if ( ! $actualizado instanceof WC_Order || ! $actualizado->has_status( $estado_destino ) ) {
									return $this->error_sin_cambio();
								}
								return $actualizado;
							}

							/* translators: %s: número de seguimiento. */
							$order->add_order_note( sprintf( __( 'Número de seguimiento: %s', 'gestion-conector' ), $numero ), 1 );
							return $this->releer_pedido_sin_cache( $order->get_id() ) ?? $order;
						}

						$order->add_order_note( sprintf( 'Seguimiento registrado desde Gestión: %s.', $numero ) );
						return $this->releer_pedido_sin_cache( $order->get_id() ) ?? $order;
					}
				);

				if ( is_wp_error( $despacho ) ) {
					return $despacho;
				}

				return $this->construir_respuesta_despacho( $despacho['order'], $flujo, $despacho['aviso'] );
			}
		);
	}

	/**
	 * POST /wp-json/gestion/v1/pedidos/{id}/listo-retiro
	 *
	 * @param WP_REST_Request $request Solicitud REST.
	 * @return WP_REST_Response|WP_Error
	 */
	public function marcar_listo_retiro( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$boleta_validada = $this->extraer_boleta_opcional( $request );
		if ( is_wp_error( $boleta_validada ) ) {
			return $boleta_validada;
		}

		$order_id = (int) $request->get_param( 'id' );

		return $this->ejecutar_con_bloqueo(
			$order_id,
			function ( WC_Order $order ) use ( $boleta_validada ): WP_REST_Response|WP_Error {
				$flujo         = $this->obtener_flujo();
				$estado_retiro = $flujo['listo_retiro'];
				$entrega_raw   = $this->resolver_entrega( $order );

				if ( '' === $estado_retiro || 'retiro' !== $entrega_raw['entrega']['tipo'] ) {
					return $this->error_conflicto( 'Este pedido no admite la acción listo-retiro.' );
				}

				$ya_listo = $order->has_status( $estado_retiro );
				if ( ! $ya_listo && ! $order->has_status( 'processing' ) ) {
					return $this->error_conflicto( 'Solo se puede marcar listo para retirar un pedido en preparación.' );
				}

				$enviar_boleta = $this->resolver_boleta_en_despacho( $order, $boleta_validada );
				if ( is_wp_error( $enviar_boleta ) ) {
					return $enviar_boleta;
				}

				if ( $ya_listo ) {
					return new WP_REST_Response(
						[
							'repetido' => true,
							'pedido'   => $this->serializar_pedido( $order, $flujo ),
						],
						200
					);
				}

				$despacho = $this->ejecutar_despacho(
					$order,
					$boleta_validada,
					$enviar_boleta,
					function () use ( $order, $estado_retiro ): WC_Order|WP_Error {
						$order->update_status( $estado_retiro, 'Pedido marcado listo para retirar desde Gestión.' );
						$actualizado = $this->releer_pedido_sin_cache( $order->get_id() );
						if ( ! $actualizado instanceof WC_Order || ! $actualizado->has_status( $estado_retiro ) ) {
							return $this->error_sin_cambio();
						}
						return $actualizado;
					}
				);

				if ( is_wp_error( $despacho ) ) {
					return $despacho;
				}

				return $this->construir_respuesta_despacho( $despacho['order'], $flujo, $despacho['aviso'] );
			}
		);
	}

	/**
	 * POST /wp-json/gestion/v1/pedidos/{id}/entregado
	 *
	 * @param WP_REST_Request $request Solicitud REST.
	 * @return WP_REST_Response|WP_Error
	 */
	public function marcar_entregado( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$boleta_validada = $this->extraer_boleta_opcional( $request );
		if ( is_wp_error( $boleta_validada ) ) {
			return $boleta_validada;
		}

		$order_id = (int) $request->get_param( 'id' );

		return $this->ejecutar_con_bloqueo(
			$order_id,
			function ( WC_Order $order ) use ( $boleta_validada ): WP_REST_Response|WP_Error {
				$flujo        = $this->obtener_flujo();
				$entrega_raw  = $this->resolver_entrega( $order );
				$ya_entregado = $order->has_status( 'completed' );

				if ( ! $ya_entregado ) {
					if ( ! $order->is_paid() ) {
						return $this->error_conflicto( 'No se puede marcar como entregado un pedido sin pago confirmado.' );
					}
					if ( $entrega_raw['admite_seguimiento'] && null === $entrega_raw['entrega']['seguimiento'] ) {
						return $this->error_conflicto( 'Debes registrar el número de seguimiento antes de marcar el pedido como entregado.' );
					}
				}

				$enviar_boleta = $this->resolver_boleta_en_despacho( $order, $boleta_validada );
				if ( is_wp_error( $enviar_boleta ) ) {
					return $enviar_boleta;
				}

				if ( $ya_entregado ) {
					return new WP_REST_Response(
						[
							'repetido' => true,
							'pedido'   => $this->serializar_pedido( $order, $flujo ),
						],
						200
					);
				}

				$despacho = $this->ejecutar_despacho(
					$order,
					$boleta_validada,
					$enviar_boleta,
					function () use ( $order ): WC_Order|WP_Error {
						$order->update_status( 'completed', 'Pedido marcado como entregado desde Gestión.' );
						$actualizado = $this->releer_pedido_sin_cache( $order->get_id() );
						if ( ! $actualizado instanceof WC_Order || ! $actualizado->has_status( 'completed' ) ) {
							return $this->error_sin_cambio();
						}
						return $actualizado;
					}
				);

				if ( is_wp_error( $despacho ) ) {
					return $despacho;
				}

				return $this->construir_respuesta_despacho( $despacho['order'], $flujo, $despacho['aviso'] );
			}
		);
	}

	/**
	 * POST /wp-json/gestion/v1/pedidos/{id}/boleta
	 *
	 * @param WP_REST_Request $request Solicitud REST.
	 * @return WP_REST_Response|WP_Error
	 */
	public function enviar_boleta( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$archivos = $request->get_file_params();
		$archivo  = $archivos['boleta'] ?? null;

		$validacion = $this->validar_archivo_boleta( $archivo );
		if ( is_wp_error( $validacion ) ) {
			return $validacion;
		}

		$order_id = (int) $request->get_param( 'id' );

		return $this->ejecutar_con_bloqueo(
			$order_id,
			function ( WC_Order $order ) use ( $validacion ): WP_REST_Response|WP_Error {
				$flujo = $this->obtener_flujo();

				if ( ! $this->corresponde_boleta( $order ) || ! $order->is_paid() ) {
					return $this->error_conflicto( 'No corresponde enviar boleta para este pedido.' );
				}

				if ( '' === $order->get_billing_email() ) {
					return $this->error_conflicto( 'El pedido no tiene correo del cliente para enviar la boleta.' );
				}

				$esta_cerrado = 'entregados' === $this->etapa_para_estado( $order->get_status(), $flujo );
				if ( ! $this->tiene_boleta_enviada( $order ) && ! $esta_cerrado ) {
					return $this->error_conflicto( 'La boleta inicial se envía junto con la acción de despacho.' );
				}

				$hash_anterior = (string) $order->get_meta( self::META_BOLETA_HASH, true );
				if ( '' !== $hash_anterior && hash_equals( $hash_anterior, $validacion['hash'] ) ) {
					return new WP_REST_Response(
						[
							'repetido' => true,
							'pedido'   => $this->serializar_pedido( $order, $flujo ),
						],
						200
					);
				}

				$res_boleta = $this->procesar_envio_boleta( $order, $validacion );
				if ( is_wp_error( $res_boleta ) ) {
					return $res_boleta;
				}

				$actualizado = $this->releer_pedido_sin_cache( $order->get_id() ) ?? $order;

				return new WP_REST_Response(
					[
						'repetido' => false,
						'pedido'   => $this->serializar_pedido( $actualizado, $flujo ),
					],
					200
				);
			}
		);
	}

	/**
	 * Extrae y valida el número de seguimiento desde JSON o multipart/form-data.
	 *
	 * @param WP_REST_Request $request Solicitud REST.
	 * @return string|WP_Error
	 */
	private function extraer_numero_seguimiento( WP_REST_Request $request ): string|WP_Error {
		$raw  = null;
		$json = $request->get_json_params();
		$body = $request->get_body_params();

		if ( is_array( $json ) && ! array_is_list( $json ) && array_key_exists( 'numero', $json ) ) {
			$raw = $json['numero'];
		} elseif ( is_array( $body ) && array_key_exists( 'numero', $body ) ) {
			$raw = $body['numero'];
		}

		if ( ! is_string( $raw ) ) {
			return new WP_Error(
				'gestion_seguimiento_invalido',
				'Debes enviar el campo numero con el código de seguimiento.',
				[ 'status' => 400 ]
			);
		}

		$numero = trim( $raw );
		$largo  = function_exists( 'mb_strlen' ) ? mb_strlen( $numero, 'UTF-8' ) : strlen( $numero );
		if ( $largo < 1 || $largo > 60 || 1 !== preg_match( '/^[\p{L}\p{N} .\-_\/]+$/u', $numero ) ) {
			return new WP_Error(
				'gestion_seguimiento_invalido',
				'El número de seguimiento debe tener entre 1 y 60 caracteres válidos (letras, números, espacios, ., -, _ o /).',
				[ 'status' => 400 ]
			);
		}

		return $numero;
	}

	/**
	 * Extrae y valida una boleta opcional desde los archivos de la solicitud.
	 *
	 * @param WP_REST_Request $request Solicitud REST.
	 * @return array{tmp_name: string, nombre: string, hash: string}|null|WP_Error
	 */
	private function extraer_boleta_opcional( WP_REST_Request $request ): array|null|WP_Error {
		$archivos = $request->get_file_params();
		$archivo  = $archivos['boleta'] ?? null;

		if ( null === $archivo ) {
			return null;
		}

		if ( is_array( $archivo ) && isset( $archivo['error'] ) && UPLOAD_ERR_NO_FILE === (int) $archivo['error'] ) {
			return null;
		}

		return $this->validar_archivo_boleta( $archivo );
	}

	/**
	 * Indica si el pedido ya tiene una boleta registrada.
	 *
	 * @param WC_Order $order Pedido.
	 * @return bool
	 */
	private function tiene_boleta_enviada( WC_Order $order ): bool {
		return '' !== trim( (string) $order->get_meta( self::META_BOLETA_ENVIADA, true ) );
	}

	/**
	 * Indica si al pedido le corresponde envío de boleta según el ajuste vigente de la tienda.
	 *
	 * @param WC_Order $order Pedido.
	 * @return bool
	 */
	private function corresponde_boleta( WC_Order $order ): bool {
		$ajuste = $this->ajustes->obtener_ajuste_boleta();

		return match ( $ajuste ) {
			Gestion_Conector_Ajustes::BOLETA_TODOS          => true,
			Gestion_Conector_Ajustes::BOLETA_TRANSFERENCIAS => $this->es_transferencia( $order ),
			default                                         => false,
		};
	}

	/**
	 * Indica si el siguiente paso de despacho exige adjuntar la boleta.
	 *
	 * @param WC_Order $order Pedido.
	 * @return bool
	 */
	private function es_boleta_obligatoria( WC_Order $order ): bool {
		return $this->corresponde_boleta( $order )
			&& $order->is_paid()
			&& $order->has_status( 'processing' )
			&& ! $this->tiene_boleta_enviada( $order )
			&& '' !== $order->get_billing_email();
	}

	/**
	 * Verifica si la boleta recibida en una acción de despacho debe enviarse, omitirse o rechazarse.
	 *
	 * Devuelve true si debe enviarse la boleta, false si no corresponde enviarla (ya sea porque no
	 * es obligatoria o porque coincide el hash con la ya registrada), o WP_Error (400) si falta
	 * siendo obligatoria o si viene un PDF distinto cuando no corresponde.
	 *
	 * @param WC_Order                                                    $order           Pedido.
	 * @param array{tmp_name: string, nombre: string, hash: string}|null $boleta_validada Boleta validada o null.
	 * @return bool|WP_Error
	 */
	private function resolver_boleta_en_despacho( WC_Order $order, ?array $boleta_validada ): bool|WP_Error {
		$obligatoria = $this->es_boleta_obligatoria( $order );

		if ( $obligatoria ) {
			if ( null === $boleta_validada ) {
				return new WP_Error(
					'gestion_boleta_requerida',
					'Debes adjuntar la boleta en PDF para completar el despacho.',
					[ 'status' => 400 ]
				);
			}
			return true;
		}

		if ( null === $boleta_validada ) {
			return false;
		}

		$hash_anterior = (string) $order->get_meta( self::META_BOLETA_HASH, true );
		if ( '' !== $hash_anterior && hash_equals( $hash_anterior, $boleta_validada['hash'] ) ) {
			return false;
		}

		return new WP_Error(
			'gestion_boleta_no_corresponde',
			'No corresponde adjuntar una boleta en esta acción.',
			[ 'status' => 400 ]
		);
	}

	/**
	 * Ejecuta el despacho y avisa si el correo al cliente falló, lleve o no boleta.
	 *
	 * @param WC_Order                                                    $order           Pedido.
	 * @param array{tmp_name: string, nombre: string, hash: string}|null $boleta_validada Boleta validada o null.
	 * @param bool                                                        $enviar_boleta   Si corresponde adjuntar la boleta.
	 * @param callable(): (WC_Order|WP_Error)                             $transicion      Transición del pedido.
	 * @return array{order: WC_Order, aviso: string|null}|WP_Error
	 */
	private function ejecutar_despacho( WC_Order $order, ?array $boleta_validada, bool $enviar_boleta, callable $transicion ): array|WP_Error {
		$order_id       = $order->get_id();
		$correo_fallido = false;

		$listener = static function ( mixed $enviado, mixed $email_id, mixed $email = null ) use ( $order_id, &$correo_fallido ): void {
			if ( 'gestion_conector_boleta' === (string) $email_id || ! $email instanceof WC_Email || ! $email->is_customer_email() ) {
				return;
			}
			if ( $email->object instanceof WC_Order && (int) $email->object->get_id() === $order_id ) {
				$correo_fallido = ! $enviado;
			}
		};

		add_action( 'woocommerce_email_sent', $listener, 10, 3 );
		try {
			$despacho = $this->ejecutar_despacho_con_boleta( $order, $boleta_validada, $enviar_boleta, $transicion );
		} finally {
			remove_action( 'woocommerce_email_sent', $listener, 10 );
		}

		if ( $correo_fallido && ! is_wp_error( $despacho ) ) {
			$boleta_pendiente  = null !== $despacho['aviso'];
			$despacho['aviso'] = 'El cambio se guardó, pero no salió el correo al cliente. Avísale por otro medio.'
				. ( $boleta_pendiente ? ' La boleta quedó pendiente: envíala desde el detalle del pedido.' : '' );
		}

		return $despacho;
	}

	/**
	 * Ejecuta una transición de despacho adjuntando la boleta al correo de cierre del cliente cuando corresponde.
	 *
	 * @param WC_Order                                                    $order           Pedido.
	 * @param array{tmp_name: string, nombre: string, hash: string}|null $boleta_validada Boleta validada o null.
	 * @param bool                                                        $enviar_boleta   Si corresponde adjuntar la boleta.
	 * @param callable(): (WC_Order|WP_Error)                             $transicion      Transición del pedido.
	 * @return array{order: WC_Order, aviso: string|null}|WP_Error
	 */
	private function ejecutar_despacho_con_boleta( WC_Order $order, ?array $boleta_validada, bool $enviar_boleta, callable $transicion ): array|WP_Error {
		if ( ! $enviar_boleta || null === $boleta_validada ) {
			$res = $transicion();
			if ( is_wp_error( $res ) ) {
				return $res;
			}

			return [
				'order' => $res,
				'aviso' => null,
			];
		}

		$dir_temp  = rtrim( sys_get_temp_dir(), '/\\' ) . DIRECTORY_SEPARATOR . 'gestion-boleta-' . wp_generate_uuid4();
		$ruta_temp = $dir_temp . DIRECTORY_SEPARATOR . $boleta_validada['nombre'];

		if ( ! wp_mkdir_p( $dir_temp ) || ! @copy( $boleta_validada['tmp_name'], $ruta_temp ) ) {
			$this->limpiar_temporal( $ruta_temp, $dir_temp );
			return new WP_Error(
				'gestion_error_temporal_boleta',
				'No se pudo preparar el archivo temporal de la boleta.',
				[ 'status' => 500 ]
			);
		}

		$order_id                 = $order->get_id();
		$adjuntada_en_email       = [];
		$boleta_enviada_en_cierre = false;

		$filtro_adjuntos = static function ( mixed $attachments, mixed $email_id, mixed $object, mixed $email = null ) use ( $order_id, $ruta_temp, &$adjuntada_en_email, &$boleta_enviada_en_cierre ): mixed {
			if ( $boleta_enviada_en_cierre ) {
				return $attachments;
			}
			if ( ! $email instanceof WC_Email || ! $email->is_customer_email() ) {
				return $attachments;
			}
			if ( 'gestion_conector_boleta' === (string) $email_id ) {
				return $attachments;
			}
			if ( ! $object instanceof WC_Order || (int) $object->get_id() !== $order_id ) {
				return $attachments;
			}
			if ( '' === $ruta_temp || ! is_readable( $ruta_temp ) ) {
				return $attachments;
			}

			$lista = is_array( $attachments ) ? $attachments : [];
			if ( ! in_array( $ruta_temp, $lista, true ) ) {
				$lista[] = $ruta_temp;
			}
			$adjuntada_en_email[ spl_object_id( $email ) ] = true;

			return $lista;
		};

		$listener_envio = static function ( mixed $enviado, mixed $email_id, mixed $email = null ) use ( $order_id, &$adjuntada_en_email, &$boleta_enviada_en_cierre ): void {
			unset( $email_id );
			if ( ! $email instanceof WC_Email ) {
				return;
			}

			$instancia_id = spl_object_id( $email );
			if ( empty( $adjuntada_en_email[ $instancia_id ] ) ) {
				return;
			}
			unset( $adjuntada_en_email[ $instancia_id ] );

			if ( ! $email->is_customer_email() ) {
				return;
			}
			if ( ! $email->object instanceof WC_Order || (int) $email->object->get_id() !== $order_id ) {
				return;
			}

			if ( (bool) $enviado ) {
				$boleta_enviada_en_cierre = true;
			}
		};

		add_filter( 'woocommerce_email_attachments', $filtro_adjuntos, 10, 4 );
		add_action( 'woocommerce_email_sent', $listener_envio, 10, 3 );

		try {
			$res_transicion = $transicion();
			remove_filter( 'woocommerce_email_attachments', $filtro_adjuntos, 10 );
			remove_action( 'woocommerce_email_sent', $listener_envio, 10 );

			if ( is_wp_error( $res_transicion ) ) {
				if ( $boleta_enviada_en_cierre ) {
					$pedido_actual = $this->releer_pedido_sin_cache( $order_id );
					if ( $pedido_actual instanceof WC_Order ) {
						$this->registrar_boleta_enviada( $pedido_actual, $boleta_validada, true );
					}
				}
				return $res_transicion;
			}

			$actualizado = $res_transicion instanceof WC_Order
				? $res_transicion
				: ( $this->releer_pedido_sin_cache( $order_id ) ?? $order );

			$aviso = null;

			if ( $boleta_enviada_en_cierre ) {
				$this->registrar_boleta_enviada( $actualizado, $boleta_validada, true );
				$actualizado = $this->releer_pedido_sin_cache( $order_id ) ?? $actualizado;
			} else {
				$envio_respaldo = $this->enviar_correo_boleta_con_archivo( $actualizado, $ruta_temp );
				if ( true === $envio_respaldo ) {
					$this->registrar_boleta_enviada( $actualizado, $boleta_validada, false );
					$actualizado = $this->releer_pedido_sin_cache( $order_id ) ?? $actualizado;
				} else {
					$actualizado->add_order_note( 'No se pudo enviar la boleta al cliente desde Gestión; quedó pendiente.' );
					$aviso = 'El pedido se cerró, pero no se pudo enviar la boleta al cliente. Quedó pendiente para enviarla desde el detalle del pedido.';
				}
			}

			return [
				'order' => $actualizado,
				'aviso' => $aviso,
			];
		} finally {
			remove_filter( 'woocommerce_email_attachments', $filtro_adjuntos, 10 );
			remove_action( 'woocommerce_email_sent', $listener_envio, 10 );
			$this->limpiar_temporal( $ruta_temp, $dir_temp );
		}
	}

	/**
	 * Construye la respuesta REST de una acción de despacho.
	 *
	 * @param WC_Order                                                                         $order Pedido actualizado.
	 * @param array{por_retirar: list<string>, despachado: list<string>, listo_retiro: string} $flujo Flujo normalizado.
	 * @param string|null                                                                      $aviso Aviso opcional.
	 * @return WP_REST_Response
	 */
	private function construir_respuesta_despacho( WC_Order $order, array $flujo, ?string $aviso ): WP_REST_Response {
		$cuerpo = [
			'repetido' => false,
			'pedido'   => $this->serializar_pedido( $order, $flujo ),
		];
		if ( null !== $aviso && '' !== $aviso ) {
			$cuerpo['aviso'] = $aviso;
		}

		return new WP_REST_Response( $cuerpo, 200 );
	}

	/**
	 * Registra los metadatos y la nota interna de una boleta enviada al cliente.
	 *
	 * @param WC_Order                                               $order            Pedido.
	 * @param array{tmp_name: string, nombre: string, hash: string} $validacion       Datos de la boleta.
	 * @param bool                                                   $adjunta_en_cierre Si viajó en el correo de cierre.
	 */
	private function registrar_boleta_enviada( WC_Order $order, array $validacion, bool $adjunta_en_cierre ): void {
		$order->update_meta_data( self::META_BOLETA_ENVIADA, wp_date( DATE_ATOM ) );
		$order->update_meta_data( self::META_BOLETA_ARCHIVO, $validacion['nombre'] );
		$order->update_meta_data( self::META_BOLETA_HASH, $validacion['hash'] );
		$order->save();

		$nota = $adjunta_en_cierre
			? sprintf( 'Boleta adjuntada al correo de cierre desde Gestión (%s).', $validacion['nombre'] )
			: sprintf( 'Boleta enviada al cliente desde Gestión (%s).', $validacion['nombre'] );
		$order->add_order_note( $nota );
	}

	/**
	 * Envía el correo propio de boleta con el PDF temporal ya preparado.
	 *
	 * @param WC_Order $order     Pedido.
	 * @param string   $ruta_temp Ruta del PDF temporal.
	 * @return true|WP_Error
	 */
	private function enviar_correo_boleta_con_archivo( WC_Order $order, string $ruta_temp ): true|WP_Error {
		$mailer = WC()->mailer();
		$emails = $mailer ? $mailer->get_emails() : [];
		$correo = $emails['Gestion_Conector_Email_Boleta'] ?? null;

		if ( ! $correo instanceof Gestion_Conector_Email_Boleta ) {
			return new WP_Error(
				'gestion_error_envio_boleta',
				'El correo de boleta no está disponible en WooCommerce.',
				[ 'status' => 502 ]
			);
		}

		$enviado = $correo->enviar( $order, $ruta_temp );
		if ( ! $enviado ) {
			return new WP_Error(
				'gestion_error_envio_boleta',
				'No se pudo enviar el correo con la boleta adjunta.',
				[ 'status' => 502 ]
			);
		}

		return true;
	}

	/**
	 * Envía el correo de boleta con el PDF adjunto, registra sus metadatos y limpia el temporal.
	 *
	 * @param WC_Order                                               $order      Pedido.
	 * @param array{tmp_name: string, nombre: string, hash: string} $validacion Archivo PDF validado.
	 * @return true|WP_Error
	 */
	private function procesar_envio_boleta( WC_Order $order, array $validacion ): true|WP_Error {
		$dir_temp  = rtrim( sys_get_temp_dir(), '/\\' ) . DIRECTORY_SEPARATOR . 'gestion-boleta-' . wp_generate_uuid4();
		$ruta_temp = $dir_temp . DIRECTORY_SEPARATOR . $validacion['nombre'];

		if ( ! wp_mkdir_p( $dir_temp ) || ! @copy( $validacion['tmp_name'], $ruta_temp ) ) {
			$this->limpiar_temporal( $ruta_temp, $dir_temp );
			return new WP_Error(
				'gestion_error_temporal_boleta',
				'No se pudo preparar el archivo temporal de la boleta.',
				[ 'status' => 500 ]
			);
		}

		try {
			$envio = $this->enviar_correo_boleta_con_archivo( $order, $ruta_temp );
			if ( is_wp_error( $envio ) ) {
				return $envio;
			}

			$this->registrar_boleta_enviada( $order, $validacion, false );
		} finally {
			$this->limpiar_temporal( $ruta_temp, $dir_temp );
		}

		return true;
	}

	/**
	 * Valida el archivo PDF subido en el campo boleta por tamaño y contenido real.
	 *
	 * @param mixed $archivo Entrada de $_FILES['boleta'].
	 * @return array{tmp_name: string, nombre: string, hash: string}|WP_Error
	 */
	private function validar_archivo_boleta( mixed $archivo ): array|WP_Error {
		if ( ! is_array( $archivo ) || ! isset( $archivo['error'] ) ) {
			return new WP_Error(
				'gestion_boleta_requerida',
				'Debes adjuntar el archivo PDF en el campo boleta.',
				[ 'status' => 400 ]
			);
		}

		$error_subida = (int) $archivo['error'];
		if ( UPLOAD_ERR_INI_SIZE === $error_subida || UPLOAD_ERR_FORM_SIZE === $error_subida ) {
			return new WP_Error(
				'gestion_boleta_tamano_invalido',
				'La boleta supera el tamaño máximo permitido de 5 MB.',
				[ 'status' => 400 ]
			);
		}

		if ( UPLOAD_ERR_OK !== $error_subida ) {
			return new WP_Error(
				'gestion_boleta_invalida',
				'No se recibió correctamente el archivo de la boleta.',
				[ 'status' => 400 ]
			);
		}

		$tmp_name = isset( $archivo['tmp_name'] ) && is_string( $archivo['tmp_name'] ) ? $archivo['tmp_name'] : '';
		if ( '' === $tmp_name || ! is_readable( $tmp_name ) ) {
			return new WP_Error(
				'gestion_boleta_invalida',
				'El archivo subido no está disponible.',
				[ 'status' => 400 ]
			);
		}

		$tamano = filesize( $tmp_name );
		if ( false === $tamano || $tamano <= 0 || $tamano > self::BOLETA_MAX_BYTES ) {
			return new WP_Error(
				'gestion_boleta_tamano_invalido',
				'La boleta debe ser un PDF no vacío de hasta 5 MB.',
				[ 'status' => 400 ]
			);
		}

		$cabecera = file_get_contents( $tmp_name, false, null, 0, 5 );
		if ( '%PDF-' !== $cabecera ) {
			return new WP_Error(
				'gestion_boleta_formato_invalido',
				'El archivo no corresponde a un documento PDF válido.',
				[ 'status' => 400 ]
			);
		}

		if ( class_exists( 'finfo' ) ) {
			$finfo = new finfo( FILEINFO_MIME_TYPE );
			$mime  = $finfo->file( $tmp_name );
			if ( 'application/pdf' !== $mime ) {
				return new WP_Error(
					'gestion_boleta_formato_invalido',
					'El contenido del archivo no corresponde a un PDF válido.',
					[ 'status' => 400 ]
				);
			}
		}

		$hash = hash_file( 'sha256', $tmp_name );
		if ( false === $hash ) {
			return new WP_Error(
				'gestion_boleta_invalida',
				'No se pudo verificar la integridad del archivo.',
				[ 'status' => 400 ]
			);
		}

		$nombre_raw = isset( $archivo['name'] ) && is_string( $archivo['name'] ) ? basename( $archivo['name'] ) : '';
		$nombre     = sanitize_file_name( $nombre_raw );
		if ( '' === $nombre ) {
			$nombre = 'boleta.pdf';
		} elseif ( ! str_ends_with( strtolower( $nombre ), '.pdf' ) ) {
			$nombre .= '.pdf';
		}
		if ( strlen( $nombre ) > 100 ) {
			$nombre = substr( $nombre, 0, 96 ) . '.pdf';
		}

		return [
			'tmp_name' => $tmp_name,
			'nombre'   => $nombre,
			'hash'     => $hash,
		];
	}

	/**
	 * Elimina el archivo temporal y su directorio temporal.
	 *
	 * @param string $ruta_temp Ruta al archivo temporal.
	 * @param string $dir_temp  Directorio temporal creado para la solicitud.
	 */
	private function limpiar_temporal( string $ruta_temp, string $dir_temp ): void {
		if ( '' !== $ruta_temp && file_exists( $ruta_temp ) ) {
			@unlink( $ruta_temp );
		}
		if ( '' !== $dir_temp && is_dir( $dir_temp ) ) {
			@rmdir( $dir_temp );
		}
	}

	/**
	 * Ejecuta una acción sobre un pedido bajo bloqueo MySQL por pedido, releyéndolo sin caché.
	 *
	 * @param int                                              $order_id ID del pedido.
	 * @param callable(WC_Order): (WP_REST_Response|WP_Error) $callback Acción a ejecutar.
	 * @return WP_REST_Response|WP_Error
	 */
	private function ejecutar_con_bloqueo( int $order_id, callable $callback ): WP_REST_Response|WP_Error {
		global $wpdb;

		$nombre_lock = substr( 'gestion_pedido_' . $wpdb->prefix . $order_id, 0, 64 );

		$bloqueo_obtenido = $wpdb->get_var(
			$wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $nombre_lock, self::LOCK_TIMEOUT )
		);

		if ( '1' !== (string) $bloqueo_obtenido ) {
			return new WP_Error(
				'gestion_pedido_bloqueado',
				'Otra acción está modificando este pedido en este momento. Intenta nuevamente en unos segundos.',
				[ 'status' => 503 ]
			);
		}

		try {
			$order = $this->releer_pedido_sin_cache( $order_id );
			if ( ! $order instanceof WC_Order ) {
				return $this->error_no_encontrado();
			}

			return $callback( $order );
		} finally {
			$wpdb->get_var(
				$wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $nombre_lock )
			);
		}
	}

	/**
	 * Limpia las cachés de un pedido y lo vuelve a leer desde la base si es un pedido web válido.
	 *
	 * @param int $order_id ID del pedido.
	 * @return WC_Order|null
	 */
	private function releer_pedido_sin_cache( int $order_id ): ?WC_Order {
		clean_post_cache( $order_id );
		wp_cache_delete( $order_id, 'orders' );
		wp_cache_delete( $order_id, 'order_meta' );
		wp_cache_delete( 'order-items-' . $order_id, 'orders' );

		if (
			function_exists( 'wc_get_container' )
			&& class_exists( \Automattic\WooCommerce\Caches\OrderCache::class )
		) {
			try {
				wc_get_container()->get( \Automattic\WooCommerce\Caches\OrderCache::class )->remove( $order_id );
			} catch ( \Throwable $e ) {
				unset( $e );
			}
		}

		return $this->obtener_pedido_web( $order_id );
	}

	/**
	 * Obtiene un pedido web válido o null si no existe, es venta en local, reembolso o borrador.
	 *
	 * @param int $order_id ID del pedido.
	 * @return WC_Order|null
	 */
	private function obtener_pedido_web( int $order_id ): ?WC_Order {
		if ( $order_id <= 0 ) {
			return null;
		}

		$order = wc_get_order( $order_id );
		if ( ! $order instanceof WC_Order || 'shop_order' !== $order->get_type() ) {
			return null;
		}

		if ( 'gestion' === $order->get_created_via() ) {
			return null;
		}

		if ( $order->has_status( self::ESTADOS_EXCLUIDOS ) ) {
			return null;
		}

		return $order;
	}

	/**
	 * Construye argumentos de wc_get_orders excluyendo ventas en local (HPOS y CPT).
	 *
	 * @param array<string, mixed> $args Argumentos base.
	 * @return array<string, mixed>
	 */
	private function construir_args_consulta_web( array $args ): array {
		$args['type'] = 'shop_order';

		$usa_hpos = class_exists( \Automattic\WooCommerce\Utilities\OrderUtil::class )
			&& \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();

		if ( $usa_hpos ) {
			$args['field_query'] = [
				'relation' => 'OR',
				[
					'field'   => 'created_via',
					'value'   => 'gestion',
					'compare' => '!=',
				],
				[
					'field'   => 'created_via',
					'compare' => 'NOT EXISTS',
				],
			];
		} else {
			// El almacenamiento clásico ignora meta_query: la condición se agrega en excluir_ventas_local_cpt().
			$args['gestion_excluir_local'] = true;
		}

		return $args;
	}

	/**
	 * Excluye las ventas en local en el almacenamiento clásico de pedidos (CPT).
	 *
	 * @param array<string, mixed> $query      Argumentos para WP_Query.
	 * @param array<string, mixed> $query_vars Argumentos recibidos por wc_get_orders.
	 * @return array<string, mixed>
	 */
	public static function excluir_ventas_local_cpt( array $query, array $query_vars ): array {
		if ( ! empty( $query_vars['gestion_excluir_local'] ) ) {
			$query['meta_query'][] = [
				'relation' => 'OR',
				[
					'key'     => '_created_via',
					'value'   => 'gestion',
					'compare' => '!=',
				],
				[
					'key'     => '_created_via',
					'compare' => 'NOT EXISTS',
				],
			];
		}

		return $query;
	}

	/**
	 * Cuenta los pedidos web de una etapa dada.
	 *
	 * @param string                                                                      $etapa Etapa del contrato.
	 * @param array{por_retirar: list<string>, despachado: list<string>, listo_retiro: string} $flujo Flujo normalizado.
	 * @return int
	 */
	private function contar_pedidos_etapa( string $etapa, array $flujo ): int {
		$estados = $this->estados_para_etapa( $etapa, $flujo );
		if ( empty( $estados ) ) {
			return 0;
		}

		$args = $this->construir_args_consulta_web(
			[
				'status'   => $estados,
				'limit'    => 1,
				'return'   => 'ids',
				'paginate' => true,
			]
		);

		$resultado = wc_get_orders( $args );
		return isset( $resultado->total ) ? (int) $resultado->total : 0;
	}

	/**
	 * Obtiene y normaliza la configuración de flujo aportada por la tienda.
	 *
	 * @return array{por_retirar: list<string>, despachado: list<string>, listo_retiro: string}
	 */
	private function obtener_flujo(): array {
		$flujo = apply_filters(
			'gestion_conector_flujo',
			[
				'por_retirar'  => [],
				'despachado'   => [],
				'listo_retiro' => '',
			]
		);

		if ( ! is_array( $flujo ) ) {
			$flujo = [];
		}

		$por_retirar = [];
		if ( isset( $flujo['por_retirar'] ) && is_array( $flujo['por_retirar'] ) ) {
			foreach ( $flujo['por_retirar'] as $estado ) {
				if ( is_string( $estado ) ) {
					$limpio = $this->normalizar_estado( $estado );
					if ( '' !== $limpio ) {
						$por_retirar[] = $limpio;
					}
				}
			}
		}

		$despachado = [];
		if ( isset( $flujo['despachado'] ) && is_array( $flujo['despachado'] ) ) {
			foreach ( $flujo['despachado'] as $estado ) {
				if ( is_string( $estado ) ) {
					$limpio = $this->normalizar_estado( $estado );
					if ( '' !== $limpio ) {
						$despachado[] = $limpio;
					}
				}
			}
		}

		$listo_retiro = isset( $flujo['listo_retiro'] ) && is_string( $flujo['listo_retiro'] )
			? $this->normalizar_estado( $flujo['listo_retiro'] )
			: '';

		return [
			'por_retirar'  => array_values( array_unique( $por_retirar ) ),
			'despachado'   => array_values( array_unique( $despachado ) ),
			'listo_retiro' => $listo_retiro,
		];
	}

	/**
	 * Devuelve los estados de WooCommerce (sin prefijo wc-) correspondientes a una etapa.
	 *
	 * @param string                                                                           $etapa Etapa del contrato.
	 * @param array{por_retirar: list<string>, despachado: list<string>, listo_retiro: string} $flujo Flujo normalizado.
	 * @return list<string>
	 */
	private function estados_para_etapa( string $etapa, array $flujo ): array {
		return match ( $etapa ) {
			'por_confirmar' => [ 'on-hold' ],
			'por_preparar'  => [ 'processing' ],
			'por_retirar'   => $flujo['por_retirar'],
			'entregados'    => array_values( array_unique( array_merge( [ 'completed' ], $flujo['despachado'] ) ) ),
			default         => [],
		};
	}

	/**
	 * Determina la etapa del contrato para un estado de WooCommerce, o null si no tiene etapa.
	 *
	 * @param string                                                                           $estado Estado sin prefijo wc-.
	 * @param array{por_retirar: list<string>, despachado: list<string>, listo_retiro: string} $flujo  Flujo normalizado.
	 * @return string|null
	 */
	private function etapa_para_estado( string $estado, array $flujo ): ?string {
		if ( 'on-hold' === $estado ) {
			return 'por_confirmar';
		}
		if ( 'processing' === $estado ) {
			return 'por_preparar';
		}
		if ( in_array( $estado, $flujo['por_retirar'], true ) ) {
			return 'por_retirar';
		}
		if ( 'completed' === $estado || in_array( $estado, $flujo['despachado'], true ) ) {
			return 'entregados';
		}
		return null;
	}

	/**
	 * Indica si el pedido usa un método de pago por transferencia.
	 *
	 * @param WC_Order $order Pedido.
	 * @return bool
	 */
	private function es_transferencia( WC_Order $order ): bool {
		$metodos = apply_filters( 'gestion_conector_metodos_transferencia', [ 'bacs' ] );
		if ( ! is_array( $metodos ) ) {
			$metodos = [ 'bacs' ];
		}

		$metodos_limpios = [];
		foreach ( $metodos as $metodo ) {
			if ( is_string( $metodo ) && '' !== $metodo ) {
				$metodos_limpios[] = $metodo;
			}
		}

		return in_array( $order->get_payment_method(), $metodos_limpios, true );
	}

	/**
	 * Construye y filtra los datos de entrega de un pedido.
	 *
	 * @param WC_Order $order Pedido.
	 * @return array{entrega: array<string, mixed>, admite_seguimiento: bool}
	 */
	private function resolver_entrega( WC_Order $order ): array {
		$tipo      = 'envio';
		$etiquetas = [];

		foreach ( $order->get_shipping_methods() as $envio ) {
			$method_id = $envio->get_method_id();
			if ( in_array( $method_id, [ 'local_pickup', 'pickup_location' ], true ) ) {
				$tipo = 'retiro';
			}

			$titulo = $this->texto_plano( (string) $envio->get_method_title() );
			if ( '' !== $titulo ) {
				$etiquetas[] = $titulo;
			}
		}

		$numero_por_defecto = trim( (string) $order->get_meta( self::META_SEGUIMIENTO, true ) );
		$seguimiento        = '' !== $numero_por_defecto
			? [
				'numero' => $this->texto_plano( $numero_por_defecto ),
				'url'    => null,
			]
			: null;

		$entrega_base = [
			'tipo'               => $tipo,
			'etiqueta'           => implode( ', ', $etiquetas ),
			'destino'            => $this->construir_destino_por_defecto( $order ),
			'courier'            => null,
			'seguimiento'        => $seguimiento,
			'admite_seguimiento' => 'envio' === $tipo,
		];

		$entrega_filtrada = apply_filters( 'gestion_conector_entrega', $entrega_base, $order );
		if ( ! is_array( $entrega_filtrada ) ) {
			$entrega_filtrada = $entrega_base;
		}

		$tipo_final = isset( $entrega_filtrada['tipo'] ) && 'retiro' === $entrega_filtrada['tipo'] ? 'retiro' : 'envio';
		$admite     = array_key_exists( 'admite_seguimiento', $entrega_filtrada )
			? (bool) $entrega_filtrada['admite_seguimiento']
			: ( 'envio' === $tipo_final );

		$courier_final = null;
		if ( isset( $entrega_filtrada['courier'] ) && is_string( $entrega_filtrada['courier'] ) ) {
			$courier_limpio = $this->texto_plano( $entrega_filtrada['courier'] );
			$courier_final  = '' !== $courier_limpio ? $courier_limpio : null;
		}

		$seguimiento_final = null;
		if ( isset( $entrega_filtrada['seguimiento'] ) && is_array( $entrega_filtrada['seguimiento'] ) ) {
			$num = isset( $entrega_filtrada['seguimiento']['numero'] ) && is_string( $entrega_filtrada['seguimiento']['numero'] )
				? $this->texto_plano( $entrega_filtrada['seguimiento']['numero'] )
				: '';
			if ( '' !== $num ) {
				$url_raw           = $entrega_filtrada['seguimiento']['url'] ?? null;
				$url_limpia        = is_string( $url_raw ) && '' !== trim( $url_raw ) ? trim( $url_raw ) : null;
				$seguimiento_final = [
					'numero' => $num,
					'url'    => $url_limpia,
				];
			}
		}

		return [
			'entrega'            => [
				'tipo'        => $tipo_final,
				'etiqueta'    => $this->texto_plano( (string) ( $entrega_filtrada['etiqueta'] ?? '' ) ),
				'destino'     => $this->texto_plano( (string) ( $entrega_filtrada['destino'] ?? '' ) ),
				'courier'     => $courier_final,
				'seguimiento' => $seguimiento_final,
			],
			'admite_seguimiento' => $admite,
		];
	}

	/**
	 * Construye el destino en texto plano a partir de la dirección de envío o facturación.
	 *
	 * @param WC_Order $order Pedido.
	 * @return string
	 */
	private function construir_destino_por_defecto( WC_Order $order ): string {
		$usa_envio = '' !== trim( $order->get_shipping_address_1() ) || '' !== trim( $order->get_shipping_city() );

		$pais      = $usa_envio ? $order->get_shipping_country() : $order->get_billing_country();
		$region    = $usa_envio ? $order->get_shipping_state() : $order->get_billing_state();
		$ciudad    = $usa_envio ? $order->get_shipping_city() : $order->get_billing_city();
		$dir_1     = $usa_envio ? $order->get_shipping_address_1() : $order->get_billing_address_1();
		$dir_2     = $usa_envio ? $order->get_shipping_address_2() : $order->get_billing_address_2();

		$nombre_region = $region;
		if ( '' !== $pais && '' !== $region && function_exists( 'WC' ) && WC()->countries ) {
			$estados = WC()->countries->get_states( $pais );
			if ( is_array( $estados ) && isset( $estados[ $region ] ) ) {
				$nombre_region = (string) $estados[ $region ];
			}
		}

		$partes = [];
		foreach ( [ $dir_1, $dir_2, $ciudad, $nombre_region ] as $parte ) {
			$limpia = $this->texto_plano( (string) $parte );
			if ( '' !== $limpia ) {
				$partes[] = $limpia;
			}
		}

		return implode( ', ', $partes );
	}

	/**
	 * Serializa un pedido de WooCommerce según el contrato.
	 *
	 * @param WC_Order                                                                         $order Pedido.
	 * @param array{por_retirar: list<string>, despachado: list<string>, listo_retiro: string} $flujo Flujo normalizado.
	 * @param bool                                                                             $con_detalles Incluye la foto y los atributos de cada producto; el listado los omite para no cargar todos los productos.
	 * @return array<string, mixed>
	 */
	private function serializar_pedido( WC_Order $order, array $flujo, bool $con_detalles = true ): array {
		$estado           = $order->get_status();
		$es_transferencia = $this->es_transferencia( $order );
		$esta_pagado      = $order->is_paid();

		if ( $es_transferencia ) {
			$situacion_pago = $esta_pagado ? 'transferencia_pagada' : 'transferencia_por_confirmar';
		} else {
			$situacion_pago = $esta_pagado ? 'pasarela_pagado' : 'pasarela_sin_pagar';
		}

		$metodo_pago_titulo = $this->texto_plano( (string) $order->get_payment_method_title() );
		if ( '' === $metodo_pago_titulo ) {
			$metodo_pago_titulo = $this->texto_plano( (string) $order->get_payment_method() );
		}

		$entrega_resuelta   = $this->resolver_entrega( $order );
		$entrega            = $entrega_resuelta['entrega'];
		$admite_seguimiento = $entrega_resuelta['admite_seguimiento'];

		$etapa              = $this->etapa_para_estado( $estado, $flujo );
		$corresponde_boleta = $this->corresponde_boleta( $order );
		$boleta_enviada     = trim( (string) $order->get_meta( self::META_BOLETA_ENVIADA, true ) );
		$boleta_archivo     = $this->texto_plano( (string) $order->get_meta( self::META_BOLETA_ARCHIVO, true ) );
		$boleta_obligatoria = $this->es_boleta_obligatoria( $order );

		$acciones = [];
		if ( $es_transferencia && $order->has_status( 'on-hold' ) ) {
			$acciones[] = 'confirmar-pago';
			if ( ! $esta_pagado ) {
				$acciones[] = 'cancelar';
			}
		}
		if ( $esta_pagado && $admite_seguimiento && ( ! $order->has_status( 'completed' ) || null !== $entrega['seguimiento'] ) ) {
			$acciones[] = 'seguimiento';
		}
		if ( 'retiro' === $entrega['tipo'] && $order->has_status( 'processing' ) && '' !== $flujo['listo_retiro'] ) {
			$acciones[] = 'listo-retiro';
		}
		if ( $esta_pagado && ! $order->has_status( 'completed' ) && ( ! $admite_seguimiento || null !== $entrega['seguimiento'] ) ) {
			$acciones[] = 'entregado';
		}
		if ( $corresponde_boleta && $esta_pagado && '' !== $order->get_billing_email() && ( '' !== $boleta_enviada || 'entregados' === $etapa ) ) {
			$acciones[] = 'boleta';
		}

		$nombre_cliente = $this->texto_plano( trim( $order->get_formatted_billing_full_name() ) );
		if ( '' === $nombre_cliente ) {
			$nombre_cliente = $this->texto_plano( trim( $order->get_formatted_shipping_full_name() ) );
		}

		$items = [];
		foreach ( $order->get_items( 'line_item' ) as $item ) {
			if ( $item instanceof WC_Order_Item_Product ) {
				$datos_item = [
					'nombre'   => $this->texto_plano( (string) $item->get_name() ),
					'cantidad' => (int) $item->get_quantity(),
					'total'    => $this->formatear_monto( (float) $item->get_total() + (float) $item->get_total_tax() ),
				];
				if ( $con_detalles ) {
					$datos_item['imagen']   = $this->imagen_de_item( $item );
					$datos_item['detalles'] = $this->detalles_de_item( $item );
				}
				$items[] = $datos_item;
			}
		}

		$fecha = $order->get_date_created();

		return [
			'id'              => $order->get_id(),
			'numero'          => $this->texto_plano( (string) $order->get_order_number() ),
			'fecha'           => $fecha ? $fecha->date( DATE_ATOM ) : null,
			'estado'          => $estado,
			'estado_etiqueta' => $this->texto_plano( (string) wc_get_order_status_name( $estado ) ),
			'etapa'           => $etapa,
			'total'           => $this->formatear_monto( (float) $order->get_total() ),
			'moneda'          => (string) $order->get_currency(),
			'pago'            => [
				'situacion' => $situacion_pago,
				'metodo'    => $metodo_pago_titulo,
			],
			'entrega'         => $entrega,
			'cliente'         => [
				'nombre'   => $nombre_cliente,
				'email'    => $this->texto_plano( (string) $order->get_billing_email() ),
				'telefono' => $this->texto_plano( (string) $order->get_billing_phone() ),
				'nota'     => $this->texto_plano( (string) $order->get_customer_note() ),
			],
			'items'           => $items,
			'boleta'          => [
				'corresponde' => $corresponde_boleta,
				'obligatoria' => $boleta_obligatoria,
				'enviada_el'  => '' !== $boleta_enviada ? $boleta_enviada : null,
				'archivo'     => '' !== $boleta_archivo ? $boleta_archivo : null,
			],
			'acciones'        => $acciones,
		];
	}

	/**
	 * Devuelve la foto de la opción comprada o, si no tiene, la del producto.
	 *
	 * @param WC_Order_Item_Product $item Ítem del pedido.
	 * @return string|null
	 */
	private function imagen_de_item( WC_Order_Item_Product $item ): ?string {
		$producto = $item->get_product();
		$url      = $producto instanceof WC_Product ? wp_get_attachment_image_url( (int) $producto->get_image_id(), 'medium' ) : false;
		return $url ? $url : null;
	}

	/**
	 * Reúne lo que distingue al producto comprado: sus atributos visibles y las opciones elegidas.
	 *
	 * Las opciones que WooCommerce ya escribió en el nombre del ítem no se repiten.
	 *
	 * @param WC_Order_Item_Product $item Ítem del pedido.
	 * @return list<array{etiqueta: string, valor: string}>
	 */
	private function detalles_de_item( WC_Order_Item_Product $item ): array {
		$pares    = [];
		$producto = wc_get_product( $item->get_product_id() );

		if ( $producto instanceof WC_Product ) {
			foreach ( $producto->get_attributes() as $atributo ) {
				if ( ! $atributo instanceof WC_Product_Attribute || ! $atributo->get_visible() || ( $item->get_variation_id() && $atributo->get_variation() ) ) {
					continue;
				}
				$valores = $atributo->is_taxonomy()
					? wc_get_product_terms( $producto->get_id(), $atributo->get_name(), [ 'fields' => 'names' ] )
					: $atributo->get_options();
				$pares[] = [ wc_attribute_label( $atributo->get_name(), $producto ), implode( ', ', $valores ) ];
			}
		}

		foreach ( $item->get_formatted_meta_data() as $meta ) {
			$pares[] = [ $meta->display_key, $meta->display_value ];
		}

		$detalles = [];
		foreach ( $pares as [ $etiqueta, $valor ] ) {
			$etiqueta = $this->texto_plano( (string) $etiqueta );
			$valor    = $this->texto_plano( (string) $valor );
			if ( '' !== $etiqueta && '' !== $valor ) {
				$detalles[] = [
					'etiqueta' => $etiqueta,
					'valor'    => $valor,
				];
			}
		}

		return $detalles;
	}

	/**
	 * Convierte un monto a int o float según los decimales de la tienda.
	 *
	 * @param float $monto Monto numérico.
	 * @return int|float
	 */
	private function formatear_monto( float $monto ): int|float {
		$decimales  = wc_get_price_decimals();
		$redondeado = round( $monto, $decimales );
		return 0 === $decimales ? (int) $redondeado : $redondeado;
	}

	/**
	 * Convierte una cadena a texto plano sin HTML ni entidades.
	 *
	 * @param string $texto Texto de entrada.
	 * @return string
	 */
	private function texto_plano( string $texto ): string {
		$decodificado = html_entity_decode( wp_strip_all_tags( $texto ), ENT_QUOTES, 'UTF-8' );
		$normalizado  = preg_replace( '/\s+/u', ' ', $decodificado );
		return trim( is_string( $normalizado ) ? $normalizado : $decodificado );
	}

	/**
	 * Normaliza un slug de estado removiendo el prefijo wc- si viene incluido.
	 *
	 * @param string $estado Slug de estado.
	 * @return string
	 */
	private function normalizar_estado( string $estado ): string {
		$limpio = trim( $estado );
		if ( str_starts_with( $limpio, 'wc-' ) ) {
			$limpio = substr( $limpio, 3 );
		}
		return sanitize_key( $limpio );
	}

	/**
	 * Valida y convierte un valor a entero positivo estricto.
	 *
	 * @param mixed $valor Valor recibido.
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
	 * Error 500 cuando WooCommerce no dejó el pedido en el estado esperado.
	 *
	 * @return WP_Error
	 */
	private function error_sin_cambio(): WP_Error {
		return new WP_Error(
			'gestion_pedido_sin_cambio',
			'La tienda no pudo actualizar el pedido. Revisa su estado e intenta nuevamente.',
			[ 'status' => 500 ]
		);
	}

	/**
	 * Error 404 estándar para pedido inexistente o excluido.
	 *
	 * @return WP_Error
	 */
	private function error_no_encontrado(): WP_Error {
		return new WP_Error(
			'gestion_pedido_no_encontrado',
			'El pedido no existe o no corresponde a un pedido web.',
			[ 'status' => 404 ]
		);
	}

	/**
	 * Error 409 estándar para acción incompatible con el estado actual.
	 *
	 * @param string $mensaje Mensaje descriptivo.
	 * @return WP_Error
	 */
	private function error_conflicto( string $mensaje ): WP_Error {
		return new WP_Error(
			'gestion_accion_no_permitida',
			$mensaje,
			[ 'status' => 409 ]
		);
	}
}
