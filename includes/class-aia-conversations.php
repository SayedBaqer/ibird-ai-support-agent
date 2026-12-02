<?php
defined( 'ABSPATH' ) || exit;

/**
 * Conversations and messages, hand-off to staff, and the push events iStock Suite
 * listens to (`aiagent_handoff`, `aiagent_customer_message`, see docs/APP-INTEGRATION.md).
 *
 * Status: ai → handoff → closed. A closed chat goes back to `ai` when the customer
 * writes again. Senders: customer, ai, staff, system.
 */
class AIA_Conversations {

	const LEFT_AFTER = 120; // seconds without a widget check-in = customer left

	public static function init(): void {
		add_action( 'aia_daily_cleanup', [ __CLASS__, 'cleanup' ] );
		add_action( 'aia_daily_cleanup', [ 'AIA_Photos', 'cleanup' ], 20 );
	}

	private static function t(): string { global $wpdb; return $wpdb->prefix . 'aia_conversations'; }
	private static function tm(): string { global $wpdb; return $wpdb->prefix . 'aia_messages'; }

	// ── Read / write ────────────────────────────────────────────────────────

	public static function create( string $lang, string $page_url ): array {
		global $wpdb;
		$now = AIA_Util::now_db();
		$wpdb->insert( self::t(), [
			'public_key' => bin2hex( random_bytes( 16 ) ),
			'lang'       => AIA_Util::lang( $lang ),
			'page_url'   => esc_url_raw( substr( $page_url, 0, 255 ) ),
			'ip_hash'    => AIA_Guard::ip_hash(),
			'created_at' => $now,
			'updated_at' => $now,
			'last_seen_at' => $now,
		] );
		$id = (int) $wpdb->insert_id;
		$wpdb->update( self::t(), [ 'ref' => 'S-' . ( 1000 + $id ) ], [ 'id' => $id ] );
		return self::get( $id );
	}

