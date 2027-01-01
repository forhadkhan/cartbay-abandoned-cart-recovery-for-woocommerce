<?php
/**
 * Token helper utility.
 *
 * @package WPAnchorBay\CartBay\Utils
 */

namespace WPAnchorBay\CartBay\Utils;

defined( 'ABSPATH' ) || exit;

/**
 * Cryptographically secure token generation and hashing.
 *
 * @since 1.0.0
 */
class TokenHelper {

	/**
	 * Generate a secure 64-character token.
	 *
	 * @since 1.0.0
	 *
	 * @return string Plain token (store only the hash).
	 */
	public static function generate(): string {
		return wp_generate_password( 64, false );
	}

	/**
	 * Hash a token for storage.
	 *
	 * @since 1.0.0
	 *
	 * @param string $token Plain token.
	 *
	 * @return string SHA-256 hash.
	 */
	public static function hash( string $token ): string {
		return hash( 'sha256', $token );
	}

	/**
	 * Hash an email for suppression lookup.
	 *
	 * @since 1.0.0
	 *
	 * @param string $email Email address.
	 *
	 * @return string SHA-256 hash of normalized email.
	 */
	public static function hash_email( string $email ): string {
		return hash( 'sha256', strtolower( trim( $email ) ) );
	}

	/**
	 * Seal the hash of a mailed address for its unsubscribe link.
	 *
	 * Lets the link work after the session is deleted. The hash is unkeyed, so
	 * anyone could test addresses against it: a URL must never show it readable.
	 *
	 * @since 1.1.7
	 *
	 * @param string $email Email address the link is sent to.
	 *
	 * @return string URL-safe sealed value, or an empty string when sealing fails.
	 */
	public static function seal_opt_out( string $email ): string {
		try {
			$nonce  = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
			$sealed = $nonce . sodium_crypto_secretbox( self::hash_email( $email ), $nonce, self::opt_out_key() );

			return sodium_bin2base64( $sealed, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING );
		} catch ( \Throwable $throwable ) {
			unset( $throwable );
			return '';
		}
	}

	/**
	 * Open a sealed opt-out value from an unsubscribe link.
	 *
	 * @since 1.1.7
	 *
	 * @param string $value Sealed value from the URL.
	 *
	 * @return string Suppression hash, or an empty string when the value is not ours.
	 */
	public static function open_opt_out( string $value ): string {
		try {
			$sealed = sodium_base642bin( $value, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING );
			$hash   = sodium_crypto_secretbox_open(
				substr( $sealed, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ),
				substr( $sealed, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ),
				self::opt_out_key()
			);
		} catch ( \Throwable $throwable ) {
			unset( $throwable );
			return '';
		}

		return is_string( $hash ) && 1 === preg_match( '/^[a-f0-9]{64}$/', $hash ) ? $hash : '';
	}

	/**
	 * Get the key for sealed opt-out values.
	 *
	 * @since 1.1.7
	 *
	 * @return string 32-byte key.
	 */
	private static function opt_out_key(): string {
		return hash_hmac( 'sha256', 'cartbay_unsubscribe', wp_salt( 'auth' ), true );
	}

	/**
	 * Create a restore token for a session, store hash, return plain token.
	 *
	 * @since 1.0.0
	 *
	 * @param int $session_id  CartBay session order ID.
	 * @param int $ttl_seconds Token time-to-live in seconds. Default 48 hours.
	 *
	 * @return string Plain token to embed in the restore URL.
	 */
	public static function create_restore_token( int $session_id, int $ttl_seconds = 172800 ): string {
		$token = self::generate();
		$hash  = self::hash( $token );

		$session = wc_get_order( $session_id );
		if ( $session ) {
			$tokens   = $session->get_meta( '_cartbay_token_hashes', true );
			$tokens   = is_array( $tokens ) ? $tokens : array();
			$tokens[] = array(
				'hash'       => $hash,
				'expires_at' => time() + $ttl_seconds,
				'created_at' => time(),
			);

			$session->update_meta_data( '_cartbay_token_hash', $hash );
			$session->update_meta_data( '_cartbay_token_expires_at', time() + $ttl_seconds );
			$session->update_meta_data( '_cartbay_token_hashes', $tokens );
			$session->save();
		}

		return $token;
	}

