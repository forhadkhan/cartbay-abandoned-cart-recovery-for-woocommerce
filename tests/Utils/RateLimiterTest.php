<?php
/**
 * Tests for the request rate limiter.
 *
 * @package WPAnchorBay\CartBay\Tests\Utils
 */

namespace WPAnchorBay\CartBay\Tests\Utils;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use WPAnchorBay\CartBay\Utils\RateLimiter;

/**
 * Rate limiter tests.
 *
 * @since 1.1.6
 */
class RateLimiterTest extends TestCase {

	/**
	 * Transient storage.
	 *
	 * @var array<string, mixed>
	 */
	private array $transients = array();

	/**
	 * Lifetimes passed to set_transient().
	 *
	 * @var array<int, int>
	 */
	private array $lifetimes = array();

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();

		$this->transients = array();
		$this->lifetimes  = array();

		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'get_transient' )->alias( fn( $key ) => $this->transients[ $key ] ?? false );
		Functions\when( 'set_transient' )->alias(
			function ( $key, $value, $lifetime ) {
				$this->transients[ $key ] = $value;
				$this->lifetimes[]        = $lifetime;
				return true;
			}
		);
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	public function test_blocks_above_the_limit_without_extending_the_window(): void {
		$this->assertTrue( RateLimiter::check( 'capture', 2, 600 ) );
		$this->assertTrue( RateLimiter::check( 'capture', 2, 600 ) );
		$this->assertFalse( RateLimiter::check( 'capture', 2, 600 ) );
		$this->assertCount( 2, $this->lifetimes );
		$this->assertLessThanOrEqual( 600, $this->lifetimes[1] );
	}

	public function test_a_passed_window_starts_again(): void {
		RateLimiter::check( 'capture', 1, 600 );
		$key                               = array_key_first( $this->transients );
		$this->transients[ $key ]['reset'] = time() - 1;

		$this->assertTrue( RateLimiter::check( 'capture', 1, 600 ) );
	}

	public function test_a_counter_stored_by_an_older_version_is_replaced(): void {
		RateLimiter::check( 'capture', 10, 600 );
		$key                      = array_key_first( $this->transients );
		$this->transients[ $key ] = 10;

		$this->assertTrue( RateLimiter::check( 'capture', 10, 600 ) );
	}

	public function test_withdrawal_is_counted_apart_from_capture(): void {
		$this->assertTrue( RateLimiter::check( 'capture', 1, 600 ) );
		$this->assertFalse( RateLimiter::check( 'capture', 1, 600 ) );
		$this->assertTrue( RateLimiter::check( 'withdraw', 1, 600 ) );
	}
}
