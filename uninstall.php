<?php
/**
 * Runs when the plugin is deleted from WP admin.
 *
 * @package CartBay
 * @since   1.0.0
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

require_once __DIR__ . '/includes/wpab-banner/wpab-banner-uninstall.php';

/**
 * Remove CartBay custom role capabilities.
 *
 * Capabilities are plugin artifacts (not shopper data), so they are always
 * cleaned up on delete regardless of the data-retention preference. This
 * covers capabilities granted by pre-1.0 builds of the removed AI agent layer.
 *
 * @since 1.0.0
 *
 * @return void
 */
function cartbay_uninstall_remove_capabilities(): void {
	$caps = array(
		'cartbay_agent_read',
		'cartbay_agent_write',
		'cartbay_agent_contact',
		'cartbay_agent_sensitive',
		'cartbay_agent_destructive',
		'cartbay_agent_manage_tokens',
		'cartbay_agent_manage_access',
	);

	foreach ( array( 'administrator', 'shop_manager' ) as $role_name ) {
		$role = get_role( $role_name );
		if ( ! $role ) {
			continue;
		}

		foreach ( $caps as $cap ) {
			$role->remove_cap( $cap );
		}
	}
}

cartbay_uninstall_remove_capabilities();

$cartbay_settings = get_option( 'cartbay_settings', array() );
$cartbay_settings = is_array( $cartbay_settings ) ? $cartbay_settings : array();

$cartbay_remove_data_on_uninstall = $cartbay_settings['remove_data_on_uninstall'] ?? false;
if ( is_string( $cartbay_remove_data_on_uninstall ) ) {
	$cartbay_remove_data_on_uninstall = in_array( strtolower( trim( $cartbay_remove_data_on_uninstall ) ), array( '1', 'true', 'yes', 'on' ), true );
}

if ( ! $cartbay_remove_data_on_uninstall ) {
	// The shared WPAnchorBay banner keeps its "closed" flag: this site did not ask for data removal.
	wpab_banner_uninstall( WP_UNINSTALL_PLUGIN, false );
	return;
}

/**
 * Unschedule CartBay-owned Action Scheduler jobs.
 *
 * @since 1.0.0
 *
 * @return void
 */
function cartbay_uninstall_unschedule_actions(): void {
	if ( ! function_exists( 'as_unschedule_all_actions' ) ) {
		return;
	}

	$actions = array(
		'cartbay_detect_abandonment',
		'cartbay_detect_session_abandonment',
		'cartbay_send_recovery_email',
		'cartbay_mark_notification_delivered',
		'cartbay_refresh_analytics',
		'cartbay_prune_sessions',
	);

	foreach ( $actions as $action ) {
		as_unschedule_all_actions( $action );
	}
}

/**
 * Delete CartBay order-backed recovery sessions.
 *
 * @since 1.0.0
 *
 * @return void
 */
function cartbay_uninstall_delete_sessions(): void {
	if ( ! function_exists( 'wc_get_orders' ) ) {
		return;
	}

	$statuses = array(
		'wc-cartbay-captured',
		'wc-cartbay-abandoned',
		'wc-cartbay-recovered',
		'wc-cartbay-expired',
		'wc-cartbay-suppress',
	);

	/*
	 * The plugin is not loaded while it is deleted, so its statuses are unknown
	 * to WordPress. Without High-Performance Order Storage a query for an
	 * unregistered status finds no sessions and leaves every email address behind.
	 */
	foreach ( $statuses as $status ) {
		register_post_status( $status, array( 'public' => false ) );
	}

	/*
	 * $deleted counts orders that actually disappeared, not delete attempts. A
	 * batch whose deletes all silently fail would otherwise re-query the same
	 * 100 rows forever and hang plugin deletion; $iterations is a second, hard
	 * stop for the same reason.
	 */
	$iterations     = 0;
	$max_iterations = 10000;

	do {
		$sessions = wc_get_orders(
			array(
				'status'  => $statuses,
				'limit'   => 100,
				'return'  => 'objects',
				'orderby' => 'ID',
				'order'   => 'ASC',
			)
		);
		$count    = count( $sessions );

		$deleted = 0;
		foreach ( $sessions as $session ) {
			if ( ! is_object( $session ) || ! method_exists( $session, 'delete' ) || ! method_exists( $session, 'get_status' ) ) {
				continue;
			}

			// A shop order must never be deleted, whatever the query returns.
			if ( ! in_array( 'wc-' . $session->get_status(), $statuses, true ) ) {
				continue;
			}

			$session_id = method_exists( $session, 'get_id' ) ? absint( $session->get_id() ) : 0;

			$session->delete( true );

			if ( 0 === $session_id || ! wc_get_order( $session_id ) ) {
				++$deleted;
			}
		}

		++$iterations;
	} while ( 100 === $count && $deleted > 0 && $iterations < $max_iterations );
}

