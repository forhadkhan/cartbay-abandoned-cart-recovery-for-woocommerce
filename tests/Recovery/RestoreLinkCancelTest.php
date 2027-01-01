<?php
/**
 * Tests for cancelling a session's restore link.
 *
 * @package WPAnchorBay\CartBay\Tests\Recovery
 */

namespace WPAnchorBay\CartBay\Tests\Recovery;

use Brain\Monkey;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use Mockery;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionProperty;
use WPAnchorBay\CartBay\Admin\Settings\SettingsPage;
use WPAnchorBay\CartBay\Admin\Settings\SettingsUrl;
use WPAnchorBay\CartBay\Core\Container;
use WPAnchorBay\CartBay\Data\SessionRepository;
use WPAnchorBay\CartBay\Recovery\AbandonmentScheduler;
use WPAnchorBay\CartBay\Recovery\EmailSequenceService;
use WPAnchorBay\CartBay\Recovery\NotificationService;
use WPAnchorBay\CartBay\Recovery\RestoreService;
use WPAnchorBay\CartBay\Utils\TokenHelper;

if ( ! defined( 'MINUTE_IN_SECONDS' ) ) {
	define( 'MINUTE_IN_SECONDS', 60 );
}
if ( ! defined( 'DAY_IN_SECONDS' ) ) {
	define( 'DAY_IN_SECONDS', 86400 );
}

/**
 * Covers the admin action that cancels a restore link.
 *
 * @since 1.2.0
 */
class RestoreLinkCancelTest extends TestCase {
	/**
	 * Meta of the session double.
	 *
	 * @var array<string, mixed>
	 */
	private array $meta = array();

	/**
	 * Prepare WordPress function doubles.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();

		$_GET       = array();
		$this->meta = array(
			'_cartbay_token_hash'       => TokenHelper::hash( 'latest' ),
			'_cartbay_token_expires_at' => time() + 3600,
			'_cartbay_token_hashes'     => array(
				array(
					'hash'       => TokenHelper::hash( 'earlier' ),
					'expires_at' => time() + 3600,
				),
				array(
					'hash'       => TokenHelper::hash( 'latest' ),
					'expires_at' => time() + 3600,
				),
			),
		);

		Functions\when( 'get_option' )->alias(
			static fn ( $name, $fallback = false ) => 'cartbay_settings' === $name ? array( 'log_enabled' => false ) : $fallback
		);
		Functions\when( 'absint' )->alias( static fn ( $v ) => abs( (int) $v ) );
		Functions\when( '__' )->returnArg();
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'sanitize_email' )->returnArg();
		Functions\when( 'esc_html__' )->returnArg();
		Functions\when( 'do_action' )->justReturn();
		Functions\when( 'delete_transient' )->justReturn( true );
		Functions\when( 'get_current_user_id' )->justReturn( 1 );
	}

	/**
	 * Clean up WordPress function doubles.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		$_GET = array();
		Mockery::close();
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * Build a session double backed by $this->meta.
	 *
	 * @param string $status Order status.
	 *
	 * @return \Mockery\MockInterface
	 */
	private function session( string $status = 'cartbay-abandoned' ) {
		$session = Mockery::mock( 'WC_Order' );
		$session->shouldReceive( 'get_id' )->andReturn( 42 );
		$session->shouldReceive( 'get_status' )->andReturn( $status );
		$session->shouldReceive( 'get_billing_email' )->andReturn( '' );
		$session->shouldReceive( 'get_date_created' )->andReturn( null );
		$session->shouldReceive( 'get_meta' )->andReturnUsing( fn ( $key ) => $this->meta[ $key ] ?? '' );
		$session->shouldReceive( 'update_meta_data' )->andReturnUsing(
			function ( $key, $value ) {
				$this->meta[ $key ] = $value;
			}
		)->byDefault();
		$session->shouldReceive( 'save' )->byDefault();

		return $session;
	}

