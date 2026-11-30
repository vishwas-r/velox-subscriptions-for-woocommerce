<?php
/**
 * Contract for VeloX payment gateway recurring drivers.
 *
 * @package VeloX\Subscriptions\Gateways
 */

namespace VeloX\Subscriptions\Gateways;

use VeloX\Subscriptions\Domain\Subscription;

defined( 'ABSPATH' ) || exit;

interface GatewayDriverInterface {

	/**
	 * WooCommerce gateway ID handled by this driver (e.g. 'stripe', 'ppcp-gateway', 'manual').
	 *
	 * @return string
	 */
	public function get_gateway_id(): string;

	/**
	 * Whether this gateway driver supports automated off-session recurring charges.
	 *
	 * @return bool
	 */
	public function supports_automatic_renewals(): bool;

	/**
	 * Attempt to charge a renewal order using stored payment tokens/meta.
	 *
	 * Returns array with keys:
	 * - success (bool)
	 * - transaction_id (string)
	 * - message (string)
	 * - requires_action (bool) When true (e.g. 3DS/SCA), marks order pending for customer recovery link.
	 *
	 * @param Subscription $subscription  Subscription being renewed.
	 * @param \WC_Order    $renewal_order Pending renewal WooCommerce order.
	 * @return array{success: bool, transaction_id: string, message: string, requires_action?: bool}
	 */
	public function charge_renewal( Subscription $subscription, \WC_Order $renewal_order ): array;

	/**
	 * Resolve saved WC_Payment_Token ID from an initial checkout order when available.
	 *
	 * @param \WC_Order $parent_order Initial paid order.
	 * @return int
	 */
	public function extract_token_id_from_order( \WC_Order $parent_order ): int;
}
