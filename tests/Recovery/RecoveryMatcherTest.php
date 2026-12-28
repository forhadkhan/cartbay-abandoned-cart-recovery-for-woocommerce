<?php
/**
 * Tests for order matching, session reuse after an order and the inactive query.
 *
 * @package WPAnchorBay\CartBay\Tests\Recovery
 */

namespace WPAnchorBay\CartBay\Tests\Recovery;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Mockery;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use WPAnchorBay\CartBay\Data\SessionRepository;
use WPAnchorBay\CartBay\Recovery\CaptureService;
use WPAnchorBay\CartBay\Recovery\NotificationService;
use WPAnchorBay\CartBay\Recovery\OrderGuard;
use WPAnchorBay\CartBay\Recovery\RecoveryMatcher;

if ( ! defined( 'MINUTE_IN_SECONDS' ) ) {
	define( 'MINUTE_IN_SECONDS', 60 );
}

if ( ! defined( 'DAY_IN_SECONDS' ) ) {
	define( 'DAY_IN_SECONDS', 86400 );
}

/**
 * Recovery matcher tests.
 *
 * @since 1.1.3
 */
class RecoveryMatcherTest extends TestCase {

	/**
	 * Prepare WordPress function doubles.
	 *
	 * @since 1.1.3
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\when( 'get_option' )->alias(
			static function ( $name, $default = false ) {
				if ( 'cartbay_settings' === $name ) {
					return array( 'log_enabled' => false );
				}
				return $default;
			}
		);
		Functions\when( 'absint' )->alias( static fn( $v ) => abs( (int) $v ) );
		Functions\when( 'sanitize_email' )->returnArg();
		Functions\when( 'sanitize_key' )->returnArg();
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'do_action' )->justReturn();
		Functions\when( 'delete_transient' )->justReturn( true );
		Functions\when( 'as_unschedule_all_actions' )->justReturn();
	}

	/**
	 * Clean up WordPress function doubles.
	 *
	 * @since 1.1.3
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		Mockery::close();
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * Captured sessions the repository double returns for the shopper.
	 *
	 * @since 1.1.6
	 *
	 * @var array<int, \Mockery\MockInterface>
	 */
	private array $other_captures = array();

	/**
	 * Build an order mock with the given status.
	 *
	 * @since 1.1.3
	 *
	 * @param string $status Order status.
	 *
	 * @return \Mockery\MockInterface
	 */
	private function order( string $status ) {
		$order = Mockery::mock( 'WC_Order' );
		$order->shouldReceive( 'get_id' )->andReturn( 900 );
		$order->shouldReceive( 'get_status' )->andReturn( $status );
		$order->shouldReceive( 'get_billing_email' )->andReturn( 'buyer@example.com' );
		$order->shouldReceive( 'get_total' )->andReturn( '25.00' );
		$order->shouldReceive( 'get_date_paid' )->andReturn( null );
		$order->shouldReceive( 'get_date_created' )->andReturn( null );
		$order->shouldReceive( 'update_meta_data', 'save_meta_data' );
		$order->shouldReceive( 'get_meta' )->andReturnUsing(
			static fn( $key ) => '_cartbay_session_id' === $key ? 42 : ''
		);

		return $order;
	}

	/**
	 * Build a session mock.
	 *
	 * @since 1.1.3
	 *
	 * @param string $status       Unprefixed session status.
	 * @param int    $abandoned_at Abandonment timestamp.
	 * @param string $created_via  How the session order was created.
	 *
	 * @return \Mockery\MockInterface
	 */
	private function session( string $status, int $abandoned_at, string $created_via = 'cartbay' ) {
		$session = Mockery::mock( 'WC_Order' );
		$session->shouldReceive( 'get_id' )->andReturn( 42 );
		$session->shouldReceive( 'get_created_via' )->andReturn( $created_via );
		$session->shouldReceive( 'get_status' )->andReturn( $status );
		$session->shouldReceive( 'get_meta' )->andReturnUsing(
			static fn( $key ) => '_cartbay_abandoned_at' === $key ? $abandoned_at : ''
		);

		return $session;
	}

