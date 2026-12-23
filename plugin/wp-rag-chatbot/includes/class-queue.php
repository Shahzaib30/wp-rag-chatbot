<?php
/**
 * The queue of posts to send to, or remove from, the index.
 *
 * @package WPRAG
 */

namespace WPRAG;

defined( 'ABSPATH' ) || exit;

// The plugin's own table: it has no core API, and a cached row would defeat the version check.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

/**
 * One row per post. Times are UTC.
 *
 * Every write that queues a row gives it a new random version. The sender passes back the rows as due()
 * returned them, and only a row whose version is unchanged is marked, so a post queued again while its
 * batch was in flight stays queued.
 *
 * An upsert can end up failed. A delete never does: content that may no longer be shown has to leave the index.
 */
final class Queue {

	/**
	 * Seconds to wait after the first, second, third and fourth failure. The fifth is final for an upsert;
	 * a delete goes on at the last delay, and counts as stuck.
	 */
	private const DELAYS = array( 60, 300, 1800, 7200 );

	/**
	 * The most the attempts column holds.
	 */
	private const MAX_ATTEMPTS = 255;

	/**
	 * Queues a post, replacing whatever was queued for it.
	 *
	 * @param int    $post_id The post.
	 * @param string $action  Either upsert or delete.
	 */
	public static function enqueue( int $post_id, string $action ): void {
		global $wpdb;

		$now     = self::now();
		$version = self::new_version();

		$wpdb->query(
			$wpdb->prepare(
				"INSERT INTO %i (post_id, action, status, attempts, next_attempt_at, last_error, updated_at, version)
				VALUES (%d, %s, 'pending', 0, %s, '', %s, %d)
				ON DUPLICATE KEY UPDATE action = %s, status = 'pending', attempts = 0, next_attempt_at = %s, last_error = '', updated_at = %s, version = %d",
				Schema::table( 'queue' ),
				$post_id,
				$action,
				$now,
				$now,
				$version,
				$action,
				$now,
				$now,
				$version
			)
		);

		Indexer::schedule();
	}

	/**
	 * Queues an upsert for every published, password-free post of the given types that are public.
	 *
	 * @param string[] $post_types Post type names.
	 * @return int|false The number of posts, or false when the database failed: some or all are not queued.
	 */
	public static function enqueue_all( array $post_types ): int|false {
		global $wpdb;

		$where = self::indexable_where( $post_types );
		if ( null === $where ) {
			return 0;
		}

		$now      = self::now();
		$version  = self::new_version();
		$inserted = $wpdb->query(
			$wpdb->prepare(
				"INSERT INTO %i (post_id, action, status, attempts, next_attempt_at, last_error, updated_at, version)
				SELECT ID, 'upsert', 'pending', 0, %s, '', %s, %d FROM %i WHERE {$where}" // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Prepared in indexable_where().
				. " ON DUPLICATE KEY UPDATE action = 'upsert', status = 'pending', attempts = 0, next_attempt_at = %s, last_error = '', updated_at = %s, version = %d",
				Schema::table( 'queue' ),
				$now,
				$now,
				$version,
				$wpdb->posts,
				$now,
				$now,
				$version
			)
		);
		if ( false === $inserted ) {
			return false;
		}

		Indexer::schedule();

		// Affected rows would count an overwritten row twice.
		$count = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE {$where}", $wpdb->posts ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Prepared in indexable_where().

		return null === $count ? false : (int) $count;
	}

