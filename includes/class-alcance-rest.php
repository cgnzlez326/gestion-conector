<?php
/**
 * Restringe el alcance REST de contraseñas de aplicación de usuarios gestores.
 *
 * @package Gestion_Conector
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Limita las rutas y campos REST accesibles cuando un usuario con manage_woocommerce
 * sin manage_options se autentica mediante contraseña de aplicación.
 */
class Gestion_Conector_Alcance_Rest {

	private const PATRON_GESTION_V1       = '/\A\/gestion\/v1(?:\/[a-z0-9-]+)+\z/';
	private const PATRON_PRODUCTOS        = '/\A\/wc\/v3\/products\z/';
	private const PATRON_CATEGORIAS       = '/\A\/wc\/v3\/products\/categories\z/';
	private const PATRON_PRODUCTO         = '/\A\/wc\/v3\/products\/[1-9][0-9]*\z/';
	private const PATRON_VARIACIONES      = '/\A\/wc\/v3\/products\/[1-9][0-9]*\/variations\z/';
	private const PATRON_VARIACION        = '/\A\/wc\/v3\/products\/[1-9][0-9]*\/variations\/[1-9][0-9]*\z/';
	private const CLAVES_EDICION_PRODUCTO  = [ 'regular_price', 'stock_quantity', 'manage_stock' ];
	private const CLAVES_EDICION_VARIACION = [ 'regular_price', 'stock_quantity' ];

	/**
	 * Registra las restricciones. La prioridad máxima evita que otro filtro anule el rechazo.
	 */
	public function registrar(): void {
		add_filter( 'rest_pre_dispatch', [ $this, 'filtrar_solicitud' ], PHP_INT_MAX, 3 );
		add_action( 'wp_authenticate_application_password_errors', [ $this, 'rechazar_xmlrpc' ], 10, 2 );
	}

