<?php
defined( 'ABSPATH' ) || exit;

/**
 * Item search without AI: the query is parsed for a budget ("under 60", "أقل من 60"),
 * stock ("in stock", "متوفر") and a category (admin synonym list), then WooCommerce is
 * searched with real filters. Prices and stock are read live from WooCommerce.
 */
class AIA_Products {

	const LIMIT = 6;

	/** @return array{term:string, category:string, min:?float, max:?float, in_stock:bool} */
	public static function parse( string $q ): array {
		$s = ' ' . AIA_Util::normalize( AIA_Util::digits_to_ascii( $q ) ) . ' ';
		$out = [ 'term' => '', 'category' => '', 'min' => null, 'max' => null, 'in_stock' => false ];

		$num = '(\d+(?:[.,]\d+)?)';
		$cur = '(?:\s*(?:bd|bhd|dinar|dinars|دينار|د\.?ب))?';
		if ( preg_match( '/(?:between|من)\s*' . $num . $cur . '\s*(?:and|to|-|الى|و)\s*' . $num . $cur . '/u', $s, $m ) ) {
			$out['min'] = self::num( $m[1] ); $out['max'] = self::num( $m[2] );
			$s = str_replace( $m[0], ' ', $s );
		}
		if ( preg_match( '/(?:under|below|less than|cheaper than|max|up to|<|اقل من|تحت|ارخص من|حد اقصي|لا يزيد عن)\s*' . $num . $cur . '/u', $s, $m ) ) {
			$out['max'] = self::num( $m[1] );
			$s = str_replace( $m[0], ' ', $s );
		}
		if ( preg_match( '/(?:over|above|more than|from|min|>|اكثر من|فوق|اغلي من)\s*' . $num . $cur . '/u', $s, $m ) ) {
			$out['min'] = self::num( $m[1] );
			$s = str_replace( $m[0], ' ', $s );
		}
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
				$out['category'] = $slug;
				$s = preg_replace( $re, ' ', $s );
				break;
			}
		}

		$stop = [ 'i', 'im', 'a', 'an', 'the', 'for', 'to', 'of', 'me', 'my', 'want', 'need', 'looking', 'show', 'find', 'any', 'do', 'you',
			'have', 'with', 'and', 'or', 'please', 'some', 'is', 'are', 'there', 'price', 'bd', 'bhd',
			'ابي', 'ابغي', 'اريد', 'احتاج', 'ابحث', 'عن', 'عندكم', 'عندك', 'هل', 'في', 'من', 'الى', 'لو', 'سمحت', 'ممكن', 'بكم', 'سعر', 'كم', 'دينار' ];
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
	 * Runs the search, relaxing it step by step when nothing matches:
	 * full phrase → each word on its own → filters only.
	 * `relaxed` is true when results came only from a relaxed step, i.e. they may not be
	 * what a typed question was about ("Can I return an opened incubator?").
	 *
	 * @return array{items:array[], parsed:array, shop_url:string, relaxed:bool}
	 */
	public static function search( string $q ): array {
		$p = self::parse( $q );
		$items = [];
		$relaxed = false;
		if ( class_exists( 'WooCommerce' ) ) {
			$ids = self::query( $p, $p['term'] );
			$full = (bool) $ids;
			if ( ! $ids && $p['term'] !== '' ) {
				$sku = function_exists( 'wc_get_product_id_by_sku' ) ? (int) wc_get_product_id_by_sku( trim( $q ) ) : 0;
				if ( $sku ) $ids = [ $sku ];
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
			if ( ! $ids && $p['term'] !== '' && ( $p['category'] !== '' || $p['max'] !== null || $p['min'] !== null ) ) {
				$ids = self::query( $p, '' );
			}
			$relaxed = $ids && ! $full;
			foreach ( $ids as $id ) {
				$card = self::card( (int) $id );
				if ( $card ) $items[] = $card;
			}
		}
		$shop_args = [ 'post_type' => 'product', 's' => $q !== '' ? $q : ' ' ];
		return [ 'items' => $items, 'parsed' => $p, 'shop_url' => add_query_arg( $shop_args, home_url( '/' ) ), 'relaxed' => $relaxed ];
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