	/**
	 * Whether any post that may be in the index has no upsert row, whatever other rows there are.
	 *
	 * @param string[] $post_types Post type names.
	 * @return bool|null Null when the database failed.
	 */
	public static function lacks_posts( array $post_types ): ?bool {
		global $wpdb;

		$where = self::indexable_where( $post_types );
		if ( null === $where ) {
			return false;
		}

		$missing = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM %i AS p LEFT JOIN %i AS q ON q.post_id = p.ID AND q.action = 'upsert' WHERE q.post_id IS NULL AND {$where}", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Prepared in indexable_where().
				$wpdb->posts,
				Schema::table( 'queue' )
			)
		);

		return null === $missing ? null : (int) $missing > 0;
	}

	/**
	 * The prepared condition for posts that may be in the index.
	 *
	 * @param string[] $post_types Post type names.
	 * @return string|null Null when none of the types is public.
	 */
	private static function indexable_where( array $post_types ): ?string {
		global $wpdb;

		$types = array_values( array_intersect( $post_types, Post_Watcher::public_types() ) );
		if ( array() === $types ) {
			return null;
		}

		$placeholders = implode( ', ', array_fill( 0, count( $types ), '%s' ) );

		return $wpdb->prepare( "post_status = 'publish' AND LENGTH( post_password ) = 0 AND post_type IN ( {$placeholders} )", $types ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Only %s placeholders.
	}

	/**
	 * Turns every queued post of the given types into a pending delete, in one statement.
	 *
	 * @param string[] $post_types Post type names.
	 */
	public static function delete_types( array $post_types ): void {
		global $wpdb;

		if ( array() === $post_types ) {
			return;
		}

		$now          = self::now();
		$placeholders = implode( ', ', array_fill( 0, count( $post_types ), '%s' ) );

		// phpcs:disable WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- The sniff cannot count an array of replacements.
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE %i AS q INNER JOIN %i AS p ON p.ID = q.post_id
				SET q.action = 'delete', q.status = 'pending', q.attempts = 0, q.next_attempt_at = %s, q.last_error = '', q.updated_at = %s, q.version = %d
				WHERE p.post_type IN ( {$placeholders} )", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Only %s placeholders.
				array_merge( array( Schema::table( 'queue' ), $wpdb->posts, $now, $now, self::new_version() ), array_values( $post_types ) )
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

		Indexer::schedule();
	}

	/**
	 * Turns every upsert whose post may not be in the index into a pending delete, in one statement. It
	 * catches changes made without the hooks: while the plugin was off, or straight in the database.
	 *
	 * @return int|false The number of rows changed, or false when the database failed.
	 */
	public static function reconcile(): int|false {
		global $wpdb;

		$types = array_values( array_intersect( (array) Options::get( 'post_types' ), Post_Watcher::public_types() ) );
		// NOT IN needs a member, and no post has the empty type.
		$types        = array() === $types ? array( '' ) : $types;
		$now          = self::now();
		$placeholders = implode( ', ', array_fill( 0, count( $types ), '%s' ) );

		// LENGTH(), because MySQL takes a password of spaces to equal ''.
		// phpcs:disable WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- The sniff cannot count an array of replacements.
		$changed = $wpdb->query(
			$wpdb->prepare(
				"UPDATE %i AS q LEFT JOIN %i AS p ON p.ID = q.post_id
				SET q.action = 'delete', q.status = 'pending', q.attempts = 0, q.next_attempt_at = %s, q.last_error = '', q.updated_at = %s, q.version = %d
				WHERE q.action = 'upsert' AND ( p.ID IS NULL OR p.post_status <> 'publish' OR LENGTH( p.post_password ) > 0 OR p.post_type NOT IN ( {$placeholders} ) )", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Only %s placeholders.
				array_merge( array( Schema::table( 'queue' ), $wpdb->posts, $now, $now, self::new_version() ), $types )
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

		Indexer::schedule();

		return $changed;
	}

	/**
	 * Returns what is queued for a post: upsert, delete or null. Null too when the query fails, which
	 * $wpdb->last_error tells apart.
	 *
	 * @param int $post_id The post.
	 */
	public static function action( int $post_id ): ?string {
		global $wpdb;

		return $wpdb->get_var( $wpdb->prepare( 'SELECT action FROM %i WHERE post_id = %d', Schema::table( 'queue' ), $post_id ) );
	}

	/**
	 * Whether the queue holds a row for a post.
	 *
	 * @param int $post_id The post.
	 */
	public static function has( int $post_id ): bool {
		global $wpdb;

		return null !== $wpdb->get_var( $wpdb->prepare( 'SELECT post_id FROM %i WHERE post_id = %d', Schema::table( 'queue' ), $post_id ) );
	}

	/**
	 * Returns the pending rows whose time has come: deletes first, then the oldest.
	 *
	 * @param int $limit The most to return.
	 * @return object[] Rows with post_id, action, attempts, next_attempt_at, last_error and version, all strings.
	 */
	public static function due( int $limit = 20 ): array {
		global $wpdb;

		return $wpdb->get_results(
			$wpdb->prepare(
				"SELECT post_id, action, attempts, next_attempt_at, last_error, version FROM %i WHERE status = 'pending' AND next_attempt_at <= %s
				ORDER BY action = 'delete' DESC, updated_at, post_id LIMIT %d",
				Schema::table( 'queue' ),
				self::now(),
				$limit
			)
		);
	}

	/**
	 * Records that rows reached the backend: upserts are kept as sent, deletes are removed.
	 *
	 * @param object[] $rows Rows as due() returned them.
	 */
	public static function mark_sent( array $rows ): void {
		global $wpdb;

		foreach ( $rows as $row ) {
			if ( 'delete' === $row->action ) {
				$wpdb->delete( Schema::table( 'queue' ), self::unchanged( $row ), array( '%d', '%d' ) );
				continue;
			}

			self::change(
				$row,
				array(
					'status'     => 'sent',
					'attempts'   => 0,
					'last_error' => '',
					'updated_at' => self::now(),
				)
			);
		}
	}

	/**
	 * Records that the wprag_document filter keeps a post out of the index and that its delete was sent. The
	 * row stays an upsert, so that the next save or full run asks the filter again.
	 *
	 * @param object[] $rows Rows as due() returned them.
	 */
	public static function mark_skipped( array $rows ): void {
		foreach ( $rows as $row ) {
			self::change(
				$row,
				array(
					'status'     => 'skipped',
					'attempts'   => 0,
					'last_error' => '',
					'updated_at' => self::now(),
				)
			);
		}
	}

	/**
	 * Records a failure that may pass: each waits longer, and the fifth marks an upsert failed. A delete
	 * stays pending and is tried again for as long as it takes.
	 *
	 * @param object[] $rows  Rows as due() returned them.
	 * @param string   $error What went wrong, shown to administrators.
	 */
	public static function mark_retry( array $rows, string $error ): void {
		foreach ( $rows as $row ) {
			self::change( $row, self::after_failure( $row, $error ) + array( 'updated_at' => self::now() ) );
		}
	}

	/**
	 * Counts an attempt before it is made, for work that may end the process. Any outcome recorded later
	 * overwrites this, and without one it stands as a failure.
	 *
	 * @param object $row   A row as due() returned it. It is not changed, so it still counts the attempts before.
	 * @param string $error What to show if nothing else is recorded.
	 * @return int|false 1, 0 if the post was queued again since, or false when the database failed.
	 */
	public static function begin_attempt( object $row, string $error ): int|false {
		return self::change( $row, self::after_failure( $row, $error ) );
	}

	/**
	 * Puts a row back as due() returned it, if nothing was recorded since begin_attempt().
	 *
	 * @param object $row   The row.
	 * @param string $error The error given to begin_attempt().
	 */
	public static function undo_attempt( object $row, string $error ): void {
		self::change(
			$row,
			array(
				'status'          => 'pending',
				'attempts'        => (int) $row->attempts,
				'next_attempt_at' => $row->next_attempt_at,
				'last_error'      => $row->last_error,
			),
			array( 'last_error' => $error )
		);
	}

	/**
	 * What a row becomes after one more failure.
	 *
	 * @param object $row   A row as due() returned it.
	 * @param string $error What went wrong.
	 */
	private static function after_failure( object $row, string $error ): array {
		$attempts = min( (int) $row->attempts + 1, self::MAX_ATTEMPTS );
		$delay    = self::DELAYS[ min( $attempts, count( self::DELAYS ) ) - 1 ];

		return array(
			'status'          => 'delete' !== $row->action && $attempts > count( self::DELAYS ) ? 'failed' : 'pending',
			'attempts'        => $attempts,
			'next_attempt_at' => gmdate( 'Y-m-d H:i:s', time() + $delay ),
			'last_error'      => self::clip( $error ),
		);
	}

	/**
	 * Records a failure that retrying cannot fix. A delete is retried all the same.
	 *
	 * @param object $row   A row as due() returned it.
	 * @param string $error What went wrong, shown to administrators.
	 */
	public static function mark_failed( object $row, string $error ): void {
		if ( 'delete' === $row->action ) {
			self::mark_retry( array( $row ), $error );
			return;
		}

		self::change(
			$row,
			array(
				'status'     => 'failed',
				'last_error' => self::clip( $error ),
				'updated_at' => self::now(),
			)
		);
	}

	/**
	 * Makes failed rows pending again.
	 *
	 * @param int|null $post_id One post, or null for all.
	 * @return int The number of rows.
	 */
	public static function retry_failed( ?int $post_id = null ): int {
		global $wpdb;

		$now    = self::now();
		$values = array(
			'status'          => 'pending',
			'attempts'        => 0,
			'next_attempt_at' => $now,
			'last_error'      => '',
			'updated_at'      => $now,
			'version'         => self::new_version(),
		);
		$where  = array( 'status' => 'failed' );
		if ( null !== $post_id ) {
			$where['post_id'] = $post_id;
		}

		$changed = (int) $wpdb->update( Schema::table( 'queue' ), $values, $where );
		Indexer::schedule();

		return $changed;
	}

	/**
	 * Returns the number of rows in each status, and as stuck_deletes how many pending deletes have failed
	 * five times or more.
	 *
	 * @return array{pending: int, sent: int, failed: int, skipped: int, stuck_deletes: int}
	 */
	public static function counts(): array {
		global $wpdb;

		$counts = array(
			'pending' => 0,
			'sent'    => 0,
			'failed'  => 0,
			'skipped' => 0,
		);
		foreach ( $wpdb->get_results( $wpdb->prepare( 'SELECT status, COUNT(*) AS total FROM %i GROUP BY status', Schema::table( 'queue' ) ) ) as $row ) {
			$counts[ $row->status ] = (int) $row->total;
		}
		$counts['stuck_deletes'] = (int) $wpdb->get_var(
			$wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE action = 'delete' AND attempts > %d", Schema::table( 'queue' ), count( self::DELAYS ) )
		);

		return $counts;
	}

	/**
	 * Returns failed rows, the latest first.
	 *
	 * @param int $limit The most to return.
	 * @return object[] Rows with post_id, action, attempts, last_error and updated_at.
	 */
	public static function failed( int $limit = 50 ): array {
		global $wpdb;

		return $wpdb->get_results(
			$wpdb->prepare(
				"SELECT post_id, action, attempts, last_error, updated_at FROM %i WHERE status = 'failed' ORDER BY updated_at DESC, post_id LIMIT %d",
				Schema::table( 'queue' ),
				$limit
			)
		);
	}

	/**
	 * Returns the ids of every post that belongs in the index: every upsert, also a failed one, but not those
	 * the wprag_document filter skipped.
	 *
	 * @return string[]
	 */
	public static function valid_ids(): array {
		global $wpdb;

		return $wpdb->get_col( $wpdb->prepare( "SELECT post_id FROM %i WHERE action = 'upsert' AND status <> 'skipped' ORDER BY post_id", Schema::table( 'queue' ) ) );
	}

	/**
	 * Empties the queue.
	 */
	public static function forget_all(): void {
		global $wpdb;

		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', Schema::table( 'queue' ) ) );
	}

	/**
	 * Updates a row that has not been queued again since it was read.
	 *
	 * @param object $row    A row as due() returned it.
	 * @param array  $values New values by column.
	 * @param array  $also   More values the row must have, by column.
	 * @return int|false The number of rows changed, or false when the database failed.
	 */
	private static function change( object $row, array $values, array $also = array() ): int|false {
		global $wpdb;

		return $wpdb->update( Schema::table( 'queue' ), $values, self::unchanged( $row ) + $also, null, array( '%d', '%d', '%s' ) );
	}

	/**
	 * The condition that matches a row only while it is as it was read.
	 *
	 * @param object $row A row as due() returned it.
	 */
	private static function unchanged( object $row ): array {
		// Integers, not strings: MySQL compares a bigint with a string as a float, which is not exact.
		return array(
			'post_id' => (int) $row->post_id,
			'version' => (int) $row->version,
		);
	}

	/**
	 * A number no earlier write of a row will have had, even of a row since removed.
	 */
	private static function new_version(): int {
		return random_int( 1, PHP_INT_MAX );
	}

	/**
	 * Cuts an error message to the column's length.
	 *
	 * @param string $error The message.
	 */
	private static function clip( string $error ): string {
		return mb_substr( wp_check_invalid_utf8( $error, true ), 0, 255, 'UTF-8' );
	}

	/**
	 * The current time in UTC, as stored.
	 */
	private static function now(): string {
		return gmdate( 'Y-m-d H:i:s' );
	}
}
