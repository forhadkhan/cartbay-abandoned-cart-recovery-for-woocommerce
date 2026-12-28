<?php
/**
 * Checkout field registration.
 *
 * @package WPAnchorBay\CartBay\Core
 */

namespace WPAnchorBay\CartBay\Core;

use WC_Order;
use WPAnchorBay\CartBay\Utils\Logger;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Register and observe WooCommerce checkout fields.
 *
 * @since 1.0.0
 */
class CheckoutFields {
	/**
	 * Block checkout field identifier.
	 *
	 * @since 1.0.0
	 */
	private const FIELD_ID = 'cartbay/marketing-consent';

	/**
	 * Meta key WooCommerce stores the consent answer under.
	 *
	 * @since 1.1.6
	 */
	private const META_KEY = '_wc_other/' . self::FIELD_ID;

	/**
	 * Register hooks.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function init(): void {
		add_action( 'woocommerce_init', array( $this, 'register_marketing_consent_field' ) );
		add_action( 'woocommerce_blocks_validate_location_contact_fields', array( $this, 'log_marketing_consent_value' ), 10, 3 );
		add_filter( 'woocommerce_filter_fields_for_order_confirmation', array( $this, 'hide_consent_from_order_confirmation' ), 10, 2 );
		add_filter( 'woocommerce_get_default_value_for_cartbay/marketing-consent', array( $this, 'get_marketing_consent_default_value' ), 10, 3 );
		add_action( 'template_redirect', array( $this, 'forget_remembered_consent' ) );
	}

	/**
	 * Register the CartBay marketing consent field in Block Checkout.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function register_marketing_consent_field(): void {
		if ( ! Settings::is_capture_enabled() ) {
			return;
		}

		if ( ! function_exists( 'woocommerce_register_additional_checkout_field' ) ) {
			Logger::warning( 'WooCommerce additional checkout fields API is unavailable.', array(), 'checkout' );
			return;
		}

		$settings         = get_option( 'cartbay_settings', array() );
		$raw_consent_text = isset( $settings['consent_text'] ) && '' !== $settings['consent_text']
			? (string) $settings['consent_text']
			: __( 'Save my email to recover my cart if I leave.', 'cartbay-abandoned-cart-recovery-for-woocommerce' );

		// This value renders as a checkbox label on the storefront checkout, so
		// force it to plain text — a stored consent string can never inject
		// markup into checkout (defense-in-depth; the field needs no HTML).
		$consent_text = sanitize_text_field( $raw_consent_text );

		woocommerce_register_additional_checkout_field(
			array(
				'id'       => self::FIELD_ID,
				'label'    => $consent_text,
				'location' => 'contact',
				'type'     => 'checkbox',
				'required' => false,
			)
		);

		// Registration runs on every `woocommerce_init` (i.e. every request), so
		// it is not logged: a per-request INFO entry would flood the log and, worse,
		// force a full log-file rewrite each request. The WARNING above already
		// surfaces the only failure worth recording.
	}

	/**
	 * Keep the consent answer off the order confirmation page and customer emails.
	 *
	 * The consent checkbox is internal capture state, not order information, so
	 * WooCommerce should not print "Save my email ... No" for the shopper. The
	 * answer stays on the order and in the admin order screen.
	 *
	 * @since 1.1.5
	 *
	 * @param mixed $show  Whether the field is shown.
	 * @param mixed $field Field definition.
	 *
	 * @return bool Whether the field is shown.
	 */
	public function hide_consent_from_order_confirmation( mixed $show, mixed $field ): bool {
		if ( is_array( $field ) && self::FIELD_ID === ( $field['id'] ?? '' ) ) {
			return false;
		}

		return (bool) $show;
	}

	/**
	 * Start the consent box unticked on every visit to checkout.
	 *
	 * WooCommerce remembers a ticked checkout field against the shopper and ticks
	 * it again on the next visit, which would save the cart without a new action.
	 * Unless the store pre-ticks the box, a remembered tick is turned off before
	 * checkout renders. A remembered untick is always kept.
	 *
	 * @since 1.1.6
	 *
	 * @return void
	 */
	public function forget_remembered_consent(): void {
		if ( ! Settings::is_capture_enabled() || $this->get_marketing_consent_default_value( null, 'other', null ) ) {
			return;
		}

		if ( ! is_checkout() && ! has_block( 'woocommerce/checkout' ) ) {
			return;
		}

		// The thank-you page is part of checkout but shows a placed order.
		if ( is_wc_endpoint_url( 'order-received' ) ) {
			return;
		}

		$objects = array();

		if ( WC()->customer ) {
			$objects[] = WC()->customer;
		}

		// The draft order's own copy wins over the shopper's, so clear it too.
		$draft_order_id = WC()->session ? absint( WC()->session->get( 'store_api_draft_order' ) ) : 0;
		$draft_order    = $draft_order_id > 0 ? wc_get_order( $draft_order_id ) : null;

		if ( $draft_order instanceof WC_Order && $draft_order->has_status( 'checkout-draft' ) ) {
			$objects[] = $draft_order;
		}

		foreach ( $objects as $wc_object ) {
			// '0' is falsy, so only a remembered tick is rewritten.
			if ( $wc_object->get_meta( self::META_KEY, true ) ) {
				$wc_object->update_meta_data( self::META_KEY, '0' );
				$wc_object->save();
			}
		}
	}

	/**
	 * Get the configured default value for the Block Checkout consent checkbox.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed  $value     Existing default value.
	 * @param string $group     Field group identifier.
	 * @param mixed  $wc_object WooCommerce object receiving the default.
	 *
	 * @return bool Whether the checkbox should be checked by default.
	 */
	public function get_marketing_consent_default_value( mixed $value, string $group, mixed $wc_object ): bool {
		unset( $value, $group, $wc_object );

		$settings = get_option( 'cartbay_settings', array() );

		/*
		 * Fail safe, not fail open. Only the exact literal 'checked' pre-ticks
		 * the box; every other value — empty string, a stale option, a typo, a
		 * value written by a third party — leaves it unchecked. Under the GDPR a
		 * pre-ticked box is not valid consent, so the failure direction on this
		 * setting has to be toward asking rather than assuming.
		 */
		return 'checked' === ( $settings['consent_default_state'] ?? 'unchecked' );
	}

	/**
	 * Log the submitted marketing consent value during Block Checkout validation.
	 *
	 * @since 1.0.0
	 *
	 * @param WP_Error $errors Validation errors.
	 * @param array    $fields Contact location fields.
	 * @param string   $group  Field group identifier.
	 *
	 * @return void
	 */
	public function log_marketing_consent_value( WP_Error $errors, array $fields, string $group ): void {
		unset( $errors );

		if ( 'other' !== $group || ! array_key_exists( self::FIELD_ID, $fields ) ) {
			return;
		}

		Logger::info(
			'Captured CartBay Block Checkout marketing consent field during validation.',
			array(
				'cartbay_marketing_consent' => (bool) $fields[ self::FIELD_ID ],
			),
			'checkout'
		);
	}
}
