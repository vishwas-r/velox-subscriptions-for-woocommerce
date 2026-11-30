<?php
/**
 * Handles automated renewal execution, trial completion, expiration,
 * atomic concurrency locks, and dry-run simulation.
 *
 * @package VeloX\Subscriptions\Scheduler
 */

namespace VeloX\Subscriptions\Scheduler;

use VeloX\Subscriptions\Data\SubscriptionRepository;
use VeloX\Subscriptions\Domain\Money;
use VeloX\Subscriptions\Domain\Subscription;
use VeloX\Subscriptions\Domain\SubscriptionStatus;
use VeloX\Subscriptions\Gateways\GatewayRegistry;

defined( 'ABSPATH' ) || exit;

/**
 * RenewalProcessor class.
 */
class RenewalProcessor {

	protected SubscriptionRepository $repository;
	protected GatewayRegistry $gateway_registry;
	protected ?ActionSchedulerRunner $scheduler = null;

	/**
	 * Constructor.
	 *
	 * @param SubscriptionRepository $repository       Repository.
	 * @param GatewayRegistry        $gateway_registry Gateway registry.
	 */
	public function __construct( SubscriptionRepository $repository, GatewayRegistry $gateway_registry ) {
		$this->repository       = $repository;
		$this->gateway_registry = $gateway_registry;
	}

	/**
	 * Inject scheduler runner (avoids circular construction dependency).
	 *
	 * @param ActionSchedulerRunner $scheduler Scheduler runner.
	 */
	public function set_scheduler( ActionSchedulerRunner $scheduler ): void {
		$this->scheduler = $scheduler;
	}

	/**
	 * Transition trialing subscription to active when trial ends.
	 *
	 * @param int $subscription_id Subscription ID.
	 */
	public function handle_trial_end( int $subscription_id ): void {
		$sub = $this->repository->find( $subscription_id );
		if ( null === $sub || SubscriptionStatus::TRIAL !== $sub->status ) {
			return;
		}

		$sub->status = SubscriptionStatus::ACTIVE;
		$this->repository->update( $sub );
		$this->repository->log_event(
			$sub->id,
			'trial_ended',
			__( 'Free trial period completed; subscription is now active.', 'velox-subscriptions-for-woocommerce' )
		);

		do_action( 'velox_sub_trial_completed', $sub );
	}

	/**
	 * Process a due recurring payment safely using an atomic subscription lock.
	 *
	 * @param int $subscription_id Subscription ID.
	 */
	public function process_renewal( int $subscription_id ): void {
		if ( StagingGuard::is_staging_active() ) {
			$this->repository->log_event(
				$subscription_id,
				'staging_skipped',
				__( 'Skipped automated renewal charge because Staging Guard is active.', 'velox-subscriptions-for-woocommerce' )
			);
			return;
		}

		$lock_token = $this->repository->acquire_lock( $subscription_id, 300 );
		if ( '' === $lock_token ) {
			$this->repository->log_event(
				$subscription_id,
				'lock_skipped',
				__( 'Skipped concurrent renewal attempt because an active lock is held.', 'velox-subscriptions-for-woocommerce' )
			);
			return;
		}

		try {
			$sub = $this->repository->find( $subscription_id );
			if ( null === $sub ) {
				return;
			}

			if ( ! in_array( $sub->status, array( SubscriptionStatus::ACTIVE, SubscriptionStatus::TRIAL, SubscriptionStatus::ON_HOLD ), true ) ) {
				return;
			}

			if ( $sub->billing_length > 0 && $sub->cycles_completed >= $sub->billing_length ) {
				$this->expire_subscription( $sub );
				return;
			}

			$renewal_order = $this->create_renewal_order( $sub );
			if ( ! $renewal_order instanceof \WC_Order ) {
				$this->repository->log_event(
					$sub->id,
					'renewal_error',
					__( 'Failed to create WooCommerce renewal order.', 'velox-subscriptions-for-woocommerce' )
				);
				return;
			}

			$this->repository->log_event(
				$sub->id,
				'renewal_created',
				sprintf(
					/* translators: %s: order number */
					__( 'Created renewal Order #%s.', 'velox-subscriptions-for-woocommerce' ),
					$renewal_order->get_order_number()
				),
				'system',
				$renewal_order->get_id()
			);

			$driver = $this->gateway_registry->resolve( $sub->payment_method );
			$result = $driver->charge_renewal( $sub, $renewal_order );

			if ( ! empty( $result['success'] ) ) {
				$this->complete_successful_renewal( $sub, $renewal_order, $result );
			} else {
				$this->handle_failed_renewal( $sub, $renewal_order, $result );
			}
		} finally {
			$this->repository->release_lock( $subscription_id, $lock_token );
		}
	}

	/**
	 * Mark subscription as expired when finite duration is reached.
	 *
	 * @param int $subscription_id Subscription ID.
	 */
	public function handle_expiration( int $subscription_id ): void {
		$sub = $this->repository->find( $subscription_id );
		if ( null === $sub || in_array( $sub->status, SubscriptionStatus::ended_statuses(), true ) ) {
			return;
		}
		$this->expire_subscription( $sub );
	}

