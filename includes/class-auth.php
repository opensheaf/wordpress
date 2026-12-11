<?php
/**
 * Who may write the archive (drafts/wordpress.md, section 5.2).
 *
 * - The capability `opensheaf_manage`, held by administrators and by the
 *   role `opensheaf_manager`, made for the user the Manager writes as.
 * - An application password carries every capability of its user, on
 *   every REST route and over XML-RPC. The Manager writes as a user of
 *   its own, whose only role is `opensheaf_manager`; its passwords are
 *   accepted on the plugin's routes only, and on the routes the Manager
 *   needs to find and revoke its own password.
 * - The answer of the approval page reaches the Manager through the
 *   plugin's route connect, which puts the password in the fragment of
 *   the Manager's address, never sent to the Manager's host.
 * - Never as anyone else (opensheaf.github.io#83): a password made for
 *   the Manager (its app_id is MANAGER_APP_ID) by any other user is
 *   refused everywhere, and WordPress's approval page refuses to make
 *   one, as it refuses a request that comes back to the Manager without
 *   the Manager's app_id (a Manager taken over asking an administrator
 *   for a password that works everywhere).
 * - The plugin's routes answer cross-origin requests from the Manager's
 *   origin only. WordPress answers every other route for any origin; the
 *   password, not CORS, is what protects them.
 */

defined( 'ABSPATH' ) || exit;

class Opensheaf_Auth {

	/** The app_id the Manager gives to authorize-application.php. */
	const MANAGER_APP_ID = '5d1c3f8a-0b7e-4c52-9a61-0f3e2b8d4c17';

	/** @var Opensheaf_Plugin */
	private $plugin;

	public function __construct( Opensheaf_Plugin $plugin ) {
		$this->plugin = $plugin;
		add_action( 'wp_authenticate_application_password_errors', array( $this, 'password_errors' ), 10, 3 );
		add_action( 'wp_authorize_application_password_request_errors', array( $this, 'approval_errors' ), 10, 3 );
		add_action( 'wp_create_application_password', array( $this, 'created' ), 10, 4 );
		add_filter( 'rest_authentication_errors', array( $this, 'rest_errors' ), 99 );
		add_filter( 'rest_pre_dispatch', array( $this, 'dispatch_errors' ), 1, 3 );
		add_filter( 'rest_pre_serve_request', array( $this, 'cors' ), 11, 4 );
	}

	public static function add_roles() {
		add_role(
			Opensheaf_Plugin::ROLE,
			'OpenSheaf Manager',
			array(
				'read'                 => true,
				Opensheaf_Plugin::CAP  => true,
			)
		);
		$admin = get_role( 'administrator' );
		if ( $admin ) {
			$admin->add_cap( Opensheaf_Plugin::CAP );
		}
	}

	/**
	 * Revoke every application password the plugin confines: those made
	 * for the Manager, and all of users whose only role is OpenSheaf
	 * Manager. Called when the plugin is deactivated or removed, after
	 * which nothing would confine them. Returns how many were revoked.
	 */
	public static function revoke_all() {
		if ( ! class_exists( 'WP_Application_Passwords' ) ) {
			return 0;
		}
		$n     = 0;
		$users = get_users( array( 'meta_key' => WP_Application_Passwords::USERMETA_KEY_APPLICATION_PASSWORDS, 'fields' => 'all', 'blog_id' => 0 ) );
		foreach ( $users as $user ) {
			$only = array( Opensheaf_Plugin::ROLE ) === array_values( (array) $user->roles );
			foreach ( WP_Application_Passwords::get_user_application_passwords( $user->ID ) as $item ) {
				if ( $only || ( isset( $item['app_id'] ) && self::MANAGER_APP_ID === $item['app_id'] ) ) {
					WP_Application_Passwords::delete_application_password( $user->ID, $item['uuid'] );
					$n++;
				}
			}
		}
		return $n;
	}

	public static function remove_roles() {
		remove_role( Opensheaf_Plugin::ROLE );
		$admin = get_role( 'administrator' );
		if ( $admin ) {
			$admin->remove_cap( Opensheaf_Plugin::CAP );
		}
	}

	/** Whether a user is the one made for the Manager: OpenSheaf Manager its only role. */
	public static function managers_user( $user ) {
		return $user instanceof WP_User && array( Opensheaf_Plugin::ROLE ) === array_values( (array) $user->roles );
	}

	/** Whether a password item was made for the Manager. */
	private static function for_manager( $item ) {
		return is_array( $item ) && isset( $item['app_id'] ) && self::MANAGER_APP_ID === $item['app_id'];
	}