	public static function get( int $id ): ?array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::t() . ' WHERE id = %d', $id ), ARRAY_A );
		return $row ?: null;
	}

	public static function by_key( string $key ): ?array {
		if ( ! preg_match( '/^[a-f0-9]{32}$/', $key ) ) return null;
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::t() . ' WHERE public_key = %s', $key ), ARRAY_A );
		return $row ?: null;
	}

	public static function update( int $id, array $fields, bool $touch = true ): void {
		global $wpdb;
		if ( $touch ) $fields['updated_at'] = AIA_Util::now_db();
		$wpdb->update( self::t(), $fields, [ 'id' => $id ] );
	}

	/** Widget check-in; written at most every 30 s to keep polling cheap. */
	public static function seen( array $c ): void {
		$last = $c['last_seen_at'] ? strtotime( $c['last_seen_at'] . ' UTC' ) : 0;
		if ( time() - $last >= 30 ) self::update( (int) $c['id'], [ 'last_seen_at' => AIA_Util::now_db() ], false );
	}

	/**
	 * Adds a message and bumps the conversation. A repeated client_uuid returns the
	 * existing message id instead of saving twice (offline outbox retries).
	 */
	public static function add_message( int $conv_id, string $sender, string $text, array $payload = [], string $layer = '', int $staff_user_id = 0, string $client_uuid = '' ): int {
		global $wpdb;
		if ( $client_uuid !== '' ) {
			$existing = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . self::tm() . ' WHERE client_uuid = %s', $client_uuid ) );
			if ( $existing ) return $existing;
		}
		$wpdb->insert( self::tm(), [
			'conversation_id' => $conv_id,
			'sender'          => $sender,
			'staff_user_id'   => $staff_user_id,
			'text'            => $text,
			'payload'         => $payload ? wp_json_encode( $payload ) : null,
			'layer'           => $layer,
			'client_uuid'     => $client_uuid !== '' ? $client_uuid : null,
			'created_at'      => AIA_Util::now_db(),
		] );
		$id = (int) $wpdb->insert_id;
		self::update( $conv_id, [] );
		return $id;
	}

	public static function set_layer( int $message_id, string $layer ): void {
		global $wpdb;
		$wpdb->update( self::tm(), [ 'layer' => $layer ], [ 'id' => $message_id ] );
	}

	public static function uuid_exists( string $client_uuid ): bool {
		if ( $client_uuid === '' ) return false;
		global $wpdb;
		return (bool) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . self::tm() . ' WHERE client_uuid = %s', $client_uuid ) );
	}

	public static function messages( int $conv_id, int $after = 0, int $limit = 200 ): array {
		global $wpdb;
		return (array) $wpdb->get_results( $wpdb->prepare(
			'SELECT * FROM ' . self::tm() . ' WHERE conversation_id = %d AND id > %d ORDER BY id ASC LIMIT %d',
			$conv_id, $after, $limit
		), ARRAY_A );
	}

	public static function last_customer_text( int $conv_id ): string {
		global $wpdb;
		return (string) $wpdb->get_var( $wpdb->prepare(
			'SELECT text FROM ' . self::tm() . " WHERE conversation_id = %d AND sender = 'customer' AND text <> '' ORDER BY id DESC LIMIT 1",
			$conv_id
		) );
	}

	private static function staff_first_name( int $user_id ): string {
		$u = $user_id ? get_userdata( $user_id ) : null;
		if ( ! $u ) return '';
		$first = trim( (string) $u->first_name );
		return $first !== '' ? $first : (string) $u->display_name;
	}

	/** Message as the website widget sees it (staff shown by first name only). */
	public static function public_message( array $m ): array {
		return [
			'id'      => (int) $m['id'],
			'from'    => $m['sender'],
			'name'    => $m['sender'] === 'staff' ? self::staff_first_name( (int) $m['staff_user_id'] ) : '',
			'text'    => (string) $m['text'],
			'payload' => $m['payload'] ? json_decode( $m['payload'], true ) : null,
			'at'      => AIA_Util::iso_db( $m['created_at'] ),
		];
	}

	/** Message as the iBird app / wp-admin inbox sees it. */
	public static function app_message( array $m ): array {
		$u = (int) $m['staff_user_id'] ? get_userdata( (int) $m['staff_user_id'] ) : null;
		$payload = $m['payload'] ? json_decode( $m['payload'], true ) : null;
		return [
			'id'         => (int) $m['id'],
			'from'       => $m['sender'],
			'staff_name' => $u ? $u->display_name : '',
			'text'       => (string) $m['text'],
			'summary'    => self::payload_summary( $payload ),
			'layer'      => (string) $m['layer'],
			'photo_url'  => ( $payload['type'] ?? '' ) === 'photo' ? AIA_Photos::staff_url( (int) $payload['photo_id'] ) : null,
			'case_id'    => ( $payload['type'] ?? '' ) === 'case' ? (int) $payload['case_id'] : null,
			'at'         => AIA_Util::iso_db( $m['created_at'] ),
		];
	}

	/** One line describing cards/forms the assistant showed, for staff reading the chat. */
	private static function payload_summary( $p ): string {
		if ( ! is_array( $p ) ) return '';
		if ( ( $p['type'] ?? '' ) === 'products' ) {
			$names = array_map( function ( $i ) { return (string) ( $i['name'] ?? '' ); }, (array) ( $p['items'] ?? [] ) );
			return $names ? 'Products shown: ' . implode( ', ', $names ) : 'No products found';
		}
		if ( ( $p['type'] ?? '' ) === 'whatsapp' ) return 'WhatsApp button shown';
		if ( ( $p['type'] ?? '' ) === 'photo' ) return 'Photo';
		if ( ( $p['type'] ?? '' ) === 'case' ) { $c = AIA_Cases::get( (int) $p['case_id'] ); return 'Matched case #' . (int) $p['case_id'] . ( $c ? ': ' . ( $c['title_en'] ?: $c['title_ar'] ) : '' ); }
		if ( ( $p['type'] ?? '' ) === 'ai' ) return 'Gemini answer' . ( isset( $p['confidence'] ) && $p['confidence'] !== null ? ' (confidence ' . round( 100 * (float) $p['confidence'] ) . '%)' : '' );
		return '';
	}

	// ── Hand-off ────────────────────────────────────────────────────────────

	/** Moves the chat to the team and alerts every staff phone (via iStock Suite). */
	public static function handoff( array $c, string $name, string $mobile ): array {
		$id = (int) $c['id'];
		self::update( $id, [
			'status'           => 'handoff',
			'assigned_user_id' => 0,
			'customer_name'    => $name,
			'customer_mobile'  => $mobile,
			'handoff_at'       => AIA_Util::now_db(),
			'closed_at'        => null,
		] );
		$lang = AIA_Util::lang( $c['lang'] );
		self::add_message( $id, 'system', AIA_I18n::t( 'handoff_connecting', $lang, $name ), [], 'handoff' );

		$text = self::last_customer_text( $id );
		if ( $text === '' ) $text = (string) $c['topic'];
		do_action( 'aiagent_handoff', $id, $name, $text );
		self::email_team( self::get( $id ), $text );
		return self::get( $id );
	}

	/** A customer message: alerts staff when the chat is with the team. */
	public static function customer_said( array $c, string $text ): void {
		if ( $c['status'] !== 'handoff' ) return;
		do_action( 'aiagent_customer_message', (int) $c['id'], (int) $c['assigned_user_id'], (string) $c['customer_name'], $text );
	}

	/**
	 * Staff reply. The first reply takes the chat; someone else's chat answers 409
	 * unless an admin passes take_over. A repeated client_uuid is ignored.
	 *
	 * @return array|WP_Error the saved message (app format)
	 */
	public static function staff_reply( array $c, int $user_id, string $text, string $client_uuid, bool $take_over ) {
		$id = (int) $c['id'];
		if ( $c['status'] === 'closed' ) {
			return new WP_Error( 'aiagent_closed', 'This conversation is closed.', [ 'status' => 409 ] );
		}
		$holder = (int) $c['assigned_user_id'];
		if ( $holder && $holder !== $user_id ) {
			if ( ! ( $take_over && user_can( $user_id, 'manage_options' ) ) ) {
				$u = get_userdata( $holder );
				return new WP_Error( 'aiagent_taken', sprintf( '%s is handling this conversation.', $u ? $u->display_name : 'Someone' ), [ 'status' => 409, 'assigned_user_id' => $holder ] );
			}
		}

		global $wpdb;
		if ( $client_uuid !== '' ) {
			$dup = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::tm() . ' WHERE client_uuid = %s', $client_uuid ), ARRAY_A );
			if ( $dup ) return self::app_message( $dup );
		}

		$lang = AIA_Util::lang( $c['lang'] );
		if ( $holder !== $user_id ) {
			self::update( $id, [ 'assigned_user_id' => $user_id, 'status' => 'handoff', 'handoff_at' => $c['handoff_at'] ?: AIA_Util::now_db() ] );
			self::add_message( $id, 'system', AIA_I18n::t( 'staff_joined', $lang, self::staff_first_name( $user_id ) ), [], 'handoff' );
		}
		$mid = self::add_message( $id, 'staff', $text, [], 'human', $user_id, $client_uuid );
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::tm() . ' WHERE id = %d', $mid ), ARRAY_A );
		// Store-app customers get a push (iStock Suite sends it to their phones).
		if ( (int) ( $c['customer_user_id'] ?? 0 ) ) {
			do_action( 'aiagent_staff_reply', $id, (int) $c['customer_user_id'], (string) $c['public_key'], self::staff_first_name( $user_id ), $text );
		}
		// Staff have read everything up to their own reply.
		self::update( $id, [ 'staff_read_id' => $mid ], false );
		return self::app_message( $row );
	}

	public static function release( array $c ): void {
		self::update( (int) $c['id'], [ 'assigned_user_id' => 0 ] );
		self::add_message( (int) $c['id'], 'system', AIA_I18n::t( 'chat_released', AIA_Util::lang( $c['lang'] ) ), [], 'handoff' );
	}

	public static function close( array $c ): void {
		self::update( (int) $c['id'], [ 'status' => 'closed', 'assigned_user_id' => 0, 'closed_at' => AIA_Util::now_db() ] );
		self::add_message( (int) $c['id'], 'system', AIA_I18n::t( 'chat_closed', AIA_Util::lang( $c['lang'] ) ), [], 'handoff' );
	}

	// ── WhatsApp links ──────────────────────────────────────────────────────

	/** Customer → business WhatsApp, prefilled with the reference and topic. */
	public static function customer_wa_link( ?array $c, string $lang ): string {
		$number = (string) AIA_Settings::get( 'whatsapp_number' );
		if ( AIA_Util::digits( $number ) === '' ) return '';
		$brand = (string) AIA_Settings::get( 'brand_name' );
		if ( ! $c ) return AIA_Util::wa_link( $number, '' );
		$text  = AIA_I18n::t( 'wa_customer', $lang, $brand, $c['ref'] );
		$bits  = array_filter( [ (string) $c['verified_model'], AIA_Util::cut( (string) $c['topic'], 60 ) ] );
		if ( $bits ) $text .= ' · ' . implode( ' · ', $bits );
		return AIA_Util::wa_link( $number, $text );
	}

	/** Staff → customer's WhatsApp, for "Continue on WhatsApp" when the customer left. */
	public static function staff_wa_link( array $c, int $user_id ): string {
		if ( AIA_Util::digits( (string) $c['customer_mobile'] ) === '' ) return '';
		$lang = AIA_Util::lang( $c['lang'] );
		$text = AIA_I18n::t( 'wa_staff', $lang, (string) $c['customer_name'], self::staff_first_name( $user_id ), (string) AIA_Settings::get( 'brand_name' ), $c['ref'] );
		return AIA_Util::wa_link( AIA_Util::intl_mobile( (string) $c['customer_mobile'] ), $text );
	}

	// ── App listing ─────────────────────────────────────────────────────────

	public static function list_for_app( string $filter, string $since, string $q, int $user_id, int $only_id = 0 ): array {
		global $wpdb;
		$t = self::t(); $tm = self::tm();
		$where = []; $args = [];
		if ( $only_id ) { $where[] = 'c.id = %d'; $args[] = $only_id; }
		if ( $filter === 'handoff' )   { $where[] = "c.status = 'handoff' AND c.assigned_user_id = 0"; }
		elseif ( $filter === 'mine' )  { $where[] = "c.status = 'handoff' AND c.assigned_user_id = %d"; $args[] = $user_id; }
		if ( $since !== '' ) {
			$ts = strtotime( $since );
			if ( $ts ) { $where[] = 'c.updated_at > %s'; $args[] = gmdate( 'Y-m-d H:i:s', $ts ); }
		}
		if ( $q !== '' ) {
			$like = '%' . $wpdb->esc_like( $q ) . '%';
			$d    = AIA_Util::digits( $q );
			$where[] = '( c.ref LIKE %s OR c.customer_name LIKE %s' . ( $d !== '' ? ' OR c.customer_mobile LIKE %s' : '' ) . ' )';
			$args[] = $like; $args[] = $like;
			if ( $d !== '' ) $args[] = '%' . $wpdb->esc_like( $d ) . '%';
		}
		$sql = "SELECT c.*,
				( SELECT m.text FROM {$tm} m WHERE m.conversation_id = c.id ORDER BY m.id DESC LIMIT 1 ) AS last_text,
				( SELECT m.created_at FROM {$tm} m WHERE m.conversation_id = c.id ORDER BY m.id DESC LIMIT 1 ) AS last_at,
				( SELECT COUNT(*) FROM {$tm} m WHERE m.conversation_id = c.id AND m.sender = 'customer' AND m.id > c.staff_read_id ) AS unread
			FROM {$t} c"
			. ( $where ? ' WHERE ' . implode( ' AND ', $where ) : '' )
			. " ORDER BY ( c.status = 'handoff' AND c.priority > 0 ) DESC, c.updated_at DESC LIMIT 100";
		$rows = $args ? $wpdb->get_results( $wpdb->prepare( $sql, $args ), ARRAY_A ) : $wpdb->get_results( $sql, ARRAY_A ); // phpcs:ignore

		$out = [];
		foreach ( (array) $rows as $r ) $out[] = self::app_conversation( $r, $user_id );
		return $out;
	}

	public static function app_conversation( array $r, int $user_id ): array {
		$assigned = (int) $r['assigned_user_id'];
		$au       = $assigned ? get_userdata( $assigned ) : null;
		$seen     = $r['last_seen_at'] ? strtotime( $r['last_seen_at'] . ' UTC' ) : 0;
		return [
			'id'               => (int) $r['id'],
			'ref'              => (string) $r['ref'],
			'customer'         => (string) $r['customer_name'] !== '' ? (string) $r['customer_name'] : 'Visitor',
			'customer_mobile'  => (string) $r['customer_mobile'],
			'status'           => (string) $r['status'],
			'assigned_user_id' => $assigned,
			'assigned_name'    => $au ? $au->display_name : '',
			'last_text'        => AIA_Util::cut( (string) ( $r['last_text'] ?? '' ), 140 ),
			'last_at'          => AIA_Util::iso_db( $r['last_at'] ?? $r['updated_at'] ),
			'unread'           => (int) ( $r['unread'] ?? 0 ),
			'customer_left'    => $r['status'] === 'handoff' && ( time() - $seen ) > self::LEFT_AFTER,
			'whatsapp_url'     => self::staff_wa_link( $r, $user_id ),
			'lang'             => (string) $r['lang'],
			'verified_model'   => (string) $r['verified_model'],
			'topic'            => (string) $r['topic'],
			'handoff_at'       => AIA_Util::iso_db( $r['handoff_at'] ),
			'page_url'         => (string) $r['page_url'],
			'page_product'     => (int) ( $r['page_product_id'] ?? 0 ) ? html_entity_decode( (string) get_the_title( (int) $r['page_product_id'] ), ENT_QUOTES, 'UTF-8' ) : '',
			'updated_at'       => AIA_Util::iso_db( $r['updated_at'] ),
			'source'           => (string) ( $r['source'] ?? 'web' ),
			'priority'         => (int) ( $r['priority'] ?? 0 ),
			'context'          => (string) ( $r['context'] ?? '' ),
			'customer_account' => (int) ( $r['customer_user_id'] ?? 0 ) > 0,
		];
	}

	/** Marks the chat read up to the newest message (shared across staff). */
	public static function mark_read( array $c ): void {
		global $wpdb;
		$max = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT MAX(id) FROM ' . self::tm() . ' WHERE conversation_id = %d', (int) $c['id'] ) );
		if ( $max > (int) $c['staff_read_id'] ) self::update( (int) $c['id'], [ 'staff_read_id' => $max ], false );
	}

	// ── E-mail copy and clean-up ────────────────────────────────────────────

	private static function email_team( ?array $c, string $text ): void {
		$to = sanitize_email( (string) AIA_Settings::get( 'notify_email' ) );
		if ( ! $c || $to === '' ) return;
		$subject = sprintf( '[%s] %s needs help (%s)', AIA_Settings::get( 'brand_name' ), $c['customer_name'] ?: 'A customer', $c['ref'] );
		$body    = "Ref: {$c['ref']}\nName: {$c['customer_name']}\nMobile: {$c['customer_mobile']}\n"
			. ( $c['verified_model'] ? "Model: {$c['verified_model']}\n" : '' )
			. "\nLast message:\n{$text}\n\nOpen the iBird app or " . admin_url( 'admin.php?page=aia-inbox&c=' . (int) $c['id'] );
		add_action( 'shutdown', function () use ( $to, $subject, $body ) {
			if ( function_exists( 'fastcgi_finish_request' ) ) fastcgi_finish_request();
			wp_mail( $to, $subject, $body );
		} );
	}

	/** Deletes conversations (and their messages) idle longer than the retention period. */
	public static function cleanup(): void {
		global $wpdb;
		$days = max( 7, (int) AIA_Settings::get( 'retention_days' ) );
		$cut  = gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS );
		$ids  = $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM ' . self::t() . ' WHERE updated_at < %s LIMIT 500', $cut ) );
		if ( ! $ids ) return;
		$in = implode( ',', array_map( 'intval', $ids ) );
		$wpdb->query( 'DELETE FROM ' . self::tm() . " WHERE conversation_id IN ({$in})" ); // phpcs:ignore
		$wpdb->query( 'DELETE FROM ' . self::t() . " WHERE id IN ({$in})" ); // phpcs:ignore
	}
}
