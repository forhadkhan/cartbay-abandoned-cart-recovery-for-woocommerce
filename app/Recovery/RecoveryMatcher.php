<?php
/**
 * Recovery matcher.
 *
 * @package WPAnchorBay\CartBay\Recovery
 */

namespace WPAnchorBay\CartBay\Recovery;

use WC_Order;
use WPAnchorBay\CartBay\Analytics\AnalyticsService;
use WPAnchorBay\CartBay\Data\SessionRepository;
use WPAnchorBay\CartBay\Utils\Logger;

defined( 'ABSPATH' ) || exit;

/**
 * Matches completed WooCommerce orders to abandoned CartBay sessions.
 *
 * When a shopper completes a purchase with the same email as an abandoned
 * session, this service marks the session as recovered and cancels pending
 * email jobs.
 *
 * @since 1.0.0
 */
class RecoveryMatcher {

	/**
	 * Order meta key holding the session an unpaid order was matched to, or
	 * NO_MATCH. Payment can arrive days later and must not pick a newer cart.
	 *
	 * @since 1.1.7
	 *
	 * @var string
	 */
	public const MATCH_META_KEY = '_cartbay_matched_session_id';

	/**
	 * Stored when an unpaid order matched no session.
	 *
	 * @since 1.1.7
	 *
	 * @var string
	 */
	private const NO_MATCH = 'none';

	/**
	 * Session repository instance.
	 *
	 * @since 1.0.0
	 *
	 * @var SessionRepository
	 */
	private SessionRepository $sessions;

	/**
	 * Notification tracking service.
	 *
	 * @since 1.0.0
	 *
	 * @var NotificationService
	 */
	private NotificationService $notifications;

	/**
	 * Constructor.
	 *
	 * @since 1.0.0
	 *
	 * @param SessionRepository   $sessions      Session repository instance.
	 * @param NotificationService $notifications Notification tracking service.
	 */
	public function __construct( SessionRepository $sessions, NotificationService $notifications ) {
		$this->sessions      = $sessions;
		$this->notifications = $notifications;
	}

	/**
	 * Register WooCommerce hooks for recovery detection.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function register_hooks(): void {
		add_action( 'woocommerce_payment_complete', array( $this, 'handle_order' ) );
		add_action( 'woocommerce_order_status_changed', array( $this, 'handle_status_change' ), 10, 4 );
		add_action( 'woocommerce_checkout_create_order', array( $this, 'attach_checkout_attribution' ), 20 );
		// Block checkout does not fire the classic hook. WooCommerce saves the
		// order after this one.
		add_action( 'woocommerce_store_api_checkout_update_order_from_request', array( $this, 'attach_checkout_attribution' ), 20 );
	}

	/**
	 * Attach CartBay restore identity from the WooCommerce session to the checkout order.
	 *
	 * @since 1.0.0
	 *
	 * @param WC_Order $order Checkout order being created.
	 *
	 * @return void
	 */
	public function attach_checkout_attribution( WC_Order $order ): void {
		if ( ! function_exists( 'WC' ) || ! WC()->session ) {
			return;
		}

		$session_id      = absint( WC()->session->get( 'cartbay_restored_session_id' ) );
		$token_hash      = sanitize_text_field( (string) WC()->session->get( 'cartbay_restore_token_hash' ) );
		$notification_id = sanitize_key( (string) WC()->session->get( 'cartbay_notification_id' ) );

		// A test restore link says nothing about a real order.
		$restored = $session_id > 0 ? $this->sessions->find_by_session_id( $session_id ) : null;
		if ( $restored && SessionRepository::is_test_session( $restored ) ) {
			return;
		}

		if ( $session_id > 0 ) {
			$order->update_meta_data( '_cartbay_session_id', $session_id );
		}

		if ( '' !== $token_hash ) {
			$order->update_meta_data( '_cartbay_restore_token_hash', $token_hash );
		}

		if ( '' !== $notification_id ) {
			$order->update_meta_data( '_cartbay_notification_id', $notification_id );
		}
	}

