<?php
/**
 * Pantalla de ajustes de Gestión – Conector en WooCommerce → Gestión.
 *
 * @package Gestion_Conector
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Gestiona la configuración de categorías y atributos habilitados.
 */
class Gestion_Conector_Ajustes {

	public const OPCION                = 'gestion_conector_ajustes';
	public const BOLETA_NO_USA         = 'no_usa';
	public const BOLETA_TRANSFERENCIAS = 'transferencias';
	public const BOLETA_TODOS          = 'todos';
	public const BOLETA_VALORES        = [
		self::BOLETA_NO_USA,
		self::BOLETA_TRANSFERENCIAS,
		self::BOLETA_TODOS,
	];
	private const SLUG_MENU            = 'gestion-conector';
	private const NONCE_ACCION         = 'gestion_conector_guardar_ajustes';
	private const NONCE_CAMPO          = 'gestion_conector_nonce';

	/**
	 * Registra los hooks de administración.
	 */
	public function registrar(): void {
		add_action( 'admin_menu', [ $this, 'agregar_menu' ] );
	}

	/**
	 * Agrega el submenú bajo WooCommerce.
	 */
	public function agregar_menu(): void {
		add_submenu_page(
			'woocommerce',
			'Gestión – Conector',
			'Gestión',
			'manage_woocommerce',
			self::SLUG_MENU,
			[ $this, 'renderizar_pagina' ]
		);
	}

	/**
	 * Obtiene la configuración guardada normalizada.
	 *
	 * @return array{boleta: string, categorias: array<int, array{habilitada: bool, atributos: array<string, array{activo: bool, obligatorio: bool}>}>}
	 */
	public function obtener_configuracion(): array {
		$guardada = get_option( self::OPCION, [] );
		if ( ! is_array( $guardada ) ) {
			return [
				'boleta'     => self::BOLETA_NO_USA,
				'categorias' => [],
			];
		}

		$boleta     = $this->normalizar_boleta( $guardada['boleta'] ?? null );
		$categorias = $guardada['categorias'] ?? [];
		if ( ! is_array( $categorias ) ) {
			$categorias = [];
		}

		return [
			'boleta'     => $boleta,
			'categorias' => $categorias,
		];
	}

	/**
	 * Devuelve el ajuste vigente de boleta normalizado.
	 *
	 * @return string
	 */
	public function obtener_ajuste_boleta(): string {
		return $this->obtener_configuracion()['boleta'];
	}

	/**
	 * Sanitiza la configuración recibida desde el formulario.
	 *
	 * @param array<string, mixed> $entrada Datos crudos del POST.
	 * @return array{boleta: string, categorias: array<int, array{habilitada: bool, atributos: array<string, array{activo: bool, obligatorio: bool}>}>}
	 */
	public function sanitizar_configuracion( array $entrada ): array {
		$boleta            = $this->normalizar_boleta( $entrada['boleta'] ?? null );
		$atributos_validos = $this->obtener_claves_atributos_globales();
		$categorias_salida = [];

		$categorias_entrada = $entrada['categorias'] ?? [];
		if ( ! is_array( $categorias_entrada ) ) {
			return [
				'boleta'     => $boleta,
				'categorias' => [],
			];
		}

		foreach ( $categorias_entrada as $cat_id => $datos_cat ) {
			$term_id = absint( $cat_id );
			if ( $term_id <= 0 || ! is_array( $datos_cat ) ) {
				continue;
			}

			$habilitada = ! empty( $datos_cat['habilitada'] );
			$atributos  = [];

			$attrs_entrada = $datos_cat['atributos'] ?? [];
			if ( is_array( $attrs_entrada ) ) {
				foreach ( $attrs_entrada as $clave => $datos_attr ) {
					$clave_limpia = sanitize_key( (string) $clave );
					if ( ! in_array( $clave_limpia, $atributos_validos, true ) || ! is_array( $datos_attr ) ) {
						continue;
					}

					$activo      = ! empty( $datos_attr['activo'] );
					$obligatorio = $activo && ! empty( $datos_attr['obligatorio'] );

					if ( $activo ) {
						$atributos[ $clave_limpia ] = [
							'activo'      => true,
							'obligatorio' => $obligatorio,
						];
					}
				}
			}

			if ( $habilitada || ! empty( $atributos ) ) {
				$categorias_salida[ $term_id ] = [
					'habilitada' => $habilitada,
					'atributos'  => $atributos,
				];
			}
		}

		return [
			'boleta'     => $boleta,
			'categorias' => $categorias_salida,
		];
	}

	/**
	 * Normaliza el valor del ajuste de boleta contra la lista cerrada permitida.
	 *
	 * @param mixed $valor Valor recibido o guardado.
	 * @return string
	 */
	private function normalizar_boleta( mixed $valor ): string {
		if ( is_string( $valor ) && in_array( $valor, self::BOLETA_VALORES, true ) ) {
			return $valor;
		}

		return self::BOLETA_NO_USA;
	}

