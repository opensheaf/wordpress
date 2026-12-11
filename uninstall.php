<?php
/**
 * Uninstalling removes the plugin's settings and roles. The archive is
 * kept: its data folder is left where it is, to be removed by hand.
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

require_once __DIR__ . '/includes/class-paths.php';
require_once __DIR__ . '/includes/class-store.php';
require_once __DIR__ . '/includes/class-handler.php';
require_once __DIR__ . '/includes/class-rest.php';
require_once __DIR__ . '/includes/class-auth.php';
require_once __DIR__ . '/includes/class-plugin.php';

Opensheaf_Auth::revoke_all();
Opensheaf_Auth::remove_roles();
delete_option( 'opensheaf_path' );
delete_option( 'opensheaf_manager' );
delete_option( 'opensheaf_data_dir' );
