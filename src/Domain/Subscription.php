<?php
/**
 * Core Subscription domain entity.
 *
 * @package VeloX\Subscriptions\Domain
 */

namespace VeloX\Subscriptions\Domain;

defined( 'ABSPATH' ) || exit;

/**
 * Subscription entity.
 */
class Subscription {

	public int $id = 0;
	public string $subscription_key = '';
	public int $parent_order_id = 0;
	public int $customer_id = 0;
	public string $status = SubscriptionStatus::PENDING;
	public string $currency = 'USD';

	public string $billing_period = 'month';
	public int $billing_interval = 1;
	public int $billing_length = 0;
	public string $trial_period = '';
	public int $trial_length = 0;

	public int $signup_fee_minor = 0;
	public int $subtotal_minor = 0;
	public int $discount_minor = 0;
	public int $shipping_minor = 0;
	public int $tax_minor = 0;
	public int $total_minor = 0;

	public string $payment_method = '';
	public string $payment_method_title = '';
	public int $payment_token_id = 0;
	public bool $is_manual = false;

	public int $cycles_completed = 0;
	public int $retry_count = 0;

	public ?string $start_gmt = null;
	public ?string $trial_end_gmt = null;
	public ?string $next_payment_gmt = null;
	public ?string $last_payment_gmt = null;
	public ?string $end_gmt = null;
	public ?string $paused_gmt = null;
	public ?string $cancelled_gmt = null;

	public string $cancel_reason = '';
	public string $cancel_feedback = '';

	public string $lock_token = '';
	public ?string $lock_expires_gmt = null;

	/**
	 * Extensible metadata persisted in meta_json.
	 *
	 * @var array<string, mixed>
	 */
	public array $meta = array();

	public string $created_gmt = '';
	public string $updated_gmt = '';

	/**
	 * Line items belonging to this subscription.
	 *
	 * @var SubscriptionItem[]
	 */
	public array $items = array();

	/**
	 * Build BillingSchedule helper for this subscription.
	 *
	 * @return BillingSchedule
	 */
	public function get_schedule(): BillingSchedule {
		return new BillingSchedule(
			$this->billing_period,
			$this->billing_interval,
			$this->billing_length,
			$this->trial_period,
			$this->trial_length
		);
	}

	/**
	 * Return recurring total as a Money value object.
	 *
	 * @return Money
	 */
	public function get_total_money(): Money {
		return Money::from_minor( $this->total_minor, $this->currency );
	}

	/**
	 * Hydrate from database row.
	 *
	 * @param array<string, mixed> $row   Subscription row.
	 * @param SubscriptionItem[]   $items Item rows.
	 * @return self
	 */
	public static function from_row( array $row, array $items = array() ): self {
		$sub                       = new self();
		$sub->id                   = (int) ( $row['id'] ?? 0 );
		$sub->subscription_key     = (string) ( $row['subscription_key'] ?? '' );
		$sub->parent_order_id      = (int) ( $row['parent_order_id'] ?? 0 );
		$sub->customer_id          = (int) ( $row['customer_id'] ?? 0 );
		$sub->status               = (string) ( $row['status'] ?? SubscriptionStatus::PENDING );
		$sub->currency             = (string) ( $row['currency'] ?? 'USD' );
		$sub->billing_period       = (string) ( $row['billing_period'] ?? 'month' );
		$sub->billing_interval     = max( 1, (int) ( $row['billing_interval'] ?? 1 ) );
		$sub->billing_length       = max( 0, (int) ( $row['billing_length'] ?? 0 ) );
		$sub->trial_period         = (string) ( $row['trial_period'] ?? '' );
		$sub->trial_length         = max( 0, (int) ( $row['trial_length'] ?? 0 ) );
		$sub->signup_fee_minor     = (int) ( $row['signup_fee_minor'] ?? 0 );
		$sub->subtotal_minor       = (int) ( $row['subtotal_minor'] ?? 0 );
		$sub->discount_minor       = (int) ( $row['discount_minor'] ?? 0 );
		$sub->shipping_minor       = (int) ( $row['shipping_minor'] ?? 0 );
		$sub->tax_minor            = (int) ( $row['tax_minor'] ?? 0 );
		$sub->total_minor          = (int) ( $row['total_minor'] ?? 0 );
		$sub->payment_method       = (string) ( $row['payment_method'] ?? '' );
		$sub->payment_method_title = (string) ( $row['payment_method_title'] ?? '' );
		$sub->payment_token_id     = (int) ( $row['payment_token_id'] ?? 0 );
		$sub->is_manual            = ! empty( $row['is_manual'] );
		$sub->cycles_completed     = (int) ( $row['cycles_completed'] ?? 0 );
		$sub->retry_count          = (int) ( $row['retry_count'] ?? 0 );
		$sub->start_gmt            = ! empty( $row['start_gmt'] ) ? (string) $row['start_gmt'] : null;
		$sub->trial_end_gmt        = ! empty( $row['trial_end_gmt'] ) ? (string) $row['trial_end_gmt'] : null;
		$sub->next_payment_gmt     = ! empty( $row['next_payment_gmt'] ) ? (string) $row['next_payment_gmt'] : null;
		$sub->last_payment_gmt     = ! empty( $row['last_payment_gmt'] ) ? (string) $row['last_payment_gmt'] : null;
		$sub->end_gmt              = ! empty( $row['end_gmt'] ) ? (string) $row['end_gmt'] : null;
		$sub->paused_gmt           = ! empty( $row['paused_gmt'] ) ? (string) $row['paused_gmt'] : null;
		$sub->cancelled_gmt        = ! empty( $row['cancelled_gmt'] ) ? (string) $row['cancelled_gmt'] : null;
		$sub->cancel_reason        = (string) ( $row['cancel_reason'] ?? '' );
		$sub->cancel_feedback      = (string) ( $row['cancel_feedback'] ?? '' );
		$sub->lock_token           = (string) ( $row['lock_token'] ?? '' );
		$sub->lock_expires_gmt     = ! empty( $row['lock_expires_gmt'] ) ? (string) $row['lock_expires_gmt'] : null;
		$sub->created_gmt          = (string) ( $row['created_gmt'] ?? '' );
		$sub->updated_gmt          = (string) ( $row['updated_gmt'] ?? '' );
		$sub->items                = $items;

		$raw_meta = $row['meta_json'] ?? '';
		if ( is_string( $raw_meta ) && '' !== $raw_meta ) {
			$decoded   = json_decode( $raw_meta, true );
			$sub->meta = is_array( $decoded ) ? $decoded : array();
		} elseif ( is_array( $row['meta'] ?? null ) ) {
			$sub->meta = $row['meta'];
		}

		return $sub;
	}

