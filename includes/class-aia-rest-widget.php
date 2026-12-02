<?php
defined( 'ABSPATH' ) || exit;

/**
 * Public routes for the website chat widget (no login). A conversation is reached only
 * by its random 32-character key, which stays in the visitor's browser; numeric IDs are
 * never exposed here. Every write route has a honeypot and per-visitor limits.
 *
 * Phase 1 answers without any AI call: quick buttons, product search, warranty and
 * order checks, hand-off to the team (or WhatsApp when the team is off).
 */
class AIA_Rest_Widget {

	const KEY = '(?P<key>[a-f0-9]{32})';

	public static function register_routes(): void {
		$public = '__return_true';
		register_rest_route( AIA_NS, '/widget/status', [
			'methods' => 'GET', 'callback' => [ __CLASS__, 'status' ], 'permission_callback' => $public,
		] );
		register_rest_route( AIA_NS, '/widget/conversations', [
			'methods' => 'POST', 'callback' => [ __CLASS__, 'start' ], 'permission_callback' => $public,
		] );
		register_rest_route( AIA_NS, '/widget/conversations/' . self::KEY . '/messages', [
			[ 'methods' => 'GET',  'callback' => [ __CLASS__, 'poll' ], 'permission_callback' => $public ],
			[ 'methods' => 'POST', 'callback' => [ __CLASS__, 'send' ], 'permission_callback' => $public ],
		] );
		register_rest_route( AIA_NS, '/widget/conversations/' . self::KEY . '/lookup', [
			'methods' => 'POST', 'callback' => [ __CLASS__, 'lookup' ], 'permission_callback' => $public,
		] );
		register_rest_route( AIA_NS, '/widget/conversations/' . self::KEY . '/handoff', [
			'methods' => 'POST', 'callback' => [ __CLASS__, 'handoff' ], 'permission_callback' => $public,
		] );
		register_rest_route( AIA_NS, '/widget/conversations/' . self::KEY . '/photo', [
			'methods' => 'POST', 'callback' => [ __CLASS__, 'photo' ], 'permission_callback' => $public,
		] );
		register_rest_route( AIA_NS, '/widget/conversations/' . self::KEY . '/photos/(?P<pid>\d+)', [
			'methods' => 'GET', 'callback' => [ __CLASS__, 'photo_file' ], 'permission_callback' => $public,
		] );
		register_rest_route( AIA_NS, '/widget/conversations/' . self::KEY . '/case-feedback', [
			'methods' => 'POST', 'callback' => [ __CLASS__, 'case_feedback' ], 'permission_callback' => $public,
		] );
		register_rest_route( AIA_NS, '/widget/conversations/' . self::KEY . '/answer', [
			'methods' => 'POST', 'callback' => [ __CLASS__, 'pick_answer' ], 'permission_callback' => $public,
		] );
	}

	// ── Routes ──────────────────────────────────────────────────────────────

	public static function status( WP_REST_Request $req ): WP_REST_Response {
		$lang = AIA_Util::lang( $req->get_param( 'lang' ) );
		$res  = new WP_REST_Response( self::availability( null, $lang ), 200 );
		$res->header( 'Cache-Control', 'public, max-age=30' );
		return $res;
	}

	public static function start( WP_REST_Request $req ) {
		if ( AIA_Guard::is_bot( $req ) ) return self::err( 'aiagent_rejected', 'Rejected.', 400 );
		if ( ! AIA_Guard::hit( 'convs', (int) AIA_Settings::get( 'limit_convs_day' ), DAY_IN_SECONDS ) ) {
			return self::err( 'aiagent_limit', AIA_I18n::t( 'limit_messages', AIA_Util::lang( $req->get_param( 'lang' ) ) ), 429 );
		}
		$c = AIA_Conversations::create( (string) $req->get_param( 'lang' ), (string) $req->get_param( 'page_url' ) );
		if ( $req->get_param( 'source' ) === 'app' ) self::from_store_app( $c, $req );
		return new WP_REST_Response( [ 'key' => $c['public_key'], 'ref' => $c['ref'] ], 201 );
	}

