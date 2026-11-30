<?php
/**
 * UTC-only billing schedule arithmetic and validation.
 *
 * Handles month-end rollover deterministically (e.g. Jan 31 + 1 month = Feb 28/29)
 * and calculates trial ends, next payments, and finite expiration dates.
 *
 * @package VeloX\Subscriptions\Domain
 */

namespace VeloX\Subscriptions\Domain;

use DateInterval;
use DateTimeImmutable;
use DateTimeZone;

defined( 'ABSPATH' ) || exit;

/**
 * BillingSchedule class.
 */
class BillingSchedule {

	/**
	 * Supported period units.
	 */
	public const VALID_PERIODS = array( 'day', 'week', 'month', 'year' );

	/**
	 * Billing period unit (day|week|month|year).
	 *
	 * @var string
	 */
	protected string $period;

	/**
	 * Billing interval (1..365).
	 *
	 * @var int
	 */
	protected int $interval;

	/**
	 * Total billing cycles (0 = unlimited until cancelled).
	 *
	 * @var int
	 */
	protected int $length;

	/**
	 * Trial period unit (empty string if no trial).
	 *
	 * @var string
	 */
	protected string $trial_period;

	/**
	 * Trial duration count (0 = no trial).
	 *
	 * @var int
	 */
	protected int $trial_length;

	/**
	 * Constructor.
	 *
	 * @param string $period       Billing unit.
	 * @param int    $interval     Billing interval count.
	 * @param int    $length       Total billing cycles (0 = indefinite).
	 * @param string $trial_period Trial unit.
	 * @param int    $trial_length Trial length count.
	 */
	public function __construct(
		string $period = 'month',
		int $interval = 1,
		int $length = 0,
		string $trial_period = '',
		int $trial_length = 0
	) {
		$this->period       = self::normalize_period( $period );
		$this->interval     = max( 1, $interval );
		$this->length       = max( 0, $length );
		$this->trial_length = max( 0, $trial_length );
		$this->trial_period = $this->trial_length > 0 ? self::normalize_period( $trial_period ?: $this->period ) : '';
	}

	/**
	 * Normalize a period string to a supported unit.
	 *
	 * @param string $period Period input.
	 * @return string
	 */
	public static function normalize_period( string $period ): string {
		$clean = strtolower( trim( $period ) );
		return in_array( $clean, self::VALID_PERIODS, true ) ? $clean : 'month';
	}

	public function get_period(): string {
		return $this->period;
	}

	public function get_interval(): int {
		return $this->interval;
	}

	public function get_length(): int {
		return $this->length;
	}

	public function get_trial_period(): string {
		return $this->trial_period;
	}

	public function get_trial_length(): int {
		return $this->trial_length;
	}

	public function has_trial(): bool {
		return $this->trial_length > 0 && '' !== $this->trial_period;
	}

	/**
	 * Deterministic schedule signature used for grouping recurring carts.
	 *
	 * @return string
	 */
	public function get_grouping_key(): string {
		return implode(
			'|',
			array(
				$this->period,
				(string) $this->interval,
				(string) $this->length,
				$this->trial_period,
				(string) $this->trial_length,
			)
		);
	}

	/**
	 * Compute initial UTC timestamps (trial_end, first_renewal, end) from a start UTC string.
	 *
	 * @param string $start_gmt UTC MySQL datetime ('Y-m-d H:i:s').
	 * @return array{trial_end_gmt: ?string, next_payment_gmt: ?string, end_gmt: ?string}
	 */
	public function compute_initial_dates( string $start_gmt ): array {
		$start = self::parse_utc( $start_gmt );

		$trial_end = null;
		if ( $this->has_trial() ) {
			$trial_end    = self::add_period( $start, $this->trial_period, $this->trial_length );
			$first_charge = $trial_end;
		} else {
			$first_charge = self::add_period( $start, $this->period, $this->interval );
		}

		$end = null;
		if ( $this->length > 0 ) {
			$anchor = $trial_end ?? $start;
			$end    = self::add_period( $anchor, $this->period, $this->interval * $this->length );
		}

		return array(
			'trial_end_gmt'    => $trial_end ? $trial_end->format( 'Y-m-d H:i:s' ) : null,
			'next_payment_gmt' => $first_charge->format( 'Y-m-d H:i:s' ),
			'end_gmt'          => $end ? $end->format( 'Y-m-d H:i:s' ) : null,
		);
	}