	/**
	 * Automatically resume a paused subscription after configured max_pause_days expires.
	 *
	 * @param int $subscription_id Subscription ID.
	 */
	public function handle_auto_resume( int $subscription_id ): void {
		$sub = $this->repository->find( $subscription_id );
		if ( null === $sub || SubscriptionStatus::PAUSED !== $sub->status ) {
			return;
		}
		$now_gmt               = gmdate( 'Y-m-d H:i:s' );
		$sub->status           = SubscriptionStatus::ACTIVE;
		$sub->paused_gmt       = null;
		$sub->next_payment_gmt = $sub->get_schedule()->calculate_next_payment_gmt( $now_gmt );
		$this->repository->update( $sub );

		if ( $this->scheduler ) {
			$this->scheduler->schedule_subscription_events( $sub );
		}

		$this->repository->log_event(
			$sub->id,
			'auto_resumed',
			__( 'Subscription automatically resumed after reaching maximum pause duration.', 'velox-subscriptions-for-woocommerce' )
		);
	}

	/**
	 * Dry-run renewal simulator for safe admin diagnostics without creating orders or charging cards.
	 *
	 * @param Subscription $sub Subscription entity.
	 * @return array<string, mixed>
	 */
	public function simulate_renewal( Subscription $sub ): array {
		$now_gmt      = gmdate( 'Y-m-d H:i:s' );
		$next_cycle   = $sub->get_schedule()->calculate_next_payment_gmt( $sub->next_payment_gmt ?: $now_gmt );
		$driver       = $this->gateway_registry->resolve( $sub->payment_method );
		$will_expire  = $sub->billing_length > 0 && ( $sub->cycles_completed + 1 ) >= $sub->billing_length;

		return array(
			'subscription_id'     => $sub->id,
			'current_status'      => $sub->status,
			'gateway_id'          => $sub->payment_method,
			'driver_class'        => get_class( $driver ),
			'automatic_charge'    => $driver->supports_automatic_renewals() && ! $sub->is_manual,
			'payment_token_id'    => $sub->payment_token_id,
			'charge_amount'       => Money::from_minor( $sub->total_minor, $sub->currency )->to_major_string(),
			'currency'            => $sub->currency,
			'next_payment_after'  => $will_expire ? null : $next_cycle,
			'will_expire_after'   => $will_expire,
			'simulated_at_gmt'    => $now_gmt,
		);
	}

	/**
	 * Create a standard HPOS-safe WooCommerce renewal order copying billing, currency, and items.
	 *
	 * @param Subscription $sub Subscription entity.
	 * @return \WC_Order|null
	 */
	public function create_renewal_order( Subscription $sub ): ?\WC_Order {
		if ( ! function_exists( 'wc_create_order' ) ) {
			return null;
		}

		$order = wc_create_order(
			array(
				'customer_id' => $sub->customer_id,
				'status'      => 'pending',
			)
		);

		if ( is_wp_error( $order ) || ! $order instanceof \WC_Order ) {
			return null;
		}

		$order->set_currency( $sub->currency );
		$order->set_payment_method( $sub->payment_method );
		$order->set_payment_method_title( $sub->payment_method_title );

		if ( $sub->parent_order_id > 0 ) {
			$parent = wc_get_order( $sub->parent_order_id );
			if ( $parent instanceof \WC_Order ) {
				$order->set_address( $parent->get_address( 'billing' ), 'billing' );
				$order->set_address( $parent->get_address( 'shipping' ), 'shipping' );
			}
		}

		foreach ( $sub->items as $sub_item ) {
			$product_id = $sub_item->variation_id > 0 ? $sub_item->variation_id : $sub_item->product_id;
			$product    = wc_get_product( $product_id );

			if ( $product instanceof \WC_Product ) {
				$line_subtotal = Money::from_minor( $sub_item->subtotal_minor, $sub->currency )->to_major();
				$line_total    = Money::from_minor( $sub_item->subtotal_minor, $sub->currency )->to_major();
				$order->add_product(
					$product,
					$sub_item->quantity,
					array(
						'subtotal' => $line_subtotal,
						'total'    => $line_total,
					)
				);
			} else {
				$fee = new \WC_Order_Item_Fee();
				$fee->set_name( $sub_item->product_name );
				$fee->set_total( (string) Money::from_minor( $sub_item->subtotal_minor, $sub->currency )->to_major() );
				$order->add_item( $fee );
			}
		}

		if ( $sub->shipping_minor > 0 ) {
			$ship = new \WC_Order_Item_Shipping();
			$ship->set_method_title( __( 'Recurring Shipping', 'velox-subscriptions-for-woocommerce' ) );
			$ship->set_total( (string) Money::from_minor( $sub->shipping_minor, $sub->currency )->to_major() );
			$order->add_item( $ship );
		}

		$order->update_meta_data( '_velox_sub_is_renewal', 'yes' );
		$order->update_meta_data( '_velox_sub_renewal_for', $sub->id );
		$order->update_meta_data( '_velox_sub_cycle_number', $sub->cycles_completed + 1 );

		/**
		 * Allow Pro add-on (e.g. Multi-Currency bridge) to adjust renewal order metadata before totals.
		 *
		 * @param \WC_Order    $order Renewal order.
		 * @param Subscription $sub   Subscription entity.
		 */
		do_action( 'velox_sub_before_save_renewal_order', $order, $sub );

		$order->calculate_totals();
		$order->save();

		return $order;
	}