	/**
	 * Handle payment complete event.
	 *
	 * @since 1.0.0
	 *
	 * @param int $order_id WooCommerce order ID.
	 *
	 * @return void
	 */
	public function handle_order( int $order_id ): void {
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return;
		}

		$status = $order->get_status();
		if ( in_array( $status, OrderGuard::ordered_statuses(), true ) ) {
			$this->match( $order );
		}
	}

	/**
	 * Handle order status change to processing/completed.
	 *
	 * @since 1.0.0
	 *
	 * @param int      $order_id Order ID.
	 * @param string   $from     Previous status.
	 * @param string   $to       New status.
	 * @param WC_Order $order    WC order object.
	 *
	 * @return void
	 */
	public function handle_status_change( int $order_id, string $from, string $to, WC_Order $order ): void {
		unset( $order_id );

		// An order that was already paid was matched then. Matching it again (for
		// example processing to completed) would recover a newer, unrelated cart.
		if ( in_array( $from, array( 'processing', 'completed' ), true ) ) {
			return;
		}

		$ordered = OrderGuard::ordered_statuses();
		if ( in_array( $to, $ordered, true ) ) {
			// A cancelled order was placed earlier too, often from on hold.
			$this->match( $order, 'cancelled' === $from || in_array( $from, $ordered, true ) );
		}
	}

	/**
	 * Match an order to an abandoned session by billing email.
	 *
	 * @since 1.0.0
	 *
	 * @param WC_Order $order       WooCommerce order.
	 * @param bool     $was_ordered Whether the order had an ordered status or was cancelled before.
	 *
	 * @return void
	 */
	private function match( WC_Order $order, bool $was_ordered = false ): void {
		// Skip CartBay session orders.
		if ( strpos( $order->get_status(), 'cartbay' ) !== false ) {
			return;
		}

		// One order recovers one cart. Payment fires both the status hook and the
		// payment hook, and a later one could otherwise pick a second session.
		if ( $this->sessions->find_by_recovered_order_id( $order->get_id() ) ) {
			return;
		}

		$email          = $order->get_billing_email();
		$settings       = get_option( 'cartbay_settings', array() );
		$retention_days = absint( $settings['data_retention_days'] ?? 30 );

		$is_paid       = in_array( $order->get_status(), array( 'processing', 'completed' ), true );
		$stored_match  = (string) $order->get_meta( self::MATCH_META_KEY, true );
		$ordered_since = $this->ordered_since( $order, $was_ordered );

		$attribution_source = 'email_hash';
		$session            = $this->find_attributed_session( $order, $email, $retention_days, $attribution_source, $stored_match, $ordered_since );

		// Also stored when an order placed before 1.1.7 is paid: the payment hook
		// runs a second match and must reach the same answer.
		if ( '' === $stored_match && ( ! $is_paid || $was_ordered ) ) {
			$order->update_meta_data( self::MATCH_META_KEY, $session ? (string) $session->get_id() : self::NO_MATCH );
			$order->save_meta_data();
		}

		if ( ! $session ) {
			return;
		}

		// The shopper has bought, so their other captured carts must not start a
		// sequence either. The send guard alone can miss this: a block checkout
		// draft order is created before the cart it belongs to is captured.
		// With a stored match this was done when the order was placed, and any
		// capture found now belongs to a newer cart.
		if ( '' === $stored_match ) {
			$this->flag_open_captures( $order, $email, $retention_days, $session->get_id(), $ordered_since );
		}

		$abandoned_at = absint( $session->get_meta( '_cartbay_abandoned_at', true ) );
		if ( 'cartbay-abandoned' !== $session->get_status() && 0 === $abandoned_at ) {
			// Flag the session so the abandonment job leaves it captured: it is
			// neither abandoned nor recovered, and never enters the email sequence.
			if ( absint( $session->get_meta( OrderGuard::ORDERED_META_KEY, true ) ) === $order->get_id() ) {
				return;
			}

			$session->update_meta_data( OrderGuard::ORDERED_META_KEY, $order->get_id() );
			$session->save();
			$this->sessions->add_event(
				$session->get_id(),
				'completed_before_abandonment',
				array(
					'order_id' => $order->get_id(),
					'revenue'  => $order->get_total(),
				)
			);
			return;
		}

		// Statuses such as on-hold stop the sequence (see the send guard) but are
		// not a paid order, so they are never attributed as recovered revenue.
		if ( ! $is_paid ) {
			// The same browser must start a fresh session for its next cart, or
			// paying this order would recover that cart instead.
			$session->update_meta_data( OrderGuard::ORDERED_META_KEY, $order->get_id() );
			$session->save();
			return;
		}

		$notification_id = sanitize_key( (string) $order->get_meta( '_cartbay_notification_id', true ) );
		if ( '' === $notification_id ) {
			$notification_id = $this->notifications->latest_sent_notification_id( $session->get_id() );
		}

		// Mark as recovered. Attribution details (source, matched notification)
		// are passed to the `cartbay_session_event` hook below so extensions can
		// record them; the free plugin persists only what its own reporting uses.
		$session->set_status( 'wc-cartbay-recovered' );
		$session->update_meta_data( '_cartbay_recovered_at', time() );
		$session->update_meta_data( '_cartbay_recovered_order_id', $order->get_id() );
		$session->update_meta_data( '_cartbay_recovered_revenue', floatval( $order->get_total() ) );
		$session->save();

		// Cancel pending email jobs for this session.
		$this->cancel_pending_email_jobs( $session->get_id() );
		$this->notifications->cancel_pending_for_session( $session->get_id(), 'recovered' );

		Logger::info(
			sprintf( 'Session recovered. Order #%d. Revenue: %s.', $order->get_id(), $order->get_total() ),
			array(
				'session_id' => $session->get_id(),
				'order_id'   => $order->get_id(),
			),
			'recovery'
		);

		$this->sessions->add_event(
			$session->get_id(),
			'recovered',
			array(
				'order_id'           => $order->get_id(),
				'revenue'            => $order->get_total(),
				'attribution_source' => $attribution_source,
				'notification_id'    => $notification_id,
			)
		);
		AnalyticsService::invalidate_cache();

		if ( function_exists( 'WC' ) && WC()->session ) {
			WC()->session->__unset( 'cartbay_restored_session_id' );
			WC()->session->__unset( 'cartbay_restore_token_hash' );
			WC()->session->__unset( 'cartbay_notification_id' );
			WC()->session->__unset( 'cartbay_restored_email' );
		}
	}

	/**
	 * Find the best attributed CartBay session for an order.
	 *
	 * @since 1.0.0
	 *
	 * @param WC_Order $order              WooCommerce order.
	 * @param string   $email              Billing email.
	 * @param int      $retention_days     Retention window.
	 * @param string   $attribution_source Attribution source output.
	 * @param string   $stored_match       Match stored while the order was unpaid, if any.
	 * @param int      $ordered_since      When the shopper ordered, 0 when unknown.
	 *
	 * @return WC_Order|null Matching session.
	 */
	private function find_attributed_session( WC_Order $order, string $email, int $retention_days, string &$attribution_source, string $stored_match, int $ordered_since ): ?WC_Order {
		$session_id = absint( $order->get_meta( '_cartbay_session_id', true ) );
		if ( $session_id > 0 ) {
			$session = $this->sessions->find_by_session_id( $session_id );
			// A recovered session here belongs to a different order: this order's
			// own recovery returned earlier in match().
			if ( $session && $this->can_be_recovered( $session ) ) {
				$attribution_source = 'session_id';
				return $session;
			}
		}

		$token_hash = sanitize_text_field( (string) $order->get_meta( '_cartbay_restore_token_hash', true ) );
		if ( '' !== $token_hash ) {
			$session = $this->sessions->find_by_token_hash( $token_hash );
			if ( $session && $this->can_be_recovered( $session ) ) {
				$attribution_source = 'restore_token';
				return $session;
			}
		}

		if ( '' !== $stored_match ) {
			$session = $this->sessions->find_by_session_id( absint( $stored_match ) );

			return $session && $this->can_be_recovered( $session ) ? $session : null;
		}

		$session = $this->sessions->find_latest_recoverable_by_email( $email, $retention_days );
		if ( $session && $this->is_newer_than_order( $session, $ordered_since ) ) {
			// The order must not claim a cart the shopper started since.
			return null;
		}

		if ( $session ) {
			$attribution_source = 'email_hash';
		}

		return $session;
	}

	/**
	 * Whether an order may be credited to this session.
	 *
	 * A test cart is never credited, so an admin's test flow cannot add to
	 * recovered revenue.
	 *
	 * @since 1.1.6
	 *
	 * @param WC_Order $session CartBay session order.
	 *
	 * @return bool
	 */
	private function can_be_recovered( WC_Order $session ): bool {
		return 'cartbay-recovered' !== $session->get_status() && ! SessionRepository::is_test_session( $session );
	}

	/**
	 * Flag the shopper's other captured carts as already ordered.
	 *
	 * @since 1.1.6
	 *
	 * @param WC_Order $order          Order the shopper placed.
	 * @param string   $email          Billing email.
	 * @param int      $retention_days Retention window.
	 * @param int      $matched_id     Session the order was matched to.
	 * @param int      $ordered_since  When the shopper ordered, 0 when unknown.
	 *
	 * @return void
	 */
	private function flag_open_captures( WC_Order $order, string $email, int $retention_days, int $matched_id, int $ordered_since ): void {
		foreach ( $this->sessions->find_captured_by_email( $email, $retention_days ) as $capture ) {
			if ( $capture->get_id() === $matched_id || $this->is_newer_than_order( $capture, $ordered_since ) ) {
				continue;
			}

			$capture->update_meta_data( OrderGuard::ORDERED_META_KEY, $order->get_id() );
			$capture->save();
		}
	}

	/**
	 * Get the latest time a cart can have been started and still belong to an order.
	 *
	 * An order that was on hold or cancelled before 1.1.7 has no stored match, so its
	 * creation date is used: the payment date would let in carts started while it waited.
	 *
	 * @since 1.1.7
	 *
	 * @param WC_Order $order       WooCommerce order.
	 * @param bool     $was_ordered Whether the order had an ordered status or was cancelled before.
	 *
	 * @return int Unix timestamp, or 0 when the order has no such date.
	 */
	private function ordered_since( WC_Order $order, bool $was_ordered ): int {
		$date = $was_ordered ? $order->get_date_created() : $order->get_date_paid();

		return $date ? $date->getTimestamp() : 0;
	}

	/**
	 * Whether a session was started after the shopper ordered.
	 *
	 * @since 1.1.7
	 *
	 * @param WC_Order $session       CartBay session order.
	 * @param int      $ordered_since When the shopper ordered, 0 when unknown.
	 *
	 * @return bool
	 */
	private function is_newer_than_order( WC_Order $session, int $ordered_since ): bool {
		if ( $ordered_since <= 0 ) {
			return false;
		}

		$created = $session->get_date_created();

		return $created && $created->getTimestamp() > $ordered_since;
	}

	/**
	 * Cancel all pending recovery email actions for a session.
	 *
	 * Action Scheduler stores args as JSON like [291,0] and matches them exactly,
	 * so each step is unscheduled with its full [session_id, step_index] args.
	 *
	 * @since 1.0.0
	 *
	 * @param int $session_id CartBay session order ID.
	 *
	 * @return void
	 */
	private function cancel_pending_email_jobs( int $session_id ): void {
		if ( ! function_exists( 'as_unschedule_all_actions' ) ) {
			return;
		}

		// Recovery emails are scheduled per step with args [session_id, step_index]
		// for the three recovery emails; cancel each pending step via the API.
		// Action Scheduler matches args exactly, so the step index must be passed.
		for ( $step = 0; $step < 3; $step++ ) {
			as_unschedule_all_actions( 'cartbay_send_recovery_email', array( $session_id, $step ), 'cartbay' );
		}
	}
}
