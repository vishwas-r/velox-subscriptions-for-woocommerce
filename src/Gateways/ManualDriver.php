<?php
/**
 * Manual renewal fallback driver (supports BACS, Cheque, COD, or any non-tokenized gateway).
 *
 * Leaves the renewal order pending payment and provides the customer with a direct
 * WooCommerce checkout payment URL.
 *
 * @package VeloX\Subscriptions\Gateways
 */

namespace VeloX\Subscriptions\Gateways;

use VeloX\Subscriptions\Domain\Subscription;

defined( 'ABSPATH' ) || exit;

/**
 * ManualDriver class.
 */
class ManualDriver implements GatewayDriverInterface {

	public function get_gateway_id(): string {
		return 'manual';
	}

	public function supports_automatic_renewals(): bool {
		return false;
	}

	public function charge_renewal( Subscription $subscription, \WC_Order $renewal_order ): array {
		unset( $subscription );
		$renewal_order->update_status(
			'pending',
			__( 'Awaiting manual subscription renewal payment from customer.', 'velox-subscriptions-for-woocommerce' )
		);

		return array(
			'success'         => false,
			'requires_action' => true,
			'transaction_id'  => '',
			'message'         => __( 'Manual renewal invoice generated; payment link sent to customer.', 'velox-subscriptions-for-woocommerce' ),
		);
	}

	public function extract_token_id_from_order( \WC_Order $parent_order ): int {
		unset( $parent_order );
		return 0;
	}
}
