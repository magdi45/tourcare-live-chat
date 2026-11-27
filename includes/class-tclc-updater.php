<?php
/**
 * One-click updates from GitHub, like a plugin from the WordPress directory:
 * Plugins / Dashboard → Updates show «Update available» and «Update now»
 * installs it. Same design as the Management Center portal's MC_Updater.
 *
 * The repository (TCLC_Updater::REPO) is PUBLIC on purpose (owner,
 * 2026-11-27): this plugin holds no keys and no customer data, so the site
 * needs no GitHub token — and an expired token cannot silently stop updates,
 * which is what happened to the portal. Should it ever turn private, put a
 * fine-grained token (Contents: read-only) in wp-config.php, never here:
 *
 *     define( 'TCLC_GITHUB_TOKEN', 'github_pat_...' );
 *
 * RELEASING (wordpress/release-live-chat.ps1 in Pharmacy Pro does all of it):
 * bump the version in the plugin header and TCLC_VERSION, publish the plugin
 * folder to the repo, tag vX.Y.Z, and create the GitHub release with a zip
 * asset whose single top folder is «tourcare-live-chat/». The tag is the
 * version; a release tagged at or below the installed one is ignored, so a
 * mis-tag can never downgrade the site.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class TCLC_Updater {

	const REPO      = 'magdi45/tourcare-live-chat';
	const CACHE_KEY = 'tclc_github_release';
	/** WordPress asks twice a day; GitHub allows 60 unauthenticated calls an hour per IP. */
	const CACHE_TTL = 6 * HOUR_IN_SECONDS;
	const ERROR_KEY = 'tclc_github_lookup_error';

	public static function init() {
		add_filter( 'pre_set_site_transient_update_plugins', array( __CLASS__, 'inject_update' ) );
		add_filter( 'plugins_api', array( __CLASS__, 'plugin_details' ), 20, 3 );
		add_filter( 'upgrader_source_selection', array( __CLASS__, 'fix_source_folder' ), 10, 4 );
		add_filter( 'http_request_args', array( __CLASS__, 'authorise_github_download' ), 10, 2 );
		add_action( 'upgrader_process_complete', array( __CLASS__, 'flush' ), 10, 0 );
		// «Check again» on Dashboard → Updates must really check.
		add_action( 'load-update-core.php', array( __CLASS__, 'flush' ) );
		add_action( 'admin_notices', array( __CLASS__, 'lookup_notice' ) );
	}

	public static function flush() {
		delete_transient( self::CACHE_KEY );
	}

	/** A failed lookup looks exactly like «no update», so say it failed. */
	public static function lookup_notice() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || ! in_array( $screen->id, array( 'update-core', 'plugins' ), true ) || ! current_user_can( 'update_plugins' ) ) {
			return;
		}
		$why = (string) get_option( self::ERROR_KEY, '' );
		if ( '' !== $why ) {
			echo '<div class="notice notice-warning"><p><strong>TourCare Live Chat cannot check for updates:</strong> ' . esc_html( $why ) . '</p></div>';
		}
	}

	private static function token() {
		return ( defined( 'TCLC_GITHUB_TOKEN' ) && TCLC_GITHUB_TOKEN ) ? (string) TCLC_GITHUB_TOKEN : '';
	}

	private static function headers() {
		$h = array(
			'Accept'     => 'application/vnd.github+json',
			'User-Agent' => 'TourCareLiveChat/' . TCLC_VERSION,
		);
		if ( self::token() ) {
			$h['Authorization'] = 'Bearer ' . self::token();
		}
		return $h;
	}

	private static function lookup_failed( $why ) {
		update_option( self::ERROR_KEY, $why, false );
		// Short: a site without internet must not wait on GitHub on every admin page.
		set_transient( self::CACHE_KEY, 'none', 15 * MINUTE_IN_SECONDS );
		return null;
	}

	/** The newest published release, or null. */
	private static function latest_release() {
		$cached = get_transient( self::CACHE_KEY );
		if ( false !== $cached ) {
			return is_array( $cached ) ? $cached : null;
		}
		$resp = wp_remote_get( 'https://api.github.com/repos/' . self::REPO . '/releases/latest',
			array( 'timeout' => 10, 'headers' => self::headers() ) );
		if ( is_wp_error( $resp ) ) {
			return self::lookup_failed( 'Could not reach GitHub: ' . $resp->get_error_message() );
		}
		$code = (int) wp_remote_retrieve_response_code( $resp );
		if ( 404 === $code ) {
			return self::lookup_failed( 'No release found for ' . self::REPO . ' (404). Is the repository public and released?' );
		}
		if ( 200 !== $code ) {
			return self::lookup_failed( 'GitHub answered ' . $code . ( 403 === $code || 429 === $code ? ' (rate limit — tries again later).' : '.' ) );
		}
		$body = json_decode( wp_remote_retrieve_body( $resp ), true );
		if ( empty( $body['tag_name'] ) ) {
			return self::lookup_failed( 'GitHub answered without a release tag.' );
		}
		delete_option( self::ERROR_KEY );

		// The built zip attached to the release (folder name and all); the
		// source zipball only as a fallback — fix_source_folder() handles it.
		$package = '';
		foreach ( (array) ( $body['assets'] ?? array() ) as $asset ) {
			if ( ! empty( $asset['name'] ) && '.zip' === substr( $asset['name'], -4 ) ) {
				$package = self::token() ? $asset['url'] : ( $asset['browser_download_url'] ?? $asset['url'] );
				break;
			}
		}
		if ( ! $package && ! empty( $body['zipball_url'] ) ) {
			$package = $body['zipball_url'];
		}
		$out = array(
			'version'   => ltrim( (string) $body['tag_name'], 'vV' ),
			'package'   => $package,
			'html_url'  => (string) ( $body['html_url'] ?? '' ),
			'body'      => (string) ( $body['body'] ?? '' ),
			'published' => substr( (string) ( $body['published_at'] ?? '' ), 0, 10 ),
		);
		set_transient( self::CACHE_KEY, $out, self::CACHE_TTL );
		return $out;
	}

	public static function inject_update( $transient ) {
		if ( empty( $transient ) || ! is_object( $transient ) ) {
			return $transient;
		}
		$rel = self::latest_release();
		if ( ! $rel || ! $rel['package'] || version_compare( $rel['version'], TCLC_VERSION, '<=' ) ) {
			return $transient;   // only ever forward
		}
		$transient->response[ TCLC_PLUGIN_BASENAME ] = (object) array(
			'id'           => self::REPO,
			'slug'         => dirname( TCLC_PLUGIN_BASENAME ),
			'plugin'       => TCLC_PLUGIN_BASENAME,
			'new_version'  => $rel['version'],
			'url'          => $rel['html_url'],
			'package'      => $rel['package'],
			'tested'       => get_bloginfo( 'version' ),
			'requires_php' => '7.4',
			'icons'        => array(),
			'banners'      => array(),
		);
		return $transient;
	}

	/** «View details» on the Plugins screen. */
	public static function plugin_details( $result, $action, $args ) {
		if ( 'plugin_information' !== $action || empty( $args->slug ) || dirname( TCLC_PLUGIN_BASENAME ) !== $args->slug ) {
			return $result;
		}
		$rel = self::latest_release();
		if ( ! $rel ) {
			return $result;
		}
		return (object) array(
			'name'          => 'TourCare Live Chat',
			'slug'          => dirname( TCLC_PLUGIN_BASENAME ),
			'version'       => $rel['version'],
			'author'        => 'TourCare Apteka',
			'homepage'      => $rel['html_url'],
			'download_link' => $rel['package'],
			'last_updated'  => $rel['published'],
			'requires_php'  => '7.4',
			'sections'      => array(
				'description' => 'The pharmacy\'s live chat bubble (Layla + pharmacists), served by Pharmacy Pro.',
				'changelog'   => $rel['body'] ? wpautop( esc_html( $rel['body'] ) ) : 'See the release notes on GitHub.',
			),
		);
	}

	/** Only when a token is set (private repo): the API asset URL needs it and octet-stream. */
	public static function authorise_github_download( $args, $url ) {
		if ( ! self::token() || false === strpos( $url, 'api.github.com/repos/' . self::REPO ) ) {
			return $args;
		}
		$args['headers'] = is_array( $args['headers'] ?? null ) ? $args['headers'] : array();
		$args['headers']['Authorization'] = 'Bearer ' . self::token();
		if ( false !== strpos( $url, '/releases/assets/' ) ) {
			$args['headers']['Accept'] = 'application/octet-stream';
		}
		return $args;
	}

	/**
	 * A GitHub source zip unpacks to «tourcare-live-chat-1.1.0/»; WordPress
	 * would install that as a SECOND plugin and leave this one running. Rename
	 * it to the folder this plugin lives in, or stop the update.
	 */
	public static function fix_source_folder( $source, $remote_source, $upgrader, $args = array() ) {
		global $wp_filesystem;
		if ( ! isset( $args['plugin'] ) || TCLC_PLUGIN_BASENAME !== $args['plugin'] ) {
			return $source;
		}
		$desired = trailingslashit( $remote_source ) . dirname( TCLC_PLUGIN_BASENAME );
		if ( trailingslashit( $source ) === trailingslashit( $desired ) ) {
			return $source;
		}
		if ( $wp_filesystem && $wp_filesystem->move( $source, $desired, true ) ) {
			return trailingslashit( $desired );
		}
		return new WP_Error( 'tclc_rename_failed',
			'Could not rename the downloaded folder to «' . dirname( TCLC_PLUGIN_BASENAME ) . '». Update stopped; the running plugin is untouched.' );
	}
}
