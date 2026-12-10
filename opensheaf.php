<?php
/**
 * Plugin Name:       OpenSheaf
 * Plugin URI:        https://github.com/opensheaf/wordpress
 * Description:       Hosts an OpenSheaf archive of papers on this site, written by the OpenSheaf Manager, whose keys never reach the site.
 * Version:           0.1.0
 * Requires at least: 6.3
 * Requires PHP:      7.4
 * Author:            OpenSheaf
 * Author URI:        https://opensheaf.org/
 * License:           GPL-3.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-3.0.html
 * Text Domain:       opensheaf
 */

defined( 'ABSPATH' ) || exit;

define( 'OPENSHEAF_PLUGIN_VERSION', '0.1.0' );

require_once __DIR__ . '/includes/class-paths.php';
require_once __DIR__ . '/includes/class-store.php';
require_once __DIR__ . '/includes/class-handler.php';
require_once __DIR__ . '/includes/class-rest.php';
require_once __DIR__ . '/includes/class-auth.php';
require_once __DIR__ . '/includes/class-settings.php';
require_once __DIR__ . '/includes/class-plugin.php';

Opensheaf_Plugin::boot( __FILE__ );