	/**
	 * A chat started in the iBird Store app. A signed-in customer (X-Shop-Token, checked by
	 * iStock Suite) is linked to the conversation, so a hand-off needs no name/mobile form and
	 * staff replies reach their phone. The item they picked (from their own orders) becomes the
	 * chat's product; a claim on a running warranty is marked priority for the team.
	 */
	private static function from_store_app( array &$c, WP_REST_Request $req ): void {
		$f = [ 'source' => 'app' ];
		if ( class_exists( 'ISB_Delivery' ) && $req->get_header( 'x_shop_token' ) && ISB_Delivery::perm_user() === true ) {
			$u = wp_get_current_user();
			if ( $u && $u->ID ) {
				$f['customer_user_id'] = (int) $u->ID;
				$f['customer_name']    = AIA_Util::cut( trim( $u->first_name . ' ' . ( $u->last_name === '-' ? '' : $u->last_name ) ) ?: $u->display_name, 100 );
				$f['customer_mobile']  = AIA_Util::cut( (string) get_user_meta( $u->ID, 'billing_phone', true ), 30 );
			}
		}
		$item   = AIA_Util::cut( sanitize_text_field( (string) $req->get_param( 'item_name' ) ), 150 );
		$order  = AIA_Util::cut( sanitize_text_field( (string) $req->get_param( 'order_number' ) ), 30 );
		$serial = AIA_Util::cut( sanitize_text_field( (string) $req->get_param( 'serial' ) ), 80 );
		$wl     = AIA_Util::cut( sanitize_text_field( (string) $req->get_param( 'warranty' ) ), 40 );
		$ws     = sanitize_key( (string) $req->get_param( 'warranty_state' ) );
		$claim  = $req->get_param( 'topic' ) === 'warranty';
		$parts  = [];
		if ( $claim ) $parts[] = '🛡 Warranty claim';
		if ( $item !== '' ) $parts[] = $item;
		if ( $order !== '' ) $parts[] = 'Order #' . $order;
		if ( $serial !== '' ) $parts[] = 'S/N ' . $serial;
		if ( $wl !== '' ) $parts[] = 'Warranty ' . $wl . ( $ws !== '' ? ' (' . $ws . ')' : '' );
		$f['context']  = AIA_Util::cut( implode( ' · ', $parts ), 250 );
		// Only a signed-in customer's own item can jump the queue (the item list comes from their orders).
		$f['priority'] = ( $claim && ! empty( $f['customer_user_id'] ) && in_array( $ws, [ 'active', 'ending', 'pending', 'unknown' ], true ) ) ? 1 : 0;
		if ( $item !== '' ) {
			$f['verified_model'] = AIA_Util::cut( $item, 190 );
			$pid = absint( $req->get_param( 'product_id' ) );
			if ( $pid ) { $f['verified_product_id'] = $pid; $f['page_product_id'] = $pid; }
		}
		if ( $f['context'] !== '' ) $f['topic'] = AIA_Util::cut( $f['context'], 120 );
		AIA_Conversations::update( (int) $c['id'], $f, false );
		$c = AIA_Conversations::get( (int) $c['id'] );
	}

	public static function poll( WP_REST_Request $req ) {
		$c = AIA_Conversations::by_key( (string) $req['key'] );
		if ( ! $c ) return self::err( 'aiagent_not_found', 'Conversation not found.', 404 );
		AIA_Conversations::seen( $c );
		return new WP_REST_Response( self::bundle( $c, (int) $req->get_param( 'after' ) ), 200 );
	}

	/** A typed message. intent = text (default) or search (after "Find a product"). */
	public static function send( WP_REST_Request $req ) {
		$c = AIA_Conversations::by_key( (string) $req['key'] );
		if ( ! $c ) return self::err( 'aiagent_not_found', 'Conversation not found.', 404 );
		if ( AIA_Guard::is_bot( $req ) ) return self::err( 'aiagent_rejected', 'Rejected.', 400 );

		$lang  = self::sync_lang( $c, $req );
		$after = (int) $req->get_param( 'after' );
		$text  = AIA_Guard::clean_text( $req->get_param( 'text' ) );
		if ( $text === '' ) return self::err( 'aiagent_empty', 'Empty message.', 400 );
		if ( ! AIA_Guard::hit( 'messages', (int) AIA_Settings::get( 'limit_messages_day' ), DAY_IN_SECONDS ) ) {
			return self::err( 'aiagent_limit', AIA_I18n::t( 'limit_messages', $lang ), 429 );
		}

		$uuid = self::uuid( $req );
		if ( AIA_Conversations::uuid_exists( $uuid ) ) {
			// A retry of a message already handled: return the current state, don't answer twice.
			return new WP_REST_Response( self::bundle( $c, $after ), 200 );
		}
		if ( $c['status'] === 'closed' ) {
			AIA_Conversations::update( (int) $c['id'], [ 'status' => 'ai' ] );
			$c['status'] = 'ai';
		}
		self::sync_page_product( $c, $req );
		$mid = AIA_Conversations::add_message( (int) $c['id'], 'customer', $text, [], 'customer', 0, $uuid );
		if ( (string) $c['topic'] === '' ) {
			AIA_Conversations::update( (int) $c['id'], [ 'topic' => AIA_Util::cut( $text, 120 ) ], false );
		}
		AIA_Conversations::seen( $c );

		if ( $c['status'] === 'handoff' ) {
			// With the team: no assistant reply, just alert staff.
			AIA_Conversations::customer_said( $c, $text );
		} else {
			self::answer( AIA_Conversations::get( (int) $c['id'] ), $text, (string) $req->get_param( 'intent' ), $lang, $mid );
		}
		return new WP_REST_Response( self::bundle( AIA_Conversations::get( (int) $c['id'] ), $after ), 200 );
	}

