<?php
defined( 'ABSPATH' ) || exit;

/**
 * The assistant's reading material for Gemini answers (SPEC-v3 §1, step 5): products,
 * pages and posts from the website, plus knowledge notes written by the team (policies,
 * care guides, manual text). Split into small chunks and searched with MySQL FULLTEXT
 * on a normalised copy, then re-ranked by shared words. Indexing makes **no** Gemini
 * calls, so it costs no quota; prices and stock are never indexed (they come live).
 */
class AIA_Knowledge {

	const CHUNK = 700;   // characters per chunk (~150–200 tokens)
	const TYPES = [ 'product', 'page', 'post' ];

	private static function t(): string { global $wpdb; return $wpdb->prefix . 'aia_knowledge'; }
	private static function tn(): string { global $wpdb; return $wpdb->prefix . 'aia_notes'; }

	public static function init(): void {
		add_action( 'save_post', [ __CLASS__, 'on_save' ], 20, 2 );
		add_action( 'before_delete_post', [ __CLASS__, 'on_delete' ] );
		add_action( 'wp_trash_post', [ __CLASS__, 'on_delete' ] );
		add_action( 'aia_reindex_batch', [ __CLASS__, 'reindex_batch' ] );
	}

	public static function on_save( $post_id, $post ): void {
		if ( wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) return;
		if ( ! in_array( $post->post_type, self::TYPES, true ) ) return;
		self::index_post( (int) $post_id );
	}

	public static function on_delete( $post_id ): void {
		self::remove( 'post', (int) $post_id );
	}

	// ── Building the index ──────────────────────────────────────────────────

	/** (Re)indexes one product / page / post; unpublished or excluded items are removed. */
	public static function index_post( int $id ): void {
		$post = get_post( $id );
		if ( ! $post || ! in_array( $post->post_type, self::TYPES, true ) || $post->post_status !== 'publish' || ! empty( $post->post_password ) || self::excluded( $post ) ) {
			self::remove( 'post', $id );
			return;
		}
		$title = html_entity_decode( wp_strip_all_tags( get_the_title( $post ) ), ENT_QUOTES, 'UTF-8' );
		$parts = [];
		$product_id = 0;
		if ( $post->post_type === 'product' && function_exists( 'wc_get_product' ) ) {
			$p = wc_get_product( $id );
			if ( ! $p || ! $p->is_visible() ) { self::remove( 'post', $id ); return; }
			$product_id = $id;
			$cats = wp_get_post_terms( $id, 'product_cat', [ 'fields' => 'names' ] );
			if ( $cats && ! is_wp_error( $cats ) ) $parts[] = 'Category: ' . implode( ', ', $cats );
			if ( $p->get_sku() ) $parts[] = 'SKU: ' . $p->get_sku();
			foreach ( $p->get_attributes() as $attr ) {
				if ( ! is_object( $attr ) || ! $attr->get_visible() ) continue;
				$vals = $attr->is_taxonomy() ? wc_get_product_terms( $id, $attr->get_name(), [ 'fields' => 'names' ] ) : $attr->get_options();
				$parts[] = wc_attribute_label( $attr->get_name() ) . ': ' . implode( ', ', (array) $vals );
			}
			$parts[] = self::clean( $p->get_short_description() );
			$parts[] = self::clean( $p->get_description() );
		} else {
			$parts[] = self::clean( $post->post_content );
		}
		self::store( 'post', $id, $post->post_type, $title, (string) get_permalink( $id ), implode( "\n", array_filter( $parts ) ), $product_id, self::lang_of( $title . ' ' . implode( ' ', $parts ) ) );
	}

	/** Store pages (cart, checkout, my-account) and drafts never go in. */
	private static function excluded( WP_Post $post ): bool {
		if ( $post->post_type !== 'page' ) return false;
		$skip = [];
		foreach ( [ 'cart', 'checkout', 'myaccount' ] as $k ) $skip[] = (int) get_option( 'woocommerce_' . $k . '_page_id' );
		return in_array( (int) $post->ID, $skip, true ) || (bool) apply_filters( 'aiagent_exclude_from_knowledge', false, $post );
	}

	/** Notes written by the team (EN and/or AR) are indexed per language. */
	public static function index_note( int $note_id ): void {
		self::remove( 'note', $note_id );
		$n = self::get_note( $note_id );
		if ( ! $n || $n['status'] !== 'live' ) return;
		foreach ( [ 'en', 'ar' ] as $l ) {
			$body = trim( (string) $n[ 'body_' . $l ] );
			if ( $body === '' ) continue;
			self::store( 'note', $note_id, 'note', (string) $n['title'], (string) $n['link_url'], $body, (int) $n['product_id'], $l, false, (string) ( $n['product_ids'] ?? '' ) );
		}
	}