	/**
	 * Every sent link stops working, reminders are removed, and a repeat does nothing.
	 *
	 * @return void
	 */
	public function test_cancel_ends_every_link_once(): void {
		$session = $this->session();
		$this->assertTrue( TokenHelper::validate_restore_token( $session, 'earlier' ) );
		$this->assertTrue( TokenHelper::validate_restore_token( $session, 'latest' ) );

		$unscheduled = array();
		Functions\when( 'as_unschedule_all_actions' )->alias(
			static function ( $hook, $args ) use ( &$unscheduled ) {
				$unscheduled[] = $args;
			}
		);
		$notifications = Mockery::mock( NotificationService::class );
		$notifications->shouldReceive( 'cancel_pending_for_session' )->once()->with( 42, 'link_cancelled' );
		$sessions = Mockery::mock( SessionRepository::class );
		$sessions->shouldReceive( 'add_event' )->once()->with( 42, 'restore_link_cancelled', array( 'user_id' => 1 ) );

		$service = new RestoreService( $sessions, $notifications );

		$this->assertTrue( $service->cancel_link( $session ) );
		$this->assertFalse( $service->cancel_link( $session ) );

		$this->assertFalse( TokenHelper::validate_restore_token( $session, 'earlier' ) );
		$this->assertFalse( TokenHelper::validate_restore_token( $session, 'latest' ) );
		// The hashes stay, so an old link finds the session and shows the expired page.
		$this->assertSame( TokenHelper::hash( 'latest' ), $this->meta['_cartbay_token_hash'] );
		$this->assertCount( 2, $this->meta['_cartbay_token_hashes'] );
		$this->assertSame( array( array( 42, 0 ), array( 42, 1 ), array( 42, 2 ) ), $unscheduled );
	}

	/**
	 * A later reminder for a cancelled session sends nothing and issues no new link.
	 *
	 * @return void
	 */
	public function test_cancelled_session_gets_no_reminder(): void {
		$this->meta[ RestoreService::CANCELLED_META_KEY ] = time();

		$session = $this->session();
		$session->shouldNotReceive( 'update_meta_data' );
		Functions\when( 'wc_get_order' )->justReturn( $session );
		Functions\expect( 'wp_generate_password' )->never();
		Filters\expectApplied( 'cartbay_email_coupon' )->never();

		$notifications = Mockery::mock( NotificationService::class );
		$notifications->shouldReceive( 'cancel_for_step' )->once()->with( 42, 1, 'link_cancelled' );
		$notifications->shouldNotReceive( 'queue' );
		$sessions = Mockery::mock( SessionRepository::class );
		$sessions->shouldReceive( 'add_event' )->once();

		( new EmailSequenceService( $sessions, $notifications ) )->send_step( 42, 1 );

		$this->addToAssertionCount( 1 );
	}

	/**
	 * Marking a cancelled cart abandoned schedules no reminders.
	 *
	 * @return void
	 */
	public function test_cancelled_session_is_not_scheduled_again(): void {
		$this->meta[ RestoreService::CANCELLED_META_KEY ] = time();

		$session = $this->session( 'cartbay-captured' );
		$session->shouldReceive( 'set_status' );
		Functions\expect( 'as_schedule_single_action' )->never();

		$notifications = Mockery::mock( NotificationService::class );
		$notifications->shouldNotReceive( 'queue' );

		$scheduler = new AbandonmentScheduler( Mockery::mock( SessionRepository::class )->shouldIgnoreMissing(), $notifications );
		$method    = new \ReflectionMethod( AbandonmentScheduler::class, 'mark_abandoned' );
		$method->setAccessible( true );
		$method->invoke( $scheduler, $session );

		$this->addToAssertionCount( 1 );
	}

	/**
	 * Build the settings page around a restore service double.
	 *
	 * @param RestoreService $restore Restore service.
	 *
	 * @return SettingsPage
	 */
	private function page( RestoreService $restore ): SettingsPage {
		$container = new Container();
		$container->bind( RestoreService::class, static fn () => $restore );

		$page = ( new ReflectionClass( SettingsPage::class ) )->newInstanceWithoutConstructor();
		foreach (
			array(
				'container' => $container,
				'url'       => Mockery::mock( SettingsUrl::class )->shouldReceive( 'section' )->andReturn( 'https://store.test/overview' )->getMock(),
			) as $name => $value
		) {
			$property = new ReflectionProperty( SettingsPage::class, $name );
			$property->setAccessible( true );
			$property->setValue( $page, $value );
		}

		return $page;
	}

