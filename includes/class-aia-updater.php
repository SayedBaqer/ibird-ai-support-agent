<?php
defined( 'ABSPATH' ) || exit;

/**
 * Auto-updates from GitHub releases, the same mechanism as iStock Suite and iRing
 * Online: a release tagged vX.Y.Z with a ZIP asset appears as a normal WordPress
 * plugin update, and "Update now" (wp-admin or the iBird app) installs it at once.
 *
 * Releases are built by .github/workflows/release.yml when a v* tag is pushed. The ZIP is
 * ai-support-agent.zip with the folder ai-support-agent/, exactly like 1.x releases.
 * The repository is public, so no token is needed; a token (Settings) only raises
 * GitHub's rate limit, or is required if the repository is ever made private.
 */
class AIA_Updater {

	const GITHUB_REPO = 'SayedBaqer/ibird-ai-support-agent';
	const CACHE       = 'aia_github_release';
	const SLUG        = 'ai-support-agent';   // installed folder (same as 1.x, so 1.x sites update in place)
	const ASSET       = 'ai-support-agent.zip';

	public function init(): void {
		add_filter( 'pre_set_site_transient_update_plugins', [ $this, 'check_for_update' ] );
		add_filter( 'plugins_api',                           [ $this, 'plugin_info' ], 20, 3 );
		add_filter( 'upgrader_source_selection',             [ $this, 'fix_folder_name' ], 10, 4 );
		add_filter( 'upgrader_pre_download',                 [ $this, 'auth_download' ], 10, 3 );
		add_filter( 'auto_update_plugin',                    [ $this, 'auto_update' ], 10, 2 );
	}

	/** Background updates like 1.x had, unless switched off in Settings → Updates. */
	public function auto_update( $update, $item ) {
		if ( isset( $item->plugin ) && $item->plugin === $this->basename() ) return (bool) AIA_Settings::get( 'auto_update' );
		return $update;
	}

	public static function repo(): string {
		$r = trim( (string) get_option( 'aiagent_github_repo', '' ) );
		return preg_match( '#^[\w.-]+/[\w.-]+$#', $r ) ? $r : self::GITHUB_REPO;
	}

	private static function token(): string {
		return (string) get_option( 'aiagent_github_token', '' );
	}

	private function basename(): string {
		return plugin_basename( AIA_FILE );
	}

	private function slug(): string {
		return dirname( $this->basename() );
	}

	private static function headers( bool $auth = true ): array {
		$h = [ 'Accept' => 'application/vnd.github.v3+json', 'User-Agent' => 'WordPress/' . get_bloginfo( 'version' ) . '; ' . get_bloginfo( 'url' ) ];
		if ( $auth && self::token() !== '' ) $h['Authorization'] = 'Bearer ' . self::token();
		return $h;
	}

	// ── WordPress update hooks ──────────────────────────────────────────────

	public function check_for_update( $transient ) {
		if ( empty( $transient->checked ) ) return $transient;
		$release = self::latest_release();
		if ( ! $release ) return $transient;

		$latest = ltrim( (string) ( $release['tag_name'] ?? '' ), 'vV' );
		if ( version_compare( $latest, AIA_VERSION, '>' ) ) {
			$zip = $this->zip_url( $release );
			if ( $zip ) {
				$transient->response[ $this->basename() ] = (object) [
					'slug'         => $this->slug(),
					'plugin'       => $this->basename(),
					'new_version'  => $latest,
					'url'          => 'https://github.com/' . self::repo(),
					'package'      => $zip,
					'icons'        => [],
					'banners'      => [],
					'tested'       => '6.8',
					'requires'     => '6.0',
					'requires_php' => '7.4',
				];
			}
		}
		return $transient;
	}

	public function plugin_info( $result, $action, $args ) {
		if ( $action !== 'plugin_information' || ( $args->slug ?? '' ) !== $this->slug() ) return $result;
		$release = self::latest_release();
		if ( ! $release ) return $result;
		return (object) [
			'name'          => 'iBird AI Support Agent',
			'slug'          => $this->slug(),
			'version'       => ltrim( (string) ( $release['tag_name'] ?? '' ), 'vV' ),
			'author'        => 'Sayed Baqer',
			'homepage'      => 'https://github.com/' . self::repo(),
			'download_link' => $this->zip_url( $release ),
			'sections'      => [
				'description' => 'Website support chat for iBird with saved answers, Gemini answers, photo troubleshooting and live hand-off to the iBird app.',
				'changelog'   => nl2br( esc_html( (string) ( $release['body'] ?? 'See GitHub releases.' ) ) ),
			],
			'tested'        => '6.8',
			'requires'      => '6.0',
			'requires_php'  => '7.4',
		];
	}

