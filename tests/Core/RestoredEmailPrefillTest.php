<?php
/**
 * Tests for the billing email pre-fill after a restore link.
 *
 * @package WPAnchorBay\CartBay\Tests\Core
 */

namespace WPAnchorBay\CartBay\Tests\Core;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Mockery;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use WPAnchorBay\CartBay\Core\Plugin;

/**
 * Restored email pre-fill tests.
 *
 * @since 1.2.1
 */
class RestoredEmailPrefillTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\when( 'sanitize_email' )->returnArg();
	}

	protected function tearDown(): void {
		Mockery::close();
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * Ask for a checkout field the way WooCommerce does, with null as the value.
	 *
	 * @param bool   $logged_in      Whether the shopper is logged in.
	 * @param string $customer_email Email WooCommerce already knows.
	 * @param string $input          Field name.
	 *
	 * @return mixed
	 */
	private function prefill( bool $logged_in, string $customer_email, string $input = 'billing_email' ): mixed {
		$session = Mockery::mock();
		$session->shouldReceive( 'get' )->with( 'cartbay_restored_email' )->andReturn( 'link-owner@example.com' );
		$customer = Mockery::mock();
		$customer->shouldReceive( 'get_billing_email' )->andReturn( $customer_email );

		Functions\when( 'is_user_logged_in' )->justReturn( $logged_in );
		Functions\when( 'WC' )->justReturn(
			(object) array(
				'session'  => $session,
				'customer' => $customer,
			)
		);

		$plugin = ( new ReflectionClass( Plugin::class ) )->newInstanceWithoutConstructor();

		return $plugin->prefill_restored_email( null, $input );
	}

	public function test_guest_without_an_email_gets_the_restored_one(): void {
		$this->assertSame( 'link-owner@example.com', $this->prefill( false, '' ) );
	}

	public function test_guest_keeps_their_own_email(): void {
		$this->assertNull( $this->prefill( false, 'shopper@example.com' ) );
	}

	public function test_logged_in_shopper_keeps_their_own_email(): void {
		$this->assertNull( $this->prefill( true, 'shopper@example.com' ) );
		$this->assertNull( $this->prefill( true, '' ) );
	}

	public function test_other_fields_are_left_alone(): void {
		$this->assertNull( $this->prefill( false, '', 'billing_phone' ) );
	}
}
