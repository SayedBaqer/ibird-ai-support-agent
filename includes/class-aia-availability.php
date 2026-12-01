<?php
defined( 'ABSPATH' ) || exit;

/**
 * Decides whether customers can reach a person right now.
 *
 * Effective state, first match wins (SPEC-v3 §7):
 *   stopped → snoozed → holiday → closed_hours → no_staff → online
 *
 * Snooze ends by itself: `snooze_until` is compared on every read, no cron needed.
 * Working hours are evaluated in the site's time zone (Settings → General).
 */
class AIA_Availability {

	const OPTION   = 'aia_availability';
	const DUTY_KEY = 'aia_on_duty';
	const DAYS     = [ 'sun', 'mon', 'tue', 'wed', 'thu', 'fri', 'sat' ];

	public static function defaults(): array {
		$day = [ [ '09:00', '21:00' ] ];
		return [
			'schedule'     => [ 'sat' => $day, 'sun' => $day, 'mon' => $day, 'tue' => $day, 'wed' => $day, 'thu' => $day, 'fri' => [] ],
			'holidays'     => [],
			'stopped'      => 0,
			'snooze_until' => 0,
			'changed_by'   => 0,
			'changed_at'   => 0,
			'last_action'  => '',
		];
	}

	public static function get(): array {
		$saved = get_option( self::OPTION, [] );
		return array_merge( self::defaults(), is_array( $saved ) ? $saved : [] );
	}

	private static function save( array $a ): void {
		update_option( self::OPTION, $a, false );
	}

	// ── State ───────────────────────────────────────────────────────────────

	/**
	 * @return array{state:string, online:bool, until:?int, next_open_at:?int}
	 *         `until` = when a snooze ends; `next_open_at` = next time chat should be open
	 *         by the schedule (null when unknown, e.g. stopped or nobody on duty).
	 */
	public static function state( ?int $now = null ): array {
		$now = $now ?? time();
		$a   = self::get();

		if ( ! empty( $a['stopped'] ) ) {
			return [ 'state' => 'stopped', 'online' => false, 'until' => null, 'next_open_at' => null ];
		}
		$snooze = (int) $a['snooze_until'];
		if ( $snooze > $now ) {
			// Chat reopens when the snooze ends if that falls inside working hours, otherwise at the next opening.
			$reopen = self::in_hours( $a, $snooze ) && ! self::is_holiday( $a, $snooze ) ? $snooze : self::next_open( $a, $snooze );
			return [ 'state' => 'snoozed', 'online' => false, 'until' => $snooze, 'next_open_at' => $reopen ];
		}
		if ( self::is_holiday( $a, $now ) ) {
			return [ 'state' => 'holiday', 'online' => false, 'until' => null, 'next_open_at' => self::next_open( $a, $now ) ];
		}
		if ( ! self::in_hours( $a, $now ) ) {
			return [ 'state' => 'closed_hours', 'online' => false, 'until' => null, 'next_open_at' => self::next_open( $a, $now ) ];
		}
		if ( ! self::on_duty_users() ) {
			return [ 'state' => 'no_staff', 'online' => false, 'until' => null, 'next_open_at' => null ];
		}
		return [ 'state' => 'online', 'online' => true, 'until' => null, 'next_open_at' => null ];
	}

	public static function is_online(): bool {
		return self::state()['online'];
	}

	// ── Schedule maths ──────────────────────────────────────────────────────

	/**
	 * Absolute opening intervals [start, end) (Unix time) from yesterday up to $days ahead.
	 * A shift whose end is not after its start runs past midnight (e.g. 20:00–02:00).
	 * Holiday dates contribute no intervals.
	 *
	 * @return array<int, array{0:int, 1:int}>
	 */
	public static function intervals( array $a, int $from, int $days = 14 ): array {
		$tz    = wp_timezone();
		$today = ( new DateTimeImmutable( '@' . $from ) )->setTimezone( $tz )->setTime( 0, 0 );
		$out   = [];
		for ( $i = -1; $i <= $days; $i++ ) {
			$date = $today->modify( ( $i >= 0 ? '+' : '' ) . $i . ' day' );
			if ( in_array( $date->format( 'Y-m-d' ), (array) $a['holidays'], true ) ) continue;
			$key    = self::DAYS[ (int) $date->format( 'w' ) ];
			$shifts = (array) ( $a['schedule'][ $key ] ?? [] );
			foreach ( $shifts as $shift ) {
				$s = self::minutes( (string) ( $shift[0] ?? '' ) );
				$e = self::minutes( (string) ( $shift[1] ?? '' ) );
				if ( $s === null || $e === null || $s === $e ) continue;
				$start = $date->modify( '+' . $s . ' minutes' )->getTimestamp();
				$end   = $date->modify( '+' . ( $e > $s ? $e : $e + 1440 ) . ' minutes' )->getTimestamp();
				$out[] = [ $start, $end ];
			}
		}
		usort( $out, function ( $x, $y ) { return $x[0] <=> $y[0]; } );
		return $out;
	}

