<?php
defined( 'ABSPATH' ) || exit;

/**
 * Saved answers: questions (several wordings, EN and/or AR) with the team's exact reply,
 * an optional photo and link. Taught from the iBird app (or wp-admin) and matched on the
 * website without any AI call:
 *
 *   strong match  → the saved reply, word for word
 *   close match   → "Did you mean …?" chips the customer can tap
 *
 * Matching: both texts are normalised (Arabic letter forms, diacritics, case), common
 * words removed, light prefix/suffix stripping, then the Dice overlap of word sets.
 * The word sets of all live answers are cached and rebuilt on every change.
 */
class AIA_Answers {

	const CACHE = 'aia_answers_idx';

	private static function t(): string { global $wpdb; return $wpdb->prefix . 'aia_answers'; }

	// ── CRUD ────────────────────────────────────────────────────────────────

	public static function get( int $id ): ?array {
		global $wpdb;
		$r = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::t() . ' WHERE id = %d', $id ), ARRAY_A );
		return $r ?: null;
	}

	/**
	 * @param array $f question_en / question_ar (string with one wording per line, or list),
	 *                 answer_en, answer_ar, link_url, product_id, status (live|draft)
	 * @return array|WP_Error the saved row
	 */
	public static function save( int $id, array $f, int $user_id ) {
		global $wpdb;
		$old = $id ? self::get( $id ) : null;
		if ( $id && ! $old ) return new WP_Error( 'aiagent_not_found', 'Answer not found.', [ 'status' => 404 ] );

		$row = [];
		foreach ( [ 'question_en', 'question_ar' ] as $k ) {
			if ( array_key_exists( $k, $f ) ) $row[ $k ] = implode( "\n", self::lines( $f[ $k ] ) );
		}
		foreach ( [ 'answer_en', 'answer_ar' ] as $k ) {
			if ( array_key_exists( $k, $f ) ) $row[ $k ] = trim( sanitize_textarea_field( (string) $f[ $k ] ) );
		}
		if ( array_key_exists( 'link_url', $f ) ) $row['link_url'] = esc_url_raw( trim( (string) $f['link_url'] ) );
		// One product (product_id) or several (product_ids: list or "10, 11, 14"); product_id stays the first.
		if ( array_key_exists( 'product_ids', $f ) || array_key_exists( 'product_id', $f ) ) {
			$ids = AIA_Util::ids( array_key_exists( 'product_ids', $f ) ? $f['product_ids'] : $f['product_id'] );
			$row['product_ids'] = AIA_Util::ids_db( $ids );
			$row['product_id']  = $ids[0] ?? 0;
		}
		if ( array_key_exists( 'status', $f ) ) $row['status'] = $f['status'] === 'draft' ? 'draft' : 'live';

		$merged = array_merge( $old ?: [ 'question_en' => '', 'question_ar' => '', 'answer_en' => '', 'answer_ar' => '' ], $row );
		if ( trim( $merged['question_en'] . $merged['question_ar'] ) === '' ) {
			return new WP_Error( 'aiagent_bad_answer', 'Add at least one question wording.', [ 'status' => 400 ] );
		}
		if ( trim( $merged['answer_en'] . $merged['answer_ar'] ) === '' ) {
			return new WP_Error( 'aiagent_bad_answer', 'Add the answer in English or Arabic.', [ 'status' => 400 ] );
		}

		$now = AIA_Util::now_db();
		$row['updated_by'] = $user_id;
		$row['updated_at'] = $now;
		if ( $old ) {
			$wpdb->update( self::t(), $row, [ 'id' => $id ] );
		} else {
			$row += [ 'status' => 'live', 'created_by' => $user_id, 'created_at' => $now ];
			if ( isset( $f['source_conversation_id'] ) ) $row['source_conversation_id'] = absint( $f['source_conversation_id'] );
			$wpdb->insert( self::t(), $row );
			$id = (int) $wpdb->insert_id;
		}
		self::flush();
		return self::get( $id );
	}

	public static function delete( int $id ): bool {
		global $wpdb;
		$a = self::get( $id );
		if ( ! $a ) return false;
		if ( $a['photo_id'] ) wp_delete_attachment( (int) $a['photo_id'], true );
		$wpdb->delete( self::t(), [ 'id' => $id ] );
		self::flush();
		return true;
	}

	/** @return array{rows:array[], total:int} */
	public static function search( string $q, string $status, int $page, int $per ): array {
		global $wpdb;
		$where = []; $args = [];
		if ( in_array( $status, [ 'live', 'draft' ], true ) ) { $where[] = 'status = %s'; $args[] = $status; }
		if ( $q !== '' ) {
			$like = '%' . $wpdb->esc_like( $q ) . '%';
			$where[] = '( question_en LIKE %s OR question_ar LIKE %s OR answer_en LIKE %s OR answer_ar LIKE %s )';
			array_push( $args, $like, $like, $like, $like );
		}
		$w   = $where ? ' WHERE ' . implode( ' AND ', $where ) : '';
		$tot = (int) ( $args ? $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . self::t() . $w, $args ) ) : $wpdb->get_var( 'SELECT COUNT(*) FROM ' . self::t() ) ); // phpcs:ignore
		$sql = 'SELECT * FROM ' . self::t() . $w . ' ORDER BY status = \'draft\' DESC, updated_at DESC LIMIT %d OFFSET %d';
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, array_merge( $args, [ $per, ( $page - 1 ) * $per ] ) ), ARRAY_A ); // phpcs:ignore
		return [ 'rows' => (array) $rows, 'total' => $tot ];
	}

	public static function used( int $id ): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'UPDATE ' . self::t() . ' SET uses = uses + 1, last_used = %s WHERE id = %d', AIA_Util::now_db(), $id ) );
	}

	// ── Photo ───────────────────────────────────────────────────────────────

	/**
	 * Attaches an uploaded image (from the phone camera or library) to the answer,
	 * replacing any previous photo. $file is a $_FILES-style array.
	 *
	 * @return array|WP_Error the updated row
	 */
	public static function set_photo( int $id, array $file, int $user_id ) {
		$a = self::get( $id );
		if ( ! $a ) return new WP_Error( 'aiagent_not_found', 'Answer not found.', [ 'status' => 404 ] );
		if ( ! empty( $file['error'] ) || empty( $file['tmp_name'] ) ) return new WP_Error( 'aiagent_upload', 'Upload failed.', [ 'status' => 400 ] );
		if ( (int) $file['size'] > 8 * MB_IN_BYTES ) return new WP_Error( 'aiagent_upload', 'Photo is larger than 8 MB.', [ 'status' => 413 ] );

		$type = wp_check_filetype_and_ext( $file['tmp_name'], $file['name'] ?: 'photo.jpg' );
		if ( ! in_array( $type['type'], [ 'image/jpeg', 'image/png', 'image/webp' ], true ) ) {
			return new WP_Error( 'aiagent_upload', 'Send a JPEG, PNG or WebP photo.', [ 'status' => 415 ] );
		}
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';

		$file['name'] = 'aiagent-answer-' . $id . '-' . time() . '.' . $type['ext'];
		$att = media_handle_sideload( $file, 0, 'Support answer #' . $id );
		if ( is_wp_error( $att ) ) return new WP_Error( 'aiagent_upload', $att->get_error_message(), [ 'status' => 400 ] );

		if ( $a['photo_id'] ) wp_delete_attachment( (int) $a['photo_id'], true );
		global $wpdb;
		$wpdb->update( self::t(), [ 'photo_id' => (int) $att, 'updated_by' => $user_id, 'updated_at' => AIA_Util::now_db() ], [ 'id' => $id ] );
		return self::get( $id );
	}

	public static function remove_photo( int $id, int $user_id ): ?array {
		$a = self::get( $id );
		if ( ! $a ) return null;
		if ( $a['photo_id'] ) wp_delete_attachment( (int) $a['photo_id'], true );
		global $wpdb;
		$wpdb->update( self::t(), [ 'photo_id' => 0, 'updated_by' => $user_id, 'updated_at' => AIA_Util::now_db() ], [ 'id' => $id ] );
		return self::get( $id );
	}

	public static function photo_url( int $att_id, string $size = 'medium_large' ): string {
		if ( ! $att_id ) return '';
		$u = wp_get_attachment_image_url( $att_id, $size );
		return $u ? (string) $u : (string) wp_get_attachment_url( $att_id );
	}

	/** @return int[] all products the answer is about (older rows: just product_id). */
	public static function product_ids( array $a ): array {
		$ids = AIA_Util::ids_from_db( $a['product_ids'] ?? '' );
		return $ids ?: ( (int) $a['product_id'] ? [ (int) $a['product_id'] ] : [] );
	}

	// ── Output ──────────────────────────────────────────────────────────────

	/** For the app / wp-admin. */
	public static function app_row( array $a ): array {
		$u = (int) $a['updated_by'] ? get_userdata( (int) $a['updated_by'] ) : null;
		return [
			'id'           => (int) $a['id'],
			'status'       => (string) $a['status'],
			'question_en'  => self::lines( $a['question_en'] ),
			'question_ar'  => self::lines( $a['question_ar'] ),
			'answer_en'    => (string) $a['answer_en'],
			'answer_ar'    => (string) $a['answer_ar'],
			'link_url'     => (string) $a['link_url'],
			'product_id'   => (int) $a['product_id'],
			'product_ids'  => self::product_ids( $a ),
			'photo'        => $a['photo_id'] ? [ 'id' => (int) $a['photo_id'], 'url' => self::photo_url( (int) $a['photo_id'] ), 'thumb' => self::photo_url( (int) $a['photo_id'], 'thumbnail' ) ] : null,
			'uses'         => (int) $a['uses'],
			'last_used'    => AIA_Util::iso_db( $a['last_used'] ),
			'source_conversation_id' => (int) $a['source_conversation_id'],
			'updated_at'   => AIA_Util::iso_db( $a['updated_at'] ),
			'updated_by'   => $u ? $u->display_name : '',
		];
	}

	/** Reply text in the customer's language (falls back to the other language). */
	public static function reply_text( array $a, string $lang ): string {
		$mine  = trim( (string) ( $lang === 'ar' ? $a['answer_ar'] : $a['answer_en'] ) );
		$other = trim( (string) ( $lang === 'ar' ? $a['answer_en'] : $a['answer_ar'] ) );
		return $mine !== '' ? $mine : $other;
	}

	/** The question shown on a "Did you mean" chip. */
	public static function title( array $a, string $lang ): string {
		$mine  = self::lines( $lang === 'ar' ? $a['question_ar'] : $a['question_en'] );
		$other = self::lines( $lang === 'ar' ? $a['question_en'] : $a['question_ar'] );
		return (string) ( $mine[0] ?? $other[0] ?? '' );
	}

	public static function payload( array $a ): array {
		$p = [ 'type' => 'answer', 'answer_id' => (int) $a['id'] ];
		if ( $a['photo_id'] ) $p['photo'] = self::photo_url( (int) $a['photo_id'] );
		if ( $a['link_url'] ) $p['link'] = (string) $a['link_url'];
		if ( function_exists( 'wc_get_product' ) ) {
			foreach ( array_slice( self::product_ids( $a ), 0, 4 ) as $pid ) {
				$card = AIA_Products::card( $pid );
				if ( $card ) $p['items'][] = $card;
			}
		}
		return $p;
	}

	// ── Matching ────────────────────────────────────────────────────────────

	/**
	 * @return array{best:?array, score:float, strong:bool, close:array[]}
	 *   best = the top answer row; close = up to 3 other close answers [{id, score}]
	 */
	public static function match( string $text ): array {
		$q   = self::tokens( $text );
		$out = [ 'best' => null, 'score' => 0.0, 'strong' => false, 'close' => [] ];
		if ( ! $q ) return $out;

		$high = max( 0.2, min( 1.0, (int) AIA_Settings::get( 'match_high' ) / 100 ) );
		$low  = max( 0.1, min( $high, (int) AIA_Settings::get( 'match_low' ) / 100 ) );

		$scores = [];
		foreach ( self::index() as $id => $variants ) {
			$best = 0.0; $strong = false;
			foreach ( $variants as $v ) {
				$common = count( array_intersect( $q, $v ) );
				if ( ! $common ) continue;
				$s = 2 * $common / ( count( $q ) + count( $v ) );
				// A strong match needs two shared words, unless the saved wording is a single word.
				$enough = $common >= min( 2, count( $v ) );
				if ( $s > $best || ( $s === $best && $enough ) ) { $best = $s; $strong = $enough; }
			}
			if ( $best >= $low ) $scores[ $id ] = [ $best, $strong ];
		}
		if ( ! $scores ) return $out;
		uasort( $scores, function ( $a, $b ) { return $b[0] <=> $a[0]; } );

		$ids = array_keys( $scores );
		$top = $ids[0];
		$out['best']   = self::get( (int) $top );
		$out['score']  = round( $scores[ $top ][0], 3 );
		$out['strong'] = $scores[ $top ][0] >= $high && $scores[ $top ][1];
		foreach ( array_slice( $ids, $out['strong'] ? 1 : 0, 3 ) as $id ) {
			$out['close'][] = [ 'id' => (int) $id, 'score' => round( $scores[ $id ][0], 3 ) ];
		}
		return $out;
	}

	/** @return array<int, array<int, string[]>> live answer id → word sets of each wording */
	private static function index(): array {
		$idx = get_transient( self::CACHE );
		if ( is_array( $idx ) ) return $idx;
		global $wpdb;
		$idx  = [];
		$rows = $wpdb->get_results( 'SELECT id, question_en, question_ar FROM ' . self::t() . " WHERE status = 'live'", ARRAY_A ); // phpcs:ignore
		foreach ( (array) $rows as $r ) {
			foreach ( array_merge( self::lines( $r['question_en'] ), self::lines( $r['question_ar'] ) ) as $line ) {
				$tok = self::tokens( $line );
				if ( $tok ) $idx[ (int) $r['id'] ][] = $tok;
			}
		}
		set_transient( self::CACHE, $idx, DAY_IN_SECONDS );
		return $idx;
	}

	public static function flush(): void {
		delete_transient( self::CACHE );
	}

	/** Meaningful words of a text: normalised, common words dropped, light stemming. @return string[] */
	public static function tokens( string $text ): array {
		$s = AIA_Util::normalize( AIA_Util::digits_to_ascii( $text ) );
		$s = str_replace( [ '’', "'" ], '', $s );
		$words = preg_split( '/[^\p{L}\p{N}]+/u', $s, -1, PREG_SPLIT_NO_EMPTY );
		$stop  = self::stopwords();
		$out   = [];
		foreach ( $words as $w ) {
			if ( isset( $stop[ $w ] ) ) continue;
			$w = self::stem( $w );
			if ( $w === '' || isset( $stop[ $w ] ) || ( mb_strlen( $w ) < 2 && ! ctype_digit( $w ) ) ) continue;
			$out[ $w ] = true;
		}
		return array_keys( $out );
	}

	private static function stem( string $w ): string {
		if ( preg_match( '/^\p{Arabic}/u', $w ) ) {
			// Leading conjunction/preposition + article: وال، بال، كال، فال، لل، ال
			foreach ( [ 'وال', 'بال', 'كال', 'فال', 'لل', 'ال' ] as $p ) {
				if ( mb_strpos( $w, $p ) === 0 && mb_strlen( $w ) - mb_strlen( $p ) >= 2 ) { $w = mb_substr( $w, mb_strlen( $p ) ); break; }
			}
			// Common suffixes: possessive pronouns and plural endings.
			foreach ( [ 'ها', 'هم', 'كم', 'نا', 'ات', 'ون', 'ين', 'ه', 'ي', 'ك' ] as $sfx ) {
				$l = mb_strlen( $sfx );
				if ( mb_strlen( $w ) - $l >= 3 && mb_substr( $w, -$l ) === $sfx ) { $w = mb_substr( $w, 0, -$l ); break; }
			}
			return $w;
		}
		if ( strlen( $w ) > 4 && substr( $w, -3 ) === 'ies' ) return substr( $w, 0, -3 ) . 'y';
		if ( strlen( $w ) > 3 && substr( $w, -1 ) === 's' && substr( $w, -2 ) !== 'ss' ) return substr( $w, 0, -1 );
		return $w;
	}

	/** @return array<string, true> */
	private static function stopwords(): array {
		static $set = null;
		if ( $set !== null ) return $set;
		$list = 'a an the is are was were be been am do does did i me my we our you your it its this that these those to of in on at for from with by and or but if so as can could would should will shall may might must have has had what which who whom how when where why there here please hi hello hey thanks thank pls plz any some get got about into than then also just too very not no yes ok okay '
			. 'هل ما ماذا متى اين وين كيف ليش لماذا كم من في على عن الى إلى مع هذا هذه ذلك تلك هو هي انا انت انتم نحن اللي الذي التي او ام ثم لو اذا إذا ان أن قد لقد كل بعض عندي عندكم عندك ابي ابغي اريد ممكن لو سمحت شكرا مرحبا السلام عليكم يا بس ايش شو';
		$set = [];
		foreach ( preg_split( '/\s+/u', $list, -1, PREG_SPLIT_NO_EMPTY ) as $w ) $set[ AIA_Util::normalize( $w ) ] = true;
		return $set;
	}

	/** @param string|array $v @return string[] one wording per item, trimmed, no blanks/duplicates */
	public static function lines( $v ): array {
		$list = is_array( $v ) ? $v : preg_split( '/\r\n|\r|\n/', (string) $v );
		$out  = [];
		foreach ( $list as $l ) {
			$l = trim( sanitize_text_field( (string) $l ) );
			if ( $l !== '' && ! in_array( $l, $out, true ) ) $out[] = $l;
		}
		return array_slice( $out, 0, 20 );
	}
}