/**
 * Remove the matched session kept on shop orders that waited for payment.
 *
 * @since 1.1.7
 *
 * @return void
 */
function cartbay_uninstall_delete_order_matches(): void {
	if ( ! function_exists( 'wc_get_orders' ) || ! function_exists( 'wc_get_order_statuses' ) ) {
		return;
	}

	$iterations = 0;

	// Same two stops as the session cleanup: a batch that changes nothing would
	// be returned again forever.
	do {
		$orders = wc_get_orders(
			array(
				'type'         => 'shop_order',
				'status'       => array_merge( array_keys( wc_get_order_statuses() ), array( 'trash' ) ),
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- One-off cleanup on plugin deletion.
				'meta_key'     => '_cartbay_matched_session_id',
				'meta_compare' => 'EXISTS',
				'limit'        => 100,
				'return'       => 'objects',
				'orderby'      => 'ID',
				'order'        => 'ASC',
			)
		);
		$count = count( $orders );

		$cleaned = 0;
		foreach ( $orders as $order ) {
			if ( ! $order instanceof WC_Order || '' === (string) $order->get_meta( '_cartbay_matched_session_id' ) ) {
				continue;
			}

			$order->delete_meta_data( '_cartbay_matched_session_id' );
			$order->save_meta_data();
			++$cleaned;
		}

		++$iterations;
	} while ( 100 === $count && $cleaned > 0 && $iterations < 10000 );
}

/**
 * Delete CartBay private content records.
 *
 * @since 1.0.0
 *
 * @return void
 */
function cartbay_uninstall_delete_private_content(): void {
	$post_types = array( 'cartbay_template', 'cartbay_suppressed' );

	foreach ( $post_types as $post_type ) {
		do {
			$posts = get_posts(
				array(
					'post_type'      => $post_type,
					'post_status'    => 'any',
					'posts_per_page' => 100,
					'fields'         => 'ids',
				)
			);
			$count = count( $posts );

			foreach ( $posts as $post_id ) {
				wp_delete_post( absint( $post_id ), true );
			}
		} while ( 100 === $count );
	}
}

/**
 * Delete CartBay-owned file log artifacts.
 *
 * @since 1.0.0
 *
 * @return void
 */
function cartbay_uninstall_delete_file_logs(): void {
	$upload_dir = wp_upload_dir();
	$base_dir   = isset( $upload_dir['basedir'] ) ? (string) $upload_dir['basedir'] : '';

	if ( '' === $base_dir ) {
		return;
	}

	$files = array(
		trailingslashit( $base_dir ) . 'cartbay/cartbay.log.php',
		trailingslashit( $base_dir ) . 'cartbay/cartbay.log',
		trailingslashit( $base_dir ) . 'cartbay/index.php',
		trailingslashit( $base_dir ) . 'cartbay/.htaccess',
	);

	foreach ( $files as $file ) {
		if ( is_file( $file ) ) {
			wp_delete_file( $file );
		}
	}

	$directory = trailingslashit( $base_dir ) . 'cartbay';
	if ( is_dir( $directory ) ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
		rmdir( $directory );
	}
}

cartbay_uninstall_unschedule_actions();
cartbay_uninstall_delete_sessions();
cartbay_uninstall_delete_order_matches();
cartbay_uninstall_delete_private_content();
cartbay_uninstall_delete_file_logs();

$cartbay_options = array(
	'cartbay_campaign_settings',
	'cartbay_settings',
	'cartbay_wizard_complete',
	'cartbay_sequence_defaults_version',
	'cartbay_db_version',
	'cartbay_log_entries',
	'woocommerce_cartbay_recovery_1_settings',
	'woocommerce_cartbay_recovery_2_settings',
	'woocommerce_cartbay_recovery_3_settings',
);

foreach ( $cartbay_options as $cartbay_option ) {
	delete_option( $cartbay_option );
}

delete_transient( 'cartbay_analytics_cache' );
delete_transient( 'cartbay_wizard_redirect' );

// Sweep the transients with generated names: per-notification context
// (cartbay_notification_ctx_*) and request limits (cartbay_rl_*). They
// self-expire, but on an opt-in full removal we clear any that remain.
global $wpdb;
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
$wpdb->query(
	$wpdb->prepare(
		"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s",
		$wpdb->esc_like( '_transient_cartbay_notification_ctx_' ) . '%',
		$wpdb->esc_like( '_transient_timeout_cartbay_notification_ctx_' ) . '%',
		$wpdb->esc_like( '_transient_cartbay_rl_' ) . '%',
		$wpdb->esc_like( '_transient_timeout_cartbay_rl_' ) . '%'
	)
);

// Last: the shared banner removes its "closed" flag only when the last WPAnchorBay plugin goes.
wpab_banner_uninstall( WP_UNINSTALL_PLUGIN, true );