	/** Warranty (serial / invoice / order number + mobile) or order status (order number + mobile). */
	public static function lookup( WP_REST_Request $req ) {
		$c = AIA_Conversations::by_key( (string) $req['key'] );
		if ( ! $c ) return self::err( 'aiagent_not_found', 'Conversation not found.', 404 );
		if ( AIA_Guard::is_bot( $req ) ) return self::err( 'aiagent_rejected', 'Rejected.', 400 );

		$lang   = self::sync_lang( $c, $req );
		$after  = (int) $req->get_param( 'after' );
		$kind   = $req->get_param( 'kind' ) === 'order' ? 'order' : 'warranty';
		$number = sanitize_text_field( (string) $req->get_param( 'number' ) );
		$mobile = sanitize_text_field( (string) $req->get_param( 'mobile' ) );
		if ( $number === '' || AIA_Util::digits( $mobile ) === '' ) return self::err( 'aiagent_required', AIA_I18n::t( 'required', $lang ), 400 );

		$id   = (int) $c['id'];
		$uuid = self::uuid( $req );
		if ( AIA_Conversations::uuid_exists( $uuid ) ) return new WP_REST_Response( self::bundle( $c, $after ), 200 );
		// The customer's own entry, with the mobile masked in the transcript.
		$masked = '•••• ' . substr( AIA_Util::digits( $mobile ), -4 );
		AIA_Conversations::add_message( $id, 'customer', ( $kind === 'order' ? '📦 ' : '🛡 ' ) . $number . ' · ' . $masked, [], 'customer', 0, $uuid );

		if ( ! AIA_Guard::hit( 'lookups', (int) AIA_Settings::get( 'limit_lookups_hour' ), HOUR_IN_SECONDS ) ) {
			AIA_Conversations::add_message( $id, 'ai', AIA_I18n::t( 'lookup_limit', $lang ), [], $kind );
			return new WP_REST_Response( self::bundle( AIA_Conversations::get( $id ), $after ), 200 );
		}

		if ( $kind === 'order' ) {
			$r = AIA_Orders::lookup( $number, $mobile, $lang );
			$reply = $r['ok'] ? (string) $r['text'] : AIA_I18n::t( 'lookup_nomatch', $lang );
		} else {
			$r = AIA_Warranty::lookup( $number, $mobile );
			if ( $r['ok'] ) {
				$reply = AIA_Warranty::reply( (array) $r['lines'], $lang );
				$first = $r['lines'][0] ?? null;
				if ( $first ) {
					AIA_Conversations::update( $id, [
						'verified_model'      => AIA_Util::cut( (string) $first['name'], 190 ),
						'verified_product_id' => (int) $first['product_id'],
					], false );
				}
			} else {
				$reply = AIA_I18n::t( $r['reason'] === 'unavailable' ? 'warranty_unavailable' : 'lookup_nomatch', $lang );
			}
		}
		if ( $r['ok'] && AIA_Util::digits( (string) $c['customer_mobile'] ) === '' ) {
			AIA_Conversations::update( $id, [ 'customer_mobile' => AIA_Util::cut( $mobile, 30 ) ], false );
		}
		AIA_Conversations::add_message( $id, 'ai', $reply, [], $kind );
		return new WP_REST_Response( self::bundle( AIA_Conversations::get( $id ), $after ), 200 );
	}

