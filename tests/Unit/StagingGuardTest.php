<?php
/**
 * Unit tests for StagingGuard URL normalization and fingerprint checks.
 *
 * @package VeloX\Subscriptions\Tests\Unit
 */

namespace VeloX\Subscriptions\Tests\Unit;

use PHPUnit\Framework\TestCase;
use VeloX\Subscriptions\Scheduler\StagingGuard;

/**
 * StagingGuardTest class.
 */
class StagingGuardTest extends TestCase {

	public function test_url_hash_returns_deterministic_sha256(): void {
		$hash = StagingGuard::current_url_hash();
		$this->assertSame( 64, strlen( $hash ) );
		$this->assertSame( $hash, StagingGuard::current_url_hash() );
	}
}
