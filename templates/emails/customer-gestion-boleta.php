<?php
/**
 * Plantilla HTML del correo de boleta del pedido.
 *
 * @package Gestion_Conector
 */

use Automattic\WooCommerce\Utilities\FeaturesUtil;

defined( 'ABSPATH' ) || exit;

$email_improvements_enabled = class_exists( FeaturesUtil::class ) && FeaturesUtil::feature_is_enabled( 'email_improvements' );

do_action( 'woocommerce_email_header', $email_heading, $email ); ?>

<?php echo $email_improvements_enabled ? '<div class="email-introduction">' : ''; ?>
<p>
<?php
if ( $order instanceof WC_Order && '' !== $order->get_billing_first_name() ) {
	/* translators: %s: nombre del cliente. */
	printf( esc_html__( 'Hola %s,', 'gestion-conector' ), esc_html( $order->get_billing_first_name() ) );
} else {
	esc_html_e( 'Hola,', 'gestion-conector' );
}
?>
</p>
<p><?php esc_html_e( 'Adjuntamos la boleta correspondiente a tu pedido en formato PDF.', 'gestion-conector' ); ?></p>
<?php echo $email_improvements_enabled ? '</div>' : ''; ?>

<?php
do_action( 'woocommerce_email_order_details', $order, $sent_to_admin, $plain_text, $email );

if ( $additional_content ) {
	echo $email_improvements_enabled ? '<table border="0" cellpadding="0" cellspacing="0" width="100%" role="presentation"><tr><td class="email-additional-content">' : '';
	echo wp_kses_post( wpautop( wptexturize( $additional_content ) ) );
	echo $email_improvements_enabled ? '</td></tr></table>' : '';
}

do_action( 'woocommerce_email_footer', $email );
