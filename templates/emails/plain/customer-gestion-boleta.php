<?php
/**
 * Plantilla de texto plano del correo de boleta del pedido.
 *
 * @package Gestion_Conector
 */

defined( 'ABSPATH' ) || exit;

echo "=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=\n";
echo esc_html( wp_strip_all_tags( $email_heading ) );
echo "\n=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=\n\n";

if ( $order instanceof WC_Order && '' !== $order->get_billing_first_name() ) {
	/* translators: %s: nombre del cliente. */
	echo sprintf( esc_html__( 'Hola %s,', 'gestion-conector' ), esc_html( $order->get_billing_first_name() ) ) . "\n\n";
} else {
	echo esc_html__( 'Hola,', 'gestion-conector' ) . "\n\n";
}

echo esc_html__( 'Adjuntamos la boleta correspondiente a tu pedido en formato PDF.', 'gestion-conector' ) . "\n\n";

do_action( 'woocommerce_email_order_details', $order, $sent_to_admin, $plain_text, $email );

echo "\n----------------------------------------\n\n";

if ( $additional_content ) {
	echo esc_html( wp_strip_all_tags( wptexturize( $additional_content ) ) );
	echo "\n\n----------------------------------------\n\n";
}

echo wp_kses_post( apply_filters( 'woocommerce_email_footer_text', get_option( 'woocommerce_email_footer_text' ) ) );
