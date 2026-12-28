<?php
/**
 * Tests for rebuilding a saved cart.
 *
 * @package WPAnchorBay\CartBay\Tests\Recovery
 */

namespace WPAnchorBay\CartBay\Tests\Recovery;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Mockery;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use WPAnchorBay\CartBay\Api\Routes\TestRoute;
use WPAnchorBay\CartBay\Data\SessionRepository;
use WPAnchorBay\CartBay\Recovery\CaptureService;
use WPAnchorBay\CartBay\Recovery\NotificationService;
use WPAnchorBay\CartBay\Recovery\RestoreService;

/**
 * Cart restore tests.
 *
 * @since 1.1.6
 */
class RestoreCartTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();

		$product = Mockery::mock( 'WC_Product' );
		$product->shouldReceive( 'get_name' )->andReturn( 'Perfume' );
		$product->shouldReceive( 'is_purchasable' )->andReturn( true );
		$product->shouldReceive( 'is_in_stock' )->andReturn( true );
		$product->shouldReceive( 'managing_stock' )->andReturn( false );
		$product->shouldReceive( 'get_price' )->andReturn( '20' );

		Functions\when( 'wc_get_product' )->justReturn( $product );
		Functions\when( 'absint' )->alias( fn( $value ) => abs( (int) $value ) );
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'sanitize_key' )->returnArg();
		Functions\when( 'wp_strip_all_tags' )->returnArg();
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		Mockery::close();
		parent::tearDown();
	}

	/**
	 * Restore one saved line of the given quantity.
	 *
	 * @param object $cart     Cart double.
	 * @param int    $quantity Saved quantity.
	 *
	 * @return array<string, mixed>
	 */
	private function restore( object $cart, int $quantity ): array {
		Functions\when( 'WC' )->justReturn( (object) array( 'cart' => $cart ) );

		$service = new RestoreService(
			Mockery::mock( SessionRepository::class ),
			Mockery::mock( NotificationService::class )
		);
		$method  = new ReflectionMethod( $service, 'restore_item' );
		$method->setAccessible( true );

		return $method->invoke(
			$service,
			array(
				'product_id'     => 13,
				'quantity'       => $quantity,
				'cart_item_data' => array(
					'key'       => 'abc',
					'data_hash' => 'def',
				),
			)
		);
	}

	private function cart( int $already_there ): object {
		$cart = Mockery::mock();
		$cart->shouldReceive( 'generate_cart_id' )->with( 13, 0, array(), array() )->andReturn( 'line' );
		$cart->shouldReceive( 'find_product_in_cart' )->andReturn( $already_there ? 'line' : '' );
		$cart->shouldReceive( 'get_cart_item' )->andReturn( array( 'quantity' => $already_there ) );

		return $cart;
	}

	public function test_an_empty_cart_gets_the_saved_quantity(): void {
		$cart = $this->cart( 0 );
		$cart->shouldReceive( 'add_to_cart' )->once()->with( 13, 2, 0, array(), array() )->andReturn( 'line' );

		$this->assertSame( 'added', $this->restore( $cart, 2 )['status'] );
	}

	public function test_a_cart_that_survived_is_not_doubled(): void {
		$cart = $this->cart( 2 );
		$cart->shouldNotReceive( 'add_to_cart' );

		$this->assertSame( 'added', $this->restore( $cart, 2 )['status'] );
	}

	public function test_only_the_missing_units_are_added(): void {
		$cart = $this->cart( 1 );
		$cart->shouldNotReceive( 'add_to_cart' );
		$cart->shouldReceive( 'set_quantity' )->once()->with( 'line', 3 );

		$this->assertSame( 'added', $this->restore( $cart, 3 )['status'] );
	}

	/**
	 * A discount plugin adds its own data to a cart line after it was added.
	 * That data is not part of the line's identity, so the line must not be doubled.
	 */
	public function test_data_another_plugin_added_to_a_line_does_not_double_it(): void {
		$cart = Mockery::mock();
		$cart->shouldReceive( 'generate_cart_id' )->andReturnUsing(
			static fn( $id, $variation_id, $variation, $data ) => $data ? 'annotated' : 'plain'
		);
		$cart->shouldReceive( 'get_cart_item' )->with( 'plain' )->andReturn( array( 'quantity' => 1 ) );
		$cart->shouldNotReceive( 'add_to_cart' );

		$result = $this->restore_saved_line( $cart, 'plain', array( 'campaignbay' => array( 'original_price' => '9' ) ) );

		$this->assertSame( 'added', $result['status'] );
	}

	public function test_data_another_plugin_added_to_a_line_is_not_put_back(): void {
		$cart = Mockery::mock();
		$cart->shouldReceive( 'generate_cart_id' )->andReturnUsing(
			static fn( $id, $variation_id, $variation, $data ) => $data ? 'annotated' : 'plain'
		);
		$cart->shouldReceive( 'get_cart_item' )->andReturn( array() );
		$cart->shouldReceive( 'find_product_in_cart' )->andReturn( '' );
		$cart->shouldReceive( 'add_to_cart' )->once()->with( 13, 1, 0, array(), array() )->andReturn( 'plain' );

		$this->restore_saved_line( $cart, 'plain', array( 'campaignbay' => array( 'original_price' => '9' ) ) );
		$this->addToAssertionCount( 1 );
	}

	public function test_a_line_with_its_own_data_keeps_it_and_is_not_doubled(): void {
		$data = array( 'engraving' => 'Ana' );
		$cart = Mockery::mock();
		$cart->shouldReceive( 'generate_cart_id' )->andReturnUsing(
			static fn( $id, $variation_id, $variation, $data ) => $data ? 'engraved' : 'plain'
		);
		$cart->shouldReceive( 'get_cart_item' )->with( 'engraved' )->andReturn( array() );
		$cart->shouldReceive( 'find_product_in_cart' )->andReturn( '' );
		$cart->shouldReceive( 'add_to_cart' )->once()->with( 13, 1, 0, array(), $data )->andReturn( 'engraved' );

		$this->restore_saved_line( $cart, 'engraved', $data );
		$this->addToAssertionCount( 1 );
	}

	/**
	 * Restore one saved line that remembers its cart line ID.
	 *
	 * @param object               $cart     Cart double.
	 * @param string               $line_id  Saved cart line ID.
	 * @param array<string, mixed> $data     Saved cart item data.
	 * @param int                  $quantity Saved quantity.
	 *
	 * @return array<string, mixed>
	 */
	private function restore_saved_line( object $cart, string $line_id, array $data, int $quantity = 1 ): array {
		Functions\when( 'WC' )->justReturn( (object) array( 'cart' => $cart ) );

		$service = new RestoreService(
			Mockery::mock( SessionRepository::class ),
			Mockery::mock( NotificationService::class )
		);
		$method  = new ReflectionMethod( $service, 'restore_item' );
		$method->setAccessible( true );

		return $method->invoke(
			$service,
			array(
				'cart_item_key'  => $line_id,
				'product_id'     => 13,
				'quantity'       => $quantity,
				'cart_item_data' => $data,
			)
		);
	}

	public function test_two_saved_lines_sharing_a_cart_line_keep_every_unit(): void {
		$in_cart = 0;
		$cart    = Mockery::mock();
		$cart->shouldReceive( 'generate_cart_id' )->andReturn( 'line' );
		$cart->shouldReceive( 'find_product_in_cart' )->andReturnUsing(
			static function () use ( &$in_cart ) {
				return $in_cart ? 'line' : '';
			}
		);
		$cart->shouldReceive( 'get_cart_item' )->andReturnUsing(
			static function () use ( &$in_cart ) {
				return array( 'quantity' => $in_cart );
			}
		);
		$cart->shouldReceive( 'add_to_cart' )->once()->andReturnUsing(
			static function ( $product_id, $quantity ) use ( &$in_cart ) {
				$in_cart += $quantity;
				return 'line';
			}
		);
		$cart->shouldReceive( 'set_quantity' )->once()->andReturnUsing(
			static function ( $line_id, $quantity ) use ( &$in_cart ) {
				$in_cart = $quantity;
			}
		);
		Functions\when( 'WC' )->justReturn( (object) array( 'cart' => $cart ) );

		$service = new RestoreService(
			Mockery::mock( SessionRepository::class ),
			Mockery::mock( NotificationService::class )
		);
		$method  = new ReflectionMethod( $service, 'restore_item' );
		$method->setAccessible( true );

		$item = array(
			'product_id' => 13,
			'quantity'   => 1,
		);
		$method->invoke( $service, $item );
		$method->invoke( $service, $item );

		$this->assertSame( 2, $in_cart );
	}

	public function test_a_topped_up_line_with_extra_data_stays_one_line(): void {
		$cart = Mockery::mock();
		$cart->shouldReceive( 'generate_cart_id' )->andReturn( 'engraved' );
		$cart->shouldReceive( 'get_cart_item' )->with( 'engraved' )->andReturn( array( 'quantity' => 1 ) );
		$cart->shouldNotReceive( 'add_to_cart' );
		$cart->shouldReceive( 'set_quantity' )->once()->with( 'engraved', 3 );

		$this->restore_saved_line( $cart, 'engraved', array( 'engraving' => 'Ana' ), 3 );
		$this->addToAssertionCount( 1 );
	}

	/**
	 * WooCommerce percent-encodes non-Latin names, and both WordPress
	 * sanitizers strip those characters.
	 */
	public function test_non_latin_variation_slugs_survive_sanitizing(): void {
		$strip = static fn( $value ) => preg_replace( '/%[a-f0-9]{2}|[^a-z0-9_ -]/', '', strtolower( $value ) );
		Functions\when( 'sanitize_key' )->alias( $strip );
		Functions\when( 'sanitize_text_field' )->alias( $strip );
		$variation = array( 'attribute_%d1%86%d0%b2' => '%d0%ba%d1%80' );

		$this->assertSame( $variation, CaptureService::sanitize_variation( $variation ) );
	}

	public function test_a_tax_inclusive_price_that_did_not_change_is_not_reported(): void {
		Functions\when( 'wc_get_price_excluding_tax' )->justReturn( 17.24 );
		$service = new RestoreService(
			Mockery::mock( SessionRepository::class ),
			Mockery::mock( NotificationService::class )
		);
		$method  = new ReflectionMethod( $service, 'item_price_changed' );
		$method->setAccessible( true );
		$product = Mockery::mock( 'WC_Product' );

		$this->assertFalse( $method->invoke( $service, array( 'line_subtotal' => 34.48 ), $product, 2 ) );
	}

	/**
	 * The test flow must save prices the way a real capture does.
	 */
	public function test_an_unchanged_test_cart_reports_no_price_change(): void {
		Functions\when( 'wc_get_price_excluding_tax' )->justReturn( 17.24 );
		Functions\when( 'wc_get_price_including_tax' )->justReturn( 20.0 );
		Functions\when( 'get_woocommerce_currency' )->justReturn( 'EUR' );
		$product = Mockery::mock( 'WC_Product' );
		$product->shouldReceive( 'get_id' )->andReturn( 13 );
		$product->shouldReceive( 'get_name' )->andReturn( 'Perfume' );
		$product->shouldReceive( 'get_price' )->andReturn( '20' );

		$route = new TestRoute( Mockery::mock( NotificationService::class ) );
		$build = new ReflectionMethod( $route, 'build_test_snapshot' );
		$build->setAccessible( true );
		$snapshot = $build->invoke( $route, $product );

		$service = new RestoreService(
			Mockery::mock( SessionRepository::class ),
			Mockery::mock( NotificationService::class )
		);
		$changed = new ReflectionMethod( $service, 'item_price_changed' );
		$changed->setAccessible( true );

		$this->assertFalse( $changed->invoke( $service, $snapshot['items'][0], $product, 1 ) );
		$this->assertSame( 20.0, $snapshot['grand_total'] );
	}

	/**
	 * Product with stock of 3, shared by every line.
	 */
	private function stock_of_three(): void {
		$product = Mockery::mock( 'WC_Product' );
		$product->shouldReceive( 'get_name' )->andReturn( 'Perfume' );
		$product->shouldReceive( 'is_purchasable' )->andReturn( true );
		$product->shouldReceive( 'is_in_stock' )->andReturn( true );
		$product->shouldReceive( 'managing_stock' )->andReturn( true );
		$product->shouldReceive( 'backorders_allowed' )->andReturn( false );
		$product->shouldReceive( 'get_stock_quantity' )->andReturn( 3 );
		$product->shouldReceive( 'get_stock_managed_by_id' )->andReturn( 13 );
		Functions\when( 'wc_get_product' )->justReturn( $product );
	}

	public function test_a_top_up_never_exceeds_the_stock_other_lines_left(): void {
		$this->stock_of_three();
		$cart = Mockery::mock();
		$cart->shouldReceive( 'generate_cart_id' )->andReturn( 'engraved' );
		$cart->shouldReceive( 'get_cart_item' )->andReturn( array( 'quantity' => 1 ) );
		$cart->shouldReceive( 'get_cart_item_quantities' )->andReturn( array( 13 => 3 ) );
		$cart->shouldNotReceive( 'add_to_cart' );
		$cart->shouldNotReceive( 'set_quantity' );

		$result = $this->restore_saved_line( $cart, 'engraved', array( 'engraving' => 'Ana' ), 3 );

		$this->assertSame( 'partial', $result['status'] );
	}

	public function test_a_second_line_gets_what_stock_is_left(): void {
		$this->stock_of_three();
		$cart = Mockery::mock();
		$cart->shouldReceive( 'generate_cart_id' )->andReturnUsing(
			static fn( $id, $variation_id, $variation, $data ) => $data ? 'engraved' : 'plain'
		);
		$cart->shouldReceive( 'get_cart_item' )->andReturn( array() );
		$cart->shouldReceive( 'find_product_in_cart' )->andReturn( '' );
		$cart->shouldReceive( 'get_cart_item_quantities' )->andReturn( array( 13 => 2 ) );
		$cart->shouldReceive( 'add_to_cart' )->once()->with( 13, 1, 0, array(), array( 'engraving' => 'Ana' ) )->andReturn( 'engraved' );

		$result = $this->restore_saved_line( $cart, 'engraved', array( 'engraving' => 'Ana' ), 2 );

		$this->assertSame( 'partial', $result['status'] );
	}
}
