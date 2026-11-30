<?php
/**
 * WooCommerce PayPal Payments (PPCP) vaulting token driver.
 *
 * Uses WooCommerce Payment Tokens saved by PayPal Vaulting and PayPal Payments'
 * renewal payment endpoint/hooks cleanly.
 *
 * @package VeloX\Subscriptions\Gateways
 */

namespace VeloX\Subscriptions\Gateways;

use VeloX\Subscriptions\Domain\Subscription;

defined( 'ABSPATH' ) || exit;

/**
 * PayPalPaymentsDriver class.
 */
class PayPalPaymentsDriver implements GatewayDriverInterface {

	public function get_gateway_id(): string {
		return 'ppcp-gateway';
	}

	public function supports_automatic_renewals(): bool {
		return class_exists( 'WooCommerce\PayPalCommerce\PluginModule' );
	}

	/**
	 * Request PayPal Payments vaulting when subscription items are in the cart.
	 */
	public function attach_checkout_hooks(): void {
		add_filter(
			'woocommerce_paypal_payments_vault_payment_tokens_enabled',
			function ( $enabled ) {
				if ( $enabled ) {
					return true;
				}
				return function_exists( 'velox_sub' ) && velox_sub()->cart_engine->cart_contains_subscription();
			}
		);
	}

	public function charge_renewal( Subscription $subscription, \WC_Order $renewal_order ): array {
		if ( ! $this->supports_automatic_renewals() ) {
			return array(
				'success'        => false,
				'transaction_id' => '',
				'message'        => __( 'WooCommerce PayPal Payments is not active.', 'velox-subscriptions-for-woocommerce' ),
			);
		}

		$token_id = $subscription->payment_token_id;
		$token    = $token_id > 0 && class_exists( 'WC_Payment_Tokens' ) ? \WC_Payment_Tokens::get( $token_id ) : null;
		$vault_id = (string) $renewal_order->get_meta( 'ppcp_payment_token', true );

		if ( '' === $vault_id && $token instanceof \WC_Payment_Token ) {
			$vault_id = $token->get_token();
		}

		if ( '' === $vault_id && $subscription->parent_order_id > 0 ) {
			$parent = wc_get_order( $subscription->parent_order_id );
			if ( $parent instanceof \WC_Order ) {
				$vault_id = (string) $parent->get_meta( 'ppcp_payment_token', true );
			}
		}

		if ( '' === $vault_id ) {
			return array(
				'success'         => false,
				'requires_action' => true,
				'transaction_id'  => '',
				'message'         => __( 'No PayPal vaulted payment token is attached to this subscription.', 'velox-subscriptions-for-woocommerce' ),
			);
		}

		$renewal_order->update_meta_data( 'ppcp_payment_token', $vault_id );
		$renewal_order->save();

		// Attempt direct charge through PayPal Payments' internal RenewalHandler if exposed in PPCP container.
		if ( class_exists( '\WooCommerce\PayPalCommerce\PPCP' ) && method_exists( '\WooCommerce\PayPalCommerce\PPCP', 'container' ) ) {
			try {
				$container = \WooCommerce\PayPalCommerce\PPCP::container();
				if ( $container && $container->has( 'wcgateway.renewal-handler' ) ) {
					$handler = $container->get( 'wcgateway.renewal-handler' );
					if ( $handler && method_exists( $handler, 'renew' ) ) {
						$handler->renew( $renewal_order );
						if ( $renewal_order->is_paid() ) {
							return array(
								'success'        => true,
								'transaction_id' => (string) $renewal_order->get_transaction_id(),
								'message'        => __( 'PayPal Payments vaulted renewal succeeded.', 'velox-subscriptions-for-woocommerce' ),
							);
						}
					}
				}
			} catch ( \Throwable $e ) {
				return array(
					'success'         => false,
					'requires_action' => true,
					'transaction_id'  => '',
					'message'         => $e->getMessage(),
				);
			}
		}

		/**
		 * Allow custom PayPal Payments capture extensions to handle vaulted charge.
		 *
		 * @param array|null   $result        Result array if handled.
		 * @param Subscription $subscription  Subscription entity.
		 * @param \WC_Order    $renewal_order Renewal order.
		 * @param string       $vault_id      PayPal Vault ID.
		 */
		$result = apply_filters( 'velox_sub_ppcp_charge_renewal', null, $subscription, $renewal_order, $vault_id );
		if ( is_array( $result ) && isset( $result['success'] ) ) {
			return $result;
		}

		return array(
			'success'         => false,
			'requires_action' => true,
			'transaction_id'  => '',
			'message'         => __( 'PayPal Vault capture requires an active vaulted token handler; renewal invoice sent to customer.', 'velox-subscriptions-for-woocommerce' ),
		);
	}

	public function extract_token_id_from_order( \WC_Order $parent_order ): int {
		if ( $parent_order->get_customer_id() > 0 && class_exists( 'WC_Payment_Tokens' ) ) {
			$tokens = \WC_Payment_Tokens::get_customer_tokens( $parent_order->get_customer_id(), 'ppcp-gateway' );
			if ( ! empty( $tokens ) ) {
				$latest = end( $tokens );
				if ( $latest instanceof \WC_Payment_Token ) {
					return $latest->get_id();
				}
			}
		}
		return 0;
	}
}
