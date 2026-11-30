<?php
defined( 'ABSPATH' ) || exit;

/** Small shared helpers (PHP 7.4 compatible). */
class AIA_Util {

	/** Unix time → ISO 8601 UTC ("2026-11-30T09:00:00Z"); null stays null. */
	public static function iso( ?int $ts ): ?string {
		return $ts ? gmdate( 'Y-m-d\TH:i:s\Z', $ts ) : null;
	}

	/** UTC MySQL DATETIME → ISO 8601 UTC. */
	public static function iso_db( ?string $dt ): ?string {
		if ( ! $dt || strpos( $dt, '0000' ) === 0 ) return null;
		$ts = strtotime( $dt . ' UTC' );
		return $ts ? self::iso( $ts ) : null;
	}

	public static function now_db(): string {
		return current_time( 'mysql', true );
	}

	/** Arabic-Indic and Persian digits → ASCII digits (everything else unchanged). */
	public static function digits_to_ascii( string $s ): string {
		return strtr( $s, [
			'٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
			'۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
			'٫' => '.',
		] );
	}

	public static function digits( string $s ): string {
		return preg_replace( '/\D+/', '', self::digits_to_ascii( $s ) );
	}

	/** A mobile as international digits for wa.me (local 8-digit numbers get the country code). */
	public static function intl_mobile( string $mobile ): string {
		$d = self::digits( $mobile );
		if ( strpos( $d, '00' ) === 0 ) $d = substr( $d, 2 );
		if ( strlen( $d ) === 8 ) $d = AIA_Util::digits( (string) AIA_Settings::get( 'country_code' ) ) . $d;
		return $d;
	}

	/**
	 * Two phone numbers belong to the same line when their last 8 digits match
	 * (country codes and leading zeros are written in many ways).
	 */
	public static function same_phone( string $a, string $b ): bool {
		$a = self::digits( $a ); $b = self::digits( $b );
		if ( strlen( $a ) < 7 || strlen( $b ) < 7 ) return false;
		$n = min( 8, strlen( $a ), strlen( $b ) );
		return substr( $a, -$n ) === substr( $b, -$n );
	}

	public static function wa_link( string $number, string $text ): string {
		$n = self::digits( $number );
		if ( $n === '' ) return '';
		return 'https://wa.me/' . $n . ( $text !== '' ? '?text=' . rawurlencode( $text ) : '' );
	}

	/** Multibyte-safe cut with an ellipsis. */
	public static function cut( string $s, int $len ): string {
		$s = trim( preg_replace( '/\s+/u', ' ', $s ) );
		if ( function_exists( 'mb_strlen' ) && mb_strlen( $s ) > $len ) return rtrim( mb_substr( $s, 0, $len - 1 ) ) . '…';
		if ( ! function_exists( 'mb_strlen' ) && strlen( $s ) > $len ) return rtrim( substr( $s, 0, $len - 1 ) ) . '…';
		return $s;
	}

	/**
	 * Product IDs from a list, "10, 11 14" or a single number → unique positive ints.
	 * Stored as ",10,11,14," so one product can be found with LIKE '%,11,%'.
	 */
	public static function ids( $v ): array {
		$list = is_array( $v ) ? $v : preg_split( '/[^0-9]+/', (string) $v, -1, PREG_SPLIT_NO_EMPTY );
		return array_slice( array_values( array_unique( array_filter( array_map( 'absint', (array) $list ) ) ) ), 0, 50 );
	}

	public static function ids_db( array $ids ): string {
		return $ids ? ',' . implode( ',', $ids ) . ',' : '';
	}

	public static function ids_from_db( ?string $s ): array {
		return self::ids( (string) $s );
	}

	public static function lang( $v ): string {
		return $v === 'ar' ? 'ar' : 'en';
	}

	/**
	 * Arabic normalisation for matching: strip diacritics and tatweel, unify alef forms,
	 * alef maqsura → yaa, taa marbuta → haa. Latin text is lower-cased.
	 */
	public static function normalize( string $s ): string {
		$s = function_exists( 'mb_strtolower' ) ? mb_strtolower( $s ) : strtolower( $s );
		$s = preg_replace( '/[\x{064B}-\x{065F}\x{0670}\x{0640}]/u', '', $s );
		$s = strtr( $s, [ 'أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ٱ' => 'ا', 'ى' => 'ي', 'ة' => 'ه', 'ؤ' => 'و', 'ئ' => 'ي' ] );
		return trim( preg_replace( '/\s+/u', ' ', $s ) );
	}
}