	/**
	 * Refused requests never reach the cancel action.
	 *
	 * @param bool   $capable     Whether the user may manage the shop.
	 * @param bool   $valid_nonce Whether the nonce passes.
	 * @param string $status      Status of the requested order.
	 *
	 * @dataProvider refused_requests
	 *
	 * @return void
	 */
	public function test_handler_refuses( bool $capable, bool $valid_nonce, string $status ): void {
		$_GET['session_id'] = '42';
		Functions\when( 'current_user_can' )->justReturn( $capable );
		Functions\when( 'check_admin_referer' )->alias(
			static function () use ( $valid_nonce ) {
				if ( ! $valid_nonce ) {
					throw new \RuntimeException( 'refused' );
				}
			}
		);
		Functions\when( 'wp_die' )->alias(
			static function () {
				throw new \RuntimeException( 'refused' );
			}
		);
		Functions\when( 'wc_get_order' )->justReturn( $this->session( $status ) );

		$restore = Mockery::mock( RestoreService::class );
		$restore->shouldNotReceive( 'cancel_link' );

		$this->expectException( \RuntimeException::class );
		$this->expectExceptionMessage( 'refused' );
		$this->page( $restore )->handle_cancel_restore_link();
	}

	/**
	 * Requests the handler must refuse.
	 *
	 * @return array<string, array<int, mixed>>
	 */
	public static function refused_requests(): array {
		return array(
			'no capability' => array( false, true, 'cartbay-abandoned' ),
			'bad nonce'     => array( true, false, 'cartbay-abandoned' ),
			'a shop order'  => array( true, true, 'processing' ),
		);
	}

	/**
	 * An allowed request checks the session's own nonce, cancels and redirects.
	 *
	 * @return void
	 */
	public function test_handler_cancels_and_redirects(): void {
		$_GET['session_id'] = '42';
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\expect( 'check_admin_referer' )->once()->with( 'cartbay_cancel_restore_link_42', 'cartbay_nonce' );
		Functions\when( 'wc_get_order' )->justReturn( $this->session() );
		Functions\when( 'add_query_arg' )->justReturn( 'https://store.test/overview?wc_message=ok' );
		Functions\when( 'wp_safe_redirect' )->alias(
			static function ( $url ) {
				// Stops before the handler's exit.
				throw new \RuntimeException( $url ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- test double.
			}
		);

		$restore = Mockery::mock( RestoreService::class );
		$restore->shouldReceive( 'cancel_link' )->once()->andReturn( true );

		$this->expectExceptionMessage( 'https://store.test/overview?wc_message=ok' );
		$this->page( $restore )->handle_cancel_restore_link();
	}

	/**
	 * An earlier email's link is searched for by its hash, not among the newest sessions only.
	 *
	 * @return void
	 */
	public function test_earlier_link_lookup_matches_the_hash(): void {
		$query = array();
		Functions\when( 'wc_get_orders' )->alias(
			function ( $args ) use ( &$query ) {
				$query = $args;
				return array( $this->session() );
			}
		);
		$sessions = Mockery::mock( SessionRepository::class );
		$sessions->shouldReceive( 'find_by_token_hash' )->andReturn( null );

		$method = new \ReflectionMethod( RestoreService::class, 'find_session_by_restore_token_hash' );
		$method->setAccessible( true );
		$found = $method->invoke(
			new RestoreService( $sessions, Mockery::mock( NotificationService::class ) ),
			TokenHelper::hash( 'earlier' )
		);

		$this->assertNotNull( $found );
		$this->assertSame( '_cartbay_token_hashes', $query['meta_key'] );
		$this->assertSame( TokenHelper::hash( 'earlier' ), $query['meta_value'] );
		$this->assertSame( 'LIKE', $query['meta_compare'] );
	}
}
