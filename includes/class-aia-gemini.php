<?php
defined( 'ABSPATH' ) || exit;

/**
 * Minimal Gemini API client (REST, no SDK) for the free tier.
 *
 * Key: the constant AIAGENT_GEMINI_KEY in wp-config.php, or the key saved in
 * AI Support → Settings. It is only ever sent to Google, never to the browser.
 * Model IDs are settings because Google renames and retires models; the defaults
 * are Google's "latest" aliases.
 */
class AIA_Gemini {

	const BASE = 'https://generativelanguage.googleapis.com/v1beta/';

	public static function key(): string {
		if ( defined( 'AIAGENT_GEMINI_KEY' ) && AIAGENT_GEMINI_KEY ) return (string) AIAGENT_GEMINI_KEY;
		return (string) get_option( 'aiagent_gemini_key', '' );
	}

	public static function configured(): bool {
		return self::key() !== '';
	}

	public static function model( string $purpose ): string {
		$k = [ 'chat' => 'ai_model_chat', 'vision' => 'ai_model_vision', 'embed' => 'ai_model_embed' ][ $purpose ] ?? 'ai_model_chat';
		$m = trim( (string) AIA_Settings::get( $k ) );
		return preg_replace( '#^models/#', '', $m );
	}

	/**
	 * generateContent. $contents = [ ['role' => 'user'|'model', 'parts' => [ ['text' => …] | ['inlineData' => [mimeType, data]] ]], … ].
	 * With a $schema the reply is JSON (responseSchema) and returned decoded in `json`.
	 *
	 * @return array{ok:bool, text?:string, json?:array, tokens?:int, error?:string, code?:string}
	 */
	public static function generate( string $purpose, string $system, array $contents, ?array $schema = null, int $max_tokens = 400, bool $verified = true ): array {
		if ( ! self::configured() ) return [ 'ok' => false, 'code' => 'aiagent_no_key', 'error' => 'No Gemini API key.' ];
		$allow = AIA_Quota::allow( $purpose, $verified );
		if ( is_wp_error( $allow ) ) return [ 'ok' => false, 'code' => $allow->get_error_code(), 'error' => $allow->get_error_message() ];

		$config = [ 'temperature' => 0.2, 'maxOutputTokens' => $max_tokens ];
		if ( $schema ) { $config['responseMimeType'] = 'application/json'; $config['responseSchema'] = $schema; }
		// Thinking tokens are billed as output and slow replies: off, unless this model rejects the setting.
		if ( ! get_option( 'aiagent_no_thinking_cfg' ) ) $config['thinkingConfig'] = [ 'thinkingBudget' => 0 ];

		$body = [ 'contents' => $contents, 'generationConfig' => $config ];
		if ( $system !== '' ) $body['systemInstruction'] = [ 'parts' => [ [ 'text' => $system ] ] ];

		$r = self::post( 'models/' . rawurlencode( self::model( $purpose ) ) . ':generateContent', $body );
		if ( ! $r['ok'] && $r['status'] === 400 && stripos( $r['error'], 'thinking' ) !== false && isset( $config['thinkingConfig'] ) ) {
			update_option( 'aiagent_no_thinking_cfg', 1, false );
			unset( $body['generationConfig']['thinkingConfig'] );
			$r = self::post( 'models/' . rawurlencode( self::model( $purpose ) ) . ':generateContent', $body );
		}
		if ( ! $r['ok'] ) return self::fail( $purpose, $r );

		$data   = $r['data'];
		$tokens = (int) ( $data['usageMetadata']['totalTokenCount'] ?? 0 );
		AIA_Quota::record( $purpose, $tokens );

		$cand = $data['candidates'][0] ?? null;
		if ( ! $cand ) {
			$why = (string) ( $data['promptFeedback']['blockReason'] ?? 'no answer' );
			return [ 'ok' => false, 'code' => 'aiagent_blocked', 'error' => 'Gemini returned no answer (' . $why . ').', 'tokens' => $tokens ];
		}
		$text = '';
		foreach ( (array) ( $cand['content']['parts'] ?? [] ) as $p ) {
			if ( isset( $p['text'] ) && empty( $p['thought'] ) ) $text .= $p['text'];
		}
		if ( ( $cand['finishReason'] ?? '' ) === 'SAFETY' || trim( $text ) === '' ) {
			return [ 'ok' => false, 'code' => 'aiagent_blocked', 'error' => 'Gemini stopped (' . ( $cand['finishReason'] ?? 'empty' ) . ').', 'tokens' => $tokens ];
		}
		$out = [ 'ok' => true, 'text' => trim( $text ), 'tokens' => $tokens ];
		if ( $schema ) {
			$json = json_decode( $out['text'], true );
			if ( ! is_array( $json ) && preg_match( '/\{.*\}/s', $out['text'], $m ) ) $json = json_decode( $m[0], true );
			if ( ! is_array( $json ) ) return [ 'ok' => false, 'code' => 'aiagent_bad_json', 'error' => 'Gemini reply was not valid JSON.', 'tokens' => $tokens ];
			$out['json'] = $json;
		}
		return $out;
	}

