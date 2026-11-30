<?php
defined( 'ABSPATH' ) || exit;

/**
 * Plugin settings, stored in one option with defaults merged on read.
 * Availability (hours, snooze, …) lives separately in AIA_Availability.
 */
class AIA_Settings {

	const OPTION = 'aia_settings';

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
			'limit_photos_day'     => 5,
			// Gemini (free tier). The key itself is stored separately (option aia_gemini_key or wp-config constant).
			'ai_enabled'           => 1,
			'ai_model_chat'        => 'gemini-flash-lite-latest',
			'ai_model_vision'      => 'gemini-flash-latest',
			'ai_model_embed'       => 'gemini-embedding-2',
			'ai_limit_chat'        => 400,              // per day; keep under Google's free daily limit
			'ai_limit_vision'      => 15,
			'ai_limit_embed'       => 800,
			'ai_reserved_pct'      => 40,               // share of chat calls kept for verified owners
			'ai_visitor_day'       => 10,               // AI answers per visitor per day
			'ai_rules'             => '',               // extra instructions added to the assistant's rules
			'case_match'           => 70,               // % photo similarity to consider a saved case
			'photo_days'           => 30,               // keep customer photos this long (unless used in a case)
			'match_high'           => 60,               // % overlap for a saved answer to be sent as is
			'match_low'            => 35,               // % overlap to offer it as "Did you mean"
			'retention_days'       => 180,
			'delete_on_uninstall'  => 0,
			'auto_update'          => 1,                // install new GitHub releases in the background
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