	/** "Talk to a person": hand-off when the team is online, otherwise the WhatsApp button. */
	public static function handoff( WP_REST_Request $req ) {
		$c = AIA_Conversations::by_key( (string) $req['key'] );
		if ( ! $c ) return self::err( 'aiagent_not_found', 'Conversation not found.', 404 );
		if ( AIA_Guard::is_bot( $req ) ) return self::err( 'aiagent_rejected', 'Rejected.', 400 );

		$lang   = self::sync_lang( $c, $req );
		$after  = (int) $req->get_param( 'after' );
		$name   = AIA_Util::cut( sanitize_text_field( (string) $req->get_param( 'name' ) ), 100 );
		$mobile = AIA_Util::cut( sanitize_text_field( (string) $req->get_param( 'mobile' ) ), 30 );
		$id     = (int) $c['id'];

		if ( $c['status'] === 'handoff' ) {
			return new WP_REST_Response( self::bundle( $c, $after ), 200 ); // already with the team
		}
		if ( ! AIA_Availability::is_online() ) {
			self::whatsapp_offer( $c, $lang );
			return new WP_REST_Response( self::bundle( AIA_Conversations::get( $id ), $after ), 200 );
		}
		if ( (int) ( $c['customer_user_id'] ?? 0 ) ) {
			if ( $name === '' ) $name = (string) $c['customer_name'];
			if ( AIA_Util::digits( $mobile ) === '' ) $mobile = (string) $c['customer_mobile'];
		}
		if ( $name === '' || strlen( AIA_Util::digits( $mobile ) ) < 7 ) {
			return self::err( 'aiagent_required', AIA_I18n::t( 'required', $lang ), 400 );
		}
		if ( ! AIA_Guard::hit( 'handoffs', (int) AIA_Settings::get( 'limit_handoffs_day' ), DAY_IN_SECONDS ) ) {
			AIA_Conversations::add_message( $id, 'ai', AIA_I18n::t( 'limit_handoffs', $lang ), self::wa_payload( $c, $lang ), 'handoff' );
			return new WP_REST_Response( self::bundle( AIA_Conversations::get( $id ), $after ), 200 );
		}

		AIA_Conversations::handoff( $c, $name, $mobile );
		return new WP_REST_Response( self::bundle( AIA_Conversations::get( $id ), $after ), 200 );
	}

	// ── Assistant (zero-AI layer) ───────────────────────────────────────────

	/** Answers a typed message without any AI call and saves the reply. */
	private static function answer( array $c, string $text, string $intent, string $lang, int $customer_msg_id ): void {
		$d = self::decide( $c, $text, $intent, $lang );
		if ( ! empty( $d['answer_id'] ) ) AIA_Answers::used( (int) $d['answer_id'] );
		if ( $d['unanswered'] && $customer_msg_id ) AIA_Conversations::set_layer( $customer_msg_id, 'unanswered' );
		AIA_Conversations::add_message( (int) $c['id'], 'ai', $d['text'], $d['payload'], $d['layer'] );
	}

