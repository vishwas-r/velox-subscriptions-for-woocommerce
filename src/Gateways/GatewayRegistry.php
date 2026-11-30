<?php
/**
 * Registry of payment gateway recurring drivers.
 *
 * @package VeloX\Subscriptions\Gateways
 */

namespace VeloX\Subscriptions\Gateways;

defined( 'ABSPATH' ) || exit;

/**
 * GatewayRegistry class.
 */
class GatewayRegistry {

	/**
	 * Registered drivers keyed by WooCommerce gateway ID.
	 *
	 * @var array<string, GatewayDriverInterface>
	 */
	protected array $drivers = array();

	/**
	 * Fallback driver for manual / offline gateways.
	 *
	 * @var ManualDriver
	 */
	protected ManualDriver $manual_driver;

	/**
	 * Register built-in Free drivers and allow Pro/extensions to register more.
	 */
	public function init(): void {
		$this->manual_driver = new ManualDriver();
		$this->register( new StripeDriver() );
		$this->register( new PayPalPaymentsDriver() );

		/**
		 * Allow Pro add-on or third-party integrations to register gateway drivers.
		 *
		 * @param GatewayRegistry $registry Registry instance.
		 */
		do_action( 'velox_sub_register_gateway_drivers', $this );
	}

	/**
	 * Register a gateway driver.
	 *
	 * @param GatewayDriverInterface $driver Driver instance.
	 */
	public function register( GatewayDriverInterface $driver ): void {
		$this->drivers[ $driver->get_gateway_id() ] = $driver;
	}

	/**
	 * Resolve driver for a WooCommerce gateway ID, falling back to ManualDriver.
	 *
	 * @param string $gateway_id Gateway ID.
	 * @return GatewayDriverInterface
	 */
	public function resolve( string $gateway_id ): GatewayDriverInterface {
		return $this->drivers[ $gateway_id ] ?? $this->manual_driver;
	}

	/**
	 * Check whether a gateway supports automatic off-session renewals.
	 *
	 * @param string $gateway_id Gateway ID.
	 * @return bool
	 */
	public function supports_automatic( string $gateway_id ): bool {
		return isset( $this->drivers[ $gateway_id ] ) && $this->drivers[ $gateway_id ]->supports_automatic_renewals();
	}

	/**
	 * List all registered automatic gateway IDs.
	 *
	 * @return string[]
	 */
	public function get_automatic_gateway_ids(): array {
		$ids = array();
		foreach ( $this->drivers as $id => $driver ) {
			if ( $driver->supports_automatic_renewals() ) {
				$ids[] = $id;
			}
		}
		return $ids;
	}
}
