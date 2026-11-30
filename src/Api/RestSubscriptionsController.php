<?php
/**
 * WordPress REST API Controller for VeloX Subscriptions (/wp-json/velox-sub/v1).
 *
 * @package VeloX\Subscriptions\Api
 */

namespace VeloX\Subscriptions\Api;

use VeloX\Subscriptions\Data\SubscriptionRepository;
use VeloX\Subscriptions\Domain\Subscription;
use VeloX\Subscriptions\Domain\SubscriptionStatus;
use VeloX\Subscriptions\Scheduler\ActionSchedulerRunner;

defined( 'ABSPATH' ) || exit;

/**
 * RestSubscriptionsController class.
 */
class RestSubscriptionsController {

	public const NAMESPACE = 'velox-sub/v1';

	protected SubscriptionRepository $repository;
	protected ActionSchedulerRunner $scheduler;

	/**
	 * Constructor.
	 *
	 * @param SubscriptionRepository $repository Repository.
	 * @param ActionSchedulerRunner  $scheduler  Scheduler.
	 */
	public function __construct( SubscriptionRepository $repository, ActionSchedulerRunner $scheduler ) {
		$this->repository = $repository;
		$this->scheduler  = $scheduler;
	}

	/**
	 * Register REST API routes.
	 */
	public function init(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	/**
	 * Register endpoints under velox-sub/v1.
	 */
	public function register_routes(): void {
		register_rest_route(
			self::NAMESPACE,
			'/subscriptions',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'list_subscriptions' ),
				'permission_callback' => array( $this, 'can_list' ),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/subscriptions/(?P<id>\d+)',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_subscription' ),
				'permission_callback' => array( $this, 'can_access_item' ),
			)
		);

		foreach ( array( 'pause', 'resume', 'cancel', 'skip' ) as $op ) {
			register_rest_route(
				self::NAMESPACE,
				'/subscriptions/(?P<id>\d+)/' . $op,
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => function ( \WP_REST_Request $request ) use ( $op ) {
						return $this->transition_subscription( $request, $op );
					},
					'permission_callback' => array( $this, 'can_access_item' ),
				)
			);
		}
	}

	/**
	 * List permission check (authenticated user or WooCommerce manager).
	 *
	 * @return bool
	 */
	public function can_list(): bool {
		return is_user_logged_in();
	}

	/**
	 * Single-subscription permission check (admin or owning customer).
	 *
	 * @param \WP_REST_Request $request REST request.
	 * @return bool
	 */
	public function can_access_item( \WP_REST_Request $request ): bool {
		if ( current_user_can( 'manage_woocommerce' ) ) {
			return true;
		}
		if ( ! is_user_logged_in() ) {
			return false;
		}
		$sub = $this->repository->find( absint( $request['id'] ) );
		return $sub instanceof Subscription && (int) $sub->customer_id === get_current_user_id();
	}

	/**
	 * Return paginated subscriptions (admins see all; customers see their own).
	 *
	 * @param \WP_REST_Request $request REST request.
	 * @return \WP_REST_Response
	 */
	public function list_subscriptions( \WP_REST_Request $request ): \WP_REST_Response {
		$limit = max( 1, min( 100, absint( $request->get_param( 'per_page' ) ?: 20 ) ) );
		$page  = max( 1, absint( $request->get_param( 'page' ) ?: 1 ) );

		if ( current_user_can( 'manage_woocommerce' ) ) {
			$res = $this->repository->query(
				array(
					'status' => sanitize_key( (string) $request->get_param( 'status' ) ),
					'limit'  => $limit,
					'offset' => ( $page - 1 ) * $limit,
				)
			);
			$subs = $res['items'];
		} else {
			$subs = $this->repository->find_by_customer( get_current_user_id(), $limit, ( $page - 1 ) * $limit );
		}

		$data = array();
		foreach ( $subs as $sub ) {
			$data[] = $this->serialize_subscription( $sub );
		}

		return new \WP_REST_Response( $data, 200 );
	}

	/**
	 * Return single subscription payload.
	 *
	 * @param \WP_REST_Request $request REST request.
	 * @return \WP_REST_Response
	 */
	public function get_subscription( \WP_REST_Request $request ): \WP_REST_Response {
		$sub = $this->repository->find( absint( $request['id'] ) );
		if ( null === $sub ) {
			return new \WP_REST_Response( array( 'message' => __( 'Subscription not found.', 'velox-subscriptions-for-woocommerce' ) ), 404 );
		}
		return new \WP_REST_Response( $this->serialize_subscription( $sub ), 200 );
	}

	/**
	 * Execute pause / resume / cancel / skip transition via REST API.
	 *
	 * @param \WP_REST_Request $request REST request.
	 * @param string           $op      Transition slug.
	 * @return \WP_REST_Response
	 */
	public function transition_subscription( \WP_REST_Request $request, string $op ): \WP_REST_Response {
		$sub = $this->repository->find( absint( $request['id'] ) );
		if ( null === $sub ) {
			return new \WP_REST_Response( array( 'message' => __( 'Subscription not found.', 'velox-subscriptions-for-woocommerce' ) ), 404 );
		}

		$actor = current_user_can( 'manage_woocommerce' ) ? 'admin' : 'customer';

		if ( 'pause' === $op && SubscriptionStatus::can_pause( $sub->status ) ) {
			$sub->status     = SubscriptionStatus::PAUSED;
			$sub->paused_gmt = gmdate( 'Y-m-d H:i:s' );
			$this->repository->update( $sub );
			$this->scheduler->clear_subscription_events( $sub->id );
			$this->repository->log_event( $sub->id, 'paused', __( 'Paused via REST API.', 'velox-subscriptions-for-woocommerce' ), $actor );
		} elseif ( 'resume' === $op && SubscriptionStatus::can_resume( $sub->status ) ) {
			$sub->status           = SubscriptionStatus::ACTIVE;
			$sub->paused_gmt       = null;
			$sub->next_payment_gmt = $sub->get_schedule()->calculate_next_payment_gmt( gmdate( 'Y-m-d H:i:s' ) );
			$this->repository->update( $sub );
			$this->scheduler->schedule_subscription_events( $sub );
			$this->repository->log_event( $sub->id, 'resumed', __( 'Resumed via REST API.', 'velox-subscriptions-for-woocommerce' ), $actor );
		} elseif ( 'cancel' === $op && SubscriptionStatus::can_cancel( $sub->status ) ) {
			$sub->status           = SubscriptionStatus::CANCELLED;
			$sub->cancelled_gmt    = gmdate( 'Y-m-d H:i:s' );
			$sub->next_payment_gmt = null;
			$this->repository->update( $sub );
			$this->scheduler->clear_subscription_events( $sub->id );
			$this->repository->log_event( $sub->id, 'cancelled', __( 'Cancelled via REST API.', 'velox-subscriptions-for-woocommerce' ), $actor );
			do_action( 'velox_sub_subscription_cancelled', $sub );
		} elseif ( 'skip' === $op && SubscriptionStatus::ACTIVE === $sub->status && ! empty( $sub->next_payment_gmt ) ) {
			$sub->next_payment_gmt = $sub->get_schedule()->calculate_next_payment_gmt( $sub->next_payment_gmt );
			$this->repository->update( $sub );
			$this->scheduler->schedule_subscription_events( $sub );
			$this->repository->log_event( $sub->id, 'skipped', __( 'Next renewal cycle skipped via REST API.', 'velox-subscriptions-for-woocommerce' ), $actor );
		} else {
			return new \WP_REST_Response( array( 'message' => __( 'Invalid subscription transition.', 'velox-subscriptions-for-woocommerce' ) ), 400 );
		}

		return new \WP_REST_Response( $this->serialize_subscription( $sub ), 200 );
	}

	/**
	 * Serialize Subscription entity into clean REST JSON structure.
	 *
	 * @param Subscription $sub Subscription entity.
	 * @return array<string, mixed>
	 */
	protected function serialize_subscription( Subscription $sub ): array {
		return array(
			'id'               => $sub->id,
			'status'           => $sub->status,
			'customer_id'      => $sub->customer_id,
			'parent_order_id'  => $sub->parent_order_id,
			'currency'         => $sub->currency,
			'total'            => $sub->get_total_money()->to_major_string(),
			'billing_period'   => $sub->billing_period,
			'billing_interval' => $sub->billing_interval,
			'billing_length'   => $sub->billing_length,
			'cycles_completed' => $sub->cycles_completed,
			'next_payment_gmt' => $sub->next_payment_gmt,
			'trial_end_gmt'    => $sub->trial_end_gmt,
			'end_gmt'          => $sub->end_gmt,
			'payment_method'   => $sub->payment_method,
			'created_gmt'      => $sub->created_gmt,
		);
	}
}
