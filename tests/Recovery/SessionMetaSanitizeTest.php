<?php
/**
 * Saving a session must not damage variation attributes.
 */

namespace WPAnchorBay\CartBay\Tests\Recovery;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use WPAnchorBay\CartBay\Data\SessionRepository;

class SessionMetaSanitizeTest extends TestCase {
	use MockeryPHPUnitIntegration;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\when( 'sanitize_key' )->alias( static fn( $key ) => preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) ) );
		Functions\when( 'sanitize_text_field' )->alias( static fn( $value ) => preg_replace( '/%[a-f0-9]{2}/i', '', (string) $value ) );
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	public function test_percent_encoded_variation_attributes_survive_saving(): void {
		$variation = array( 'attribute_%d1%86' => '%d0%bc' );
		$method    = new ReflectionMethod( SessionRepository::class, 'sanitize_meta_array' );
		$method->setAccessible( true );

		$saved = $method->invoke( new SessionRepository(), array( 'cart_snapshot' => array( 'items' => array( array( 'variation' => $variation ) ) ) ) );

		$this->assertSame( $variation, $saved['cart_snapshot']['items'][0]['variation'] );
	}
}
