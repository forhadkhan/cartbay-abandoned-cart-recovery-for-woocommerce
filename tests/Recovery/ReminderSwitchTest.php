<?php
/**
 * Tests for switching single reminders and the whole sequence off.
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
use WPAnchorBay\CartBay\Admin\Settings\RecoverySequenceSection;
use WPAnchorBay\CartBay\Api\Routes\TestRoute;
use WPAnchorBay\CartBay\Core\Plugin;
use WPAnchorBay\CartBay\Data\SessionRepository;
use WPAnchorBay\CartBay\Email\AbstractCartBayRecoveryEmail;
use WPAnchorBay\CartBay\Recovery\AbandonmentScheduler;
use WPAnchorBay\CartBay\Recovery\EmailSequenceService;
use WPAnchorBay\CartBay\Recovery\NotificationService;
use WPAnchorBay\CartBay\Recovery\SequenceSettings;

if ( ! defined( 'MINUTE_IN_SECONDS' ) ) {
	define( 'MINUTE_IN_SECONDS', 60 );
}
if ( ! defined( 'DAY_IN_SECONDS' ) ) {
	define( 'DAY_IN_SECONDS', 86400 );
}
if ( ! defined( 'OBJECT' ) ) {
	define( 'OBJECT', 'OBJECT' );
}

require_once __DIR__ . '/ReminderSwitchEmailStub.php';
require_once __DIR__ . '/AdminSettingsStub.php';

if ( ! class_exists( 'WC_Admin_Settings' ) ) {
	class_alias( AdminSettingsStub::class, 'WC_Admin_Settings' );
}

if ( ! class_exists( 'WC_Email' ) ) {
	class_alias( ReminderSwitchEmailStub::class, 'WC_Email' );
}

/**
 * Reminder switch tests.
 *
 * @since 1.1.6
 */
class ReminderSwitchTest extends TestCase {

	/**
	 * Option storage.
	 *
	 * @var array<string, mixed>
	 */
	private array $options = array();

	/**
	 * Prepare WordPress function doubles.
	 *
	 * @since 1.1.6
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();

		$_POST         = array();
		$this->options = array(
			'cartbay_campaign_settings' => array(
				'enabled' => true,
				'steps'   => array(
					array( 'delay_minutes' => 60 ),
					array( 'delay_minutes' => 120 ),
					array( 'delay_minutes' => 180 ),
				),
			),
			'cartbay_settings'          => array( 'log_enabled' => false ),
		);

		Functions\when( 'get_option' )->alias( fn ( $name, $fallback = false ) => $this->options[ $name ] ?? $fallback );
		Functions\when( 'absint' )->alias( static fn ( $v ) => abs( (int) $v ) );
		Functions\when( '__' )->returnArg();
		Functions\when( '_n' )->returnArg();
		AdminSettingsStub::$messages = array();
		Functions\when( 'sanitize_email' )->returnArg();
		Functions\when( 'sanitize_key' )->returnArg();
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'do_action' )->justReturn();
		Functions\when( 'delete_transient' )->justReturn( true );
		Functions\when( 'get_page_by_path' )->justReturn( null );
		Functions\when( 'wc_get_orders' )->justReturn( array() );
		Functions\when( 'wp_generate_password' )->justReturn( 'token' );
		Functions\when( 'add_query_arg' )->justReturn( 'https://store.test/' );
		Functions\when( 'home_url' )->justReturn( 'https://store.test/' );
		Functions\when( 'as_has_scheduled_action' )->justReturn( false );
	}

	/**
	 * Clean up WordPress function doubles.
	 *
	 * @since 1.1.6
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		$_POST = array();
		Mockery::close();
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * Switch one reminder off in the stored WooCommerce settings.
	 *
	 * @param int $number 1-based reminder number.
	 *
	 * @return void
	 */
	private function switch_off( int $number ): void {
		$this->options[ 'woocommerce_cartbay_recovery_' . $number . '_settings' ] = array( 'enabled' => 'no' );
	}

