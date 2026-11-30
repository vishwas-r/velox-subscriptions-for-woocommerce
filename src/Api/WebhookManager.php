<?php
/**
 * Registers VeloX Subscription webhook topics inside WooCommerce Webhooks.
 *
 * Allows stores and external automation tools (Zapier, n8n, Make) to subscribe
 * to subscription lifecycle events directly in WooCommerce -> Settings -> Advanced -> Webhooks.
 *
 * @package VeloX\Subscriptions\Api
 */

namespace VeloX\Subscriptions\Api;

use VeloX\Subscriptions\Data\SubscriptionRepository;
use VeloX\Subscriptions\Domain\Subscription;

defined( 'ABSPATH' ) || exit;

/**
 * WebhookManager class.
 */
class WebhookManager {

	protected SubscriptionRepository $repository;

	/**
	 * Constructor.
	 *
	 * @param SubscriptionRepository $repository Repository.
	 */
	public function __construct( SubscriptionRepository $repository ) {
		$this->repository = $repository;
	}

	/**
	 * Register WooCommerce Webhook integration filters.
	 */
	public function init(): void {
		add_filter( 'woocommerce_webhook_topic_hooks', array( $this, 'register_topic_hooks' ), 10, 2 );
		add_filter( 'woocommerce_webhook_topics', array( $this, 'register_topic_labels' ) );
		add_filter( 'woocommerce_valid_webhook_resources', array( $this, 'register_resource' ) );
		add_filter( 'woocommerce_valid_webhook_events', array( $this, 'register_events' ) );
		add_filter( 'woocommerce_webhook_payload', array( $this, 'build_payload' ), 10, 4 );
	}

	/**
	 * Add 'velox_subscription' to valid WooCommerce webhook resources.
	 *
	 * @param string[] $resources Existing resources.
	 * @return string[]
	 */
	public function register_resource( array $resources ): array {
		$resources[] = 'velox_subscription';
		return array_unique( $resources );
	}

	/**
	 * Register custom subscription event names.
	 *
	 * @param string[] $events Existing event slugs.
	 * @return string[]
	 */
	public function register_events( array $events ): array {
		return array_unique(
			array_merge(
				$events,
				array( 'activated', 'renewed', 'payment_failed', 'cancelled', 'expired' )
			)
		);
	}

	/**
	 * Map WooCommerce webhook topic slugs to VeloX internal action hooks.
	 *
	 * @param array<string, string[]> $topic_hooks Existing topic hooks.
	 * @param \WC_Webhook             $webhook     Webhook instance.
	 * @return array<string, string[]>
	 */
	public function register_topic_hooks( array $topic_hooks, $webhook ): array {
		unset( $webhook );
		$topic_hooks['velox_subscription.activated']      = array( 'velox_sub_subscription_activated' );
		$topic_hooks['velox_subscription.renewed']        = array( 'velox_sub_renewal_payment_succeeded' );
		$topic_hooks['velox_subscription.payment_failed'] = array( 'velox_sub_payment_failed' );
		$topic_hooks['velox_subscription.cancelled']      = array( 'velox_sub_subscription_cancelled' );
		$topic_hooks['velox_subscription.expired']        = array( 'velox_sub_subscription_expired' );
		return $topic_hooks;
	}

	/**
	 * Register human-readable topic labels in WooCommerce Webhooks dropdown.
	 *
	 * @param array<string, string> $topics Existing topics.
	 * @return array<string, string>
	 */
	public function register_topic_labels( array $topics ): array {
		$topics['velox_subscription.activated']      = __( 'VeloX Subscription activated', 'velox-subscriptions-for-woocommerce' );
		$topics['velox_subscription.renewed']        = __( 'VeloX Subscription renewed', 'velox-subscriptions-for-woocommerce' );
		$topics['velox_subscription.payment_failed'] = __( 'VeloX Subscription payment failed', 'velox-subscriptions-for-woocommerce' );
		$topics['velox_subscription.cancelled']      = __( 'VeloX Subscription cancelled', 'velox-subscriptions-for-woocommerce' );
		$topics['velox_subscription.expired']        = __( 'VeloX Subscription expired', 'velox-subscriptions-for-woocommerce' );
		return $topics;
	}

	/**
	 * Format webhook payload when resource matches velox_subscription.
	 *
	 * @param array<string, mixed> $payload     Default payload.
	 * @param string               $resource    Resource slug.
	 * @param mixed                $resource_id Subscription object or ID.
	 * @param int                  $webhook_id  Webhook ID.
	 * @return array<string, mixed>
	 */
	public function build_payload( array $payload, string $resource, $resource_id, int $webhook_id ): array {
		unset( $webhook_id );
		if ( 'velox_subscription' !== $resource ) {
			return $payload;
		}

		$sub = $resource_id instanceof Subscription
			? $resource_id
			: $this->repository->find( absint( $resource_id ) );

		if ( ! $sub instanceof Subscription ) {
			return $payload;
		}

		return array(
			'id'               => $sub->id,
			'status'           => $sub->status,
			'customer_id'      => $sub->customer_id,
			'parent_order_id'  => $sub->parent_order_id,
			'currency'         => $sub->currency,
			'total'            => $sub->get_total_money()->to_major_string(),
			'billing_period'   => $sub->billing_period,
			'billing_interval' => $sub->billing_interval,
			'cycles_completed' => $sub->cycles_completed,
			'next_payment_gmt' => $sub->next_payment_gmt,
		);
	}
}
