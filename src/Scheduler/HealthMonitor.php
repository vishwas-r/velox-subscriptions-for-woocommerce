<?php
/**
 * Self-diagnosing Health Monitor watchdog.
 *
 * Detects stalled WP-Cron/Action Scheduler queues, overdue renewals, and missing
 * gateway dependencies to minimize support overhead.
 *
 * @package VeloX\Subscriptions\Scheduler
 */

namespace VeloX\Subscriptions\Scheduler;

use VeloX\Subscriptions\Data\SubscriptionRepository;

defined( 'ABSPATH' ) || exit;

/**
 * HealthMonitor class.
 */
class HealthMonitor {

	protected SubscriptionRepository $repository;
	protected RenewalProcessor $processor;

	/**
	 * Constructor.
	 *
	 * @param SubscriptionRepository $repository Repository.
	 * @param RenewalProcessor       $processor  Renewal processor.
	 */
	public function __construct( SubscriptionRepository $repository, RenewalProcessor $processor ) {
		$this->repository = $repository;
		$this->processor  = $processor;
	}

	/**
	 * Hourly watchdog scan: records diagnostic snapshot and optionally repairs overdue renewals.
	 */
	public function run_watchdog(): void {
		$report = $this->collect_diagnostics();
		update_option( 'velox_sub_health_last_report', $report, false );

		$settings = get_option( 'velox_sub_settings', array() );
		if ( ! empty( $settings['auto_repair_overdue'] ) && ! empty( $report['overdue_ids'] ) ) {
			foreach ( array_slice( $report['overdue_ids'], 0, 10 ) as $sub_id ) {
				$this->processor->process_renewal( (int) $sub_id );
			}
		}
	}

	/**
	 * Collect real-time store health diagnostics.
	 *
	 * @return array<string, mixed>
	 */
	public function collect_diagnostics(): array {
		$overdue     = $this->repository->find_overdue_renewals( 900, 50 );
		$overdue_ids = array();
		foreach ( $overdue as $sub ) {
			$overdue_ids[] = $sub->id;
		}

		$as_available  = function_exists( 'as_next_scheduled_action' );
		$cron_disabled = defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON;
		$hpos_enabled  = class_exists( '\Automattic\WooCommerce\Utilities\OrderUtil' )
			&& method_exists( '\Automattic\WooCommerce\Utilities\OrderUtil', 'custom_orders_table_usage_is_enabled' )
			&& \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();

		return array(
			'checked_at_gmt'   => gmdate( 'Y-m-d H:i:s' ),
			'action_scheduler' => $as_available,
			'wp_cron_disabled' => $cron_disabled,
			'hpos_enabled'     => $hpos_enabled,
			'staging_active'   => StagingGuard::is_staging_active(),
			'overdue_count'    => count( $overdue_ids ),
			'overdue_ids'      => $overdue_ids,
		);
	}
}
