<?php
/**
 * iBird AI Support Agent — uninstall.
 *
 * Chats, answers, cases, photos and settings are KEPT unless "Delete all chats and
 * settings when the plugin is deleted" is ticked in AI Support → Settings (same default
 * as iStock Suite).
 */
defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

wp_clear_scheduled_hook( 'aiagent_daily_cleanup' );

$settings = get_option( 'aiagent_settings', [] );
if ( empty( $settings['delete_on_uninstall'] ) ) return;

global $wpdb;
// Saved-answer and case photos live in the media library; remove them with their rows.
foreach ( [ 'aiagent_answers' => 'photo_id', 'aiagent_case_media' => 'attachment_id' ] as $table => $col ) {
	$t = $wpdb->prefix . $table;
	if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $t ) ) !== $t ) continue;
	foreach ( (array) $wpdb->get_col( "SELECT {$col} FROM {$t} WHERE {$col} > 0" ) as $att ) { // phpcs:ignore
		wp_delete_attachment( (int) $att, true );
	}
}
// Customer chat photos: the private folder.
$dir = trailingslashit( wp_upload_dir( null, false )['basedir'] ) . 'aiagent-private';
if ( is_dir( $dir ) ) {
	$it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );
	foreach ( $it as $f ) { $f->isDir() ? @rmdir( $f->getPathname() ) : @unlink( $f->getPathname() ); } // phpcs:ignore
	@rmdir( $dir ); // phpcs:ignore
}
foreach ( [ 'aiagent_messages', 'aiagent_conversations', 'aiagent_availability_log', 'aiagent_answers', 'aiagent_knowledge', 'aiagent_notes',
	'aiagent_cases', 'aiagent_case_media', 'aiagent_case_notes', 'aiagent_photos' ] as $t ) {
	$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}{$t}" ); // phpcs:ignore
}
foreach ( [ 'aiagent_settings', 'aiagent_availability', 'aiagent_db_version', 'aiagent_secret', 'aiagent_dismissed', 'aiagent_gemini_key',
	'aiagent_quota', 'aiagent_reindex', 'aiagent_no_thinking_cfg', 'aiagent_github_repo', 'aiagent_github_token' ] as $o ) {
	delete_option( $o );
}
foreach ( [ 'aiagent_answers_idx', 'aiagent_github_release', 'aiagent_github_private' ] as $tr ) delete_transient( $tr );
wp_clear_scheduled_hook( 'aiagent_reindex_batch' );
delete_metadata( 'user', 0, 'aiagent_on_duty', '', true );
