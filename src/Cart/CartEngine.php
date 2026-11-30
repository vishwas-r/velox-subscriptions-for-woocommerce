<?php
/**
 * Mixed-cart and recurring schedule grouping engine.
 *
 * Allows subscription products and regular one-time products in the same cart,
 * adjusts initial checkout pricing for free trials and sign-up fees, and groups
 * recurring items by billing schedule for clean checkout totals.
 *
 * @package VeloX\Subscriptions\Cart
 */

namespace VeloX\Subscriptions\Cart;

use VeloX\Subscriptions\Domain\BillingSchedule;
use VeloX\Subscriptions\Domain\Money;
use VeloX\Subscriptions\Products\ProductTypeRegistrar;

defined( 'ABSPATH' ) || exit;

/**
 * CartEngine class.
 */
class CartEngine {

	/**
	 * Guard flag preventing re-entrant total calculations.
	 *
	 * @var bool
	 */
	protected bool $is_calculating = false;

	/**
	 * Cached recurring groups keyed by schedule signature.
	 *
	 * @var array<string, array<string, mixed>>
	 */
	protected array $recurring_groups = array();

	/**
	 * Register WooCommerce cart and checkout display hooks.
	 */
	public function init(): void {
		add_action( 'woocommerce_before_calculate_totals', array( $this, 'prepare_cart_totals' ), 20 );
		add_filter( 'woocommerce_add_to_cart_validation', array( $this, 'validate_add_to_cart_limits' ), 20, 3 );
		add_filter( 'woocommerce_cart_item_price', array( $this, 'filter_cart_item_price' ), 20, 3 );
		add_filter( 'woocommerce_cart_item_subtotal', array( $this, 'filter_cart_item_subtotal' ), 20, 3 );
		add_action( 'woocommerce_cart_totals_after_order_total', array( $this, 'render_recurring_summary_rows' ) );
		add_action( 'woocommerce_review_order_after_order_total', array( $this, 'render_recurring_summary_rows' ) );
		add_filter( 'woocommerce_coupon_is_valid_for_product', array( $this, 'validate_recurring_coupon' ), 10, 4 );
	}

	/**
	 * Enforce per-product "Limit 1 active subscription per customer" rule before adding to cart.
	 *
	 * @param bool $passed     Validation state.
	 * @param int  $product_id Product ID.
	 * @param int  $quantity   Quantity.
	 * @return bool
	 */
	public function validate_add_to_cart_limits( bool $passed, int $product_id, int $quantity ): bool {
		unset( $quantity );
		if ( ! $passed || ! is_user_logged_in() ) {
			return $passed;
		}
		$product = wc_get_product( $product_id );
		if ( ! $product instanceof \WC_Product ) {
			return $passed;
		}
		if ( 'yes' === $product->get_meta( '_velox_sub_limit_one', true ) && function_exists( 'velox_sub' ) ) {
			$has_active = velox_sub()->repository->customer_has_active_product_subscription( get_current_user_id(), $product_id );
			if ( $has_active ) {
				wc_add_notice(
					__( 'You already have an active subscription for this product (limit 1 per customer).', 'velox-subscriptions-for-woocommerce' ),
					'error'
				);
				return false;
			}
		}
		return $passed;
	}

