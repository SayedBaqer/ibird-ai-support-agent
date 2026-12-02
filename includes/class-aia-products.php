<?php
defined( 'ABSPATH' ) || exit;

/**
 * Item search without AI: the query is parsed for a budget ("under 60", "أقل من 60"),
 * stock ("in stock", "متوفر") and a category (admin synonym list), then WooCommerce is
 * searched with real filters. Prices and stock are read live from WooCommerce.
 */
class AIA_Products {

	const LIMIT = 6;

	/** Words that mean "an incubator / hatching machine", besides the admin's word list. */
	const MACHINE_WORDS = [ 'مكينه تفريخ', 'ماكينه تفريخ', 'مكينه تفقيس', 'ماكينه تفقيس', 'مكينه', 'ماكينه', 'مكاين', 'مكائن', 'تفريخ', 'تفقيس', 'مفقس', 'مفقسه', 'مفرخه', 'مفرخ', 'فقاسه', 'فقاسات', 'حاضنه', 'حاضنات', 'incubator', 'incubators', 'hatcher', 'hatchers', 'hatching machine' ];

	/**
	 * @return array{term:string, category:string, kind:string, min:?float, max:?float, cap_min:?int, cap_max:?int, cap_rel:string, in_stock:bool}
	 *   min/max = price; cap_min/cap_max = capacity in eggs; cap_rel = bigger|smaller with no number ("أكبر من هذه").
	 */
	public static function parse( string $q ): array {
		$s = ' ' . AIA_Util::normalize( AIA_Util::digits_to_ascii( $q ) ) . ' ';
		$out = [ 'term' => '', 'category' => '', 'kind' => '', 'min' => null, 'max' => null, 'cap_min' => null, 'cap_max' => null, 'cap_rel' => '', 'in_stock' => false ];

		$num  = '(\d+(?:[.,]\d+)?)';
		$cur  = '(?:\s*(?:bd|bhd|dinar|dinars|دينار|د\.?ب))?';
		$egg  = '(?:\s*(?:eggs?|بيضه|بيضات|بيض))?';
		// Size, not money: egg counts, capacity words, bigger / smaller — unless money is mentioned.
		$money = (bool) preg_match( '/\b(?:bd|bhd|dinars?|price|cost|cheap\w*|expensive|budget)\b|دينار|سعر|ارخص|اغلي|رخيص|غالي|ميزانيه|بكم/u', $s );
		$size  = ! $money && preg_match( '/\b(?:eggs?|capacity|bigger|larger|smaller|biggest|largest|smallest|size)\b|بيض|سعه|حجم|اكبر|اصغر|اوسع|كبير|صغير|تكفي|يكفي|يتسع|تتسع/u', $s );

		// Group 1 of each = the strict words ("bigger than 48" excludes 48); the rest include the number.
		$bigger  = '(?:(bigger than|larger than|more than|over|above|>|اكبر من|اكثر من|اوسع من|فوق)|at least|min|from|علي الاقل|من)';
		$smaller = '(?:(smaller than|less than|under|below|<|اصغر من|اقل من|تحت)|up to|max|لا يزيد عن|حد اقصي)';
		if ( preg_match( '/(?:between|بين|من)\s*' . $num . ( $size ? $egg : $cur ) . '\s*(?:and|to|-|الى|و)\s*' . $num . ( $size ? $egg : $cur ) . '/u', $s, $m ) ) {
			if ( $size ) { $out['cap_min'] = (int) $m[1]; $out['cap_max'] = (int) $m[2]; } else { $out['min'] = self::num( $m[1] ); $out['max'] = self::num( $m[2] ); }
			$s = str_replace( $m[0], ' ', $s );
		}
		if ( preg_match( '/' . $smaller . '\s*' . $num . ( $size ? $egg : $cur ) . '/u', $s, $m ) || ( ! $size && preg_match( '/()(?:cheaper than|ارخص من)\s*' . $num . $cur . '/u', $s, $m ) ) ) {
			if ( $size ) $out['cap_max'] = (int) $m[2] - ( $m[1] !== '' ? 1 : 0 ); else $out['max'] = self::num( $m[2] );
			$s = str_replace( $m[0], ' ', $s );
		}
		if ( preg_match( '/' . $bigger . '\s*' . $num . ( $size ? $egg : $cur ) . '/u', $s, $m ) || ( ! $size && preg_match( '/()(?:اغلي من)\s*' . $num . $cur . '/u', $s, $m ) ) ) {
			if ( $size ) $out['cap_min'] = (int) $m[2] + ( $m[1] !== '' ? 1 : 0 ); else $out['min'] = self::num( $m[2] );
			$s = str_replace( $m[0], ' ', $s );
		}
		// "for 100 eggs" / "تكفي 100 بيضة": at least that many.
		if ( $size && $out['cap_min'] === null && $out['cap_max'] === null && preg_match( '/' . $num . '\s*(?:eggs?|بيضه|بيضات|بيض)/u', $s, $m ) ) {
			$out['cap_min'] = (int) $m[1];
			$s = str_replace( $m[0], ' ', $s );
		}
		if ( $size && $out['cap_min'] === null && $out['cap_max'] === null ) {
			if ( preg_match( '/\b(?:bigger|larger|biggest|largest)\b|اكبر|اوسع|كبير/u', $s ) ) $out['cap_rel'] = 'bigger';
			elseif ( preg_match( '/\b(?:smaller|smallest)\b|اصغر|صغير/u', $s ) ) $out['cap_rel'] = 'smaller';
		}
		$s = preg_replace( '/\b(?:bigger|larger|smaller|biggest|largest|smallest|than|capacity|size|eggs?)\b|اكبر|اصغر|اوسع|كبير|صغير|سعه|حجم|بيضه|بيضات|بيض|تكفي|يكفي|يتسع|تتسع|هذه|هذا|هذي/u', ' ', $s );
		if ( preg_match( '/\b(?:in stock|available)\b|متوفر|متاح/u', $s, $m ) ) {
			$out['in_stock'] = true;
			$s = str_replace( $m[0], ' ', $s );
		}

		// Synonyms → category (longest keyword first so "incubators" wins over "incubator").
		$map = self::synonyms();
		uksort( $map, function ( $a, $b ) { return mb_strlen( $b ) <=> mb_strlen( $a ); } );
		foreach ( $map as $word => $slug ) {
			$re = '/(?<![\p{L}\p{N}])(?:ال)?' . preg_quote( $word, '/' ) . '(?![\p{L}\p{N}])/u';
			if ( preg_match( $re, $s ) ) {
				if ( term_exists( $slug, 'product_cat' ) ) $out['category'] = $slug; // a missing category must not hide every product
				$s = preg_replace( $re, ' ', $s );
				break;
			}
		}
		// Machine words: the customer means incubators even if no category is set up.
		$mw = self::MACHINE_WORDS;
		usort( $mw, function ( $a, $b ) { return mb_strlen( $b ) <=> mb_strlen( $a ); } );
		foreach ( $mw as $w ) {
			$re = '/(?<![\p{L}\p{N}])(?:ال)?' . preg_quote( AIA_Util::normalize( $w ), '/' ) . '(?![\p{L}\p{N}])/u';
			if ( preg_match( $re, $s ) ) { $out['kind'] = 'machine'; $s = preg_replace( $re, ' ', $s ); }
		}

		$stop = [ 'i', 'im', 'a', 'an', 'the', 'for', 'to', 'of', 'me', 'my', 'want', 'need', 'looking', 'show', 'find', 'any', 'do', 'you',
			'have', 'with', 'and', 'or', 'please', 'some', 'is', 'are', 'there', 'price', 'bd', 'bhd', 'one', 'ones', 'it', 'this', 'that', 'what', 'which',
			'ابي', 'ابغي', 'اريد', 'احتاج', 'ابحث', 'عن', 'عندكم', 'عندك', 'هل', 'في', 'من', 'الى', 'لو', 'سمحت', 'ممكن', 'بكم', 'سعر', 'كم', 'دينار', 'شي', 'شيء', 'واحد', 'وحده', 'ايش', 'شو', 'وش', 'اللي', 'التي', 'الذي', 'فيه', 'فيها' ];
		$words = preg_split( '/[^\p{L}\p{N}\-]+/u', $s, -1, PREG_SPLIT_NO_EMPTY );
		$words = array_values( array_filter( $words, function ( $w ) use ( $stop ) {
			return ! in_array( $w, $stop, true ) && ( mb_strlen( $w ) > 1 || ctype_digit( $w ) );
		} ) );
		$out['term'] = implode( ' ', $words );
		return $out;
	}

