<?php
/**
 * Per-subscription Action Scheduler manager.
 *
 * Uses WooCommerce's bundled Action Scheduler queue so each subscription
 * schedules lightweight single-event callbacks instead of heavy hourly batch SQL scans.
 *
 * @package VeloX\Subscriptions\Scheduler
 */

namespace VeloX\Subscriptions\Scheduler;

use VeloX\Subscriptions\Domain\Subscription;
use VeloX\Subscriptions\Domain\SubscriptionStatus;

defined( 'ABSPATH' ) || exit;

/**
 * ActionSchedulerRunner class.
 */
class ActionSchedulerRunner {

	public const ACTION_GROUP      = 'velox_subscriptions';
	public const HOOK_TRIAL_END    = 'velox_sub_trial_ended';
	public const HOOK_RENEWAL_DUE  = 'velox_sub_renewal_due';
	public const HOOK_EXPIRATION   = 'velox_sub_expired';
	public const HOOK_RETRY_DUE    = 'velox_sub_retry_due';
	public const HOOK_AUTO_RESUME  = 'velox_sub_auto_resume';
	public const HOOK_HEALTH_CHECK = 'velox_sub_health_watchdog';

	/**
	 * Register Action Scheduler hooks.
	 *
	 * @param RenewalProcessor $processor Renewal processor.
	 * @param HealthMonitor    $monitor   Health monitor.
	 */
	public function init( RenewalProcessor $processor, HealthMonitor $monitor ): void {
		add_action( self::HOOK_TRIAL_END, array( $processor, 'handle_trial_end' ), 10, 1 );
		add_action( self::HOOK_RENEWAL_DUE, array( $processor, 'process_renewal' ), 10, 1 );
		add_action( self::HOOK_EXPIRATION, array( $processor, 'handle_expiration' ), 10, 1 );
		add_action( self::HOOK_AUTO_RESUME, array( $processor, 'handle_auto_resume' ), 10, 1 );
		add_action( self::HOOK_HEALTH_CHECK, array( $monitor, 'run_watchdog' ) );

		add_action( 'init', array( $this, 'ensure_watchdog_scheduled' ) );
	}

	/**
	 * Ensure hourly recurring health watchdog is registered in Action Scheduler.
	 */
	public function ensure_watchdog_scheduled(): void {
		if ( ! function_exists( 'as_next_scheduled_action' ) || ! function_exists( 'as_schedule_recurring_action' ) ) {
			return;
		}
		if ( false === as_next_scheduled_action( self::HOOK_HEALTH_CHECK, array(), self::ACTION_GROUP ) ) {
			as_schedule_recurring_action( time() + HOUR_IN_SECONDS, HOUR_IN_SECONDS, self::HOOK_HEALTH_CHECK, array(), self::ACTION_GROUP );
		}
	}

	/**
	 * Synchronize scheduled actions with a subscription's current status and UTC timestamps.
	 *
	 * @param Subscription $subscription Subscription entity.
	 */
	public function schedule_subscription_events( Subscription $subscription ): void {
		$this->clear_subscription_events( $subscription->id );

		if ( ! function_exists( 'as_schedule_single_action' ) ) {
			return;
		}

		$args = array( 'subscription_id' => $subscription->id );

		if ( SubscriptionStatus::TRIAL === $subscription->status && ! empty( $subscription->trial_end_gmt ) ) {
			$trial_ts = strtotime( $subscription->trial_end_gmt . ' UTC' );
			if ( false !== $trial_ts ) {
				as_schedule_single_action( max( time() + 5, $trial_ts ), self::HOOK_TRIAL_END, $args, self::ACTION_GROUP );
			}
		}

		if ( in_array( $subscription->status, array( SubscriptionStatus::ACTIVE, SubscriptionStatus::TRIAL ), true ) && ! empty( $subscription->next_payment_gmt ) ) {
			$next_ts = strtotime( $subscription->next_payment_gmt . ' UTC' );
			if ( false !== $next_ts ) {
				as_schedule_single_action( max( time() + 5, $next_ts ), self::HOOK_RENEWAL_DUE, $args, self::ACTION_GROUP );
			}
		}

		if ( ! in_array( $subscription->status, SubscriptionStatus::ended_statuses(), true ) && ! empty( $subscription->end_gmt ) ) {
			$end_ts = strtotime( $subscription->end_gmt . ' UTC' );
			if ( false !== $end_ts ) {
				as_schedule_single_action( max( time() + 5, $end_ts ), self::HOOK_EXPIRATION, $args, self::ACTION_GROUP );
			}
		}
	}

	/**
	 * Clear all pending single actions for a subscription ID.
	 *
	 * @param int $subscription_id Subscription ID.
	 */
	public function clear_subscription_events( int $subscription_id ): void {
		if ( ! function_exists( 'as_unschedule_all_actions' ) ) {
			return;
		}

		$args = array( 'subscription_id' => $subscription_id );
		as_unschedule_all_actions( self::HOOK_TRIAL_END, $args, self::ACTION_GROUP );
		as_unschedule_all_actions( self::HOOK_RENEWAL_DUE, $args, self::ACTION_GROUP );
		as_unschedule_all_actions( self::HOOK_EXPIRATION, $args, self::ACTION_GROUP );
		as_unschedule_all_actions( self::HOOK_RETRY_DUE, $args, self::ACTION_GROUP );
		as_unschedule_all_actions( self::HOOK_AUTO_RESUME, $args, self::ACTION_GROUP );
	}

	/**
	 * Schedule automatic resume when max pause days limit is configured.
	 *
	 * @param int $subscription_id Subscription ID.
	 * @param int $max_days        Days until auto-resume.
	 */
	public function schedule_auto_resume( int $subscription_id, int $max_days ): void {
		if ( $max_days <= 0 || ! function_exists( 'as_schedule_single_action' ) ) {
			return;
		}
		as_schedule_single_action(
			time() + ( $max_days * DAY_IN_SECONDS ),
			self::HOOK_AUTO_RESUME,
			array( 'subscription_id' => $subscription_id ),
			self::ACTION_GROUP
		);
	}
}
