<?php
/**
 * Unit tests for SubscriptionStatus state transitions and permissions.
 *
 * @package VeloX\Subscriptions\Tests\Unit
 */

namespace VeloX\Subscriptions\Tests\Unit;

use PHPUnit\Framework\TestCase;
use VeloX\Subscriptions\Domain\SubscriptionStatus;

/**
 * SubscriptionStatusTest class.
 */
class SubscriptionStatusTest extends TestCase {

	public function test_valid_transitions(): void {
		$this->assertTrue( SubscriptionStatus::can_transition( SubscriptionStatus::PENDING, SubscriptionStatus::TRIAL ) );
		$this->assertTrue( SubscriptionStatus::can_transition( SubscriptionStatus::ACTIVE, SubscriptionStatus::PAUSED ) );
		$this->assertTrue( SubscriptionStatus::can_transition( SubscriptionStatus::PAUSED, SubscriptionStatus::ACTIVE ) );
		$this->assertFalse( SubscriptionStatus::can_transition( SubscriptionStatus::EXPIRED, SubscriptionStatus::ACTIVE ) );
	}

	public function test_customer_capabilities(): void {
		$this->assertTrue( SubscriptionStatus::can_pause( SubscriptionStatus::ACTIVE ) );
		$this->assertFalse( SubscriptionStatus::can_pause( SubscriptionStatus::PAUSED ) );
		$this->assertTrue( SubscriptionStatus::can_resume( SubscriptionStatus::PAUSED ) );
		$this->assertFalse( SubscriptionStatus::can_cancel( SubscriptionStatus::EXPIRED ) );
	}
}