	public static function in_hours( array $a, int $now ): bool {
		foreach ( self::intervals( $a, $now, 1 ) as $iv ) {
			if ( $now >= $iv[0] && $now < $iv[1] ) return true;
		}
		return false;
	}

	/** Start of the first opening interval strictly after $after (null if none in 14 days). */
	public static function next_open( array $a, int $after ): ?int {
		foreach ( self::intervals( $a, $after ) as $iv ) {
			if ( $iv[0] > $after ) return $iv[0];
		}
		return null;
	}

	public static function is_holiday( array $a, int $now ): bool {
		$d = ( new DateTimeImmutable( '@' . $now ) )->setTimezone( wp_timezone() )->format( 'Y-m-d' );
		return in_array( $d, (array) $a['holidays'], true );
	}

	/** "09:30" → 570; null when malformed. "24:00" is allowed as end of day. */
	public static function minutes( string $hhmm ): ?int {
		if ( ! preg_match( '/^(\d{1,2}):(\d{2})$/', trim( $hhmm ), $m ) ) return null;
		$h = (int) $m[1]; $i = (int) $m[2];
		if ( $h > 24 || $i > 59 || ( $h === 24 && $i > 0 ) ) return null;
		return $h * 60 + $i;
	}

	// ── Actions (from the app or wp-admin) ──────────────────────────────────

	public static function stop( int $user_id ): void {
		$a = self::get();
		$a['stopped'] = 1;
		$a['snooze_until'] = 0;
		self::stamp( $a, $user_id, 'stop' );
		self::log( $user_id, 'stop', '' );
	}

	/** Snooze for N minutes, or until a time. Returns the end time. */
	public static function snooze( int $user_id, int $until ): int {
		$a = self::get();
		$a['stopped'] = 0;
		$a['snooze_until'] = $until;
		self::stamp( $a, $user_id, 'snooze' );
		self::log( $user_id, 'snooze', gmdate( 'c', $until ) );
		return $until;
	}

	/** Resolves the snooze request (`minutes`, or `until` = "next_open" / ISO time) to a Unix time. */
	public static function snooze_end( array $req, ?int $now = null ) {
		$now = $now ?? time();
		if ( isset( $req['minutes'] ) && (int) $req['minutes'] > 0 ) {
			return $now + min( (int) $req['minutes'], 14 * 1440 ) * 60;
		}
		$until = (string) ( $req['until'] ?? '' );
		if ( $until === 'next_open' ) {
			$next = self::next_open( self::get(), $now );
			return $next ?: new WP_Error( 'aiagent_no_opening', 'No opening time in the next 14 days. Check the working hours.', [ 'status' => 400 ] );
		}
		if ( $until !== '' ) {
			$ts = strtotime( $until );
			if ( $ts && $ts > $now && $ts < $now + 14 * DAY_IN_SECONDS ) return $ts;
		}
		return new WP_Error( 'aiagent_bad_snooze', 'Give minutes, or until = "next_open" or a future time within 14 days.', [ 'status' => 400 ] );
	}

	public static function resume( int $user_id ): void {
		$a = self::get();
		$a['stopped'] = 0;
		$a['snooze_until'] = 0;
		self::stamp( $a, $user_id, 'resume' );
		self::log( $user_id, 'resume', '' );
	}

	/** Saves working hours / holidays (already validated by clean_schedule / clean_holidays). */
	public static function save_hours( int $user_id, ?array $schedule, ?array $holidays ): void {
		$a = self::get();
		if ( $schedule !== null ) $a['schedule'] = $schedule;
		if ( $holidays !== null ) $a['holidays'] = $holidays;
		self::stamp( $a, $user_id, 'schedule' );
		self::log( $user_id, 'schedule', '' );
	}