	/**
	 * Adjust initial cart prices (free trials = 0 + sign-up fee; standard = price + sign-up fee)
	 * and compute grouped recurring schedules.
	 *
	 * @param \WC_Cart $cart WooCommerce cart object.
	 */
	public function prepare_cart_totals( \WC_Cart $cart ): void {
		if ( $this->is_calculating || ( is_admin() && ! defined( 'DOING_AJAX' ) ) ) {
			return;
		}

		$this->is_calculating   = true;
		$this->recurring_groups = array();
		$currency               = get_woocommerce_currency();
		$now_gmt                = gmdate( 'Y-m-d H:i:s' );

		foreach ( $cart->get_cart() as $cart_item_key => $cart_item ) {
			$product = $cart_item['data'] ?? null;
			if ( ! $product instanceof \WC_Product || ! ProductTypeRegistrar::is_subscription_product( $product ) ) {
				continue;
			}

			$terms            = ProductTypeRegistrar::get_product_billing_terms( $product );
			/** @var BillingSchedule $schedule */
			$schedule         = $terms['schedule'];
			$signup_fee_minor = ! empty( $cart_item['velox_sub_resubscribe'] ) ? 0 : (int) $terms['signup_fee_minor'];
			$has_trial        = empty( $cart_item['velox_sub_resubscribe'] ) && $schedule->has_trial();
			$qty              = max( 1, (int) ( $cart_item['quantity'] ?? 1 ) );

			// Preserve original recurring unit price before modifying initial due price.
			if ( ! isset( $cart_item['velox_sub_recurring_unit_minor'] ) ) {
				$recurring_unit_minor = Money::from_major( $product->get_price(), $currency )->get_minor();
				$cart->cart_contents[ $cart_item_key ]['velox_sub_recurring_unit_minor'] = $recurring_unit_minor;
			} else {
				$recurring_unit_minor = (int) $cart_item['velox_sub_recurring_unit_minor'];
			}

			$initial_unit_minor = $has_trial
				? $signup_fee_minor
				: ( $recurring_unit_minor + $signup_fee_minor );

			/**
			 * Filter initial unit price in minor units (used by Pro Billing Sync / Proration).
			 *
			 * @param int             $initial_unit_minor Initial unit price due today.
			 * @param \WC_Product     $product            Product instance.
			 * @param BillingSchedule $schedule           Schedule instance.
			 * @param array           $cart_item          Cart item data.
			 */
			$initial_unit_minor = (int) apply_filters(
				'velox_sub_cart_initial_unit_minor',
				$initial_unit_minor,
				$product,
				$schedule,
				$cart_item
			);

			$product->set_price( Money::from_minor( $initial_unit_minor, $currency )->to_major() );

			// Record recurring schedule group.
			$group_key = $schedule->get_grouping_key();
			if ( ! isset( $this->recurring_groups[ $group_key ] ) ) {
				$dates = $schedule->compute_initial_dates( $now_gmt );
				$this->recurring_groups[ $group_key ] = array(
					'group_key'        => $group_key,
					'schedule'         => $schedule,
					'currency'         => $currency,
					'next_payment_gmt' => $dates['next_payment_gmt'],
					'trial_end_gmt'    => $dates['trial_end_gmt'],
					'end_gmt'          => $dates['end_gmt'],
					'subtotal_minor'   => 0,
					'signup_fee_minor' => 0,
					'items'            => array(),
				);
			}

			$line_recurring_minor                                       = $recurring_unit_minor * $qty;
			$this->recurring_groups[ $group_key ]['subtotal_minor']    += $line_recurring_minor;
			$this->recurring_groups[ $group_key ]['signup_fee_minor']  += $signup_fee_minor * $qty;
			$this->recurring_groups[ $group_key ]['items'][ $cart_item_key ] = array(
				'product_id'       => $product->is_type( 'variation' ) ? $product->get_parent_id() : $product->get_id(),
				'variation_id'     => $product->is_type( 'variation' ) ? $product->get_id() : 0,
				'product_name'     => $product->get_name(),
				'quantity'         => $qty,
				'unit_price_minor' => $recurring_unit_minor,
				'subtotal_minor'   => $line_recurring_minor,
				'signup_fee_minor' => $signup_fee_minor * $qty,
			);
		}

		$this->is_calculating = false;
	}

