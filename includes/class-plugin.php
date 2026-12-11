<?php
/**
 * The plugin: settings, the hook that serves the archive, and the parts
 * put together.
 *
 * Settings, each overridden by a constant in wp-config.php:
 *
 *   OPENSHEAF_DATA_DIR     the data folder (holding archive/), outside the
 *                          web root; no default: nothing is served until
 *                          the administrator chooses one
 *   OPENSHEAF_PATH         the path of the archive's URL below the site's
 *                          address (default: archive)
 *   OPENSHEAF_MANAGER      the Manager's origins, separated by spaces
 *                          (default: https://manager.opensheaf.org)
 */

defined( 'ABSPATH' ) || exit;

class Opensheaf_Plugin {

	const CAP  = 'opensheaf_manage';
	const ROLE = 'opensheaf_manager';

	const DEFAULT_MANAGER = 'https://manager.opensheaf.org';

	/** @var Opensheaf_Plugin */
	private static $instance;

	/** @var Opensheaf_Store|null */
	private $store = null;

	/** @var string The plugin's file, as WordPress names it (opensheaf/opensheaf.php). */
	public static $basename = '';

	public static function boot( $file ) {
		self::$instance = new self();
		self::$basename = plugin_basename( $file );
		register_activation_hook( $file, array( __CLASS__, 'activate' ) );
		register_deactivation_hook( $file, array( __CLASS__, 'deactivate' ) );
		if ( is_multisite() ) {
			// Not on a network until groups and institutions come
			// (opensheaf.github.io#83): users, and so their passwords, are
			// shared by its sites, where the plugin cannot confine them.
			return self::$instance;
		}
		add_filter( 'do_parse_request', array( self::$instance, 'serve' ), 0, 3 );
		new Opensheaf_Rest( self::$instance );
		new Opensheaf_Auth( self::$instance );
		if ( is_admin() ) {
			new Opensheaf_Settings( self::$instance );
		}
		return self::$instance;
	}

	public static function activate( $network_wide = false ) {
		if ( is_multisite() ) {
			wp_die(
				'OpenSheaf does not run on a multisite network yet: the network\'s users, and their application passwords, are shared by all its sites, where the plugin could not keep the Manager\'s passwords to its routes.',
				'OpenSheaf',
				array( 'back_link' => true )
			);
		}
		Opensheaf_Auth::add_roles();
		$self = self::$instance ? self::$instance : new self();
		if ( null === $self->dir_problem() ) {
			$self->store()->ensure();
		}
	}

	public static function deactivate() {
		// The roles stay, so that a user made for the Manager keeps them
		// across a deactivation; uninstall.php removes them. The Manager's
		// passwords go: with the plugin off, nothing keeps them to its
		// routes, and one of an administrator would open the whole site.
		Opensheaf_Auth::revoke_all();
	}

	// ------------------------------------------------------------------
	// Settings.

	public function data_dir() {
		if ( defined( 'OPENSHEAF_DATA_DIR' ) ) {
			return rtrim( OPENSHEAF_DATA_DIR, '/' );
		}
		$dir = (string) get_option( 'opensheaf_data_dir', '' );
		// No default: a folder next to WordPress's is, on many shared hosts,
		// inside another site's web root (opensheaf.github.io#83).
		return '' !== $dir ? self::normal( $dir ) : '';
	}

	/**
	 * What keeps the data folder from being used, or null: none chosen,
	 * one inside the web root, or one found served over HTTP.
	 */
	public function dir_problem() {
		if ( '' === $this->data_dir() ) {
			return 'No data folder is chosen. Choose one outside the web root, in Settings, OpenSheaf; nothing is served meanwhile.';
		}
		if ( $this->inside_web_root() ) {
			return 'The data folder is inside the web root, where the web server could serve its files. Choose a folder outside it; the archive is not served meanwhile.';
		}
		$check = get_option( 'opensheaf_dir_check' );
		if ( is_array( $check ) && isset( $check['dir'] ) && $check['dir'] === $this->data_dir() && ! empty( $check['served'] ) ) {
			return 'A file of the data folder was served at ' . $check['served'] . ': the folder is in a web root. Choose a folder outside it; the archive is not served meanwhile.';
		}
		return null;
	}

