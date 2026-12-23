<?php
/**
 * Plugin start-up.
 *
 * @package WPRAG
 */

namespace WPRAG;

defined( 'ABSPATH' ) || exit;

/**
 * Wires the plugin into WordPress.
 */
final class Plugin {

	/**
	 * Runs on plugins_loaded. Hooks are registered here.
	 */
	public static function boot(): void {
		Schema::maybe_upgrade();
		Admin::register();
		Rest::register();
		Leads::register();
		Widget::register();
		Post_Watcher::register();
		Indexer::register();
	}
}
