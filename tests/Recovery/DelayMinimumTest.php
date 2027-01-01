<?php
/**
 * Tests for the reminder delay minimum and the raised-value notice.
 *
 * @package WPAnchorBay\CartBay\Tests\Recovery
 */

namespace WPAnchorBay\CartBay\Tests\Recovery;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use WPAnchorBay\CartBay\Recovery\SequenceSettings;

/**
 * Covers what the delay inputs accept and what the server saves.
 *
 * @since 1.2.0
 */
class DelayMinimumTest extends TestCase {
	/**
	 * Prepare WordPress function doubles.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();

		Functions\when( 'absint' )->alias( static fn ( $v ) => abs( (int) $v ) );
		Functions\when( '__' )->returnArg();
		Functions\when( '_n' )->alias( static fn ( $one, $many, $count ) => 1 === $count ? $one : $many );
		Functions\when( 'sanitize_key' )->returnArg();
		Functions\when( 'get_option' )->justReturn( array() );
	}

	/**
	 * Clean up WordPress function doubles.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * Build a posted campaign.
	 *
	 * @param array<int, array{0: int, 1: string}> $delays Value and unit per step.
	 *
	 * @return array<string, mixed>
	 */
	private function posted( array $delays ): array {
		return array(
			'enabled' => 'yes',
			'steps'   => array_map(
				static fn ( $delay ) => array(
					'delay_value' => (string) $delay[0],
					'delay_unit'  => $delay[1],
				),
				$delays
			),
		);
	}

	/**
	 * Only minutes have an input minimum above 1.
	 *
	 * @return void
	 */
	public function test_input_minimum_follows_the_unit(): void {
		$this->assertSame( 15, SequenceSettings::min_delay_value( 'minutes' ) );
		$this->assertSame( 1, SequenceSettings::min_delay_value( 'hours' ) );
		$this->assertSame( 1, SequenceSettings::min_delay_value( 'days' ) );
	}

	/**
	 * One minute is saved as 15 and reported.
	 *
	 * @return void
	 */
	public function test_one_minute_is_raised_and_reported(): void {
		$posted = $this->posted( array( array( 1, 'minutes' ), array( 1, 'hours' ), array( 1, 'days' ) ) );
		$saved  = SequenceSettings::normalize( $posted );
		$notice = SequenceSettings::raised_delay_notice( $posted, $saved );

		$this->assertSame( array( 15, 60, 1440 ), array_column( $saved['steps'], 'delay_minutes' ) );
		$this->assertStringContainsString( 'Email 1: 15', $notice );
		$this->assertStringNotContainsString( 'Email 2', $notice );
		$this->assertStringNotContainsString( 'Email 3', $notice );
	}

	/**
	 * A gap under 15 minutes is raised to 15.
	 *
	 * @return void
	 */
	public function test_short_gap_is_raised_and_reported(): void {
		$posted = $this->posted( array( array( 15, 'minutes' ), array( 16, 'minutes' ), array( 45, 'minutes' ) ) );
		$saved  = SequenceSettings::normalize( $posted );
		$notice = SequenceSettings::raised_delay_notice( $posted, $saved );

		$this->assertSame( array( 15, 30, 45 ), array_column( $saved['steps'], 'delay_minutes' ) );
		$this->assertStringContainsString( 'Email 2: 30', $notice );
		$this->assertStringNotContainsString( 'Email 3', $notice );
	}

	/**
	 * Accepted values give no notice.
	 *
	 * @return void
	 */
	public function test_accepted_values_are_silent(): void {
		$posted = $this->posted( array( array( 1, 'hours' ), array( 1, 'days' ), array( 3, 'days' ) ) );

		$this->assertSame( '', SequenceSettings::raised_delay_notice( $posted, SequenceSettings::normalize( $posted ) ) );
	}
}
