<?php
/**
 * Runs when the plugin is deleted.
 *
 * @package WPRAG
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

// The plugin is not loaded here: this gives the constants and the autoloader.
require_once __DIR__ . '/wp-rag-chatbot.php';

WPRAG\Uninstaller::run();