	/**
	 * End every restore link of a session, without saving.
	 *
	 * The hashes are kept, so an old link still finds its session and shows the
	 * expired page, and a recovered order can still be attributed to it.
	 *
	 * @since 1.2.0
	 *
	 * @param \WC_Order $session CartBay session order.
	 *
	 * @return void
	 */
	public static function expire_restore_tokens( \WC_Order $session ): void {
		$expired = time() - 1;
		$tokens  = $session->get_meta( '_cartbay_token_hashes', true );

		if ( is_array( $tokens ) ) {
			foreach ( $tokens as $key => $token_data ) {
				if ( is_array( $token_data ) ) {
					$tokens[ $key ]['expires_at'] = $expired;
				}
			}
			$session->update_meta_data( '_cartbay_token_hashes', $tokens );
		}

		$session->update_meta_data( '_cartbay_token_expires_at', $expired );
	}

	/**
	 * Create a capture-ownership token for a session, store its hash, return the plain token.
	 *
	 * Issued to the shopper's browser when a session is first captured. It is the
	 * proof of ownership required to later update or delete that specific session
	 * through the public capture endpoint — the same bearer-token model as the
	 * WooCommerce Store API cart token. Only the hash is persisted; the plain
	 * token is never recoverable server-side.
	 *
	 * @since 1.0.0
	 *
	 * @param \WC_Order $session WC order representing the cart session.
	 *
	 * @return string Plain token to hand back to the client.
	 */
	public static function create_capture_token( \WC_Order $session ): string {
		$token = self::generate();

		$session->update_meta_data( '_cartbay_capture_token_hash', self::hash( $token ) );
		$session->save();

		return $token;
	}

	/**
	 * Validate a capture-ownership token against a session.
	 *
	 * Authorizes update/delete of an existing session on the public capture
	 * endpoint. An empty supplied token or an empty stored hash must fail closed:
	 * `hash_equals( '', '' )` is true, so without this guard any request carrying
	 * no token would authorize against a legacy session that predates the token.
	 *
	 * @since 1.0.0
	 *
	 * @param \WC_Order $session WC order representing the cart session.
	 * @param string    $token   Plain token supplied by the client.
	 *
	 * @return bool True when the token matches the stored hash.
	 */
	public static function validate_capture_token( \WC_Order $session, string $token ): bool {
		if ( '' === $token ) {
			return false;
		}

		$stored_hash = (string) $session->get_meta( '_cartbay_capture_token_hash', true );
		if ( '' === $stored_hash ) {
			return false;
		}

		return hash_equals( $stored_hash, self::hash( $token ) );
	}

	/**
	 * Validate a restore token against a session.
	 *
	 * @since 1.0.0
	 *
	 * @param \WC_Order $session WC order representing the cart session.
	 * @param string    $token   Plain token from URL.
	 *
	 * @return bool True if token is valid and not expired.
	 */
	public static function validate_restore_token( \WC_Order $session, string $token ): bool {
		$token_hash  = self::hash( $token );
		$stored_hash = $session->get_meta( '_cartbay_token_hash', true );
		$expires_at  = (int) $session->get_meta( '_cartbay_token_expires_at', true );

		if ( ! empty( $stored_hash ) && ! empty( $expires_at ) && time() <= $expires_at && hash_equals( $stored_hash, $token_hash ) ) {
			return true;
		}

		return self::validate_token_hash_history( $session, $token_hash );
	}

	/**
	 * Validate a token hash against historical restore token hashes.
	 *
	 * @since 1.0.0
	 *
	 * @param \WC_Order $session    WC order representing the cart session.
	 * @param string    $token_hash SHA-256 token hash.
	 *
	 * @return bool True if a non-expired historical token matches.
	 */
	private static function validate_token_hash_history( \WC_Order $session, string $token_hash ): bool {
		$tokens = $session->get_meta( '_cartbay_token_hashes', true );
		if ( ! is_array( $tokens ) ) {
			return false;
		}

		foreach ( $tokens as $token_data ) {
			if ( ! is_array( $token_data ) ) {
				continue;
			}

			$stored_hash = sanitize_text_field( (string) ( $token_data['hash'] ?? '' ) );
			$expires_at  = absint( $token_data['expires_at'] ?? 0 );
			if ( '' === $stored_hash || 0 === $expires_at || time() > $expires_at ) {
				continue;
			}

			if ( hash_equals( $stored_hash, $token_hash ) ) {
				return true;
			}
		}

		return false;
	}
}