	/** GitHub source ZIPs extract as "repo-tag/"; rename to the installed folder. */
	public function fix_folder_name( $source, $remote_source, $upgrader, $hook_extra ) {
		$ours = ( $hook_extra['plugin'] ?? '' ) === $this->basename()
			|| ( ( $hook_extra['type'] ?? '' ) === 'plugin' && strpos( basename( (string) $source ), self::SLUG ) === 0 );
		if ( ! $ours ) return $source;
		global $wp_filesystem;
		$corrected = trailingslashit( $remote_source ) . $this->slug() . '/';
		if ( untrailingslashit( $source ) !== untrailingslashit( $corrected ) && $wp_filesystem ) {
			$wp_filesystem->move( $source, $corrected );
			return $corrected;
		}
		return $source;
	}

	/** Private repository only: resolve the signed asset URL with the token. */
	public function auth_download( $reply, $package, $upgrader ) {
		if ( self::token() === '' || ! is_string( $package ) || strpos( $package, 'api.github.com/repos/' . self::repo() . '/releases/assets/' ) === false ) {
			return $reply;
		}
		$resp = wp_remote_get( $package, [
			'timeout' => 30, 'redirection' => 0,
			'headers' => [ 'Authorization' => 'Bearer ' . self::token(), 'Accept' => 'application/octet-stream', 'User-Agent' => 'WordPress/' . get_bloginfo( 'url' ) ],
		] );
		if ( is_wp_error( $resp ) ) return $resp;
		$loc = wp_remote_retrieve_header( $resp, 'location' );
		if ( ! $loc ) return new WP_Error( 'aiagent_update', 'Could not resolve the GitHub release file (HTTP ' . wp_remote_retrieve_response_code( $resp ) . '). Nothing was changed.' );
		if ( ! function_exists( 'download_url' ) ) require_once ABSPATH . 'wp-admin/includes/file.php';
		return download_url( $loc );
	}

	// ── GitHub ──────────────────────────────────────────────────────────────

	public static function latest_release( bool $fresh = false ): ?array {
		if ( ! $fresh ) {
			$c = get_transient( self::CACHE );
			if ( $c !== false ) return $c ?: null;
		}
		$rel = self::fetch_latest_release();
		set_transient( self::CACHE, $rel ?: [], $rel ? 6 * HOUR_IN_SECONDS : HOUR_IN_SECONDS );
		return $rel;
	}

	/** Highest non-draft, non-prerelease vX.Y.Z release. */
	private static function fetch_latest_release(): ?array {
		$resp = wp_remote_get( 'https://api.github.com/repos/' . self::repo() . '/releases?per_page=30', [ 'timeout' => 12, 'headers' => self::headers() ] );
		if ( is_wp_error( $resp ) || wp_remote_retrieve_response_code( $resp ) !== 200 ) return null;
		$list = json_decode( wp_remote_retrieve_body( $resp ), true );
		if ( ! is_array( $list ) ) return null;
		$best = null; $best_ver = '0';
		foreach ( $list as $rel ) {
			if ( ! empty( $rel['draft'] ) || ! empty( $rel['prerelease'] ) || empty( $rel['tag_name'] ) ) continue;
			$ver = ltrim( (string) $rel['tag_name'], 'vV' );
			if ( preg_match( '/^\d+(\.\d+)*$/', $ver ) && version_compare( $ver, $best_ver, '>' ) ) { $best_ver = $ver; $best = $rel; }
		}
		return $best;
	}

	/** The release's ZIP asset (public: direct download; private: API asset URL), else the source ZIP. */
	private function zip_url( array $release ): string {
		$private = self::token() !== '' && self::is_private();
		$assets = (array) ( $release['assets'] ?? [] );
		usort( $assets, function ( $a, $b ) { return ( ( $b['name'] ?? '' ) === self::ASSET ) <=> ( ( $a['name'] ?? '' ) === self::ASSET ); } );
		foreach ( $assets as $a ) {
			if ( substr( (string) ( $a['name'] ?? '' ), -4 ) === '.zip' ) {
				return (string) ( $private ? ( $a['url'] ?? '' ) : ( $a['browser_download_url'] ?? '' ) );
			}
		}
		return $private ? '' : (string) ( $release['zipball_url'] ?? '' );
	}

