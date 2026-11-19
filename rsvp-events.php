<?php
/**
 * Plugin Name: RSVP Events
 * Description: Publish events as WordPress posts and collect RSVPs with calendars, guest limits, recurring events, and manual confirmations.
 * Version: 0.1.0
 * Requires at least: 6.2
 * Requires PHP: 7.4
 * Author: RSVP Events
 * Text Domain: rsvp-events
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'RSVPE_VERSION', '0.1.0' );
define( 'RSVPE_FILE', __FILE__ );
define( 'RSVPE_DIR', plugin_dir_path( __FILE__ ) );
define( 'RSVPE_URL', plugin_dir_url( __FILE__ ) );

require_once RSVPE_DIR . 'includes/class-rsvpe-plugin.php';

register_activation_hook( __FILE__, array( 'RSVPE_Plugin', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'RSVPE_Plugin', 'deactivate' ) );

RSVPE_Plugin::instance();