	private static function num( string $s ): float {
		return (float) str_replace( ',', '.', $s );
	}

	/** Admin list: "kw1, kw2 => category-slug", one rule per line. @return array<string,string> */
	public static function synonyms(): array {
		$out = [];
		foreach ( preg_split( '/\r\n|\r|\n/', (string) AIA_Settings::get( 'synonyms' ) ) as $line ) {
			if ( strpos( $line, '=>' ) === false ) continue;
			list( $words, $slug ) = array_map( 'trim', explode( '=>', $line, 2 ) );
			$slug = sanitize_title( $slug );
			if ( $slug === '' ) continue;
			foreach ( explode( ',', $words ) as $w ) {
				$w = AIA_Util::normalize( $w );
				if ( $w !== '' ) $out[ $w ] = $slug;
			}
		}
		return $out;
	}

	/**
	 * Egg capacity of a product: "48 eggs" / "48 بيضة" in its name or text, else the number in a
	 * model name like "iB-48". Null when unknown (e.g. rings).
	 */
	public static function capacity( int $id ): ?int {
		$c = wp_cache_get( 'aia_cap_' . $id, 'aia' );
		if ( $c !== false ) return $c === -1 ? null : (int) $c;
		$p = wc_get_product( $id );
		$cap = null;
		if ( $p ) {
			$text = AIA_Util::digits_to_ascii( $p->get_name() . ' ' . wp_strip_all_tags( $p->get_short_description() . ' ' . $p->get_description() ) );
			if ( preg_match( '/(\d{2,4})\s*(?:-?\s*eggs?|بيضة|بيضه|بيض)/iu', $text, $m ) ) $cap = (int) $m[1];
			elseif ( preg_match( '/\b[A-Za-z]{1,4}-(\d{2,4})\b|\b[A-Za-z]{2,4}(\d{2,4})\b/u', $p->get_name(), $m ) ) $cap = (int) ( $m[1] !== '' ? $m[1] : $m[2] ); // model names like iB-48 / IB48
		}
		wp_cache_set( 'aia_cap_' . $id, $cap === null ? -1 : $cap, 'aia', HOUR_IN_SECONDS );
		return $cap;
	}