	/**
	 * What forbids approving a request on WordPress's page: one from the
	 * Manager, or whose answer goes back to the Manager's origin, is
	 * approved only by the user made for the Manager, and only with the
	 * Manager's app_id. Returns code => message.
	 */
	private function approval_problems( $request, $user ) {
		$app_id  = isset( $request['app_id'] ) ? (string) $request['app_id'] : '';
		$to      = isset( $request['success_url'] ) ? (string) $request['success_url'] : '';
		$relayed = null !== $this->plugin->relayed_target( $to );
		$direct  = null !== $this->plugin->manager_target( $to );
		$out     = array();
		if ( ( $relayed || $direct ) && self::MANAGER_APP_ID !== $app_id ) {
			$out['opensheaf_app_id'] = 'A request answered to the OpenSheaf Manager must come from the Manager itself (its app_id is missing): it is not approved.';
		}
		if ( ( $relayed || $direct || self::MANAGER_APP_ID === $app_id ) && ! self::managers_user( $user ) ) {
			$out['opensheaf_not_managers_user'] = 'The OpenSheaf Manager is approved only by the user made for it, whose only role is OpenSheaf Manager: log out, and log in as that user. A password of yours would open the whole site.';
		}
		if ( ( $direct || self::MANAGER_APP_ID === $app_id ) && ! $relayed ) {
			// Straight to the Manager, the password would be in the query
			// string of a request to the Manager's host, which may log it.
			$out['opensheaf_not_relayed'] = 'The answer to the OpenSheaf Manager goes through this site (its route opensheaf/v1/connect), which hands the password on out of sight of the Manager\'s host: update the Manager, or reload it.';
		}
		return $out;
	}

	public function approval_errors( $error, $request, $user = null ) {
		foreach ( $this->approval_problems( $request, $user instanceof WP_User ? $user : wp_get_current_user() ) as $code => $message ) {
			$error->add( $code, $message );
		}
	}

	/**
	 * A password made against these rules is revoked at once: one made for
	 * the Manager by another user through the REST API, and one made on
	 * the approval page's form, which WordPress makes before it checks the
	 * request.
	 */
	public function created( $user_id, $item, $password = null, $args = array() ) {
		if ( ! isset( $item['uuid'] ) ) {
			return;
		}
		$user = get_userdata( $user_id );
		$bad  = self::for_manager( $item ) && ! self::managers_user( $user );
		// phpcs:disable WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput -- WordPress has checked its nonce.
		if ( isset( $_POST['action'] ) && 'authorize_application_password' === $_POST['action'] ) {
			$bad = $bad || array() !== $this->approval_problems( wp_unslash( $_POST ), $user );
		}
		// phpcs:enable
		if ( $bad ) {
			WP_Application_Passwords::delete_application_password( $user_id, $item['uuid'] );
		}
	}

	/**
	 * Whether a user, with the application password it used (if any), is
	 * kept to the plugin's routes.
	 */
	private function confined( $user, $uuid ) {
		if ( ! ( $user instanceof WP_User ) || ! $user->exists() ) {
			return false;
		}
		$roles = (array) $user->roles;
		if ( array( Opensheaf_Plugin::ROLE ) === array_values( $roles ) ) {
			return true;
		}
		if ( $uuid && class_exists( 'WP_Application_Passwords' ) ) {
			return $this->confined_item( $user, WP_Application_Passwords::get_user_application_password( $user->ID, $uuid ) );
		}
		return false;
	}

	private function confined_item( $user, $item ) {
		if ( ! ( $user instanceof WP_User ) ) {
			return false;
		}
		return self::managers_user( $user ) || self::for_manager( $item );
	}

