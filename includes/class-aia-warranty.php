<?php
defined( 'ABSPATH' ) || exit;

/**
 * Warranty check against iStock Suite invoices (serial + warranty per line), through
 * the read-only `isb_bridge()` sales lookups. Nothing is shown unless the mobile
 * matches the invoice's customer: serials and invoice numbers are sequential.
 */
class AIA_Warranty {

	public static function available(): bool {
		return function_exists( 'isb_bridge' ) && method_exists( isb_bridge(), 'find_sale_by_serial' ) && method_exists( isb_bridge(), 'find_sale_by_number' );
	}

	/**
	 * @return array{ok:bool, reason?:string, lines?:array[]}
	 *   reason: unavailable | nomatch. Not-found and wrong-mobile both give "nomatch".
	 */
	public static function lookup( string $input, string $mobile ): array {
		$input = trim( AIA_Util::digits_to_ascii( $input ) );
		$istock = self::available();
		if ( ! $istock && ! AIA_Legacy::table_exists( 'serial_registry' ) ) return [ 'ok' => false, 'reason' => 'unavailable' ];
		if ( $input === '' || AIA_Util::digits( $mobile ) === '' ) return [ 'ok' => false, 'reason' => 'nomatch' ];

		$lines = [];
		$sale  = $istock ? isb_bridge()->find_sale_by_serial( $input ) : null;
		if ( $sale ) {
			$lines = [ $sale['item'] ];
		} elseif ( $istock ) {
			$sale = isb_bridge()->find_sale_by_number( $input );
			if ( $sale ) {
				foreach ( (array) $sale['items'] as $it ) {
					if ( trim( (string) $it['warranty'] ) !== '' || ! empty( $it['serials'] ) ) $lines[] = $it;
				}
			}
		}
		if ( $sale ) {
			if ( ! self::phone_ok( $mobile, (array) $sale['phones'] ) ) return [ 'ok' => false, 'reason' => 'nomatch' ];
			$out = [];
			foreach ( $lines as $it ) $out[] = self::describe_line( $it, (string) $sale['issue_date'] );
			return [ 'ok' => true, 'lines' => $out ];
		}

		// Fallback: the serial register kept by AI Support Agent 1.x.
		$old = AIA_Legacy::find_serial( $input );
		if ( $old && self::phone_ok( $mobile, [ $old['phone'] ] ) ) {
			return [ 'ok' => true, 'lines' => [ self::describe_dates( $old['model'], $input, $old['purchased'], $old['until'] ) ] ];
		}
		return [ 'ok' => false, 'reason' => 'nomatch' ];
	}

	/** A line with an explicit warranty end date (1.x register). */
	public static function describe_dates( string $name, string $serial, ?string $purchased, ?string $until ): array {
		$tz  = wp_timezone();
		$p   = $purchased ? DateTimeImmutable::createFromFormat( '!Y-m-d', substr( $purchased, 0, 10 ), $tz ) : false;
		$u   = $until ? DateTimeImmutable::createFromFormat( '!Y-m-d', substr( $until, 0, 10 ), $tz ) : false;
		$res = [ 'name' => $name, 'product_id' => 0, 'serial' => $serial, 'purchased' => $p ? $p->format( 'd/m/Y' ) : '', 'label' => '', 'status' => 'unknown', 'expires' => '', 'days_left' => 0 ];
		if ( ! $u ) return $res;
		$today = new DateTimeImmutable( 'today', $tz );
		$res['expires'] = $u->format( 'd/m/Y' );
		if ( $u >= $today ) { $res['status'] = 'active'; $res['days_left'] = (int) $today->diff( $u )->days; }
		else $res['status'] = 'expired';
		return $res;
	}

	private static function phone_ok( string $mobile, array $phones ): bool {
		foreach ( $phones as $p ) {
			if ( AIA_Util::same_phone( $mobile, (string) $p ) ) return true;
		}
		return false;
	}

