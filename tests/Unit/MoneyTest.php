<?php
/**
 * Unit tests for deterministic Money minor-unit arithmetic.
 *
 * @package VeloX\Subscriptions\Tests\Unit
 */

namespace VeloX\Subscriptions\Tests\Unit;

use PHPUnit\Framework\TestCase;
use VeloX\Subscriptions\Domain\Money;

/**
 * MoneyTest class.
 */
class MoneyTest extends TestCase {

	public function test_standard_usd_conversion(): void {
		$money = Money::from_major( '49.95', 'USD' );
		$this->assertSame( 4995, $money->get_minor() );
		$this->assertSame( '49.95', $money->to_major_string() );
	}

	public function test_zero_decimal_jpy_conversion(): void {
		$money = Money::from_major( 2500, 'JPY' );
		$this->assertSame( 2500, $money->get_minor() );
		$this->assertSame( '2500', $money->to_major_string() );
	}

	public function test_three_decimal_kwd_conversion(): void {
		$money = Money::from_major( '15.250', 'KWD' );
		$this->assertSame( 15250, $money->get_minor() );
		$this->assertSame( '15.250', $money->to_major_string() );
	}

	public function test_ratio_with_anti_zero_guard(): void {
		$money  = Money::from_minor( 100, 'USD' );
		$sliced = $money->ratio( 1, 1000, true );
		$this->assertSame( 1, $sliced->get_minor() );
	}

	public function test_currency_mismatch_throws(): void {
		$this->expectException( \InvalidArgumentException::class );
		$usd = Money::from_major( '10.00', 'USD' );
		$eur = Money::from_major( '10.00', 'EUR' );
		$usd->add( $eur );
	}
}
