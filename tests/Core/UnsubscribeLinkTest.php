<?php
/**
 * Tests for unsubscribe links.
 *
 * @package WPAnchorBay\CartBay\Tests\Core
 */

namespace WPAnchorBay\CartBay\Tests\Core;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Mockery;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use WPAnchorBay\CartBay\Core\Container;
use WPAnchorBay\CartBay\Core\Plugin;
use WPAnchorBay\CartBay\Data\SessionRepository;
use WPAnchorBay\CartBay\Recovery\EmailSequenceService;
use WPAnchorBay\CartBay\Recovery\NotificationService;
use WPAnchorBay\CartBay\Utils\TokenHelper;

if ( ! defined( 'OBJECT' ) ) {
	define( 'OBJECT', 'OBJECT' );
}

/**
 * Unsubscribe link tests.
 *
 * @since 1.1.7
 */
class UnsubscribeLinkTest extends TestCase {

	/**
	 * Suppression hashes that were stored.
	 *
	 * @var array<int, string>
	 */
	private array $blocked = array();

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		$this->blocked = array();
		Functions\when( 'wp_salt' )->justReturn( 'site-salt' );
		Functions\when( 'get_option' )->alias(
			static fn( $name, $fallback = false ) => match ( $name ) {
				'cartbay_settings'          => array( 'log_enabled' => false ),
				'cartbay_campaign_settings' => array( 'enabled' => true ),
				default                     => $fallback,
			}
		);
		Functions\when( 'absint' )->alias( static fn( $v ) => abs( (int) $v ) );
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'sanitize_email' )->returnArg();
		Functions\when( 'sanitize_key' )->returnArg();
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'do_action' )->justReturn();
		Functions\when( 'get_transient' )->justReturn( false );
		Functions\when( 'set_transient' )->justReturn( true );
		Functions\when( 'get_page_by_path' )->justReturn( null );
		Functions\when( 'wc_get_orders' )->justReturn( array() );
		Functions\when( 'as_unschedule_all_actions' )->justReturn();
		Functions\when( 'home_url' )->returnArg();
		Functions\when( 'wp_insert_post' )->alias(
			function ( $post ) {
				$this->blocked[] = $post['post_name'];
				return 1;
			}
		);
		// Stops before the exit that follows every redirect.
		Functions\when( 'wp_safe_redirect' )->alias( static fn( $url ) => throw new \RuntimeException( $url ) );
	}

	protected function tearDown(): void {
		$_GET = array();
		Mockery::close();
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * Build an abandoned session.
	 *
	 * @param string $email  Billing email.
	 * @param string $source Capture source.
	 *
	 * @return \Mockery\MockInterface
	 */
	private function session( string $email, string $source = 'classic' ) {
		$session = Mockery::mock( 'WC_Order' );
		$session->shouldReceive( 'get_id' )->andReturn( 42 );
		$session->shouldReceive( 'get_status' )->andReturn( 'cartbay-abandoned' );
		$session->shouldReceive( 'get_billing_email' )->andReturn( $email );
		$session->shouldReceive( 'get_date_created' )->andReturn( null );
		$session->shouldReceive( 'get_meta' )->andReturnUsing( static fn( $key ) => '_cartbay_source' === $key ? $source : '' );

		return $session;
	}

	/**
	 * Open an unsubscribe link.
	 *
	 * @param string $opt_out Sealed value in the link.
	 *
	 * @return string Redirect URL.
	 */
	private function open_link( string $opt_out = '' ): string {
		$_GET = array( 'cartbay_unsubscribe' => 'token' );
		if ( '' !== $opt_out ) {
			$_GET['cartbay_optout'] = $opt_out;
		}

		$notifications = Mockery::mock( NotificationService::class );
		$notifications->shouldReceive( 'cancel_pending_for_session' );
		$container = Mockery::mock( Container::class );
		$container->shouldReceive( 'make' )->with( NotificationService::class )->andReturn( $notifications );
		$container->shouldReceive( 'make' )->with( SessionRepository::class )->andReturn( new SessionRepository() );

		$reflection = new ReflectionClass( Plugin::class );
		$plugin     = $reflection->newInstanceWithoutConstructor();
		$property   = $reflection->getProperty( 'container' );
		$property->setAccessible( true );
		$property->setValue( $plugin, $container );

		Functions\when( 'wc_get_order' )->justReturn( false );

		try {
			$plugin->handle_unsubscribe_request();
		} catch ( \RuntimeException $redirect ) {
			return $redirect->getMessage();
		}

		return '';
	}

	public function test_the_link_works_after_the_session_is_deleted(): void {
		$this->assertSame( '/?cartbay_unsub=success', $this->open_link( TokenHelper::seal_opt_out( 'Buyer@example.com' ) ) );
		$this->assertSame( array( TokenHelper::hash_email( 'buyer@example.com' ) ), $this->blocked );
	}

	public function test_the_mailed_address_is_blocked_not_the_sessions_new_one(): void {
		$session = $this->session( 'new@example.com' );
		$session->shouldNotReceive( 'set_status' );
		Functions\when( 'wc_get_orders' )->justReturn( array( $session ) );

		$this->assertSame( '/?cartbay_unsub=success', $this->open_link( TokenHelper::seal_opt_out( 'old@example.com' ) ) );
		$this->assertSame( array( TokenHelper::hash_email( 'old@example.com' ) ), $this->blocked );
	}

	/**
	 * Changing the session's address removes its tokens, so no session is found.
	 */
	public function test_after_an_address_change_only_the_mailed_address_can_be_blocked(): void {
		$this->assertSame( '/?cartbay_unsub=invalid', $this->open_link() );
		$this->assertSame( array(), $this->blocked );

		$this->assertSame( '/?cartbay_unsub=success', $this->open_link( TokenHelper::seal_opt_out( 'old@example.com' ) ) );
		$this->assertSame( array( TokenHelper::hash_email( 'old@example.com' ) ), $this->blocked );
	}

	public function test_an_old_link_still_uses_the_session(): void {
		$session = $this->session( 'buyer@example.com' );
		$session->shouldReceive( 'set_status' )->once()->with( 'wc-cartbay-suppress' );
		$session->shouldReceive( 'save' )->once();
		Functions\when( 'wc_get_orders' )->justReturn( array( $session ) );

		$this->assertSame( '/?cartbay_unsub=success', $this->open_link() );
		$this->assertSame( array( TokenHelper::hash_email( 'buyer@example.com' ) ), $this->blocked );
	}

	public function test_a_forged_or_changed_value_blocks_nobody(): void {
		$sealed = TokenHelper::seal_opt_out( 'buyer@example.com' );
		// Changes the first character of the encrypted part, after the 32-character nonce.
		$changed = substr_replace( $sealed, 'A' === $sealed[32] ? 'B' : 'A', 32, 1 );

		foreach ( array( '', 'short', TokenHelper::hash_email( 'buyer@example.com' ), $changed, $sealed . '!' ) as $value ) {
			$this->assertSame( '/?cartbay_unsub=invalid', $this->open_link( $value ) );
		}
		$this->assertSame( array(), $this->blocked );
	}

	public function test_a_value_from_another_site_blocks_nobody(): void {
		$sealed = TokenHelper::seal_opt_out( 'buyer@example.com' );
		Functions\when( 'wp_salt' )->justReturn( 'other-salt' );

		$this->assertSame( '', TokenHelper::open_opt_out( $sealed ) );
	}

	public function test_the_hash_is_not_readable_in_the_link(): void {
		$hash    = TokenHelper::hash_email( 'buyer@example.com' );
		$sealed  = TokenHelper::seal_opt_out( 'buyer@example.com' );
		$decoded = sodium_base642bin( $sealed, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING );

		$this->assertMatchesRegularExpression( '/^[A-Za-z0-9_-]+$/', $sealed );
		$this->assertStringNotContainsString( $hash, $sealed . $decoded );
		$this->assertStringNotContainsString( hex2bin( $hash ), $decoded );
	}

	public function test_only_a_real_email_carries_the_sealed_value(): void {
		$urls = array();
		Functions\when( 'add_query_arg' )->alias( static fn( $args ) => $args );
		Functions\when( 'wp_generate_password' )->justReturn( 'token' );
		$email = Mockery::mock();
		$email->shouldReceive( 'is_enabled' )->andReturn( true );
		$email->shouldReceive( 'trigger' )->andReturnUsing(
			static function ( ...$args ) use ( &$urls ) {
				$urls[] = $args[4];
				return true;
			}
		);
		$mailer = Mockery::mock();
		$mailer->shouldReceive( 'get_emails' )->andReturn( array( 'CartBay_Email_Recovery_1' => $email ) );
		$woocommerce = Mockery::mock();
		$woocommerce->shouldReceive( 'mailer' )->andReturn( $mailer );
		Functions\when( 'WC' )->justReturn( $woocommerce );

		$notifications = Mockery::mock( NotificationService::class );
		$notifications->shouldReceive( 'get_notification_for_step' )->andReturn( array( 'id' => 'n1' ) );
		$notifications->shouldReceive( 'mark_attempted', 'mark_sent' );
		$sessions = Mockery::mock( SessionRepository::class );
		$sessions->shouldReceive( 'add_event' );

		foreach ( array( 'classic', 'test' ) as $source ) {
			$session = $this->session( 'buyer@example.com', $source );
			$session->shouldReceive( 'add_meta_data', 'update_meta_data', 'save' );
			Functions\when( 'wc_get_order' )->justReturn( $session );
			( new EmailSequenceService( $sessions, $notifications ) )->send_step( 42, 0 );
		}

		$this->assertSame( TokenHelper::hash_email( 'buyer@example.com' ), TokenHelper::open_opt_out( $urls[0]['cartbay_optout'] ) );
		$this->assertSame( array( 'cartbay_unsubscribe' => 'token' ), $urls[1] );
	}
}