	/**
	 * The zero-AI decision for a customer message, with no side effects (also used by the
	 * app's Test screen). Order: product search mode → strong saved answer → intents
	 * (person, warranty, order, greeting) → product search (+ close answers as chips)
	 * → close answers as "Did you mean" chips → fallback.
	 *
	 * @return array{text:string, payload:array, layer:string, unanswered:bool, answer_id?:int, debug:array}
	 */
	public static function decide( ?array $c, string $text, string $intent, string $lang, bool $live = true, bool $allow_ai = true, int $page_product = 0 ): array {
		$norm  = AIA_Util::normalize( $text );
		$debug = [];
		$pid   = $page_product ?: (int) ( $c['page_product_id'] ?? 0 );
		$res   = function ( string $t, array $p, string $layer, bool $unanswered = false, array $extra = [] ) use ( &$debug ) {
			return array_merge( [ 'text' => $t, 'payload' => $p, 'layer' => $layer, 'unanswered' => $unanswered, 'debug' => $debug ], $extra );
		};

		$m = $intent === 'search' ? null : AIA_Answers::match( $text );
		if ( $m ) {
			$debug['answer_score'] = $m['score'];
			$debug['answer_id']    = $m['best'] ? (int) $m['best']['id'] : 0;
			$debug['strong']       = $m['strong'];
		}
		if ( $m && $m['strong'] && $m['best'] ) {
			return $res( AIA_Answers::reply_text( $m['best'], $lang ), AIA_Answers::payload( $m['best'] ), 'answer', false, [ 'answer_id' => (int) $m['best']['id'] ] );
		}

		if ( $intent !== 'search' ) {
			if ( preg_match( '/\b(?:human|person|agent|staff|someone|representative|customer service|call me|talk to)\b|موظف|شخص|انسان|خدمه العملاء|ممثل|كلمني|اكلم/u', $norm ) ) {
				if ( AIA_Availability::is_online() ) {
					return $res( AIA_I18n::t( 'handoff_ask', $lang ), [ 'type' => 'form', 'form' => 'handoff' ], 'button' );
				}
				return $res( AIA_Settings::text( 'offline', $lang, 'offline_hint' ), self::wa_payload( $c, $lang ), 'handoff' );
			}
			if ( preg_match( '/\b(?:warranty|guarantee|serial)\b|ضمان|كفاله|تسلسلي|سيريال/u', $norm ) ) {
				return $res( AIA_I18n::t( 'ask_warranty', $lang ), [ 'type' => 'form', 'form' => 'warranty' ], 'button' );
			}
			if ( preg_match( '/\b(?:my order|order status|track|tracking|delivery|shipping|shipment)\b|طلبي|الطلب|توصيل|شحن|الشحنه|وين طلب/u', $norm ) ) {
				return $res( AIA_I18n::t( 'ask_order', $lang ), [ 'type' => 'form', 'form' => 'order' ], 'button' );
			}
			if ( preg_match( '/^(?:hi|hello|hey|good (?:morning|evening)|salam|السلام عليكم|سلام|مرحبا|اهلا|هلا|صباح الخير|مساء الخير)[\s!.,،]*$/u', $norm ) ) {
				return $res( AIA_Settings::text( 'greeting', $lang ), [], 'button' );
			}
		}

		// On a product page, "how much is it?" / "is it in stock?" are about that product.
		if ( $pid && $intent !== 'search' && self::about_page_product( $norm, $pid ) ) {
			$card = AIA_Products::card( $pid );
			if ( $card && preg_match( self::PRICE_STOCK, $norm ) ) {
				$debug['page_product'] = $pid;
				$text_out = AIA_I18n::t( 'product_facts', $lang, $card['name'], $card['price'] !== '' ? $card['price'] : '—', AIA_I18n::t( $card['in_stock'] ? 'in_stock' : 'out_of_stock', $lang ) );
				return $res( $text_out, [ 'type' => 'products', 'items' => [ $card ] ], 'product' );
			}
		}

		$chips = []; $close = [];
		if ( $m && $m['best'] ) {
			foreach ( $m['close'] as $cl ) {
				$a = AIA_Answers::get( $cl['id'] );
				if ( $a ) { $chips[] = [ 'id' => (int) $a['id'], 'q' => AIA_Answers::title( $a, $lang ) ]; $close[] = $a; }
			}
		}

		$r = AIA_Products::search( $text, $pid );
		$debug['search'] = $r['parsed'];
		$debug['search_relaxed'] = $r['relaxed'];
		// A typed question that only matched products loosely is not really answered:
		// close saved answers come first; otherwise say so (it lands in "To teach") and still show the products.
		// Matched only through product descriptions: with Gemini on, let it answer the actual question from them.
		$loose = $intent !== 'search' && ( $r['relaxed'] || ( ! empty( $r['by_description'] ) && $allow_ai && AIA_AI::enabled() ) );
		if ( $r['items'] && ! $loose ) {
			$p = [ 'type' => 'products', 'items' => $r['items'], 'shop_url' => $r['shop_url'] ];
			if ( $chips ) $p['suggest'] = $chips;
			return $res( AIA_I18n::t( 'products_found', $lang ), $p, 'search' );
		}
		if ( $intent === 'search' && ! $r['items'] ) {
			return $res( AIA_I18n::t( 'products_none', $lang ), [ 'type' => 'shop', 'shop_url' => $r['shop_url'] ], 'search', true );
		}

		// Gemini, from our own data only (Phase 2). Off, out of quota or nothing to read → the steps below.
		if ( $allow_ai && AIA_AI::enabled() ) {
			$ai = AIA_AI::answer( $c, $text, $lang, $close, $loose ? $r['items'] : [], $live, $pid );
			$debug['ai'] = $ai['debug'] + [ 'status' => $ai['status'] ];
			if ( $ai['status'] === 'answered' ) {
				return $res( $ai['text'], $ai['payload'], 'ai' );
			}
			if ( $ai['status'] === 'handoff' ) {
				// The sources don't cover it: say so and offer the team (it also lands in "To teach").
				if ( AIA_Availability::is_online() ) {
					return $res( AIA_I18n::t( 'ai_no_info', $lang ) . ' ' . AIA_I18n::t( 'handoff_ask', $lang ), [ 'type' => 'form', 'form' => 'handoff' ], 'fallback', true );
				}
				return $res( AIA_I18n::t( 'ai_no_info', $lang ) . ' ' . AIA_Settings::text( 'offline', $lang, 'offline_hint' ), self::wa_payload( $c, $lang ), 'fallback', true );
			}
		}

		if ( $chips ) {
			return $res( AIA_I18n::t( 'did_you_mean', $lang ), [ 'type' => 'suggest', 'suggest' => $chips ], 'suggest' );
		}
		if ( $r['items'] ) {
			return $res( AIA_I18n::t( 'fallback', $lang ), [ 'type' => 'products', 'items' => $r['items'], 'shop_url' => $r['shop_url'] ], 'fallback', true );
		}
		return $res( AIA_I18n::t( 'fallback', $lang ), [], 'fallback', true );
	}

