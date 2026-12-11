<?php
/**
 * Settings, OpenSheaf: where the archive is kept and served, which
 * Manager may write it, and its state.
 */

defined( 'ABSPATH' ) || exit;

class Opensheaf_Settings {

	/** @var Opensheaf_Plugin */
	private $plugin;

	public function __construct( Opensheaf_Plugin $plugin ) {
		$this->plugin = $plugin;
		add_action( 'admin_menu', array( $this, 'menu' ) );
		add_action( 'admin_init', array( $this, 'register' ) );
		add_action( 'admin_notices', array( $this, 'notices' ) );
		add_filter( 'plugin_row_meta', array( $this, 'row_meta' ), 10, 2 );
	}

	/** On the plugins screen: what deactivating does to the Manager's passwords. */
	public function row_meta( $meta, $file ) {
		if ( Opensheaf_Plugin::$basename === $file ) {
			$meta[] = 'Deactivating revokes the application passwords made for the OpenSheaf Manager; connect it again afterwards.';
		}
		return $meta;
	}

	public function menu() {
		add_options_page( 'OpenSheaf', 'OpenSheaf', 'manage_options', 'opensheaf', array( $this, 'page' ) );
	}

	public function register() {
		register_setting(
			'opensheaf',
			'opensheaf_path',
			array(
				'type'              => 'string',
				'default'           => 'archive',
				'sanitize_callback' => array( $this, 'clean_path' ),
			)
		);
		register_setting(
			'opensheaf',
			'opensheaf_manager',
			array(
				'type'              => 'string',
				'default'           => Opensheaf_Plugin::DEFAULT_MANAGER,
				'sanitize_callback' => array( $this, 'clean_origins' ),
			)
		);
		register_setting(
			'opensheaf',
			'opensheaf_data_dir',
			array(
				'type'              => 'string',
				'default'           => '',
				'sanitize_callback' => array( $this, 'clean_dir' ),
			)
		);
	}

	public function clean_path( $value ) {
		$value = trim( (string) $value, "/ \t" );
		if ( ! preg_match( '#^[a-z0-9][a-z0-9._-]*(/[a-z0-9][a-z0-9._-]*)*$#', $value ) ) {
			add_settings_error( 'opensheaf_path', 'opensheaf_path', 'The path is lower-case letters, digits, dots, dashes and underscores, in segments separated by slashes.' );
			return get_option( 'opensheaf_path', 'archive' );
		}
		$reserved   = Opensheaf_Plugin::RESERVED;
		$reserved[] = strtolower( trim( rest_get_url_prefix(), '/' ) );
		if ( in_array( explode( '/', $value )[0], $reserved, true ) || false !== strpos( explode( '/', $value )[0], '.' ) ) {
			add_settings_error( 'opensheaf_path', 'opensheaf_path', 'The path cannot start with a name of WordPress\'s own (' . esc_html( explode( '/', $value )[0] ) . ').' );
			return get_option( 'opensheaf_path', 'archive' );
		}
		return $value;
	}

	public function clean_origins( $value ) {
		$out = array();
		foreach ( preg_split( '/\s+/', trim( (string) $value ) ) as $origin ) {
			if ( preg_match( '#^https://[a-z0-9.-]+(:[0-9]+)?$#', $origin ) || preg_match( '#^http://(localhost|127\.0\.0\.1)(:[0-9]+)?$#', $origin ) ) {
				$out[] = $origin;
			} elseif ( '' !== $origin ) {
				add_settings_error( 'opensheaf_manager', 'opensheaf_manager', 'Not an origin (https://host, with no path): ' . esc_html( $origin ) );
			}
		}
		return $out ? implode( ' ', $out ) : Opensheaf_Plugin::DEFAULT_MANAGER;
	}

	public function clean_dir( $value ) {
		$value = rtrim( trim( (string) $value ), '/' );
		if ( '' !== $value && '/' !== $value[0] ) {
			add_settings_error( 'opensheaf_data_dir', 'opensheaf_data_dir', 'The data folder is an absolute path.' );
			return get_option( 'opensheaf_data_dir', '' );
		}
		return $value;
	}

