<?php
defined( 'ABSPATH' ) || exit;

/**
 * Training and management from the iBird iPhone app (docs/APP-INTEGRATION.md §5–6).
 * Same auth as the other app routes (iStock Suite token, or wp-admin cookie + nonce).
 * Saving settings needs an administrator; everything else any staff member.
 *
 * GET routes answer with an ETag / X-Ibird-Hash (304 when the phone already has it),
 * using iStock Suite's helper when present, like the app's other screens.
 */
class AIA_Rest_Train {

	const DISMISSED = 'aia_dismissed';

	public static function register_routes(): void {
		$staff = [ 'AIA_Rest_App', 'auth' ];
		$admin = [ 'AIA_Rest_App', 'auth_admin' ];
		$id    = '(?P<id>\d+)';

		register_rest_route( AIA_NS, '/app/answers', [
			[ 'methods' => 'GET',  'callback' => [ __CLASS__, 'list_answers' ], 'permission_callback' => $staff ],
			[ 'methods' => 'POST', 'callback' => [ __CLASS__, 'create_answer' ], 'permission_callback' => $staff ],
		] );
		register_rest_route( AIA_NS, '/app/answers/from-message', [
			'methods' => 'POST', 'callback' => [ __CLASS__, 'from_message' ], 'permission_callback' => $staff,
		] );
		register_rest_route( AIA_NS, '/app/answers/' . $id, [
			[ 'methods' => 'GET',             'callback' => [ __CLASS__, 'get_answer' ],    'permission_callback' => $staff ],
			[ 'methods' => 'POST, PUT, PATCH', 'callback' => [ __CLASS__, 'update_answer' ], 'permission_callback' => $staff ],
			[ 'methods' => 'DELETE',          'callback' => [ __CLASS__, 'delete_answer' ], 'permission_callback' => $staff ],
		] );
		register_rest_route( AIA_NS, '/app/answers/' . $id . '/photo', [
			[ 'methods' => 'POST',   'callback' => [ __CLASS__, 'upload_photo' ], 'permission_callback' => $staff ],
			[ 'methods' => 'DELETE', 'callback' => [ __CLASS__, 'delete_photo' ], 'permission_callback' => $staff ],
		] );
		register_rest_route( AIA_NS, '/app/teach/unanswered', [
			'methods' => 'GET', 'callback' => [ __CLASS__, 'unanswered' ], 'permission_callback' => $staff,
		] );
		register_rest_route( AIA_NS, '/app/teach/dismiss', [
			'methods' => 'POST', 'callback' => [ __CLASS__, 'dismiss' ], 'permission_callback' => $staff,
		] );
		register_rest_route( AIA_NS, '/app/test', [
			'methods' => 'POST', 'callback' => [ __CLASS__, 'test' ], 'permission_callback' => $staff,
		] );
		register_rest_route( AIA_NS, '/app/settings', [
			[ 'methods' => 'GET',  'callback' => [ __CLASS__, 'get_settings' ],  'permission_callback' => $staff ],
			[ 'methods' => 'POST', 'callback' => [ __CLASS__, 'save_settings' ], 'permission_callback' => $admin ],
		] );
		register_rest_route( AIA_NS, '/app/stats', [
			'methods' => 'GET', 'callback' => [ __CLASS__, 'stats' ], 'permission_callback' => $staff,
		] );
		register_rest_route( AIA_NS, '/app/notes', [
			[ 'methods' => 'GET',  'callback' => [ __CLASS__, 'list_notes' ],  'permission_callback' => $staff ],
			[ 'methods' => 'POST', 'callback' => [ __CLASS__, 'create_note' ], 'permission_callback' => $staff ],
		] );
		register_rest_route( AIA_NS, '/app/notes/' . $id, [
			[ 'methods' => 'GET',              'callback' => [ __CLASS__, 'get_note' ],    'permission_callback' => $staff ],
			[ 'methods' => 'POST, PUT, PATCH', 'callback' => [ __CLASS__, 'update_note' ], 'permission_callback' => $staff ],
			[ 'methods' => 'DELETE',           'callback' => [ __CLASS__, 'delete_note' ], 'permission_callback' => $staff ],
		] );
		register_rest_route( AIA_NS, '/app/knowledge', [
			[ 'methods' => 'GET',  'callback' => [ __CLASS__, 'knowledge_status' ],  'permission_callback' => $staff ],
			[ 'methods' => 'POST', 'callback' => [ __CLASS__, 'knowledge_rebuild' ], 'permission_callback' => $admin ],
		] );
		register_rest_route( AIA_NS, '/app/update', [
			[ 'methods' => 'GET',  'callback' => [ __CLASS__, 'update_status' ], 'permission_callback' => $staff ],
			[ 'methods' => 'POST', 'callback' => [ __CLASS__, 'update_now' ],    'permission_callback' => $admin ],
		] );
		// {on: true|false}: install new releases automatically (same switch as wp-admin → Updates).
		register_rest_route( AIA_NS, '/app/update/auto', [
			'methods' => 'POST', 'callback' => [ __CLASS__, 'update_auto' ], 'permission_callback' => $admin,
		] );
	}