	/** @return array{name:string, product_id:int, serial:string, purchased:string, label:string, status:string, expires:string, days_left:int} */
	public static function describe_line( array $it, string $issue_date ): array {
		$name = (string) $it['name'];
		if ( $name === '' && ! empty( $it['product_id'] ) ) $name = get_the_title( (int) $it['product_id'] );
		$serial = (string) ( $it['serial'] ?? '' );
		if ( $serial === '' && ! empty( $it['serials'] ) ) $serial = implode( ', ', (array) $it['serials'] );

		$tz    = wp_timezone();
		$start = $issue_date ? DateTimeImmutable::createFromFormat( '!Y-m-d', substr( $issue_date, 0, 10 ), $tz ) : false;
		$per   = self::period( (string) $it['warranty'] );
		$res   = [
			'name'       => $name,
			'product_id' => (int) ( $it['product_id'] ?? 0 ),
			'serial'     => $serial,
			'purchased'  => $start ? $start->format( 'd/m/Y' ) : '',
			'label'      => (string) $it['warranty'],
			'status'     => 'unknown',
			'expires'    => '',
			'days_left'  => 0,
		];
		if ( ! $start ) return $res;
		if ( $per['kind'] === 'lifetime' ) { $res['status'] = 'lifetime'; return $res; }
		if ( $per['kind'] !== 'period' ) return $res;

		$end   = $start->modify( '+' . $per['months'] . ' months' )->modify( '+' . $per['days'] . ' days' );
		$today = new DateTimeImmutable( 'today', $tz );
		$res['expires'] = $end->format( 'd/m/Y' );
		if ( $end >= $today ) {
			$res['status']    = 'active';
			$res['days_left'] = (int) $today->diff( $end )->days;
		} else {
			$res['status'] = 'expired';
		}
		return $res;
	}

	/**
	 * Warranty label → length. Accepts the iStock presets ("1 Year", "6 Months",
	 * "Lifetime") and common free text in English or Arabic ("سنتين", "6 شهور").
	 *
	 * @return array{kind:string, months?:int, days?:int}  kind: period | lifetime | unknown
	 */
	public static function period( string $label ): array {
		$l = AIA_Util::normalize( AIA_Util::digits_to_ascii( $label ) );
		if ( $l === '' ) return [ 'kind' => 'unknown' ];
		if ( preg_match( '/life\s*time|مدي الحياه/u', $l ) ) return [ 'kind' => 'lifetime' ];

		if ( preg_match( '/(\d+)\s*(?:years?|yrs?|سنه|سنوات|سنين|عام|اعوام)/u', $l, $m ) ) return [ 'kind' => 'period', 'months' => 12 * (int) $m[1], 'days' => 0 ];
		if ( preg_match( '/(\d+)\s*(?:months?|mos?|شهر|اشهر|شهور)/u', $l, $m ) ) return [ 'kind' => 'period', 'months' => (int) $m[1], 'days' => 0 ];
		if ( preg_match( '/(\d+)\s*(?:weeks?|اسبوع|اسابيع)/u', $l, $m ) ) return [ 'kind' => 'period', 'months' => 0, 'days' => 7 * (int) $m[1] ];
		if ( preg_match( '/(\d+)\s*(?:days?|يوم|ايام)/u', $l, $m ) ) return [ 'kind' => 'period', 'months' => 0, 'days' => (int) $m[1] ];

		// Arabic dual and singular words without a number.
		if ( preg_match( '/سنتين|سنتان|عامين/u', $l ) ) return [ 'kind' => 'period', 'months' => 24, 'days' => 0 ];
		if ( preg_match( '/شهرين|شهران/u', $l ) )        return [ 'kind' => 'period', 'months' => 2, 'days' => 0 ];
		if ( preg_match( '/^(?:a |one )?year$|^سنه$|^عام$/u', $l ) ) return [ 'kind' => 'period', 'months' => 12, 'days' => 0 ];
		if ( preg_match( '/^(?:a |one )?month$|^شهر$/u', $l ) )      return [ 'kind' => 'period', 'months' => 1, 'days' => 0 ];
		return [ 'kind' => 'unknown' ];
	}

	/** Customer-facing reply text for a successful lookup. */
	public static function reply( array $lines, string $lang ): string {
		if ( ! $lines ) return AIA_I18n::t( 'w_no_lines', $lang );
		$parts = [];
		foreach ( $lines as $l ) {
			$name = $l['name'] !== '' ? $l['name'] : '—';
			switch ( $l['status'] ) {
				case 'active':   $s = AIA_I18n::t( 'w_active', $lang, $name, $l['purchased'], $l['expires'], $l['days_left'] ); break;
				case 'expired':  $s = AIA_I18n::t( 'w_expired', $lang, $name, $l['purchased'], $l['expires'] ); break;
				case 'lifetime': $s = AIA_I18n::t( 'w_lifetime', $lang, $name, $l['purchased'] ); break;
				default:         $s = AIA_I18n::t( 'w_unknown', $lang, $name, $l['purchased'] ?: '—' );
			}
			if ( $l['serial'] !== '' ) $s .= "\n" . AIA_I18n::t( 'w_serial', $lang, $l['serial'] );
			$parts[] = $s;
		}
		return implode( "\n\n", $parts ) . "\n\n" . AIA_I18n::t( 'w_follow', $lang );
	}
}
