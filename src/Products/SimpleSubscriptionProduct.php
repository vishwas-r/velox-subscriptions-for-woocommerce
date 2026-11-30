<?php
/**
 * Simple Subscription WooCommerce product type.
 *
 * Extends WC_Product_Simple so standard WooCommerce stock, tax, shipping,
 * virtual, and downloadable behaviors work natively.
 *
 * @package VeloX\Subscriptions\Products
 */

namespace VeloX\Subscriptions\Products;

use VeloX\Subscriptions\Domain\BillingSchedule;
use VeloX\Subscriptions\Domain\Money;

defined( 'ABSPATH' ) || exit;

/**
 * SimpleSubscriptionProduct class.
 */
class SimpleSubscriptionProduct extends \WC_Product_Simple {

	/**
	 * Return custom product type slug.
	 *
	 * @return string
	 */
	public function get_type(): string {
		return ProductTypeRegistrar::TYPE_SIMPLE;
	}

	/**
	 * Build BillingSchedule from product meta.
	 *
	 * @return BillingSchedule
	 */
	public function get_velox_schedule(): BillingSchedule {
		return new BillingSchedule(
			(string) $this->get_meta( '_velox_sub_period', true ) ?: 'month',
			max( 1, (int) $this->get_meta( '_velox_sub_interval', true ) ),
			max( 0, (int) $this->get_meta( '_velox_sub_length', true ) ),
			(string) $this->get_meta( '_velox_sub_trial_period', true ),
			max( 0, (int) $this->get_meta( '_velox_sub_trial_length', true ) )
		);
	}

	/**
	 * Get one-time sign-up fee in minor units.
	 *
	 * @param string $currency Store/active currency.
	 * @return int
	 */
	public function get_velox_signup_fee_minor( string $currency = '' ): int {
		$code = $currency ?: get_woocommerce_currency();
		$raw  = $this->get_meta( '_velox_sub_signup_fee', true );
		return Money::from_major( $raw, $code )->get_minor();
	}

	/**
	 * Custom Add-to-Cart button label.
	 *
	 * @return string
	 */
	public function single_add_to_cart_text(): string {
		$settings = get_option( 'velox_sub_settings', array() );
		$custom   = ! empty( $settings['add_to_cart_label'] ) ? (string) $settings['add_to_cart_label'] : __( 'Subscribe now', 'velox-subscriptions-for-woocommerce' );
		return (string) apply_filters(
			'velox_sub_single_add_to_cart_text',
			$custom,
			$this
		);
	}
}