	// ── Knowledge notes + index ─────────────────────────────────────────────

	const NOTE_FIELDS = [ 'title', 'body_en', 'body_ar', 'link_url', 'product_id', 'product_ids', 'status' ];

	private static function note_fields( WP_REST_Request $req ): array {
		$f = [];
		foreach ( self::NOTE_FIELDS as $k ) if ( $req->has_param( $k ) ) $f[ $k ] = $req->get_param( $k );
		return $f;
	}

	public static function list_notes( WP_REST_Request $req ): WP_REST_Response {
		return self::etag( $req, AIA_Knowledge::notes( sanitize_text_field( (string) $req->get_param( 'q' ) ) ) );
	}

	public static function get_note( WP_REST_Request $req ) {
		$n = AIA_Knowledge::get_note( (int) $req['id'] );
		return $n ? self::etag( $req, AIA_Knowledge::note_row( $n ) ) : new WP_Error( 'aiagent_not_found', 'Note not found.', [ 'status' => 404 ] );
	}

	public static function create_note( WP_REST_Request $req ) {
		$r = AIA_Knowledge::save_note( 0, self::note_fields( $req ), self::me() );
		return is_wp_error( $r ) ? $r : new WP_REST_Response( AIA_Knowledge::note_row( $r ), 201 );
	}

	public static function update_note( WP_REST_Request $req ) {
		$r = AIA_Knowledge::save_note( (int) $req['id'], self::note_fields( $req ), self::me() );
		return is_wp_error( $r ) ? $r : new WP_REST_Response( AIA_Knowledge::note_row( $r ), 200 );
	}

	public static function delete_note( WP_REST_Request $req ) {
		return AIA_Knowledge::delete_note( (int) $req['id'] ) ? new WP_REST_Response( [ 'ok' => true ], 200 ) : new WP_Error( 'aiagent_not_found', 'Note not found.', [ 'status' => 404 ] );
	}

	public static function knowledge_status( WP_REST_Request $req ): WP_REST_Response {
		return new WP_REST_Response( AIA_Knowledge::status() + [ 'ai' => self::ai_status() ], 200 );
	}

	public static function knowledge_rebuild( WP_REST_Request $req ): WP_REST_Response {
		AIA_Knowledge::start_rebuild();
		return new WP_REST_Response( AIA_Knowledge::status(), 200 );
	}

	public static function ai_status(): array {
		return [
			'enabled'    => (bool) AIA_Settings::get( 'ai_enabled' ),
			'key_set'    => AIA_Gemini::configured(),
			'key_in_config' => defined( 'AIAGENT_GEMINI_KEY' ) && AIAGENT_GEMINI_KEY,
			'models'     => [ 'chat' => AIA_Gemini::model( 'chat' ), 'vision' => AIA_Gemini::model( 'vision' ), 'embed' => AIA_Gemini::model( 'embed' ) ],
			'quota'      => AIA_Quota::status(),
		];
	}

	// ── Plugin updates ──────────────────────────────────────────────────────

	/** Installed vs latest GitHub release. `?fresh=1` asks GitHub now instead of the 6-hour cache. */
	public static function update_status( WP_REST_Request $req ): WP_REST_Response {
		$s = AIA_Updater::status( (bool) $req->get_param( 'fresh' ) );
		$s['can_update'] = AIA_Updater::can_update();
		return new WP_REST_Response( $s, 200 );
	}

	public static function update_auto( WP_REST_Request $req ): WP_REST_Response {
		AIA_Settings::update( [ 'auto_update' => filter_var( $req->get_param( 'on' ), FILTER_VALIDATE_BOOLEAN ) ? 1 : 0 ] );
		return self::update_status( $req );
	}

	public static function update_now( WP_REST_Request $req ): WP_REST_Response {
		$r = AIA_Updater::update_now();
		return new WP_REST_Response( $r, $r['success'] ? 200 : 500 );
	}