	/**
	 * Build a matcher whose repository finds the given session.
	 *
	 * @since 1.1.3
	 *
	 * @param \Mockery\MockInterface $session Session mock.
	 *
	 * @return RecoveryMatcher
	 */
	private function matcher_for( $session ): RecoveryMatcher {
		$sessions = Mockery::mock( SessionRepository::class );
		$sessions->shouldReceive( 'find_by_recovered_order_id' )->andReturn( null );
		$sessions->shouldReceive( 'find_by_session_id' )->with( 42 )->andReturn( $session );
		$sessions->shouldReceive( 'find_captured_by_email' )->andReturn( $this->other_captures );
		$sessions->shouldReceive( 'add_event' );

		$notifications = Mockery::mock( NotificationService::class );
		$notifications->shouldReceive( 'latest_sent_notification_id' )->andReturn( '' );
		$notifications->shouldReceive( 'cancel_pending_for_session' );

		return new RecoveryMatcher( $sessions, $notifications );
	}

	/**
	 * An order placed before abandonment flags the session and changes nothing else.
	 *
	 * @since 1.1.3
	 *
	 * @return void
	 */
	public function test_order_before_abandonment_flags_session(): void {
		$session = $this->session( 'cartbay-captured', 0 );
		$session->shouldReceive( 'update_meta_data' )->once()->with( OrderGuard::ORDERED_META_KEY, 900 );
		$session->shouldReceive( 'save' )->once();
		$session->shouldNotReceive( 'set_status' );

		$this->matcher_for( $session )->handle_status_change( 900, 'pending', 'processing', $this->order( 'processing' ) );

		$this->addToAssertionCount( 1 );
	}

	/**
	 * An on-hold order stops the sequence but is not attributed as recovered.
	 *
	 * The session is flagged, so the shopper's next cart cannot reuse it.
	 *
	 * @since 1.1.3
	 *
	 * @return void
	 */
	public function test_on_hold_order_is_not_attributed_as_recovered(): void {
		$session = $this->session( 'cartbay-abandoned', 1700000000 );
		$session->shouldNotReceive( 'set_status' );
		$session->shouldReceive( 'update_meta_data' )->once()->with( OrderGuard::ORDERED_META_KEY, 900 );
		$session->shouldReceive( 'save' )->once();

		$this->matcher_for( $session )->handle_status_change( 900, 'pending', 'on-hold', $this->order( 'on-hold' ) );

		$this->addToAssertionCount( 1 );
	}

	/**
	 * A processing order still recovers an abandoned session.
	 *
	 * @since 1.1.3
	 *
	 * @return void
	 */
	public function test_processing_order_still_recovers_abandoned_session(): void {
		$session = $this->session( 'cartbay-abandoned', 1700000000 );
		$session->shouldReceive( 'set_status' )->once()->with( 'wc-cartbay-recovered' );
		$session->shouldReceive( 'update_meta_data' );
		$session->shouldReceive( 'save' );
		Functions\when( 'WC' )->justReturn( (object) array( 'session' => null ) );

		$this->matcher_for( $session )->handle_status_change( 900, 'pending', 'processing', $this->order( 'processing' ) );

		$this->addToAssertionCount( 1 );
	}

	/**
	 * Completing an order that was already paid must not match it again.
	 *
	 * @since 1.1.6
	 *
	 * @return void
	 */
	public function test_processing_to_completed_matches_nothing(): void {
		$sessions = Mockery::mock( SessionRepository::class );
		$sessions->shouldNotReceive( 'find_by_recovered_order_id' );
		$sessions->shouldNotReceive( 'find_by_session_id' );
		$matcher = new RecoveryMatcher( $sessions, Mockery::mock( NotificationService::class ) );

		$matcher->handle_status_change( 900, 'processing', 'completed', $this->order( 'completed' ) );
		$matcher->handle_status_change( 900, 'completed', 'processing', $this->order( 'processing' ) );

		$this->addToAssertionCount( 1 );
	}

	/**
	 * An on-hold order that is then paid still recovers the session.
	 *
	 * @since 1.1.6
	 *
	 * @return void
	 */
	public function test_on_hold_to_processing_recovers(): void {
		$session = $this->session( 'cartbay-abandoned', 1700000000 );
		$session->shouldReceive( 'set_status' )->once()->with( 'wc-cartbay-recovered' );
		$session->shouldReceive( 'update_meta_data' );
		$session->shouldReceive( 'save' );
		Functions\when( 'WC' )->justReturn( (object) array( 'session' => null ) );

		$this->matcher_for( $session )->handle_status_change( 900, 'on-hold', 'processing', $this->order( 'processing' ) );

		$this->addToAssertionCount( 1 );
	}

