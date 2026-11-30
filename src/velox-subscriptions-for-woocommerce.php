<?php
/**
 * Plugin Name:          VeloX - Subscriptions for WooCommerce
 * Plugin URI:           https://veloxsoft.net/products/subscriptions/
 * Description:          Modern, high-performance recurring billing and subscription management for WooCommerce. Supports simple and variable subscriptions, trials, mixed carts, customer self-service, HPOS, and Checkout Blocks.
 * Version:              1.0.0
 * Requires at least:    6.2
 * Requires PHP:         7.4
 * Author:               Vishwas R
 * Author URI:           https://vishwas.me/
 * License:              GPL v2 or later
 * License URI:          https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:          velox-subscriptions-for-woocommerce
 * Domain Path:          /languages
 * Requires Plugins:     woocommerce
 * WC requires at least: 7.5
 * WC tested up to:      11.3
 *
 * @package VeloX\Subscriptions
 */

use VeloX\Subscriptions\Data\Schema;
use VeloX\Subscriptions\Plugin;

defined( 'ABSPATH' ) || exit;

define( 'VELOX_SUB_VERSION', '1.0.0' );
define( 'VELOX_SUB_DB_VERSION', '1.0.0' );
define( 'VELOX_SUB_PLUGIN_FILE', __FILE__ );
define( 'VELOX_SUB_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'VELOX_SUB_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
define( 'VELOX_SUB_PLUGIN_BASENAME', plugin_basename( __FILE__ ) );

/**
 * Built-in PSR-4 autoloader for VeloX\Subscriptions\ namespace.
 * Enables zero-dependency execution without running Composer in production.
 */
spl_autoload_register(
	static function ( string $class ): void {
		$prefix   = 'VeloX\\Subscriptions\\';
		$base_dir = VELOX_SUB_PLUGIN_DIR;
		$len      = strlen( $prefix );

		if ( strncmp( $prefix, $class, $len ) !== 0 ) {
			return;
		}

		$relative_class = substr( $class, $len );
		$file           = $base_dir . str_replace( '\\', '/', $relative_class ) . '.php';

		if ( file_exists( $file ) ) {
			require_once $file;
		}
	}
);

if ( file_exists( VELOX_SUB_PLUGIN_DIR . 'vendor/autoload.php' ) ) {
	require_once VELOX_SUB_PLUGIN_DIR . 'vendor/autoload.php';
} elseif ( file_exists( dirname( VELOX_SUB_PLUGIN_DIR ) . '/vendor/autoload.php' ) ) {
	require_once dirname( VELOX_SUB_PLUGIN_DIR ) . '/vendor/autoload.php';
}

/**
 * Declare High-Performance Order Storage (HPOS) and Cart/Checkout Blocks compatibility.
 */
add_action(
	'before_woocommerce_init',
	static function (): void {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', VELOX_SUB_PLUGIN_FILE, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', VELOX_SUB_PLUGIN_FILE, true );
		}
	}
);

/**
 * Plugin activation routine: install database tables and schedule endpoint flush.
 */
register_activation_hook(
	VELOX_SUB_PLUGIN_FILE,
	static function (): void {
		Schema::install();
		update_option( 'velox_sub_flush_rewrite_rules', '1', false );
	}
);

/**
 * Plugin deactivation routine: unschedule background health checks while preserving data.
 */
register_deactivation_hook(
	VELOX_SUB_PLUGIN_FILE,
	static function (): void {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( 'velox_sub_health_watchdog' );
		}
	}
);

if ( ! function_exists( 'velox_sub' ) ) {
	/**
	 * Main plugin instance accessor.
	 *
	 * @return Plugin
	 */
	function velox_sub(): Plugin {
		return Plugin::instance();
	}
}

/**
 * Initialize VeloX Subscriptions after plugins load.
 */
add_action(
	'plugins_loaded',
	static function (): void {
		if ( ! class_exists( 'WooCommerce' ) ) {
			add_action(
				'admin_notices',
				static function (): void {
					?>
					<div class="notice notice-error">
						<p>
							<?php
							echo esc_html__(
								'VeloX - Subscriptions for WooCommerce requires WooCommerce to be installed and active.', 'velox-subscriptions-for-woocommerce' );
							?>
						</p>
					</div>
					<?php
				}
			);
			return;
		}

		Schema::maybe_upgrade();
		velox_sub()->boot();
	},
	15
);
