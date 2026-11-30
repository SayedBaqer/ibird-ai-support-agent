<?php
defined( 'ABSPATH' ) || exit;

/**
 * wp-admin: an Inbox (same routes as the iBird app, so staff can also answer from a
 * computer) with the availability controls, and a Settings page.
 */
class AIA_Admin {

	public static function init(): void {
		add_action( 'admin_menu', [ __CLASS__, 'menu' ] );
		add_action( 'admin_post_aia_save_settings', [ __CLASS__, 'save_settings' ] );
		add_action( 'admin_post_aia_save_answer', [ __CLASS__, 'save_answer' ] );
		add_action( 'admin_post_aia_updates', [ __CLASS__, 'updates_action' ] );
		add_action( 'admin_post_aia_ai', [ __CLASS__, 'ai_action' ] );
		add_action( 'admin_post_aia_save_note', [ __CLASS__, 'save_note' ] );
		add_action( 'admin_post_aia_case', [ __CLASS__, 'case_action' ] );
		add_action( 'admin_post_aia_delete_answer', [ __CLASS__, 'delete_answer' ] );
		add_action( 'admin_enqueue_scripts', [ __CLASS__, 'assets' ] );
	}

	public static function menu(): void {
		add_menu_page( 'AI Support', 'AI Support', 'manage_woocommerce', 'aia-inbox', [ __CLASS__, 'page_inbox' ], 'dashicons-format-chat', 57 );
		add_submenu_page( 'aia-inbox', 'Inbox', 'Inbox', 'manage_woocommerce', 'aia-inbox', [ __CLASS__, 'page_inbox' ] );
		add_submenu_page( 'aia-inbox', 'Saved answers', 'Answers', 'manage_woocommerce', 'aia-answers', [ __CLASS__, 'page_answers' ] );
		add_submenu_page( 'aia-inbox', 'Photo cases', 'Cases', 'manage_woocommerce', 'aia-cases', [ __CLASS__, 'page_cases' ] );
		add_submenu_page( 'aia-inbox', 'Knowledge notes', 'Knowledge', 'manage_woocommerce', 'aia-knowledge', [ __CLASS__, 'page_knowledge' ] );
		add_submenu_page( 'aia-inbox', 'AI Support settings', 'Settings', 'manage_options', 'aia-settings', [ __CLASS__, 'page_settings' ] );
	}

	// ── Photo cases ─────────────────────────────────────────────────────────

	public static function page_cases(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) wp_die( 'Access denied.' );
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		$id  = isset( $_GET['case'] ) ? absint( $_GET['case'] ) : 0;
		$msg = isset( $_GET['aia_msg'] ) ? sanitize_text_field( wp_unslash( $_GET['aia_msg'] ) ) : '';
		// phpcs:enable
		$form = function ( string $do, string $label, string $class = 'button', array $extra = [] ) use ( $id ) {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline-block;margin:0 6px 6px 0">';
			echo '<input type="hidden" name="action" value="aia_case"><input type="hidden" name="case" value="' . (int) $id . '"><input type="hidden" name="do" value="' . esc_attr( $do ) . '">';
			wp_nonce_field( 'aia_case' );
			echo '<button class="' . esc_attr( $class ) . '"' . ( ! empty( $extra['confirm'] ) ? ' onclick="return confirm(\'' . esc_js( $extra['confirm'] ) . '\')"' : '' ) . '>' . esc_html( $label ) . '</button></form>';
		};
		echo '<div class="wrap"><h1 class="wp-heading-inline">AI Support · Photo cases</h1> ';
		$form( 'new', 'Add case', 'page-title-action' );
		echo '<hr class="wp-header-end">';
		if ( $msg !== '' ) echo '<div class="notice notice-info"><p>' . esc_html( $msg ) . '</p></div>';

		if ( ! $id ) {
			echo '<p class="description">Solved problems with photos. Customers who send a similar photo on the website get the fix steps. Flow: add photos → Analyse → discuss with the AI → Finalise (drafts the card in English and Arabic) → check it → Live. “Save as case” on a chat in the iBird app or the Inbox starts a case from that chat.</p>';
			echo '<table class="widefat striped"><thead><tr><th></th><th>Case</th><th>Models</th><th>Status</th><th>Photos</th><th>Used</th><th>Solved / not</th></tr></thead><tbody>';
			$rows = AIA_Cases::search( '', '' );
			if ( ! $rows ) echo '<tr><td colspan="7">No cases yet.</td></tr>';
			foreach ( $rows as $c ) {
				$r = AIA_Cases::row( $c );
				echo '<tr><td style="width:56px">' . ( $r['thumb'] ? '<img src="' . esc_url( $r['thumb'] ) . '" style="width:48px;height:48px;object-fit:cover;border-radius:4px" alt="">' : '' ) . '</td>';
				echo '<td><a href="' . esc_url( admin_url( 'admin.php?page=aia-cases&case=' . $r['id'] ) ) . '"><strong>' . esc_html( ( $r['title_en'] ?: $r['title_ar'] ) ?: 'Case #' . $r['id'] ) . '</strong></a></td>';
				echo '<td>' . esc_html( $r['models'] ) . '</td><td>' . esc_html( $r['status'] ) . '</td><td>' . (int) $r['photos'] . '</td><td>' . (int) $r['uses'] . '</td><td>' . (int) $r['solved_count'] . ' / ' . (int) $r['unsolved_count'] . '</td></tr>';
			}
			echo '</tbody></table></div>';
			return;
		}

