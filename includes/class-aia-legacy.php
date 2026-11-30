<?php
defined( 'ABSPATH' ) || exit;

/**
 * Carry-over from AI Support Agent 1.x (same plugin folder, replaced in place by 2.x).
 *
 * 1.x kept its data in aiagent_* tables and the aiagent_settings option. 2.x never writes
 * to them (its own data is in aia_*). On the first run after the update this copies, once:
 *
 *   api_key (Gemini) .................. → Gemini key (if 2.x has none)
 *   whatsapp_number, notify_email, widget_position, data_retention_days → settings
 *   agent_persona + active policy_rules → extra AI rules
 *   taught_examples ................... → saved answers (live, with their photo and use count)
 *   manual_chunks ..................... → knowledge notes, one per model and file
 *
 * and removes 1.x's scheduled jobs. The 1.x serial register stays where it is and is read
 * by the warranty check as a fallback (find_serial). 1.x chats are not converted.
 */
class AIA_Legacy {

	const FLAG = 'aia_v1_migrated';

	private static function t( string $name ): string {
		global $wpdb;
		return $wpdb->prefix . 'aiagent_' . $name;
	}

	public static function table_exists( string $name ): bool {
		static $seen = [];
		if ( ! isset( $seen[ $name ] ) ) {
			global $wpdb;
			$t = self::t( $name );
			$seen[ $name ] = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $t ) ) === $t;
		}
		return $seen[ $name ];
	}

	public static function has_v1(): bool {
		return get_option( 'aiagent_settings' ) !== false || self::table_exists( 'taught_examples' );
	}

	public static function maybe_migrate(): void {
		if ( get_option( self::FLAG ) ) return;
		if ( ! self::has_v1() ) { update_option( self::FLAG, [ 'found' => false, 'at' => time() ], false ); return; }
		if ( get_transient( 'aia_v1_migrating' ) ) return;
		set_transient( 'aia_v1_migrating', 1, 5 * MINUTE_IN_SECONDS );
		try {
			$report = self::migrate();
		} catch ( \Throwable $e ) {
			$report = [ 'error' => $e->getMessage() ];
		}
		update_option( self::FLAG, $report + [ 'found' => true, 'at' => time() ], false );
		delete_transient( 'aia_v1_migrating' );
	}

	/** @return array counts of what was carried over */
	public static function migrate(): array {
		global $wpdb;
		$r   = [ 'key' => false, 'settings' => 0, 'rules' => 0, 'answers' => 0, 'notes' => 0 ];
		$old = get_option( 'aiagent_settings', [] );
		$old = is_array( $old ) ? $old : [];

		// Settings.
		$key = trim( (string) ( $old['api_key'] ?? '' ) );
		if ( $key !== '' && get_option( 'aia_gemini_key', '' ) === '' && ! ( defined( 'AIAGENT_GEMINI_KEY' ) && AIAGENT_GEMINI_KEY ) ) {
			update_option( 'aia_gemini_key', $key, false );
			$r['key'] = true;
		}
		$set = [];
		if ( ! empty( $old['whatsapp_number'] ) ) $set['whatsapp_number'] = AIA_Util::digits( (string) $old['whatsapp_number'] );
		if ( ! empty( $old['notify_email'] ) && is_email( $old['notify_email'] ) ) $set['notify_email'] = sanitize_email( $old['notify_email'] );
		if ( ! empty( $old['widget_position'] ) ) $set['position'] = strpos( (string) $old['widget_position'], 'left' ) !== false ? 'left' : 'right';
		if ( ! empty( $old['data_retention_days'] ) ) $set['retention_days'] = max( 7, (int) $old['data_retention_days'] );
		$set = array_filter( $set, function ( $v ) { return $v !== '' && $v !== 0; } );
		if ( $set ) { AIA_Settings::update( $set ); $r['settings'] = count( $set ); }

		// Rules: persona + active policy rules → extra rules (only if 2.x has none yet).
		$rules = [];
		if ( trim( (string) ( $old['agent_persona'] ?? '' ) ) !== '' ) $rules[] = trim( (string) $old['agent_persona'] );
		if ( self::table_exists( 'policy_rules' ) ) {
			foreach ( (array) $wpdb->get_col( 'SELECT rule FROM ' . self::t( 'policy_rules' ) . ' WHERE active = 1 ORDER BY sort ASC, id ASC LIMIT 50' ) as $rule ) { // phpcs:ignore
				if ( trim( (string) $rule ) !== '' ) $rules[] = '- ' . trim( (string) $rule );
			}
		}
		if ( $rules && trim( (string) AIA_Settings::get( 'ai_rules' ) ) === '' ) {
			AIA_Settings::update( [ 'ai_rules' => mb_substr( implode( "\n", $rules ), 0, 4000 ) ] );
			$r['rules'] = count( $rules );
		}

		// Taught examples → saved answers.
		if ( self::table_exists( 'taught_examples' ) ) {
			$rows = $wpdb->get_results( 'SELECT * FROM ' . self::t( 'taught_examples' ) . ' ORDER BY usage_count DESC, id ASC LIMIT 1000', ARRAY_A ); // phpcs:ignore
			foreach ( (array) $rows as $ex ) {
				$q = trim( wp_strip_all_tags( (string) $ex['question'] ) );
				$a = trim( wp_strip_all_tags( (string) $ex['solution'] ) );
				if ( $q === '' || $a === '' ) continue;
				$lang = in_array( $ex['language'], [ 'en', 'ar' ], true ) ? $ex['language'] : ( preg_match( '/\p{Arabic}/u', $q ) ? 'ar' : 'en' );
				$saved = AIA_Answers::save( 0, [ 'question_' . $lang => AIA_Util::cut( $q, 250 ), 'answer_' . $lang => $a, 'status' => 'live' ], (int) $ex['created_by'] );
				if ( is_wp_error( $saved ) ) continue;
				$extra = [ 'uses' => (int) $ex['usage_count'] ];
				if ( ! empty( $ex['last_used'] ) ) $extra['last_used'] = $ex['last_used'];
				if ( ! empty( $ex['image_url'] ) ) {
					$att = attachment_url_to_postid( (string) $ex['image_url'] );
					if ( $att ) $extra['photo_id'] = $att;
					elseif ( wp_http_validate_url( (string) $ex['image_url'] ) ) $extra['link_url'] = esc_url_raw( (string) $ex['image_url'] );
				}
				$wpdb->update( $wpdb->prefix . 'aia_answers', $extra, [ 'id' => (int) $saved['id'] ] );
				$r['answers']++;
			}
			AIA_Answers::flush();
		}

		// Manual chunks → one knowledge note per model and file.
		if ( self::table_exists( 'manual_chunks' ) ) {
			$rows = $wpdb->get_results( 'SELECT model, source_file, section_title, chunk FROM ' . self::t( 'manual_chunks' ) . ' ORDER BY model, source_file, id LIMIT 5000', ARRAY_A ); // phpcs:ignore
			$groups = [];
			foreach ( (array) $rows as $c ) {
				$k = $c['model'] . '|' . $c['source_file'];
				$groups[ $k ]['model'] = (string) $c['model'];
				$groups[ $k ]['file']  = (string) $c['source_file'];
				$groups[ $k ]['text'][] = ( trim( (string) $c['section_title'] ) !== '' ? trim( (string) $c['section_title'] ) . "\n" : '' ) . trim( (string) $c['chunk'] );
			}
			foreach ( $groups as $g ) {
				$body = mb_substr( implode( "\n\n", $g['text'] ), 0, 60000 );
				$lang = preg_match_all( '/\p{Arabic}/u', $body ) > preg_match_all( '/[A-Za-z]/', $body ) ? 'ar' : 'en';
				$title = 'Manual: ' . ( $g['model'] !== '' ? $g['model'] : 'general' ) . ( $g['file'] !== '' ? ' (' . wp_basename( $g['file'] ) . ')' : '' );
				$n = AIA_Knowledge::save_note( 0, [ 'title' => $title, 'body_' . $lang => $body, 'status' => 'live' ], 0 );
				if ( ! is_wp_error( $n ) ) $r['notes']++;
			}
		}

		foreach ( [ 'aiagent_retention_cron', 'aiagent_embed_products_cron', 'aiagent_embed_chunks_cron', 'aiagent_embed_examples_cron' ] as $hook ) {
			wp_clear_scheduled_hook( $hook );
		}
		return $r;
	}

	/**
	 * Warranty fallback: a serial in the 1.x serial register.
	 * @return array{model:string, phone:string, purchased:?string, until:?string}|null
	 */
	public static function find_serial( string $serial ): ?array {
		if ( $serial === '' || ! self::table_exists( 'serial_registry' ) ) return null;
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT model, owner_phone, purchased_at, warranty_until FROM ' . self::t( 'serial_registry' ) . ' WHERE serial = %s LIMIT 1', $serial ), ARRAY_A );
		if ( ! $row ) return null;
		return [ 'model' => (string) $row['model'], 'phone' => (string) $row['owner_phone'], 'purchased' => $row['purchased_at'] ?: null, 'until' => $row['warranty_until'] ?: null ];
	}

	public static function report(): array {
		$r = get_option( self::FLAG, [] );
		return is_array( $r ) ? $r : [];
	}
}