	private static function stamp( array $a, int $user_id, string $action ): void {
		$a['changed_by']  = $user_id;
		$a['changed_at']  = time();
		$a['last_action'] = $action;
		self::save( $a );
	}

	// ── Validation ──────────────────────────────────────────────────────────

	/** @return array|WP_Error  { sat: [["09:00","13:00"], …], … } */
	public static function clean_schedule( $raw ) {
		if ( ! is_array( $raw ) ) return new WP_Error( 'aiagent_bad_schedule', 'Schedule must be an object of weekdays.', [ 'status' => 400 ] );
		$out = [];
		foreach ( self::DAYS as $d ) {
			$out[ $d ] = [];
			foreach ( (array) ( $raw[ $d ] ?? [] ) as $shift ) {
				$s = (string) ( $shift[0] ?? '' ); $e = (string) ( $shift[1] ?? '' );
				if ( self::minutes( $s ) === null || self::minutes( $e ) === null || self::minutes( $s ) === self::minutes( $e ) ) {
					return new WP_Error( 'aiagent_bad_schedule', sprintf( 'Bad shift on %s: use HH:MM to HH:MM.', $d ), [ 'status' => 400 ] );
				}
				$out[ $d ][] = [ self::pad( $s ), self::pad( $e ) ];
			}
			if ( count( $out[ $d ] ) > 4 ) return new WP_Error( 'aiagent_bad_schedule', 'At most 4 shifts per day.', [ 'status' => 400 ] );
		}
		return $out;
	}

	/** @return array|WP_Error  sorted unique Y-m-d dates */
	public static function clean_holidays( $raw ) {
		if ( is_string( $raw ) ) $raw = preg_split( '/[\s,]+/', $raw, -1, PREG_SPLIT_NO_EMPTY );
		if ( ! is_array( $raw ) ) return new WP_Error( 'aiagent_bad_holidays', 'Holidays must be a list of dates.', [ 'status' => 400 ] );
		$out = [];
		foreach ( $raw as $d ) {
			$d = trim( (string) $d );
			$dt = DateTimeImmutable::createFromFormat( '!Y-m-d', $d );
			if ( ! $dt || $dt->format( 'Y-m-d' ) !== $d ) {
				return new WP_Error( 'aiagent_bad_holidays', sprintf( 'Bad date "%s": use YYYY-MM-DD.', $d ), [ 'status' => 400 ] );
			}
			$out[] = $d;
		}
		$out = array_values( array_unique( $out ) );
		sort( $out );
		return $out;
	}

	private static function pad( string $hhmm ): string {
		$m = self::minutes( $hhmm );
		return sprintf( '%02d:%02d', intdiv( $m, 60 ), $m % 60 );
	}

	// ── On duty ─────────────────────────────────────────────────────────────

	const MODE_KEY     = 'aia_duty_mode';      // '' / 'manual' | 'shop' | 'mine'
	const HOURS_KEY    = 'aia_duty_hours';     // personal weekly shifts (same shape as the shop schedule)
	const OVERRIDE_KEY = 'aia_duty_override';  // ['on' => bool, 'until' => unix] — a manual flip in an automatic mode
	const COMBINE_KEY  = 'aia_duty_combine';   // '1' = automatic mode AND the phone (Focus / Shortcuts) must agree
	const PHONE_KEY    = 'aia_duty_phone';     // last phone signal: '1' available, '0' not (absent = available)
	const MODES        = [ 'manual', 'shop', 'mine' ];

	public static function duty_combine( int $user_id ): bool {
		return get_user_meta( $user_id, self::COMBINE_KEY, true ) === '1';
	}

	public static function phone_available( int $user_id ): bool {
		return get_user_meta( $user_id, self::PHONE_KEY, true ) !== '0';
	}

	public static function duty_mode( int $user_id ): string {
		$m = (string) get_user_meta( $user_id, self::MODE_KEY, true );
		return in_array( $m, self::MODES, true ) ? $m : 'manual';
	}

	/** Personal shifts; every weekday present. */
	public static function duty_hours( int $user_id ): array {
		$h = get_user_meta( $user_id, self::HOURS_KEY, true );
		$out = [];
		foreach ( self::DAYS as $d ) $out[ $d ] = is_array( $h ) && isset( $h[ $d ] ) ? (array) $h[ $d ] : [];
		return $out;
	}

