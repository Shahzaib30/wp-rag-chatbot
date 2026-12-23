<?php
/**
 * PHPUnit bootstrap: loads the WordPress test library with the plugin active.
 *
 * @package WPRAG
 */

$wprag_tests_dir = getenv( 'WP_TESTS_DIR' );

// The name belongs to the WordPress test library.
// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound
define( 'WP_TESTS_PHPUNIT_POLYFILLS_PATH', dirname( __DIR__ ) . '/vendor/yoast/phpunit-polyfills' );

require_once $wprag_tests_dir . '/includes/functions.php';

tests_add_filter(
	'muplugins_loaded',
	static function () {
		require dirname( __DIR__ ) . '/wp-rag-chatbot.php';
	}
);

require $wprag_tests_dir . '/includes/bootstrap.php';
require __DIR__ . '/class-wprag-testcase.php';
