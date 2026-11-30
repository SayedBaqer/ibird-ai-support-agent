<?php
defined( 'ABSPATH' ) || exit;

/**
 * Customer photos sent in the website chat. Stored outside the media library in a
 * private folder (random file names, direct access denied), shown to the customer by
 * their conversation key and to staff through an authenticated route. Deleted after
 * `photo_days`, unless the customer agreed and the photo was added to a case.
 */
class AIA_Photos {

	const DIR = 'aiagent-private';

	private static function t(): string { global $wpdb; return $wpdb->prefix . 'aiagent_photos'; }

	public static function dir(): string {
		return trailingslashit( wp_upload_dir( null, false )['basedir'] ) . self::DIR;
	}

	public static function ensure_dir(): void {
		$d = self::dir();
		if ( ! is_dir( $d ) ) wp_mkdir_p( $d );
		if ( ! file_exists( $d . '/.htaccess' ) ) @file_put_contents( $d . '/.htaccess', "Require all denied\nDeny from all\n" ); // phpcs:ignore
		if ( ! file_exists( $d . '/index.php' ) ) @file_put_contents( $d . '/index.php', "<?php // Silence.\n" ); // phpcs:ignore
	}

	/**
	 * Saves an uploaded photo for a conversation. Re-encodes it as JPEG (longest side
	 * 1280 px), which also drops EXIF data such as GPS location.
	 *
	 * @return array|WP_Error the photo row
	 */
	public static function save_upload( int $conv_id, string $tmp, bool $consent ) {
		$size = @filesize( $tmp ); // phpcs:ignore
		if ( ! $size ) return new WP_Error( 'aiagent_upload', 'Upload failed.', [ 'status' => 400 ] );
		if ( $size > 8 * MB_IN_BYTES ) return new WP_Error( 'aiagent_upload', 'Photo is larger than 8 MB.', [ 'status' => 413 ] );
		$info = @getimagesize( $tmp ); // phpcs:ignore
		if ( ! $info || ! in_array( $info['mime'], [ 'image/jpeg', 'image/png', 'image/webp' ], true ) ) {
			return new WP_Error( 'aiagent_upload', 'Send a JPEG, PNG or WebP photo.', [ 'status' => 415 ] );
		}
		self::ensure_dir();
		$name = gmdate( 'Y/m/' ) . bin2hex( random_bytes( 16 ) ) . '.jpg';
		$dest = self::dir() . '/' . $name;
		wp_mkdir_p( dirname( $dest ) );
		if ( ! self::reencode( $tmp, $dest, 1280 ) ) return new WP_Error( 'aiagent_upload', 'Could not read this photo.', [ 'status' => 400 ] );

		global $wpdb;
		$wpdb->insert( self::t(), [
			'conversation_id' => $conv_id, 'file' => $name, 'mime' => 'image/jpeg', 'file_hash' => md5_file( $dest ),
			'consent' => $consent ? 1 : 0, 'created_at' => AIA_Util::now_db(),
		] );
		return self::get( (int) $wpdb->insert_id );
	}

	/** JPEG copy no larger than $max px; strips metadata. */
	public static function reencode( string $src, string $dest, int $max ): bool {
		$ed = wp_get_image_editor( $src );
		if ( is_wp_error( $ed ) ) return false;
		if ( method_exists( $ed, 'maybe_exif_rotate' ) ) $ed->maybe_exif_rotate(); // phone photos: upright before resizing
		$sz = $ed->get_size();
		if ( max( $sz['width'], $sz['height'] ) > $max ) $ed->resize( $max, $max, false );
		$ed->set_quality( 82 );
		$saved = $ed->save( $dest, 'image/jpeg' );
		if ( is_wp_error( $saved ) ) return false;
		if ( $saved['path'] !== $dest ) @rename( $saved['path'], $dest ); // phpcs:ignore
		return file_exists( $dest );
	}

	public static function get( int $id ): ?array {
		global $wpdb;
		$r = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::t() . ' WHERE id = %d', $id ), ARRAY_A );
		return $r ?: null;
	}

	public static function path( array $p ): string {
		$f = self::dir() . '/' . ltrim( (string) $p['file'], '/' );
		return ( strpos( realpath( dirname( $f ) ) ?: '', realpath( self::dir() ) ?: '//' ) === 0 && file_exists( $f ) ) ? $f : '';
	}

	public static function for_conversation( int $conv_id ): array {
		global $wpdb;
		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::t() . ' WHERE conversation_id = %d ORDER BY id ASC', $conv_id ), ARRAY_A );
	}

	public static function update( int $id, array $f ): void {
		global $wpdb;
		$wpdb->update( self::t(), $f, [ 'id' => $id ] );
	}

	/** Streams the image (caller has checked access) and ends the request. */
	public static function send( array $p ): void {
		$f = self::path( $p );
		if ( $f === '' ) { status_header( 404 ); exit; }
		nocache_headers();
		header( 'Content-Type: ' . $p['mime'] );
		header( 'Content-Length: ' . filesize( $f ) );
		header( 'Cache-Control: private, max-age=86400' );
		header( 'X-Content-Type-Options: nosniff' );
		readfile( $f ); // phpcs:ignore
		exit;
	}

	public static function public_url( array $c, int $photo_id ): string {
		return rest_url( AIA_NS . '/widget/conversations/' . $c['public_key'] . '/photos/' . $photo_id );
	}

	public static function staff_url( int $photo_id ): string {
		return rest_url( AIA_NS . '/app/photos/' . $photo_id );
	}

	/** Daily: deletes old photos (and those of deleted conversations), keeping consented photos used in a case. */
	public static function cleanup(): void {
		global $wpdb;
		$days = max( 1, (int) AIA_Settings::get( 'photo_days' ) );
		$cut  = gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS );
		$rows = $wpdb->get_results( $wpdb->prepare(
			'SELECT p.* FROM ' . self::t() . " p LEFT JOIN {$wpdb->prefix}aiagent_conversations c ON c.id = p.conversation_id
			  WHERE ( p.created_at < %s AND NOT ( p.consent = 1 AND p.case_id > 0 ) ) OR c.id IS NULL LIMIT 500",
			$cut
		), ARRAY_A );
		foreach ( (array) $rows as $p ) self::delete( $p );
	}

	public static function delete( array $p ): void {
		global $wpdb;
		$f = self::path( $p );
		if ( $f !== '' ) @unlink( $f ); // phpcs:ignore
		$wpdb->delete( self::t(), [ 'id' => (int) $p['id'] ] );
	}
}
