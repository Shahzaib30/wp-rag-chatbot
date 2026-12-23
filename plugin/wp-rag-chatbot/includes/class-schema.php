<?php
/**
 * The plugin's database tables.
 *
 * @package WPRAG
 */

namespace WPRAG;

defined( 'ABSPATH' ) || exit;

/**
 * Creates, upgrades and drops the tables of the current site.
 */
final class Schema {

	/**
	 * Raise this whenever a table definition changes.
	 */
	public const DB_VERSION = 2;

	private const VERSION_OPTION = 'wprag_db_version';

	public const TABLES = array( 'queue', 'rate', 'erasures' );

	/**
	 * Returns a table's name with the site's prefix.
	 *
	 * @param string $name One of queue, rate or erasures.
	 */
	public static function table( string $name ): string {
		global $wpdb;

		return $wpdb->prefix . 'wprag_' . $name;
	}

	/**
	 * Installs the tables when the stored version differs, which covers updates and new network sites.
	 */
	public static function maybe_upgrade(): void {
		if ( (int) get_option( self::VERSION_OPTION ) !== self::DB_VERSION ) {
			self::install();
		}
	}

	/**
	 * Creates or updates the tables. Safe to run again.
	 */
	public static function install(): void {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$queue    = self::table( 'queue' );
		$rate     = self::table( 'rate' );
		$erasures = self::table( 'erasures' );
		$options  = 'ENGINE=InnoDB ' . $wpdb->get_charset_collate();

		// dbDelta() parses these: one column per line, and two spaces after PRIMARY KEY.
		dbDelta(
			"CREATE TABLE {$queue} (
				post_id bigint(20) unsigned NOT NULL,
				action varchar(10) NOT NULL,
				status varchar(10) NOT NULL,
				attempts tinyint(3) unsigned NOT NULL DEFAULT 0,
				next_attempt_at datetime NOT NULL,
				last_error varchar(255) NOT NULL DEFAULT '',
				updated_at datetime NOT NULL,
				version bigint(20) unsigned NOT NULL DEFAULT 0,
				PRIMARY KEY  (post_id),
				KEY status_next_attempt (status,next_attempt_at)
			) {$options};
			CREATE TABLE {$rate} (
				bucket char(64) NOT NULL,
				window_start int(10) unsigned NOT NULL,
				hits int(10) unsigned NOT NULL,
				PRIMARY KEY  (bucket,window_start)
			) {$options};
			CREATE TABLE {$erasures} (
				conversation_id char(36) NOT NULL,
				attempts tinyint(3) unsigned NOT NULL DEFAULT 0,
				next_attempt_at datetime NOT NULL,
				created_at datetime NOT NULL,
				PRIMARY KEY  (conversation_id)
			) {$options};"
		);

		// Record the version only for a complete install, so that maybe_upgrade() retries a failed one.
		if ( self::tables_exist() ) {
			update_option( self::VERSION_OPTION, self::DB_VERSION );
		} else {
			delete_option( self::VERSION_OPTION );
		}
	}

	/**
	 * Drops the tables and forgets the installed version.
	 */
	public static function drop(): void {
		global $wpdb;

		foreach ( self::TABLES as $name ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Removing the plugin's own tables.
			$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', self::table( $name ) ) );
		}

		delete_option( self::VERSION_OPTION );
	}

	/**
	 * Whether every table of the current site is there.
	 */
	private static function tables_exist(): bool {
		global $wpdb;

		foreach ( self::TABLES as $name ) {
			$table = self::table( $name );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- A cached answer could be stale.
			if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) !== $table ) {
				return false;
			}
		}

		return true;
	}
}
