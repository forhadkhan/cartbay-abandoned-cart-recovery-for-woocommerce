<?php
/**
 * Records the messages WooCommerce's settings screen would show.
 *
 * @package WPAnchorBay\CartBay\Tests\Recovery
 */

namespace WPAnchorBay\CartBay\Tests\Recovery;

/**
 * Stand-in for WC_Admin_Settings.
 *
 * @since 1.2.0
 */
class AdminSettingsStub {
	/**
	 * Messages added.
	 *
	 * @var array<int, string>
	 */
	public static array $messages = array();

	/**
	 * Record one message.
	 *
	 * @param string $text Message.
	 *
	 * @return void
	 */
	public static function add_message( $text ): void {
		self::$messages[] = $text;
	}
}
