<?php
defined( 'ABSPATH' ) || exit;

/**
 * Sales lookups for the warranty check.
 *
 * Uses iStock Suite's isb_bridge()->find_sale_by_serial() / find_sale_by_number() when the
 * installed iStock Suite has them. Older iStock Suite versions don't, so this class reads the
 * same iStock billing tables directly, read-only, with the same rules: issued invoices only
 * (drafts and voided ignored), one serial per unit, exact case-insensitive serial match, and
 * the customer's phone digits returned only for comparison.
 */
class AIA_Sales {

	public static function bridge(): bool {
		return function_exists( 'isb_bridge' ) && method_exists( isb_bridge(), 'find_sale_by_serial' ) && method_exists( isb_bridge(), 'find_sale_by_number' );
	}

	/** iStock billing tables present (iStock Suite installed, any version). */
	public static function tables(): bool {
		static $ok = null;
		if ( $ok === null ) {
			global $wpdb;
			$t  = $wpdb->prefix . 'isb_document_items';
			$ok = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $t ) ) === $t;
		}
		return $ok;
	}

	public static function available(): bool {
		return self::bridge() || self::tables();
	}

	public static function by_serial( string $serial ): ?array {
		if ( self::bridge() ) return isb_bridge()->find_sale_by_serial( $serial );
		if ( ! self::tables() ) return null;
		global $wpdb;
		$serial = trim( $serial );
		if ( $serial === '' ) return null;
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT i.*, d.id AS doc_id FROM {$wpdb->prefix}isb_document_items i
			   JOIN {$wpdb->prefix}isb_documents d ON d.id = i.document_id
			  WHERE d.doc_type = 'invoice' AND d.status NOT IN ( 'draft', 'void' ) AND i.serial LIKE %s
			  ORDER BY d.issue_date DESC, d.id DESC LIMIT 20",
			'%' . $wpdb->esc_like( $serial ) . '%'
		), ARRAY_A );
		foreach ( (array) $rows as $row ) {
			foreach ( self::split( (string) $row['serial'] ) as $s ) {
				if ( strcasecmp( $s, $serial ) === 0 ) {
					$sale = self::document( (int) $row['doc_id'] );
					if ( ! $sale ) return null;
					$sale['item'] = self::item( $row, $s );
					return $sale;
				}
			}
		}
		return null;
	}

	public static function by_number( string $number ): ?array {
		if ( self::bridge() ) return isb_bridge()->find_sale_by_number( $number );
		if ( ! self::tables() ) return null;
		global $wpdb;
		$number = ltrim( trim( $number ), '#' );
		if ( $number === '' ) return null;
		$doc_id = (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT id FROM {$wpdb->prefix}isb_documents WHERE doc_type = 'invoice' AND doc_number = %s AND status NOT IN ( 'draft', 'void' ) LIMIT 1",
			$number
		) );
		if ( ! $doc_id && ctype_digit( $number ) && function_exists( 'wc_get_order' ) ) {
			$order = wc_get_order( (int) $number );
			if ( $order && method_exists( $order, 'get_meta' ) ) $doc_id = (int) $order->get_meta( '_isb_invoice_id' );
		}
		if ( ! $doc_id ) return null;
		$sale = self::document( $doc_id );
		if ( ! $sale ) return null;
		$sale['items'] = [];
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}isb_document_items WHERE document_id = %d ORDER BY sort_order ASC, id ASC", $doc_id ), ARRAY_A ) as $row ) {
			$sale['items'][] = self::item( $row, '' );
		}
		return $sale;
	}

	private static function split( string $text ): array {
		return array_values( array_filter( array_map( 'trim', preg_split( '/[\r\n,]+/', $text ) ?: [] ), 'strlen' ) );
	}

	private static function document( int $doc_id ): ?array {
		global $wpdb;
		$doc = $wpdb->get_row( $wpdb->prepare(
			"SELECT id, doc_number, status, customer_id, contact_phone, issue_date FROM {$wpdb->prefix}isb_documents
			  WHERE id = %d AND doc_type = 'invoice' AND status NOT IN ( 'draft', 'void' )",
			$doc_id
		), ARRAY_A );
		if ( ! $doc ) return null;
		$phones = [ (string) $doc['contact_phone'] ];
		if ( ! empty( $doc['customer_id'] ) ) {
			$c = $wpdb->get_row( $wpdb->prepare( "SELECT mobile, phone FROM {$wpdb->prefix}isb_customers WHERE id = %d", (int) $doc['customer_id'] ), ARRAY_A );
			if ( $c ) { $phones[] = (string) $c['mobile']; $phones[] = (string) $c['phone']; }
		}
		$digits = array_values( array_unique( array_filter( array_map( function ( $p ) { return preg_replace( '/\D+/', '', $p ); }, $phones ), 'strlen' ) ) );
		return [ 'doc_id' => (int) $doc['id'], 'doc_number' => (string) $doc['doc_number'], 'issue_date' => (string) $doc['issue_date'], 'status' => (string) $doc['status'], 'phones' => $digits ];
	}

	private static function item( array $row, string $serial ): array {
		return [
			'product_id' => (int) ( $row['woo_product_id'] ?? 0 ), 'variation_id' => (int) ( $row['woo_variation_id'] ?? 0 ),
			'name' => (string) ( $row['name'] ?? '' ), 'sku' => (string) ( $row['sku'] ?? '' ), 'warranty' => (string) ( $row['warranty'] ?? '' ),
			'serial' => $serial, 'serials' => self::split( (string) ( $row['serial'] ?? '' ) ), 'qty' => (float) ( $row['qty'] ?? 0 ),
		];
	}
}