	/**
	 * Impide usar la contraseña de aplicación por XML-RPC, que no pasa por la lista REST.
	 *
	 * @param WP_Error $error   Errores de autenticación.
	 * @param WP_User  $usuario Usuario que se autentica.
	 */
	public function rechazar_xmlrpc( WP_Error $error, WP_User $usuario ): void {
		if ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST && $this->es_gestor( $usuario ) ) {
			$error->add( 'gestion_xmlrpc_no_permitido', __( 'Esta contraseña de aplicación solo puede usarse con la API REST.', 'gestion-conector' ) );
		}
	}

	/**
	 * Indica si el usuario administra la tienda sin ser administrador del sitio.
	 *
	 * @param WP_User $usuario Usuario a evaluar.
	 */
	private function es_gestor( WP_User $usuario ): bool {
		return user_can( $usuario, 'manage_woocommerce' ) && ! user_can( $usuario, 'manage_options' );
	}

	/**
	 * Bloquea cualquier ruta o carga no permitida para contraseñas de aplicación de gestores.
	 *
	 * @param mixed           $result  Resultado previo del filtro.
	 * @param WP_REST_Server  $server  Servidor REST.
	 * @param WP_REST_Request $request Solicitud REST entrante.
	 * @return mixed
	 */
	public function filtrar_solicitud( mixed $result, WP_REST_Server $server, WP_REST_Request $request ): mixed {
		unset( $server );

		if ( ! $this->autenticado_con_contrasena_aplicacion() ) {
			return $result;
		}

		$usuario = wp_get_current_user();
		if ( ! $usuario instanceof WP_User || ! $usuario->exists() ) {
			return $result;
		}

		if ( ! $this->es_gestor( $usuario ) ) {
			return $result;
		}

		$permitida = $this->es_solicitud_permitida( $request );

		/**
		 * Permite que una tienda amplíe o ajuste la lista cerrada de solicitudes REST
		 * autorizadas para contraseñas de aplicación de usuarios gestores.
		 *
		 * @param bool            $permitida Si la solicitud está permitida por defecto.
		 * @param WP_REST_Request $request   Solicitud REST actual.
		 * @param WP_User         $usuario   Usuario autenticado.
		 */
		$permitida = (bool) apply_filters( 'gestion_conector_ruta_permitida', $permitida, $request, $usuario );

		if ( ! $permitida ) {
			return new WP_Error(
				'gestion_ruta_no_permitida',
				__( 'Esta contraseña de aplicación no tiene permiso para acceder a esta ruta.', 'gestion-conector' ),
				[ 'status' => 403 ]
			);
		}

		return $result;
	}

	/**
	 * Evalúa si la solicitud cumple la lista cerrada de método, ruta y claves permitidas.
	 *
	 * @param WP_REST_Request $request Solicitud REST.
	 * @return bool
	 */
	public function es_solicitud_permitida( WP_REST_Request $request ): bool {
		if ( $this->tiene_override_de_metodo( $request ) ) {
			return false;
		}

		$metodo = strtoupper( (string) $request->get_method() );
		$ruta   = (string) $request->get_route();

		if ( '' === $ruta ) {
			return false;
		}

		if ( in_array( $metodo, [ 'GET', 'POST' ], true ) && 1 === preg_match( self::PATRON_GESTION_V1, $ruta ) ) {
			return true;
		}

		if ( 'GET' === $metodo ) {
			return 1 === preg_match( self::PATRON_PRODUCTOS, $ruta )
				|| 1 === preg_match( self::PATRON_CATEGORIAS, $ruta )
				|| 1 === preg_match( self::PATRON_PRODUCTO, $ruta )
				|| 1 === preg_match( self::PATRON_VARIACIONES, $ruta )
				|| 1 === preg_match( self::PATRON_VARIACION, $ruta );
		}

		if ( 'PUT' === $metodo ) {
			if ( 1 === preg_match( self::PATRON_PRODUCTO, $ruta ) ) {
				return $this->validar_escritura_producto( $request, $ruta, self::CLAVES_EDICION_PRODUCTO );
			}

			if ( 1 === preg_match( self::PATRON_VARIACION, $ruta ) ) {
				return $this->validar_escritura_producto( $request, $ruta, self::CLAVES_EDICION_VARIACION );
			}
		}

		return false;
	}

	/**
	 * Comprueba si la solicitud actual se autenticó con contraseña de aplicación de WordPress.
	 *
	 * @return bool
	 */
	private function autenticado_con_contrasena_aplicacion(): bool {
		if ( ! function_exists( 'rest_get_authenticated_app_password' ) ) {
			return false;
		}

		$uuid = rest_get_authenticated_app_password();
		return is_string( $uuid ) && '' !== $uuid;
	}

	/**
	 * Detecta intentos de alterar el método HTTP mediante _method o X-HTTP-Method-Override.
	 *
	 * @param WP_REST_Request $request Solicitud REST.
	 * @return bool
	 */
	private function tiene_override_de_metodo( WP_REST_Request $request ): bool {
		$query = $request->get_query_params();
		if ( is_array( $query ) && array_key_exists( '_method', $query ) ) {
			return true;
		}

		$override = $request->get_header( 'x-http-method-override' );
		return is_string( $override ) && '' !== trim( $override );
	}

	/**
	 * Valida que una escritura de precio o stock solo incluya las claves permitidas en el cuerpo
	 * y ninguna clave extra en query string, formulario, JSON o archivos.
	 *
	 * @param WP_REST_Request $request           Solicitud REST.
	 * @param string          $ruta              Ruta actual de la solicitud.
	 * @param list<string>    $claves_permitidas Claves permitidas para el recurso.
	 * @return bool
	 */
	private function validar_escritura_producto( WP_REST_Request $request, string $ruta, array $claves_permitidas ): bool {
		if ( ! empty( $request->get_file_params() ) ) {
			return false;
		}

		$query_params      = $request->get_query_params();
		$permite_rest_ruta = false;

		if ( is_array( $query_params ) ) {
			foreach ( $query_params as $clave => $valor ) {
				if ( 'rest_route' === $clave && is_string( $valor ) && $valor === $ruta ) {
					$permite_rest_ruta = true;
					continue;
				}
				return false;
			}
		}

		// Fuerza el análisis diferido de cuerpos JSON y application/x-www-form-urlencoded.
		$todos       = $request->get_params();
		$raw_body    = (string) $request->get_body();
		$json_params = $request->get_json_params();
		$body_params = $request->get_body_params();

		if ( '' !== trim( $raw_body ) ) {
			if ( $request->is_json_content_type() ) {
				json_decode( $raw_body, true );
				if ( JSON_ERROR_NONE !== json_last_error() ) {
					return false;
				}
				if ( ! is_array( $json_params ) || empty( $json_params ) || array_is_list( $json_params ) ) {
					return false;
				}
			} else {
				$content_type = $request->get_content_type();
				$mime         = is_array( $content_type ) && isset( $content_type['value'] )
					? strtolower( (string) $content_type['value'] )
					: '';

				if ( '' !== $mime && 'application/x-www-form-urlencoded' !== $mime ) {
					return false;
				}
				if ( ! is_array( $body_params ) || empty( $body_params ) || array_is_list( $body_params ) ) {
					return false;
				}
			}
		} elseif ( ! is_array( $body_params ) || empty( $body_params ) || array_is_list( $body_params ) ) {
			return false;
		}

		$claves_enviadas = [];

		if ( is_array( $json_params ) ) {
			foreach ( array_keys( $json_params ) as $clave ) {
				if ( ! is_string( $clave ) || ! in_array( $clave, $claves_permitidas, true ) ) {
					return false;
				}
				$claves_enviadas[ $clave ] = true;
			}
		}

		if ( is_array( $body_params ) ) {
			foreach ( array_keys( $body_params ) as $clave ) {
				if ( ! is_string( $clave ) || ! in_array( $clave, $claves_permitidas, true ) ) {
					return false;
				}
				$claves_enviadas[ $clave ] = true;
			}
		}

		if ( is_array( $todos ) ) {
			foreach ( array_keys( $todos ) as $clave ) {
				if ( $permite_rest_ruta && 'rest_route' === $clave ) {
					continue;
				}
				if ( ! is_string( $clave ) || ! in_array( $clave, $claves_permitidas, true ) ) {
					return false;
				}
				$claves_enviadas[ $clave ] = true;
			}
		}

		return array_key_exists( 'stock_quantity', $claves_enviadas )
			|| ( array_key_exists( 'regular_price', $claves_enviadas ) && ! array_key_exists( 'manage_stock', $claves_enviadas ) );
	}
}
