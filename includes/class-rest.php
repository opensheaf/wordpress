<?php
/**
 * The storage routes (drafts/wordpress.md, section 6.2), under
 * /wp-json/opensheaf/v1/:
 *
 *   GET    archive           the files, with sizes, SHA-256 and the revision
 *   GET    file?path=P       the bytes of a file
 *   POST   upload            pieces of files for an operation (JSON, base64)
 *   DELETE upload/<op>       drop the files staged for an operation
 *   POST   apply             apply an operation whole
 *
 * Every route needs the capability `opensheaf_manage`.
 */

defined( 'ABSPATH' ) || exit;

class Opensheaf_Rest {

	const NS = 'opensheaf/v1';

	/** @var Opensheaf_Plugin */
	private $plugin;

	public function __construct( Opensheaf_Plugin $plugin ) {
		$this->plugin = $plugin;
		add_action( 'rest_api_init', array( $this, 'routes' ) );
		add_filter( 'rest_pre_serve_request', array( $this, 'serve_bytes' ), 20, 4 );
		add_filter( 'rest_pre_dispatch', array( $this, 'no_jsonp' ), 5, 3 );
	}

	/**
	 * No JSONP on the plugin's routes: a script tag reads it from any
	 * origin, which the routes' CORS would refuse.
	 */
	public function no_jsonp( $result, $server, $request ) {
		if ( null === $result && 0 === strpos( strtolower( $request->get_route() ), '/' . self::NS . '/' )
			&& isset( $_GET['_jsonp'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			return new WP_Error( 'opensheaf_no_jsonp', 'JSONP is not offered on these routes.', array( 'status' => 400 ) );
		}
		return $result;
	}

	public function routes() {
		$can = array( $this, 'can' );
		// WordPress's approval page comes back here with the password in
		// the query string; it goes on to the Manager in the fragment.
		register_rest_route(
			self::NS,
			'/connect',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'connect' ),
				'permission_callback' => '__return_true',
			)
		);
		register_rest_route(
			self::NS,
			'/archive',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'archive' ),
				'permission_callback' => $can,
			)
		);
		register_rest_route(
			self::NS,
			'/file',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'file' ),
				'permission_callback' => $can,
				'args'                => array( 'path' => array( 'required' => true, 'type' => 'string' ) ),
			)
		);
		register_rest_route(
			self::NS,
			'/upload',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'upload' ),
				'permission_callback' => $can,
			)
		);
		register_rest_route(
			self::NS,
			'/upload/(?P<op>[A-Za-z0-9_-]{8,64})',
			array(
				'methods'             => 'DELETE',
				'callback'            => array( $this, 'discard' ),
				'permission_callback' => $can,
			)
		);
		register_rest_route(
			self::NS,
			'/apply',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'apply' ),
				'permission_callback' => $can,
			)
		);
	}

	public function can() {
		return current_user_can( Opensheaf_Plugin::CAP );
	}

	private function store() {
		$problem = $this->plugin->dir_problem();
		if ( null !== $problem ) {
			throw new Opensheaf_Error( $problem, 503, 'opensheaf_not_ready' );
		}
		$store = $this->plugin->store();
		if ( ! $store->ready() ) {
			throw new Opensheaf_Error( 'the archive folder is not set up; see Settings, OpenSheaf', 503, 'opensheaf_not_ready' );
		}
		return $store;
	}

	private static function fail( Opensheaf_Error $e ) {
		return new WP_Error( $e->error_code, $e->getMessage(), array( 'status' => $e->status ) + (array) $e->data );
	}

	public function archive() {
		try {
			$store = $this->store();
			$store->recover();
			$files = $store->listing();
			return rest_ensure_response(
				array(
					// The revision the files were listed at.
					'revision'    => $store->listed_revision,
					'base'        => $this->plugin->public_url(),
					'storageRoot' => $store->storage_root(),
					'maxPiece'    => min( self::max_piece(), $store->limit( 'max_piece' ) ),
					'maxPieces'   => $store->limit( 'max_pieces' ),
					'files'       => $files,
				)
			);
		} catch ( Opensheaf_Error $e ) {
			return self::fail( $e );
		}
	}

	/**
	 * The bytes of a file are sent by serve_bytes(), after WordPress has
	 * sent its own headers (CORS among them).
	 */
	public function file( WP_REST_Request $request ) {
		try {
			$path = Opensheaf_Paths::check( $request->get_param( 'path' ) );
			$full = $this->store()->file( $path );
		} catch ( Opensheaf_Error $e ) {
			return self::fail( $e );
		}
		if ( null === $full ) {
			return new WP_Error( 'opensheaf_not_found', 'no such file', array( 'status' => 404 ) );
		}
		$response = new Opensheaf_Bytes_Response( null, 200 );
		$response->header( 'Content-Type', 'application/octet-stream' );
		$response->header( 'Content-Length', (string) filesize( $full ) );
		$response->header( 'X-Content-Type-Options', 'nosniff' );
		$response->header( 'Content-Security-Policy', 'sandbox' );
		$response->header( 'Cache-Control', 'no-store' );
		$response->file = $full;
		return $response;
	}

	/**
	 * The answer of WordPress's approval page, sent on to the Manager with
	 * the login and the password in the fragment of its address, which a
	 * browser never sends to a server: the Manager's host never sees them
	 * (drafts/wordpress.md, section 5.2). Only to the Manager's origins,
	 * lest the route carry passwords anywhere else; the site's own log,
	 * which saw the query string, is that of the site that made them.
	 */
	public function connect( WP_REST_Request $request ) {
		$to = $this->plugin->manager_target( (string) $request->get_param( 'to' ) );
		if ( null === $to ) {
			return new WP_Error( 'opensheaf_bad_target', 'The answer goes to the OpenSheaf Manager only.', array( 'status' => 400 ) );
		}
		$answer = array();
		foreach ( array( 'site_url', 'user_login', 'password' ) as $name ) {
			$value = $request->get_param( $name );
			if ( ! is_string( $value ) || '' === $value ) {
				return new WP_Error( 'opensheaf_no_answer', 'No approval to send on.', array( 'status' => 400 ) );
			}
			$answer[ $name ] = $value;
		}
		$r = new WP_REST_Response( null, 303 );
		$r->header( 'Location', $to . '#' . http_build_query( $answer, '', '&', PHP_QUERY_RFC3986 ) );
		$r->header( 'Cache-Control', 'no-store' );
		$r->header( 'Referrer-Policy', 'no-referrer' );
		return $r;
	}

	public function serve_bytes( $served, $result, $request, $server ) {
		if ( $served || ! ( $result instanceof Opensheaf_Bytes_Response ) || ! $result->file ) {
			return $served;
		}
		while ( ob_get_level() > 0 ) {
			@ob_end_clean();
		}
		readfile( $result->file );
		return true;
	}

	public function upload( WP_REST_Request $request ) {
		$body = $request->get_json_params();
		try {
			if ( ! is_array( $body ) || ! isset( $body['op'], $body['pieces'] ) ) {
				throw new Opensheaf_Error( 'an upload needs op and pieces', 400, 'opensheaf_bad_upload' );
			}
			$sizes = $this->store()->upload( $body['op'], $body['pieces'] );
			return rest_ensure_response( array( 'sizes' => (object) $sizes ) );
		} catch ( Opensheaf_Error $e ) {
			return self::fail( $e );
		}
	}

	public function discard( WP_REST_Request $request ) {
		try {
			$this->store()->discard( $request->get_param( 'op' ) );
			return rest_ensure_response( array( 'discarded' => true ) );
		} catch ( Opensheaf_Error $e ) {
			return self::fail( $e );
		}
	}

	public function apply( WP_REST_Request $request ) {
		try {
			$result = $this->store()->apply( $request->get_json_params() );
			do_action( 'opensheaf_applied', $result );
			return rest_ensure_response( $result );
		} catch ( Opensheaf_Error $e ) {
			return self::fail( $e );
		}
	}

	/**
	 * The largest piece of a file, in bytes before base64, that a request
	 * can carry here: a third below post_max_size, for base64 and JSON;
	 * and an eighth of memory_limit, as the request is held several times
	 * over (the body, its JSON, the bytes decoded) besides WordPress.
	 */
	public static function max_piece() {
		$bytes = function ( $name, $default ) {
			$v = function_exists( 'wp_convert_hr_to_bytes' ) ? wp_convert_hr_to_bytes( (string) ini_get( $name ) ) : 0;
			return $v > 0 ? $v : $default;
		};
		$post   = $bytes( 'post_max_size', 8 << 20 );
		$memory = $bytes( 'memory_limit', PHP_INT_MAX );
		return (int) max( 64 << 10, min( 16 << 20, floor( $post * 0.7 * 3 / 4 ), floor( $memory / 8 ) ) );
	}
}

/**
 * An answer whose body is the bytes of a file, sent by serve_bytes().
 */
class Opensheaf_Bytes_Response extends WP_REST_Response {
	/** @var string|null */
	public $file = null;
}
