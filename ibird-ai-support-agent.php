<?php
/**
 * Plugin Name:  iBird AI Support Agent
 * Plugin URI:   https://github.com/SayedBaqer/ibird-ai-support-agent
 * Description:  Website support chat for iBird: saved answers taught from the iBird app, Gemini answers from your own data (free tier), photo troubleshooting from solved cases, product search, warranty and order checks from iStock Suite / WooCommerce, and live hand-off to the iBird app with working hours, snooze and a WhatsApp fallback.
 * Version:      0.4.0
 * Requires at least: 6.0
 * Requires PHP: 7.4
 * Author:       Sayed Baqer
 * License:      GPL-2.0+
 * Text Domain:  ibird-ai-support-agent
 * WC requires at least: 7.0
 */

defined( 'ABSPATH' ) || exit;

define( 'AIA_VERSION', '0.4.0' );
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
	if ( get_option( 'aiagent_db_version' ) !== AIA_VERSION ) {
		AIA_Activator::activate();
	}

	add_action( 'rest_api_init', [ 'AIA_Rest_Widget', 'register_routes' ] );
	add_action( 'rest_api_init', [ 'AIA_Rest_App', 'register_routes' ] );
	add_action( 'rest_api_init', [ 'AIA_Rest_Train', 'register_routes' ] );
	add_action( 'rest_api_init', [ 'AIA_Rest_Cases', 'register_routes' ] );

	AIA_Widget::init();
	AIA_Conversations::init();
	AIA_Knowledge::init();
	add_action( 'aiagent_reindex_start', [ 'AIA_Knowledge', 'start_rebuild' ] );
	( new AIA_Updater() )->init();

	if ( is_admin() ) {
		AIA_Admin::init();
	}
} );
