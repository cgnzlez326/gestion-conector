<?php
/**
 * Ofrece a WordPress las versiones nuevas publicadas en GitHub.
 *
 * @package Gestion_Conector
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Responde a la búsqueda nativa de actualizaciones según la cabecera Update URI del plugin.
 */
class Gestion_Conector_Actualizador {

	private const REPOSITORIO = 'https://github.com/cgnzlez326/gestion-conector';

	/**
	 * Registra el filtro que WordPress llama para los plugins alojados en github.com.
	 */
	public function registrar(): void {
		add_filter( 'update_plugins_github.com', [ $this, 'buscar_actualizacion' ], 10, 3 );
	}

	/**
	 * Informa la última versión publicada. WordPress compara versiones, descarga e instala.
	 *
	 * @param mixed  $actualizacion Respuesta previa del filtro.
	 * @param array  $datos         Cabeceras del plugin consultado.
	 * @param string $archivo       Archivo del plugin consultado.
	 * @return mixed
	 */
	public function buscar_actualizacion( mixed $actualizacion, array $datos, string $archivo ): mixed {
		if ( self::REPOSITORIO !== ( $datos['UpdateURI'] ?? '' ) ) {
			return $actualizacion;
		}

		// En una copia de desarrollo, actualizar borraría el repositorio.
		if ( file_exists( GESTION_CONECTOR_DIR . '.git' ) ) {
			return $actualizacion;
		}

		$respuesta = wp_remote_get( self::REPOSITORIO . '/releases/latest/download/version.json', [ 'timeout' => 10 ] );
		if ( 200 !== wp_remote_retrieve_response_code( $respuesta ) ) {
			return $actualizacion;
		}

		$publicada = json_decode( wp_remote_retrieve_body( $respuesta ), true );
		$version   = is_array( $publicada ) ? ( $publicada['version'] ?? null ) : null;
		if ( ! is_string( $version ) || 1 !== preg_match( '/\A\d+\.\d+\.\d+\z/', $version ) ) {
			return $actualizacion;
		}

		return [
			'slug'         => dirname( $archivo ),
			'version'      => $version,
			'url'          => self::REPOSITORIO,
			'package'      => self::REPOSITORIO . "/releases/download/v{$version}/gestion-conector.zip",
			'requires'     => (string) ( $publicada['requires'] ?? '' ),
			'requires_php' => (string) ( $publicada['requires_php'] ?? '' ),
			'autoupdate'   => true,
		];
	}
}