	/**
	 * Build an abandoned session.
	 *
	 * @param array<string, mixed> $meta Meta values.
	 *
	 * @return \Mockery\MockInterface
	 */
	private function session( array $meta = array() ) {
		$created = Mockery::mock( 'WC_DateTime' );
		$created->shouldReceive( 'getTimestamp' )->andReturn( 1700000000 );

		$session = Mockery::mock( 'WC_Order' );
		$session->shouldReceive( 'get_id' )->andReturn( 42 );
		$session->shouldReceive( 'get_status' )->andReturn( 'cartbay-abandoned' );
		$session->shouldReceive( 'get_billing_email' )->andReturn( 'buyer@example.com' );
		$session->shouldReceive( 'get_date_created' )->andReturn( $created );
		$session->shouldReceive( 'get_meta' )->andReturnUsing( static fn ( $key ) => $meta[ $key ] ?? '' );
		$session->shouldReceive( 'add_meta_data' )->byDefault();
		$session->shouldReceive( 'update_meta_data' )->byDefault();
		$session->shouldReceive( 'save' )->byDefault();

		return $session;
	}

	/**
	 * Register the emails WooCommerce's mailer returns.
	 *
	 * @param array<string, object> $emails Emails keyed by class.
	 *
	 * @return void
	 */
	private function mailer_with( array $emails ): void {
		$mailer = Mockery::mock();
		$mailer->shouldReceive( 'get_emails' )->andReturn( $emails );
		$woocommerce = Mockery::mock();
		$woocommerce->shouldReceive( 'mailer' )->andReturn( $mailer );
		Functions\when( 'WC' )->justReturn( $woocommerce );
	}

	/**
	 * Run send_step() and expect it to skip for the given reason.
	 *
	 * @param \Mockery\MockInterface $session Session.
	 * @param int                    $step    Step index.
	 * @param string                 $reason  Expected reason.
	 *
	 * @return void
	 */
	private function assert_skipped( $session, int $step, string $reason ): void {
		// With a coupon on this step, only the guard keeps the coupon filter from running.
		$this->options['cartbay_campaign_settings']['steps'][ $step ]['coupon_enabled'] = true;
		Functions\when( 'wc_get_order' )->justReturn( $session );
		Functions\expect( 'wp_generate_password' )->never();
		Filters\expectApplied( 'cartbay_email_coupon' )->never();
		$session->shouldNotReceive( 'add_meta_data' );
		$session->shouldNotReceive( 'update_meta_data' );

		$notifications = Mockery::mock( NotificationService::class );
		$notifications->shouldReceive( 'cancel_for_step' )->once()->with( 42, $step, $reason );
		$notifications->shouldNotReceive( 'cancel_pending_for_session' );
		$notifications->shouldNotReceive( 'queue' );
		$sessions = Mockery::mock( SessionRepository::class );
		$sessions->shouldReceive( 'add_event' )
			->once()
			->with(
				42,
				'email_skipped',
				array(
					'step'   => $step,
					'reason' => $reason,
				)
			);

		( new EmailSequenceService( $sessions, $notifications ) )->send_step( 42, $step );

		$this->addToAssertionCount( 1 );
	}

	/**
	 * Run send_step() and expect a send that records the step.
	 *
	 * @param \Mockery\MockInterface $session  Session.
	 * @param int                    $step     Step index.
	 * @param array<int, int>        $expected Sent steps to be stored.
	 *
	 * @return void
	 */
	private function assert_sent( $session, int $step, array $expected ): void {
		Functions\when( 'wc_get_order' )->justReturn( $session );
		$session->shouldReceive( 'update_meta_data' )->with( '_cartbay_sent_steps', $expected )->once();
		$session->shouldReceive( 'update_meta_data' )->with( Mockery::pattern( '/token/' ), Mockery::any() );

		$notifications = Mockery::mock( NotificationService::class );
		$notifications->shouldReceive( 'get_notification_for_step' )->andReturn( array( 'id' => 'n1' ) );
		$notifications->shouldReceive( 'mark_attempted' )->once();
		$notifications->shouldReceive( 'mark_sent' )->once();
		$sessions = Mockery::mock( SessionRepository::class );
		$sessions->shouldReceive( 'add_event' );

		( new EmailSequenceService( $sessions, $notifications ) )->send_step( 42, $step );

		$this->addToAssertionCount( 1 );
	}

