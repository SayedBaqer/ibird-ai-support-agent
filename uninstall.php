<?php
/**
 * iBird AI Support Agent — uninstall.
 *
 * Chats, answers, cases, photos and settings are KEPT unless "Delete all chats and
 * settings when the plugin is deleted" is ticked in AI Support → Settings (same default
 * as iStock Suite).
 */
defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

wp_clear_scheduled_hook( 'aia_daily_cleanup' );

$settings = get_option( 'aia_settings', [] );
if ( empty( $settings['delete_on_uninstall'] ) ) return;

global $wpdb;
// Saved-answer and case photos live in the media library; remove them with their rows.
foreach ( [ 'aia_answers' => 'photo_id', 'aia_case_media' => 'attachment_id' ] as $table => $col ) {
	$t = $wpdb->prefix . $table;
	if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $t ) ) !== $t ) continue;
	foreach ( (array) $wpdb->get_col( "SELECT {$col} FROM {$t} WHERE {$col} > 0" ) as $att ) { // phpcs:ignore
		wp_delete_attachment( (int) $att, true );
	}
}
// Customer chat photos: the private folder.
$dir = trailingslashit( wp_upload_dir( null, false )['basedir'] ) . 'aia-private';
if ( is_dir( $dir ) ) {
	$it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );
	foreach ( $it as $f ) { $f->isDir() ? @rmdir( $f->getPathname() ) : @unlink( $f->getPathname() ); } // phpcs:ignore
	@rmdir( $dir ); // phpcs:ignore
}
foreach ( [ 'aia_messages', 'aia_conversations', 'aia_availability_log', 'aia_answers', 'aia_knowledge', 'aia_notes',
	'aia_cases', 'aia_case_media', 'aia_case_notes', 'aia_photos' ] as $t ) {
	$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}{$t}" ); // phpcs:ignore
}
foreach ( [ 'aia_settings', 'aia_availability', 'aia_db_version', 'aia_secret', 'aia_dismissed', 'aia_gemini_key',
	'aia_quota', 'aia_reindex', 'aia_no_thinking_cfg', 'aiagent_github_repo', 'aiagent_github_token' ] as $o ) {
	delete_option( $o );
}
foreach ( [ 'aia_answers_idx', 'aia_github_release', 'aia_github_private' ] as $tr ) delete_transient( $tr );
delete_option( 'aia_v1_migrated' );
// Leftovers of AI Support Agent 1.x (replaced by this plugin in the same folder).
foreach ( [ 'conversations', 'messages', 'ratings', 'tickets', 'categories', 'taught_examples', 'policy_rules', 'manual_chunks',
	'serial_registry', 'usage_counters', 'product_embeddings', 'reference_data', 'semantic_cache' ] as $t ) {
	$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}aiagent_{$t}" ); // phpcs:ignore
}
foreach ( [ 'aiagent_settings', 'aiagent_db_version', 'aiagent_last_auto_update' ] as $o ) delete_option( $o );
wp_clear_scheduled_hook( 'aia_reindex_batch' );
delete_metadata( 'user', 0, 'aia_on_duty', '', true );
foreach ( [ 'aia_duty_mode', 'aia_duty_hours', 'aia_duty_override', 'aia_duty_combine', 'aia_duty_phone' ] as $k ) delete_metadata( 'user', 0, $k, '', true );