	private static function store( string $src, int $ref, string $type, string $title, string $url, string $body, int $product_id, string $lang, bool $replace = true, string $product_ids = '' ): void {
		global $wpdb;
		$hash = md5( $type . '|' . $title . '|' . $url . '|' . $body . '|' . $lang );
		if ( $replace ) {
			$old = $wpdb->get_var( $wpdb->prepare( 'SELECT content_hash FROM ' . self::t() . ' WHERE source = %s AND ref_id = %d LIMIT 1', $src, $ref ) );
			if ( $old === $hash ) return; // unchanged
			self::remove( $src, $ref );
		}
		$now = AIA_Util::now_db();
		foreach ( self::chunks( $body ) as $i => $chunk ) {
			$wpdb->insert( self::t(), [
				'source' => $src, 'ref_id' => $ref, 'chunk_no' => $i, 'type' => $type, 'product_id' => $product_id, 'lang' => $lang,
				'product_ids' => $product_ids !== '' ? $product_ids : AIA_Util::ids_db( $product_id ? [ $product_id ] : [] ),
				'title' => AIA_Util::cut( $title, 250 ), 'url' => substr( $url, 0, 255 ), 'body' => $chunk,
				// The searchable column holds the same normalised, stemmed words the question is reduced to,
				// so "الفقاسات" in a page and "فقاسة" in a question meet as "فقاس".
				'norm' => implode( ' ', AIA_Answers::tokens( $title . ' ' . $chunk ) ), 'content_hash' => $hash, 'updated_at' => $now,
			] );
		}
	}

	public static function remove( string $src, int $ref ): void {
		global $wpdb;
		$wpdb->delete( self::t(), [ 'source' => $src, 'ref_id' => $ref ] );
	}

	private static function clean( string $html ): string {
		$s = strip_shortcodes( $html );
		$s = preg_replace( '#<(script|style)[^>]*>.*?</\1>#is', ' ', $s );
		$s = preg_replace( '#</(p|div|li|h[1-6]|tr)>|<br\s*/?>#i', "\n", $s );
		$s = html_entity_decode( wp_strip_all_tags( $s ), ENT_QUOTES, 'UTF-8' );
		$s = preg_replace( "/[ \t]+/u", ' ', $s );
		return trim( preg_replace( "/\n\s*\n+/u", "\n", $s ) );
	}

	/** Splits on paragraph, then sentence boundaries, into pieces of about CHUNK characters. @return string[] */
	public static function chunks( string $text ): array {
		$text = trim( $text );
		if ( $text === '' ) return [ '' ];
		$out = []; $cur = '';
		foreach ( preg_split( '/(?<=[.!?؟。])\s+|\n+/u', $text ) as $piece ) {
			$piece = trim( $piece );
			if ( $piece === '' ) continue;
			if ( mb_strlen( $cur ) + mb_strlen( $piece ) + 1 > self::CHUNK && $cur !== '' ) { $out[] = $cur; $cur = ''; }
			while ( mb_strlen( $piece ) > self::CHUNK ) { $out[] = mb_substr( $piece, 0, self::CHUNK ); $piece = mb_substr( $piece, self::CHUNK ); }
			$cur = trim( $cur . ' ' . $piece );
		}
		if ( $cur !== '' ) $out[] = $cur;
		return array_slice( $out, 0, 40 );
	}

	private static function lang_of( string $s ): string {
		$ar = preg_match_all( '/\p{Arabic}/u', $s );
		$la = preg_match_all( '/[A-Za-z]/', $s );
		return $ar > $la ? 'ar' : 'en';
	}

	// ── Full rebuild (in batches, through WP-Cron) ──────────────────────────

	public static function start_rebuild(): void {
		update_option( 'aia_reindex', [ 'after' => 0, 'done' => 0, 'started' => time(), 'finished' => 0 ], false );
		global $wpdb;
		$wpdb->query( 'DELETE FROM ' . self::t() . " WHERE source = 'post'" ); // phpcs:ignore
		self::reindex_batch();
	}

	/** 40 items per run; schedules the next run until everything is indexed. */
	public static function reindex_batch(): void {
		$st = get_option( 'aia_reindex', [] );
		if ( ! is_array( $st ) || ! empty( $st['finished'] ) ) return;
		global $wpdb;
		$in  = "'" . implode( "','", array_map( 'esc_sql', self::TYPES ) ) . "'";
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type IN ($in) AND post_status = 'publish' AND ID > %d ORDER BY ID ASC LIMIT 40", (int) $st['after'] ) ); // phpcs:ignore
		foreach ( $ids as $id ) self::index_post( (int) $id );
		if ( count( $ids ) < 40 ) {
			$st['finished'] = time();
			foreach ( self::note_ids() as $nid ) self::index_note( $nid );
		} else {
			$st['after'] = (int) end( $ids );
			wp_schedule_single_event( time() + 5, 'aia_reindex_batch' );
		}
		$st['done'] = (int) $st['done'] + count( $ids );
		update_option( 'aia_reindex', $st, false );
	}