	const PRICE_STOCK = '/\\b(?:price|cost|how much|in stock|stock|available|availability)\\b|سعر|بكم|كم سعر|قيمه|متوفر|متاح|موجود|توفر/u';

	/**
	 * True when a question on a product page is about that product: it doesn't name another
	 * product (no strict search hit for something else) or it names this one.
	 */
	private static function about_page_product( string $norm, int $pid ): bool {
		$q = AIA_Answers::tokens( $norm );
		$model = array_filter( AIA_Answers::tokens( (string) get_the_title( $pid ) ), function ( $t ) { return (bool) preg_match( '/\d/', $t ); } );
		if ( $model && array_intersect( $q, $model ) ) return true;      // names this model ("iB-48")
		$p = AIA_Products::parse( $norm );
		if ( $p['category'] !== '' || $p['min'] !== null || $p['max'] !== null ) return false; // a search ("incubators under 60")
		return count( array_filter( explode( ' ', $p['term'] ) ) ) <= 3;  // short: "how much is it?", "متوفر؟"
	}

	/** Remembers which product page the customer is on (sent by the widget as product_id). */
	private static function sync_page_product( array &$c, WP_REST_Request $req ): void {
		if ( $req->get_param( 'product_id' ) === null ) return;
		$pid = absint( $req->get_param( 'product_id' ) );
		if ( $pid && ( ! function_exists( 'wc_get_product' ) || ! ( $p = wc_get_product( $pid ) ) || $p->get_status() !== 'publish' ) ) $pid = 0;
		if ( $pid !== (int) ( $c['page_product_id'] ?? 0 ) ) {
			AIA_Conversations::update( (int) $c['id'], [ 'page_product_id' => $pid ], false );
			$c['page_product_id'] = $pid;
		}
	}

	/** A tapped "Did you mean" chip: the question as the customer's message, then the saved answer. */
	public static function pick_answer( WP_REST_Request $req ) {
		$c = AIA_Conversations::by_key( (string) $req['key'] );
		if ( ! $c ) return self::err( 'aiagent_not_found', 'Conversation not found.', 404 );
		if ( AIA_Guard::is_bot( $req ) ) return self::err( 'aiagent_rejected', 'Rejected.', 400 );
		$lang  = self::sync_lang( $c, $req );
		$after = (int) $req->get_param( 'after' );
		$a     = AIA_Answers::get( (int) $req->get_param( 'answer_id' ) );
		if ( ! $a || $a['status'] !== 'live' ) return self::err( 'aiagent_not_found', 'Answer not found.', 404 );
		if ( ! AIA_Guard::hit( 'messages', (int) AIA_Settings::get( 'limit_messages_day' ), DAY_IN_SECONDS ) ) {
			return self::err( 'aiagent_limit', AIA_I18n::t( 'limit_messages', $lang ), 429 );
		}
		$uuid = self::uuid( $req );
		if ( AIA_Conversations::uuid_exists( $uuid ) ) return new WP_REST_Response( self::bundle( $c, $after ), 200 );

		$id = (int) $c['id'];
		AIA_Conversations::add_message( $id, 'customer', AIA_Answers::title( $a, $lang ), [], 'customer', 0, $uuid );
		AIA_Answers::used( (int) $a['id'] );
		AIA_Conversations::add_message( $id, 'ai', AIA_Answers::reply_text( $a, $lang ), AIA_Answers::payload( $a ), 'answer' );
		return new WP_REST_Response( self::bundle( AIA_Conversations::get( $id ), $after ), 200 );
	}

	// ── Photos (Phase 3) ────────────────────────────────────────────────────