	/** The schedule an automatic mode follows (personal hours still skip shop holidays). */
	private static function duty_schedule( int $user_id ): array {
		$a = self::get();
		if ( self::duty_mode( $user_id ) === 'mine' ) $a['schedule'] = self::duty_hours( $user_id );
		return $a;
	}

	/** Active manual override in an automatic mode, or null. */
	public static function duty_override( int $user_id, ?int $now = null ): ?array {
		$o = get_user_meta( $user_id, self::OVERRIDE_KEY, true );
		if ( ! is_array( $o ) || (int) ( $o['until'] ?? 0 ) <= ( $now ?? time() ) ) return null;
		return [ 'on' => ! empty( $o['on'] ), 'until' => (int) $o['until'] ];
	}

	/** Next time the user's schedule starts or ends a shift after $now (null if none in 14 days). */
	public static function next_duty_change( int $user_id, ?int $now = null ): ?int {
		$now  = $now ?? time();
		$best = null;
		foreach ( self::intervals( self::duty_schedule( $user_id ), $now ) as $iv ) {
			foreach ( $iv as $t ) if ( $t > $now && ( $best === null || $t < $best ) ) $best = $t;
		}
		return $best;
	}

	/** @return int[] users on duty right now (manual switch, or their schedule / override). */
	public static function on_duty_users(): array {
		$ids = get_users( [ 'meta_key' => self::DUTY_KEY, 'meta_value' => '1', 'fields' => 'ID' ] ); // phpcs:ignore
		$ids = array_map( 'intval', (array) $ids );
		$auto = get_users( [ 'meta_key' => self::MODE_KEY, 'meta_value' => [ 'shop', 'mine' ], 'meta_compare' => 'IN', 'fields' => 'ID' ] ); // phpcs:ignore
		foreach ( array_map( 'intval', (array) $auto ) as $uid ) $ids[] = $uid;
		$ids = array_values( array_unique( $ids ) );
		return array_values( array_filter( $ids, [ __CLASS__, 'is_on_duty' ] ) );
	}

	public static function is_on_duty( int $user_id, ?int $now = null ): bool {
		if ( self::duty_mode( $user_id ) === 'manual' ) return get_user_meta( $user_id, self::DUTY_KEY, true ) === '1';
		$now = $now ?? time();
		$o   = self::duty_override( $user_id, $now );
		if ( $o ) return $o['on'];
		$a = self::duty_schedule( $user_id );
		if ( self::is_holiday( $a, $now ) || ! self::in_hours( $a, $now ) ) return false;
		return ! self::duty_combine( $user_id ) || self::phone_available( $user_id );
	}

	/**
	 * The on/off switch (app, Focus filter, Shortcuts). In Manual mode it is the duty state;
	 * in an automatic mode it holds until the schedule next starts or ends a shift. With "also follow
	 * iPhone" on, a signal from the phone (Focus / Shortcuts) is stored as the phone's state instead,
	 * and counts together with the hours until the phone sends another one.
	 */
	public static function set_duty( int $user_id, bool $on, string $source = '' ): void {
		if ( self::duty_mode( $user_id ) !== 'manual' && self::duty_combine( $user_id ) && in_array( $source, [ 'focus', 'shortcut', 'offline' ], true ) ) {
			update_user_meta( $user_id, self::PHONE_KEY, $on ? '1' : '0' );
			delete_user_meta( $user_id, self::OVERRIDE_KEY );
		} elseif ( self::duty_mode( $user_id ) === 'manual' ) {
			if ( $on ) update_user_meta( $user_id, self::DUTY_KEY, '1' );
			else delete_user_meta( $user_id, self::DUTY_KEY );
		} else {
			$until = self::next_duty_change( $user_id ) ?? time() + DAY_IN_SECONDS;
			update_user_meta( $user_id, self::OVERRIDE_KEY, [ 'on' => $on, 'until' => $until ] );
		}
		self::log( $user_id, 'duty', ( $on ? 'on' : 'off' ) . ( $source !== '' ? ' (' . $source . ')' : '' ) );
	}

