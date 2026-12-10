<?php
/**
 * Plugin Name: RSVP Events
 * Description: Create theme-aware event displays, recurring event series, and RSVP forms on WordPress posts.
 * Version: 0.3.15
 * Requires at least: 6.3
 * Requires PHP: 7.4
 * Author: HDY Haus
 * Author URI: https://hdyhaus.com/wp-plugins/rsvp-events
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: rsvp-events
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'RSVPE_VERSION', '0.3.15' );
define( 'RSVPE_FILE', __FILE__ );
define( 'RSVPE_DIR', plugin_dir_path( __FILE__ ) );
define( 'RSVPE_URL', plugin_dir_url( __FILE__ ) );

require_once RSVPE_DIR . 'includes/class-rsvpe-plugin.php';

register_activation_hook( __FILE__, array( 'RSVPE_Plugin', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'RSVPE_Plugin', 'deactivate' ) );

RSVPE_Plugin::instance();
