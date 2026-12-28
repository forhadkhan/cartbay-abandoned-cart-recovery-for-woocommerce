<?php
/**
 * Rate limiter utility.
 *
 * @package WPAnchorBay\CartBay\Utils
 */

namespace WPAnchorBay\CartBay\Utils;

defined( 'ABSPATH' ) || exit;

/**
 * Transient-based rate limiter for public REST endpoints.
 *
 * @since 1.0.0
 */
class RateLimiter {

	/**
	 * Check and increment rate limit for a given endpoint.
	 *
	 * @since 1.0.0
	 *
	 * @param string $endpoint Short endpoint slug, e.g. 'capture'.
	 * @param int    $limit    Max requests per window.
	 * @param int    $window   TTL in seconds.
	 *
	 * @return bool True if request is allowed, false if limit exceeded.
	 */
	public static function check( string $endpoint, int $limit = 10, int $window = 600 ): bool {
		$ip  = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : 'unknown';
		$key = 'cartbay_rl_' . $endpoint . '_' . md5( $ip );

		$now   = time();
		$state = get_transient( $key );

		// The window is fixed from the first request. Refreshing it on every hit
		// would block a steady trickle of requests for good.
		if ( ! is_array( $state ) || (int) ( $state['reset'] ?? 0 ) <= $now ) {
			$state = array(
				'count' => 0,
				'reset' => $now + $window,
			);
		}

		if ( (int) ( $state['count'] ?? 0 ) >= $limit ) {
			return false;
		}

		$state['count'] = (int) ( $state['count'] ?? 0 ) + 1;
		set_transient( $key, $state, max( 1, (int) $state['reset'] - $now ) );

		return true;
	}
}
