<?php
defined( 'ABSPATH' ) || exit;

/**
 * Routes for the iBird app and the wp-admin inbox (docs/APP-INTEGRATION.md).
 * Auth is iStock Suite's (`ISB_Rest::auth`): the app's existing token, or a logged-in
 * user who can manage WooCommerce (wp-admin, with the REST nonce).
 */
class AIA_Rest_App {

	public static function register_routes(): void {
		$staff = [ __CLASS__, 'auth' ];
		$admin = [ __CLASS__, 'auth_admin' ];
		$id    = '(?P<id>\d+)';

		register_rest_route( AIA_NS, '/app/conversations', [
			'methods' => 'GET', 'callback' => [ __CLASS__, 'list_conversations' ], 'permission_callback' => $staff,
		] );
		register_rest_route( AIA_NS, '/app/conversations/' . $id, [
			'methods' => 'GET', 'callback' => [ __CLASS__, 'get_conversation' ], 'permission_callback' => $staff,
		] );
		register_rest_route( AIA_NS, '/app/conversations/' . $id . '/messages', [
			'methods' => 'GET', 'callback' => [ __CLASS__, 'messages' ], 'permission_callback' => $staff,
		] );
		register_rest_route( AIA_NS, '/app/conversations/' . $id . '/reply', [
			'methods' => 'POST', 'callback' => [ __CLASS__, 'reply' ], 'permission_callback' => $staff,
		] );
		register_rest_route( AIA_NS, '/app/conversations/' . $id . '/release', [
			'methods' => 'POST', 'callback' => [ __CLASS__, 'release' ], 'permission_callback' => $staff,
		] );
		register_rest_route( AIA_NS, '/app/conversations/' . $id . '/close', [
			'methods' => 'POST', 'callback' => [ __CLASS__, 'close' ], 'permission_callback' => $staff,
		] );

		register_rest_route( AIA_NS, '/app/availability', [
			'methods' => 'GET', 'callback' => [ __CLASS__, 'availability' ], 'permission_callback' => $staff,
		] );
		register_rest_route( AIA_NS, '/app/availability/stop', [
			'methods' => 'POST', 'callback' => [ __CLASS__, 'stop' ], 'permission_callback' => $staff,
		] );
		register_rest_route( AIA_NS, '/app/availability/snooze', [
			'methods' => 'POST', 'callback' => [ __CLASS__, 'snooze' ], 'permission_callback' => $staff,
		] );
		register_rest_route( AIA_NS, '/app/availability/resume', [
			'methods' => 'POST', 'callback' => [ __CLASS__, 'resume' ], 'permission_callback' => $staff,
		] );
		register_rest_route( AIA_NS, '/app/duty', [
			'methods' => 'POST', 'callback' => [ __CLASS__, 'duty' ], 'permission_callback' => $staff,
		] );
		register_rest_route( AIA_NS, '/app/duty/mode', [
			'methods' => 'POST', 'callback' => [ __CLASS__, 'duty_mode' ], 'permission_callback' => $staff,
		] );
		register_rest_route( AIA_NS, '/app/availability/settings', [
			'methods' => 'POST', 'callback' => [ __CLASS__, 'save_settings' ], 'permission_callback' => $admin,
		] );
	}

	// ── Auth ────────────────────────────────────────────────────────────────

	/** @return true|WP_Error */
	public static function auth( WP_REST_Request $req ) {
		if ( class_exists( 'ISB_Rest' ) && method_exists( 'ISB_Rest', 'auth' ) ) {
			$ok = ( new ISB_Rest() )->auth( $req );
			return $ok === true ? true : ( is_wp_error( $ok ) ? $ok : new WP_Error( 'aiagent_forbidden', 'Authentication required.', [ 'status' => 401 ] ) );
		}
		return current_user_can( 'manage_woocommerce' ) ? true : new WP_Error( 'aiagent_forbidden', 'Authentication required.', [ 'status' => 401 ] );
	}

	/** @return true|WP_Error */
	public static function auth_admin( WP_REST_Request $req ) {
		$ok = self::auth( $req );
		if ( $ok !== true ) return $ok;
		return current_user_can( 'manage_options' ) ? true : new WP_Error( 'aiagent_forbidden', 'Only an administrator can change working hours.', [ 'status' => 403 ] );
	}