	private static function me(): int { return (int) get_current_user_id(); }

	private static function etag( WP_REST_Request $req, $data ): WP_REST_Response {
		if ( class_exists( 'ISB_App_Summary' ) && method_exists( 'ISB_App_Summary', 'etag_response' ) ) {
			return ISB_App_Summary::etag_response( $req, $data );
		}
		$res = new WP_REST_Response( $data, 200 );
		$tag = '"' . md5( wp_json_encode( $data ) ) . '"';
		$res->header( 'ETag', $tag );
		$res->header( 'X-Ibird-Hash', $tag );
		return $res;
	}

	// ── Answers ─────────────────────────────────────────────────────────────

	public static function list_answers( WP_REST_Request $req ): WP_REST_Response {
		$page = max( 1, (int) $req->get_param( 'page' ) );
		$per  = max( 1, min( 100, (int) ( $req->get_param( 'per_page' ) ?: 50 ) ) );
		$r    = AIA_Answers::search( sanitize_text_field( (string) $req->get_param( 'q' ) ), (string) $req->get_param( 'status' ), $page, $per );
		return self::etag( $req, [
			'items' => array_map( [ 'AIA_Answers', 'app_row' ], $r['rows'] ),
			'total' => $r['total'],
			'page'  => $page,
			'pages' => (int) ceil( $r['total'] / $per ),
		] );
	}

	public static function get_answer( WP_REST_Request $req ) {
		$a = AIA_Answers::get( (int) $req['id'] );
		return $a ? self::etag( $req, AIA_Answers::app_row( $a ) ) : new WP_Error( 'aiagent_not_found', 'Answer not found.', [ 'status' => 404 ] );
	}

	public static function create_answer( WP_REST_Request $req ) {
		$r = AIA_Answers::save( 0, self::fields( $req ), self::me() );
		return is_wp_error( $r ) ? $r : new WP_REST_Response( AIA_Answers::app_row( $r ), 201 );
	}

	public static function update_answer( WP_REST_Request $req ) {
		$r = AIA_Answers::save( (int) $req['id'], self::fields( $req ), self::me() );
		return is_wp_error( $r ) ? $r : new WP_REST_Response( AIA_Answers::app_row( $r ), 200 );
	}

	public static function delete_answer( WP_REST_Request $req ) {
		return AIA_Answers::delete( (int) $req['id'] )
			? new WP_REST_Response( [ 'ok' => true ], 200 )
			: new WP_Error( 'aiagent_not_found', 'Answer not found.', [ 'status' => 404 ] );
	}

	/** Only the fields actually sent are changed (partial updates). */
	private static function fields( WP_REST_Request $req ): array {
		$f = [];
		foreach ( [ 'question_en', 'question_ar', 'answer_en', 'answer_ar', 'link_url', 'product_id', 'product_ids', 'status' ] as $k ) {
			if ( $req->has_param( $k ) ) $f[ $k ] = $req->get_param( $k );
		}
		return $f;
	}

	/**
	 * Photo from the phone: multipart field "photo", or the raw image as the request body
	 * (Content-Type image/jpeg|png|webp).
	 */
	public static function upload_photo( WP_REST_Request $req ) {
		$file = self::request_file( $req );
		if ( is_wp_error( $file ) ) return $file;
		$r = AIA_Answers::set_photo( (int) $req['id'], $file, self::me() );
		return is_wp_error( $r ) ? $r : new WP_REST_Response( AIA_Answers::app_row( $r ), 200 );
	}

	/**
	 * A photo sent by the app: multipart field "photo", or the raw image as the body
	 * (Content-Type image/jpeg|png|webp). @return array|WP_Error $_FILES-style array
	 */
	public static function request_file( WP_REST_Request $req ) {
		$file = $req->get_file_params()['photo'] ?? null;
		if ( $file ) return $file;
		$ctype = $req->get_content_type();
		$ct    = strtolower( (string) ( $ctype['value'] ?? '' ) );
		$body  = $req->get_body();
		$ext   = [ 'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp' ][ $ct ] ?? '';
		if ( $ext === '' || $body === '' ) return new WP_Error( 'aiagent_upload', 'Send the photo as multipart field "photo" or as an image body.', [ 'status' => 400 ] );
		require_once ABSPATH . 'wp-admin/includes/file.php'; // wp_tempnam() isn't loaded on REST requests
		$tmp = wp_tempnam( 'aiagent-photo.' . $ext );
		file_put_contents( $tmp, $body ); // phpcs:ignore
		return [ 'name' => 'photo.' . $ext, 'type' => $ct, 'tmp_name' => $tmp, 'error' => 0, 'size' => strlen( $body ) ];
	}

