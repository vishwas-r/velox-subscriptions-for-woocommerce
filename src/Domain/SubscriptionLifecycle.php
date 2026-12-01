<?php
/**
 * Shared subscription lifecycle transition engine enforcing store settings,
 * pause limits, auto-resume scheduling, and event audit logging consistently
 * across Admin, My Account, and REST API endpoints.
 *
 * @package VeloX\Subscriptions\Domain
 */

namespace VeloX\Subscriptions\Domain;

use VeloX\Subscriptions\Data\SubscriptionRepository;
use VeloX\Subscriptions\Scheduler\ActionSchedulerRunner;

defined( 'ABSPATH' ) || exit;

/**
 * SubscriptionLifecycle class.
 */
class SubscriptionLifecycle {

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
	 * Retrieve normalized store settings array.
	 *
	 * @return array<string, mixed>
	 */
	public static function get_settings(): array {
		$settings = get_option( 'velox_sub_settings', array() );
		return is_array( $settings ) ? $settings : array();
	}

	/**
	 * Check whether customer pause/resume self-service is enabled in settings.
	 *
	 * @param array<string, mixed>|null $settings Optional settings array.
	 * @return bool
	 */
	public static function is_customer_pause_enabled( ?array $settings = null ): bool {
		$settings = null !== $settings ? $settings : self::get_settings();
		return ! isset( $settings['customer_can_pause'] ) || ! empty( $settings['customer_can_pause'] );
	}

	/**
	 * Check whether customer self-service cancellation is enabled in settings.
	 *
	 * @param array<string, mixed>|null $settings Optional settings array.
	 * @return bool
	 */
	public static function is_customer_cancel_enabled( ?array $settings = null ): bool {
		$settings = null !== $settings ? $settings : self::get_settings();
		return ! isset( $settings['customer_can_cancel'] ) || ! empty( $settings['customer_can_cancel'] );
	}

	/**
	 * Verify that store settings and limits allow a customer-initiated transition.
	 *
	 * @param Subscription $sub Subscription entity.
	 * @param string       $op  Transition slug (pause, resume, cancel, skip, skip_next).
	 * @return bool|\WP_Error True if allowed, WP_Error (403) otherwise.
	 */
	public function authorize_customer_transition( Subscription $sub, string $op ) {
		$op       = 'skip_next' === $op ? 'skip' : $op;
		$settings = self::get_settings();

		if ( 'pause' === $op ) {
			if ( ! self::is_customer_pause_enabled( $settings ) ) {
				return new \WP_Error(
					'velox_sub_pause_disabled',
					__( 'Customer pausing is disabled for this store.', 'velox-subscriptions-for-woocommerce' ),
					array( 'status' => 403 )
				);
			}
			$max_pauses  = absint( $settings['max_pauses'] ?? 0 );
			$pause_count = absint( $sub->meta['pause_count'] ?? 0 );
			if ( $max_pauses > 0 && $pause_count >= $max_pauses ) {
				return new \WP_Error(
					'velox_sub_pause_limit_reached',
					__( 'You have reached the maximum number of pauses allowed for this subscription.', 'velox-subscriptions-for-woocommerce' ),
					array( 'status' => 403 )
				);
			}
		} elseif ( 'resume' === $op ) {
			if ( ! self::is_customer_pause_enabled( $settings ) ) {
				return new \WP_Error(
					'velox_sub_pause_disabled',
					__( 'Customer pause and resume actions are disabled for this store.', 'velox-subscriptions-for-woocommerce' ),
					array( 'status' => 403 )
				);
			}
		} elseif ( 'cancel' === $op ) {
			if ( ! self::is_customer_cancel_enabled( $settings ) ) {
				return new \WP_Error(
					'velox_sub_cancel_disabled',
					__( 'Customer self-service cancellation is disabled for this store.', 'velox-subscriptions-for-woocommerce' ),
					array( 'status' => 403 )
				);
			}
		}

		return true;
	}