	/**
	 * Procesa el guardado y renderiza la pantalla de ajustes.
	 */
	public function renderizar_pagina(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'No tienes permisos para acceder a esta página.', 'gestion-conector' ) );
		}

		$guardado = false;

		if ( isset( $_SERVER['REQUEST_METHOD'] ) && 'POST' === $_SERVER['REQUEST_METHOD'] && isset( $_POST[ self::NONCE_CAMPO ] ) ) {
			check_admin_referer( self::NONCE_ACCION, self::NONCE_CAMPO );

			$datos_crudos = isset( $_POST['gestion_conector'] ) && is_array( $_POST['gestion_conector'] )
				? wp_unslash( $_POST['gestion_conector'] )
				: [];

			$configuracion = $this->sanitizar_configuracion( $datos_crudos );
			update_option( self::OPCION, $configuracion, false );
			$guardado = true;
		}

		$configuracion = $this->obtener_configuracion();
		$boleta_actual = $configuracion['boleta'];
		$opciones_boleta = [
			self::BOLETA_NO_USA         => 'No se usa',
			self::BOLETA_TRANSFERENCIAS => 'Solo transferencias',
			self::BOLETA_TODOS          => 'Todos los pedidos',
		];
		$categorias    = get_terms(
			[
				'taxonomy'   => 'product_cat',
				'hide_empty' => false,
				'orderby'    => 'name',
				'order'      => 'ASC',
			]
		);
		if ( is_wp_error( $categorias ) ) {
			$categorias = [];
		}

		$atributos = wc_get_attribute_taxonomies();
		?>
		<div class="wrap">
			<h1>Gestión – Conector</h1>
			<p>Configura el uso de boleta en los pedidos y elige qué categorías de producto aparecen en el manifiesto de la app de gestión.</p>

			<?php if ( $guardado ) : ?>
				<div class="notice notice-success is-dismissible">
					<p>Ajustes guardados.</p>
				</div>
			<?php endif; ?>

			<form method="post" action="">
				<?php wp_nonce_field( self::NONCE_ACCION, self::NONCE_CAMPO ); ?>

				<h2>Pedidos</h2>
				<table class="form-table" role="presentation">
					<tbody>
						<tr>
							<th scope="row">
								<label for="gestion-conector-boleta">Envío de boleta desde la app</label>
							</th>
							<td>
								<select id="gestion-conector-boleta" name="gestion_conector[boleta]">
									<?php foreach ( $opciones_boleta as $valor => $etiqueta ) : ?>
										<option value="<?php echo esc_attr( $valor ); ?>" <?php selected( $boleta_actual, $valor ); ?>>
											<?php echo esc_html( $etiqueta ); ?>
										</option>
									<?php endforeach; ?>
								</select>
								<p class="description">Define en qué pedidos web se solicita adjuntar la boleta en PDF al despachar.</p>
							</td>
						</tr>
					</tbody>
				</table>

				<h2>Categorías y atributos</h2>

				<?php if ( empty( $categorias ) ) : ?>
					<p>No hay categorías de producto creadas todavía.</p>
				<?php else : ?>
					<table class="widefat striped">
						<thead>
							<tr>
								<th style="width: 110px;">Habilitada</th>
								<th style="width: 240px;">Categoría</th>
								<th>Atributos globales</th>
							</tr>
						</thead>
						<tbody>
							<?php foreach ( $categorias as $categoria ) : ?>
								<?php
								$cat_id     = (int) $categoria->term_id;
								$cat_config = $configuracion['categorias'][ $cat_id ] ?? [
									'habilitada' => false,
									'atributos'  => [],
								];
								$habilitada = ! empty( $cat_config['habilitada'] );
								?>
								<tr>
									<td>
										<label>
											<input
												type="checkbox"
												name="gestion_conector[categorias][<?php echo esc_attr( (string) $cat_id ); ?>][habilitada]"
												value="1"
												<?php checked( $habilitada ); ?>
											/>
											Sí
										</label>
									</td>
									<td>
										<strong><?php echo esc_html( $categoria->name ); ?></strong>
										<br />
										<small>ID: <?php echo esc_html( (string) $cat_id ); ?><?php echo $categoria->parent ? ' · Padre: ' . esc_html( (string) $categoria->parent ) : ''; ?></small>
									</td>
									<td>
										<?php if ( empty( $atributos ) ) : ?>
											<em>No hay atributos globales definidos en WooCommerce.</em>
										<?php else : ?>
											<div style="display: grid; grid-template-columns: repeat(auto-fill, minmax(240px, 1fr)); gap: 6px 16px;">
												<?php foreach ( $atributos as $atributo ) : ?>
													<?php
													$clave       = wc_attribute_taxonomy_name( $atributo->attribute_name );
													$attr_config = $cat_config['atributos'][ $clave ] ?? [
														'activo'      => false,
														'obligatorio' => false,
													];
													$activo      = ! empty( $attr_config['activo'] );
													$obligatorio = ! empty( $attr_config['obligatorio'] );
													$nombre_base = sprintf(
														'gestion_conector[categorias][%d][atributos][%s]',
														$cat_id,
														$clave
													);
													?>
													<div>
														<label>
															<input
																type="checkbox"
																name="<?php echo esc_attr( $nombre_base . '[activo]' ); ?>"
																value="1"
																<?php checked( $activo ); ?>
															/>
															<?php echo esc_html( $atributo->attribute_label ); ?>
														</label>
														<label style="margin-left: 8px; color: #50575e;">
															<input
																type="checkbox"
																name="<?php echo esc_attr( $nombre_base . '[obligatorio]' ); ?>"
																value="1"
																<?php checked( $obligatorio ); ?>
															/>
															Obligatorio
														</label>
													</div>
												<?php endforeach; ?>
											</div>
										<?php endif; ?>
									</td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
				<?php endif; ?>

				<?php submit_button( 'Guardar cambios' ); ?>
			</form>
		</div>
		<?php
	}

	/**
	 * Devuelve las claves de taxonomía (pa_*) de los atributos globales registrados.
	 *
	 * @return list<string>
	 */
	private function obtener_claves_atributos_globales(): array {
		$claves = [];
		foreach ( wc_get_attribute_taxonomies() as $atributo ) {
			$claves[] = wc_attribute_taxonomy_name( $atributo->attribute_name );
		}
		return $claves;
	}
}
