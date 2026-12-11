<?php
/**
 * The plugin: settings, the hook that serves the archive, and the parts
 * put together.
 *
 * Settings, each overridden by a constant in wp-config.php:
 *
 *   OPENSHEAF_DATA_DIR     the data folder (holding archive/), outside the
 *                          web root; by default opensheaf-data next to the
 *                          WordPress folder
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
		add_filter( 'do_parse_request', array( self::$instance, 'serve' ), 0, 3 );
		new Opensheaf_Rest( self::$instance );
		new Opensheaf_Auth( self::$instance );
		if ( is_admin() ) {
			new Opensheaf_Settings( self::$instance );
		}
		return self::$instance;
	}

	public static function activate() {
		Opensheaf_Auth::add_roles();
		$self = self::$instance ? self::$instance : new self();
		if ( ! $self->inside_web_root() ) {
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
		return '' !== $dir ? self::normal( $dir ) : dirname( rtrim( ABSPATH, '/' ) ) . '/opensheaf-data';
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
		if ( ! isset( $_SERVER['REQUEST_URI'] ) || $this->inside_web_root() || null !== $this->path_problem() ) {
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