	/**
	 * An order that already recovered a session cannot recover a second one.
	 *
	 * @since 1.1.6
	 *
	 * @return void
	 */
	public function test_one_order_recovers_only_one_session(): void {
		$recovered = $this->session( 'cartbay-recovered', 1700000000 );
		$sessions  = Mockery::mock( SessionRepository::class );
		$sessions->shouldReceive( 'find_by_recovered_order_id' )->once()->with( 900 )->andReturn( $recovered );
		$sessions->shouldNotReceive( 'find_by_session_id' );
		$sessions->shouldNotReceive( 'find_latest_recoverable_by_email' );

		Functions\when( 'wc_get_order' )->justReturn( $this->order( 'processing' ) );
		( new RecoveryMatcher( $sessions, Mockery::mock( NotificationService::class ) ) )->handle_order( 900 );

		$this->addToAssertionCount( 1 );
	}

	/**
	 * A session recovered by another order falls through to the email match.
	 *
	 * @since 1.1.6
	 *
	 * @return void
	 */
	public function test_attributed_session_recovered_by_another_order_falls_through_to_email(): void {
		$taken = $this->session( 'cartbay-recovered', 1700000000 );
		$taken->shouldNotReceive( 'set_status' );
		$open = $this->session( 'cartbay-abandoned', 1700000000 );
		$open->shouldReceive( 'set_status' )->once()->with( 'wc-cartbay-recovered' );
		$open->shouldReceive( 'update_meta_data' );
		$open->shouldReceive( 'save' );
		Functions\when( 'WC' )->justReturn( (object) array( 'session' => null ) );

		$sessions = Mockery::mock( SessionRepository::class );
		$sessions->shouldReceive( 'find_by_recovered_order_id' )->andReturn( null );
		$sessions->shouldReceive( 'find_by_session_id' )->once()->andReturn( $taken );
		$sessions->shouldReceive( 'find_latest_recoverable_by_email' )->once()->andReturn( $open );
		$sessions->shouldReceive( 'find_captured_by_email' )->andReturn( array() );
		$sessions->shouldReceive( 'add_event' );
		$notifications = Mockery::mock( NotificationService::class );
		$notifications->shouldReceive( 'latest_sent_notification_id' )->andReturn( '' );
		$notifications->shouldReceive( 'cancel_pending_for_session' );

		Functions\when( 'wc_get_order' )->justReturn( $this->order( 'processing' ) );
		( new RecoveryMatcher( $sessions, $notifications ) )->handle_order( 900 );

		$this->addToAssertionCount( 1 );
	}

	/**
	 * Order storage that ignores the meta arguments returns unrelated sessions.
	 *
	 * @since 1.1.6
	 *
	 * @return void
	 */
	public function test_recovered_order_lookup_checks_the_stored_order_id(): void {
		$unrelated = Mockery::mock( 'WC_Order' );
		$unrelated->shouldReceive( 'get_meta' )->with( '_cartbay_recovered_order_id', true )->andReturn( '111' );
		$match = Mockery::mock( 'WC_Order' );
		$match->shouldReceive( 'get_meta' )->with( '_cartbay_recovered_order_id', true )->andReturn( '900' );

		Functions\expect( 'wc_get_orders' )->twice()->andReturn( array( $unrelated ), array( $unrelated, $match ) );

		$this->assertNull( ( new SessionRepository() )->find_by_recovered_order_id( 900 ) );
		$this->assertSame( $match, ( new SessionRepository() )->find_by_recovered_order_id( 900 ) );
	}

	/**
	 * Paying for one cart flags the shopper's other captured cart.
	 *
	 * @since 1.1.6
	 *
	 * @return void
	 */
	public function test_other_captured_cart_is_flagged(): void {
		$capture = Mockery::mock( 'WC_Order' );
		$capture->shouldReceive( 'get_id' )->andReturn( 43 );
		$capture->shouldReceive( 'update_meta_data' )->once()->with( OrderGuard::ORDERED_META_KEY, 900 );
		$capture->shouldReceive( 'save' )->once();
		$this->other_captures = array( $capture );

		$session = $this->session( 'cartbay-abandoned', 1700000000 );
		$session->shouldReceive( 'set_status' )->once();
		$session->shouldReceive( 'update_meta_data' );
		$session->shouldReceive( 'save' );
		Functions\when( 'WC' )->justReturn( (object) array( 'session' => null ) );

		$this->matcher_for( $session )->handle_status_change( 900, 'pending', 'processing', $this->order( 'processing' ) );

		$this->addToAssertionCount( 1 );
	}