	/**
	 * Finalize subscription schedule and logs after successful renewal payment.
	 *
	 * @param Subscription         $sub           Subscription entity.
	 * @param \WC_Order            $renewal_order Renewal order.
	 * @param array<string, mixed> $result        Gateway response array.
	 */
	protected function complete_successful_renewal( Subscription $sub, \WC_Order $renewal_order, array $result ): void {
		$now_gmt               = gmdate( 'Y-m-d H:i:s' );
		$sub->last_payment_gmt = $now_gmt;
		$sub->cycles_completed++;
		$sub->retry_count      = 0;
		$sub->status           = SubscriptionStatus::ACTIVE;

		if ( $sub->billing_length > 0 && $sub->cycles_completed >= $sub->billing_length ) {
			$sub->status           = SubscriptionStatus::EXPIRED;
			$sub->next_payment_gmt = null;
			$sub->end_gmt          = $now_gmt;
		} else {
			$anchor                = $sub->next_payment_gmt ?: $now_gmt;
			$sub->next_payment_gmt = $sub->get_schedule()->calculate_next_payment_gmt( max( $anchor, $now_gmt ) );
		}

		$renewal_order->update_meta_data( '_velox_sub_renewal_applied', 'yes' );
		$renewal_order->save();

		$this->repository->update( $sub );
		if ( $this->scheduler ) {
			$this->scheduler->schedule_subscription_events( $sub );
		}

		$this->repository->log_event(
			$sub->id,
			'payment_succeeded',
			(string) ( $result['message'] ?? __( 'Renewal payment succeeded.', 'velox-subscriptions-for-woocommerce' ) ),
			'gateway',
			$renewal_order->get_id(),
			array( 'transaction_id' => (string) ( $result['transaction_id'] ?? '' ) )
		);

		do_action( 'velox_sub_renewal_payment_succeeded', $sub, $renewal_order );
	}

	/**
	 * Put subscription on-hold when renewal fails and emit hook for Pro Smart Retry Engine.
	 *
	 * @param Subscription         $sub           Subscription entity.
	 * @param \WC_Order            $renewal_order Renewal order.
	 * @param array<string, mixed> $result        Gateway failure info.
	 */
	protected function handle_failed_renewal( Subscription $sub, \WC_Order $renewal_order, array $result ): void {
		if ( ! $renewal_order->has_status( array( 'pending', 'failed' ) ) ) {
			$renewal_order->update_status( 'failed', (string) ( $result['message'] ?? '' ) );
		} elseif ( empty( $result['requires_action'] ) ) {
			$renewal_order->update_status( 'failed', (string) ( $result['message'] ?? '' ) );
		}

		$sub->status = SubscriptionStatus::ON_HOLD;
		$sub->retry_count++;
		$this->repository->update( $sub );

		$this->repository->log_event(
			$sub->id,
			'payment_failed',
			(string) ( $result['message'] ?? __( 'Renewal payment failed.', 'velox-subscriptions-for-woocommerce' ) ),
			'gateway',
			$renewal_order->get_id()
		);

		/**
		 * Fired when a renewal charge fails or awaits customer payment action.
		 * Pro SmartRetryEngine hooks here to schedule escalating retries.
		 *
		 * @param Subscription         $sub           Subscription entity.
		 * @param \WC_Order            $renewal_order Renewal order.
		 * @param array<string, mixed> $result        Gateway failure details.
		 */
		do_action( 'velox_sub_payment_failed', $sub, $renewal_order, $result );
	}

	/**
	 * Expire a subscription and unschedule future renewals.
	 *
	 * @param Subscription $sub Subscription entity.
	 */
	protected function expire_subscription( Subscription $sub ): void {
		$sub->status           = SubscriptionStatus::EXPIRED;
		$sub->next_payment_gmt = null;
		$sub->end_gmt          = gmdate( 'Y-m-d H:i:s' );
		$this->repository->update( $sub );

		if ( $this->scheduler ) {
			$this->scheduler->clear_subscription_events( $sub->id );
		}

		$this->repository->log_event(
			$sub->id,
			'expired',
			__( 'Subscription reached its configured billing length and expired.', 'velox-subscriptions-for-woocommerce' )
		);

		do_action( 'velox_sub_subscription_expired', $sub );
	}
}
