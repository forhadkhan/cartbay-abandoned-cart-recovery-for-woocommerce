<?php
/**
 * Stand-in for WC_Email, which is not loaded in unit tests.
 *
 * @package WPAnchorBay\CartBay\Tests\Recovery
 */

namespace WPAnchorBay\CartBay\Tests\Recovery;

/**
 * Minimal WC_Email with WooCommerce's enabled check.
 *
 * @since 1.1.6
 */
class ReminderSwitchEmailStub {
	/**
	 * Email ID.
	 *
	 * @var string
	 */
	public $id = 'cartbay_recovery_2';

	/**
	 * Current object.
	 *
	 * @var mixed
	 */
	public $object = null;

	/**
	 * Stored enabled value.
	 *
	 * @var string
	 */
	public $enabled = 'yes';

	/**
	 * Same filter call WooCommerce makes.
	 *
	 * @return bool
	 */
	public function is_enabled() {
		return (bool) apply_filters( 'woocommerce_email_enabled_' . $this->id, 'yes' === $this->enabled, $this->object, $this );
	}
}
