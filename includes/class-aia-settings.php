<?php
defined( 'ABSPATH' ) || exit;

/**
 * Plugin settings, stored in one option with defaults merged on read.
 * Availability (hours, snooze, …) lives separately in AIA_Availability.
 */
class AIA_Settings {

	const OPTION = 'aiagent_settings';

	private static ?array $cache = null;

	public static function defaults(): array {
		return [
			'enabled'              => 1,
			'brand_name'           => 'iBird',
			'color'                => '#1f6f43',
			'position'             => 'right',          // right | left
			'hide_on_checkout'     => 1,
			'whatsapp_number'      => '',               // international digits, e.g. 97333334444
			'country_code'         => '973',            // prefix for local mobiles (8 digits in Bahrain)
			'wait_minutes'         => 3,
			'greeting_en'          => '',
			'greeting_ar'          => '',
			'offline_en'           => '',
			'offline_ar'           => '',
			'notify_email'         => '',               // optional e-mail copy of every hand-off
			'synonyms'             => "فقاسة, فقاسات, حاضنة, incubator, incubators => incubators\nحلقة, حلقات, رينج, ring, rings => rings",
			'limit_messages_day'   => 60,
			'limit_lookups_hour'   => 5,
			'limit_handoffs_day'   => 5,
			'limit_convs_day'      => 15,
			'match_high'           => 60,               // % overlap for a saved answer to be sent as is
			'match_low'            => 35,               // % overlap to offer it as "Did you mean"
			'retention_days'       => 180,
			'delete_on_uninstall'  => 0,
		];
	}

	public static function all(): array {
		if ( self::$cache === null ) {
			$saved       = get_option( self::OPTION, [] );
			self::$cache = array_merge( self::defaults(), is_array( $saved ) ? $saved : [] );
		}
		return self::$cache;
	}

	/** @return mixed */
	public static function get( string $key ) {
		$all = self::all();
		return $all[ $key ] ?? null;
	}

	public static function update( array $values ): void {
		$clean = array_intersect_key( $values, self::defaults() );
		update_option( self::OPTION, array_merge( self::all(), $clean ), false );
		self::$cache = null;
	}

	/** Customer-facing text: the saved override, or the built-in string ($fallback key, default $key). */
	public static function text( string $key, string $lang, string $fallback = '' ): string {
		$lang  = $lang === 'ar' ? 'ar' : 'en';
		$saved = trim( (string) self::get( $key . '_' . $lang ) );
		return $saved !== '' ? $saved : AIA_I18n::t( $fallback !== '' ? $fallback : $key, $lang );
	}
}
