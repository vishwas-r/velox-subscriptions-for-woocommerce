<?php
/**
 * Variable Subscription WooCommerce product type.
 *
 * Extends WC_Product_Variable so WooCommerce variation attributes, swatches,
 * and variation data store work cleanly.
 *
 * @package VeloX\Subscriptions\Products
 */

namespace VeloX\Subscriptions\Products;

defined( 'ABSPATH' ) || exit;

/**
 * VariableSubscriptionProduct class.
 */
class VariableSubscriptionProduct extends \WC_Product_Variable {

	/**
	 * Return custom product type slug.
	 *
	 * @return string
	 */
	public function get_type(): string {
		return ProductTypeRegistrar::TYPE_VARIABLE;
	}

	/**
	 * Custom Add-to-Cart button label on archive cards.
	 *
	 * @return string
	 */
	public function add_to_cart_text(): string {
		return (string) apply_filters(
			'velox_sub_variable_add_to_cart_text',
			__( 'Select plan', 'velox-subscriptions-for-woocommerce' ),
			$this
		);
	}
}
