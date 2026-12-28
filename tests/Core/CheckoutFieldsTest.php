<?php
/**
 * Tests for the remembered consent tick at checkout.
 *
 * @package WPAnchorBay\CartBay\Tests\Core
 */

namespace WPAnchorBay\CartBay\Tests\Core;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Mockery;
use PHPUnit\Framework\TestCase;
use WPAnchorBay\CartBay\Core\CheckoutFields;

/**
 * Checkout field tests.
 *
 * @since 1.1.6
 */
class CheckoutFieldsTest extends TestCase {

	/**
	 * Meta key WooCommerce stores the consent answer under.
	 *
	 * @since 1.1.6
	 */
	private const META_KEY = '_wc_other/cartbay/marketing-consent';

	/**
	 * Configured default state for the current test.
	 *
	 * @since 1.1.6
	 *
	 * @var string
	 */
	private string $default_state = 'unchecked';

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
		$this->default_state = 'unchecked';
		Functions\when( 'get_option' )->alias(
			fn( $name, $fallback = false ) => 'cartbay_settings' === $name
				? array(
					'capture_enabled'       => 'yes',
					'consent_default_state' => $this->default_state,
				)
				: $fallback
		);
		Functions\when( 'absint' )->alias( static fn( $v ) => abs( (int) $v ) );
		Functions\when( 'is_checkout' )->justReturn( true );
		Functions\when( 'has_block' )->justReturn( true );
		Functions\when( 'is_wc_endpoint_url' )->justReturn( false );
	}

	/**
	 * Clean up WordPress function doubles.
	 *
	 * @since 1.1.6
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		Mockery::close();
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * Point WC() at a customer and no draft order.
	 *
	 * @since 1.1.6
	 *
	 * @param object $customer Customer double.
	 *
	 * @return void
	 */
	private function shopper( object $customer ): void {
		Functions\when( 'WC' )->justReturn(
			(object) array(
				'customer' => $customer,
				'session'  => null,
			)
		);
	}

	/**
	 * A remembered tick is turned off before checkout renders.
	 *
	 * @since 1.1.6
	 *
	 * @return void
	 */
	public function test_remembered_tick_is_turned_off(): void {
		$customer = Mockery::mock();
		$customer->shouldReceive( 'get_meta' )->andReturn( '1' );
		$customer->shouldReceive( 'update_meta_data' )->once()->with( self::META_KEY, '0' );
		$customer->shouldReceive( 'save' )->once();
		$this->shopper( $customer );

		( new CheckoutFields() )->forget_remembered_consent();

		$this->addToAssertionCount( 1 );
	}

	/**
	 * The draft order's own copy of the tick is turned off too.
	 *
	 * @since 1.1.6
	 *
	 * @return void
	 */
	public function test_draft_order_tick_is_turned_off(): void {
		$draft = Mockery::mock( 'WC_Order' );
		$draft->shouldReceive( 'has_status' )->with( 'checkout-draft' )->andReturn( true );
		$draft->shouldReceive( 'get_meta' )->andReturn( '1' );
		$draft->shouldReceive( 'update_meta_data' )->once()->with( self::META_KEY, '0' );
		$draft->shouldReceive( 'save' )->once();

		$session = Mockery::mock();
		$session->shouldReceive( 'get' )->with( 'store_api_draft_order' )->andReturn( 55 );
		Functions\when( 'wc_get_order' )->justReturn( $draft );
		Functions\when( 'WC' )->justReturn(
			(object) array(
				'customer' => null,
				'session'  => $session,
			)
		);

		( new CheckoutFields() )->forget_remembered_consent();

		$this->addToAssertionCount( 1 );
	}

	/**
	 * A remembered untick stays as the shopper left it.
	 *
	 * @since 1.1.6
	 *
	 * @return void
	 */
	public function test_remembered_untick_is_kept(): void {
		$customer = Mockery::mock();
		$customer->shouldReceive( 'get_meta' )->andReturn( '0' );
		$customer->shouldNotReceive( 'update_meta_data' );
		$customer->shouldNotReceive( 'save' );
		$this->shopper( $customer );

		( new CheckoutFields() )->forget_remembered_consent();

		$this->addToAssertionCount( 1 );
	}

	/**
	 * A store that pre-ticks the box keeps the remembered answer.
	 *
	 * @since 1.1.6
	 *
	 * @return void
	 */
	public function test_pre_ticked_store_is_left_alone(): void {
		$this->default_state = 'checked';
		$customer            = Mockery::mock();
		$customer->shouldNotReceive( 'get_meta' );
		$this->shopper( $customer );

		( new CheckoutFields() )->forget_remembered_consent();

		$this->addToAssertionCount( 1 );
	}
}
