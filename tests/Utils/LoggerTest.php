<?php
/**
 * Tests for the CartBay log switch.
 *
 * @package WPAnchorBay\CartBay\Tests\Utils
 */

namespace WPAnchorBay\CartBay\Tests\Utils;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Mockery;
use PHPUnit\Framework\TestCase;
use WPAnchorBay\CartBay\Utils\Logger;

if ( ! defined( 'DAY_IN_SECONDS' ) ) {
	define( 'DAY_IN_SECONDS', 86400 );
}

/**
 * Covers what reaches the WooCommerce logger.
 *
 * @since 1.2.0
 */
class LoggerTest extends TestCase {
	/**
	 * Levels written to the WooCommerce logger.
	 *
	 * @var array<int, string>
	 */
	private array $written = array();

	/**
	 * Prepare WordPress function doubles.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();

		$this->written = array();
		$logger        = Mockery::mock();
		$logger->shouldReceive( 'log' )->andReturnUsing(
			function ( $level ) {
				$this->written[] = $level;
			}
		);
		Functions\when( 'wc_get_logger' )->justReturn( $logger );
		Functions\when( 'sanitize_key' )->returnArg();
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'update_option' )->justReturn( true );
	}

	/**
	 * Clean up WordPress function doubles.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		Mockery::close();
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * Log one message of each level with the switch set.
	 *
	 * @param bool $enabled Log switch.
	 *
	 * @return void
	 */
	private function log_all( bool $enabled ): void {
		Functions\when( 'get_option' )->alias(
			static fn ( $name, $fallback = false ) => 'cartbay_settings' === $name ? array( 'log_enabled' => $enabled ) : $fallback
		);

		Logger::info( 'info' );
		Logger::warning( 'warning' );
		Logger::error( 'error' );
	}

	/**
	 * With the switch off only warnings and errors are written.
	 *
	 * @return void
	 */
	public function test_switched_off_writes_warnings_and_errors_only(): void {
		$this->log_all( false );

		$this->assertSame( array( 'warning', 'error' ), $this->written );
	}

	/**
	 * With the switch on everything is written.
	 *
	 * @return void
	 */
	public function test_switched_on_writes_everything(): void {
		$this->log_all( true );

		$this->assertSame( array( 'info', 'warning', 'error' ), $this->written );
	}
}