	/**
	 * Look for the data folder over HTTP: a file written there is asked
	 * for at the addresses where this site would serve it, were the folder
	 * below a folder it serves (the document root, or one above it that
	 * the server shows). Another site's web root holding the folder is
	 * beyond what can be tried from here; the names on the disk never run
	 * there (Opensheaf_Paths::encode). Returns the result, also kept in
	 * the option opensheaf_dir_check.
	 */
	public function check_dir_over_http() {
		$data   = $this->data_dir();
		$result = array( 'dir' => $data, 'served' => null, 'tried' => 0, 'at' => time() );
		if ( '' === $data || ! is_dir( $data ) || ! function_exists( 'wp_remote_get' ) ) {
			return $result;
		}
		$name  = 'probe-' . wp_generate_password( 16, false );
		$token = wp_generate_password( 32, false );
		if ( false === @file_put_contents( "$data/$name", $token ) ) {
			return $result;
		}
		$origin = preg_replace( '#^(https?://[^/]+).*$#', '$1', home_url( '/' ) );
		$real   = realpath( $data );
		$real   = false !== $real ? $real : $data;
		$urls   = array();
		$roots  = array( dirname( rtrim( ABSPATH, '/' ) ) );
		if ( ! empty( $_SERVER['DOCUMENT_ROOT'] ) ) {
			$roots[] = (string) $_SERVER['DOCUMENT_ROOT']; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		}
		foreach ( $roots as $root ) {
			$r = realpath( $root );
			for ( $k = 0; false !== $r && $k < 3; $k++, $r = dirname( $r ) ) {
				if ( Opensheaf_Paths::below( $real, $r ) ) {
					$rel                                     = ltrim( substr( $real, strlen( rtrim( $r, '/' ) ) ), '/' );
					$urls[ $origin . '/' . $rel . '/' . $name ] = true;
				}
				if ( '/' === $r ) {
					break;
				}
			}
		}
		foreach ( array_keys( $urls ) as $url ) {
			$result['tried']++;
			$r = wp_remote_get( $url, array( 'timeout' => 5, 'redirection' => 0, 'sslverify' => false ) );
			if ( ! is_wp_error( $r ) && 200 === wp_remote_retrieve_response_code( $r ) && false !== strpos( wp_remote_retrieve_body( $r ), $token ) ) {
				$result['served'] = $url;
				break;
			}
		}
		@unlink( "$data/$name" );
		update_option( 'opensheaf_dir_check', $result, false );
		return $result;
	}

	/**
	 * An absolute path written plainly: no empty, `.` or `..` segment, so
	 * that comparing it with the web root means something before the
	 * folder exists.
	 */
	public static function normal( $dir ) {
		$out = array();
		foreach ( explode( '/', (string) $dir ) as $segment ) {
			if ( '' === $segment || '.' === $segment ) {
				continue;
			}
			if ( '..' === $segment ) {
				array_pop( $out );
				continue;
			}
			$out[] = $segment;
		}
		return '/' . implode( '/', $out );
	}

	/** Names the archive's path cannot start with: WordPress's own. */
	const RESERVED = array( 'wp-admin', 'wp-content', 'wp-includes', 'wp-json', 'feed', 'embed', 'comments', 'search', 'author', 'page', 'sitemap' );

	/**
	 * What is wrong with the archive's path, or null: empty (the archive
	 * would take every address of the site), or starting with a name of
	 * WordPress's own (the REST API's prefix among them).
	 */
	public function path_problem() {
		$path = $this->url_path();
		if ( '' === $path ) {
			return 'The path of the archive is empty: it would take every address of the site.';
		}
		$first    = strtolower( explode( '/', $path )[0] );
		$reserved = self::RESERVED;
		if ( function_exists( 'rest_get_url_prefix' ) ) {
			$reserved[] = strtolower( trim( rest_get_url_prefix(), '/' ) );
		}
		if ( in_array( $first, $reserved, true ) || false !== strpos( $first, '.' ) ) {
			return "The path of the archive starts with $first, which is WordPress's own, or the name of a file (robots.txt, wp-sitemap.xml, favicon.ico, ...).";
		}
		return null;
	}

	public function url_path() {
		$p = defined( 'OPENSHEAF_PATH' ) ? OPENSHEAF_PATH : get_option( 'opensheaf_path', 'archive' );
		return trim( (string) $p, '/' );
	}

	public function manager_origins() {
		$s = defined( 'OPENSHEAF_MANAGER' ) ? OPENSHEAF_MANAGER : get_option( 'opensheaf_manager', self::DEFAULT_MANAGER );
		return array_values( array_filter( preg_split( '/\s+/', (string) $s ) ) );
	}

	/**
	 * An address of the Manager (one of its origins, http(s), no login),
	 * without its fragment; or null.
	 */
	public function manager_target( $url ) {
		$u = wp_parse_url( (string) $url );
		if ( ! is_array( $u ) || ! isset( $u['scheme'], $u['host'] ) || isset( $u['user'] ) || isset( $u['pass'] )
			|| ! in_array( strtolower( $u['scheme'] ), array( 'https', 'http' ), true ) ) {
			return null;
		}
		$origin = strtolower( $u['scheme'] . '://' . $u['host'] ) . ( isset( $u['port'] ) ? ':' . $u['port'] : '' );
		if ( ! in_array( $origin, array_map( 'strtolower', $this->manager_origins() ), true ) ) {
			return null;
		}
		$path = isset( $u['path'] ) ? $u['path'] : '/';
		return $origin . $path . ( isset( $u['query'] ) ? '?' . $u['query'] : '' );
	}