	/** Customer photo: stored privately, then compared with solved cases (or passed to the team). */
	public static function photo( WP_REST_Request $req ) {
		$c = AIA_Conversations::by_key( (string) $req['key'] );
		if ( ! $c ) return self::err( 'aiagent_not_found', 'Conversation not found.', 404 );
		if ( AIA_Guard::is_bot( $req ) ) return self::err( 'aiagent_rejected', 'Rejected.', 400 );
		$lang  = self::sync_lang( $c, $req );
		$after = (int) $req->get_param( 'after' );
		$uuid  = self::uuid( $req );
		if ( AIA_Conversations::uuid_exists( $uuid ) ) return new WP_REST_Response( self::bundle( $c, $after ), 200 );
		$file = $req->get_file_params()['photo'] ?? null;
		if ( ! $file || ! empty( $file['error'] ) || empty( $file['tmp_name'] ) ) return self::err( 'aiagent_upload', 'Upload failed.', 400 );
		if ( ! AIA_Guard::hit( 'photos', (int) AIA_Settings::get( 'limit_photos_day' ), DAY_IN_SECONDS ) ) {
			return self::err( 'aiagent_limit', AIA_I18n::t( 'limit_messages', $lang ), 429 );
		}
		$p = AIA_Photos::save_upload( (int) $c['id'], (string) $file['tmp_name'], filter_var( $req->get_param( 'consent' ), FILTER_VALIDATE_BOOLEAN ) );
		if ( is_wp_error( $p ) ) return $p;

		$id      = (int) $c['id'];
		$caption = AIA_Guard::clean_text( $req->get_param( 'text' ), 500 );
		if ( $c['status'] === 'closed' ) { AIA_Conversations::update( $id, [ 'status' => 'ai' ] ); $c['status'] = 'ai'; }
		$mid = AIA_Conversations::add_message( $id, 'customer', $caption, [ 'type' => 'photo', 'photo_id' => (int) $p['id'] ], 'photo', 0, $uuid );
		AIA_Photos::update( (int) $p['id'], [ 'message_id' => $mid ] );
		AIA_Conversations::seen( $c );

		if ( $c['status'] === 'handoff' ) {
			AIA_Conversations::customer_said( $c, '📷 ' . ( $caption !== '' ? $caption : 'Photo' ) );
			return new WP_REST_Response( self::bundle( AIA_Conversations::get( $id ), $after ), 200 );
		}

		self::sync_page_product( $c, $req );
		$ctx = $c;
		if ( (string) $ctx['verified_model'] === '' && (int) ( $ctx['page_product_id'] ?? 0 ) ) $ctx['verified_model'] = (string) get_the_title( (int) $ctx['page_product_id'] );
		$m = AIA_Cases::match_photo( AIA_Photos::get( (int) $p['id'] ), $ctx, $lang );
		if ( $m['status'] === 'matched' ) {
			$t = AIA_Cases::customer_text( $m['case'], $lang );
			$text = AIA_I18n::t( 'case_match', $lang, $t['title'] ) . "\n\n" . AIA_I18n::t( 'case_steps', $lang ) . "\n" . $t['steps'];
			AIA_Conversations::add_message( $id, 'ai', $text, [ 'type' => 'case', 'case_id' => (int) $m['case']['id'], 'ask_solved' => true ], 'case' );
		} elseif ( $m['status'] === 'not_relevant' ) {
			AIA_Conversations::add_message( $id, 'ai', AIA_I18n::t( 'photo_not_relevant', $lang ), [], 'photo' );
		} else {
			$why = $m['status'] === 'off' || $m['status'] === 'error' ? 'photo_off' : 'photo_no_match';
			self::offer_team( $c, $lang, AIA_I18n::t( $why, $lang ), 'photo' );
		}
		return new WP_REST_Response( self::bundle( AIA_Conversations::get( $id ), $after ), 200 );
	}

	/** The customer's own photo, by conversation key. */
	public static function photo_file( WP_REST_Request $req ) {
		$c = AIA_Conversations::by_key( (string) $req['key'] );
		$p = $c ? AIA_Photos::get( (int) $req['pid'] ) : null;
		if ( ! $c || ! $p || (int) $p['conversation_id'] !== (int) $c['id'] ) return self::err( 'aiagent_not_found', 'Photo not found.', 404 );
		AIA_Photos::send( $p );
	}

	/** "Did this solve it?" after a matched case. */
	public static function case_feedback( WP_REST_Request $req ) {
		$c = AIA_Conversations::by_key( (string) $req['key'] );
		if ( ! $c ) return self::err( 'aiagent_not_found', 'Conversation not found.', 404 );
		if ( AIA_Guard::is_bot( $req ) ) return self::err( 'aiagent_rejected', 'Rejected.', 400 );
		$lang   = self::sync_lang( $c, $req );
		$after  = (int) $req->get_param( 'after' );
		$uuid   = self::uuid( $req );
		if ( AIA_Conversations::uuid_exists( $uuid ) ) return new WP_REST_Response( self::bundle( $c, $after ), 200 );
		$case   = AIA_Cases::get( (int) $req->get_param( 'case_id' ) );
		if ( ! $case ) return self::err( 'aiagent_not_found', 'Case not found.', 404 );
		$solved = filter_var( $req->get_param( 'solved' ), FILTER_VALIDATE_BOOLEAN );
		AIA_Cases::feedback( (int) $case['id'], $solved );
		$id = (int) $c['id'];
		AIA_Conversations::add_message( $id, 'customer', AIA_I18n::t( $solved ? 'yes_solved' : 'no_still', $lang ), [], 'customer', 0, $uuid );
		if ( $solved ) AIA_Conversations::add_message( $id, 'ai', AIA_I18n::t( 'case_thanks', $lang ), [], 'case' );
		else self::offer_team( $c, $lang, AIA_I18n::t( 'ai_no_info', $lang ), 'case' );
		return new WP_REST_Response( self::bundle( AIA_Conversations::get( $id ), $after ), 200 );
	}

