<?php
/**
 * Filters available WooCommerce payment gateways when cart contains subscriptions.
 *
 * @package VeloX\Subscriptions\Checkout
 */

namespace VeloX\Subscriptions\Checkout;

use VeloX\Subscriptions\Cart\CartEngine;
use VeloX\Subscriptions\Gateways\GatewayRegistry;

defined( 'ABSPATH' ) || exit;

/**
 * GatewayFilter class.
 */
class GatewayFilter {

	protected CartEngine $cart_engine;
	protected GatewayRegistry $gateway_registry;

	/**
	 * Constructor.
	 *
	 * @param CartEngine      $cart_engine      Cart engine.
	 * @param GatewayRegistry $gateway_registry Gateway registry.
	 */
	public function __construct( CartEngine $cart_engine, GatewayRegistry $gateway_registry ) {
		$this->cart_engine      = $cart_engine;
		$this->gateway_registry = $gateway_registry;
	}

	/**
	 * Attach gateway availability filter.
	 */
	public function init(): void {
		add_filter( 'woocommerce_available_payment_gateways', array( $this, 'filter_gateways' ), 20 );
	}

	/**
	 * When manual renewals are disabled in settings, hide gateways lacking automatic renewal drivers.
	 *
	 * @param array<string, \WC_Payment_Gateway> $gateways Available gateways.
	 * @return array<string, \WC_Payment_Gateway>
	 */
	public function filter_gateways( array $gateways ): array {
		if ( is_admin() && ! defined( 'DOING_AJAX' ) ) {
			return $gateways;
		}

		if ( ! $this->cart_engine->cart_contains_subscription() ) {
			return $gateways;
		}

		$settings             = get_option( 'velox_sub_settings', array() );
		$allow_manual_renewal = ! isset( $settings['allow_manual_renewals'] ) || ! empty( $settings['allow_manual_renewals'] );

		if ( $allow_manual_renewal ) {
			return $gateways;
		}

		$auto_ids = $this->gateway_registry->get_automatic_gateway_ids();
		foreach ( $gateways as $gateway_id => $gateway ) {
			if ( ! in_array( $gateway_id, $auto_ids, true ) ) {
				unset( $gateways[ $gateway_id ] );
			}
		}

		return $gateways;
	}
}