	/**
	 * The Manager's address a success_url goes to through the route
	 * connect of this site, or null when it does not go through it.
	 */
	public function relayed_target( $url ) {
		$u    = wp_parse_url( (string) $url );
		$home = wp_parse_url( home_url( '/' ) );
		if ( ! is_array( $u ) || ! isset( $u['host'] ) || ! is_array( $home ) || strtolower( $u['host'] ) !== strtolower( (string) $home['host'] ) ) {
			return null;
		}
		$q = array();
		parse_str( isset( $u['query'] ) ? $u['query'] : '', $q );
		$route = isset( $q['rest_route'] ) ? (string) $q['rest_route'] : ( isset( $u['path'] ) ? (string) $u['path'] : '' );
		if ( ! preg_match( '#/' . Opensheaf_Rest::NS . '/connect/?$#i', $route ) || ! isset( $q['to'] ) || ! is_string( $q['to'] ) ) {
			return null;
		}
		return $this->manager_target( $q['to'] );
	}

	/** The base URL of the archive (section 3), ending with a slash. */
	public function public_url() {
		return home_url( '/' . $this->url_path() . '/' );
	}

	/**
	 * Whether the data folder is inside the web root, where the web server
	 * would serve its files itself, and might run them (section 4.4).
	 */
	public function inside_web_root() {
		$data = self::normal( $this->data_dir() );
		$real = realpath( $data );
		$data = rtrim( false !== $real ? $real : $data, '/' );
		// The folders written: the archive, and the staged files.
		$written = array();
		foreach ( array( 'archive', 'staging', 'applying' ) as $sub ) {
			if ( is_link( "$data/$sub" ) ) {
				return true;
			}
			$r         = realpath( "$data/$sub" );
			$written[] = false !== $r ? rtrim( $r, '/' ) : "$data/$sub";
		}
		// WordPress's folder, its content folder, and the server's document
		// root, which holds it when WordPress is installed in a subfolder.
		$roots = array( ABSPATH );
		if ( defined( 'WP_CONTENT_DIR' ) ) {
			$roots[] = WP_CONTENT_DIR;
		}
		if ( ! empty( $_SERVER['DOCUMENT_ROOT'] ) ) {
			$roots[] = (string) $_SERVER['DOCUMENT_ROOT']; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		}
		foreach ( $roots as $root ) {
			$web = realpath( $root );
			if ( false === $web ) {
				continue;
			}
			$web = rtrim( $web, '/' );
			// The data folder below a web root, or a web root below a
			// folder the plugin writes (the archive made WordPress's own).
			if ( Opensheaf_Paths::below( $data, $web ) ) {
				return true;
			}
			foreach ( $written as $w ) {
				if ( Opensheaf_Paths::below( $web, $w ) ) {
					return true;
				}
			}
		}
		return false;
	}

	public function store() {
		if ( null === $this->store ) {
			$this->store = new Opensheaf_Store( $this->data_dir(), 20, class_exists( 'Opensheaf_Rest' ) ? array( 'max_piece' => Opensheaf_Rest::max_piece() ) : array() );
		}
		return $this->store;
	}

	// ------------------------------------------------------------------
	// Serving.

	/**
	 * Hooked on do_parse_request, at the start of WordPress's handling of
	 * a request: before its rewrite rules, its canonical redirects
	 * (template_redirect) and anything a theme sends.
	 */
	public function serve( $do, $wp = null, $extra = null ) {
		if ( ! isset( $_SERVER['REQUEST_URI'] ) || null !== $this->dir_problem() || null !== $this->path_problem() ) {
			return $do;
		}
		$store = $this->store();
		if ( ! $store->ready() ) {
			return $do;
		}
		$home    = (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH );
		$prefix  = rtrim( $home, '/' ) . '/' . $this->url_path();
		$handler = new Opensheaf_Handler( $store, $prefix );
		$method  = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( (string) $_SERVER['REQUEST_METHOD'] ) : 'GET'; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		$request = array();
		foreach ( array( 'range' => 'HTTP_RANGE', 'if-none-match' => 'HTTP_IF_NONE_MATCH', 'if-range' => 'HTTP_IF_RANGE' ) as $name => $key ) {
			if ( isset( $_SERVER[ $key ] ) ) {
				$request[ $name ] = (string) $_SERVER[ $key ]; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- parsed strictly by the handler.
			}
		}
		$answer = $handler->respond( $method, (string) $_SERVER['REQUEST_URI'], $request ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- decoded and checked segment by segment.
		if ( null === $answer ) {
			return $do;
		}
		Opensheaf_Handler::send( $answer );
	}
}
