<?php
/**
 * Unit tests for UTC-only BillingSchedule calculations and month-end clamping.
 *
 * @package VeloX\Subscriptions\Tests\Unit
 */

namespace VeloX\Subscriptions\Tests\Unit;

use PHPUnit\Framework\TestCase;
use VeloX\Subscriptions\Domain\BillingSchedule;

/**
 * BillingScheduleTest class.
 */
class BillingScheduleTest extends TestCase {

	public function test_month_end_rollover_clamps_to_february(): void {
		$schedule = new BillingSchedule( 'month', 1 );
		$next     = $schedule->calculate_next_payment_gmt( '2026-01-31 10:00:00' );
		$this->assertSame( '2026-02-28 10:00:00', $next );
	}

	public function test_leap_year_month_end_rollover(): void {
		$schedule = new BillingSchedule( 'month', 1 );
		$next     = $schedule->calculate_next_payment_gmt( '2024-01-31 12:00:00' );
		$this->assertSame( '2024-02-29 12:00:00', $next );
	}

	public function test_trial_and_finite_length_dates(): void {
		$schedule = new BillingSchedule( 'month', 1, 3, 'day', 7 );
		$dates    = $schedule->compute_initial_dates( '2026-05-01 08:00:00' );

		$this->assertSame( '2026-05-08 08:00:00', $dates['trial_end_gmt'] );
		$this->assertSame( '2026-05-08 08:00:00', $dates['next_payment_gmt'] );
		$this->assertSame( '2026-08-08 08:00:00', $dates['end_gmt'] );
	}

	public function test_annual_mrr_normalization(): void {
		$schedule = new BillingSchedule( 'year', 1 );
		$this->assertSame( 1000, $schedule->normalize_to_monthly_minor( 12000 ) );
	}
}
