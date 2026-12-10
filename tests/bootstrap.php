<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$tests_dir = getenv( 'WP_TESTS_DIR' ) ?: '/tmp/wordpress-tests-lib';
if ( file_exists( dirname( __DIR__ ) . '/vendor/autoload.php' ) ) {
	require_once dirname( __DIR__ ) . '/vendor/autoload.php';
}
require_once $tests_dir . '/includes/functions.php';

tests_add_filter( 'muplugins_loaded', function() {
	require dirname( __DIR__ ) . '/rsvp-events.php';
} );

require $tests_dir . '/includes/bootstrap.php';
