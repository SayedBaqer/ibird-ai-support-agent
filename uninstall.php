<?php
/**
 * iBird AI Support Agent — uninstall.
 *
 * Chats and settings are KEPT unless "Delete all chats and settings when the plugin is
 * deleted" is ticked in AI Support → Settings (same default as iStock Suite).
 */
defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

wp_clear_scheduled_hook( 'aiagent_daily_cleanup' );

$settings = get_option( 'aiagent_settings', [] );
if ( empty( $settings['delete_on_uninstall'] ) ) return;

global $wpdb;
foreach ( [ 'aiagent_messages', 'aiagent_conversations', 'aiagent_availability_log' ] as $t ) {
	$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}{$t}" ); // phpcs:ignore
}
foreach ( [ 'aiagent_settings', 'aiagent_availability', 'aiagent_db_version', 'aiagent_secret' ] as $o ) {
	delete_option( $o );
}
delete_metadata( 'user', 0, 'aiagent_on_duty', '', true );