	/**
	 * Execute a validated subscription lifecycle transition.
	 *
	 * @param Subscription         $sub     Subscription entity.
	 * @param string               $op      Transition slug (pause, resume, cancel, skip, skip_next).
	 * @param string               $actor   Actor role ('customer' or 'admin').
	 * @param array<string, mixed> $context Optional transition metadata (source, reason, feedback).
	 * @return Subscription|\WP_Error Updated subscription or WP_Error.
	 */
	public function transition( Subscription $sub, string $op, string $actor, array $context = array() ) {
		$op = 'skip_next' === $op ? 'skip' : $op;

		if ( 'customer' === $actor ) {
			$authorized = $this->authorize_customer_transition( $sub, $op );
			if ( is_wp_error( $authorized ) ) {
				return $authorized;
			}
		}

		if ( 'pause' === $op ) {
			return $this->apply_pause( $sub, $actor, $context );
		}
		if ( 'resume' === $op ) {
			return $this->apply_resume( $sub, $actor, $context );
		}
		if ( 'cancel' === $op ) {
			return $this->apply_cancel( $sub, $actor, $context );
		}
		if ( 'skip' === $op ) {
			return $this->apply_skip( $sub, $actor, $context );
		}

		return new \WP_Error(
			'velox_sub_invalid_transition',
			__( 'Invalid subscription transition.', 'velox-subscriptions-for-woocommerce' ),
			array( 'status' => 400 )
		);
	}

	/**
	 * Transition an active/trial subscription to paused status.
	 *
	 * @param Subscription         $sub     Subscription entity.
	 * @param string               $actor   Actor role.
	 * @param array<string, mixed> $context Context metadata.
	 * @return Subscription|\WP_Error
	 */
	protected function apply_pause( Subscription $sub, string $actor, array $context ) {
		if ( ! SubscriptionStatus::can_pause( $sub->status ) ) {
			return new \WP_Error(
				'velox_sub_invalid_transition',
				__( 'Invalid subscription transition.', 'velox-subscriptions-for-woocommerce' ),
				array( 'status' => 400 )
			);
		}

		$settings = self::get_settings();
		if ( 'customer' === $actor ) {
			$pause_count              = absint( $sub->meta['pause_count'] ?? 0 );
			$sub->meta['pause_count'] = $pause_count + 1;
		}

		$sub->status     = SubscriptionStatus::PAUSED;
		$sub->paused_gmt = gmdate( 'Y-m-d H:i:s' );
		$this->repository->update( $sub );
		$this->scheduler->clear_subscription_events( $sub->id );

		if ( 'customer' === $actor ) {
			$max_days = absint( $settings['max_pause_days'] ?? 0 );
			if ( $max_days > 0 ) {
				$this->scheduler->schedule_auto_resume( $sub->id, $max_days );
			}
		}

		$message = $this->format_actor_message(
			$actor,
			$context,
			__( 'Paused via REST API.', 'velox-subscriptions-for-woocommerce' ),
			__( 'Subscription paused by customer.', 'velox-subscriptions-for-woocommerce' ),
			__( 'Paused by store admin.', 'velox-subscriptions-for-woocommerce' )
		);
		$this->repository->log_event( $sub->id, 'paused', $message, $actor );

		return $sub;
	}

	/**
	 * Transition a paused subscription back to active status.
	 *
	 * @param Subscription         $sub     Subscription entity.
	 * @param string               $actor   Actor role.
	 * @param array<string, mixed> $context Context metadata.
	 * @return Subscription|\WP_Error
	 */
	protected function apply_resume( Subscription $sub, string $actor, array $context ) {
		if ( ! SubscriptionStatus::can_resume( $sub->status ) ) {
			return new \WP_Error(
				'velox_sub_invalid_transition',
				__( 'Invalid subscription transition.', 'velox-subscriptions-for-woocommerce' ),
				array( 'status' => 400 )
			);
		}

		$sub->status           = SubscriptionStatus::ACTIVE;
		$sub->paused_gmt       = null;
		$sub->next_payment_gmt = $sub->get_schedule()->calculate_next_payment_gmt( gmdate( 'Y-m-d H:i:s' ) );
		$this->repository->update( $sub );
		$this->scheduler->schedule_subscription_events( $sub );

		$message = $this->format_actor_message(
			$actor,
			$context,
			__( 'Resumed via REST API.', 'velox-subscriptions-for-woocommerce' ),
			__( 'Subscription resumed by customer.', 'velox-subscriptions-for-woocommerce' ),
			__( 'Resumed by store admin.', 'velox-subscriptions-for-woocommerce' )
		);
		$this->repository->log_event( $sub->id, 'resumed', $message, $actor );

		return $sub;
	}