	/**
	 * Convert entity to DB row map.
	 *
	 * @return array<string, mixed>
	 */
	public function to_row(): array {
		return array(
			'subscription_key'     => $this->subscription_key,
			'parent_order_id'      => $this->parent_order_id,
			'customer_id'          => $this->customer_id,
			'status'               => $this->status,
			'currency'             => $this->currency,
			'billing_period'       => $this->billing_period,
			'billing_interval'     => $this->billing_interval,
			'billing_length'       => $this->billing_length,
			'trial_period'         => $this->trial_period,
			'trial_length'         => $this->trial_length,
			'signup_fee_minor'     => $this->signup_fee_minor,
			'subtotal_minor'       => $this->subtotal_minor,
			'discount_minor'       => $this->discount_minor,
			'shipping_minor'       => $this->shipping_minor,
			'tax_minor'            => $this->tax_minor,
			'total_minor'          => $this->total_minor,
			'payment_method'       => $this->payment_method,
			'payment_method_title' => $this->payment_method_title,
			'payment_token_id'     => $this->payment_token_id,
			'is_manual'            => $this->is_manual ? 1 : 0,
			'cycles_completed'     => $this->cycles_completed,
			'retry_count'          => $this->retry_count,
			'start_gmt'            => $this->start_gmt,
			'trial_end_gmt'        => $this->trial_end_gmt,
			'next_payment_gmt'     => $this->next_payment_gmt,
			'last_payment_gmt'     => $this->last_payment_gmt,
			'end_gmt'              => $this->end_gmt,
			'paused_gmt'           => $this->paused_gmt,
			'cancelled_gmt'        => $this->cancelled_gmt,
			'cancel_reason'        => $this->cancel_reason,
			'cancel_feedback'      => $this->cancel_feedback,
			'lock_token'           => $this->lock_token,
			'lock_expires_gmt'     => $this->lock_expires_gmt,
			'meta_json'            => ! empty( $this->meta ) ? wp_json_encode( $this->meta ) : null,
			'created_gmt'          => $this->created_gmt,
			'updated_gmt'          => $this->updated_gmt,
		);
	}

	/**
	 * Build a summary label of items (e.g., "Pro Plan x 1 (+1 more)").
	 *
	 * @return string
	 */
	public function get_items_summary(): string {
		if ( empty( $this->items ) ) {
			return '#' . $this->id;
		}
		$first = $this->items[0];
		$label = $first->product_name;
		if ( $first->quantity > 1 ) {
			$label .= ' x ' . $first->quantity;
		}
		$extra = count( $this->items ) - 1;
		if ( $extra > 0 ) {
			$label .= sprintf( ' (+%d)', $extra );
		}
		return $label;
	}
}
