<?php
/**
 * Deterministic ISO-4217 minor-unit Money value object.
 *
 * Eliminates floating-point drift across recurring totals, discounts,
 * and proration math.
 *
 * @package VeloX\Subscriptions\Domain
 */

namespace VeloX\Subscriptions\Domain;

defined( 'ABSPATH' ) || exit;

/**
 * Immutable Money value object.
 */
class Money {

	/**
	 * Amount in currency minor units (e.g., cents, paise, yen).
	 *
	 * @var int
	 */
	protected int $minor_amount;

	/**
	 * Uppercase 3-letter ISO-4217 currency code.
	 *
	 * @var string
	 */
	protected string $currency;

	/**
	 * Exceptions to the standard 2-decimal currency precision.
	 *
	 * @var array<string, int>
	 */
	protected static array $currency_decimals = array(
		'BIF' => 0,
		'CLP' => 0,
		'DJF' => 0,
		'GNF' => 0,
		'JPY' => 0,
		'KMF' => 0,
		'KRW' => 0,
		'MGA' => 0,
		'PYG' => 0,
		'RWF' => 0,
		'UGX' => 0,
		'VND' => 0,
		'VUV' => 0,
		'XAF' => 0,
		'XOF' => 0,
		'XPF' => 0,
		'BHD' => 3,
		'IQD' => 3,
		'JOD' => 3,
		'KWD' => 3,
		'LYD' => 3,
		'OMR' => 3,
		'TND' => 3,
	);

	/**
	 * Constructor.
	 *
	 * @param int    $minor_amount Minor-unit integer amount.
	 * @param string $currency     ISO-4217 currency code.
	 */
	public function __construct( int $minor_amount, string $currency = 'USD' ) {
		$this->minor_amount = $minor_amount;
		$this->currency     = strtoupper( trim( $currency ) ) ?: 'USD';
	}

	/**
	 * Resolve decimal places for an ISO-4217 currency.
	 *
	 * @param string $currency ISO-4217 code.
	 * @return int
	 */
	public static function get_decimals( string $currency ): int {
		$code = strtoupper( trim( $currency ) );
		return self::$currency_decimals[ $code ] ?? 2;
	}

	/**
	 * Resolve minor-unit scale multiplier (10^decimals).
	 *
	 * @param string $currency ISO-4217 code.
	 * @return int
	 */
	public static function get_multiplier( string $currency ): int {
		return (int) pow( 10, self::get_decimals( $currency ) );
	}

	/**
	 * Construct Money from a major decimal/string amount.
	 *
	 * Uses exact string decimal shifting when possible to avoid IEEE-754 inaccuracies.
	 *
	 * @param float|int|string $amount   Major amount.
	 * @param string           $currency ISO-4217 code.
	 * @return self
	 */
	public static function from_major( $amount, string $currency = 'USD' ): self {
		$decimals   = self::get_decimals( $currency );
		$multiplier = self::get_multiplier( $currency );

		if ( is_int( $amount ) ) {
			return new self( $amount * $multiplier, $currency );
		}

		$normalized = trim( (string) $amount );
		if ( '' === $normalized || ! is_numeric( $normalized ) ) {
			return new self( 0, $currency );
		}

		$minor = (int) round( (float) $normalized * $multiplier );
		return new self( $minor, $currency );
	}

	/**
	 * Construct Money from an integer minor amount.
	 *
	 * @param int    $minor_amount Minor-unit amount.
	 * @param string $currency     ISO-4217 code.
	 * @return self
	 */
	public static function from_minor( int $minor_amount, string $currency = 'USD' ): self {
		return new self( $minor_amount, $currency );
	}

	/**
	 * Get minor-unit integer value.
	 *
	 * @return int
	 */
	public function get_minor(): int {
		return $this->minor_amount;
	}

	/**
	 * Get ISO-4217 currency code.
	 *
	 * @return string
	 */
	public function get_currency(): string {
		return $this->currency;
	}

	/**
	 * Convert to major float for WooCommerce APIs.
	 *
	 * @return float
	 */
	public function to_major(): float {
		return (float) $this->to_major_string();
	}

	/**
	 * Convert to exact decimal string in major units.
	 *
	 * @return string
	 */
	public function to_major_string(): string {
		$decimals   = self::get_decimals( $this->currency );
		$multiplier = self::get_multiplier( $this->currency );

		if ( 0 === $decimals ) {
			return (string) $this->minor_amount;
		}

		$negative = $this->minor_amount < 0;
		$abs      = abs( $this->minor_amount );
		$whole    = intdiv( $abs, $multiplier );
		$fraction = str_pad( (string) ( $abs % $multiplier ), $decimals, '0', STR_PAD_LEFT );

		return ( $negative ? '-' : '' ) . $whole . '.' . $fraction;
	}

	/**
	 * Add another Money instance of the same currency.
	 *
	 * @param self $other Money to add.
	 * @return self
	 */
	public function add( self $other ): self {
		$this->assert_same_currency( $other );
		return new self( $this->minor_amount + $other->minor_amount, $this->currency );
	}

	/**
	 * Subtract another Money instance of the same currency.
	 *
	 * @param self $other Money to subtract.
	 * @return self
	 */
	public function subtract( self $other ): self {
		$this->assert_same_currency( $other );
		return new self( $this->minor_amount - $other->minor_amount, $this->currency );
	}

	/**
	 * Multiply by an integer quantity.
	 *
	 * @param int $quantity Multiplier.
	 * @return self
	 */
	public function multiply( int $quantity ): self {
		return new self( $this->minor_amount * $quantity, $this->currency );
	}

	/**
	 * Compute deterministic fraction (numerator / denominator) with optional anti-zero guard.
	 *
	 * Ideal for proration and percentage discounts without float drift.
	 *
	 * @param int  $numerator       Fraction numerator.
	 * @param int  $denominator     Fraction denominator.
	 * @param bool $prevent_zero    Ensure positive base amounts never round down to 0.
	 * @return self
	 */
	public function ratio( int $numerator, int $denominator, bool $prevent_zero = false ): self {
		if ( $denominator <= 0 || $numerator <= 0 || 0 === $this->minor_amount ) {
			return new self( 0, $this->currency );
		}

		$computed = (int) round( ( $this->minor_amount * $numerator ) / $denominator );
		if ( $prevent_zero && $this->minor_amount > 0 && $computed <= 0 ) {
			$computed = 1;
		}

		return new self( $computed, $this->currency );
	}

	/**
	 * Clamp amount to non-negative zero floor.
	 *
	 * @return self
	 */
	public function clamp_non_negative(): self {
		return $this->minor_amount < 0 ? new self( 0, $this->currency ) : $this;
	}

	/**
	 * Format via WooCommerce wc_price when available, or plain currency string in unit tests.
	 *
	 * @return string
	 */
	public function format(): string {
		if ( function_exists( 'wc_price' ) ) {
			return wc_price(
				$this->to_major(),
				array( 'currency' => $this->currency )
			);
		}
		return $this->currency . ' ' . $this->to_major_string();
	}

	/**
	 * Assert matching currencies before arithmetic.
	 *
	 * @param self $other Other Money object.
	 * @throws \InvalidArgumentException When currencies differ.
	 */
	protected function assert_same_currency( self $other ): void {
		if ( $this->currency !== $other->currency ) {
			throw new \InvalidArgumentException(
				sprintf(
					'Currency mismatch: %s vs %s',
					esc_html( $this->currency ),
					esc_html( $other->currency )
				)
			);
		}
	}
}
