<?php
/**
 * Plugin Name:  AI Support Agent
 * Plugin URI:   https://github.com/SayedBaqer/ibird-ai-support-agent
 * Description:  iBird website support chat (v2): saved answers taught from the iBird app, Gemini answers from your own data (free tier), photo troubleshooting from solved cases, product search, warranty and order checks from iStock Suite / WooCommerce, and live hand-off to the iBird app with working hours, snooze and a WhatsApp fallback.
 * Version:      2.0.0
 * Requires at least: 6.0
 * Requires PHP: 7.4
 * Author:       iBird
 * License:      GPL-2.0+
 * Text Domain:  ai-support-agent
 * WC requires at least: 7.0
 *
 * Version 2 replaces AI Support Agent 1.x in place (same folder and main file), so sites on 1.x
 * update to it like any other release. 2.x keeps its data in its own aia_* tables and options;
 * on first run it carries over what 1.x learned (see AIA_Legacy).
 */

defined( 'ABSPATH' ) || exit;

define( 'AIA_VERSION', '2.0.0' );
define( 'AIA_FILE', __FILE__ );
define( 'AIA_DIR', plugin_dir_path( __FILE__ ) );
define( 'AIA_URL', plugin_dir_url( __FILE__ ) );
define( 'AIA_NS', 'aiagent/v1' );

spl_autoload_register( function ( $class ) {
	if ( strpos( $class, 'AIA_' ) !== 0 ) return;
	$name = strtolower( str_replace( [ 'AIA_', '_' ], [ 'aia-', '-' ], $class ) );
	foreach ( [ AIA_DIR . 'includes/class-' . $name . '.php', AIA_DIR . 'admin/class-' . $name . '.php' ] as $f ) {
		if ( file_exists( $f ) ) { require $f; return; }
	}
} );

register_activation_hook( __FILE__, function () {
	AIA_Activator::activate();
} );

add_action( 'plugins_loaded', function () {
	if ( get_option( 'aia_db_version' ) !== AIA_VERSION ) {
		AIA_Activator::activate();
	}
	AIA_Legacy::maybe_migrate();

	add_action( 'rest_api_init', [ 'AIA_Rest_Widget', 'register_routes' ] );
	add_action( 'rest_api_init', [ 'AIA_Rest_App', 'register_routes' ] );
	add_action( 'rest_api_init', [ 'AIA_Rest_Train', 'register_routes' ] );
	add_action( 'rest_api_init', [ 'AIA_Rest_Cases', 'register_routes' ] );

	AIA_Widget::init();
	AIA_Conversations::init();
	AIA_Knowledge::init();
	add_action( 'aia_reindex_start', [ 'AIA_Knowledge', 'start_rebuild' ] );
	( new AIA_Updater() )->init();

	if ( is_admin() ) {
		AIA_Admin::init();
	}
} );