	private static function route() {
		global $wp;
		if ( isset( $wp->query_vars['rest_route'] ) ) {
			return '/' . ltrim( (string) $wp->query_vars['rest_route'], '/' );
		}
		if ( isset( $_GET['rest_route'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			return '/' . ltrim( sanitize_text_field( wp_unslash( $_GET['rest_route'] ) ), '/' ); // phpcs:ignore WordPress.Security.NonceVerification
		}
		$uri    = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_unslash( $_SERVER['REQUEST_URI'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		$path   = (string) wp_parse_url( $uri, PHP_URL_PATH );
		$prefix = (string) wp_parse_url( get_rest_url(), PHP_URL_PATH );
		return 0 === strpos( $path, $prefix ) ? '/' . ltrim( substr( $path, strlen( $prefix ) ), '/' ) : $path;
	}

	/**
	 * The method WordPress dispatches: `_method`, or the header
	 * X-HTTP-Method-Override, win over the request's own.
	 */
	private static function method() {
		// phpcs:disable WordPress.Security.ValidatedSanitizedInput, WordPress.Security.NonceVerification
		if ( isset( $_GET['_method'] ) ) {
			return strtoupper( (string) $_GET['_method'] );
		}
		if ( isset( $_SERVER['HTTP_X_HTTP_METHOD_OVERRIDE'] ) ) {
			return strtoupper( (string) $_SERVER['HTTP_X_HTTP_METHOD_OVERRIDE'] );
		}
		return isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( (string) $_SERVER['REQUEST_METHOD'] ) : 'GET';
		// phpcs:enable
	}

	/**
	 * The routes a confined password may use: the plugin's, and, for the
	 * Manager to find its own password and revoke it at sign-out, the
	 * introspection and the deletion of that password ($uuid) alone.
	 * WordPress matches routes ignoring case.
	 */
	private static function allowed_route( $route, $method, $uuid ) {
		$route = strtolower( (string) $route );
		if ( 0 === strpos( $route, '/' . Opensheaf_Rest::NS . '/' ) ) {
			return true;
		}
		if ( 'GET' === $method && '/wp/v2/users/me/application-passwords/introspect' === $route ) {
			return true;
		}
		return 'DELETE' === $method && is_string( $uuid ) && '' !== $uuid
			&& '/wp/v2/users/me/application-passwords/' . strtolower( $uuid ) === $route;
	}

	/**
	 * Checked again once WordPress has made the request it dispatches:
	 * its route and method are those it acts on.
	 */
	public function dispatch_errors( $result, $server, $request ) {
		if ( null !== $result || ! function_exists( 'rest_get_authenticated_app_password' ) ) {
			return $result;
		}
		$uuid = rest_get_authenticated_app_password();
		if ( $uuid && $this->confined( wp_get_current_user(), $uuid )
			&& ! self::allowed_route( $request->get_route(), strtoupper( $request->get_method() ), $uuid ) ) {
			return new WP_Error( 'opensheaf_confined', 'This application password is accepted on the routes of OpenSheaf only.', array( 'status' => 403 ) );
		}
		return $result;
	}

	public function rest_errors( $errors ) {
		if ( is_wp_error( $errors ) || ! function_exists( 'rest_get_authenticated_app_password' ) ) {
			return $errors;
		}
		// The user is found only when first asked for, and the password
		// used is known only then.
		$user = wp_get_current_user();
		$uuid = rest_get_authenticated_app_password();
		if ( ! $uuid ) {
			return $errors;
		}
		if ( $this->confined( $user, $uuid ) && ! self::allowed_route( self::route(), self::method(), $uuid ) ) {
			return new WP_Error( 'opensheaf_confined', 'This application password is accepted on the routes of OpenSheaf only.', array( 'status' => 403 ) );
		}
		return $errors;
	}

	/**
	 * Refuse a confined password where it is checked, before WordPress
	 * accepts it: over XML-RPC always, and on REST routes other than the
	 * plugin's. rest_errors() checks again once the route is known.
	 */
	public function password_errors( $error, $user, $item ) {
		if ( self::for_manager( $item ) && ! self::managers_user( $user ) ) {
			$error->add( 'opensheaf_not_managers_user', 'A password made for the OpenSheaf Manager by a user other than the one made for it is accepted nowhere.' );
			return;
		}
		if ( ! $this->confined_item( $user, $item ) ) {
			return;
		}
		// Only in the REST API: not over XML-RPC, nor where a plugin accepts
		// application passwords for an API of its own.
		if ( ! ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST ) ) {
			$error->add( 'opensheaf_confined', 'This application password is accepted on the routes of OpenSheaf only.' );
			return;
		}
		$uuid = is_array( $item ) && isset( $item['uuid'] ) ? $item['uuid'] : null;
		if ( ! self::allowed_route( self::route(), self::method(), $uuid ) ) {
			$error->add( 'opensheaf_confined', 'This application password is accepted on the routes of OpenSheaf only.' );
		}
	}

	public function cors( $served, $result, $request, $server ) {
		if ( ! ( $request instanceof WP_REST_Request ) || 0 !== strpos( strtolower( $request->get_route() ), '/' . Opensheaf_Rest::NS . '/' ) ) {
			return $served;
		}
		$origin = get_http_origin();
		if ( $origin && ! in_array( $origin, $this->plugin->manager_origins(), true ) ) {
			header_remove( 'Access-Control-Allow-Origin' );
			header_remove( 'Access-Control-Allow-Credentials' );
		}
		return $served;
	}
}
