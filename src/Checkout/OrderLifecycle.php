<?php
/**
 * Creates Subscription entities from checkout orders and activates them upon payment.
 *
 * Fully compatible with both Classic Checkout and WooCommerce Blocks Store API,
 * and uses HPOS-safe WC_Order CRUD exclusively.
 *
 * @package VeloX\Subscriptions\Checkout
 */

namespace VeloX\Subscriptions\Checkout;

use VeloX\Subscriptions\Cart\CartEngine;
use VeloX\Subscriptions\Data\SubscriptionRepository;
use VeloX\Subscriptions\Domain\BillingSchedule;
use VeloX\Subscriptions\Domain\Money;
use VeloX\Subscriptions\Domain\Subscription;
use VeloX\Subscriptions\Domain\SubscriptionItem;
use VeloX\Subscriptions\Domain\SubscriptionStatus;
use VeloX\Subscriptions\Gateways\GatewayRegistry;
use VeloX\Subscriptions\Products\ProductTypeRegistrar;
use VeloX\Subscriptions\Scheduler\ActionSchedulerRunner;

defined( 'ABSPATH' ) || exit;

/**
 * OrderLifecycle class.
 */
class OrderLifecycle {

	protected CartEngine $cart_engine;
	protected SubscriptionRepository $repository;
	protected GatewayRegistry $gateway_registry;
	protected ActionSchedulerRunner $scheduler;

	/**
	 * Constructor.
	 *
	 * @param CartEngine             $cart_engine      Cart engine.
	 * @param SubscriptionRepository $repository       Repository.
	 * @param GatewayRegistry        $gateway_registry Gateway registry.
	 * @param ActionSchedulerRunner  $scheduler        Scheduler runner.
	 */
	public function __construct(
		CartEngine $cart_engine,
		SubscriptionRepository $repository,
		GatewayRegistry $gateway_registry,
		ActionSchedulerRunner $scheduler
	) {
		$this->cart_engine      = $cart_engine;
		$this->repository       = $repository;
		$this->gateway_registry = $gateway_registry;
		$this->scheduler        = $scheduler;
	}

	/**
	 * Attach checkout creation and payment completion hooks.
	 */
	public function init(): void {
		add_action( 'woocommerce_checkout_order_created', array( $this, 'create_subscriptions_for_order' ), 20 );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( $this, 'create_subscriptions_for_order' ), 20 );

