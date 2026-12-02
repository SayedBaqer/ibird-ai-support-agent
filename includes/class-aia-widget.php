<?php
defined( 'ABSPATH' ) || exit;

/**
 * Puts the chat launcher on the website. Only a tiny loader (~2 KB) is on every page;
 * the chat itself (assets/widget.js) downloads the first time a visitor opens it.
 */
class AIA_Widget {

	public static function init(): void {
		add_action( 'wp_enqueue_scripts', [ __CLASS__, 'enqueue' ] );
	}

	public static function should_show(): bool {
		if ( ! AIA_Settings::get( 'enabled' ) || is_admin() || is_feed() || wp_doing_ajax() ) return false;
		if ( AIA_Settings::get( 'hide_on_checkout' ) && function_exists( 'is_checkout' ) && ( is_checkout() || is_cart() ) ) return false;
		return (bool) apply_filters( 'aiagent_show_widget', true );
	}

	public static function enqueue(): void {
		if ( ! self::should_show() ) return;
		wp_enqueue_script( 'aia-loader', AIA_URL . 'assets/loader.js', [], AIA_VERSION, true );
		wp_add_inline_script( 'aia-loader', 'window.AIA_CFG = ' . wp_json_encode( self::config() ) . ';', 'before' );
	}

	/** The product whose page this is (the chat answers about it), or null. */
	private static function page_product(): ?array {
		if ( ! function_exists( 'is_product' ) || ! is_product() ) return null;
		$p = wc_get_product( get_queried_object_id() );
		return $p ? [ 'id' => $p->get_id(), 'name' => html_entity_decode( wp_strip_all_tags( $p->get_name() ), ENT_QUOTES, 'UTF-8' ) ] : null;
	}

	public static function config(): array {
		$locale = function_exists( 'determine_locale' ) ? determine_locale() : get_locale();
		return [
			'rest'     => esc_url_raw( rest_url( AIA_NS . '/' ) ),
			'script'   => AIA_URL . 'assets/widget.js?ver=' . AIA_VERSION,
			'brand'    => (string) AIA_Settings::get( 'brand_name' ),
			'color'    => sanitize_hex_color( (string) AIA_Settings::get( 'color' ) ) ?: '#1f6f43',
			'position' => AIA_Settings::get( 'position' ) === 'left' ? 'left' : 'right',
			'siteLang' => strpos( (string) $locale, 'ar' ) === 0 ? 'ar' : 'en',
			'tz'       => wp_timezone_string(),
			'strings'  => AIA_I18n::widget_strings(),
			'product'  => self::page_product(),
		];
	}
}