	/**
	 * Advance a UTC datetime string by one billing cycle.
	 *
	 * @param string $from_gmt UTC datetime anchor.
	 * @return string
	 */
	public function calculate_next_payment_gmt( string $from_gmt ): string {
		$anchor = self::parse_utc( $from_gmt );
		$next   = self::add_period( $anchor, $this->period, $this->interval );
		return $next->format( 'Y-m-d H:i:s' );
	}

	/**
	 * Parse a UTC MySQL datetime into an immutable UTC DateTime object.
	 *
	 * @param string $gmt_datetime MySQL datetime string.
	 * @return DateTimeImmutable
	 */
	public static function parse_utc( string $gmt_datetime ): DateTimeImmutable {
		$utc = new DateTimeZone( 'UTC' );
		$dt  = DateTimeImmutable::createFromFormat( 'Y-m-d H:i:s', $gmt_datetime, $utc );
		if ( false !== $dt ) {
			return $dt;
		}

		$ts = strtotime( $gmt_datetime . ' UTC' );
		if ( false !== $ts ) {
			return ( new DateTimeImmutable( '@' . $ts ) )->setTimezone( $utc );
		}

		return new DateTimeImmutable( 'now', $utc );
	}

	/**
	 * Add N units of a period while clamping month-end overflow cleanly.
	 *
	 * Example: 2026-01-31 + 1 month -> 2026-02-28 (never 2026-03-03).
	 *
	 * @param DateTimeImmutable $origin Base UTC date.
	 * @param string            $period Unit (day|week|month|year).
	 * @param int               $count  Unit count.
	 * @return DateTimeImmutable
	 */
	public static function add_period( DateTimeImmutable $origin, string $period, int $count ): DateTimeImmutable {
		$count  = max( 1, $count );
		$period = self::normalize_period( $period );

		if ( 'day' === $period ) {
			return $origin->add( new DateInterval( 'P' . $count . 'D' ) );
		}

		if ( 'week' === $period ) {
			return $origin->add( new DateInterval( 'P' . ( $count * 7 ) . 'D' ) );
		}

		$months_to_add = 'year' === $period ? $count * 12 : $count;
		$day_of_month  = (int) $origin->format( 'j' );
		$time_part     = $origin->format( 'H:i:s' );

		$first_of_month = $origin->setDate( (int) $origin->format( 'Y' ), (int) $origin->format( 'n' ), 1 );
		$target_month   = $first_of_month->add( new DateInterval( 'P' . $months_to_add . 'M' ) );
		$days_in_target = (int) $target_month->format( 't' );
		$clamped_day    = min( $day_of_month, $days_in_target );

		$result = $target_month->setDate(
			(int) $target_month->format( 'Y' ),
			(int) $target_month->format( 'n' ),
			$clamped_day
		);

		$parts = explode( ':', $time_part );
		return $result->setTime( (int) $parts[0], (int) $parts[1], (int) $parts[2] );
	}

	/**
	 * Convert a billing cadence into approximate monthly equivalence for MRR normalization.
	 *
	 * @param int $amount_minor Minor amount per cycle.
	 * @return int Estimated monthly minor amount.
	 */
	public function normalize_to_monthly_minor( int $amount_minor ): int {
		if ( $amount_minor <= 0 ) {
			return 0;
		}

		$divisor = (float) $this->interval;
		switch ( $this->period ) {
			case 'day':
				return (int) round( ( $amount_minor * 30.4375 ) / $divisor );
			case 'week':
				return (int) round( ( $amount_minor * 4.3452 ) / $divisor );
			case 'year':
				return (int) round( $amount_minor / ( 12.0 * $divisor ) );
			case 'month':
			default:
				return (int) round( $amount_minor / $divisor );
		}
	}

	/**
	 * Human-readable billing interval phrase.
	 *
	 * @return string
	 */
	public function format_interval_label(): string {
		$period_labels = array(
			'day'   => array( 'day', 'days' ),
			'week'  => array( 'week', 'weeks' ),
			'month' => array( 'month', 'months' ),
			'year'  => array( 'year', 'years' ),
		);

		$pair = $period_labels[ $this->period ] ?? array( 'month', 'months' );

		if ( function_exists( 'velox_sub_format_period_label' ) ) {
			return velox_sub_format_period_label( $this->period, $this->interval );
		}

		if ( 1 === $this->interval ) {
			return 'every ' . $pair[0];
		}

		return sprintf( 'every %d %s', $this->interval, $pair[1] );
	}
}
