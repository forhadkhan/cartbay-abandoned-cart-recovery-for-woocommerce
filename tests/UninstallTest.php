<?php
/**
 * Tests for the data removed when the plugin is deleted.
 *
 * @package WPAnchorBay\CartBay\Tests
 */

namespace WPAnchorBay\CartBay\Tests;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Mockery;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

/**
 * Uninstall tests.
 *
 * @since 1.1.7
 */
class UninstallTest extends TestCase {

	protected function tearDown(): void {
		Mockery::close();
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * Shop orders lose the matched session, and nothing else.
	 */
	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_the_matched_session_is_removed_from_shop_orders(): void {
		Monkey\setUp();
		define( 'WP_UNINSTALL_PLUGIN', 'cartbay/cartbay.php' );

		$order = Mockery::mock( 'WC_Order' );
		$order->shouldReceive( 'get_meta' )->andReturn( '42' );
		$order->shouldReceive( 'delete_meta_data' )->once()->with( '_cartbay_matched_session_id' );
		$order->shouldReceive( 'save_meta_data' )->once();
		$order->shouldNotReceive( 'delete' );

		Functions\when( 'wc_get_orders' )->alias( static fn( $args ) => '_cartbay_matched_session_id' === ( $args['meta_key'] ?? '' ) ? array( $order ) : array() );
		Functions\when( 'register_post_status' )->justReturn();
		$this->stub_wordpress();

		require dirname( __DIR__ ) . '/uninstall.php';

		$this->addToAssertionCount( 1 );
	}

	/**
	 * Saved carts are deleted once their statuses are known, and shop orders never are.
	 */
	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_only_saved_carts_are_deleted(): void {
		Monkey\setUp();
		define( 'WP_UNINSTALL_PLUGIN', 'cartbay/cartbay.php' );

		// Real methods: the cleanup checks for them with method_exists().
		$order_of = static fn( string $status ) => new class( $status ) {
			public int $deletes = 0;

			public function __construct( private string $status ) {}

			public function get_status(): string {
				return $this->status;
			}

			public function get_id(): int {
				return 7;
			}

			public function delete( bool $force ): void {
				$this->deletes += $force ? 1 : 0;
			}
		};
		$session    = $order_of( 'cartbay-captured' );
		$shop_order = $order_of( 'processing' );

		$registered = array();
		Functions\when( 'register_post_status' )->alias(
			static function ( $status ) use ( &$registered ) {
				$registered[] = $status;
			}
		);
		Functions\when( 'wc_get_orders' )->alias(
			static function ( $args ) use ( &$registered, $session, $shop_order ) {
				if ( isset( $args['meta_key'] ) ) {
					return array();
				}

				// Unregistered statuses would not be found on legacy order storage.
				return array() === array_diff( $args['status'], $registered ) ? array( $session, $shop_order ) : array();
			}
		);
		Functions\when( 'wc_get_order' )->justReturn( false );
		$this->stub_wordpress();

		require dirname( __DIR__ ) . '/uninstall.php';

		$this->assertCount( 5, $registered );
		$this->assertSame( 1, $session->deletes );
		$this->assertSame( 0, $shop_order->deletes );
	}

	/**
	 * Stub what every uninstall run calls.
	 */
	private function stub_wordpress(): void {
		Functions\when( 'wc_get_order_statuses' )->justReturn( array( 'wc-processing' => 'Processing' ) );
		Functions\when( 'wpab_banner_uninstall' )->justReturn();
		Functions\when( 'get_option' )->justReturn( array( 'remove_data_on_uninstall' => true ) );
		Functions\when( 'get_role' )->justReturn( null );
		Functions\when( 'get_posts' )->justReturn( array() );
		Functions\when( 'wp_upload_dir' )->justReturn( array() );
		Functions\when( 'delete_option' )->justReturn( true );
		Functions\when( 'delete_transient' )->justReturn( true );

		$wpdb          = Mockery::mock();
		$wpdb->options = 'wp_options';
		$wpdb->shouldReceive( 'esc_like' )->andReturnUsing( static fn( $value ) => $value );
		$wpdb->shouldReceive( 'prepare', 'query' )->andReturn( '' );
		$GLOBALS['wpdb'] = $wpdb;
	}
}