	public static function status(): array {
		global $wpdb;
		$counts = [];
		foreach ( (array) $wpdb->get_results( 'SELECT type, COUNT(DISTINCT ref_id) n, COUNT(*) c FROM ' . self::t() . ' GROUP BY type', ARRAY_A ) as $r ) { // phpcs:ignore
			$counts[ $r['type'] ] = [ 'items' => (int) $r['n'], 'chunks' => (int) $r['c'] ];
		}
		$st = get_option( 'aia_reindex', [] );
		return [
			'counts'     => $counts,
			'rebuilding' => is_array( $st ) && ! empty( $st['started'] ) && empty( $st['finished'] ),
			'indexed'    => (int) ( $st['done'] ?? 0 ),
			'last_build' => ! empty( $st['finished'] ) ? AIA_Util::iso( (int) $st['finished'] ) : null,
		];
	}

	// ── Search ──────────────────────────────────────────────────────────────

	/**
	 * Best chunks for a question: FULLTEXT candidates re-ranked by shared words,
	 * the customer's language first, at most one chunk per item.
	 *
	 * @return array[] [{id, type, ref_id, product_id, title, url, body, score}]
	 */
	public static function search( string $text, string $lang, int $limit = 4 ): array {
		global $wpdb;
		$q = AIA_Answers::tokens( $text );
		if ( ! $q ) return [];
		$boolean = implode( ' ', array_map( function ( $w ) { return $w . '*'; }, array_filter( $q, function ( $w ) { return mb_strlen( $w ) >= 3; } ) ) );
		$rows = [];
		if ( $boolean !== '' ) {
			$rows = $wpdb->get_results( $wpdb->prepare(
				'SELECT id, type, source, ref_id, product_id, lang, title, url, body, norm, MATCH(norm) AGAINST (%s IN BOOLEAN MODE) AS ft
				   FROM ' . self::t() . ' WHERE MATCH(norm) AGAINST (%s IN BOOLEAN MODE) ORDER BY ft DESC LIMIT 40',
				$boolean, $boolean
			), ARRAY_A );
		}
		if ( ! $rows ) {
			// Short words FULLTEXT ignores: fall back to LIKE on the two longest words.
			usort( $q, function ( $a, $b ) { return mb_strlen( $b ) <=> mb_strlen( $a ); } );
			$likes = []; $args = [];
			foreach ( array_slice( $q, 0, 2 ) as $w ) { $likes[] = 'norm LIKE %s'; $args[] = '%' . $wpdb->esc_like( $w ) . '%'; }
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, type, source, ref_id, product_id, lang, title, url, body, norm, 0 AS ft FROM ' . self::t() . ' WHERE ' . implode( ' OR ', $likes ) . ' LIMIT 40', $args ), ARRAY_A ); // phpcs:ignore
		}
		$scored = [];
		foreach ( (array) $rows as $r ) {
			$t = explode( ' ', (string) $r['norm'] );
			$shared = count( array_intersect( $q, $t ) );
			if ( ! $shared ) continue;
			$score = $shared / count( $q ) + 0.05 * (float) $r['ft'] + ( $r['lang'] === $lang ? 0.1 : 0 ) + ( $r['type'] === 'note' ? 0.1 : 0 );
			$key = $r['source'] . ':' . $r['ref_id'];
			if ( ! isset( $scored[ $key ] ) || $scored[ $key ]['score'] < $score ) { $r['score'] = round( $score, 3 ); unset( $r['norm'] ); $scored[ $key ] = $r; }
		}
		usort( $scored, function ( $a, $b ) { return $b['score'] <=> $a['score']; } );
		$min = 0.34; // at least a third of the question's words
		return array_values( array_filter( array_slice( $scored, 0, $limit ), function ( $r ) use ( $min ) { return $r['score'] >= $min; } ) );
	}

	/** The first chunks indexed for a product (its description), plus notes linked to it. */
	public static function for_product( int $product_id, int $limit = 2 ): array {
		global $wpdb;
		return (array) $wpdb->get_results( $wpdb->prepare(
			'SELECT id, type, source, ref_id, product_id, lang, title, url, body FROM ' . self::t() . ' WHERE product_id = %d OR product_ids LIKE %s ORDER BY source = %s DESC, chunk_no ASC LIMIT %d',
			$product_id, '%,' . $product_id . ',%', 'post', $limit
		), ARRAY_A );
	}