	/**
	 * Runs the search, relaxing it step by step when nothing matches:
	 * full phrase → each word on its own → filters only → product descriptions (knowledge index).
	 * Size questions ("bigger than 48", «أكبر من هذه») filter and sort by egg capacity.
	 * `relaxed` is true when results came only from a loose step.
	 *
	 * @return array{items:array[], parsed:array, shop_url:string, relaxed:bool}
	 */
	public static function search( string $q, int $page_product = 0 ): array {
		$p = self::parse( $q );
		$items = []; $relaxed = false; $ids = []; $by_desc = false;
		if ( class_exists( 'WooCommerce' ) ) {
			$sizeq = $p['cap_min'] !== null || $p['cap_max'] !== null || $p['cap_rel'] !== '';
			if ( $sizeq ) {
				$ids = self::by_capacity( $p, $page_product );
			} else {
				$ids  = self::query( $p, $p['term'] );
				$full = (bool) $ids;
				if ( ! $ids && $p['term'] !== '' ) {
					$sku = function_exists( 'wc_get_product_id_by_sku' ) ? (int) wc_get_product_id_by_sku( trim( $q ) ) : 0;
					if ( $sku ) { $ids = [ $sku ]; $full = true; }
				}
				if ( ! $ids && $p['term'] !== '' ) {
					// Descriptions: products whose text shares most of the question's words (any language).
					$ids  = self::by_description( $q );
					$full = $by_desc = (bool) $ids;
				}
				if ( ! $ids && strpos( $p['term'], ' ' ) !== false ) {
					$words = explode( ' ', $p['term'] );
					usort( $words, function ( $a, $b ) { return mb_strlen( $b ) <=> mb_strlen( $a ); } );
					foreach ( $words as $w ) {
						if ( mb_strlen( $w ) < 3 ) continue;
						$ids = self::query( $p, $w );
						if ( $ids ) break;
					}
				}
				if ( ! $ids && ( $p['category'] !== '' || $p['kind'] !== '' || $p['max'] !== null || $p['min'] !== null ) ) {
					$ids = $p['category'] === '' && $p['kind'] !== '' ? self::machines() : self::query( $p, '' );
					$full = $p['term'] === '';  // "machines under 60" is a real answer; "machine for my parrots X" is loose
				}
				$relaxed = $ids && ! $full;
			}
			foreach ( array_slice( $ids, 0, self::LIMIT ) as $id ) {
				$card = self::card( (int) $id );
				if ( $card ) $items[] = $card;
			}
		}
		$shop_args = [ 'post_type' => 'product', 's' => $q !== '' ? $q : ' ' ];
		return [ 'items' => $items, 'parsed' => $p, 'shop_url' => add_query_arg( $shop_args, home_url( '/' ) ), 'relaxed' => $relaxed, 'by_description' => $by_desc ];
	}

