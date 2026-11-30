<?php
/**
 * Registers VeloX subscription product types, data stores, price formatting,
 * and helper lookups across WooCommerce.
 *
 * @package VeloX\Subscriptions\Products
 */

namespace VeloX\Subscriptions\Products;

use VeloX\Subscriptions\Domain\BillingSchedule;
use VeloX\Subscriptions\Domain\Money;

defined( 'ABSPATH' ) || exit;

/**
 * ProductTypeRegistrar class.
 */
class ProductTypeRegistrar {

	public const TYPE_SIMPLE   = 'velox_subscription';
	public const TYPE_VARIABLE = 'velox_variable_subscription';

	/**
	 * Register WooCommerce product hooks.
	 */
	public function init(): void {
		add_filter( 'product_type_selector', array( $this, 'register_product_types' ) );
		add_filter( 'woocommerce_product_class', array( $this, 'resolve_product_class' ), 10, 2 );
		add_filter( 'woocommerce_data_stores', array( $this, 'register_variable_data_store' ) );
		add_filter( 'woocommerce_add_to_cart_handler', array( $this, 'resolve_add_to_cart_handler' ), 10, 2 );
		add_action( 'woocommerce_' . self::TYPE_SIMPLE . '_add_to_cart', 'woocommerce_simple_add_to_cart', 30 );
		add_action( 'woocommerce_' . self::TYPE_VARIABLE . '_add_to_cart', 'woocommerce_variable_add_to_cart', 30 );
		add_filter( 'woocommerce_get_price_html', array( $this, 'format_subscription_price_html' ), 20, 2 );
	}

	/**
	 * Add Simple & Variable Subscription options to the WooCommerce Product Type dropdown.
	 *
	 * @param array<string, string> $types Existing product types.
	 * @return array<string, string>
	 */
	public function register_product_types( array $types ): array {
		$types[ self::TYPE_SIMPLE ]   = __( 'VeloX Simple Subscription', 'velox-subscriptions-for-woocommerce' );
		$types[ self::TYPE_VARIABLE ] = __( 'VeloX Variable Subscription', 'velox-subscriptions-for-woocommerce' );
		return $types;
	}

	/**
	 * Map product type slugs to VeloX product classes.
	 *
	 * @param string $classname    Default class name.
	 * @param string $product_type Product type slug.
	 * @return string
	 */
	public function resolve_product_class( string $classname, string $product_type ): string {
		if ( self::TYPE_SIMPLE === $product_type ) {
			return SimpleSubscriptionProduct::class;
		}
		if ( self::TYPE_VARIABLE === $product_type ) {
			return VariableSubscriptionProduct::class;
		}
		return $classname;
	}

	/**
	 * Map variable subscription product data store to WooCommerce's variable CPT data store.
	 *
	 * @param array<string, string> $stores Registered data stores.
	 * @return array<string, string>
	 */
	public function register_variable_data_store( array $stores ): array {
		$stores[ 'product-' . self::TYPE_VARIABLE ] = 'WC_Product_Variable_Data_Store_CPT';
		return $stores;
	}

	/**
	 * Use WooCommerce's native variable add-to-cart handler for variable subscriptions.
	 *
	 * @param string $handler Add-to-cart handler name.
	 * @param mixed  $product WooCommerce product instance.
	 * @return string
	 */
	public function resolve_add_to_cart_handler( string $handler, $product ): string {
		if ( $product instanceof \WC_Product && self::TYPE_VARIABLE === $product->get_type() ) {
			return 'variable';
		}
		return $handler;
	}

	/**
	 * Check whether a product (or variation belonging to a variable subscription) is recurring.
	 *
	 * @param mixed $product Product object or ID.
	 * @return bool
	 */
	public static function is_subscription_product( $product ): bool {
		if ( is_numeric( $product ) ) {
			$product = wc_get_product( absint( $product ) );
		}
		if ( ! $product instanceof \WC_Product ) {
			return false;
		}

		if ( in_array( $product->get_type(), array( self::TYPE_SIMPLE, self::TYPE_VARIABLE ), true ) ) {
			return true;
		}

		if ( $product->is_type( 'variation' ) ) {
			$parent = wc_get_product( $product->get_parent_id() );
			return $parent instanceof \WC_Product && self::TYPE_VARIABLE === $parent->get_type();
		}

		return (bool) apply_filters( 'velox_sub_is_subscription_product', false, $product );
	}

