<?php
/**
 * Plugin Name: Gestión – Conector
 * Description: Expone la configuración de la tienda y registra ventas en local como pedidos de WooCommerce para la app de gestión.
 * Version: 0.1.4
 * Author: Gestión
 * Requires at least: 6.5
 * Requires PHP: 8.2
 * Requires Plugins: woocommerce
 * Text Domain: gestion-conector
 * Update URI: https://github.com/cgnzlez326/gestion-conector
 *
 * @package Gestion_Conector
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'GESTION_CONECTOR_VERSION', '0.1.4' );
define( 'GESTION_CONECTOR_FILE', __FILE__ );
define( 'GESTION_CONECTOR_DIR', plugin_dir_path( __FILE__ ) );

require_once GESTION_CONECTOR_DIR . 'includes/class-actualizador.php';
require_once GESTION_CONECTOR_DIR . 'includes/class-ajustes.php';
require_once GESTION_CONECTOR_DIR . 'includes/class-alcance-rest.php';
require_once GESTION_CONECTOR_DIR . 'includes/class-rest-api.php';
require_once GESTION_CONECTOR_DIR . 'includes/class-pedidos.php';

/**
 * Declara compatibilidad con HPOS (Custom Order Tables) de WooCommerce.
 */
add_action(
	'before_woocommerce_init',
	static function (): void {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility(
				'custom_order_tables',
				GESTION_CONECTOR_FILE,
				true
			);
		}
	}
);

// Fuera de plugins_loaded: debe poder actualizarse aunque WooCommerce esté inactivo.
( new Gestion_Conector_Actualizador() )->registrar();

/**
 * Inicializa el plugin cuando WooCommerce está activo.
 */
add_action(
	'plugins_loaded',
	static function (): void {
		if ( ! class_exists( 'WooCommerce' ) ) {
			add_action(
				'admin_notices',
				static function (): void {
					echo '<div class="notice notice-error"><p>';
					echo esc_html__( 'Gestión – Conector requiere WooCommerce activo para funcionar.', 'gestion-conector' );
					echo '</p></div>';
				}
			);
			return;
		}

		$ajustes      = new Gestion_Conector_Ajustes();
		$alcance_rest = new Gestion_Conector_Alcance_Rest();
		$rest_api     = new Gestion_Conector_Rest_Api( $ajustes );
		$pedidos      = new Gestion_Conector_Pedidos( $rest_api, $ajustes );

		$ajustes->registrar();
		$alcance_rest->registrar();
		$rest_api->registrar();
		$pedidos->registrar();

		add_filter(
			'woocommerce_email_classes',
			static function ( array $emails ): array {
				if ( ! class_exists( 'Gestion_Conector_Email_Boleta', false ) ) {
					require_once GESTION_CONECTOR_DIR . 'includes/class-email-boleta.php';
				}
				$emails['Gestion_Conector_Email_Boleta'] = new Gestion_Conector_Email_Boleta();
				return $emails;
			}
		);
	}
);
