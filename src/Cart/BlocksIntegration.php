<?php
/**
 * WooCommerce Cart & Checkout Blocks (Store API) integration.
 *
 * Exposes recurring cart schedule data to Store API so block-based themes
 * and payment gateways receive structured recurring metadata.
 *
 * @package VeloX\Subscriptions\Cart
 */

namespace VeloX\Subscriptions\Cart;

use Automattic\WooCommerce\StoreApi\Schemas\V1\CartSchema;
use VeloX\Subscriptions\Domain\BillingSchedule;
use VeloX\Subscriptions\Domain\Money;
use VeloX\Subscriptions\Products\ProductTypeRegistrar;

defined( 'ABSPATH' ) || exit;

/**
 * BlocksIntegration class.
 */
class BlocksIntegration {

	/**
	 * Cart engine service.
	 *
	 * @var CartEngine
	 */
	protected CartEngine $cart_engine;

	/**
	 * Constructor.
	 *
	 * @param CartEngine $cart_engine Cart engine.
	 */
	public function __construct( CartEngine $cart_engine ) {
		$this->cart_engine = $cart_engine;
	}

	/**
	 * Register Store API extensions when WooCommerce Blocks initializes.
	 */
	public function init(): void {
		add_action( 'woocommerce_blocks_loaded', array( $this, 'register_store_api_extensions' ) );
	}

	/**
	 * Extend Store API cart endpoint with VeloX recurring schedule summaries.
	 */
	public function register_store_api_extensions(): void {
		if ( ! function_exists( 'woocommerce_store_api_register_endpoint_data' ) || ! class_exists( CartSchema::class ) ) {
			return;
		}

		woocommerce_store_api_register_endpoint_data(
			array(
				'endpoint'        => CartSchema::IDENTIFIER,
				'namespace'       => 'velox_subscriptions',
				'data_callback'   => array( $this, 'get_cart_extension_data' ),
				'schema_callback' => array( $this, 'get_cart_extension_schema' ),
				'schema_type'     => ARRAY_A,
			)
		);
	}

	/**
	 * Provide recurring totals payload for the Store API cart response.
	 *
	 * @return array<string, mixed>
	 */
	public function get_cart_extension_data(): array {
		$groups  = $this->cart_engine->get_recurring_groups();
		$payload = array();

		foreach ( $groups as $group ) {
			/** @var BillingSchedule $schedule */
			$schedule = $group['schedule'];
			$money    = Money::from_minor( (int) $group['subtotal_minor'], (string) $group['currency'] );

			$payload[] = array(
				'group_key'        => (string) $group['group_key'],
				'period'           => $schedule->get_period(),
				'interval'         => $schedule->get_interval(),
				'cycle_label'      => ProductTypeRegistrar::human_cycle_text( $schedule ),
				'recurring_minor'  => $money->get_minor(),
				'recurring_string' => $money->to_major_string(),
				'currency'         => $money->get_currency(),
				'next_payment_gmt' => (string) $group['next_payment_gmt'],
			);
		}

		return array(
			'has_subscription' => ! empty( $payload ),
			'recurring_groups' => $payload,
		);
	}

	/**
	 * JSON Schema for Store API cart extension.
	 *
	 * @return array<string, mixed>
	 */
	public function get_cart_extension_schema(): array {
		return array(
			'has_subscription' => array(
				'description' => __( 'Whether the cart contains recurring subscription items.', 'velox-subscriptions-for-woocommerce' ),
				'type'        => 'boolean',
				'readonly'    => true,
			),
			'recurring_groups' => array(
				'description' => __( 'Grouped recurring billing schedules in the cart.', 'velox-subscriptions-for-woocommerce' ),
				'type'        => 'array',
				'readonly'    => true,
			),
		);
	}
}