	/**
	 * Build a mailer email double.
	 *
	 * @param bool $enabled Whether it is enabled.
	 * @param int  $sends   Expected send count.
	 *
	 * @return \Mockery\MockInterface
	 */
	private function email( bool $enabled, int $sends ) {
		$email = Mockery::mock();
		$email->shouldReceive( 'is_enabled' )->andReturn( $enabled );
		$email->shouldReceive( 'trigger' )->times( $sends )->andReturn( true );

		return $email;
	}

	/**
	 * A reminder switched off at send time sends nothing and cancels only itself.
	 *
	 * @return void
	 */
	public function test_disabled_reminder_is_skipped_at_send_time(): void {
		$this->mailer_with( array( 'CartBay_Email_Recovery_2' => $this->email( false, 0 ) ) );

		$this->assert_skipped( $this->session(), 1, 'email_disabled' );
	}

	/**
	 * With reminders 2 and 3 off, reminder 1 still sends and is stored as step 0.
	 *
	 * @return void
	 */
	public function test_first_reminder_sends_when_others_are_off(): void {
		$this->switch_off( 2 );
		$this->switch_off( 3 );
		$this->mailer_with( array( 'CartBay_Email_Recovery_1' => $this->email( true, 1 ) ) );

		$this->assert_sent( $this->session(), 0, array( 0 ) );
	}

	/**
	 * With reminder 1 off, later ones send and step 0 is not recorded as sent.
	 *
	 * @return void
	 */
	public function test_later_reminder_does_not_record_the_first_as_sent(): void {
		$this->switch_off( 1 );
		$this->mailer_with( array( 'CartBay_Email_Recovery_2' => $this->email( true, 1 ) ) );

		$this->assert_sent( $this->session(), 1, array( 1 ) );
	}

	/**
	 * With reminder 1 off, reminder 3 sends too.
	 *
	 * @return void
	 */
	public function test_third_reminder_sends_when_first_is_off(): void {
		$this->switch_off( 1 );
		$this->mailer_with( array( 'CartBay_Email_Recovery_3' => $this->email( true, 1 ) ) );

		$this->assert_sent( $this->session(), 2, array( 2 ) );
	}

	/**
	 * The test flow still sends to an address that used a test unsubscribe link.
	 *
	 * @return void
	 */
	public function test_test_flow_sends_to_a_suppressed_address(): void {
		Functions\when( 'get_page_by_path' )->justReturn( (object) array( 'ID' => 7 ) );
		$this->mailer_with( array( 'CartBay_Email_Recovery_1' => $this->email( true, 1 ) ) );

		$this->assert_sent( $this->session( array( '_cartbay_source' => 'test' ) ), 0, array( 0 ) );
	}

	/**
	 * A real session stays blocked for a suppressed address.
	 *
	 * @return void
	 */
	public function test_suppressed_shopper_gets_nothing(): void {
		Functions\when( 'get_page_by_path' )->justReturn( (object) array( 'ID' => 7 ) );
		Functions\when( 'wc_get_order' )->justReturn( $this->session() );
		Functions\expect( 'WC' )->never();

		$notifications = Mockery::mock( NotificationService::class );
		$notifications->shouldReceive( 'cancel_pending_for_session' )->once()->with( 42, 'suppressed' );
		$sessions = Mockery::mock( SessionRepository::class );
		$sessions->shouldReceive( 'add_event' )->once();

		( new EmailSequenceService( $sessions, $notifications ) )->send_step( 42, 0 );

		$this->addToAssertionCount( 1 );
	}

	/**
	 * Only a real session's unsubscribe link blocks the address.
	 *
	 * @return void
	 */
	public function test_only_a_real_unsubscribe_blocks_the_address(): void {
		$blocked = array();
		Functions\when( 'wp_insert_post' )->alias(
			static function ( $post ) use ( &$blocked ) {
				$blocked[] = $post['post_type'];
				return 1;
			}
		);

		$reflection = new ReflectionClass( Plugin::class );
		$method     = $reflection->getMethod( 'suppress_session_email' );
		$method->setAccessible( true );
		$plugin = $reflection->newInstanceWithoutConstructor();

		$method->invoke( $plugin, $this->session( array( '_cartbay_source' => 'test' ) ) );
		$this->assertSame( array(), $blocked );

		$method->invoke( $plugin, $this->session() );
		$this->assertSame( array( 'cartbay_suppressed' ), $blocked );
	}