	// ── Knowledge notes (taught from the app / wp-admin) ────────────────────

	public static function get_note( int $id ): ?array {
		global $wpdb;
		$r = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::tn() . ' WHERE id = %d', $id ), ARRAY_A );
		return $r ?: null;
	}

	/** @return int[] */
	private static function note_ids(): array {
		global $wpdb;
		return array_map( 'intval', (array) $wpdb->get_col( 'SELECT id FROM ' . self::tn() . " WHERE status = 'live'" ) ); // phpcs:ignore
	}

	/** @return array|WP_Error */
	public static function save_note( int $id, array $f, int $user_id ) {
		global $wpdb;
		$old = $id ? self::get_note( $id ) : null;
		if ( $id && ! $old ) return new WP_Error( 'aiagent_not_found', 'Note not found.', [ 'status' => 404 ] );
		$row = [];
		if ( array_key_exists( 'title', $f ) ) $row['title'] = AIA_Util::cut( sanitize_text_field( (string) $f['title'] ), 190 );
		foreach ( [ 'body_en', 'body_ar' ] as $k ) if ( array_key_exists( $k, $f ) ) $row[ $k ] = trim( sanitize_textarea_field( (string) $f[ $k ] ) );
		if ( array_key_exists( 'link_url', $f ) ) $row['link_url'] = esc_url_raw( (string) $f['link_url'] );
		if ( array_key_exists( 'product_ids', $f ) || array_key_exists( 'product_id', $f ) ) {
			$ids = AIA_Util::ids( array_key_exists( 'product_ids', $f ) ? $f['product_ids'] : $f['product_id'] );
			$row['product_ids'] = AIA_Util::ids_db( $ids );
			$row['product_id']  = $ids[0] ?? 0;
		}
		if ( array_key_exists( 'status', $f ) ) $row['status'] = $f['status'] === 'draft' ? 'draft' : 'live';
		$m = array_merge( $old ?: [ 'title' => '', 'body_en' => '', 'body_ar' => '' ], $row );
		if ( trim( (string) $m['title'] ) === '' ) return new WP_Error( 'aiagent_bad_note', 'Give the note a title.', [ 'status' => 400 ] );
		if ( trim( $m['body_en'] . $m['body_ar'] ) === '' ) return new WP_Error( 'aiagent_bad_note', 'Write the note in English or Arabic.', [ 'status' => 400 ] );
		$row['updated_by'] = $user_id;
		$row['updated_at'] = AIA_Util::now_db();
		if ( $old ) {
			$wpdb->update( self::tn(), $row, [ 'id' => $id ] );
		} else {
			$row += [ 'status' => 'live', 'created_at' => $row['updated_at'] ];
			$wpdb->insert( self::tn(), $row );
			$id = (int) $wpdb->insert_id;
		}
		self::index_note( $id );
		return self::get_note( $id );
	}

	public static function delete_note( int $id ): bool {
		global $wpdb;
		if ( ! self::get_note( $id ) ) return false;
		$wpdb->delete( self::tn(), [ 'id' => $id ] );
		self::remove( 'note', $id );
		return true;
	}

	public static function notes( string $q ): array {
		global $wpdb;
		if ( $q !== '' ) {
			$like = '%' . $wpdb->esc_like( $q ) . '%';
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::tn() . ' WHERE title LIKE %s OR body_en LIKE %s OR body_ar LIKE %s ORDER BY updated_at DESC LIMIT 200', $like, $like, $like ), ARRAY_A );
		} else {
			$rows = $wpdb->get_results( 'SELECT * FROM ' . self::tn() . ' ORDER BY updated_at DESC LIMIT 200', ARRAY_A ); // phpcs:ignore
		}
		return array_map( [ __CLASS__, 'note_row' ], (array) $rows );
	}

	public static function note_row( array $n ): array {
		$u = (int) $n['updated_by'] ? get_userdata( (int) $n['updated_by'] ) : null;
		return [
			'id' => (int) $n['id'], 'status' => (string) $n['status'], 'title' => (string) $n['title'],
			'body_en' => (string) $n['body_en'], 'body_ar' => (string) $n['body_ar'], 'link_url' => (string) $n['link_url'],
			'product_id' => (int) $n['product_id'], 'product_ids' => AIA_Util::ids_from_db( $n['product_ids'] ?? '' ) ?: ( (int) $n['product_id'] ? [ (int) $n['product_id'] ] : [] ), 'updated_at' => AIA_Util::iso_db( $n['updated_at'] ), 'updated_by' => $u ? $u->display_name : '',
		];
	}
}
