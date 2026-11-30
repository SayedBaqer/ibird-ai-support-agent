<?php
defined( 'ABSPATH' ) || exit;

/**
 * Keeps Gemini use inside the free tier (SPEC-v3 §8).
 *
 * - Daily caps per purpose, reset at midnight Pacific time like Google's quota.
 * - Visitors who haven't verified a machine may use only part of the chat allowance,
 *   so verified owners always have quota left.
 * - Calls per minute are paced.
 * - A 429 from Google pauses that purpose (until the next minute, or until the daily
 *   reset when the daily quota is gone). While paused the site keeps working without AI.
 *
 * Purposes: chat (Flash-Lite answers), vision (staff photo analysis / discussion),
 * embed (photo and case embeddings).
 */
class AIA_Quota {

	const OPTION = 'aiagent_quota';

	public static function day(): string {
		return ( new DateTimeImmutable( 'now', new DateTimeZone( 'America/Los_Angeles' ) ) )->format( 'Y-m-d' );
	}

	/** Seconds until Google's daily reset (midnight Pacific). */
	public static function until_reset(): int {
		$tz  = new DateTimeZone( 'America/Los_Angeles' );
		$now = new DateTimeImmutable( 'now', $tz );
		return max( 60, $now->modify( 'tomorrow' )->getTimestamp() - $now->getTimestamp() );
	}

	public static function limits(): array {
		return [
			'chat'   => max( 0, (int) AIA_Settings::get( 'ai_limit_chat' ) ),
			'vision' => max( 0, (int) AIA_Settings::get( 'ai_limit_vision' ) ),
			'embed'  => max( 0, (int) AIA_Settings::get( 'ai_limit_embed' ) ),
		];
	}

	private static function rpm( string $purpose ): int {
		return [ 'chat' => 12, 'vision' => 4, 'embed' => 60 ][ $purpose ] ?? 10;
	}

	private static function load(): array {
		$q = get_option( self::OPTION, [] );
		if ( ! is_array( $q ) || ( $q['day'] ?? '' ) !== self::day() ) {
			$q = [ 'day' => self::day(), 'requests' => [], 'tokens' => [], 'errors' => 0 ];
		}
		return $q;
	}

	/**
	 * @param bool $verified the visitor passed a warranty / order check (gets the reserved share)
	 * @return true|WP_Error code aiagent_quota (daily cap), aiagent_paused (Google said 429), aiagent_busy (per-minute)
	 */
	public static function allow( string $purpose, bool $verified = true ) {
		$pause = get_transient( 'aiagent_ai_pause_' . $purpose );
		if ( $pause ) return new WP_Error( 'aiagent_paused', 'AI is paused after a quota error from Google.', [ 'status' => 503, 'until' => (int) $pause ] );

		$q     = self::load();
		$used  = (int) ( $q['requests'][ $purpose ] ?? 0 );
		$limit = self::limits()[ $purpose ] ?? 0;
		if ( $purpose === 'chat' && ! $verified ) {
			$limit = (int) floor( $limit * ( 1 - max( 0, min( 90, (int) AIA_Settings::get( 'ai_reserved_pct' ) ) ) / 100 ) );
		}
		if ( $used >= $limit ) return new WP_Error( 'aiagent_quota', 'Today’s AI allowance is used up.', [ 'status' => 503 ] );

		$key = 'aiagent_rpm_' . $purpose . '_' . floor( time() / 60 );
		$min = (int) get_transient( $key );
		if ( $min >= self::rpm( $purpose ) ) return new WP_Error( 'aiagent_busy', 'Too many AI requests this minute.', [ 'status' => 503 ] );
		set_transient( $key, $min + 1, 70 );
		return true;
	}

	public static function record( string $purpose, int $tokens ): void {
		$q = self::load();
		$q['requests'][ $purpose ] = (int) ( $q['requests'][ $purpose ] ?? 0 ) + 1;
		$q['tokens'][ $purpose ]   = (int) ( $q['tokens'][ $purpose ] ?? 0 ) + max( 0, $tokens );
		update_option( self::OPTION, $q, false );
	}

	/** Google answered 429: pause this purpose (daily quota → until the reset). */
	public static function trip( string $purpose, string $message ): void {
		$daily = (bool) preg_match( '/per\s*day|daily|PerDay/i', $message );
		$secs  = $daily ? self::until_reset() : 90;
		set_transient( 'aiagent_ai_pause_' . $purpose, time() + $secs, $secs );
		$q = self::load();
		$q['errors'] = (int) $q['errors'] + 1;
		$q['last_error'] = AIA_Util::cut( $message, 200 );
		update_option( self::OPTION, $q, false );
	}

	public static function status(): array {
		$q   = self::load();
		$out = [ 'day' => $q['day'], 'resets_in_minutes' => (int) ceil( self::until_reset() / 60 ), 'errors' => (int) $q['errors'], 'last_error' => (string) ( $q['last_error'] ?? '' ) ];
		foreach ( self::limits() as $p => $lim ) {
			$pause = (int) get_transient( 'aiagent_ai_pause_' . $p );
			$out['purposes'][ $p ] = [
				'used'         => (int) ( $q['requests'][ $p ] ?? 0 ),
				'limit'        => $lim,
				'tokens'       => (int) ( $q['tokens'][ $p ] ?? 0 ),
				'paused_until' => $pause ? AIA_Util::iso( $pause ) : null,
			];
		}
		return $out;
	}
}