	/**
	 * embedContent: one vector for text and/or images (`parts` like generate()).
	 * @return float[]|WP_Error
	 */
	public static function embed( array $parts, int $dims = 768 ) {
		if ( ! self::configured() ) return new WP_Error( 'aiagent_no_key', 'No Gemini API key.' );
		$allow = AIA_Quota::allow( 'embed' );
		if ( is_wp_error( $allow ) ) return $allow;
		$r = self::post( 'models/' . rawurlencode( self::model( 'embed' ) ) . ':embedContent', [
			'content'              => [ 'parts' => $parts ],
			'outputDimensionality' => $dims,
		] );
		if ( ! $r['ok'] ) {
			$f = self::fail( 'embed', $r );
			return new WP_Error( $f['code'], $f['error'] );
		}
		AIA_Quota::record( 'embed', 0 );
		$v = $r['data']['embedding']['values'] ?? ( $r['data']['embeddings'][0]['values'] ?? null );
		if ( ! is_array( $v ) || ! $v ) return new WP_Error( 'aiagent_bad_embedding', 'Gemini returned no embedding.' );
		return self::normalise( array_map( 'floatval', $v ) );
	}

	/** Unit length, so cosine similarity is a plain dot product. */
	public static function normalise( array $v ): array {
		$n = sqrt( array_sum( array_map( function ( $x ) { return $x * $x; }, $v ) ) );
		return $n > 0 ? array_map( function ( $x ) use ( $n ) { return $x / $n; }, $v ) : $v;
	}

	/** Settings "Test connection": lists usable models and tries one tiny answer. */
	public static function test(): array {
		if ( ! self::configured() ) return [ 'ok' => false, 'message' => 'Add a Gemini API key first (free from Google AI Studio).' ];
		$list = self::request( 'GET', 'models?pageSize=200', null );
		if ( ! $list['ok'] ) return [ 'ok' => false, 'message' => 'Google said: ' . $list['error'] ];
		$gen = []; $emb = [];
		foreach ( (array) ( $list['data']['models'] ?? [] ) as $m ) {
			$name = preg_replace( '#^models/#', '', (string) ( $m['name'] ?? '' ) );
			$ways = (array) ( $m['supportedGenerationMethods'] ?? [] );
			if ( in_array( 'generateContent', $ways, true ) ) $gen[] = $name;
			if ( in_array( 'embedContent', $ways, true ) ) $emb[] = $name;
		}
		$r = self::generate( 'chat', '', [ [ 'role' => 'user', 'parts' => [ [ 'text' => 'Reply with the single word OK.' ] ] ] ], null, 10 );
		return [
			'ok'           => $r['ok'],
			'message'      => $r['ok'] ? 'Connected. ' . self::model( 'chat' ) . ' answered.' : 'Models listed, but ' . self::model( 'chat' ) . ' failed: ' . ( $r['error'] ?? '' ),
			'chat_models'  => $gen,
			'embed_models' => $emb,
		];
	}

	// ── HTTP ────────────────────────────────────────────────────────────────

	private static function fail( string $purpose, array $r ): array {
		if ( $r['status'] === 429 ) {
			AIA_Quota::trip( $purpose, $r['error'] );
			return [ 'ok' => false, 'code' => 'aiagent_paused', 'error' => 'Gemini quota reached: ' . $r['error'] ];
		}
		return [ 'ok' => false, 'code' => 'aiagent_gemini', 'error' => $r['error'] ];
	}

	private static function post( string $path, array $body ): array {
		return self::request( 'POST', $path, $body );
	}

	/** @return array{ok:bool, status:int, data?:array, error:string} */
	private static function request( string $method, string $path, ?array $body ): array {
		$args = [
			'method'  => $method,
			'timeout' => 30,
			'headers' => [ 'x-goog-api-key' => self::key(), 'Content-Type' => 'application/json' ],
		];
		if ( $body !== null ) $args['body'] = wp_json_encode( $body );
		$resp = wp_remote_request( self::BASE . $path, $args );
		if ( is_wp_error( $resp ) ) return [ 'ok' => false, 'status' => 0, 'error' => $resp->get_error_message() ];
		$status = (int) wp_remote_retrieve_response_code( $resp );
		$data   = json_decode( (string) wp_remote_retrieve_body( $resp ), true );
		if ( $status < 200 || $status >= 300 ) {
			$msg = is_array( $data ) ? (string) ( $data['error']['message'] ?? 'HTTP ' . $status ) : 'HTTP ' . $status;
			return [ 'ok' => false, 'status' => $status, 'error' => AIA_Util::cut( $msg, 300 ) ];
		}
		return [ 'ok' => true, 'status' => $status, 'data' => is_array( $data ) ? $data : [], 'error' => '' ];
	}
}