	private static function is_private(): bool {
		$c = get_transient( 'aia_github_private' );
		if ( $c !== false ) return (bool) $c;
		$resp = wp_remote_get( 'https://api.github.com/repos/' . self::repo(), [ 'timeout' => 10, 'headers' => self::headers() ] );
		$private = ! is_wp_error( $resp ) && wp_remote_retrieve_response_code( $resp ) === 200
			&& ! empty( json_decode( wp_remote_retrieve_body( $resp ), true )['private'] );
		set_transient( 'aia_github_private', $private ? 1 : 0, 6 * HOUR_IN_SECONDS );
		return $private;
	}

	// ── Status + update now (wp-admin Settings and the iBird app) ───────────

	public static function status( bool $fresh = false ): array {
		$rel    = self::latest_release( $fresh );
		$latest = $rel ? ltrim( (string) $rel['tag_name'], 'vV' ) : '';
		return [
			'installed'    => AIA_VERSION,
			'latest'       => $latest,
			'update_ready' => $latest !== '' && version_compare( $latest, AIA_VERSION, '>' ),
			'repo'         => self::repo(),
			'token_set'    => self::token() !== '',
			'released_at'  => $rel['published_at'] ?? null,
			'notes'        => $rel ? AIA_Util::cut( (string) ( $rel['body'] ?? '' ), 600 ) : '',
			'checked'      => $rel !== null,
			'auto_update'  => (bool) AIA_Settings::get( 'auto_update' ),
		];
	}

	public static function can_update(): bool {
		return current_user_can( 'update_plugins' ) || current_user_can( 'manage_options' );
	}

	/** Downloads and installs the newest release now. */
	public static function update_now(): array {
		if ( ! self::can_update() ) return [ 'success' => false, 'message' => 'This account cannot update plugins.' ];
		if ( function_exists( 'set_time_limit' ) ) { @set_time_limit( 120 ); } // phpcs:ignore
		wp_raise_memory_limit( 'admin' );
		try {
			return self::run_update();
		} catch ( \Throwable $e ) {
			return [ 'success' => false, 'message' => 'Update failed: ' . $e->getMessage() ];
		}
	}

	private static function run_update(): array {
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/misc.php';
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';

		$u   = new self();
		$rel = self::latest_release( true );
		if ( ! $rel ) return [ 'success' => false, 'message' => 'Could not reach GitHub, or there is no release yet.' ];
		$latest = ltrim( (string) $rel['tag_name'], 'vV' );
		if ( version_compare( $latest, AIA_VERSION, '<=' ) ) {
			return [ 'success' => true, 'updated' => false, 'installed' => AIA_VERSION, 'latest' => $latest, 'message' => 'Already on the latest version (v' . AIA_VERSION . ').' ];
		}
		$zip = $u->zip_url( $rel );
		if ( ! $zip ) return [ 'success' => false, 'message' => 'The latest release has no downloadable ZIP.' ];

		add_filter( 'upgrader_pre_download', [ $u, 'auth_download' ], 10, 3 );
		add_filter( 'upgrader_source_selection', [ $u, 'fix_folder_name' ], 10, 4 );

		ob_start();
		$fs_ok = WP_Filesystem();
		ob_end_clean();
		global $wp_filesystem;
		if ( ! $fs_ok || ! $wp_filesystem ) {
			return [ 'success' => false, 'message' => 'Could not write plugin files (this host may need FTP details). Update from wp-admin → Plugins instead.' ];
		}

		$skin   = new Automatic_Upgrader_Skin();
		$result = ( new Plugin_Upgrader( $skin ) )->install( $zip, [ 'overwrite_package' => true ] );
		if ( is_wp_error( $result ) ) return [ 'success' => false, 'message' => $result->get_error_message() ];
		if ( ! $result ) {
			$errs = $skin->get_errors();
			return [ 'success' => false, 'message' => is_wp_error( $errs ) && $errs->get_error_message() ? $errs->get_error_message() : 'Update failed.' ];
		}

		delete_transient( self::CACHE );
		delete_site_transient( 'update_plugins' );
		if ( function_exists( 'opcache_reset' ) ) { @opcache_reset(); } // phpcs:ignore
		if ( ! is_plugin_active( $u->basename() ) ) activate_plugin( $u->basename() );

		$file = WP_PLUGIN_DIR . '/' . $u->basename();
		if ( file_exists( $file ) ) {
			$disk = (string) ( get_plugin_data( $file, false, false )['Version'] ?? '' );
			if ( $disk !== '' && version_compare( $disk, $latest, '<' ) ) {
				return [ 'success' => false, 'message' => "Install reported success but the files are still v{$disk}. The host's PHP cache or file permissions may be blocking it." ];
			}
		}
		return [ 'success' => true, 'updated' => true, 'installed' => $latest, 'latest' => $latest, 'message' => 'Updated to v' . $latest . '.' ];
	}