	/**
	 * Resolve BillingSchedule and sign-up fee for any subscription product or variation.
	 *
	 * @param \WC_Product $product Product or variation.
	 * @return array{schedule: BillingSchedule, signup_fee_minor: int}
	 */
	public static function get_product_billing_terms( \WC_Product $product ): array {
		$currency = get_woocommerce_currency();
		$period   = (string) $product->get_meta( '_velox_sub_period', true );
		$interval = (int) $product->get_meta( '_velox_sub_interval', true );
		$length   = (int) $product->get_meta( '_velox_sub_length', true );
		$t_period = (string) $product->get_meta( '_velox_sub_trial_period', true );
		$t_length = (int) $product->get_meta( '_velox_sub_trial_length', true );
		$fee_raw  = $product->get_meta( '_velox_sub_signup_fee', true );

		$schedule = new BillingSchedule(
			$period ?: 'month',
			max( 1, $interval ),
			max( 0, $length ),
			$t_period,
			max( 0, $t_length )
		);

		$terms = array(
			'schedule'         => $schedule,
			'signup_fee_minor' => Money::from_major( $fee_raw, $currency )->get_minor(),
		);

		return (array) apply_filters( 'velox_sub_product_billing_terms', $terms, $product );
	}

	/**
	 * Append billing cadence, trial, and sign-up fee details to WooCommerce price HTML.
	 *
	 * @param string      $price_html Existing price HTML.
	 * @param \WC_Product $product    Product object.
	 * @return string
	 */
	public function format_subscription_price_html( string $price_html, $product ): string {
		if ( ! $product instanceof \WC_Product || ! self::is_subscription_product( $product ) ) {
			return $price_html;
		}

		if ( self::TYPE_VARIABLE === $product->get_type() ) {
			return $price_html;
		}

		$terms    = self::get_product_billing_terms( $product );
		$schedule = $terms['schedule'];
		$fee      = (int) $terms['signup_fee_minor'];
		$currency = get_woocommerce_currency();

		$suffix = ' <span class="velox-sub-billing-period">/ ' . esc_html( self::human_cycle_text( $schedule ) ) . '</span>';

		$extras = array();
		if ( $schedule->has_trial() ) {
			$extras[] = sprintf(
				/* translators: 1: trial length, 2: trial unit */
				esc_html__( '%1$d-%2$s free trial', 'velox-subscriptions-for-woocommerce' ),
				$schedule->get_trial_length(),
				esc_html( $schedule->get_trial_period() )
			);
		}
		if ( $fee > 0 ) {
			$extras[] = sprintf(
				/* translators: %s: formatted sign-up fee */
				esc_html__( '+ %s sign-up fee', 'velox-subscriptions-for-woocommerce' ),
				wp_kses_post( Money::from_minor( $fee, $currency )->format() )
			);
		}

		if ( ! empty( $extras ) ) {
			$suffix .= ' <small class="velox-sub-price-extras">(' . implode( ', ', $extras ) . ')</small>';
		}

		return $price_html . $suffix;
	}

	/**
	 * Localized interval text for product cards and checkout summaries.
	 *
	 * @param BillingSchedule $schedule Schedule object.
	 * @return string
	 */
	public static function human_cycle_text( BillingSchedule $schedule ): string {
		$interval = $schedule->get_interval();
		switch ( $schedule->get_period() ) {
			case 'day':
				return 1 === $interval
					? __( 'day', 'velox-subscriptions-for-woocommerce' )
					/* translators: %d: number of days */
					: sprintf( _n( '%d day', '%d days', $interval, 'velox-subscriptions-for-woocommerce' ), $interval );
			case 'week':
				return 1 === $interval
					? __( 'week', 'velox-subscriptions-for-woocommerce' )
					/* translators: %d: number of weeks */
					: sprintf( _n( '%d week', '%d weeks', $interval, 'velox-subscriptions-for-woocommerce' ), $interval );
			case 'year':
				return 1 === $interval
					? __( 'year', 'velox-subscriptions-for-woocommerce' )
					/* translators: %d: number of years */
					: sprintf( _n( '%d year', '%d years', $interval, 'velox-subscriptions-for-woocommerce' ), $interval );
			case 'month':
			default:
				return 1 === $interval
					? __( 'month', 'velox-subscriptions-for-woocommerce' )
					/* translators: %d: number of months */
					: sprintf( _n( '%d month', '%d months', $interval, 'velox-subscriptions-for-woocommerce' ), $interval );
		}
	}
}