	/**
	 * Check whether the active cart contains at least one subscription product.
	 *
	 * @return bool
	 */
	public function cart_contains_subscription(): bool {
		if ( ! function_exists( 'WC' ) || ! WC()->cart ) {
			return false;
		}
		foreach ( WC()->cart->get_cart() as $item ) {
			if ( isset( $item['data'] ) && ProductTypeRegistrar::is_subscription_product( $item['data'] ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Return computed recurring groups for the current cart.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public function get_recurring_groups(): array {
		if ( empty( $this->recurring_groups ) && function_exists( 'WC' ) && WC()->cart ) {
			$this->prepare_cart_totals( WC()->cart );
		}
		return $this->recurring_groups;
	}

	/**
	 * Display recurring cadence next to cart item price.
	 *
	 * @param string               $price_html    Default formatted price.
	 * @param array<string, mixed> $cart_item     Cart item array.
	 * @param string               $cart_item_key Cart key.
	 * @return string
	 */
	public function filter_cart_item_price( string $price_html, array $cart_item, string $cart_item_key ): string {
		unset( $cart_item_key );
		$product = $cart_item['data'] ?? null;
		if ( ! $product instanceof \WC_Product || ! ProductTypeRegistrar::is_subscription_product( $product ) ) {
			return $price_html;
		}

		$terms    = ProductTypeRegistrar::get_product_billing_terms( $product );
		$schedule = $terms['schedule'];
		$currency = get_woocommerce_currency();
		$unit     = (int) ( $cart_item['velox_sub_recurring_unit_minor'] ?? Money::from_major( $product->get_price(), $currency )->get_minor() );

		return Money::from_minor( $unit, $currency )->format() . ' / ' . esc_html( ProductTypeRegistrar::human_cycle_text( $schedule ) );
	}

	/**
	 * Clarify cart subtotal when trial or sign-up fee differs from recurring total.
	 *
	 * @param string               $subtotal_html Default formatted subtotal.
	 * @param array<string, mixed> $cart_item     Cart item array.
	 * @param string               $cart_item_key Cart key.
	 * @return string
	 */
	public function filter_cart_item_subtotal( string $subtotal_html, array $cart_item, string $cart_item_key ): string {
		unset( $cart_item_key );
		$product = $cart_item['data'] ?? null;
		if ( ! $product instanceof \WC_Product || ! ProductTypeRegistrar::is_subscription_product( $product ) ) {
			return $subtotal_html;
		}

		$terms    = ProductTypeRegistrar::get_product_billing_terms( $product );
		$schedule = $terms['schedule'];
		if ( $schedule->has_trial() ) {
			$subtotal_html .= '<br><small class="velox-sub-due-note">' . esc_html__( 'Includes free trial', 'velox-subscriptions-for-woocommerce' ) . '</small>';
		}
		return $subtotal_html;
	}

	/**
	 * Output recurring totals rows beneath Order Total in Classic Cart and Checkout.
	 */
	public function render_recurring_summary_rows(): void {
		$groups = $this->get_recurring_groups();
		if ( empty( $groups ) ) {
			return;
		}

		foreach ( $groups as $group ) {
			/** @var BillingSchedule $schedule */
			$schedule = $group['schedule'];
			$money    = Money::from_minor( (int) $group['subtotal_minor'], (string) $group['currency'] );
			$next_ts  = strtotime( (string) $group['next_payment_gmt'] . ' UTC' );
			$next_str = false !== $next_ts ? wp_date( wc_date_format(), $next_ts ) : '';
			?>
			<tr class="velox-sub-recurring-total">
				<th><?php esc_html_e( 'Recurring total', 'velox-subscriptions-for-woocommerce' ); ?></th>
				<td data-title="<?php esc_attr_e( 'Recurring total', 'velox-subscriptions-for-woocommerce' ); ?>">
					<strong><?php echo wp_kses_post( $money->format() ); ?></strong>
					/ <?php echo esc_html( ProductTypeRegistrar::human_cycle_text( $schedule ) ); ?>
					<?php if ( '' !== $next_str ) : ?>
						<br><small>
							<?php
							echo esc_html(
								sprintf(
									/* translators: %s: formatted next renewal date */
									__( 'Next billing: %s', 'velox-subscriptions-for-woocommerce' ),
									$next_str
								)
							);
							?>
						</small>
					<?php endif; ?>
				</td>
			</tr>
			<?php
		}
	}

	/**
	 * Support recurring-only or initial-only coupon scope metadata on WC coupons.
	 *
	 * @param bool        $valid   Whether valid.
	 * @param \WC_Product $product Product instance.
	 * @param \WC_Coupon  $coupon  Coupon instance.
	 * @param array       $values  Cart item values.
	 * @return bool
	 */
	public function validate_recurring_coupon( bool $valid, $product, $coupon, $values ): bool {
		unset( $values );
		if ( ! $valid || ! $coupon instanceof \WC_Coupon ) {
			return $valid;
		}
		$scope = (string) $coupon->get_meta( '_velox_sub_coupon_scope', true );
		if ( 'subscriptions_only' === $scope && ! ProductTypeRegistrar::is_subscription_product( $product ) ) {
			return false;
		}
		return $valid;
	}
}