	/** Products whose descriptions match the question (normalised, stemmed words; EN and AR). @return int[] */
	private static function by_description( string $q ): array {
		$lang = preg_match( '/\p{Arabic}/u', $q ) ? 'ar' : 'en';
		$ids  = [];
		foreach ( AIA_Knowledge::search( $q, $lang, 12 ) as $k ) {
			if ( $k['type'] === 'product' && (int) $k['product_id'] && $k['score'] >= 0.5 ) $ids[] = (int) $k['product_id'];
		}
		return array_values( array_unique( $ids ) );
	}

	/** Visible products with a known egg capacity (incubators), in the machine category if there is one. @return int[] */
	private static function machines(): array {
		$p = [ 'term' => '', 'category' => '', 'kind' => '', 'min' => null, 'max' => null, 'in_stock' => false ];
		foreach ( array_values( array_unique( self::synonyms() ) ) as $slug ) {
			if ( in_array( $slug, [ 'incubators', 'incubator', 'hatchers' ], true ) && term_exists( $slug, 'product_cat' ) ) { $p['category'] = $slug; break; }
		}
		$q = new WP_Query( [ 'post_type' => 'product', 'post_status' => 'publish', 'posts_per_page' => 200, 'fields' => 'ids', 'no_found_rows' => true,
			'tax_query' => $p['category'] ? [ [ 'taxonomy' => 'product_cat', 'field' => 'slug', 'terms' => [ $p['category'] ] ] ] : [] ] ); // phpcs:ignore
		return array_values( array_filter( array_map( 'intval', (array) $q->posts ), function ( $id ) { return self::capacity( $id ) !== null; } ) );
	}

	/** Size questions: filter by egg capacity and sort (bigger → smallest that fits first; smaller → largest first). @return int[] */
	private static function by_capacity( array $p, int $page_product ): array {
		$min = $p['cap_min']; $max = $p['cap_max'];
		if ( $p['cap_rel'] !== '' && $page_product && ( $ref = self::capacity( $page_product ) ) ) {
			if ( $p['cap_rel'] === 'bigger' ) $min = $ref + 1; else $max = $ref - 1;
		}
		$rows = [];
		foreach ( self::machines() as $id ) {
			if ( $id === $page_product ) continue;
			$cap = self::capacity( $id );
			if ( $min !== null && $cap < $min ) continue;
			if ( $max !== null && $cap > $max ) continue;
			if ( $p['in_stock'] && ( $prod = wc_get_product( $id ) ) && ! $prod->is_in_stock() ) continue;
			$rows[ $id ] = $cap;
		}
		// bigger-than / at-least → next sizes up first; smaller-than / at-most → nearest smaller first;
		// "the biggest" → largest first; "the smallest" → smallest first.
		if ( $min !== null )                         asort( $rows );
		elseif ( $max !== null )                     arsort( $rows );
		elseif ( $p['cap_rel'] === 'bigger' )        arsort( $rows );
		else                                         asort( $rows );
		return array_keys( $rows );
	}

