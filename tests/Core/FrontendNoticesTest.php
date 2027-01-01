<?php
/**
 * Tests for the notices shown after an unsubscribe or restore redirect.
 *
 * @package WPAnchorBay\CartBay\Tests\Core
 */

namespace WPAnchorBay\CartBay\Tests\Core;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use WPAnchorBay\CartBay\Core\Plugin;

/**
 * Landing page notice tests.
 *
 * @since 1.2.1
 */
class FrontendNoticesTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
	}

	protected function tearDown(): void {
		$_GET = array();
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * Return what the landing page prints.
	 *
	 * @param array<string, string> $query   Query string.
	 * @param int                   $waiting Notices waiting to be printed.
	 *
	 * @return string
	 */
	private function printed( array $query, int $waiting ): string {
		$_GET = $query;
		Functions\when( 'wc_notice_count' )->justReturn( $waiting );
		Functions\when( 'wc_print_notices' )->alias(
			static function (): void {
				echo 'NOTICE';
			}
		);
		Functions\when( 'WC' )->justReturn( (object) array( 'session' => new \stdClass() ) );

		$plugin = ( new ReflectionClass( Plugin::class ) )->newInstanceWithoutConstructor();
		ob_start();
		$plugin->print_frontend_notices();

		return (string) ob_get_clean();
	}

	public function test_unsubscribe_and_restore_redirects_show_their_notice(): void {
		$this->assertStringContainsString( 'NOTICE', $this->printed( array( 'cartbay_unsub' => 'success' ), 1 ) );
		$this->assertStringContainsString( 'NOTICE', $this->printed( array( 'cartbay_restore_error' => 'expired' ), 1 ) );
	}

	public function test_other_pages_are_left_alone(): void {
		$this->assertSame( '', $this->printed( array(), 1 ) );
	}

	public function test_nothing_is_printed_twice(): void {
		$this->assertSame( '', $this->printed( array( 'cartbay_unsub' => 'success' ), 0 ) );
	}
}