	private static function me(): int {
		return (int) get_current_user_id();
	}

	private static function conv( WP_REST_Request $req ) {
		$c = AIA_Conversations::get( (int) $req['id'] );
		return $c ?: new WP_Error( 'aiagent_not_found', 'Conversation not found.', [ 'status' => 404 ] );
	}

	// ── Conversations ───────────────────────────────────────────────────────

	public static function list_conversations( WP_REST_Request $req ): WP_REST_Response {
		$filter = (string) $req->get_param( 'filter' );
		if ( ! in_array( $filter, [ 'handoff', 'mine', 'all' ], true ) ) $filter = 'all';
		$rows = AIA_Conversations::list_for_app(
			$filter,
			sanitize_text_field( (string) $req->get_param( 'since' ) ),
			sanitize_text_field( (string) $req->get_param( 'q' ) ),
			self::me()
		);
		return new WP_REST_Response( $rows, 200 );
	}

	public static function get_conversation( WP_REST_Request $req ) {
		$c = self::conv( $req );
		if ( is_wp_error( $c ) ) return $c;
		$rows = AIA_Conversations::list_for_app( 'all', '', '', self::me(), (int) $c['id'] );
		return new WP_REST_Response( $rows[0] ?? AIA_Conversations::app_conversation( $c, self::me() ), 200 );
	}

	/** Messages after a message id; reading them marks the chat as read. */
	public static function messages( WP_REST_Request $req ) {
		$c = self::conv( $req );
		if ( is_wp_error( $c ) ) return $c;
		$rows = AIA_Conversations::messages( (int) $c['id'], max( 0, (int) $req->get_param( 'after' ) ), 500 );
		AIA_Conversations::mark_read( $c );
		return new WP_REST_Response( array_map( [ 'AIA_Conversations', 'app_message' ], $rows ), 200 );
	}

	public static function reply( WP_REST_Request $req ) {
		$c = self::conv( $req );
		if ( is_wp_error( $c ) ) return $c;
		$text = AIA_Guard::clean_text( $req->get_param( 'text' ), 4000 );
		if ( $text === '' ) return new WP_Error( 'aiagent_empty', 'Empty message.', [ 'status' => 400 ] );
		$uuid = (string) $req->get_param( 'client_uuid' );
		$uuid = preg_match( '/^[A-Za-z0-9\-]{8,64}$/', $uuid ) ? 's-' . substr( $uuid, 0, 62 ) : '';
		$res  = AIA_Conversations::staff_reply( $c, self::me(), $text, $uuid, (bool) $req->get_param( 'take_over' ) );
		return is_wp_error( $res ) ? $res : new WP_REST_Response( $res, 200 );
	}

	public static function release( WP_REST_Request $req ) {
		$c = self::conv( $req );
		if ( is_wp_error( $c ) ) return $c;
		$holder = (int) $c['assigned_user_id'];
		if ( $holder && $holder !== self::me() && ! current_user_can( 'manage_options' ) ) {
			return new WP_Error( 'aiagent_taken', 'Only the person handling this chat (or an admin) can release it.', [ 'status' => 409 ] );
		}
		if ( $holder ) AIA_Conversations::release( $c );
		return new WP_REST_Response( [ 'ok' => true ], 200 );
	}

	public static function close( WP_REST_Request $req ) {
		$c = self::conv( $req );
		if ( is_wp_error( $c ) ) return $c;
		$holder = (int) $c['assigned_user_id'];
		if ( $holder && $holder !== self::me() && ! current_user_can( 'manage_options' ) ) {
			return new WP_Error( 'aiagent_taken', 'Only the person handling this chat (or an admin) can close it.', [ 'status' => 409 ] );
		}
		if ( $c['status'] !== 'closed' ) AIA_Conversations::close( $c );
		return new WP_REST_Response( [ 'ok' => true ], 200 );
	}

	// ── Availability ────────────────────────────────────────────────────────

	public static function availability( WP_REST_Request $req ): WP_REST_Response {
		return new WP_REST_Response( AIA_Availability::describe( self::me() ), 200 );
	}

	public static function stop( WP_REST_Request $req ): WP_REST_Response {
		AIA_Availability::stop( self::me() );
		return self::availability( $req );
	}

