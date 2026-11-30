<?php
defined( 'ABSPATH' ) || exit;

/**
 * Case Library and customer photos for the iBird app (docs/IBIRD-APP-GUIDE.md §5).
 * Same auth as the other app routes. Staff photo analysis uses the daily "vision"
 * allowance; adding photos to a live case uses "embed".
 */
class AIA_Rest_Cases {

	public static function register_routes(): void {
		$staff = [ 'AIA_Rest_App', 'auth' ];
		$id    = '(?P<id>\d+)';

		register_rest_route( AIA_NS, '/app/cases', [
			[ 'methods' => 'GET',  'callback' => [ __CLASS__, 'list_cases' ],  'permission_callback' => $staff ],
			[ 'methods' => 'POST', 'callback' => [ __CLASS__, 'create_case' ], 'permission_callback' => $staff ],
		] );
		register_rest_route( AIA_NS, '/app/cases/' . $id, [
			[ 'methods' => 'GET',              'callback' => [ __CLASS__, 'get_case' ],    'permission_callback' => $staff ],
			[ 'methods' => 'POST, PUT, PATCH', 'callback' => [ __CLASS__, 'update_case' ], 'permission_callback' => $staff ],
			[ 'methods' => 'DELETE',           'callback' => [ __CLASS__, 'delete_case' ], 'permission_callback' => $staff ],
		] );
		register_rest_route( AIA_NS, '/app/cases/' . $id . '/photos', [
			'methods' => 'POST', 'callback' => [ __CLASS__, 'add_photo' ], 'permission_callback' => $staff,
		] );
		register_rest_route( AIA_NS, '/app/cases/' . $id . '/photos/(?P<mid>\d+)', [
			'methods' => 'DELETE', 'callback' => [ __CLASS__, 'delete_photo' ], 'permission_callback' => $staff,
		] );
		foreach ( [ 'analyze', 'discuss', 'finalize' ] as $step ) {
			register_rest_route( AIA_NS, '/app/cases/' . $id . '/' . $step, [
				'methods' => 'POST', 'callback' => [ __CLASS__, $step ], 'permission_callback' => $staff,
			] );
		}
		register_rest_route( AIA_NS, '/app/conversations/' . $id . '/save-case', [
			'methods' => 'POST', 'callback' => [ __CLASS__, 'save_case' ], 'permission_callback' => $staff,
		] );
		register_rest_route( AIA_NS, '/app/photos/' . $id, [
			'methods' => 'GET', 'callback' => [ __CLASS__, 'photo' ], 'permission_callback' => $staff,
		] );
	}

	private static function me(): int { return (int) get_current_user_id(); }

	private static function full( ?array $c ) {
		return $c ? new WP_REST_Response( AIA_Cases::row( $c, true ), 200 ) : new WP_Error( 'aiagent_not_found', 'Case not found.', [ 'status' => 404 ] );
	}

	public static function list_cases( WP_REST_Request $req ): WP_REST_Response {
		$rows = AIA_Cases::search( sanitize_text_field( (string) $req->get_param( 'q' ) ), (string) $req->get_param( 'status' ) );
		return new WP_REST_Response( array_map( function ( $c ) { return AIA_Cases::row( $c ); }, $rows ), 200 );
	}

	public static function get_case( WP_REST_Request $req ) {
		return self::full( AIA_Cases::get( (int) $req['id'] ) );
	}

	/** New draft case; optional first note (`note`) and any card fields. */
	public static function create_case( WP_REST_Request $req ) {
		$f = self::fields( $req );
		$f['status'] = 'draft';
		$c = AIA_Cases::save( 0, $f, self::me() );
		if ( is_wp_error( $c ) ) return $c;
		$note = AIA_Guard::clean_text( $req->get_param( 'note' ), 4000 );
		if ( $note !== '' ) AIA_Cases::add_note( (int) $c['id'], self::me(), 'note', $note );
		$res = self::full( AIA_Cases::get( (int) $c['id'] ) );
		$res->set_status( 201 );
		return $res;
	}

	public static function update_case( WP_REST_Request $req ) {
		$c = AIA_Cases::save( (int) $req['id'], self::fields( $req ), self::me() );
		return is_wp_error( $c ) ? $c : self::full( $c );
	}

	public static function delete_case( WP_REST_Request $req ) {
		return AIA_Cases::delete( (int) $req['id'] ) ? new WP_REST_Response( [ 'ok' => true ], 200 ) : new WP_Error( 'aiagent_not_found', 'Case not found.', [ 'status' => 404 ] );
	}

	private static function fields( WP_REST_Request $req ): array {
		$f = [];
		foreach ( AIA_Cases::FIELDS as $k ) if ( $req->has_param( $k ) ) $f[ $k ] = $req->get_param( $k );
		return $f;
	}

	public static function add_photo( WP_REST_Request $req ) {
		$file = AIA_Rest_Train::request_file( $req );
		if ( is_wp_error( $file ) ) return $file;
		$m = AIA_Cases::add_photo( (int) $req['id'], (string) $file['tmp_name'], (string) ( $file['name'] ?? 'photo.jpg' ), (string) $req->get_param( 'role' ) );
		return is_wp_error( $m ) ? $m : new WP_REST_Response( $m, 201 );
	}

	public static function delete_photo( WP_REST_Request $req ) {
		global $wpdb;
		$owner = (int) $wpdb->get_var( $wpdb->prepare( "SELECT case_id FROM {$wpdb->prefix}aiagent_case_media WHERE id = %d", (int) $req['mid'] ) );
		if ( $owner !== (int) $req['id'] ) return new WP_Error( 'aiagent_not_found', 'Photo not found.', [ 'status' => 404 ] );
		AIA_Cases::delete_media( (int) $req['mid'] );
		return new WP_REST_Response( [ 'ok' => true ], 200 );
	}

	public static function analyze( WP_REST_Request $req ) {
		$r = AIA_Cases::analyze( (int) $req['id'] );
		if ( is_wp_error( $r ) ) return $r;
		return new WP_REST_Response( [ 'analysis' => $r['analysis'], 'note' => $r['note'], 'case' => AIA_Cases::row( AIA_Cases::get( (int) $req['id'] ), true ) ], 200 );
	}

	/** `{text}` from staff; answers with the new notes (staff + AI). If the AI is unavailable, `error` explains and only the staff note is saved. */
	public static function discuss( WP_REST_Request $req ) {
		$text = AIA_Guard::clean_text( $req->get_param( 'text' ), 4000 );
		if ( $text === '' ) return new WP_Error( 'aiagent_empty', 'Write a message.', [ 'status' => 400 ] );
		$r = AIA_Cases::discuss( (int) $req['id'], self::me(), $text );
		return is_wp_error( $r ) ? $r : new WP_REST_Response( $r, 200 );
	}

	public static function finalize( WP_REST_Request $req ) {
		$c = AIA_Cases::finalize( (int) $req['id'], self::me() );
		return is_wp_error( $c ) ? $c : self::full( $c );
	}

	public static function save_case( WP_REST_Request $req ) {
		$c = AIA_Cases::from_conversation( (int) $req['id'], self::me() );
		if ( is_wp_error( $c ) ) return $c;
		$res = self::full( $c );
		$res->set_status( 201 );
		return $res;
	}

	/** A customer's chat photo for staff (use the app token header, or ?t=<token> in an image URL). */
	public static function photo( WP_REST_Request $req ) {
		$p = AIA_Photos::get( (int) $req['id'] );
		if ( ! $p ) return new WP_Error( 'aiagent_not_found', 'Photo not found.', [ 'status' => 404 ] );
		AIA_Photos::send( $p );
	}
}