		$c = AIA_Cases::get( $id );
		if ( ! $c ) { echo '<p>Case not found.</p></div>'; return; }
		$r = AIA_Cases::row( $c, true );
		echo '<p><a href="' . esc_url( admin_url( 'admin.php?page=aia-cases' ) ) . '">← All cases</a> · Case #' . (int) $id . ' · <strong>' . esc_html( $r['status'] ) . '</strong>' . ( $r['status'] === 'live' && ! $r['matchable'] ? ' · <span style="color:#b32d2e">not matchable yet (photos not embedded: check the Gemini key / quota, then save again)</span>' : '' ) . '</p>';

		echo '<h2>Photos</h2><div style="display:flex;gap:10px;flex-wrap:wrap">';
		foreach ( $r['media'] as $m ) echo '<a href="' . esc_url( $m['url'] ) . '" target="_blank"><img src="' . esc_url( $m['thumb'] ) . '" style="width:120px;height:120px;object-fit:cover;border-radius:6px" alt=""></a>';
		echo '</div><form method="post" enctype="multipart/form-data" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="margin:8px 0">';
		echo '<input type="hidden" name="action" value="aia_case"><input type="hidden" name="case" value="' . (int) $id . '"><input type="hidden" name="do" value="photo">';
		wp_nonce_field( 'aia_case' );
		echo '<input type="file" name="photo" accept="image/jpeg,image/png,image/webp" required> <select name="role"><option value="symptom">Problem</option><option value="fix">Fix</option><option value="reference">Reference</option></select> <button class="button">Add photo</button></form>';

		echo '<h2>Discussion with the AI</h2>';
		$form( 'analyze', 'Analyse photos' );
		echo '<div style="max-width:820px;background:#fff;border:1px solid #dcdcde;border-radius:6px;padding:10px;margin:6px 0">';
		if ( ! $r['notes'] ) echo '<p class="description">No messages yet. Start with “Analyse photos”, then tell the AI what you found.</p>';
		foreach ( $r['notes'] as $n ) {
			echo '<div style="margin:6px 0;padding:8px 10px;border-radius:8px;background:' . ( $n['from'] === 'ai' ? '#f6f7f7' : '#e7f1fb' ) . '"><strong>' . esc_html( $n['name'] ) . '</strong> <span class="description">' . esc_html( (string) $n['at'] ) . '</span><div style="white-space:pre-wrap">' . esc_html( $n['text'] ) . '</div></div>';
		}
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="aia_case"><input type="hidden" name="case" value="' . (int) $id . '"><input type="hidden" name="do" value="discuss">';
		wp_nonce_field( 'aia_case' );
		echo '<textarea name="text" rows="3" class="large-text" placeholder="What you found, what fixed it, questions for the AI…" required></textarea><p><button class="button button-primary">Send</button></p></form></div>';
		$form( 'finalize', 'Finalise: draft the case card' );