		add_action( 'woocommerce_payment_complete', array( $this, 'handle_order_paid' ), 20 );
		add_action( 'woocommerce_order_status_processing', array( $this, 'handle_order_paid' ), 20 );
		add_action( 'woocommerce_order_status_completed', array( $this, 'handle_order_paid' ), 20 );
		add_action( 'woocommerce_order_status_cancelled', array( $this, 'handle_order_cancelled' ), 20 );
		add_filter( 'woocommerce_can_reduce_order_stock', array( $this, 'filter_renewal_stock_reduction' ), 10, 2 );
	}

	/**
	 * Optionally skip stock reduction on automated renewal orders (ideal for digital/memberships).
	 *
	 * @param bool      $reduce_stock Default flag.
	 * @param \WC_Order $order        WooCommerce order.
	 * @return bool
	 */
	public function filter_renewal_stock_reduction( bool $reduce_stock, $order ): bool {
		if ( ! $reduce_stock || ! $order instanceof \WC_Order ) {
			return $reduce_stock;
		}
		if ( 'yes' !== $order->get_meta( '_velox_sub_is_renewal', true ) ) {
			return $reduce_stock;
		}
		$settings = get_option( 'velox_sub_settings', array() );
		return ! empty( $settings['reduce_renewal_stock'] );
	}

	/**
	 * Create pending subscription records grouped by billing cadence when a checkout order is placed.
	 *
	 * @param \WC_Order|int $order_or_id Order instance or ID.
	 */
	public function create_subscriptions_for_order( $order_or_id ): void {
		$order = wc_get_order( $order_or_id );
		if ( ! $order instanceof \WC_Order ) {
			return;
		}

		// Skip renewal orders and prevent duplicate creation on order retries.
		if ( 'yes' === $order->get_meta( '_velox_sub_is_renewal', true ) ) {
			return;
		}
		if ( 'yes' === $order->get_meta( '_velox_sub_created', true ) ) {
			return;
		}

		$currency = $order->get_currency();
		$grouped  = array();

		foreach ( $order->get_items() as $order_item ) {
			if ( ! $order_item instanceof \WC_Order_Item_Product ) {
				continue;
			}
			$product = $order_item->get_product();
			if ( ! $product instanceof \WC_Product || ! ProductTypeRegistrar::is_subscription_product( $product ) ) {
				continue;
			}

			$terms    = ProductTypeRegistrar::get_product_billing_terms( $product );
			/** @var BillingSchedule $schedule */
			$schedule = $terms['schedule'];
			$key      = $schedule->get_grouping_key();

			if ( ! isset( $grouped[ $key ] ) ) {
				$grouped[ $key ] = array(
					'schedule'         => $schedule,
					'signup_fee_minor' => 0,
					'subtotal_minor'   => 0,
					'tax_minor'        => 0,
					'items'            => array(),
				);
			}

			$qty                  = max( 1, $order_item->get_quantity() );
			$recurring_unit_minor = Money::from_major( $product->get_price(), $currency )->get_minor();
			$line_subtotal_minor  = $recurring_unit_minor * $qty;
			$line_tax_minor       = Money::from_major( $order_item->get_total_tax(), $currency )->get_minor();

			$item                   = new SubscriptionItem();
			$item->product_id       = $order_item->get_product_id();
			$item->variation_id     = $order_item->get_variation_id();
			$item->product_name     = $order_item->get_name();
			$item->quantity         = $qty;
			$item->unit_price_minor = $recurring_unit_minor;
			$item->subtotal_minor   = $line_subtotal_minor;
			$item->total_minor      = $line_subtotal_minor + $line_tax_minor;
			$item->tax_minor        = $line_tax_minor;

			$grouped[ $key ]['items'][]           = $item;
			$grouped[ $key ]['subtotal_minor']   += $line_subtotal_minor;
			$grouped[ $key ]['tax_minor']        += $line_tax_minor;
			$grouped[ $key ]['signup_fee_minor'] += ( (int) $terms['signup_fee_minor'] ) * $qty;
		}

		if ( empty( $grouped ) ) {
			return;
		}

		$now_gmt = gmdate( 'Y-m-d H:i:s' );
		$sub_ids = array();

		foreach ( $grouped as $group ) {
			/** @var BillingSchedule $schedule */
			$schedule = $group['schedule'];
			$dates    = $schedule->compute_initial_dates( $now_gmt );

			$sub                       = new Subscription();
			$sub->parent_order_id      = $order->get_id();
			$sub->customer_id          = $order->get_customer_id();
			$sub->status               = SubscriptionStatus::PENDING;
			$sub->currency             = $currency;
			$sub->billing_period       = $schedule->get_period();
			$sub->billing_interval     = $schedule->get_interval();
			$sub->billing_length       = $schedule->get_length();
			$sub->trial_period         = $schedule->get_trial_period();
			$sub->trial_length         = $schedule->get_trial_length();
			$sub->signup_fee_minor     = (int) $group['signup_fee_minor'];
			$sub->shipping_minor       = $this->resolve_subscription_shipping_minor( $order, $group['items'], $currency );
			$sub->subtotal_minor       = (int) $group['subtotal_minor'];
			$sub->tax_minor            = (int) $group['tax_minor'];
			$sub->total_minor          = $sub->subtotal_minor + $sub->shipping_minor + $sub->tax_minor;
			$sub->payment_method       = $order->get_payment_method();
			$sub->payment_method_title = $order->get_payment_method_title();
			$sub->is_manual            = ! $this->gateway_registry->supports_automatic( $sub->payment_method );
			$sub->start_gmt            = $now_gmt;
			$sub->trial_end_gmt        = $dates['trial_end_gmt'];
			$sub->next_payment_gmt     = $dates['next_payment_gmt'];
			$sub->end_gmt              = $dates['end_gmt'];
			$sub->items                = $group['items'];

			/**
			 * Allow Pro add-on to adjust initial schedule dates or metadata (e.g. billing sync / currency lock).
			 *
			 * @param Subscription $sub   Subscription about to be created.
			 * @param \WC_Order    $order Parent WooCommerce order.
			 */
			do_action( 'velox_sub_before_create_subscription', $sub, $order );

			$new_id = $this->repository->create( $sub );
			if ( $new_id > 0 ) {
				$sub_ids[] = $new_id;
				$this->repository->log_event(
					$new_id,
					'created',
					sprintf(
						/* translators: %s: parent order number */
						__( 'Subscription created from Order #%s.', 'velox-subscriptions-for-woocommerce' ),
						$order->get_order_number()
					),
					'customer',
					$order->get_id()
				);
			}
		}

		if ( ! empty( $sub_ids ) ) {
			$order->update_meta_data( '_velox_sub_created', 'yes' );
			$order->update_meta_data( '_velox_sub_ids', $sub_ids );
			$order->save();
		}
	}

	/**
	 * Activate pending subscriptions (or complete pending renewal order) when an order is paid.
	 *
	 * @param int $order_id WooCommerce order ID.
	 */
	public function handle_order_paid( int $order_id ): void {
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof \WC_Order ) {
			return;
		}

		// Handle renewal or early-renewal order paid manually by customer.
		$renewal_sub_id = absint( $order->get_meta( '_velox_sub_renewal_for', true ) );
		if ( $renewal_sub_id > 0 && 'yes' !== $order->get_meta( '_velox_sub_renewal_applied', true ) ) {
			$this->apply_paid_renewal_order( $renewal_sub_id, $order );
			return;
		}

		// Handle initial parent order payment completion.
		$subscriptions = $this->repository->find_by_parent_order( $order_id );
		if ( empty( $subscriptions ) ) {
			return;
		}

		$driver = $this->gateway_registry->resolve( $order->get_payment_method() );
		$token  = $driver->extract_token_id_from_order( $order );

		foreach ( $subscriptions as $sub ) {
			if ( ! in_array( $sub->status, array( SubscriptionStatus::PENDING, SubscriptionStatus::ON_HOLD ), true ) ) {
				continue;
			}

			$now_gmt              = gmdate( 'Y-m-d H:i:s' );
			$schedule             = $sub->get_schedule();
			$dates                = $schedule->compute_initial_dates( $now_gmt );
			$sub->start_gmt       = $now_gmt;
			$sub->trial_end_gmt   = $dates['trial_end_gmt'];
			$sub->next_payment_gmt = $dates['next_payment_gmt'];
			$sub->end_gmt         = $dates['end_gmt'];
			$sub->last_payment_gmt = $now_gmt;
			$sub->payment_token_id = $token ?: $sub->payment_token_id;
			$sub->status          = $schedule->has_trial() ? SubscriptionStatus::TRIAL : SubscriptionStatus::ACTIVE;

			$this->repository->update( $sub );
			$this->scheduler->schedule_subscription_events( $sub );

			$this->repository->log_event(
				$sub->id,
				'activated',
				sprintf(
					/* translators: %s: status label */
					__( 'Subscription activated with status: %s.', 'velox-subscriptions-for-woocommerce' ),
					SubscriptionStatus::label( $sub->status )
				),
				'system',
				$order_id
			);

			do_action( 'velox_sub_subscription_activated', $sub, $order );
		}
	}

	/**
	 * Apply customer-completed renewal order back onto the subscription schedule.
	 *
	 * @param int       $subscription_id Subscription ID.
	 * @param \WC_Order $order           Paid renewal order.
	 */
	protected function apply_paid_renewal_order( int $subscription_id, \WC_Order $order ): void {
		$sub = $this->repository->find( $subscription_id );
		if ( null === $sub ) {
			return;
		}

		$now_gmt               = gmdate( 'Y-m-d H:i:s' );
		$anchor                = $sub->next_payment_gmt ?: $now_gmt;
		$sub->last_payment_gmt = $now_gmt;
		$sub->cycles_completed++;
		$sub->retry_count      = 0;
		$sub->status           = SubscriptionStatus::ACTIVE;
		$sub->next_payment_gmt = $sub->get_schedule()->calculate_next_payment_gmt( max( $anchor, $now_gmt ) );

		$driver = $this->gateway_registry->resolve( $order->get_payment_method() );
		$token  = $driver->extract_token_id_from_order( $order );
		if ( $token > 0 ) {
			$sub->payment_token_id = $token;
			$sub->payment_method   = $order->get_payment_method();
			$sub->is_manual        = ! $driver->supports_automatic_renewals();
		}

		if ( $sub->billing_length > 0 && $sub->cycles_completed >= $sub->billing_length ) {
			$sub->status           = SubscriptionStatus::EXPIRED;
			$sub->next_payment_gmt = null;
		}

		$this->repository->update( $sub );
		$this->scheduler->schedule_subscription_events( $sub );

		$order->update_meta_data( '_velox_sub_renewal_applied', 'yes' );
		$order->save();

		$this->repository->log_event(
			$sub->id,
			'payment_succeeded',
			sprintf(
				/* translators: %s: renewal order number */
				__( 'Customer paid renewal Order #%s.', 'velox-subscriptions-for-woocommerce' ),
				$order->get_order_number()
			),
			'customer',
			$order->get_id()
		);

		do_action( 'velox_sub_renewal_payment_succeeded', $sub, $order );
	}

	/**
	 * Determine recurring shipping minor amount (returns 0 if any item enforces one-time shipping only).
	 *
	 * @param \WC_Order          $order    Parent order.
	 * @param SubscriptionItem[] $items    Subscription items.
	 * @param string             $currency ISO-4217 currency.
	 * @return int
	 */
	protected function resolve_subscription_shipping_minor( \WC_Order $order, array $items, string $currency ): int {
		foreach ( $items as $item ) {
			$prod = wc_get_product( $item->product_id );
			if ( $prod instanceof \WC_Product && 'yes' === $prod->get_meta( '_velox_sub_one_time_shipping', true ) ) {
				return 0;
			}
		}
		return Money::from_major( $order->get_shipping_total(), $currency )->get_minor();
	}

	/**
	 * Cancel pending subscriptions if their initial parent order is cancelled.
	 *
	 * @param int $order_id Cancelled order ID.
	 */
	public function handle_order_cancelled( int $order_id ): void {
		$subscriptions = $this->repository->find_by_parent_order( $order_id );
		foreach ( $subscriptions as $sub ) {
			if ( SubscriptionStatus::PENDING === $sub->status ) {
				$sub->status        = SubscriptionStatus::CANCELLED;
				$sub->cancelled_gmt = gmdate( 'Y-m-d H:i:s' );
				$this->repository->update( $sub );
				$this->scheduler->clear_subscription_events( $sub->id );
				$this->repository->log_event(
					$sub->id,
					'cancelled',
					__( 'Pending subscription cancelled because parent order was cancelled.', 'velox-subscriptions-for-woocommerce' ),
					'system',
					$order_id
				);
			}
		}
	}
}
