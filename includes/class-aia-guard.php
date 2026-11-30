<?php
defined( 'ABSPATH' ) || exit;

/**
 * Abuse protection for the public widget routes: per-visitor counters (by hashed IP,
 * never stored in clear) and a honeypot field.
 */
class AIA_Guard {

	public static function ip(): string {
		$ip = (string) ( $_SERVER['REMOTE_ADDR'] ?? '' );
		/** Behind a trusted proxy/CDN, return the real client IP here. */
		return (string) apply_filters( 'aiagent_client_ip', $ip );
	}

	public static function ip_hash(): string {
		return hash_hmac( 'sha256', self::ip(), (string) get_option( 'aiagent_secret', 'aiagent' ) );
	}

	/**
	 * Counts one hit in a fixed window; false once the limit is reached.
	 * Buckets: messages (day), lookups (hour), handoffs (day), convs (day).
	 */
	public static function hit( string $bucket, int $limit, int $window ): bool {
		if ( $limit <= 0 ) return true;
		$slot = (int) floor( time() / $window );
		$key  = 'aia_rl_' . substr( md5( $bucket . '|' . self::ip_hash() . '|' . $slot ), 0, 24 );
		$n    = (int) get_transient( $key );
		if ( $n >= $limit ) return false;
		set_transient( $key, $n + 1, $window );
		return true;
	}

	/** Bots fill every field; people never see this one. */
	public static function is_bot( WP_REST_Request $req ): bool {
		return trim( (string) $req->get_param( 'hp' ) ) !== '';
	}

	public static function clean_text( $v, int $max = 2000 ): string {
		$s = sanitize_textarea_field( (string) $v );
		return function_exists( 'mb_substr' ) ? mb_substr( $s, 0, $max ) : substr( $s, 0, $max );
	}
}