		echo '<h2>Case card</h2><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="aia_case"><input type="hidden" name="case" value="' . (int) $id . '"><input type="hidden" name="do" value="save">';
		wp_nonce_field( 'aia_case' );
		echo '<table class="form-table">';
		$fields = [ 'title' => 'Title', 'symptom' => 'What the customer sees', 'cause' => 'Cause', 'fix_steps' => 'Fix steps (one per line)' ];
		foreach ( $fields as $k => $label ) {
			foreach ( [ 'en' => 'English', 'ar' => 'Arabic' ] as $l => $ln ) {
				$name = $k . '_' . $l; $v = (string) $r[ $name ];
				echo '<tr><th>' . esc_html( $label . ' (' . $ln . ')' ) . '</th><td>';
				echo $k === 'title' ? '<input type="text" name="' . esc_attr( $name ) . '" value="' . esc_attr( $v ) . '" class="large-text"' . ( $l === 'ar' ? ' dir="rtl"' : '' ) . '>'
					: '<textarea name="' . esc_attr( $name ) . '" rows="' . ( $k === 'fix_steps' ? 5 : 2 ) . '" class="large-text"' . ( $l === 'ar' ? ' dir="rtl"' : '' ) . '>' . esc_textarea( $v ) . '</textarea>';
				echo '</td></tr>';
			}
		}
		echo '<tr><th>Models</th><td><input type="text" name="models" value="' . esc_attr( $r['models'] ) . '" class="regular-text" placeholder="iB-48, iB-96"> <span class="description">Customers who verified another model won\'t be matched to this case.</span></td></tr>';
		echo '<tr><th>Warranty impact</th><td><textarea name="warranty_impact" rows="2" class="large-text">' . esc_textarea( (string) $r['warranty_impact'] ) . '</textarea></td></tr>';
		echo '<tr><th>Contact the team when</th><td><textarea name="escalate_when" rows="2" class="large-text">' . esc_textarea( (string) $r['escalate_when'] ) . '</textarea></td></tr>';
		echo '<tr><th>Status</th><td><select name="status"><option value="draft"' . selected( $r['status'], 'draft', false ) . '>Draft</option><option value="live"' . selected( $r['status'], 'live', false ) . '>Live: match customer photos</option></select></td></tr>';
		echo '</table><p><button class="button button-primary">Save case</button></p></form>';
		$form( 'delete', 'Delete case', 'button button-link-delete', [ 'confirm' => 'Delete this case and its photos?' ] );
		echo '</div>';
	}

	public static function case_action(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) wp_die( 'Access denied.' );
		check_admin_referer( 'aia_case' );
		$p   = wp_unslash( $_POST );
		$id  = absint( $p['case'] ?? 0 );
		$do  = sanitize_key( $p['do'] ?? '' );
		$uid = get_current_user_id();
		$msg = '';
		switch ( $do ) {
			case 'new':
				$c = AIA_Cases::save( 0, [ 'status' => 'draft' ], $uid );
				$id = is_wp_error( $c ) ? 0 : (int) $c['id'];
				break;
			case 'photo':
				if ( ! empty( $_FILES['photo']['tmp_name'] ) ) {
					$m = AIA_Cases::add_photo( $id, (string) $_FILES['photo']['tmp_name'], (string) $_FILES['photo']['name'], (string) ( $p['role'] ?? 'symptom' ) ); // phpcs:ignore
					$msg = is_wp_error( $m ) ? $m->get_error_message() : 'Photo added.';
				}
				break;
			case 'analyze':
				$r = AIA_Cases::analyze( $id );
				$msg = is_wp_error( $r ) ? $r->get_error_message() : 'Analysis added to the discussion.';
				break;
			case 'discuss':
				$r = AIA_Cases::discuss( $id, $uid, sanitize_textarea_field( (string) ( $p['text'] ?? '' ) ) );
				$msg = is_wp_error( $r ) ? $r->get_error_message() : ( $r['error'] ?? '' );
				break;
			case 'finalize':
				$r = AIA_Cases::finalize( $id, $uid );
				$msg = is_wp_error( $r ) ? $r->get_error_message() : 'Case card drafted. Check it, then set it Live.';
				break;
			case 'save':
				$r = AIA_Cases::save( $id, array_intersect_key( $p, array_flip( AIA_Cases::FIELDS ) ), $uid );
				$msg = is_wp_error( $r ) ? $r->get_error_message() : 'Case saved.';
				break;
			case 'delete':
				AIA_Cases::delete( $id );
				$id = 0; $msg = 'Case deleted.';
				break;
		}
		$url = admin_url( 'admin.php?page=aia-cases' . ( $id ? '&case=' . $id : '' ) );
		wp_safe_redirect( $msg !== '' ? add_query_arg( 'aia_msg', rawurlencode( $msg ), $url ) : $url );
		exit;
	}

	// ── Knowledge notes ─────────────────────────────────────────────────────

	public static function page_knowledge(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) wp_die( 'Access denied.' );
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		$edit = isset( $_GET['edit'] ) ? sanitize_key( wp_unslash( $_GET['edit'] ) ) : '';
		$msg  = isset( $_GET['aia_msg'] ) ? sanitize_text_field( wp_unslash( $_GET['aia_msg'] ) ) : '';
		// phpcs:enable
		echo '<div class="wrap"><h1 class="wp-heading-inline">AI Support · Knowledge notes</h1> <a class="page-title-action" href="' . esc_url( admin_url( 'admin.php?page=aia-knowledge&edit=new' ) ) . '">Add note</a><hr class="wp-header-end">';
		echo '<p class="description">Longer reference text Gemini may answer from: policies (returns, delivery, warranty terms), care guides, manual pages. Products, pages and posts are read automatically. For a fixed reply to a common question, use Answers instead.</p>';
		if ( $msg !== '' ) echo '<div class="notice notice-' . ( $msg === 'saved' || $msg === 'deleted' ? 'success' : 'error' ) . '"><p>' . esc_html( $msg === 'saved' ? 'Saved.' : ( $msg === 'deleted' ? 'Deleted.' : $msg ) ) . '</p></div>';

		if ( $edit !== '' ) {
			$n = $edit === 'new' ? null : AIA_Knowledge::get_note( (int) $edit );
			$r = $n ? AIA_Knowledge::note_row( $n ) : [ 'id' => 0, 'title' => '', 'body_en' => '', 'body_ar' => '', 'link_url' => '', 'product_id' => 0, 'product_ids' => [], 'status' => 'live' ];
			?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="aia_save_note"><input type="hidden" name="id" value="<?php echo (int) $r['id']; ?>">
				<?php wp_nonce_field( 'aia_save_note' ); ?>
				<table class="form-table">
					<tr><th>Title</th><td><input type="text" name="title" value="<?php echo esc_attr( $r['title'] ); ?>" class="regular-text" placeholder="Returns policy"></td></tr>
					<tr><th>Text (English)</th><td><textarea name="body_en" rows="8" class="large-text"><?php echo esc_textarea( $r['body_en'] ); ?></textarea></td></tr>
					<tr><th>Text (Arabic)</th><td><textarea name="body_ar" rows="8" class="large-text" dir="rtl"><?php echo esc_textarea( $r['body_ar'] ); ?></textarea></td></tr>
					<tr><th>Link</th><td><input type="url" name="link_url" value="<?php echo esc_attr( $r['link_url'] ); ?>" class="regular-text"> <span class="description">Shown to customers as the source.</span></td></tr>
					<tr><th>Products</th><td><input type="text" name="product_ids" value="<?php echo esc_attr( implode( ', ', $r['product_ids'] ) ); ?>" class="regular-text" placeholder="e.g. 10, 11, 14"> <span class="description">Product IDs this note is about (one or several). Empty = general.</span></td></tr>
					<tr><th>Status</th><td><select name="status"><option value="live" <?php selected( $r['status'], 'live' ); ?>>Live</option><option value="draft" <?php selected( $r['status'], 'draft' ); ?>>Draft</option></select></td></tr>
				</table>
				<?php submit_button( $r['id'] ? 'Save note' : 'Add note', 'primary', 'save' ); ?>
				<?php if ( $r['id'] ) submit_button( 'Delete note', 'delete', 'delete', false, [ 'onclick' => "return confirm('Delete this note?')" ] ); ?>
			</form></div>
			<?php
			return;
		}
		$rows = AIA_Knowledge::notes( '' );
		echo '<table class="widefat striped"><thead><tr><th>Title</th><th>Text</th><th>Status</th><th>Updated</th><th></th></tr></thead><tbody>';
		if ( ! $rows ) echo '<tr><td colspan="5">No notes yet.</td></tr>';
		foreach ( $rows as $r ) {
			echo '<tr><td><strong>' . esc_html( $r['title'] ) . '</strong></td><td>' . esc_html( AIA_Util::cut( $r['body_en'] ?: $r['body_ar'], 140 ) ) . '</td><td>' . esc_html( $r['status'] ) . '</td><td>' . esc_html( (string) $r['updated_at'] ) . '</td>';
			echo '<td><a href="' . esc_url( admin_url( 'admin.php?page=aia-knowledge&edit=' . $r['id'] ) ) . '">Edit</a></td></tr>';
		}
		echo '</tbody></table></div>';
	}

	public static function save_note(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) wp_die( 'Access denied.' );
		check_admin_referer( 'aia_save_note' );
		$p    = wp_unslash( $_POST );
		$id   = absint( $p['id'] ?? 0 );
		$back = admin_url( 'admin.php?page=aia-knowledge' );
		if ( isset( $p['delete'] ) && $id ) {
			AIA_Knowledge::delete_note( $id );
			wp_safe_redirect( add_query_arg( 'aia_msg', 'deleted', $back ) ); exit;
		}
		$r = AIA_Knowledge::save_note( $id, array_intersect_key( $p, array_flip( [ 'title', 'body_en', 'body_ar', 'link_url', 'product_ids', 'status' ] ) ), get_current_user_id() );
		if ( is_wp_error( $r ) ) { wp_safe_redirect( add_query_arg( [ 'edit' => $id ?: 'new', 'aia_msg' => rawurlencode( $r->get_error_message() ) ], $back ) ); exit; }
		wp_safe_redirect( add_query_arg( 'aia_msg', 'saved', $back ) ); exit;
	}

	// ── Saved answers ───────────────────────────────────────────────────────

	public static function page_answers(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) wp_die( 'Access denied.' );
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		$edit = isset( $_GET['edit'] ) ? sanitize_key( wp_unslash( $_GET['edit'] ) ) : '';
		$msg  = isset( $_GET['aia_msg'] ) ? sanitize_text_field( wp_unslash( $_GET['aia_msg'] ) ) : '';
		echo '<div class="wrap"><h1 class="wp-heading-inline">AI Support · Saved answers</h1> ';
		echo '<a class="page-title-action" href="' . esc_url( admin_url( 'admin.php?page=aia-answers&edit=new' ) ) . '">Add answer</a><hr class="wp-header-end">';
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
		echo '<form method="get" style="margin:12px 0"><input type="hidden" name="page" value="aia-answers">';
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
				$teach = admin_url( 'admin.php?page=aia-answers&edit=new&lang=' . $g['lang'] . '&q=' . rawurlencode( $g['text'] ) );
				echo '<tr><td>' . esc_html( $g['text'] ) . '</td><td style="width:70px">×' . (int) $g['count'] . '</td><td style="width:90px"><a class="button button-small" href="' . esc_url( $teach ) . '">Teach</a></td></tr>';
			}
			echo '</tbody></table>';
		}

		// List.
		$q = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '';
		$r = AIA_Answers::search( $q, '', 1, 200 );
		echo '<h2>Answers <span class="count">(' . (int) $r['total'] . ')</span></h2>';
		echo '<form method="get"><input type="hidden" name="page" value="aia-answers"><input type="search" name="s" value="' . esc_attr( $q ) . '" placeholder="Search answers"> ';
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
			echo '<td><a href="' . esc_url( admin_url( 'admin.php?page=aia-answers&edit=' . $row['id'] ) ) . '">Edit</a></td></tr>';
		}
		echo '</tbody></table></div>';
		// phpcs:enable
	}

	private static function answer_form( ?array $a, string $prefill_q, string $prefill_lang ): void {
		$row = $a ? AIA_Answers::app_row( $a ) : [ 'id' => 0, 'status' => 'live', 'question_en' => [], 'question_ar' => [], 'answer_en' => '', 'answer_ar' => '', 'link_url' => '', 'product_id' => 0, 'product_ids' => [], 'photo' => null ];
		if ( ! $a && $prefill_q !== '' ) $row[ 'question_' . $prefill_lang ] = [ $prefill_q ];
		?>
		<form method="post" enctype="multipart/form-data" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="aia_save_answer">
			<input type="hidden" name="id" value="<?php echo (int) $row['id']; ?>">
			<?php wp_nonce_field( 'aia_save_answer' ); ?>
			<table class="form-table">
				<tr><th>Customer asks (English)</th><td><textarea name="question_en" rows="3" class="large-text" placeholder="How long is the warranty?&#10;Warranty period"><?php echo esc_textarea( implode( "\n", $row['question_en'] ) ); ?></textarea><p class="description">One wording per line. More wordings = better matching.</p></td></tr>
				<tr><th>Customer asks (Arabic)</th><td><textarea name="question_ar" rows="3" class="large-text" dir="rtl" placeholder="كم مدة الضمان؟"><?php echo esc_textarea( implode( "\n", $row['question_ar'] ) ); ?></textarea></td></tr>
				<tr><th>Our answer (English)</th><td><textarea name="answer_en" rows="4" class="large-text"><?php echo esc_textarea( $row['answer_en'] ); ?></textarea></td></tr>
				<tr><th>Our answer (Arabic)</th><td><textarea name="answer_ar" rows="4" class="large-text" dir="rtl"><?php echo esc_textarea( $row['answer_ar'] ); ?></textarea><p class="description">Fill one or both. If one is empty, the other language is sent.</p></td></tr>
				<tr><th>Photo</th><td>
					<?php if ( $row['photo'] ) : ?><img src="<?php echo esc_url( $row['photo']['thumb'] ); ?>" style="width:90px;height:90px;object-fit:cover;border-radius:6px;display:block;margin-bottom:6px" alt=""><label><input type="checkbox" name="remove_photo" value="1"> Remove photo</label><br><?php endif; ?>
					<input type="file" name="photo" accept="image/jpeg,image/png,image/webp"></td></tr>
				<tr><th>Link</th><td><input type="url" name="link_url" value="<?php echo esc_attr( $row['link_url'] ); ?>" class="regular-text" placeholder="https://… (manual, video, page)"></td></tr>
				<tr><th>Products</th><td><input type="text" name="product_ids" value="<?php echo esc_attr( implode( ', ', $row['product_ids'] ) ); ?>" class="regular-text" placeholder="e.g. 10, 11, 14"> <span class="description">Optional: product IDs this answer is about (one or several); their cards are shown with the answer.</span></td></tr>
				<tr><th>Status</th><td><select name="status"><option value="live" <?php selected( $row['status'], 'live' ); ?>>Live: used on the website</option><option value="draft" <?php selected( $row['status'], 'draft' ); ?>>Draft: not used yet</option></select></td></tr>
			</table>
			<?php submit_button( $row['id'] ? 'Save answer' : 'Add answer' ); ?>
		</form>
		<?php if ( $row['id'] ) : ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" onsubmit="return confirm('Delete this answer?')">
				<input type="hidden" name="action" value="aia_delete_answer"><input type="hidden" name="id" value="<?php echo (int) $row['id']; ?>">
				<?php wp_nonce_field( 'aia_delete_answer' ); submit_button( 'Delete answer', 'delete', '', false ); ?>
			</form>
		<?php endif;
	}

	public static function save_answer(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) wp_die( 'Access denied.' );
		check_admin_referer( 'aia_save_answer' );
		$p  = wp_unslash( $_POST );
		$id = absint( $p['id'] ?? 0 );
		$r  = AIA_Answers::save( $id, [
			'question_en' => (string) ( $p['question_en'] ?? '' ), 'question_ar' => (string) ( $p['question_ar'] ?? '' ),
			'answer_en'   => (string) ( $p['answer_en'] ?? '' ),   'answer_ar'   => (string) ( $p['answer_ar'] ?? '' ),
			'link_url'    => (string) ( $p['link_url'] ?? '' ),    'product_ids' => (string) ( $p['product_ids'] ?? '' ),
			'status'      => (string) ( $p['status'] ?? 'live' ),
		], get_current_user_id() );
		$back = admin_url( 'admin.php?page=aia-answers' );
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
		check_admin_referer( 'aia_delete_answer' );
		AIA_Answers::delete( absint( $_POST['id'] ?? 0 ) );
		wp_safe_redirect( admin_url( 'admin.php?page=aia-answers&aia_msg=deleted' ) );
		exit;
	}

	public static function assets( string $hook ): void {
		if ( strpos( $hook, 'aia-inbox' ) === false ) return;
		wp_enqueue_style( 'aia-admin', AIA_URL . 'assets/admin.css', [], AIA_VERSION );
		wp_enqueue_script( 'aia-admin', AIA_URL . 'assets/admin.js', [], AIA_VERSION, true );
		wp_add_inline_script( 'aia-admin', 'window.AIA_ADMIN = ' . wp_json_encode( [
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
				<tr><td>Warranty check (iStock Suite sales lookup)</td><td><?php echo AIA_Warranty::available() ? '✅ Available' . ( AIA_Sales::bridge() ? '' : ' (reads iStock invoices directly)' ) : '⚠️ Needs iStock Suite installed'; ?></td></tr>
				<tr><td>Hand-off alerts to the iBird app (iStock Suite push)</td><td><?php echo AIA_Availability::push_ready() ? '✅ Ready' : '⚠️ Not set up (iStock Suite 3.6.136+ with an APNs key). The wp-admin Inbox still works.'; ?></td></tr>
				<tr><td>WooCommerce</td><td><?php echo class_exists( 'WooCommerce' ) ? '✅ Active' : '⚠️ Not active (product search and order status need it)'; ?></td></tr>
				<tr><td>Chat right now</td><td><?php $st = AIA_Availability::state(); echo esc_html( $st['state'] ); ?></td></tr>
				<?php $lg = AIA_Legacy::report(); if ( ! empty( $lg['found'] ) ) : ?>
					<tr><td>Carried over from version 1.x</td><td><?php echo esc_html( isset( $lg['error'] ) ? 'Failed: ' . $lg['error'] : sprintf( '%d saved answers, %d knowledge notes, %d rules%s', $lg['answers'] ?? 0, $lg['notes'] ?? 0, $lg['rules'] ?? 0, ! empty( $lg['key'] ) ? ', Gemini key' : '' ) ); ?></td></tr>
				<?php endif; ?>
			</table>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="aia_save_settings">
				<?php wp_nonce_field( 'aia_save_settings' ); ?>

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

			<?php $ai = AIA_Rest_Train::ai_status(); $kn = AIA_Knowledge::status(); ?>
			<h2 id="ai">Gemini answers (free tier)</h2>
			<p class="description">For questions no saved answer covers, the assistant reads your products, pages, posts and knowledge notes and answers with Gemini, only from those sources. Without a key, or when today's allowance is used, the chat keeps working without AI. Get a free key at Google AI Studio (aistudio.google.com → Get API key). On the free tier Google may use what is sent to improve its products; phone numbers, e-mails, serials and invoice numbers are masked first.</p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="aia_ai">
				<?php wp_nonce_field( 'aia_ai' ); ?>
				<table class="form-table">
					<tr><th>Gemini API key</th><td>
						<?php if ( $ai['key_in_config'] ) : ?><code>AIAGENT_GEMINI_KEY</code> is set in wp-config.php.
						<?php else : ?><input type="password" name="gemini_key" class="regular-text" autocomplete="new-password" placeholder="<?php echo $ai['key_set'] ? 'Key saved (leave empty to keep)' : 'Paste the key'; ?>">
							<?php if ( $ai['key_set'] ) : ?><label><input type="checkbox" name="clear_key" value="1"> Remove key</label><?php endif; ?>
						<?php endif; ?>
						<p><button class="button" name="do" value="test">Test connection</button></p></td></tr>
					<tr><th>Use Gemini</th><td><label><input type="checkbox" name="ai_enabled" value="1" <?php checked( AIA_Settings::get( 'ai_enabled' ) ); ?>> Answer from our data with Gemini</label></td></tr>
					<tr><th>Models</th><td>
						<input type="text" name="ai_model_chat" value="<?php echo esc_attr( AIA_Settings::get( 'ai_model_chat' ) ); ?>" class="regular-text"> chat (cheap, fast)<br>
						<input type="text" name="ai_model_vision" value="<?php echo esc_attr( AIA_Settings::get( 'ai_model_vision' ) ); ?>" class="regular-text"> staff photo analysis<br>
						<input type="text" name="ai_model_embed" value="<?php echo esc_attr( AIA_Settings::get( 'ai_model_embed' ) ); ?>" class="regular-text"> photo matching (embeddings)
						<p class="description">Google's "latest" aliases follow new models automatically. "Test connection" lists the models your key can use.</p></td></tr>
					<tr><th>Daily limits</th><td>
						<input type="number" name="ai_limit_chat" value="<?php echo (int) AIA_Settings::get( 'ai_limit_chat' ); ?>" class="small-text" min="0"> chat answers ·
						<input type="number" name="ai_limit_vision" value="<?php echo (int) AIA_Settings::get( 'ai_limit_vision' ); ?>" class="small-text" min="0"> staff photo analyses ·
						<input type="number" name="ai_limit_embed" value="<?php echo (int) AIA_Settings::get( 'ai_limit_embed' ); ?>" class="small-text" min="0"> photo matches
						<p class="description">Keep these under the free-tier limits shown in AI Studio → Rate limits. Reset at midnight Pacific (11:00 Bahrain).</p>
						<input type="number" name="ai_reserved_pct" value="<?php echo (int) AIA_Settings::get( 'ai_reserved_pct' ); ?>" class="small-text" min="0" max="90"> % kept for customers who verified a machine ·
						<input type="number" name="ai_visitor_day" value="<?php echo (int) AIA_Settings::get( 'ai_visitor_day' ); ?>" class="small-text" min="0"> AI answers per visitor per day</td></tr>
					<tr><th>Extra rules</th><td><textarea name="ai_rules" rows="3" class="large-text" placeholder="e.g. Always mention free delivery over 30 BD."><?php echo esc_textarea( (string) AIA_Settings::get( 'ai_rules' ) ); ?></textarea></td></tr>
					<tr><th>Photo matching</th><td><input type="number" name="case_match" value="<?php echo (int) AIA_Settings::get( 'case_match' ); ?>" class="small-text" min="40" max="99"> % similarity to consider a solved case ·
						keep customer photos <input type="number" name="photo_days" value="<?php echo (int) AIA_Settings::get( 'photo_days' ); ?>" class="small-text" min="1"> days (unless used in a case with consent)</td></tr>
				</table>
				<p><button class="button button-primary" name="do" value="save">Save AI settings</button></p>
			</form>
			<table class="widefat striped" style="max-width:720px">
				<tr><td>Today (Google day <?php echo esc_html( $ai['quota']['day'] ); ?>)</td><td>
					<?php foreach ( $ai['quota']['purposes'] as $p => $q ) : ?>
						<?php echo esc_html( $p . ': ' . $q['used'] . ' / ' . $q['limit'] . ( $q['paused_until'] ? ' (paused until ' . $q['paused_until'] . ')' : '' ) ); ?><br>
					<?php endforeach; ?>
					<?php if ( $ai['quota']['last_error'] ) echo '<span class="description">Last error: ' . esc_html( $ai['quota']['last_error'] ) . '</span>'; ?></td></tr>
				<tr><td>Knowledge index</td><td>
					<?php foreach ( $kn['counts'] as $type => $c ) echo esc_html( $type . ': ' . $c['items'] . ' (' . $c['chunks'] . ' parts)' ) . '<br>'; ?>
					<?php echo $kn['rebuilding'] ? 'Rebuilding… (' . (int) $kn['indexed'] . ' done)' : ( $kn['last_build'] ? 'Last full build ' . esc_html( $kn['last_build'] ) : 'Not built yet' ); ?>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin-top:6px"><input type="hidden" name="action" value="aia_ai"><?php wp_nonce_field( 'aia_ai' ); ?><button class="button" name="do" value="rebuild">Rebuild index</button></form>
					<span class="description">Products, pages and posts update by themselves when saved. Knowledge notes: AI Support → Knowledge.</span></td></tr>
			</table>

			<?php $u = AIA_Updater::status(); ?>
			<h2 id="updates">Updates</h2>
			<p class="description">New versions come from GitHub releases of <code><?php echo esc_html( $u['repo'] ); ?></code> and appear under Plugins like any other update. The iBird app can also run “Update now”.</p>
			<table class="widefat striped" style="max-width:720px">
				<tr><td>Installed</td><td>v<?php echo esc_html( $u['installed'] ); ?></td></tr>
				<tr><td>Latest release</td><td><?php
					if ( $u['latest'] === '' ) echo 'none found (no release yet, or GitHub not reachable)';
					elseif ( $u['update_ready'] ) echo 'v' . esc_html( $u['latest'] ) . ' <strong>· update available</strong>';
					elseif ( version_compare( $u['latest'], AIA_VERSION, '<' ) ) echo 'v' . esc_html( $u['latest'] ) . ' · older than this site (v' . esc_html( AIA_VERSION ) . '): publish this version to GitHub so future versions can update';
					else echo 'v' . esc_html( $u['latest'] ) . ' · up to date';
					?></td></tr>
			</table>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin-top:10px">
				<input type="hidden" name="action" value="aia_updates">
				<?php wp_nonce_field( 'aia_updates' ); ?>
				<button class="button" name="do" value="check">Check now</button>
				<?php if ( $u['update_ready'] ) : ?> <button class="button button-primary" name="do" value="update">Update to v<?php echo esc_html( $u['latest'] ); ?></button><?php endif; ?>
				<details style="margin-top:10px"><summary>GitHub repository and token</summary>
					<p><input type="text" name="github_repo" value="<?php echo esc_attr( (string) get_option( 'aiagent_github_repo', '' ) ); ?>" class="regular-text" placeholder="<?php echo esc_attr( AIA_Updater::GITHUB_REPO ); ?>"></p>
					<p><input type="password" name="github_token" value="" class="regular-text" placeholder="<?php echo $u['token_set'] ? 'Token saved (leave empty to keep)' : 'Token (only for a private repository)'; ?>" autocomplete="new-password">
						<label><input type="checkbox" name="clear_token" value="1"> Remove saved token</label></p>
					<button class="button" name="do" value="save">Save</button>
				</details>
				<p><button class="button" name="do" value="publish" onclick="return confirm('Publish v<?php echo esc_js( AIA_VERSION ); ?> to GitHub? Every site using this plugin (and sites still on 1.x) will install it.')">Publish v<?php echo esc_html( AIA_VERSION ); ?> to GitHub</button>
					<span class="description">Builds ai-support-agent.zip from this site's plugin files, like iStock Suite and iRing. Needs a token with write access. Raise the version first for each new release.</span></p>
				<p><label><input type="checkbox" name="auto_update" value="1" <?php checked( AIA_Settings::get( 'auto_update' ) ); ?> onchange="this.form.querySelector('[name=do][value=save]').click()"> Install new versions automatically</label></p>
			</form>
		</div>
		<?php
	}

	public static function ai_action(): void {
		if ( ! current_user_can( 'manage_options' ) ) wp_die( 'Access denied.' );
		check_admin_referer( 'aia_ai' );
		$p    = wp_unslash( $_POST );
		$do   = sanitize_key( $p['do'] ?? '' );
		$back = admin_url( 'admin.php?page=aia-settings' );
		$msg  = 'saved';
		if ( $do === 'save' || $do === 'test' ) {
			if ( ! empty( $p['clear_key'] ) ) delete_option( 'aia_gemini_key' );
			elseif ( trim( (string) ( $p['gemini_key'] ?? '' ) ) !== '' ) { update_option( 'aia_gemini_key', trim( sanitize_text_field( $p['gemini_key'] ) ), false ); delete_option( 'aia_no_thinking_cfg' ); }
		}
		if ( $do === 'save' ) {
			$req = new WP_REST_Request( 'POST' );
			foreach ( [ 'ai_rules', 'ai_limit_chat', 'ai_limit_vision', 'ai_limit_embed', 'ai_visitor_day', 'ai_reserved_pct', 'ai_model_chat', 'ai_model_vision', 'ai_model_embed', 'case_match', 'photo_days' ] as $k ) {
				if ( isset( $p[ $k ] ) ) $req->set_param( $k, $p[ $k ] );
			}
			$req->set_param( 'ai_enabled', ! empty( $p['ai_enabled'] ) );
			AIA_Rest_Train::save_settings( $req );
		} elseif ( $do === 'test' ) {
			$t   = AIA_Gemini::test();
			$msg = $t['message'] . ( ! empty( $t['chat_models'] ) ? ' Models for chat: ' . implode( ', ', array_slice( $t['chat_models'], 0, 12 ) ) . '. Embedding: ' . implode( ', ', $t['embed_models'] ) . '.' : '' );
		} elseif ( $do === 'rebuild' ) {
			AIA_Knowledge::start_rebuild();
			$msg = 'Rebuilding the knowledge index in the background.';
		}
		wp_safe_redirect( add_query_arg( 'aia_msg', rawurlencode( $msg ), $back ) . '#ai' );
		exit;
	}

	public static function updates_action(): void {
		if ( ! current_user_can( 'manage_options' ) ) wp_die( 'Access denied.' );
		check_admin_referer( 'aia_updates' );
		$do   = sanitize_key( $_POST['do'] ?? '' );
		$back = admin_url( 'admin.php?page=aia-settings' );
		$msg  = '';
		if ( $do === 'save' ) {
			AIA_Settings::update( [ 'auto_update' => empty( $_POST['auto_update'] ) ? 0 : 1 ] );
			update_option( 'aiagent_github_repo', sanitize_text_field( wp_unslash( $_POST['github_repo'] ?? '' ) ), false );
			$tok = trim( sanitize_text_field( wp_unslash( $_POST['github_token'] ?? '' ) ) );
			if ( ! empty( $_POST['clear_token'] ) ) delete_option( 'aiagent_github_token' );
			elseif ( $tok !== '' ) update_option( 'aiagent_github_token', $tok, false );
			delete_transient( AIA_Updater::CACHE );
			delete_transient( 'aia_github_private' );
			$msg = 'saved';
		} elseif ( $do === 'check' ) {
			$s   = AIA_Updater::status( true );
			$msg = $s['checked'] ? ( $s['update_ready'] ? 'Version ' . $s['latest'] . ' is available.' : 'You have the latest version.' ) : 'Could not find a release on GitHub.';
		} elseif ( $do === 'update' ) {
			$r   = AIA_Updater::update_now();
			$msg = $r['message'];
		} elseif ( $do === 'publish' ) {
			$r   = AIA_Updater::publish_release();
			$msg = $r['message'];
		}
		wp_safe_redirect( add_query_arg( 'aia_msg', rawurlencode( $msg ), $back ) . '#updates' );
		exit;
	}

	public static function save_settings(): void {
		if ( ! current_user_can( 'manage_options' ) ) wp_die( 'Access denied.' );
		check_admin_referer( 'aia_save_settings' );
		$p    = wp_unslash( $_POST );
		$back = admin_url( 'admin.php?page=aia-settings' );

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