	/** @return int[] */
	private static function query( array $p, string $term ): array {
		if ( $term === '' && $p['category'] === '' && $p['min'] === null && $p['max'] === null && ! $p['in_stock'] ) return [];

		$tax = [ 'relation' => 'AND' ];
		$hidden = [];
		foreach ( [ 'exclude-from-search', 'exclude-from-catalog' ] as $slug ) {
			$t = get_term_by( 'slug', $slug, 'product_visibility' );
			if ( $t ) $hidden[] = (int) $t->term_taxonomy_id;
		}
		if ( $hidden ) $tax[] = [ 'taxonomy' => 'product_visibility', 'field' => 'term_taxonomy_id', 'terms' => $hidden, 'operator' => 'NOT IN' ];
		if ( $p['category'] !== '' ) $tax[] = [ 'taxonomy' => 'product_cat', 'field' => 'slug', 'terms' => [ $p['category'] ], 'include_children' => true ];

		$meta = [ 'relation' => 'AND' ];
		if ( $p['min'] !== null || $p['max'] !== null ) {
			$meta[] = [
				'key'     => '_price',
				'value'   => [ $p['min'] ?? 0, $p['max'] ?? 99999999 ],
				'compare' => 'BETWEEN',
				'type'    => 'DECIMAL(18,4)',
			];
		}
		if ( $p['in_stock'] ) $meta[] = [ 'key' => '_stock_status', 'value' => 'instock' ];

		$args = [
			'post_type'           => 'product',
			'post_status'         => 'publish',
			'posts_per_page'      => self::LIMIT,
			'fields'              => 'ids',
			'no_found_rows'       => true,
			'ignore_sticky_posts' => true,
			'tax_query'           => $tax,   // phpcs:ignore
			'meta_query'          => $meta,  // phpcs:ignore
		];
		if ( $term !== '' ) {
			$args['s'] = $term;
		} else {
			$args['orderby'] = 'menu_order title';
			$args['order']   = 'ASC';
		}
		$q = new WP_Query( $args );
		return array_map( 'intval', (array) $q->posts );
	}

	/** Product card data for the widget; null for products customers can't see. */
	public static function card( int $id ): ?array {
		$product = wc_get_product( $id );
		if ( ! $product || $product->get_status() !== 'publish' || ! $product->is_visible() ) return null;

		$img = $product->get_image_id() ? wp_get_attachment_image_url( $product->get_image_id(), 'woocommerce_thumbnail' ) : '';
		if ( ! $img && function_exists( 'wc_placeholder_img_src' ) ) $img = wc_placeholder_img_src( 'woocommerce_thumbnail' );

		$simple = $product->is_type( 'simple' ) && $product->is_purchasable() && $product->is_in_stock();
		return [
			'id'        => $id,
			'name'      => html_entity_decode( wp_strip_all_tags( $product->get_name() ), ENT_QUOTES, 'UTF-8' ),
			'price'     => trim( html_entity_decode( wp_strip_all_tags( $product->get_price_html() ), ENT_QUOTES, 'UTF-8' ) ),
			'in_stock'  => $product->is_in_stock(),
			'image'     => (string) $img,
			'url'       => get_permalink( $id ),
			'cart_url'  => $simple ? add_query_arg( 'add-to-cart', $id, get_permalink( $id ) ) : '',
			'variable'  => ! $simple && $product->is_type( 'variable' ),
		];
	}
}
