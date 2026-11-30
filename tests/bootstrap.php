<?php
/**
 * PHPUnit bootstrap for VeloX Subscriptions unit tests.
 *
 * Defines ABSPATH and loads the PSR-4 autoloader without needing a full WP install.
 *
 * @package VeloX\Subscriptions\Tests
 */

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', dirname( __DIR__ ) . '/src/' );
}

if ( ! function_exists( 'esc_html' ) ) {
	function esc_html( string $text ): string {
		return htmlspecialchars( $text, ENT_QUOTES, 'UTF-8' );
	}
}

if ( ! function_exists( 'wp_parse_url' ) ) {
	function wp_parse_url( string $url, int $component = -1 ) {
		return parse_url( $url, $component );
	}
}

spl_autoload_register(
	static function ( string $class ): void {
		$prefix   = 'VeloX\\Subscriptions\\';
		$base_dir = dirname( __DIR__ ) . '/src/';
		$len      = strlen( $prefix );

		if ( strncmp( $prefix, $class, $len ) !== 0 ) {
			return;
		}

		$relative = substr( $class, $len );
		$file     = $base_dir . str_replace( '\\', '/', $relative ) . '.php';
		if ( file_exists( $file ) ) {
			require_once $file;
		}
	}
);
