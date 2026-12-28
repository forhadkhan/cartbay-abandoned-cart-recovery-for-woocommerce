<?php
/**
 * Tests for orders that are placed first and paid later.
 *
 * @package WPAnchorBay\CartBay\Tests\Recovery
 */

namespace WPAnchorBay\CartBay\Tests\Recovery;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Mockery;
use PHPUnit\Framework\TestCase;
use WPAnchorBay\CartBay\Data\SessionRepository;
use WPAnchorBay\CartBay\Recovery\NotificationService;
use WPAnchorBay\CartBay\Recovery\RecoveryMatcher;

if ( ! defined( 'DAY_IN_SECONDS' ) ) {
	define( 'DAY_IN_SECONDS', 86400 );
}

/**
 * On-hold order tests.
 *
 * The order hooks run against orders and sessions that keep their state, in the
 * order WooCommerce fires them.
 *
 * @since 1.1.7
 */
class OnHoldOrderTest extends TestCase {

	/**
	 * Stored orders and sessions, by ID.
	 *
	 * @var array<int, \Mockery\MockInterface>
	 */
	private array $store = array();

	/**
	 * State of the stored orders and sessions, by ID.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	private array $state = array();

	/**
	 * Recorded session events.
	 *
	 * @var array<int, string>
	 */
	private array $events = array();

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\when( 'get_option' )->alias( static fn( $name, $fallback = false ) => 'cartbay_settings' === $name ? array( 'log_enabled' => false ) : $fallback );
		Functions\when( 'absint' )->alias( static fn( $v ) => abs( (int) $v ) );
		Functions\when( 'sanitize_email' )->returnArg();
		Functions\when( 'sanitize_key' )->returnArg();
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'delete_transient' )->justReturn( true );
		Functions\when( 'as_unschedule_all_actions' )->justReturn();
		Functions\when( 'WC' )->justReturn( (object) array( 'session' => null ) );
		Functions\when( 'wc_get_order' )->alias( fn( $id ) => $this->store[ $id ] ?? false );
		Functions\when( 'do_action' )->alias(
			function ( $hook, ...$args ) {
				if ( 'cartbay_session_event' === $hook ) {
					$this->events[] = $args[1];
				}
			}
		);
		Functions\when( 'wc_get_orders' )->alias(
			function ( $args ) {
				$found = array();
				foreach ( $this->state as $id => $state ) {
					if ( ! in_array( 'wc-' . $state['status'], (array) $args['status'], true ) ) {
						continue;
					}
					if ( isset( $args['meta_key'] ) && (string) ( $state['meta'][ $args['meta_key'] ] ?? '' ) !== (string) $args['meta_value'] ) {
						continue;
					}
					$found[ $id ] = $state['created'];
				}
				arsort( $found );

				return array_map( fn( $id ) => $this->store[ $id ], array_keys( $found ) );
			}
		);
	}

	protected function tearDown(): void {
		Mockery::close();
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * Store an order or session that keeps its state.
	 *
	 * @param int                  $id      Order ID.
	 * @param string               $status  Unprefixed status.
	 * @param int                  $created Creation time.
	 * @param array<string, mixed> $meta    Meta values.
	 *
	 * @return void
	 */
	private function add( int $id, string $status, int $created, array $meta = array() ): void {
		$this->state[ $id ] = array(
			'status'  => $status,
			'created' => $created,
			'paid'    => 0,
			'meta'    => $meta,
		);

		$date  = static function ( int $time ) {
			$date = Mockery::mock( 'WC_DateTime' );
			$date->shouldReceive( 'getTimestamp' )->andReturn( $time );
			return $time > 0 ? $date : null;
		};
		$order = Mockery::mock( 'WC_Order' );
		$order->shouldReceive( 'get_id' )->andReturn( $id );
		$order->shouldReceive( 'get_billing_email' )->andReturn( 'buyer@example.com' );
		$order->shouldReceive( 'get_total' )->andReturn( '25.00' );
		$order->shouldReceive( 'get_created_via' )->andReturn( 'cartbay' );
		$order->shouldReceive( 'get_status' )->andReturnUsing( fn() => $this->state[ $id ]['status'] );
		$order->shouldReceive( 'get_date_created' )->andReturnUsing( fn() => $date( $this->state[ $id ]['created'] ) );
		$order->shouldReceive( 'get_date_paid' )->andReturnUsing( fn() => $date( $this->state[ $id ]['paid'] ) );
		$order->shouldReceive( 'get_meta' )->andReturnUsing( fn( $key ) => $this->state[ $id ]['meta'][ $key ] ?? '' );
		$order->shouldReceive( 'update_meta_data' )->andReturnUsing(
			function ( $key, $value ) use ( $id ) {
				$this->state[ $id ]['meta'][ $key ] = $value;
			}
		);
		$order->shouldReceive( 'set_status' )->andReturnUsing(
			function ( $status ) use ( $id ) {
				$this->state[ $id ]['status'] = substr( $status, 3 );
			}
		);
		$order->shouldReceive( 'save', 'save_meta_data' );

		$this->store[ $id ] = $order;
	}

	/**
	 * Move the shop order to a status and fire the hooks WooCommerce fires.
	 *
	 * @param string $to   New status.
	 * @param int    $paid Payment time, 0 for an unpaid status.
	 *
	 * @return void
	 */
	private function move_order( string $to, int $paid = 0 ): void {
		$notifications = Mockery::mock( NotificationService::class );
		$notifications->shouldReceive( 'latest_sent_notification_id' )->andReturn( '' );
		$notifications->shouldReceive( 'cancel_pending_for_session' );
		$matcher = new RecoveryMatcher( new SessionRepository(), $notifications );

		$from                         = $this->state[900]['status'];
		$this->state[900]['status']   = $to;
		$this->state[900]['paid']     = $paid;

		$matcher->handle_status_change( 900, $from, $to, $this->store[900] );
		if ( $paid > 0 ) {
			// payment_complete() fires this after the status hook.
			$matcher->handle_order( 900 );
		}
	}

	public function test_paying_later_recovers_the_cart_that_was_ordered(): void {
		$this->add( 42, 'cartbay-abandoned', 1000, array( '_cartbay_abandoned_at' => 1500 ) );
		$this->add( 900, 'pending', 2000 );

		$this->move_order( 'on-hold' );
		$this->assertSame( 'cartbay-abandoned', $this->state[42]['status'] );

		$this->add( 50, 'cartbay-abandoned', 3000, array( '_cartbay_abandoned_at' => 3500 ) );
		$this->add( 51, 'cartbay-captured', 3900 );
		$this->move_order( 'processing', 4000 );

		$this->assertSame( 'cartbay-recovered', $this->state[42]['status'] );
		$this->assertSame( 900, $this->state[42]['meta']['_cartbay_recovered_order_id'] );
		$this->assertSame( 'cartbay-abandoned', $this->state[50]['status'] );
		$this->assertArrayNotHasKey( '_cartbay_ordered_order_id', $this->state[51]['meta'] );
	}

	public function test_an_order_that_matched_nothing_never_claims_a_newer_cart(): void {
		$this->add( 900, 'pending', 2000 );
		$this->move_order( 'on-hold' );

		$this->add( 50, 'cartbay-abandoned', 3000, array( '_cartbay_abandoned_at' => 3500 ) );
		$this->move_order( 'processing', 4000 );

		$this->assertSame( 'none', $this->state[900]['meta']['_cartbay_matched_session_id'] );
		$this->assertSame( 'cartbay-abandoned', $this->state[50]['status'] );
	}

	public function test_a_matched_cart_that_was_deleted_is_not_replaced_by_a_newer_one(): void {
		$this->add( 42, 'cartbay-abandoned', 1000, array( '_cartbay_abandoned_at' => 1500 ) );
		$this->add( 900, 'pending', 2000 );
		$this->move_order( 'on-hold' );

		unset( $this->store[42], $this->state[42] );
		$this->add( 50, 'cartbay-abandoned', 3000, array( '_cartbay_abandoned_at' => 3500 ) );
		$this->move_order( 'processing', 4000 );

		$this->assertSame( 'cartbay-abandoned', $this->state[50]['status'] );
	}

	public function test_a_cart_ordered_before_abandonment_is_recorded_once(): void {
		$this->add( 42, 'cartbay-captured', 1000 );
		$this->add( 900, 'pending', 2000 );

		$this->move_order( 'on-hold' );
		$this->move_order( 'processing', 4000 );

		$this->assertSame( 'cartbay-captured', $this->state[42]['status'] );
		$this->assertSame( array( 'completed_before_abandonment' ), $this->events );
	}

	/**
	 * An order already on hold when 1.1.7 is installed has no stored match.
	 */
	public function test_an_order_on_hold_before_the_update_recovers_an_older_cart(): void {
		$this->add( 42, 'cartbay-abandoned', 1000, array( '_cartbay_abandoned_at' => 1500 ) );
		$this->add( 900, 'on-hold', 2000 );

		$this->move_order( 'processing', 4000 );

		$this->assertSame( 'cartbay-recovered', $this->state[42]['status'] );
	}

	/**
	 * The payment hook runs a second match, which must not claim the cart either.
	 */
	public function test_an_order_on_hold_before_the_update_leaves_a_newer_cart_alone(): void {
		$this->add( 50, 'cartbay-abandoned', 3000, array( '_cartbay_abandoned_at' => 3500 ) );
		$this->add( 900, 'on-hold', 2000 );

		$this->move_order( 'processing', 4000 );

		$this->assertSame( 'cartbay-abandoned', $this->state[50]['status'] );
	}

	/**
	 * An order on hold and cancelled before 1.1.7 has no stored match either.
	 */
	public function test_a_cancelled_order_paid_later_leaves_a_newer_cart_alone(): void {
		$this->add( 900, 'cancelled', 2000 );
		$this->add( 50, 'cartbay-abandoned', 3000, array( '_cartbay_abandoned_at' => 3500 ) );

		$this->move_order( 'processing', 4000 );

		$this->assertSame( 'cartbay-abandoned', $this->state[50]['status'] );
	}

	public function test_a_cancelled_order_paid_later_recovers_its_older_cart(): void {
		$this->add( 42, 'cartbay-abandoned', 1000, array( '_cartbay_abandoned_at' => 1500 ) );
		$this->add( 900, 'cancelled', 2000 );
		$this->add( 51, 'cartbay-captured', 3900 );

		$this->move_order( 'processing', 4000 );

		$this->assertSame( 'cartbay-recovered', $this->state[42]['status'] );
		$this->assertArrayNotHasKey( '_cartbay_ordered_order_id', $this->state[51]['meta'] );
	}

	public function test_an_order_paid_at_once_stores_nothing_on_the_order(): void {
		$this->add( 42, 'cartbay-abandoned', 1000, array( '_cartbay_abandoned_at' => 1500 ) );
		$this->add( 900, 'pending', 2000 );

		$this->move_order( 'processing', 2001 );

		$this->assertSame( 'cartbay-recovered', $this->state[42]['status'] );
		$this->assertSame( array(), $this->state[900]['meta'] );
	}
}
