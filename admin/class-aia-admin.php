<?php
defined( 'ABSPATH' ) || exit;

/**
 * wp-admin: an Inbox (same routes as the iBird app, so staff can also answer from a
 * computer) with the availability controls, and a Settings page.
 */
class AIA_Admin {

	public static function init(): void {
		add_action( 'admin_menu', [ __CLASS__, 'menu' ] );
		add_action( 'admin_post_aiagent_save_settings', [ __CLASS__, 'save_settings' ] );
		add_action( 'admin_post_aiagent_save_answer', [ __CLASS__, 'save_answer' ] );
		add_action( 'admin_post_aiagent_delete_answer', [ __CLASS__, 'delete_answer' ] );
		add_action( 'admin_enqueue_scripts', [ __CLASS__, 'assets' ] );
	}

	public static function menu(): void {
		add_menu_page( 'AI Support', 'AI Support', 'manage_woocommerce', 'aiagent-inbox', [ __CLASS__, 'page_inbox' ], 'dashicons-format-chat', 57 );
		add_submenu_page( 'aiagent-inbox', 'Inbox', 'Inbox', 'manage_woocommerce', 'aiagent-inbox', [ __CLASS__, 'page_inbox' ] );
		add_submenu_page( 'aiagent-inbox', 'Saved answers', 'Answers', 'manage_woocommerce', 'aiagent-answers', [ __CLASS__, 'page_answers' ] );
		add_submenu_page( 'aiagent-inbox', 'AI Support settings', 'Settings', 'manage_options', 'aiagent-settings', [ __CLASS__, 'page_settings' ] );
	}

	// ── Saved answers ───────────────────────────────────────────────────────

	public static function page_answers(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) wp_die( 'Access denied.' );
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		$edit = isset( $_GET['edit'] ) ? sanitize_key( wp_unslash( $_GET['edit'] ) ) : '';
		$msg  = isset( $_GET['aia_msg'] ) ? sanitize_text_field( wp_unslash( $_GET['aia_msg'] ) ) : '';
		echo '<div class="wrap"><h1 class="wp-heading-inline">AI Support · Saved answers</h1> ';
		echo '<a class="page-title-action" href="' . esc_url( admin_url( 'admin.php?page=aiagent-answers&edit=new' ) ) . '">Add answer</a><hr class="wp-header-end">';
		if ( $msg === 'saved' ) echo '<div class="notice notice-success"><p>Saved.</p></div>';
		elseif ( $msg === 'deleted' ) echo '<div class="notice notice-success"><p>Deleted.</p></div>';
		elseif ( $msg !== '' ) echo '<div class="notice notice-error"><p>' . esc_html( $msg ) . '</p></div>';

		if ( $edit !== '' ) {
			self::answer_form( $edit === 'new' ? null : AIA_Answers::get( (int) $edit ), isset( $_GET['q'] ) ? sanitize_text_field( wp_unslash( $_GET['q'] ) ) : '', isset( $_GET['lang'] ) && $_GET['lang'] === 'ar' ? 'ar' : 'en' );
			echo '</div>';
			return;
		}

		// Try a question.
		$try = isset( $_GET['try'] ) ? sanitize_text_field( wp_unslash( $_GET['try'] ) ) : '';
		echo '<form method="get" style="margin:12px 0"><input type="hidden" name="page" value="aiagent-answers">';
		echo '<input type="search" name="try" class="regular-text" placeholder="Try a customer question…" value="' . esc_attr( $try ) . '"> ';
		submit_button( 'Test', 'secondary', '', false );
		echo '</form>';
		if ( $try !== '' ) {
			$d = AIA_Rest_Widget::decide( null, $try, '', preg_match( '/\p{Arabic}/u', $try ) ? 'ar' : 'en' );
			$m = AIA_Answers::match( $try );
			echo '<div class="notice notice-info inline"><p><strong>Customer would get (' . esc_html( $d['layer'] ) . '):</strong> ' . nl2br( esc_html( $d['text'] ) ) . '</p>';
			if ( $m['best'] ) echo '<p class="description">Closest saved answer: #' . (int) $m['best']['id'] . ' “' . esc_html( AIA_Answers::title( $m['best'], 'en' ) ?: AIA_Answers::title( $m['best'], 'ar' ) ) . '”, match ' . (int) round( $m['score'] * 100 ) . '% (sent as is from ' . (int) AIA_Settings::get( 'match_high' ) . '%, suggested from ' . (int) AIA_Settings::get( 'match_low' ) . '%).</p>';
			echo '</div>';
		}

