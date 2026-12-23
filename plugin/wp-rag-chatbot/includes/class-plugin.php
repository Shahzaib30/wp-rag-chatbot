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
		Privacy::register();
		// Absent from a WordPress.org build, which may not update itself.
		if ( class_exists( Updater::class ) ) {
			Updater::register();
		}
		register_deactivation_hook( WPRAG_FILE, array( self::class, 'deactivate' ) );
	}

	/**
	 * Clears the cron events, on every site when the plugin is deactivated for the network.
	 *
	 * @param bool $network_wide Whether it is.
	 */
	public static function deactivate( $network_wide ): void {
		if ( $network_wide ) {
			Uninstaller::for_each_site( array( Uninstaller::class, 'clear_events' ) );
		} else {
			Uninstaller::clear_events();
		}
	}
}
