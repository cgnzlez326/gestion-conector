<?php
/**
 * Correo de envío de boleta en PDF al cliente.
 *
 * @package Gestion_Conector
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Clase WC_Email para enviar la boleta del pedido como PDF adjunto.
 */
class Gestion_Conector_Email_Boleta extends WC_Email {

	/**
	 * Ruta temporal del archivo PDF a adjuntar en el envío actual.
	 */
	private string $ruta_adjunto = '';

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->id             = 'gestion_conector_boleta';
		$this->customer_email = true;
		$this->title          = __( 'Boleta del pedido (Gestión)', 'gestion-conector' );
		$this->description    = __( 'Se envía al cliente con la boleta en PDF adjunta desde la app de gestión cuando se envía o reemplaza por separado, o como respaldo si no se adjuntó al correo de cierre.', 'gestion-conector' );
		$this->template_base  = GESTION_CONECTOR_DIR . 'templates/';
		$this->template_html  = 'emails/customer-gestion-boleta.php';
		$this->template_plain = 'emails/plain/customer-gestion-boleta.php';
		$this->placeholders   = [
			'{order_date}'   => '',
			'{order_number}' => '',
		];

		parent::__construct();
	}

	/**
	 * Envía el correo con la boleta PDF adjunta al cliente del pedido.
	 *
	 * @param WC_Order $order    Pedido de WooCommerce.
	 * @param string   $ruta_pdf Ruta legible del archivo PDF temporal.
	 * @return bool True si WooCommerce/wp_mail reportó envío exitoso; false en caso contrario.
	 */
	public function enviar( WC_Order $order, string $ruta_pdf ): bool {
		$this->setup_locale();

		$this->object                         = $order;
		$this->recipient                      = $order->get_billing_email();
		$this->placeholders['{order_date}']   = wc_format_datetime( $order->get_date_created() );
		$this->placeholders['{order_number}'] = $order->get_order_number();
		$this->ruta_adjunto                   = $ruta_pdf;

		$enviado = false;

		try {
			if ( $this->is_enabled() && '' !== trim( (string) $this->get_recipient() ) && is_readable( $ruta_pdf ) ) {
				$enviado = (bool) $this->send(
					$this->get_recipient(),
					$this->get_subject(),
					$this->get_content(),
					$this->get_headers(),
					$this->get_attachments()
				);
			}
		} finally {
			$this->ruta_adjunto = '';
			$this->restore_locale();
		}

		return $enviado;
	}

	/**
	 * Incluye el PDF temporal en los adjuntos del correo.
	 *
	 * @return array<int, string>
	 */
	public function get_attachments(): array {
		$adjuntos = parent::get_attachments();
		if ( ! is_array( $adjuntos ) ) {
			$adjuntos = [];
		}

		if ( '' !== $this->ruta_adjunto && is_readable( $this->ruta_adjunto ) ) {
			$adjuntos[] = $this->ruta_adjunto;
		}

		return $adjuntos;
	}

	/**
	 * Asunto por defecto.
	 *
	 * @return string
	 */
	public function get_default_subject(): string {
		return __( 'Boleta de tu pedido #{order_number} en {site_title}', 'gestion-conector' );
	}

	/**
	 * Encabezado por defecto.
	 *
	 * @return string
	 */
	public function get_default_heading(): string {
		return __( 'Boleta de tu pedido', 'gestion-conector' );
	}

	/**
	 * Contenido adicional por defecto.
	 *
	 * @return string
	 */
	public function get_default_additional_content(): string {
		return __( 'Gracias por comprar en {site_title}.', 'gestion-conector' );
	}

	/**
	 * Contenido HTML del correo.
	 *
	 * @return string
	 */
	public function get_content_html(): string {
		return wc_get_template_html(
			$this->template_html,
			[
				'order'              => $this->object,
				'email_heading'      => $this->get_heading(),
				'additional_content' => $this->get_additional_content(),
				'sent_to_admin'      => false,
				'plain_text'         => false,
				'email'              => $this,
			],
			'',
			$this->template_base
		);
	}

	/**
	 * Contenido en texto plano del correo.
	 *
	 * @return string
	 */
	public function get_content_plain(): string {
		return wc_get_template_html(
			$this->template_plain,
			[
				'order'              => $this->object,
				'email_heading'      => $this->get_heading(),
				'additional_content' => $this->get_additional_content(),
				'sent_to_admin'      => false,
				'plain_text'         => true,
				'email'              => $this,
			],
			'',
			$this->template_base
		);
	}
}