	public function notices() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$problem = $this->problem();
		if ( $problem ) {
			printf(
				'<div class="notice notice-warning"><p><strong>OpenSheaf:</strong> %s <a href="%s">Settings</a></p></div>',
				esc_html( $problem ),
				esc_url( admin_url( 'options-general.php?page=opensheaf' ) )
			);
		}
	}

	private function problem() {
		$dir = $this->plugin->dir_problem();
		if ( null !== $dir ) {
			return $dir;
		}
		if ( ! $this->plugin->store()->ready() ) {
			return 'The data folder ' . $this->plugin->data_dir() . ' does not exist and could not be made.';
		}
		$path = $this->plugin->path_problem();
		if ( $path ) {
			return $path . ' The archive is not served meanwhile.';
		}
		if ( ! class_exists( 'Normalizer' ) ) {
			return 'PHP lacks the intl extension here: files whose names are not plain ASCII cannot be checked to be in NFC, and are refused. Ask the host to enable intl.';
		}
		$stuck = $this->plugin->store()->stuck();
		if ( $stuck ) {
			return 'The operation ' . $stuck['id'] . ' was stopped half way and cannot be finished (' . $stuck['error'] . '); the archive answers 503 until the data folder is repaired by hand.';
		}
		if ( '' === (string) get_option( 'permalink_structure' ) && ! $this->nginx() ) {
			return 'With plain permalinks, Apache never passes the archive\'s addresses to WordPress; choose another permalink structure.';
		}
		return null;
	}

	private function nginx() {
		return isset( $_SERVER['SERVER_SOFTWARE'] ) && false !== stripos( (string) $_SERVER['SERVER_SOFTWARE'], 'nginx' ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
	}

	public function page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$plugin = $this->plugin;
		$store  = $plugin->store();
		if ( '' !== $plugin->data_dir() && ! $plugin->inside_web_root() && ! $store->ready() ) {
			$error = $store->ensure();
		}
		// The folder looked for over HTTP once, when chosen or changed.
		$check = get_option( 'opensheaf_dir_check' );
		if ( '' !== $plugin->data_dir() && ! $plugin->inside_web_root() && is_dir( $plugin->data_dir() )
			&& ! ( is_array( $check ) && isset( $check['dir'] ) && $check['dir'] === $plugin->data_dir() ) ) {
			$check = $plugin->check_dir_over_http();
		}
		$ready  = null === $plugin->dir_problem() && $store->ready();
		$fixed  = array(
			'opensheaf_data_dir' => defined( 'OPENSHEAF_DATA_DIR' ),
			'opensheaf_path'     => defined( 'OPENSHEAF_PATH' ),
			'opensheaf_manager'  => defined( 'OPENSHEAF_MANAGER' ),
		);
		// The Manager finds the plugin's routes from the site's address.
		$connect = add_query_arg( 'wordpress', rawurlencode( home_url( '/' ) ), $plugin->manager_origins()[0] . '/' );
		?>
		<div class="wrap">
			<h1>OpenSheaf</h1>
			<p>This site hosts an <a href="https://opensheaf.org/">OpenSheaf</a> archive, written by the OpenSheaf Manager. The keys that sign its versions never reach this site.</p>

			<h2>State</h2>
			<table class="widefat striped" style="max-width:60em">
				<tr><th>Archive address</th><td><code><?php echo esc_html( $plugin->public_url() ); ?></code></td></tr>
				<tr><th>Data folder</th><td><?php echo '' === $plugin->data_dir() ? 'none chosen' : '<code>' . esc_html( $plugin->data_dir() ) . '</code>'; ?>
					<?php echo $ready ? '' : '<br><strong>' . esc_html( isset( $error ) && $error ? $error : (string) $plugin->dir_problem() ) . '</strong>'; ?>
					<?php if ( is_array( $check ) && isset( $check['dir'] ) && $check['dir'] === $plugin->data_dir() && empty( $check['served'] ) ) : ?>
					<br>Not served at the <?php echo (int) $check['tried']; ?> addresses of this site where it could be. A folder inside another site's web root cannot be seen from here: there its files could be read, though never run.
					<?php endif; ?></td></tr>
				<?php if ( $ready ) : ?>
				<tr><th>Revision</th><td><?php echo (int) $store->revision(); ?></td></tr>
				<tr><th>Storage root</th><td><?php $root = $store->storage_root(); echo null === $root ? 'none: <code>opensheaf.json</code> is missing or names no valid <code>storageRoot</code>, so no file runs scripts' : '<code>' . esc_html( $root . '/' ) . '</code>'; ?></td></tr>
				<?php endif; ?>
			</table>

			<h2>Writing the archive</h2>
			<p>The Manager writes as a user of its own, with the role <em>OpenSheaf Manager</em>, through an application password made for it. Make such a user (Users, Add New, role OpenSheaf Manager), log in to this site as it, then
				<a class="button" href="<?php echo esc_url( $connect ); ?>">connect the Manager</a>.</p>

			<form method="post" action="options.php">
				<?php settings_fields( 'opensheaf' ); ?>
				<h2>Settings</h2>
				<table class="form-table">
					<tr><th><label for="opensheaf_path">Path of the archive</label></th>
						<td><code><?php echo esc_html( home_url( '/' ) ); ?></code><input name="opensheaf_path" id="opensheaf_path" value="<?php echo esc_attr( $plugin->url_path() ); ?>" <?php disabled( $fixed['opensheaf_path'] ); ?>><code>/</code>
						<p class="description">The base URL of the archive. Landing pages keep their addresses for ever: choose it once.</p></td></tr>
					<tr><th><label for="opensheaf_manager">Manager</label></th>
						<td><input class="regular-text" name="opensheaf_manager" id="opensheaf_manager" value="<?php echo esc_attr( implode( ' ', $plugin->manager_origins() ) ); ?>" <?php disabled( $fixed['opensheaf_manager'] ); ?>>
						<p class="description">The origins that may write the archive from a browser, separated by spaces.</p></td></tr>
					<tr><th><label for="opensheaf_data_dir">Data folder</label></th>
						<td><input class="regular-text" name="opensheaf_data_dir" id="opensheaf_data_dir" value="<?php echo esc_attr( (string) get_option( 'opensheaf_data_dir', '' ) ); ?>" placeholder="/home/you/opensheaf-data" <?php disabled( $fixed['opensheaf_data_dir'] ); ?>>
						<p class="description">An absolute path outside every web root: not inside this site's folder, nor inside another site's (on shared hosting, a second domain's folder often sits inside the main one's). It is looked for over HTTP once saved.</p></td></tr>
				</table>
				<?php submit_button(); ?>
			</form>
		</div>
		<?php
	}
}