	public static function snooze( WP_REST_Request $req ) {
		$end = AIA_Availability::snooze_end( [ 'minutes' => $req->get_param( 'minutes' ), 'until' => $req->get_param( 'until' ) ] );
		if ( is_wp_error( $end ) ) return $end;
		AIA_Availability::snooze( self::me(), (int) $end );
		return self::availability( $req );
	}

	public static function resume( WP_REST_Request $req ): WP_REST_Response {
		AIA_Availability::resume( self::me() );
		return self::availability( $req );
	}

	/**
	 * On-duty switch for the caller. With iStock push set up, a registered phone is required.
	 * `source` (optional): "admin" (wp-admin Inbox, skips the phone check), "focus", "shortcut" — logged.
	 */
	public static function duty( WP_REST_Request $req ) {
		$on     = filter_var( $req->get_param( 'on' ), FILTER_VALIDATE_BOOLEAN );
		$source = sanitize_key( (string) $req->get_param( 'source' ) );
		if ( $on && ( $e = self::need_device( $source ) ) ) return $e;
		AIA_Availability::set_duty( self::me(), $on, $source );
		return self::availability( $req );
	}

	/**
	 * `{mode: "manual"|"shop"|"mine", hours?: {sat: [["09:00","17:00"]], …}, combine?: bool}` — how the
	 * caller's duty is decided. `combine`: in an automatic mode, the phone (Focus / Shortcuts) must also agree.
	 */
	public static function duty_mode( WP_REST_Request $req ) {
		$mode = (string) $req->get_param( 'mode' );
		if ( ! in_array( $mode, AIA_Availability::MODES, true ) ) {
			return new WP_Error( 'aiagent_bad_mode', 'mode must be manual, shop or mine.', [ 'status' => 400 ] );
		}
		$hours = null;
		if ( $req->get_param( 'hours' ) !== null ) {
			$hours = AIA_Availability::clean_schedule( $req->get_param( 'hours' ) );
			if ( is_wp_error( $hours ) ) return $hours;
		}
		if ( $mode === 'mine' && ! array_filter( $hours ?? AIA_Availability::duty_hours( self::me() ) ) ) {
			return new WP_Error( 'aiagent_no_hours', 'Add at least one shift to your hours.', [ 'status' => 400 ] );
		}
		if ( $mode !== 'manual' && ( $e = self::need_device( '' ) ) ) return $e;
		$combine = $req->get_param( 'combine' );
		AIA_Availability::set_duty_mode( self::me(), $mode, $hours, $combine === null ? null : filter_var( $combine, FILTER_VALIDATE_BOOLEAN ) );
		return self::availability( $req );
	}

	private static function need_device( string $source ): ?WP_Error {
		if ( $source !== 'admin' && AIA_Availability::push_ready() && AIA_Availability::has_device( self::me() ) === false ) {
			return new WP_Error( 'aiagent_no_device', 'Allow notifications in the iBird app on this phone first, so you get hand-off alerts.', [ 'status' => 409 ] );
		}
		return null;
	}

	public static function save_settings( WP_REST_Request $req ) {
		$schedule = null; $holidays = null;
		if ( $req->get_param( 'schedule' ) !== null ) {
			$schedule = AIA_Availability::clean_schedule( $req->get_param( 'schedule' ) );
			if ( is_wp_error( $schedule ) ) return $schedule;
		}
		if ( $req->get_param( 'holidays' ) !== null ) {
			$holidays = AIA_Availability::clean_holidays( $req->get_param( 'holidays' ) );
			if ( is_wp_error( $holidays ) ) return $holidays;
		}
		if ( $schedule !== null || $holidays !== null ) AIA_Availability::save_hours( self::me(), $schedule, $holidays );

		$set = [];
		if ( $req->get_param( 'wait_minutes' ) !== null ) $set['wait_minutes'] = max( 1, min( 60, (int) $req->get_param( 'wait_minutes' ) ) );
		if ( $req->get_param( 'whatsapp_number' ) !== null ) $set['whatsapp_number'] = AIA_Util::digits( (string) $req->get_param( 'whatsapp_number' ) );
		if ( $set ) AIA_Settings::update( $set );
		return self::availability( $req );
	}
}