	/**
	 * Cancel an active, trialing, paused, or on-hold subscription.
	 *
	 * @param Subscription         $sub     Subscription entity.
	 * @param string               $actor   Actor role.
	 * @param array<string, mixed> $context Context metadata.
	 * @return Subscription|\WP_Error
	 */
	protected function apply_cancel( Subscription $sub, string $actor, array $context ) {
		if ( ! SubscriptionStatus::can_cancel( $sub->status ) ) {
			return new \WP_Error(
				'velox_sub_invalid_transition',
				__( 'Invalid subscription transition.', 'velox-subscriptions-for-woocommerce' ),
				array( 'status' => 400 )
			);
		}

		$reason   = isset( $context['reason'] ) ? sanitize_key( (string) $context['reason'] ) : '';
		$feedback = isset( $context['feedback'] ) ? sanitize_textarea_field( (string) $context['feedback'] ) : '';

		if ( 'customer' === $actor ) {
			/**
			 * Allow Pro CancellationSaver to intercept and present retention offer before final cancellation.
			 *
			 * @param bool         $proceed  Whether to proceed with cancellation.
			 * @param Subscription $sub      Subscription entity.
			 * @param string       $reason   Selected cancel reason.
			 * @param string       $feedback Customer feedback.
			 */
			$proceed = (bool) apply_filters( 'velox_sub_before_customer_cancel', true, $sub, $reason, $feedback );
			if ( ! $proceed ) {
				return new \WP_Error(
					'velox_sub_cancel_intercepted',
					__( 'Cancellation was intercepted before completion.', 'velox-subscriptions-for-woocommerce' ),
					array( 'status' => 409 )
				);
			}
		}

		$sub->status           = SubscriptionStatus::CANCELLED;
		$sub->cancelled_gmt    = gmdate( 'Y-m-d H:i:s' );
		$sub->next_payment_gmt = null;
		if ( '' !== $reason ) {
			$sub->cancel_reason = $reason;
		}
		if ( '' !== $feedback ) {
			$sub->cancel_feedback = $feedback;
		}

		$this->repository->update( $sub );
		$this->scheduler->clear_subscription_events( $sub->id );

		if ( 'rest' === ( $context['source'] ?? '' ) ) {
			$message = __( 'Cancelled via REST API.', 'velox-subscriptions-for-woocommerce' );
		} elseif ( 'customer' === $actor ) {
			$message = sprintf(
				/* translators: %s: cancel reason code */
				__( 'Cancelled by customer (reason: %s).', 'velox-subscriptions-for-woocommerce' ),
				'' !== $reason ? $reason : 'none'
			);
		} else {
			$message = __( 'Cancelled by store admin.', 'velox-subscriptions-for-woocommerce' );
		}

		$this->repository->log_event( $sub->id, 'cancelled', $message, $actor );
		do_action( 'velox_sub_subscription_cancelled', $sub );

		return $sub;
	}

	/**
	 * Skip the upcoming scheduled renewal cycle forward by one interval.
	 *
	 * @param Subscription         $sub     Subscription entity.
	 * @param string               $actor   Actor role.
	 * @param array<string, mixed> $context Context metadata.
	 * @return Subscription|\WP_Error
	 */
	protected function apply_skip( Subscription $sub, string $actor, array $context ) {
		if ( SubscriptionStatus::ACTIVE !== $sub->status || empty( $sub->next_payment_gmt ) ) {
			return new \WP_Error(
				'velox_sub_invalid_transition',
				__( 'Invalid subscription transition.', 'velox-subscriptions-for-woocommerce' ),
				array( 'status' => 400 )
			);
		}

		$sub->next_payment_gmt = $sub->get_schedule()->calculate_next_payment_gmt( $sub->next_payment_gmt );
		$this->repository->update( $sub );
		$this->scheduler->schedule_subscription_events( $sub );

		$message = $this->format_actor_message(
			$actor,
			$context,
			__( 'Next renewal cycle skipped via REST API.', 'velox-subscriptions-for-woocommerce' ),
			__( 'Customer skipped next renewal cycle.', 'velox-subscriptions-for-woocommerce' ),
			__( 'Next renewal cycle skipped by store admin.', 'velox-subscriptions-for-woocommerce' )
		);
		$this->repository->log_event( $sub->id, 'skipped', $message, $actor );

		return $sub;
	}

	/**
	 * Select appropriate audit log text for transition actor/source.
	 *
	 * @param string               $actor        Actor role.
	 * @param array<string, mixed> $context      Context metadata.
	 * @param string               $rest_msg     Message when triggered via REST.
	 * @param string               $customer_msg Message when triggered via My Account.
	 * @param string               $admin_msg    Message when triggered via WP Admin.
	 * @return string
	 */
	protected function format_actor_message(
		string $actor,
		array $context,
		string $rest_msg,
		string $customer_msg,
		string $admin_msg
	): string {
		if ( 'rest' === ( $context['source'] ?? '' ) ) {
			return $rest_msg;
		}
		return 'customer' === $actor ? $customer_msg : $admin_msg;
	}
}
