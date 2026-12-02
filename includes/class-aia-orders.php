<?php
defined( 'ABSPATH' ) || exit;

/**
 * Website order status by order number + the mobile on the order (billing or shipping).
 * Same rule as the warranty check: nothing is shown unless the mobile matches.
 */
class AIA_Orders {

	/** @return array{ok:bool, reason?:string, text?:string} */
	public static function lookup( string $number, string $mobile, string $lang ): array {
		if ( ! function_exists( 'wc_get_order' ) ) return [ 'ok' => false, 'reason' => 'unavailable' ];
		$n = (int) AIA_Util::digits( $number );
		if ( ! $n || AIA_Util::digits( $mobile ) === '' ) return [ 'ok' => false, 'reason' => 'nomatch' ];

		$order = wc_get_order( $n );
		if ( ! $order || ! ( $order instanceof WC_Order ) || $order instanceof WC_Order_Refund ) return [ 'ok' => false, 'reason' => 'nomatch' ];

		$phones = [ (string) $order->get_billing_phone() ];
		if ( method_exists( $order, 'get_shipping_phone' ) ) $phones[] = (string) $order->get_shipping_phone();
		$ok = false;
		foreach ( $phones as $p ) { if ( AIA_Util::same_phone( $mobile, $p ) ) { $ok = true; break; } }
		if ( ! $ok ) return [ 'ok' => false, 'reason' => 'nomatch' ];

		$status = $order->get_status();
		$label  = AIA_I18n::t( 'st_' . $status, $lang );
		if ( $label === 'st_' . $status ) $label = function_exists( 'wc_get_order_status_name' ) ? wc_get_order_status_name( $status ) : $status;

		$created = $order->get_date_created();
		$date    = $created ? $created->date_i18n( 'd/m/Y' ) : '';
		$names   = [];
		foreach ( $order->get_items() as $item ) {
			$names[] = $item->get_name() . ( $item->get_quantity() > 1 ? ' × ' . $item->get_quantity() : '' );
		}
		$text = AIA_I18n::t( 'order_status', $lang, $order->get_order_number(), $date, $label );
		if ( $names ) $text .= "\n" . AIA_I18n::t( 'order_items', $lang, AIA_Util::cut( implode( $lang === 'ar' ? '، ' : ', ', $names ), 300 ) );
		return [ 'ok' => true, 'text' => $text ];
	}
}