	/**
	 * Cancelling one step changes only that step's pending entry.
	 *
	 * @return void
	 */
	public function test_cancel_for_step_changes_only_that_pending_entry(): void {
		$stored = array(
			array(
				'id'         => 'a',
				'step_index' => 0,
				'status'     => 'queued',
			),
			array(
				'id'         => 'b',
				'step_index' => 1,
				'status'     => 'sent',
			),
			array(
				'id'         => 'c',
				'step_index' => 1,
				'status'     => 'queued',
			),
			array(
				'id'         => 'd',
				'step_index' => 2,
				'status'     => 'queued',
			),
			array(
				'id'     => 'e',
				'status' => 'queued',
			),
		);

		$session = Mockery::mock( 'WC_Order' );
		$session->shouldReceive( 'get_meta' )->andReturnUsing(
			static function () use ( &$stored ) {
				return $stored;
			}
		);
		$session->shouldReceive( 'update_meta_data' )->once()->andReturnUsing(
			static function ( $key, $value ) use ( &$stored ) {
				$stored = $value;
			}
		);
		$session->shouldReceive( 'save' )->once();
		$sessions = Mockery::mock( SessionRepository::class );
		$sessions->shouldReceive( 'get' )->with( 42 )->andReturn( $session );

		$notifications = new NotificationService( $sessions );
		$notifications->cancel_for_step( 42, 1, 'email_disabled' );
		// Nothing is pending for step 1 any more, so this saves nothing.
		$notifications->cancel_for_step( 42, 1, 'email_disabled' );

		$this->assertSame(
			array( 'queued', 'sent', 'canceled', 'queued', 'queued' ),
			array_column( $stored, 'status' )
		);
		$this->assertSame( 'email_disabled', $stored[2]['cancel_reason'] );
	}

	/**
	 * Switching the sequence off stops queued emails.
	 *
	 * @return void
	 */
	public function test_sequence_off_skips_a_scheduled_email(): void {
		$this->options['cartbay_campaign_settings']['enabled'] = false;

		$this->assert_skipped( $this->session(), 0, 'sequence_disabled' );
	}

	/**
	 * The test flow still sends while the sequence is off.
	 *
	 * @return void
	 */
	public function test_sequence_off_does_not_stop_a_test_session(): void {
		$this->options['cartbay_campaign_settings']['enabled'] = false;
		$this->mailer_with( array( 'CartBay_Email_Recovery_1' => $this->email( true, 1 ) ) );

		$this->assert_sent( $this->session( array( '_cartbay_source' => 'test' ) ), 0, array( 0 ) );
	}

	/**
	 * The WooCommerce enabled filter receives the session order.
	 *
	 * @return void
	 */
	public function test_enabled_filter_receives_the_session(): void {
		$session = $this->session();
		$email   = Mockery::mock( AbstractCartBayRecoveryEmail::class )->makePartial();

		$email->id      = 'cartbay_recovery_2';
		$email->enabled = 'yes';
		$email->object  = null;

		Filters\expectApplied( 'woocommerce_email_enabled_cartbay_recovery_2' )
			->once()
			->with( true, $session, $email )
			->andReturn( false );

		$this->assertFalse( $email->is_enabled_for( $session ) );
		$this->assertNull( $email->object );
	}

	/**
	 * Only a stored 'no' counts as off.
	 *
	 * @return void
	 */
	public function test_missing_option_counts_as_on(): void {
		$this->switch_off( 2 );

		$this->assertTrue( SequenceSettings::is_reminder_enabled( 0 ) );
		$this->assertFalse( SequenceSettings::is_reminder_enabled( 1 ) );
		$this->assertTrue( SequenceSettings::is_reminder_enabled( 2 ) );
	}

