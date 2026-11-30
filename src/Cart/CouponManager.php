<?php
/**
 * Advanced Subscription Coupon Rules: Sign-up fee discounts, recurring-only scope,
 * and N-cycle recurring coupon limits (e.g., 50% off for first 3 renewals).
 *
 * @package VeloX\Subscriptions\Cart
 */

namespace VeloX\Subscriptions\Cart;

use VeloX\Subscriptions\Domain\Money;
use VeloX\Subscriptions\Domain\Subscription;
use VeloX\Subscriptions\Products\ProductTypeRegistrar;

defined( 'ABSPATH' ) || exit;

/**
 * CouponManager class.
 */
class CouponManager {

	/**
	 * Register WooCommerce coupon admin fields and renewal coupon enforcement hooks.
	 */
	public function init(): void {
		add_action( 'woocommerce_coupon_options', array( $this, 'render_coupon_fields' ), 10, 2 );
		add_action( 'woocommerce_coupon_options_save', array( $this, 'save_coupon_fields' ), 10, 2 );
		add_filter( 'woocommerce_coupon_get_discount_amount', array( $this, 'calculate_subscription_discount' ), 20, 5 );
		add_action( 'velox_sub_before_create_subscription', array( $this, 'capture_applied_coupons' ), 12, 2 );
		add_action( 'velox_sub_renewal_payment_succeeded', array( $this, 'decrement_coupon_cycles' ), 10, 2 );
	}

	/**
	 * Render VeloX Subscription coupon options in Marketing -> Coupons.
	 *
	 * @param int        $coupon_id Coupon post ID.
	 * @param \WC_Coupon $coupon    Coupon instance.
	 */
	public function render_coupon_fields( int $coupon_id, $coupon ): void {
		if ( ! $coupon instanceof \WC_Coupon ) {
			return;
		}
		unset( $coupon_id );

		$scope  = (string) $coupon->get_meta( '_velox_sub_coupon_scope', true ) ?: 'all';
		$cycles = absint( $coupon->get_meta( '_velox_sub_coupon_cycles', true ) );

		echo '<div class="options_group">';
		woocommerce_wp_select(
			array(
				'id'      => '_velox_sub_coupon_scope',
				'label'   => __( 'VeloX Subscription Scope', 'velox-subscriptions-for-woocommerce' ),
				'value'   => $scope,
				'options' => array(
					'all'                 => __( 'Standard WooCommerce behavior', 'velox-subscriptions-for-woocommerce' ),
					'subscriptions_only'  => __( 'Subscriptions only (initial + recurring)', 'velox-subscriptions-for-woocommerce' ),
					'initial_only'        => __( 'Initial / Sign-up payment only', 'velox-subscriptions-for-woocommerce' ),
					'recurring_only'      => __( 'Recurring renewals (optional cycle limit)', 'velox-subscriptions-for-woocommerce' ),
				),
			)
		);
		woocommerce_wp_text_input(
			array(
				'id'                => '_velox_sub_coupon_cycles',
				'label'             => __( 'Limit recurring cycles (0 = unlimited)', 'velox-subscriptions-for-woocommerce' ),
				'type'              => 'number',
				'value'             => (string) $cycles,
				'custom_attributes' => array(
					'min'  => '0',
					'step' => '1',
				),
				'desc_tip'          => true,
				'description'       => __( 'Apply recurring discount for up to N renewal cycles (e.g., 3 for first 3 months).', 'velox-subscriptions-for-woocommerce' ),
			)
		);
		echo '</div>';
	}

	/**
	 * Save VeloX coupon fields.
	 *
	 * @param int        $post_id Coupon ID.
	 * @param \WC_Coupon $coupon  Coupon object.
	 */
	public function save_coupon_fields( int $post_id, $coupon ): void {
		if ( ! $coupon instanceof \WC_Coupon ) {
			return;
		}
		unset( $post_id );

		// WooCommerce validates coupon admin nonce before firing woocommerce_coupon_options_save.
		// phpcs:disable WordPress.Security.NonceVerification.Missing
		$scope  = isset( $_POST['_velox_sub_coupon_scope'] ) ? sanitize_key( wp_unslash( $_POST['_velox_sub_coupon_scope'] ) ) : 'all';
		$cycles = isset( $_POST['_velox_sub_coupon_cycles'] ) ? absint( wp_unslash( $_POST['_velox_sub_coupon_cycles'] ) ) : 0;
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		$allowed_scopes = array( 'all', 'subscriptions_only', 'initial_only', 'recurring_only' );
		if ( ! in_array( $scope, $allowed_scopes, true ) ) {
			$scope = 'all';
		}

		$coupon->update_meta_data( '_velox_sub_coupon_scope', $scope );
		$coupon->update_meta_data( '_velox_sub_coupon_cycles', $cycles );
		$coupon->save();
	}