		// To teach.
		$req = new WP_REST_Request( 'GET' );
		$todo = AIA_Rest_Train::unanswered( $req )->get_data();
		if ( $todo ) {
			echo '<h2>To teach <span class="count">(' . count( $todo ) . ')</span></h2><table class="widefat striped" style="max-width:900px"><tbody>';
			foreach ( array_slice( $todo, 0, 10 ) as $g ) {
				$teach = admin_url( 'admin.php?page=aiagent-answers&edit=new&lang=' . $g['lang'] . '&q=' . rawurlencode( $g['text'] ) );
				echo '<tr><td>' . esc_html( $g['text'] ) . '</td><td style="width:70px">×' . (int) $g['count'] . '</td><td style="width:90px"><a class="button button-small" href="' . esc_url( $teach ) . '">Teach</a></td></tr>';
			}
			echo '</tbody></table>';
		}

		// List.
		$q = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '';
		$r = AIA_Answers::search( $q, '', 1, 200 );
		echo '<h2>Answers <span class="count">(' . (int) $r['total'] . ')</span></h2>';
		echo '<form method="get"><input type="hidden" name="page" value="aiagent-answers"><input type="search" name="s" value="' . esc_attr( $q ) . '" placeholder="Search answers"> ';
		submit_button( 'Search', 'secondary', '', false );
		echo '</form><table class="widefat striped" style="margin-top:8px"><thead><tr><th>Question</th><th>Answer</th><th>Photo</th><th>Status</th><th>Used</th><th></th></tr></thead><tbody>';
		if ( ! $r['rows'] ) echo '<tr><td colspan="6">No saved answers yet. Add one, or use “Save as answer” on a team reply in the iBird app.</td></tr>';
		foreach ( $r['rows'] as $a ) {
			$row = AIA_Answers::app_row( $a );
			$qs  = array_merge( $row['question_en'], $row['question_ar'] );
			echo '<tr><td><strong>' . esc_html( $qs[0] ?? '' ) . '</strong>' . ( count( $qs ) > 1 ? '<br><span class="description">+' . ( count( $qs ) - 1 ) . ' more wording(s)</span>' : '' ) . '</td>';
			echo '<td>' . esc_html( AIA_Util::cut( $row['answer_en'] ?: $row['answer_ar'], 120 ) ) . '</td>';
			echo '<td>' . ( $row['photo'] ? '<img src="' . esc_url( $row['photo']['thumb'] ) . '" style="width:44px;height:44px;object-fit:cover;border-radius:4px" alt="">' : '' ) . '</td>';
			echo '<td>' . esc_html( $row['status'] ) . '</td><td>' . (int) $row['uses'] . '</td>';
			echo '<td><a href="' . esc_url( admin_url( 'admin.php?page=aiagent-answers&edit=' . $row['id'] ) ) . '">Edit</a></td></tr>';
		}
		echo '</tbody></table></div>';
		// phpcs:enable
	}

	private static function answer_form( ?array $a, string $prefill_q, string $prefill_lang ): void {
		$row = $a ? AIA_Answers::app_row( $a ) : [ 'id' => 0, 'status' => 'live', 'question_en' => [], 'question_ar' => [], 'answer_en' => '', 'answer_ar' => '', 'link_url' => '', 'product_id' => 0, 'photo' => null ];
		if ( ! $a && $prefill_q !== '' ) $row[ 'question_' . $prefill_lang ] = [ $prefill_q ];
		?>
		<form method="post" enctype="multipart/form-data" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="aiagent_save_answer">
			<input type="hidden" name="id" value="<?php echo (int) $row['id']; ?>">
			<?php wp_nonce_field( 'aiagent_save_answer' ); ?>
			<table class="form-table">
				<tr><th>Customer asks (English)</th><td><textarea name="question_en" rows="3" class="large-text" placeholder="How long is the warranty?&#10;Warranty period"><?php echo esc_textarea( implode( "\n", $row['question_en'] ) ); ?></textarea><p class="description">One wording per line. More wordings = better matching.</p></td></tr>
				<tr><th>Customer asks (Arabic)</th><td><textarea name="question_ar" rows="3" class="large-text" dir="rtl" placeholder="كم مدة الضمان؟"><?php echo esc_textarea( implode( "\n", $row['question_ar'] ) ); ?></textarea></td></tr>
				<tr><th>Our answer (English)</th><td><textarea name="answer_en" rows="4" class="large-text"><?php echo esc_textarea( $row['answer_en'] ); ?></textarea></td></tr>
				<tr><th>Our answer (Arabic)</th><td><textarea name="answer_ar" rows="4" class="large-text" dir="rtl"><?php echo esc_textarea( $row['answer_ar'] ); ?></textarea><p class="description">Fill one or both. If one is empty, the other language is sent.</p></td></tr>
				<tr><th>Photo</th><td>
					<?php if ( $row['photo'] ) : ?><img src="<?php echo esc_url( $row['photo']['thumb'] ); ?>" style="width:90px;height:90px;object-fit:cover;border-radius:6px;display:block;margin-bottom:6px" alt=""><label><input type="checkbox" name="remove_photo" value="1"> Remove photo</label><br><?php endif; ?>
					<input type="file" name="photo" accept="image/jpeg,image/png,image/webp"></td></tr>
				<tr><th>Link</th><td><input type="url" name="link_url" value="<?php echo esc_attr( $row['link_url'] ); ?>" class="regular-text" placeholder="https://… (manual, video, page)"></td></tr>
				<tr><th>Product ID</th><td><input type="number" name="product_id" value="<?php echo (int) $row['product_id'] ?: ''; ?>" class="small-text"> <span class="description">Optional: shows this product's card with the answer.</span></td></tr>
				<tr><th>Status</th><td><select name="status"><option value="live" <?php selected( $row['status'], 'live' ); ?>>Live: used on the website</option><option value="draft" <?php selected( $row['status'], 'draft' ); ?>>Draft: not used yet</option></select></td></tr>
			</table>
			<?php submit_button( $row['id'] ? 'Save answer' : 'Add answer' ); ?>
		</form>
		<?php if ( $row['id'] ) : ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" onsubmit="return confirm('Delete this answer?')">
				<input type="hidden" name="action" value="aiagent_delete_answer"><input type="hidden" name="id" value="<?php echo (int) $row['id']; ?>">
				<?php wp_nonce_field( 'aiagent_delete_answer' ); submit_button( 'Delete answer', 'delete', '', false ); ?>
			</form>
		<?php endif;
	}

	public static function save_answer(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) wp_die( 'Access denied.' );
		check_admin_referer( 'aiagent_save_answer' );
		$p  = wp_unslash( $_POST );
		$id = absint( $p['id'] ?? 0 );
		$r  = AIA_Answers::save( $id, [
			'question_en' => (string) ( $p['question_en'] ?? '' ), 'question_ar' => (string) ( $p['question_ar'] ?? '' ),
			'answer_en'   => (string) ( $p['answer_en'] ?? '' ),   'answer_ar'   => (string) ( $p['answer_ar'] ?? '' ),
			'link_url'    => (string) ( $p['link_url'] ?? '' ),    'product_id'  => absint( $p['product_id'] ?? 0 ),
			'status'      => (string) ( $p['status'] ?? 'live' ),
		], get_current_user_id() );
		$back = admin_url( 'admin.php?page=aiagent-answers' );
		if ( is_wp_error( $r ) ) { wp_safe_redirect( add_query_arg( [ 'edit' => $id ?: 'new', 'aia_msg' => rawurlencode( $r->get_error_message() ) ], $back ) ); exit; }
		if ( ! empty( $p['remove_photo'] ) ) AIA_Answers::remove_photo( (int) $r['id'], get_current_user_id() );
		if ( ! empty( $_FILES['photo']['name'] ) ) {
			$ph = AIA_Answers::set_photo( (int) $r['id'], $_FILES['photo'], get_current_user_id() ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
			if ( is_wp_error( $ph ) ) { wp_safe_redirect( add_query_arg( [ 'edit' => (int) $r['id'], 'aia_msg' => rawurlencode( $ph->get_error_message() ) ], $back ) ); exit; }
		}
		wp_safe_redirect( add_query_arg( 'aia_msg', 'saved', $back ) );
		exit;
	}

	public static function delete_answer(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) wp_die( 'Access denied.' );
		check_admin_referer( 'aiagent_delete_answer' );
		AIA_Answers::delete( absint( $_POST['id'] ?? 0 ) );
		wp_safe_redirect( admin_url( 'admin.php?page=aiagent-answers&aia_msg=deleted' ) );
		exit;
	}

	public static function assets( string $hook ): void {
		if ( strpos( $hook, 'aiagent-inbox' ) === false ) return;
		wp_enqueue_style( 'aiagent-admin', AIA_URL . 'assets/admin.css', [], AIA_VERSION );
		wp_enqueue_script( 'aiagent-admin', AIA_URL . 'assets/admin.js', [], AIA_VERSION, true );
		wp_add_inline_script( 'aiagent-admin', 'window.AIA_ADMIN = ' . wp_json_encode( [
			'rest'    => esc_url_raw( rest_url( AIA_NS . '/' ) ),
			'nonce'   => wp_create_nonce( 'wp_rest' ),
			'me'      => get_current_user_id(),
			'isAdmin' => current_user_can( 'manage_options' ),
			'open'    => isset( $_GET['c'] ) ? absint( $_GET['c'] ) : 0, // phpcs:ignore WordPress.Security.NonceVerification
			'tz'      => wp_timezone_string(),
		] ) . ';', 'before' );
	}

	public static function page_inbox(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) wp_die( 'Access denied.' );
		?>
		<div class="wrap aia-wrap">
			<h1>AI Support · Inbox</h1>
			<div id="aia-avail" class="aia-avail"></div>
			<div class="aia-inbox">
				<div class="aia-list">
					<div class="aia-tabs">
						<button type="button" data-f="handoff" class="on">Waiting</button>
						<button type="button" data-f="mine">My chats</button>
						<button type="button" data-f="all">All</button>
					</div>
					<input type="search" id="aia-q" placeholder="Search ref, name, mobile">
					<div id="aia-rows"></div>
				</div>
				<div class="aia-chat" id="aia-chat"><p class="aia-empty">Choose a conversation.</p></div>
			</div>
		</div>
		<?php
	}

	// ── Settings ────────────────────────────────────────────────────────────

	public static function page_settings(): void {
		if ( ! current_user_can( 'manage_options' ) ) wp_die( 'Access denied.' );
		$s   = AIA_Settings::all();
		$a   = AIA_Availability::get();
		$day = [ 'sat' => 'Saturday', 'sun' => 'Sunday', 'mon' => 'Monday', 'tue' => 'Tuesday', 'wed' => 'Wednesday', 'thu' => 'Thursday', 'fri' => 'Friday' ];
		$msg = isset( $_GET['aia_msg'] ) ? sanitize_text_field( wp_unslash( $_GET['aia_msg'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		$f   = function ( string $k ) use ( $s ) { return esc_attr( (string) $s[ $k ] ); };
		?>
		<div class="wrap">
			<h1>AI Support · Settings</h1>
			<?php if ( $msg === 'saved' ) : ?><div class="notice notice-success"><p>Settings saved.</p></div><?php endif; ?>
			<?php if ( $msg !== '' && $msg !== 'saved' ) : ?><div class="notice notice-error"><p><?php echo esc_html( $msg ); ?></p></div><?php endif; ?>

			<h2>Status</h2>
			<table class="widefat striped" style="max-width:720px">
				<tr><td>Warranty check (iStock Suite sales lookup)</td><td><?php echo AIA_Warranty::available() ? '✅ Available' : '⚠️ Needs iStock Suite with <code>find_sale_by_serial()</code>'; ?></td></tr>
				<tr><td>Hand-off alerts to the iBird app (iStock Suite push)</td><td><?php echo AIA_Availability::push_ready() ? '✅ Ready' : '⚠️ Not set up (iStock Suite 3.6.136+ with an APNs key). The wp-admin Inbox still works.'; ?></td></tr>
				<tr><td>WooCommerce</td><td><?php echo class_exists( 'WooCommerce' ) ? '✅ Active' : '⚠️ Not active (product search and order status need it)'; ?></td></tr>
				<tr><td>Chat right now</td><td><?php $st = AIA_Availability::state(); echo esc_html( $st['state'] ); ?></td></tr>
			</table>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="aiagent_save_settings">
				<?php wp_nonce_field( 'aiagent_save_settings' ); ?>

				<h2>Website widget</h2>
				<table class="form-table">
					<tr><th>Show the chat</th><td><label><input type="checkbox" name="enabled" value="1" <?php checked( $s['enabled'] ); ?>> On every page</label>
						<br><label><input type="checkbox" name="hide_on_checkout" value="1" <?php checked( $s['hide_on_checkout'] ); ?>> Hide on cart and checkout</label></td></tr>
					<tr><th>Brand name</th><td><input type="text" name="brand_name" value="<?php echo $f( 'brand_name' ); ?>" class="regular-text"></td></tr>
					<tr><th>Colour</th><td><input type="text" name="color" value="<?php echo $f( 'color' ); ?>" class="small-text" pattern="#[0-9a-fA-F]{6}"> <span class="description">e.g. #1f6f43</span></td></tr>
					<tr><th>Position</th><td><select name="position"><option value="right" <?php selected( $s['position'], 'right' ); ?>>Bottom right</option><option value="left" <?php selected( $s['position'], 'left' ); ?>>Bottom left</option></select></td></tr>
					<tr><th>Greeting (English)</th><td><textarea name="greeting_en" rows="2" class="large-text" placeholder="<?php echo esc_attr( AIA_I18n::t( 'greeting', 'en' ) ); ?>"><?php echo esc_textarea( $s['greeting_en'] ); ?></textarea></td></tr>
					<tr><th>Greeting (Arabic)</th><td><textarea name="greeting_ar" rows="2" class="large-text" dir="rtl" placeholder="<?php echo esc_attr( AIA_I18n::t( 'greeting', 'ar' ) ); ?>"><?php echo esc_textarea( $s['greeting_ar'] ); ?></textarea></td></tr>
				</table>

				<h2>Team, hours and WhatsApp</h2>
				<p class="description">Live chat is offered only inside working hours, when it isn't stopped or snoozed, and when at least one person is on duty (iBird app or the Inbox). Otherwise customers get the WhatsApp button. Times are in the site time zone: <code><?php echo esc_html( wp_timezone_string() ); ?></code>.</p>
				<table class="form-table">
					<?php foreach ( $day as $k => $label ) :
						$shifts = array_map( function ( $sh ) { return $sh[0] . '-' . $sh[1]; }, (array) ( $a['schedule'][ $k ] ?? [] ) ); ?>
						<tr><th><?php echo esc_html( $label ); ?></th><td><input type="text" name="hours[<?php echo esc_attr( $k ); ?>]" value="<?php echo esc_attr( implode( ', ', $shifts ) ); ?>" class="regular-text" placeholder="closed"> <span class="description">e.g. 09:00-13:00, 16:00-21:00 · empty = closed</span></td></tr>
					<?php endforeach; ?>
					<tr><th>Holidays</th><td><textarea name="holidays" rows="3" class="regular-text" placeholder="2026-12-16"><?php echo esc_textarea( implode( "\n", (array) $a['holidays'] ) ); ?></textarea><br><span class="description">One date per line (YYYY-MM-DD). Chat is closed all day.</span></td></tr>
					<tr><th>WhatsApp number</th><td><input type="text" name="whatsapp_number" value="<?php echo $f( 'whatsapp_number' ); ?>" class="regular-text" placeholder="97333334444"> <span class="description">International format, digits only. Used for the WhatsApp button.</span></td></tr>
					<tr><th>Country code</th><td><input type="text" name="country_code" value="<?php echo $f( 'country_code' ); ?>" class="small-text"> <span class="description">Added to 8-digit local mobiles for WhatsApp links.</span></td></tr>
					<tr><th>Offer WhatsApp after</th><td><input type="number" name="wait_minutes" value="<?php echo $f( 'wait_minutes' ); ?>" min="1" max="60" class="small-text"> minutes of waiting for the team</td></tr>
					<tr><th>Offline message (English)</th><td><textarea name="offline_en" rows="2" class="large-text" placeholder="<?php echo esc_attr( AIA_I18n::t( 'offline_hint', 'en' ) ); ?>"><?php echo esc_textarea( $s['offline_en'] ); ?></textarea></td></tr>
					<tr><th>Offline message (Arabic)</th><td><textarea name="offline_ar" rows="2" class="large-text" dir="rtl" placeholder="<?php echo esc_attr( AIA_I18n::t( 'offline_hint', 'ar' ) ); ?>"><?php echo esc_textarea( $s['offline_ar'] ); ?></textarea></td></tr>
					<tr><th>E-mail copy of hand-offs</th><td><input type="email" name="notify_email" value="<?php echo $f( 'notify_email' ); ?>" class="regular-text"> <span class="description">Optional.</span></td></tr>
				</table>

				<h2>Product search</h2>
				<table class="form-table">
					<tr><th>Words → category</th><td><textarea name="synonyms" rows="5" class="large-text code"><?php echo esc_textarea( $s['synonyms'] ); ?></textarea>
						<br><span class="description">One rule per line: <code>word, word, كلمة =&gt; category-slug</code>. A matching word limits the search to that WooCommerce category.</span></td></tr>
				</table>

				<h2>Limits per visitor</h2>
				<table class="form-table">
					<tr><th>Messages per day</th><td><input type="number" name="limit_messages_day" value="<?php echo $f( 'limit_messages_day' ); ?>" min="0" class="small-text"></td></tr>
					<tr><th>Warranty / order checks per hour</th><td><input type="number" name="limit_lookups_hour" value="<?php echo $f( 'limit_lookups_hour' ); ?>" min="0" class="small-text"></td></tr>
					<tr><th>Requests for a person per day</th><td><input type="number" name="limit_handoffs_day" value="<?php echo $f( 'limit_handoffs_day' ); ?>" min="0" class="small-text"></td></tr>
					<tr><th>New chats per day</th><td><input type="number" name="limit_convs_day" value="<?php echo $f( 'limit_convs_day' ); ?>" min="0" class="small-text"> <span class="description">0 = no limit</span></td></tr>
				</table>

				<h2>Privacy</h2>
				<table class="form-table">
					<tr><th>Keep chats for</th><td><input type="number" name="retention_days" value="<?php echo $f( 'retention_days' ); ?>" min="7" class="small-text"> days after the last message</td></tr>
					<tr><th>Uninstall</th><td><label><input type="checkbox" name="delete_on_uninstall" value="1" <?php checked( $s['delete_on_uninstall'] ); ?>> Delete all chats and settings when the plugin is deleted</label></td></tr>
				</table>
				<?php submit_button( 'Save settings' ); ?>
			</form>
		</div>
		<?php
	}

	public static function save_settings(): void {
		if ( ! current_user_can( 'manage_options' ) ) wp_die( 'Access denied.' );
		check_admin_referer( 'aiagent_save_settings' );
		$p    = wp_unslash( $_POST );
		$back = admin_url( 'admin.php?page=aiagent-settings' );

		// Working hours: "09:00-13:00, 16:00-21:00" per day.
		$raw = [];
		foreach ( AIA_Availability::DAYS as $d ) {
			$raw[ $d ] = [];
			$txt = trim( (string) ( $p['hours'][ $d ] ?? '' ) );
			if ( $txt === '' ) continue;
			foreach ( preg_split( '/\s*,\s*/', $txt ) as $part ) {
				$se = array_map( 'trim', preg_split( '/\s*[-–]\s*/u', $part ) );
				$raw[ $d ][] = [ $se[0] ?? '', $se[1] ?? '' ];
			}
		}
		$schedule = AIA_Availability::clean_schedule( $raw );
		$holidays = AIA_Availability::clean_holidays( (string) ( $p['holidays'] ?? '' ) );
		foreach ( [ $schedule, $holidays ] as $r ) {
			if ( is_wp_error( $r ) ) { wp_safe_redirect( add_query_arg( 'aia_msg', rawurlencode( $r->get_error_message() ), $back ) ); exit; }
		}
		AIA_Availability::save_hours( get_current_user_id(), $schedule, $holidays );

		$int = function ( $k, $min, $max ) use ( $p ) { return max( $min, min( $max, (int) ( $p[ $k ] ?? 0 ) ) ); };
		AIA_Settings::update( [
			'enabled'             => empty( $p['enabled'] ) ? 0 : 1,
			'hide_on_checkout'    => empty( $p['hide_on_checkout'] ) ? 0 : 1,
			'brand_name'          => sanitize_text_field( (string) ( $p['brand_name'] ?? '' ) ),
			'color'               => sanitize_hex_color( (string) ( $p['color'] ?? '' ) ) ?: '#1f6f43',
			'position'            => ( $p['position'] ?? '' ) === 'left' ? 'left' : 'right',
			'greeting_en'         => sanitize_textarea_field( (string) ( $p['greeting_en'] ?? '' ) ),
			'greeting_ar'         => sanitize_textarea_field( (string) ( $p['greeting_ar'] ?? '' ) ),
			'offline_en'          => sanitize_textarea_field( (string) ( $p['offline_en'] ?? '' ) ),
			'offline_ar'          => sanitize_textarea_field( (string) ( $p['offline_ar'] ?? '' ) ),
			'whatsapp_number'     => AIA_Util::digits( (string) ( $p['whatsapp_number'] ?? '' ) ),
			'country_code'        => AIA_Util::digits( (string) ( $p['country_code'] ?? '973' ) ) ?: '973',
			'wait_minutes'        => $int( 'wait_minutes', 1, 60 ),
			'notify_email'        => sanitize_email( (string) ( $p['notify_email'] ?? '' ) ),
			'synonyms'            => sanitize_textarea_field( (string) ( $p['synonyms'] ?? '' ) ),
			'limit_messages_day'  => $int( 'limit_messages_day', 0, 10000 ),
			'limit_lookups_hour'  => $int( 'limit_lookups_hour', 0, 1000 ),
			'limit_handoffs_day'  => $int( 'limit_handoffs_day', 0, 1000 ),
			'limit_convs_day'     => $int( 'limit_convs_day', 0, 10000 ),
			'retention_days'      => $int( 'retention_days', 7, 3650 ),
			'delete_on_uninstall' => empty( $p['delete_on_uninstall'] ) ? 0 : 1,
		] );
		wp_safe_redirect( add_query_arg( 'aia_msg', 'saved', $back ) );
		exit;
	}
}
