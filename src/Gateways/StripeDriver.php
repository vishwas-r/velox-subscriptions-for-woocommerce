<?php
/**
 * Native WooCommerce Stripe Gateway off-session token driver.
 *
 * Uses WooCommerce Stripe Gateway's stored customer/source or WC_Payment_Token
 * records to process off-session PaymentIntents directly.
 *
 * @package VeloX\Subscriptions\Gateways
 */

namespace VeloX\Subscriptions\Gateways;

use VeloX\Subscriptions\Domain\Subscription;

defined( 'ABSPATH' ) || exit;

/**
 * StripeDriver class.
 */
class StripeDriver implements GatewayDriverInterface {

	public function get_gateway_id(): string {
		return 'stripe';
	}

	public function supports_automatic_renewals(): bool {
		return class_exists( 'WC_Stripe_API' ) || class_exists( 'WC_Gateway_Stripe' );
	}

	/**
	 * Ensure Stripe saves the card/payment method during subscription checkout.
	 */
	public function attach_checkout_hooks(): void {
		add_filter( 'wc_stripe_force_save_payment_method', array( $this, 'force_save_payment_method' ), 20, 2 );
	}

	/**
	 * Force saving payment method on Stripe when cart contains a VeloX subscription.
	 *
	 * @param bool   $force      Current flag.
	 * @param string $gateway_id Gateway ID.
	 * @return bool
	 */
	public function force_save_payment_method( bool $force, string $gateway_id = '' ): bool {
		if ( $force || ( '' !== $gateway_id && 'stripe' !== $gateway_id ) ) {
			return $force;
		}
		if ( function_exists( 'velox_sub' ) && velox_sub()->cart_engine->cart_contains_subscription() ) {
			return true;
		}
		return $force;
	}

	public function charge_renewal( Subscription $subscription, \WC_Order $renewal_order ): array {
		if ( ! class_exists( 'WC_Stripe_API' ) ) {
			return array(
				'success'        => false,
				'transaction_id' => '',
				'message'        => __( 'WooCommerce Stripe Gateway is inactive or unavailable.', 'velox-subscriptions-for-woocommerce' ),
			);
		}

		$token_data = $this->resolve_stripe_credentials( $subscription, $renewal_order );
		if ( empty( $token_data['customer'] ) || empty( $token_data['source'] ) ) {
			return array(
				'success'         => false,
				'requires_action' => true,
				'transaction_id'  => '',
				'message'         => __( 'No reusable Stripe payment token found for renewal.', 'velox-subscriptions-for-woocommerce' ),
			);
		}

		$renewal_order->update_meta_data( '_stripe_customer_id', $token_data['customer'] );
		$renewal_order->update_meta_data( '_stripe_source_id', $token_data['source'] );
		$renewal_order->save();

		$amount_cents = (int) round( (float) $renewal_order->get_total() * 100 );
		if ( class_exists( 'WC_Stripe_Helper' ) && method_exists( 'WC_Stripe_Helper', 'get_stripe_amount' ) ) {
			$amount_cents = (int) \WC_Stripe_Helper::get_stripe_amount( $renewal_order->get_total(), strtolower( $renewal_order->get_currency() ) );
		}

		$request = array(
			'amount'         => $amount_cents,
			'currency'       => strtolower( $renewal_order->get_currency() ),
			'customer'       => $token_data['customer'],
			'payment_method' => $token_data['source'],
			'off_session'    => 'true',
			'confirm'        => 'true',
			'description'    => sprintf( 'VeloX Subscription #%d — Order #%s', $subscription->id, $renewal_order->get_order_number() ),
			'metadata'       => array(
				'velox_subscription_id' => (string) $subscription->id,
				'order_id'              => (string) $renewal_order->get_id(),
			),
		);

		$response = \WC_Stripe_API::request( $request, 'payment_intents' );

		if ( is_wp_error( $response ) ) {
			return array(
				'success'        => false,
				'transaction_id' => '',
				'message'        => $response->get_error_message(),
			);
		}

		if ( ! empty( $response->error ) ) {
			$requires_action = isset( $response->error->code ) && 'authentication_required' === $response->error->code;
			return array(
				'success'         => false,
				'requires_action' => $requires_action,
				'transaction_id'  => '',
				'message'         => (string) ( $response->error->message ?? __( 'Stripe declined renewal charge.', 'velox-subscriptions-for-woocommerce' ) ),
			);
		}

		$intent_id = (string) ( $response->id ?? '' );
		$status    = (string) ( $response->status ?? '' );

		if ( 'succeeded' === $status && '' !== $intent_id ) {
			$renewal_order->update_meta_data( '_stripe_intent_id', $intent_id );
			$renewal_order->payment_complete( $intent_id );
			$renewal_order->save();

			return array(
				'success'        => true,
				'transaction_id' => $intent_id,
				'message'        => sprintf(
					/* translators: %s: Stripe PaymentIntent ID */
					__( 'Stripe recurring charge succeeded (%s).', 'velox-subscriptions-for-woocommerce' ),
					$intent_id
				),
			);
		}

		return array(
			'success'         => false,
			'requires_action' => 'requires_action' === $status,
			'transaction_id'  => $intent_id,
			'message'         => sprintf(
				/* translators: %s: PaymentIntent status */
				__( 'Stripe PaymentIntent returned non-final status: %s', 'velox-subscriptions-for-woocommerce' ),
				$status
			),
		);
	}

	public function extract_token_id_from_order( \WC_Order $parent_order ): int {
		$tokens = $parent_order->get_payment_tokens();
		if ( ! empty( $tokens ) ) {
			return absint( end( $tokens ) );
		}

		if ( $parent_order->get_customer_id() > 0 && class_exists( 'WC_Payment_Tokens' ) ) {
			$customer_tokens = \WC_Payment_Tokens::get_customer_tokens( $parent_order->get_customer_id(), 'stripe' );
			if ( ! empty( $customer_tokens ) ) {
				$latest = end( $customer_tokens );
				if ( $latest instanceof \WC_Payment_Token ) {
					return $latest->get_id();
				}
			}
		}

		return 0;
	}

	/**
	 * Resolve Stripe Customer ID and PaymentMethod/Source ID from saved token or parent order meta.
	 *
	 * @param Subscription $subscription  Subscription entity.
	 * @param \WC_Order    $renewal_order Renewal order.
	 * @return array{customer: string, source: string}
	 */
	protected function resolve_stripe_credentials( Subscription $subscription, \WC_Order $renewal_order ): array {
		unset( $renewal_order );
		$customer_stripe_id = '';
		$source_id          = '';

		if ( $subscription->payment_token_id > 0 && class_exists( 'WC_Payment_Tokens' ) ) {
			$token = \WC_Payment_Tokens::get( $subscription->payment_token_id );
			if ( $token instanceof \WC_Payment_Token ) {
				$source_id = $token->get_token();
				if ( $subscription->customer_id > 0 ) {
					$customer_stripe_id = (string) get_user_option( '_stripe_customer_id', $subscription->customer_id );
				}
			}
		}

		if ( ( '' === $customer_stripe_id || '' === $source_id ) && $subscription->parent_order_id > 0 ) {
			$parent = wc_get_order( $subscription->parent_order_id );
			if ( $parent instanceof \WC_Order ) {
				$customer_stripe_id = $customer_stripe_id ?: (string) $parent->get_meta( '_stripe_customer_id', true );
				$source_id          = $source_id ?: (string) $parent->get_meta( '_stripe_source_id', true );
			}
		}

		return array(
			'customer' => $customer_stripe_id,
			'source'   => $source_id,
		);
	}
}