	// ── Publish a release from wp-admin (same as iStock Suite / iRing) ──────

	/**
	 * Creates GitHub release vX.Y.Z (the installed version) and attaches ai-support-agent.zip,
	 * built from the plugin files on this site. Needs a token with write access to the repo.
	 */
	public static function publish_release(): array {
		if ( ! current_user_can( 'manage_options' ) ) return [ 'success' => false, 'message' => 'Only an administrator can publish releases.' ];
		$tok = self::token();
		if ( $tok === '' ) return [ 'success' => false, 'message' => 'Save a GitHub token (with write access to the repository) first.' ];
		$tag = 'v' . AIA_VERSION;
		$api = 'https://api.github.com/repos/' . self::repo();
		$h   = [ 'Authorization' => 'Bearer ' . $tok, 'Accept' => 'application/vnd.github.v3+json', 'Content-Type' => 'application/json', 'User-Agent' => 'AI-Support-Agent/' . AIA_VERSION ];

		$zip = self::build_zip();
		if ( $zip === '' ) return [ 'success' => false, 'message' => 'Could not build the plugin ZIP (ZipArchive missing or no write access).' ];

		$resp = wp_remote_post( $api . '/releases', [ 'headers' => $h, 'timeout' => 20, 'body' => wp_json_encode( [
			'tag_name' => $tag, 'name' => 'AI Support Agent ' . $tag, 'target_commitish' => 'main',
			'body' => 'Release ' . $tag . ' — published from wp-admin. See the commit history for changes.', 'draft' => false, 'prerelease' => false,
		] ) ] );
		if ( is_wp_error( $resp ) ) return [ 'success' => false, 'message' => 'GitHub: ' . $resp->get_error_message() ];
		$code = (int) wp_remote_retrieve_response_code( $resp );
		$body = json_decode( wp_remote_retrieve_body( $resp ), true );
		if ( $code === 422 ) return [ 'success' => false, 'message' => 'Release ' . $tag . ' already exists. Raise the version in ai-support-agent.php first.' ];
		if ( $code !== 201 ) return [ 'success' => false, 'message' => 'Could not create the release: ' . ( $body['message'] ?? 'HTTP ' . $code ) ];

		$upload = str_replace( '{?name,label}', '', (string) ( $body['upload_url'] ?? '' ) );
		$url    = (string) ( $body['html_url'] ?? '' );
		$up = wp_remote_post( $upload . '?name=' . self::ASSET, [ 'headers' => array_merge( $h, [ 'Content-Type' => 'application/zip' ] ), 'timeout' => 60, 'body' => $zip ] );
		if ( is_wp_error( $up ) || (int) wp_remote_retrieve_response_code( $up ) !== 201 ) {
			return [ 'success' => false, 'message' => 'Release created but the ZIP upload failed. Attach ai-support-agent.zip on GitHub by hand: ' . $url ];
		}
		delete_transient( self::CACHE );
		return [ 'success' => true, 'message' => 'Published ' . $tag . ' with ai-support-agent.zip. Sites will see the update shortly.', 'url' => $url ];
	}

	/** The installed plugin as ai-support-agent.zip (folder ai-support-agent/), without .git, .github and docs. */
	private static function build_zip(): string {
		if ( ! class_exists( 'ZipArchive' ) ) return '';
		if ( ! function_exists( 'wp_tempnam' ) ) require_once ABSPATH . 'wp-admin/includes/file.php';
		$tmp = wp_tempnam( 'aia-release' ) . '.zip';
		$zip = new ZipArchive();
		if ( $zip->open( $tmp, ZipArchive::CREATE | ZipArchive::OVERWRITE ) !== true ) return '';
		$base = rtrim( AIA_DIR, '/\\' );
		$it   = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $base, RecursiveDirectoryIterator::SKIP_DOTS | RecursiveDirectoryIterator::FOLLOW_SYMLINKS ) );
		foreach ( $it as $f ) {
			if ( ! $f->isFile() ) continue;
			$rel = str_replace( '\\', '/', substr( $f->getPathname(), strlen( $base ) + 1 ) );
			if ( preg_match( '#^(\.git|\.github|docs|node_modules)(/|$)#', $rel ) || $rel === '.gitignore' ) continue;
			$zip->addFile( $f->getPathname(), self::SLUG . '/' . $rel );
		}
		$zip->close();
		$data = (string) file_get_contents( $tmp ); // phpcs:ignore
		@unlink( $tmp ); // phpcs:ignore
		return $data;
	}
}
