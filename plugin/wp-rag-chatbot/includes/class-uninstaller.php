<?php
/**
 * What deactivating and uninstalling remove.
 *
 * @package WPRAG
 */

namespace WPRAG;

defined( 'ABSPATH' ) || exit;

/**
 * Clears the cron events, and on uninstall the data of each site whose owner asked for that.
 */
final class Uninstaller {

	/**
	 * How long uninstalling waits for the backend, in seconds.
	 */
	private const TIMEOUT = 5;

	/**
	 * How many leads are read at a time.
	 */
	private const BATCH = 200;

	private const OPTIONS = array( 'wprag_settings', 'wprag_api_key', 'wprag_db_version', 'wprag_full_run', 'wprag_index_lock', 'wprag_last_index_error' );

	/**
	 * Uninstalls on every site.
	 */
	public static function run(): void {
		self::for_each_site(
			static function (): void {
				self::clear_events();
				if ( Options::get( 'delete_on_uninstall' ) ) {
					self::delete_data();
				}
			}
		);
		// Only a cache, so it goes either way. Named here: the updater may be left out of a build.
		delete_site_transient( 'wprag_update_manifest' );
	}

	/**
	 * Clears the current site's cron events and the index lock.
	 */
	public static function clear_events(): void {
		Indexer::unschedule();
		wp_unschedule_hook( 'wprag_daily' );
		delete_option( 'wprag_index_lock' );
	}

	/**
	 * Calls a function on every site of a network, or once without one.
	 *
	 * @param callable $task What to do on the current site.
	 */
	public static function for_each_site( callable $task ): void {
		if ( ! is_multisite() ) {
			$task();
			return;
		}

		foreach ( get_sites(
			array(
				'number' => 0,
				'fields' => 'ids',
			)
		) as $site ) {
			switch_to_blog( $site );
			try {
				$task();
			} finally {
				restore_current_blog();
			}
		}
	}

	/**
	 * Removes everything the plugin stored for the current site.
	 */
	private static function delete_data(): void {
		// Best effort, while the address and key are still here: an error changes nothing.
		$client = Client::from_options();
		if ( $client instanceof Client ) {
			$client->delete_site_data( self::TIMEOUT );
		}

		do {
			$ids     = get_posts(
				array(
					'post_type'   => Leads::POST_TYPE,
					'post_status' => array_values( get_post_stati() ),
					'numberposts' => self::BATCH,
					'fields'      => 'ids',
				)
			);
			$deleted = 0;
			foreach ( $ids as $id ) {
				$deleted += wp_delete_post( $id, true ) ? 1 : 0;
			}
			// Stops too when nothing can be deleted.
		} while ( $deleted > 0 );

		foreach ( self::OPTIONS as $option ) {
			delete_option( $option );
		}

		Schema::drop();
	}
}
