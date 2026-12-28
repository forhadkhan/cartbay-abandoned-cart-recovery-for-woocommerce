<?php
/**
 * Tests for consent withdrawal and the limit on carts per email address.
 *
 * @package WPAnchorBay\CartBay\Tests\Api\Routes
 */

namespace WPAnchorBay\CartBay\Tests\Api\Routes;

use Brain\Monkey;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use Mockery;
use PHPUnit\Framework\TestCase;
use WPAnchorBay\CartBay\Api\Routes\CaptureRoute;
use WPAnchorBay\CartBay\Data\SessionRepository;
use WPAnchorBay\CartBay\Recovery\CaptureService;

if ( ! defined( 'MINUTE_IN_SECONDS' ) ) {
	define( 'MINUTE_IN_SECONDS', 60 );
}
if ( ! defined( 'DAY_IN_SECONDS' ) ) {
	define( 'DAY_IN_SECONDS', 86400 );
}
if ( ! defined( 'OBJECT' ) ) {
	define( 'OBJECT', 'OBJECT' );
}

/**
 * Capture route tests.
 *
 * @since 1.1.7
 */
class CaptureRouteTest extends TestCase {

	/**
	 * Sessions the order query returns.
	 *
	 * @var array<int, \Mockery\MockInterface>
	 */
	private array $open = array();

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		$this->open = array();
		Functions\when( 'get_option' )->alias(
			static fn( $name, $fallback = false ) => 'cartbay_settings' === $name ? array(
				'log_enabled'     => false,
				'capture_enabled' => true,
			) : $fallback
		);
		Functions\when( 'absint' )->alias( static fn( $v ) => abs( (int) $v ) );
		Functions\when( '__' )->returnArg();
		Functions\when( 'sanitize_email' )->returnArg();
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'sanitize_textarea_field' )->returnArg();
		Functions\when( 'sanitize_key' )->returnArg();
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'esc_url_raw' )->returnArg();
		Functions\when( 'is_email' )->justReturn( true );
		Functions\when( 'is_wp_error' )->alias( static fn( $v ) => $v instanceof \WP_Error );
		Functions\when( 'get_transient' )->justReturn( false );
		Functions\when( 'set_transient' )->justReturn( true );
		Functions\when( 'delete_transient' )->justReturn( true );
		Functions\when( 'get_page_by_path' )->justReturn( null );
		Functions\when( 'as_unschedule_all_actions' )->justReturn();
		Functions\when( 'wp_json_encode' )->alias( 'json_encode' );
		Functions\when( 'get_woocommerce_currency' )->justReturn( 'EUR' );
		Functions\when( 'wp_verify_nonce' )->alias( static fn( $nonce ) => 'good' === $nonce );
		Functions\when( 'wc_get_orders' )->alias( fn( $args ) => array_slice( $this->open, ( $args['paged'] - 1 ) * $args['limit'], $args['limit'] ) );
	}

	protected function tearDown(): void {
		Mockery::close();
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * Send a request to the route.
	 *
	 * @param array<string, mixed> $params Request parameters.
	 * @param string               $nonce  Nonce header.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	private function request( array $params, string $nonce = '' ) {
		$request = Mockery::mock( 'WP_REST_Request' );
		$request->shouldReceive( 'get_header' )->andReturn( $nonce );
		$request->shouldReceive( 'get_param' )->andReturnUsing( static fn( $key ) => $params[ $key ] ?? null );

		return ( new CaptureRoute( new CaptureService( new SessionRepository() ) ) )->handle( $request );
	}

	/**
	 * Build a stored session.
	 *
	 * @param array<string, mixed> $meta  Meta values.
	 * @param string               $email Billing email.
	 * @param string               $via   How the session was created.
	 *
	 * @return \Mockery\MockInterface
	 */
	private function session( array $meta = array(), string $email = 'buyer@example.com', string $via = 'cartbay' ) {
		$meta   += array( '_cartbay_consent_at' => time() - 60 );
		$session = Mockery::mock( 'WC_Order' );
		$session->shouldReceive( 'get_id' )->andReturn( 42 );
		$session->shouldReceive( 'get_status' )->andReturn( 'cartbay-captured' );
		$session->shouldReceive( 'get_billing_email' )->andReturn( $email );
		$session->shouldReceive( 'get_created_via' )->andReturn( $via );
		$session->shouldReceive( 'get_meta' )->andReturnUsing( static fn( $key ) => $meta[ $key ] ?? '' );

		return $session;
	}

	/**
	 * Give the request a WooCommerce cart with one product.
	 *
	 * @return void
	 */
	private function with_cart(): void {
		$product = Mockery::mock( 'WC_Product' );
		$product->shouldReceive( 'get_id' )->andReturn( 7 );
		$product->shouldReceive( 'is_visible' )->andReturn( false );
		$product->shouldReceive( 'get_image_id' )->andReturn( 0 );
		$product->shouldReceive( 'get_name', 'get_sku' )->andReturn( 'Perfume' );
		$cart = Mockery::mock();
		$cart->shouldReceive( 'get_cart' )->andReturn(
			array(
				'line' => array(
					'data'       => $product,
					'product_id' => 7,
				),
			)
		);
		$cart->shouldReceive( 'get_applied_coupons' )->andReturn( array() );
		$cart->shouldReceive( 'get_subtotal', 'get_discount_total', 'get_total_tax', 'get_shipping_total', 'get_total', 'get_cart_contents_count' )->andReturn( 1 );
		$cart->shouldReceive( 'get_cart_hash' )->andReturn( 'hash' );
		Functions\when( 'WC' )->justReturn(
			(object) array(
				'session' => new \stdClass(),
				'cart'    => $cart,
			)
		);
	}

	/**
	 * Capture a cart for one address.
	 *
	 * @param array<string, mixed> $params Extra request parameters.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	private function capture( array $params = array() ) {
		$this->with_cart();

		return $this->request(
			$params + array(
				'consent' => true,
				'email'   => 'Buyer@example.com',
				'source'  => 'classic',
			),
			'good'
		);
	}

	public function test_withdrawal_works_with_an_expired_nonce(): void {
		$session = $this->session( array( '_cartbay_capture_token_hash' => hash( 'sha256', 'secret' ) ) );
		$session->shouldReceive( 'delete' )->once()->with( true );
		Functions\when( 'wc_get_order' )->justReturn( $session );

		$response = $this->request(
			array(
				'consent'       => false,
				'session_id'    => 42,
				'capture_token' => 'secret',
			),
			'expired'
		);

		$this->assertSame(
			array(
				'success' => true,
				'deleted' => true,
			),
			$response->get_data()
		);
	}

	public function test_withdrawal_with_a_wrong_token_deletes_nothing(): void {
		$session = $this->session( array( '_cartbay_capture_token_hash' => hash( 'sha256', 'secret' ) ) );
		$session->shouldNotReceive( 'delete' );
		Functions\when( 'wc_get_order' )->justReturn( $session );

		$wrong = array(
			'consent'       => false,
			'session_id'    => 42,
			'capture_token' => 'guess',
		);
		$this->assertFalse( $this->request( $wrong )->get_data()['deleted'] );

		$wrong['capture_token'] = '';
		$this->assertInstanceOf( \WP_Error::class, $this->request( $wrong ) );
	}

	public function test_saving_a_cart_still_needs_a_valid_nonce(): void {
		$result = $this->request(
			array(
				'consent' => true,
				'email'   => 'buyer@example.com',
			),
			'expired'
		);

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'cartbay_invalid_origin', $result->get_error_code() );
	}

	public function test_a_fourth_open_cart_is_refused_like_any_rate_limit(): void {
		$this->open = array( $this->session(), $this->session(), $this->session() );
		Functions\expect( 'wc_create_order' )->never();
		$refused = $this->capture();

		// The per-address refusal must look the same as the per-visitor one.
		Functions\when( 'get_transient' )->justReturn(
			array(
				'count' => 10,
				'reset' => time() + 60,
			)
		);
		$limited = $this->capture();

		$this->assertSame( 429, $refused->get_status() );
		$this->assertSame( $limited->get_status(), $refused->get_status() );
		$this->assertSame( $limited->get_data(), $refused->get_data() );
		$this->assertSame( $limited->get_headers(), $refused->get_headers() );
	}

	public function test_moving_a_cart_to_a_full_address_is_refused(): void {
		$this->open = array( $this->session(), $this->session(), $this->session() );
		$own        = $this->session( array( '_cartbay_capture_token_hash' => hash( 'sha256', 'secret' ) ), 'other@example.com' );
		$own->shouldNotReceive( 'set_billing_email' );
		Functions\when( 'wc_get_order' )->justReturn( $own );

		$result = $this->capture(
			array(
				'session_id'    => 42,
				'capture_token' => 'secret',
			)
		);

		$this->assertSame( 429, $result->get_status() );
	}

	/**
	 * A link without the sealed address blocks the session's address, so it must
	 * not outlive a change of that address.
	 */
	public function test_moving_a_cart_to_another_address_ends_its_old_unsubscribe_tokens(): void {
		$calls = array();
		$own   = $this->session( array( '_cartbay_capture_token_hash' => hash( 'sha256', 'secret' ) ), 'other@example.com' );
		$own->shouldReceive( 'delete_meta_data' )->andReturnUsing(
			static function ( $key ) use ( &$calls ) {
				$calls[] = $key;
			}
		);
		$own->shouldReceive( 'save' )->andReturnUsing(
			static function () use ( &$calls ) {
				$calls[] = 'save';
			}
		);
		$own->shouldReceive( 'set_billing_email', 'update_meta_data', 'calculate_totals' );
		$own->shouldReceive( 'get_items' )->andReturn( array() );
		Functions\when( 'wc_get_order' )->justReturn( $own );
		Functions\when( 'wc_get_product' )->justReturn( false );

		$result = $this->capture(
			array(
				'session_id'    => 42,
				'capture_token' => 'secret',
			)
		);

		$this->assertSame( 201, $result->get_status() );
		$this->assertSame( array( '_cartbay_unsub_token_hash', 'save' ), array_slice( $calls, 0, 2 ) );
	}

	public function test_updating_the_shoppers_own_cart_is_never_refused(): void {
		$this->open = array( $this->session(), $this->session(), $this->session() );
		$own        = $this->session( array( '_cartbay_capture_token_hash' => hash( 'sha256', 'secret' ) ) );
		$own->shouldReceive( 'set_billing_email', 'update_meta_data', 'save', 'calculate_totals' );
		// Only the letter case of the address differs, so sent links stay valid.
		$own->shouldNotReceive( 'delete_meta_data' );
		$own->shouldReceive( 'get_items' )->andReturn( array() );
		Functions\when( 'wc_get_order' )->justReturn( $own );
		Functions\when( 'wc_get_product' )->justReturn( false );

		$result = $this->capture(
			array(
				'session_id'    => 42,
				'capture_token' => 'secret',
			)
		);

		$this->assertSame( 201, $result->get_status() );
		$this->assertSame( 42, $result->get_data()['session_id'] );
	}

	public function test_only_recent_real_unordered_carts_count(): void {
		$this->open = array(
			$this->session( array(), 'buyer@example.com', 'cartbay-test' ),
			$this->session( array( '_cartbay_ordered_order_id' => 900 ) ),
			$this->session( array( '_cartbay_consent_at' => time() - 2 * DAY_IN_SECONDS ) ),
			$this->session(),
		);

		$this->assertSame( 1, ( new SessionRepository() )->count_open_by_email( 'buyer@example.com', time() - DAY_IN_SECONDS, 30, 3 ) );
	}

	public function test_the_limit_can_be_changed_and_removed(): void {
		$this->open = array( $this->session() );
		Functions\when( 'wc_create_order' )->alias( static fn() => throw new \Exception( 'reached' ) );

		Filters\expectApplied( 'cartbay_max_open_carts_per_email' )->twice()->with( 3 )->andReturn( 1, 0 );

		$this->assertSame( 429, $this->capture()->get_status() );
		$this->assertSame( 'cartbay_session_create_failed', $this->capture()->get_error_code() );
	}
}
