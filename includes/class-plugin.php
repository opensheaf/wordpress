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

	public static function boot( $file ) {
		self::$instance = new self();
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
		// across a deactivation; uninstall.php removes them.
	}

	// ------------------------------------------------------------------
	// Settings.

	public function data_dir() {
		if ( defined( 'OPENSHEAF_DATA_DIR' ) ) {
			return rtrim( OPENSHEAF_DATA_DIR, '/' );
		}
		$dir = (string) get_option( 'opensheaf_data_dir', '' );
		return '' !== $dir ? rtrim( $dir, '/' ) : dirname( rtrim( ABSPATH, '/' ) ) . '/opensheaf-data';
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
		$data = $this->data_dir();
		$real = realpath( $data );
		$data = rtrim( false !== $real ? $real : $data, '/' );
		// WordPress's folder, and the server's document root, which holds
		// it when WordPress is installed in a subfolder.
		$roots = array( ABSPATH );
		if ( ! empty( $_SERVER['DOCUMENT_ROOT'] ) ) {
			$roots[] = (string) $_SERVER['DOCUMENT_ROOT']; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		}
		foreach ( $roots as $root ) {
			$web = realpath( $root );
			if ( false !== $web && Opensheaf_Paths::below( $data, rtrim( $web, '/' ) ) ) {
				return true;
			}
		}
		return false;
	}

	public function store() {
		if ( null === $this->store ) {
			$this->store = new Opensheaf_Store( $this->data_dir() );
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
		if ( ! isset( $_SERVER['REQUEST_URI'] ) || $this->inside_web_root() ) {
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