	/**
	 * Scheduling leaves out the reminders that are off.
	 *
	 * @return void
	 */
	public function test_scheduler_skips_disabled_reminders(): void {
		$this->switch_off( 2 );
		$this->switch_off( 3 );

		$scheduled = array();
		Functions\when( 'as_schedule_single_action' )->alias(
			static function ( $time, $hook, $args ) use ( &$scheduled ) {
				$scheduled[] = $args;
			}
		);
		$notifications = Mockery::mock( NotificationService::class );
		$notifications->shouldReceive( 'queue' )->once()->with( 42, 0, Mockery::any(), Mockery::any() );

		$scheduler = new AbandonmentScheduler( Mockery::mock( SessionRepository::class )->shouldIgnoreMissing(), $notifications );
		$method    = new \ReflectionMethod( AbandonmentScheduler::class, 'schedule_sequence' );
		$method->setAccessible( true );
		$method->invoke( $scheduler, 42, $this->options['cartbay_campaign_settings']['steps'] );

		$this->assertSame( array( array( 42, 0 ) ), $scheduled );
	}

	/**
	 * Saving writes each posted switch to its WooCommerce email.
	 *
	 * @return void
	 */
	public function test_saving_writes_posted_switches_only(): void {
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'map_deep' )->returnArg();
		Functions\when( 'update_option' )->justReturn( true );

		$off = Mockery::mock( 'WC_Email' );
		$off->shouldReceive( 'update_option' )->once()->with( 'enabled', 'no' );
		$on = Mockery::mock( 'WC_Email' );
		$on->shouldReceive( 'update_option' )->once()->with( 'enabled', 'yes' );
		$absent = Mockery::mock( 'WC_Email' );
		$absent->shouldNotReceive( 'update_option' );

		$this->mailer_with(
			array(
				'CartBay_Email_Recovery_1' => $on,
				'CartBay_Email_Recovery_2' => $off,
				'CartBay_Email_Recovery_3' => $absent,
			)
		);
		$_POST['cartbay_campaign_settings'] = array(
			'steps' => array(
				array( 'send_email' => '1' ),
				array( 'send_email' => '0' ),
				array( 'delay_value' => '2' ),
			),
		);

		( new \ReflectionClass( RecoverySequenceSection::class ) )->newInstanceWithoutConstructor()->save();

		$this->assertSame( 'no', $off->enabled );
		$this->assertSame( 'yes', $on->enabled );
	}

	/**
	 * Saving keeps the stored template IDs, which the form does not post.
	 *
	 * @return void
	 */
	public function test_saving_keeps_template_ids(): void {
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'map_deep' )->returnArg();
		$saved = array();
		Functions\when( 'update_option' )->alias(
			static function ( $name, $value ) use ( &$saved ) {
				$saved[ $name ] = $value;
				return true;
			}
		);
		$this->mailer_with( array() );
		$this->options['cartbay_campaign_settings'] = array(
			'steps' => array( array( 'template_id' => 11 ), array( 'template_id' => 12 ) ),
		);
		$_POST['cartbay_campaign_settings']         = array(
			'steps' => array(
				array( 'delay_value' => '45' ),
				array( 'delay_value' => '1' ),
				array( 'delay_value' => '3' ),
			),
		);

		( new \ReflectionClass( RecoverySequenceSection::class ) )->newInstanceWithoutConstructor()->save();

		$this->assertSame( array( 11, 12, 0 ), array_column( $saved['cartbay_campaign_settings']['steps'], 'template_id' ) );
		// The 1 minute posted for email 2 was raised, and the screen says so.
		$this->assertCount( 1, AdminSettingsStub::$messages );
	}

	/**
	 * The test flow refuses when reminder 1 is off, before creating an order.
	 *
	 * @return void
	 */
	public function test_test_flow_refuses_when_first_reminder_is_off(): void {
		$this->switch_off( 1 );
		Functions\when( 'wp_get_current_user' )->justReturn( (object) array( 'user_email' => 'owner@example.test' ) );
		Functions\expect( 'wc_create_order' )->never();

		$result = ( new TestRoute( Mockery::mock( NotificationService::class ) ) )->handle( Mockery::mock( 'WP_REST_Request' ) );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'cartbay_reminder_disabled', $result->get_error_code() );
		$this->assertSame( array( 'status' => 400 ), $result->get_error_data() );
	}
}