	/**
	 * A cart started after an order was paid is not claimed by that order.
	 *
	 * @since 1.1.6
	 *
	 * @return void
	 */
	public function test_cart_started_after_payment_is_left_alone(): void {
		$date  = static fn( int $time ) => new class( $time ) {
			public function __construct( private int $time ) {}
			public function getTimestamp(): int {
				return $this->time;
			}
		};
		$newer = Mockery::mock( 'WC_Order' );
		$newer->shouldReceive( 'get_created_via' )->andReturn( 'cartbay' );
		$newer->shouldReceive( 'get_date_created' )->andReturn( $date( 2000 ) );
		$newer->shouldNotReceive( 'set_status' );
		$newer->shouldNotReceive( 'update_meta_data' );

		$order = Mockery::mock( 'WC_Order' );
		$order->shouldReceive( 'get_id' )->andReturn( 900 );
		$order->shouldReceive( 'get_status' )->andReturn( 'completed' );
		$order->shouldReceive( 'get_billing_email' )->andReturn( 'buyer@example.com' );
		$order->shouldReceive( 'get_meta' )->andReturn( '' );
		$order->shouldReceive( 'get_date_paid' )->andReturn( $date( 1000 ) );

		$sessions = Mockery::mock( SessionRepository::class );
		$sessions->shouldReceive( 'find_by_recovered_order_id' )->andReturn( null );
		$sessions->shouldReceive( 'find_latest_recoverable_by_email' )->once()->andReturn( $newer );

		( new RecoveryMatcher( $sessions, Mockery::mock( NotificationService::class ) ) )->handle_status_change( 900, 'shipped', 'completed', $order );

		$this->addToAssertionCount( 1 );
	}

	/**
	 * A test cart is never credited, however the order points at it.
	 *
	 * @since 1.1.6
	 *
	 * @return void
	 */
	public function test_test_session_is_never_recovered(): void {
		$test = $this->session( 'cartbay-abandoned', 1700000000, 'cartbay-test' );
		$test->shouldNotReceive( 'set_status' );
		$test->shouldNotReceive( 'update_meta_data' );

		$sessions = Mockery::mock( SessionRepository::class );
		$sessions->shouldReceive( 'find_by_recovered_order_id' )->andReturn( null );
		$sessions->shouldReceive( 'find_by_session_id' )->once()->andReturn( $test );
		$sessions->shouldReceive( 'find_by_token_hash' )->once()->andReturn( $test );
		$sessions->shouldReceive( 'find_latest_recoverable_by_email' )->once()->andReturn( null );

		$order = Mockery::mock( 'WC_Order' );
		$order->shouldReceive( 'get_id' )->andReturn( 900 );
		$order->shouldReceive( 'get_status' )->andReturn( 'processing' );
		$order->shouldReceive( 'get_date_paid' )->andReturn( null );
		$order->shouldReceive( 'get_billing_email' )->andReturn( 'buyer@example.com' );
		$order->shouldReceive( 'get_meta' )->andReturnUsing(
			static fn( $key ) => '_cartbay_session_id' === $key ? 42 : ( '_cartbay_restore_token_hash' === $key ? 'abc' : '' )
		);

		( new RecoveryMatcher( $sessions, Mockery::mock( NotificationService::class ) ) )->handle_status_change( 900, 'pending', 'processing', $order );

		$this->addToAssertionCount( 1 );
	}

	/**
	 * A newer test cart does not hide the shopper's real one.
	 *
	 * @since 1.1.6
	 *
	 * @return void
	 */
	public function test_email_lookup_looks_past_a_test_cart(): void {
		$test = $this->session( 'cartbay-abandoned', 1700000000, 'cartbay-test' );
		$real = $this->session( 'cartbay-abandoned', 1690000000 );

		// The newer test cart comes first, so a query limited to one row would miss the real cart.
		Functions\when( 'wc_get_orders' )->alias(
			static function ( $args ) use ( $test, $real ) {
				if ( 'wc-cartbay-abandoned' !== $args['status'][0] ) {
					return array();
				}
				$found = array( $test, $real );
				return $args['limit'] > 0 ? array_slice( $found, ( $args['paged'] - 1 ) * $args['limit'], $args['limit'] ) : $found;
			}
		);

		$this->assertSame( $real, ( new SessionRepository() )->find_latest_recoverable_by_email( 'buyer@example.com', 30 ) );
	}