	/**
	 * Enforce recurring_only vs initial_only discount amounts during cart calculation.
	 *
	 * @param float|int            $discount           Calculated discount.
	 * @param float|int            $discounting_amount Line amount.
	 * @param array<string, mixed> $cart_item          Cart item data.
	 * @param bool                 $single             Single item flag.
	 * @param \WC_Coupon           $coupon             Coupon object.
	 * @return float|int
	 */
	public function calculate_subscription_discount( $discount, $discounting_amount, $cart_item, bool $single, $coupon ) {
		unset( $discounting_amount, $single );
		if ( ! $coupon instanceof \WC_Coupon || ! is_array( $cart_item ) ) {
			return $discount;
		}
		$product = $cart_item['data'] ?? null;
		if ( ! $product instanceof \WC_Product || ! ProductTypeRegistrar::is_subscription_product( $product ) ) {
			return $discount;
		}

		$scope = (string) $coupon->get_meta( '_velox_sub_coupon_scope', true );
		if ( 'initial_only' === $scope && ! empty( $cart_item['velox_sub_is_renewal_cart'] ) ) {
			return 0;
		}
		return $discount;
	}

	/**
	 * Snapshot applied N-cycle recurring coupons onto the subscription entity.
	 *
	 * @param Subscription $sub   Subscription entity.
	 * @param \WC_Order    $order Parent order.
	 */
	public function capture_applied_coupons( Subscription $sub, \WC_Order $order ): void {
		$tracked = array();
		$total_discount_minor = 0;

		foreach ( $order->get_coupons() as $coupon_item ) {
			$code   = $coupon_item->get_code();
			$coupon = new \WC_Coupon( $code );
			$scope  = (string) $coupon->get_meta( '_velox_sub_coupon_scope', true );
			$cycles = absint( $coupon->get_meta( '_velox_sub_coupon_cycles', true ) );

			if ( ! in_array( $scope, array( 'subscriptions_only', 'recurring_only' ), true ) ) {
				continue;
			}

			$discount_minor = Money::from_major( $coupon_item->get_discount(), $sub->currency )->get_minor();
			if ( $discount_minor <= 0 ) {
				continue;
			}

			$tracked[] = array(
				'code'              => $code,
				'discount_minor'    => $discount_minor,
				'remaining_cycles'  => $cycles, // 0 = unlimited recurring discount.
			);
			$total_discount_minor += $discount_minor;
		}

		if ( ! empty( $tracked ) ) {
			$sub->meta['recurring_coupons'] = $tracked;
			$sub->discount_minor            = $total_discount_minor;
			$sub->total_minor               = Money::from_minor( $sub->total_minor, $sub->currency )
				->subtract( Money::from_minor( $total_discount_minor, $sub->currency ) )
				->clamp_non_negative()
				->get_minor();
		}
	}

	/**
	 * Decrement remaining cycles for limited recurring coupons after each paid renewal.
	 *
	 * @param Subscription $sub   Subscription entity.
	 * @param \WC_Order    $order Paid renewal order.
	 */
	public function decrement_coupon_cycles( Subscription $sub, \WC_Order $order ): void {
		unset( $order );
		if ( empty( $sub->meta['recurring_coupons'] ) || ! is_array( $sub->meta['recurring_coupons'] ) ) {
			return;
		}

		$updated              = array();
		$expired_restore      = 0;
		$active_discount_sum  = 0;

		foreach ( $sub->meta['recurring_coupons'] as $entry ) {
			$remaining = (int) ( $entry['remaining_cycles'] ?? 0 );
			$disc      = (int) ( $entry['discount_minor'] ?? 0 );
			if ( 0 === $remaining ) {
				$updated[]            = $entry;
				$active_discount_sum += $disc;
				continue;
			}

			--$remaining;
			if ( $remaining > 0 ) {
				$entry['remaining_cycles'] = $remaining;
				$updated[]                 = $entry;
				$active_discount_sum      += $disc;
			} else {
				$expired_restore += $disc;
			}
		}

		if ( $expired_restore > 0 ) {
			$sub->total_minor    = $sub->total_minor + $expired_restore;
			$sub->discount_minor = max( 0, $sub->discount_minor - $expired_restore );
			velox_sub()->repository->log_event(
				$sub->id,
				'coupon_expired',
				__( 'Limited recurring coupon cycle count completed; regular recurring price restored.', 'velox-subscriptions-for-woocommerce' )
			);
		}

		$sub->meta['recurring_coupons'] = $updated;
		$sub->discount_minor            = $active_discount_sum;
		velox_sub()->repository->update( $sub );
	}
}