	/** Switch mode (clears any override). $hours: cleaned personal shifts, or null to keep. */
	public static function set_duty_mode( int $user_id, string $mode, ?array $hours, ?bool $combine = null ): void {
		if ( $hours !== null ) update_user_meta( $user_id, self::HOURS_KEY, $hours );
		if ( $combine !== null ) {
			if ( $combine && $mode !== 'manual' ) update_user_meta( $user_id, self::COMBINE_KEY, '1' );
			else delete_user_meta( $user_id, self::COMBINE_KEY );
		}
		if ( $mode === 'manual' ) {
			// Keep what the user was just doing, so switching to Manual doesn't flip them.
			$was = self::is_on_duty( $user_id );
			delete_user_meta( $user_id, self::MODE_KEY );
			if ( $was ) update_user_meta( $user_id, self::DUTY_KEY, '1' ); else delete_user_meta( $user_id, self::DUTY_KEY );
		} else {
			update_user_meta( $user_id, self::MODE_KEY, $mode );
			delete_user_meta( $user_id, self::DUTY_KEY );
		}
		delete_user_meta( $user_id, self::OVERRIDE_KEY );
		self::log( $user_id, 'duty_mode', $mode );
	}

	/** Whether this user has a phone registered for iStock Suite pushes (null = push not installed). */
	public static function has_device( int $user_id ): ?bool {
		if ( ! class_exists( 'ISB_Push' ) || ! defined( 'ISB_Push::TABLE' ) ) return null;
		global $wpdb;
		$table = $wpdb->prefix . ISB_Push::TABLE;
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) !== $table ) return null;
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE user_id = %d", $user_id ) ) > 0; // phpcs:ignore
	}

	public static function push_ready(): bool {
		return class_exists( 'ISB_Push' ) && method_exists( 'ISB_Push', 'configured' ) && ISB_Push::configured();
	}

	// ── Log + output ────────────────────────────────────────────────────────

	public static function log( int $user_id, string $action, string $value ): void {
		global $wpdb;
		$wpdb->insert( $wpdb->prefix . 'aia_availability_log', [
			'user_id'    => $user_id,
			'action'     => $action,
			'value'      => substr( $value, 0, 191 ),
			'created_at' => current_time( 'mysql', true ),
		] );
	}

	/** Full picture for the app / wp-admin. */
	public static function describe( int $for_user = 0 ): array {
		$a  = self::get();
		$st = self::state();
		$on = [];
		foreach ( self::on_duty_users() as $uid ) {
			$u = get_userdata( $uid );
			$on[] = [ 'user_id' => $uid, 'name' => $u ? $u->display_name : '#' . $uid, 'has_device' => self::has_device( $uid ), 'mode' => self::duty_mode( $uid ) ];
		}
		$by = (int) $a['changed_by'];
		$bu = $by ? get_userdata( $by ) : null;
		return [
			'state'        => $st['state'],
			'online'       => $st['online'],
			'until'        => AIA_Util::iso( $st['until'] ),
			'next_open_at' => AIA_Util::iso( $st['next_open_at'] ),
			'last_action'  => (string) $a['last_action'],
			'changed_by'   => $bu ? $bu->display_name : '',
			'changed_at'   => AIA_Util::iso( (int) $a['changed_at'] ?: null ),
			'on_duty'      => $on,
			'me_on_duty'   => $for_user ? self::is_on_duty( $for_user ) : false,
			'me_has_device'=> $for_user ? self::has_device( $for_user ) : null,
			'me_duty_mode' => $for_user ? self::duty_mode( $for_user ) : 'manual',
			'me_duty_hours'=> $for_user ? self::duty_hours( $for_user ) : null,
			'me_duty_override_until' => $for_user && ( $o = self::duty_override( $for_user ) ) ? AIA_Util::iso( $o['until'] ) : null,
			'me_duty_combine'        => $for_user ? self::duty_combine( $for_user ) : false,
			'me_phone_available'     => $for_user ? self::phone_available( $for_user ) : true,
			'me_next_duty_change'    => $for_user && self::duty_mode( $for_user ) !== 'manual' ? AIA_Util::iso( self::next_duty_change( $for_user ) ) : null,
			'push_ready'   => self::push_ready(),
			'schedule'     => $a['schedule'],
			'holidays'     => array_values( (array) $a['holidays'] ),
			'wait_minutes' => (int) AIA_Settings::get( 'wait_minutes' ),
			'timezone'     => wp_timezone_string(),
		];
	}
}