	/** "Our team can help": the hand-off form when online, otherwise the WhatsApp button. */
	private static function offer_team( array $c, string $lang, string $lead, string $layer ): void {
		if ( AIA_Availability::is_online() ) {
			AIA_Conversations::add_message( (int) $c['id'], 'ai', $lead . ' ' . AIA_I18n::t( 'handoff_ask', $lang ), [ 'type' => 'form', 'form' => 'handoff' ], $layer );
		} else {
			AIA_Conversations::add_message( (int) $c['id'], 'ai', $lead . ' ' . AIA_Settings::text( 'offline', $lang, 'offline_hint' ), self::wa_payload( $c, $lang ), $layer );
		}
	}

	private static function whatsapp_offer( array $c, string $lang ): void {
		$text = AIA_Settings::text( 'offline', $lang, 'offline_hint' );
		AIA_Conversations::add_message( (int) $c['id'], 'ai', $text, self::wa_payload( $c, $lang ), 'handoff' );
	}

	private static function wa_payload( ?array $c, string $lang ): array {
		$st = AIA_Availability::state();
		return [ 'type' => 'whatsapp', 'url' => AIA_Conversations::customer_wa_link( $c, $lang ), 'state' => $st['state'], 'next_open_at' => AIA_Util::iso( $st['next_open_at'] ) ];
	}

	// ── Helpers ─────────────────────────────────────────────────────────────

	/** Everything the widget needs after any call: conversation, new messages, availability. */
	private static function bundle( array $c, int $after ): array {
		$msgs = array_map( [ 'AIA_Conversations', 'public_message' ], AIA_Conversations::messages( (int) $c['id'], max( 0, $after ) ) );
		foreach ( $msgs as &$mm ) {
			if ( ( $mm['payload']['type'] ?? '' ) === 'photo' ) $mm['payload']['url'] = AIA_Photos::public_url( $c, (int) $mm['payload']['photo_id'] );
		}
		unset( $mm );
		$lang = AIA_Util::lang( $c['lang'] );
		$assigned = (int) $c['assigned_user_id'];
		return [
			'conversation' => [
				'ref'             => (string) $c['ref'],
				'status'          => (string) $c['status'],
				'with_staff'      => $assigned > 0,
				'handoff_at'      => AIA_Util::iso_db( $c['handoff_at'] ),
				'customer_name'   => (string) $c['customer_name'],
				'customer_mobile' => (string) $c['customer_mobile'],
			],
			'messages'     => $msgs,
			'availability' => self::availability( $c, $lang ),
		];
	}

	private static function availability( ?array $c, string $lang ): array {
		$st = AIA_Availability::state();
		return [
			'online'       => $st['online'],
			'state'        => $st['state'],
			'next_open_at' => AIA_Util::iso( $st['next_open_at'] ),
			'whatsapp_url' => AIA_Conversations::customer_wa_link( $c, $lang ),
			'wait_minutes' => (int) AIA_Settings::get( 'wait_minutes' ),
		];
	}

	/** Follows the widget's current language; updates both the row and the caller's copy. */
	private static function sync_lang( array &$c, WP_REST_Request $req ): string {
		$lang = $req->get_param( 'lang' ) !== null ? AIA_Util::lang( $req->get_param( 'lang' ) ) : AIA_Util::lang( $c['lang'] );
		if ( $lang !== $c['lang'] ) {
			AIA_Conversations::update( (int) $c['id'], [ 'lang' => $lang ], false );
			$c['lang'] = $lang;
		}
		return $lang;
	}

	private static function uuid( WP_REST_Request $req ): string {
		$u = (string) $req->get_param( 'client_uuid' );
		return preg_match( '/^[A-Za-z0-9\-]{8,64}$/', $u ) ? 'c-' . substr( $u, 0, 62 ) : '';
	}

	private static function err( string $code, string $msg, int $status ): WP_Error {
		return new WP_Error( $code, $msg, [ 'status' => $status ] );
	}
}
