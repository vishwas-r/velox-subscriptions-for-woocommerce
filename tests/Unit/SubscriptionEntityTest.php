<?php
/**
 * Unit tests for Subscription entity serialization and item summaries.
 *
 * @package VeloX\Subscriptions\Tests\Unit
 */

namespace VeloX\Subscriptions\Tests\Unit;

use PHPUnit\Framework\TestCase;
use VeloX\Subscriptions\Domain\Subscription;
use VeloX\Subscriptions\Domain\SubscriptionItem;
use VeloX\Subscriptions\Domain\SubscriptionStatus;

/**
 * SubscriptionEntityTest class.
 */
class SubscriptionEntityTest extends TestCase {

	public function test_round_trip_row_hydration(): void {
		$item               = new SubscriptionItem();
		$item->product_id   = 42;
		$item->product_name = 'Coffee Box';
		$item->quantity     = 2;
		$item->total_minor  = 4900;

		$sub                   = new Subscription();
		$sub->id               = 7;
		$sub->customer_id      = 99;
		$sub->status           = SubscriptionStatus::ACTIVE;
		$sub->currency         = 'USD';
		$sub->total_minor      = 4900;
		$sub->billing_period   = 'month';
		$sub->billing_interval = 1;
		$sub->meta             = array( 'pause_count' => 1 );
		$sub->items            = array( $item );

		$row      = $sub->to_row();
		$restored = Subscription::from_row( array_merge( $row, array( 'id' => 7 ) ), array( $item ) );

		$this->assertSame( 7, $restored->id );
		$this->assertSame( 'Coffee Box x 2', $restored->get_items_summary() );
		$this->assertSame( 1, $restored->meta['pause_count'] );
	}
}