	/**
	 * The lookup loads small pages and stops at the first real cart.
	 *
	 * @since 1.1.7
	 *
	 * @return void
	 */
	public function test_email_lookup_pages_until_the_first_real_cart(): void {
		$found   = array_fill( 0, 12, $this->session( 'cartbay-abandoned', 1700000000, 'cartbay-test' ) );
		$real    = $this->session( 'cartbay-abandoned', 1690000000 );
		$found[] = $real;
		$found   = array_merge( $found, array_fill( 0, 50, $this->session( 'cartbay-abandoned', 1680000000 ) ) );
		$loaded  = 0;
		Functions\when( 'wc_get_orders' )->alias(
			static function ( $args ) use ( $found, &$loaded ) {
				$page    = $args['limit'] > 0 ? array_slice( $found, ( $args['paged'] - 1 ) * $args['limit'], $args['limit'] ) : $found;
				$loaded += count( $page );
				return $page;
			}
		);

		$this->assertSame( $real, ( new SessionRepository() )->find_latest_recoverable_by_email( 'buyer@example.com', 30 ) );
		$this->assertSame( 20, $loaded );
	}

	/**
	 * A cart restored from a test email leaves no CartBay attribution on the order.
	 *
	 * @since 1.1.6
	 *
	 * @return void
	 */
	public function test_test_restore_adds_no_attribution_to_the_order(): void {
		$wc_session = Mockery::mock();
		$wc_session->shouldReceive( 'get' )->andReturnUsing(
			static fn( $key ) => 'cartbay_restored_session_id' === $key ? 42 : 'abc'
		);
		Functions\when( 'WC' )->justReturn( (object) array( 'session' => $wc_session ) );

		$sessions = Mockery::mock( SessionRepository::class );
		$sessions->shouldReceive( 'find_by_session_id' )->with( 42 )->andReturn( $this->session( 'cartbay-abandoned', 1700000000, 'cartbay-test' ) );

		$order = Mockery::mock( 'WC_Order' );
		$order->shouldNotReceive( 'update_meta_data' );

		( new RecoveryMatcher( $sessions, Mockery::mock( NotificationService::class ) ) )->attach_checkout_attribution( $order );

		$this->addToAssertionCount( 1 );
	}

	/**
	 * A session whose shopper ordered is not reused for the next cart.
	 *
	 * @since 1.1.3
	 *
	 * @return void
	 */
	public function test_ordered_session_is_not_reused_for_capture(): void {
		$hash = hash( 'sha256', 'token' );

		$build = static function ( int $ordered ) use ( $hash ) {
			$session = Mockery::mock( 'WC_Order' );
			$session->shouldReceive( 'get_status' )->andReturn( 'cartbay-captured' );
			$session->shouldReceive( 'get_meta' )->andReturnUsing(
				static function ( $key ) use ( $hash, $ordered ) {
					if ( '_cartbay_capture_token_hash' === $key ) {
						return $hash;
					}
					return OrderGuard::ORDERED_META_KEY === $key ? $ordered : '';
				}
			);
			return $session;
		};

		$reflection = new ReflectionClass( CaptureService::class );
		$service    = $reflection->newInstanceWithoutConstructor();
		$method     = $reflection->getMethod( 'can_update_session' );
		$method->setAccessible( true );

		$this->assertTrue( $method->invoke( $service, $build( 0 ), 'token' ) );
		$this->assertFalse( $method->invoke( $service, $build( 900 ), 'token' ) );
	}

	/**
	 * The inactive-session query excludes sessions flagged as ordered.
	 *
	 * @since 1.1.3
	 *
	 * @return void
	 */
	public function test_inactive_query_excludes_ordered_sessions(): void {
		$ordered = Mockery::mock( 'WC_Order' );
		$ordered->shouldReceive( 'get_meta' )->with( '_cartbay_ordered_order_id' )->andReturn( '55' );

		$open = Mockery::mock( 'WC_Order' );
		$open->shouldReceive( 'get_meta' )->with( '_cartbay_ordered_order_id' )->andReturn( '' );

		Functions\expect( 'wc_get_orders' )
			->once()
			->with(
				Mockery::on(
					static fn( $args ) => ! isset( $args['meta_query'] ) && 'wc-cartbay-captured' === $args['status'][0]
				)
			)
			->andReturn( array( $ordered, $open ) );

		$this->assertSame( array( $open ), ( new SessionRepository() )->get_inactive_captured( 30 ) );
	}
}
