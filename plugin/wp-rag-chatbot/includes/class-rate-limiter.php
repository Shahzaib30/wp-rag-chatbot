<?php
/**
 * Rate limits.
 *
 * @package WPRAG
 */

namespace WPRAG;

defined( 'ABSPATH' ) || exit;

/**
 * Counts requests in fixed windows, in the rate table.
 */
final class Rate_Limiter {

	/**
	 * Counts one request and tells whether it is within the limit. A refused request counts too.
	 *
	 * One statement adds and hands back the new count, through LAST_INSERT_ID(), so that requests
	 * running at the same time cannot read each other's count.
	 *
	 * @param string $bucket         What is being counted.
	 * @param int    $limit          The most requests in one window.
	 * @param int    $window_seconds The window's length.
	 * @return bool False also when the count could not be written.
	 */
	public static function hit( string $bucket, int $limit, int $window_seconds ): bool {
		global $wpdb;

		$now = time();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- A counter in the plugin's own table.
		$written = $wpdb->query(
			$wpdb->prepare(
				'INSERT INTO %i (bucket, window_start, hits) VALUES (%s, %d, LAST_INSERT_ID(1))
				ON DUPLICATE KEY UPDATE hits = LAST_INSERT_ID(hits + 1)',
				Schema::table( 'rate' ),
				hash( 'sha256', $bucket ),
				$now - $now % $window_seconds
			)
		);

		$count = (int) $wpdb->insert_id;

		return false !== $written && $count > 0 && $count <= $limit;
	}

	/**
	 * Returns the seconds until the current window ends.
	 *
	 * @param int $window_seconds The window's length.
	 */
	public static function retry_after( int $window_seconds ): int {
		return $window_seconds - time() % $window_seconds;
	}

	/**
	 * Deletes windows that started more than two days ago.
	 */
	public static function purge(): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Cleaning the plugin's own table.
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE window_start < %d', Schema::table( 'rate' ), time() - 2 * DAY_IN_SECONDS ) );
	}
}
