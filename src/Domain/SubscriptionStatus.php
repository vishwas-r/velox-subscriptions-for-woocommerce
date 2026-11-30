<?php
/**
 * Subscription lifecycle status definitions and transition guardrails.
 *
 * @package VeloX\Subscriptions\Domain
 */

namespace VeloX\Subscriptions\Domain;

defined( 'ABSPATH' ) || exit;

/**
 * SubscriptionStatus class.
 */
class SubscriptionStatus {

	public const PENDING        = 'pending';
	public const TRIAL          = 'trial';
	public const ACTIVE         = 'active';
	public const PAUSED         = 'paused';
	public const ON_HOLD        = 'on-hold';
	public const PENDING_CANCEL = 'pending-cancel';
	public const CANCELLED      = 'cancelled';
	public const EXPIRED        = 'expired';

	/**
	 * All recognized statuses.
	 *
	 * @var string[]
	 */
	public const ALL = array(
		self::PENDING,
		self::TRIAL,
		self::ACTIVE,
		self::PAUSED,
		self::ON_HOLD,
		self::PENDING_CANCEL,
		self::CANCELLED,
		self::EXPIRED,
	);

	/**
	 * Allowed state machine transitions.
	 *
	 * @var array<string, string[]>
	 */
	protected static array $transitions = array(
		self::PENDING        => array( self::TRIAL, self::ACTIVE, self::ON_HOLD, self::CANCELLED ),
		self::TRIAL          => array( self::ACTIVE, self::PAUSED, self::ON_HOLD, self::PENDING_CANCEL, self::CANCELLED, self::EXPIRED ),
		self::ACTIVE         => array( self::PAUSED, self::ON_HOLD, self::PENDING_CANCEL, self::CANCELLED, self::EXPIRED ),
		self::PAUSED         => array( self::ACTIVE, self::TRIAL, self::PENDING_CANCEL, self::CANCELLED, self::EXPIRED ),
		self::ON_HOLD        => array( self::ACTIVE, self::TRIAL, self::PAUSED, self::CANCELLED, self::EXPIRED ),
		self::PENDING_CANCEL => array( self::ACTIVE, self::CANCELLED, self::EXPIRED ),
		self::CANCELLED      => array( self::ACTIVE ),
		self::EXPIRED        => array(),
	);

	/**
	 * Check whether a status string is valid.
	 *
	 * @param string $status Status slug.
	 * @return bool
	 */
	public static function is_valid( string $status ): bool {
		return in_array( $status, self::ALL, true );
	}

	/**
	 * Check whether a state transition is permitted.
	 *
	 * @param string $from Current status.
	 * @param string $to   Target status.
	 * @return bool
	 */
	public static function can_transition( string $from, string $to ): bool {
		if ( $from === $to ) {
			return true;
		}
		$allowed = self::$transitions[ $from ] ?? array();
		return in_array( $to, $allowed, true );
	}

	/**
	 * Statuses representing billable recurring subscribers.
	 *
	 * @return string[]
	 */
	public static function billable_statuses(): array {
		return array( self::TRIAL, self::ACTIVE );
	}

	/**
	 * Terminal statuses where no future automated renewals occur.
	 *
	 * @return string[]
	 */
	public static function ended_statuses(): array {
		return array( self::CANCELLED, self::EXPIRED );
	}

	/**
	 * Whether customer can pause from this status.
	 *
	 * @param string $status Current status.
	 * @return bool
	 */
	public static function can_pause( string $status ): bool {
		return in_array( $status, array( self::ACTIVE, self::TRIAL ), true );
	}

	/**
	 * Whether customer can resume from this status.
	 *
	 * @param string $status Current status.
	 * @return bool
	 */
	public static function can_resume( string $status ): bool {
		return self::PAUSED === $status;
	}

	/**
	 * Whether customer can cancel from this status.
	 *
	 * @param string $status Current status.
	 * @return bool
	 */
	public static function can_cancel( string $status ): bool {
		return in_array( $status, array( self::PENDING, self::TRIAL, self::ACTIVE, self::PAUSED, self::ON_HOLD ), true );
	}

	/**
	 * Localized label for display.
	 *
	 * @param string $status Status slug.
	 * @return string
	 */
	public static function label( string $status ): string {
		$labels = array(
			self::PENDING        => function_exists( '__' ) ? __( 'Pending', 'velox-subscriptions-for-woocommerce' ) : 'Pending',
			self::TRIAL          => function_exists( '__' ) ? __( 'Trialing', 'velox-subscriptions-for-woocommerce' ) : 'Trialing',
			self::ACTIVE         => function_exists( '__' ) ? __( 'Active', 'velox-subscriptions-for-woocommerce' ) : 'Active',
			self::PAUSED         => function_exists( '__' ) ? __( 'Paused', 'velox-subscriptions-for-woocommerce' ) : 'Paused',
			self::ON_HOLD        => function_exists( '__' ) ? __( 'On Hold', 'velox-subscriptions-for-woocommerce' ) : 'On Hold',
			self::PENDING_CANCEL => function_exists( '__' ) ? __( 'Pending Cancellation', 'velox-subscriptions-for-woocommerce' ) : 'Pending Cancellation',
			self::CANCELLED      => function_exists( '__' ) ? __( 'Cancelled', 'velox-subscriptions-for-woocommerce' ) : 'Cancelled',
			self::EXPIRED        => function_exists( '__' ) ? __( 'Expired', 'velox-subscriptions-for-woocommerce' ) : 'Expired',
		);

		return $labels[ $status ] ?? ucfirst( $status );
	}
}