	public static function delete_photo( WP_REST_Request $req ) {
		$r = AIA_Answers::remove_photo( (int) $req['id'], self::me() );
		return $r ? new WP_REST_Response( AIA_Answers::app_row( $r ), 200 ) : new WP_Error( 'aiagent_not_found', 'Answer not found.', [ 'status' => 404 ] );
	}

	/**
	 * "Save as answer" on a staff reply in a chat: a draft whose question is the customer's
	 * message before it, and whose answer is the staff reply, in the chat's language.
	 */
	public static function from_message( WP_REST_Request $req ) {
		global $wpdb;
		$tm  = $wpdb->prefix . 'aia_messages';
		$msg = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$tm} WHERE id = %d", (int) $req->get_param( 'message_id' ) ), ARRAY_A );
		if ( ! $msg || $msg['sender'] !== 'staff' ) return new WP_Error( 'aiagent_bad_message', 'Pick one of the team’s replies.', [ 'status' => 400 ] );
		$c = AIA_Conversations::get( (int) $msg['conversation_id'] );
		if ( ! $c ) return new WP_Error( 'aiagent_not_found', 'Conversation not found.', [ 'status' => 404 ] );

		$questions = $wpdb->get_col( $wpdb->prepare(
			"SELECT text FROM {$tm} WHERE conversation_id = %d AND sender = 'customer' AND id < %d ORDER BY id DESC LIMIT 5",
			(int) $c['id'], (int) $msg['id']
		) );
		$question = '';
		foreach ( (array) $questions as $q ) {
			// Skip warranty/order form entries ("🛡 IBX-0007 · •••• 4444").
			if ( preg_match( '/^(?:🛡|📦)/u', (string) $q ) ) continue;
			$question = AIA_Util::cut( (string) $q, 250 );
			break;
		}
		$lang = AIA_Util::lang( $c['lang'] );
		$r = AIA_Answers::save( 0, [
			'status'                 => 'draft',
			'question_' . $lang      => $question !== '' ? $question : '…',
			'answer_' . $lang        => (string) $msg['text'],
			'source_conversation_id' => (int) $c['id'],
		], self::me() );
		return is_wp_error( $r ) ? $r : new WP_REST_Response( AIA_Answers::app_row( $r ), 201 );
	}

	// ── To teach ────────────────────────────────────────────────────────────

	/**
	 * Customer questions the assistant couldn't answer, grouped by wording, most frequent
	 * first. Questions a live answer now covers drop off by themselves; dismissed ones too.
	 */
	public static function unanswered( WP_REST_Request $req ): WP_REST_Response {
		global $wpdb;
		$days = max( 1, min( 180, (int) ( $req->get_param( 'days' ) ?: 30 ) ) );
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT m.id, m.conversation_id, m.text, m.created_at, c.lang
			   FROM {$wpdb->prefix}aia_messages m
			   JOIN {$wpdb->prefix}aia_conversations c ON c.id = m.conversation_id
			  WHERE m.sender = 'customer' AND m.layer = 'unanswered' AND m.created_at >= %s
			  ORDER BY m.id DESC LIMIT 1000",
			gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS )
		), ARRAY_A );

		$dismissed = array_flip( (array) get_option( self::DISMISSED, [] ) );
		$groups = [];
		foreach ( (array) $rows as $r ) {
			$tok = AIA_Answers::tokens( (string) $r['text'] );
			if ( ! $tok ) continue;
			sort( $tok );
			$key = substr( md5( implode( ' ', $tok ) ), 0, 16 );
			if ( isset( $dismissed[ $key ] ) ) continue;
			if ( ! isset( $groups[ $key ] ) ) {
				$groups[ $key ] = [ 'key' => $key, 'text' => (string) $r['text'], 'lang' => (string) $r['lang'], 'count' => 0,
					'last_at' => AIA_Util::iso_db( $r['created_at'] ), 'conversation_id' => (int) $r['conversation_id'], 'message_id' => (int) $r['id'] ];
			}
			$groups[ $key ]['count']++;
		}
		$out = [];
		foreach ( $groups as $g ) {
			if ( AIA_Answers::match( $g['text'] )['strong'] ) continue; // already taught
			$out[] = $g;
		}
		usort( $out, function ( $a, $b ) { return $b['count'] <=> $a['count'] ?: strcmp( $b['last_at'], $a['last_at'] ); } );
		return self::etag( $req, array_slice( $out, 0, 50 ) );
	}

	public static function dismiss( WP_REST_Request $req ): WP_REST_Response {
		$key = preg_replace( '/[^a-f0-9]/', '', (string) $req->get_param( 'key' ) );
		if ( $key !== '' ) {
			$list   = (array) get_option( self::DISMISSED, [] );
			$list[] = $key;
			update_option( self::DISMISSED, array_slice( array_values( array_unique( $list ) ), -500 ), false );
		}
		return new WP_REST_Response( [ 'ok' => true ], 200 );
	}

	// ── Test ────────────────────────────────────────────────────────────────

	/** What a customer would get for this message right now. Nothing is saved. */
	public static function test( WP_REST_Request $req ) {
		$text = AIA_Guard::clean_text( $req->get_param( 'text' ) );
		if ( $text === '' ) return new WP_Error( 'aiagent_empty', 'Type a question to test.', [ 'status' => 400 ] );
		$lang = AIA_Util::lang( $req->get_param( 'lang' ) );
		$use_ai = $req->get_param( 'use_ai' ) === null ? true : filter_var( $req->get_param( 'use_ai' ), FILTER_VALIDATE_BOOLEAN );
		$d    = AIA_Rest_Widget::decide( null, $text, (string) $req->get_param( 'intent' ), $lang, false, $use_ai, absint( $req->get_param( 'product_id' ) ) );

		$m = AIA_Answers::match( $text );
		$candidates = [];
		if ( $m['best'] ) {
			$candidates[] = [ 'id' => (int) $m['best']['id'], 'question' => AIA_Answers::title( $m['best'], $lang ), 'score' => $m['score'] ];
			foreach ( $m['close'] as $cl ) {
				if ( $cl['id'] === (int) $m['best']['id'] ) continue;
				$a = AIA_Answers::get( $cl['id'] );
				if ( $a ) $candidates[] = [ 'id' => (int) $a['id'], 'question' => AIA_Answers::title( $a, $lang ), 'score' => $cl['score'] ];
			}
		}
		return new WP_REST_Response( [
			'layer'      => $d['layer'],
			'text'       => $d['text'],
			'payload'    => $d['payload'],
			'unanswered' => $d['unanswered'],
			'answer_id'  => (int) ( $d['answer_id'] ?? 0 ),
			'candidates' => $candidates,
			'thresholds' => [ 'send' => (int) AIA_Settings::get( 'match_high' ), 'suggest' => (int) AIA_Settings::get( 'match_low' ) ],
			'ai'         => $d['debug']['ai'] ?? null,
		], 200 );
	}

	// ── Settings ────────────────────────────────────────────────────────────

	const APP_SETTINGS = [ 'enabled', 'brand_name', 'greeting_en', 'greeting_ar', 'offline_en', 'offline_ar', 'whatsapp_number',
		'wait_minutes', 'notify_email', 'synonyms', 'match_high', 'match_low', 'hide_on_checkout',
		'ai_enabled', 'ai_rules', 'ai_limit_chat', 'ai_limit_vision', 'ai_limit_embed', 'ai_visitor_day', 'ai_reserved_pct',
		'ai_model_chat', 'ai_model_vision', 'ai_model_embed', 'case_match', 'photo_days' ];

	public static function get_settings( WP_REST_Request $req ): WP_REST_Response {
		$s   = AIA_Settings::all();
		$out = [];
		foreach ( self::APP_SETTINGS as $k ) $out[ $k ] = $s[ $k ];
		$out['defaults'] = [
			'greeting_en' => AIA_I18n::t( 'greeting', 'en' ), 'greeting_ar' => AIA_I18n::t( 'greeting', 'ar' ),
			'offline_en'  => AIA_I18n::t( 'offline_hint', 'en' ), 'offline_ar' => AIA_I18n::t( 'offline_hint', 'ar' ),
		];
		$out['ai']         = self::ai_status();
		$out['can_edit']   = current_user_can( 'manage_options' );
		$out['warranty']   = AIA_Warranty::available();
		$out['push_ready'] = AIA_Availability::push_ready();
		return self::etag( $req, $out );
	}

	public static function save_settings( WP_REST_Request $req ) {
		$set = [];
		foreach ( self::APP_SETTINGS as $k ) {
			if ( ! $req->has_param( $k ) ) continue;
			$v = $req->get_param( $k );
			switch ( $k ) {
				case 'enabled': case 'hide_on_checkout': case 'ai_enabled': $set[ $k ] = filter_var( $v, FILTER_VALIDATE_BOOLEAN ) ? 1 : 0; break;
				case 'ai_limit_chat': case 'ai_limit_embed': $set[ $k ] = max( 0, min( 5000, (int) $v ) ); break;
				case 'ai_limit_vision': case 'ai_visitor_day': $set[ $k ] = max( 0, min( 1000, (int) $v ) ); break;
				case 'ai_reserved_pct': $set[ $k ] = max( 0, min( 90, (int) $v ) ); break;
				case 'case_match':      $set[ $k ] = max( 40, min( 99, (int) $v ) ); break;
				case 'photo_days':      $set[ $k ] = max( 1, min( 365, (int) $v ) ); break;
				case 'ai_model_chat': case 'ai_model_vision': case 'ai_model_embed':
					$set[ $k ] = preg_replace( '/[^A-Za-z0-9.\-_\/]/', '', (string) $v ) ?: AIA_Settings::defaults()[ $k ]; break;
				case 'whatsapp_number': $set[ $k ] = AIA_Util::digits( (string) $v ); break;
				case 'wait_minutes':    $set[ $k ] = max( 1, min( 60, (int) $v ) ); break;
				case 'match_high':      $set[ $k ] = max( 20, min( 100, (int) $v ) ); break;
				case 'match_low':       $set[ $k ] = max( 10, min( 100, (int) $v ) ); break;
				case 'notify_email':    $set[ $k ] = sanitize_email( (string) $v ); break;
				case 'brand_name':      $set[ $k ] = sanitize_text_field( (string) $v ); break;
				default:                $set[ $k ] = sanitize_textarea_field( (string) $v );
			}
		}
		if ( $req->has_param( 'gemini_key' ) ) {
			// Write-only: never returned. Empty string removes it.
			$key = trim( sanitize_text_field( (string) $req->get_param( 'gemini_key' ) ) );
			if ( $key === '' ) delete_option( 'aia_gemini_key' ); else update_option( 'aia_gemini_key', $key, false );
			delete_option( 'aia_no_thinking_cfg' );
		}
		if ( isset( $set['match_high'], $set['match_low'] ) && $set['match_low'] > $set['match_high'] ) {
			return new WP_Error( 'aiagent_bad_setting', '"Suggest" must be lower than "send".', [ 'status' => 400 ] );
		}
		AIA_Settings::update( $set );
		return self::get_settings( $req );
	}

	// ── Stats ───────────────────────────────────────────────────────────────

	public static function stats( WP_REST_Request $req ): WP_REST_Response {
		global $wpdb;
		$days  = max( 1, min( 90, (int) ( $req->get_param( 'days' ) ?: 7 ) ) );
		$since = gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS );
		$tm = $wpdb->prefix . 'aia_messages'; $tc = $wpdb->prefix . 'aia_conversations'; $ta = $wpdb->prefix . 'aia_answers';

		$layers = [];
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT layer, COUNT(*) n FROM {$tm} WHERE sender = 'ai' AND created_at >= %s GROUP BY layer", $since ), ARRAY_A ) as $r ) {
			$layers[ $r['layer'] ] = (int) $r['n'];
		}
		$top = [];
		foreach ( (array) $wpdb->get_results( "SELECT * FROM {$ta} WHERE status = 'live' AND uses > 0 ORDER BY uses DESC LIMIT 5", ARRAY_A ) as $a ) { // phpcs:ignore
			$top[] = [ 'id' => (int) $a['id'], 'question' => AIA_Answers::title( $a, 'en' ) ?: AIA_Answers::title( $a, 'ar' ), 'uses' => (int) $a['uses'] ];
		}
		return self::etag( $req, [
			'days'              => $days,
			'chats'             => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$tc} WHERE created_at >= %s", $since ) ),
			'customer_messages' => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$tm} WHERE sender = 'customer' AND created_at >= %s", $since ) ),
			'handoffs'          => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$tc} WHERE handoff_at >= %s", $since ) ),
			'unanswered'        => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$tm} WHERE sender = 'customer' AND layer = 'unanswered' AND created_at >= %s", $since ) ),
			'replies_by_layer'  => $layers,
			'answers_live'      => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$ta} WHERE status = 'live'" ), // phpcs:ignore
			'answers_draft'     => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$ta} WHERE status = 'draft'" ), // phpcs:ignore
			'top_answers'       => $top,
		] );
	}
}
