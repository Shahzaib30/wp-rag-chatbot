<?php
/**
 * Sends the queue to the backend.
 *
 * @package WPRAG
 */

namespace WPRAG;

defined( 'ABSPATH' ) || exit;

/**
 * Sends one batch at a time, from the settings page or from WP-Cron. A lock keeps the two apart.
 */
final class Indexer {

	/**
	 * The cron event, and the name of its schedule.
	 */
	public const HOOK = 'wprag_index_tick';

	private const SCHEDULE = 'wprag_minute';

	/**
	 * The option that exists while a full run is open.
	 */
	public const RUN_OPTION = 'wprag_full_run';

	/**
	 * The option holding the code of a full run's end that failed for good.
	 */
	public const ERROR_OPTION = 'wprag_last_index_error';

	private const LOCK_OPTION = 'wprag_index_lock';

	/**
	 * After this many seconds without a sign of life a lock is taken over.
	 */
	private const LOCK_SECONDS = 300;

	/**
	 * After this many seconds a cron run starts no further batch.
	 */
	private const TICK_SECONDS = 20;

	private const BATCH_SIZE = 20;

	/**
	 * The most bytes in a request's body. The backend takes 5,000,000.
	 */
	private const MAX_BYTES = 4500000;

	/**
	 * The most ids the backend takes at the end of a full run.
	 */
	private const MAX_VALID_IDS = 50000;

	/**
	 * Errors that are about the documents sent, so that sending each alone finds the bad ones.
	 */
	private const REFUSALS = array( 'invalid_request', 'too_large', 'wprag_bad_request' );

	/**
	 * The time this process last wrote into the lock, or null when it does not hold it.
	 *
	 * @var int|null
	 */
	private static ?int $lock = null;

	/**
	 * The sites, by id, whose cron event is known to be scheduled.
	 *
	 * @var array<int, bool>
	 */
	private static array $scheduled = array();

	/**
	 * Registers the hooks.
	 */
	public static function register(): void {
		add_filter( 'cron_schedules', array( self::class, 'add_schedule' ) ); // phpcs:ignore WordPress.WP.CronInterval.CronSchedulesInterval -- One minute, only while there is work.
		add_action( self::HOOK, array( self::class, 'tick' ) );
		register_deactivation_hook( WPRAG_FILE, array( self::class, 'unschedule' ) );
	}

	/**
	 * Adds the one-minute schedule.
	 *
	 * @param array $schedules The schedules by name.
	 */
	public static function add_schedule( array $schedules ): array {
		$schedules[ self::SCHEDULE ] = array(
			'interval' => MINUTE_IN_SECONDS,
			'display'  => __( 'Every minute', 'wp-rag-chatbot' ),
		);

		return $schedules;
	}

	/**
	 * Makes sure the cron event is scheduled. Looks only once per request, as every queued post calls it.
	 */
	public static function schedule(): void {
		$site = get_current_blog_id();
		if ( ! empty( self::$scheduled[ $site ] ) ) {
			return;
		}

		// While the plugin is being activated, register() has not run.
		add_filter( 'cron_schedules', array( self::class, 'add_schedule' ) ); // phpcs:ignore WordPress.WP.CronInterval.CronSchedulesInterval -- As above.
		self::$scheduled[ $site ] = wp_next_scheduled( self::HOOK ) || wp_schedule_event( time() + MINUTE_IN_SECONDS, self::SCHEDULE, self::HOOK );
	}

	/**
	 * Removes the cron event.
	 */
	public static function unschedule(): void {
		wp_clear_scheduled_hook( self::HOOK );
		unset( self::$scheduled[ get_current_blog_id() ] );
	}

	/**
	 * The cron event: sends batches for a while, and removes the event once there is no more work.
	 */
	public static function tick(): void {
		$end = time() + self::TICK_SECONDS;
		do {
			$result = self::run_batch();
		} while ( null === $result['error'] && time() < $end && array() !== Queue::due( 1 ) );

		if ( self::has_work() ) {
			return;
		}

		self::unschedule();
		// A post queued just before that relied on the event.
		if ( self::has_work() ) {
			self::schedule();
		}
	}

	/**
	 * Queues every post of the selected types. When all are sent, the backend is told to drop the rest.
	 *
	 * @return int The number of posts.
	 */
	public static function start_full_run(): int {
		global $wpdb;

		Queue::reconcile();
		$count = Queue::enqueue_all( (array) Options::get( 'post_types' ) );
		if ( 0 === $count && '' !== $wpdb->last_error ) {
			// Not known to be none, and a run of no posts may empty the index.
			return 0;
		}

		delete_option( self::ERROR_OPTION );
		update_option(
			self::RUN_OPTION,
			array(
				'started' => time(),
				'queued'  => $count,
			),
			false
		);
		self::schedule();

		return $count;
	}

	/**
	 * Sends the next batch, and ends the full run if that was the last one.
	 *
	 * @return array{sent: int, failed: int, remaining: int, error: ?string} Error is a code: locked, or why
	 *                                                                      the backend took nothing.
	 */
	public static function run_batch(): array {
		$result = self::result( 0, 0, 'locked' );

		if ( self::take_lock() ) {
			try {
				$result = self::send_due();
			} finally {
				self::release_lock();
			}
			self::maybe_finish_run();
		}

		$result['remaining'] = Queue::counts()['pending'];

		return $result;
	}

	/**
	 * Ends an open full run once nothing is pending, by sending the ids to keep.
	 */
	public static function maybe_finish_run(): void {
		$run = get_option( self::RUN_OPTION );
		if ( ! is_array( $run ) || Queue::counts()['pending'] > 0 ) {
			return;
		}

		// A post sent by another process after the ids are read would be dropped as unlisted.
		if ( ! self::take_lock() ) {
			return;
		}
		try {
			self::finish_run( $run );
		} finally {
			self::release_lock();
		}
	}

	/**
	 * Sends the ids to keep.
	 *
	 * @param array $run The open run, as start_full_run() stored it.
	 */
	private static function finish_run( array $run ): void {
		global $wpdb;

		$ids = Queue::valid_ids();
		if ( '' !== $wpdb->last_error ) {
			return;
		}

		// An empty list empties the site's index, so it has to be certain that there is nothing to keep.
		$unsafe = array() === $ids && 0 !== ( $run['queued'] ?? null );
		if ( ! $unsafe && count( $ids ) <= self::MAX_VALID_IDS ) {
			$client   = Client::from_options();
			$response = is_wp_error( $client ) ? $client : $client->finish( $ids );
			if ( is_wp_error( $response ) ) {
				if ( Client::is_retryable( $response ) ) {
					return;
				}
				update_option( self::ERROR_OPTION, $response->get_error_code(), false );
			}
		}

		delete_option( self::RUN_OPTION );
	}

	/**
	 * Builds and sends the rows that are due, as many as fit into one request.
	 */
	private static function send_due(): array {
		$client = Client::from_options();
		if ( is_wp_error( $client ) ) {
			return self::result( 0, 0, $client->get_error_code() );
		}

		$items  = array();
		$failed = 0;
		$total  = strlen( '{"documents":[]}' );

		foreach ( Queue::due( self::BATCH_SIZE ) as $row ) {
			if ( ! self::renew_lock() ) {
				return self::result( 0, $failed, 'locked' );
			}

			try {
				$item = self::item( $row );
			} catch ( \Throwable $e ) {
				Queue::mark_failed( $row, 'render_failed' );
				++$failed;
				continue;
			}

			// Encoded as the client does it.
			$json = json_encode( $item['document'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- See Client::request().
			$size = strlen( (string) $json ) + 1;
			if ( false === $json || $size + strlen( '{"documents":[]}' ) > self::MAX_BYTES ) {
				Queue::mark_failed( $item['row'], false === $json ? 'wprag_bad_request' : 'too_large' );
				++$failed;
				continue;
			}
			if ( $total + $size > self::MAX_BYTES ) {
				break;
			}

			$items[] = $item;
			$total  += $size;
		}//end foreach

		$result            = array() === $items ? self::result( 0, 0 ) : self::send( $client, $items );
		$result['failed'] += $failed;

		return $result;
	}

	/**
	 * Makes what a row calls for now: its post's document, or a delete if the post may not be indexed.
	 *
	 * @param object $row A row as Queue::due() returned it.
	 * @return array{row: object, document: array}
	 */
	private static function item( object $row ): array {
		$post     = 'upsert' === $row->action ? get_post( (int) $row->post_id ) : null;
		$document = $post ? Document::build( $post ) : null;

		return null === $document ? self::delete_item( $row ) : array(
			'row'      => $row,
			'document' => $document,
		);
	}

	/**
	 * Makes a delete, whatever the row says. The queue then drops the row once it is sent, and never gives up on it.
	 *
	 * @param object $row A row as Queue::due() returned it.
	 * @return array{row: object, document: array}
	 */
	private static function delete_item( object $row ): array {
		$row         = clone $row;
		$row->action = 'delete';

		return array(
			'row'      => $row,
			'document' => array(
				'id'     => (string) $row->post_id,
				'action' => 'delete',
			),
		);
	}

	/**
	 * Turns an upsert into a delete if its post was withdrawn while the batch was being made or sent.
	 *
	 * @param array $item An item.
	 */
	private static function recheck( array $item ): array {
		if ( 'upsert' !== $item['row']->action ) {
			return $item;
		}

		// Another process may have saved it.
		wp_cache_delete( (int) $item['row']->post_id, 'posts' );
		$post = get_post( (int) $item['row']->post_id );

		return $post && Post_Watcher::is_indexable( $post ) ? $item : self::delete_item( $item['row'] );
	}

	/**
	 * Sends items in one request and records what became of each.
	 *
	 * @param Client $client The client.
	 * @param array  $items  Items, at least one.
	 */
	private static function send( Client $client, array $items ): array {
		if ( ! self::renew_lock() ) {
			return self::result( 0, 0, 'locked' );
		}

		$items    = array_map( array( self::class, 'recheck' ), $items );
		$rows     = array_column( $items, 'row' );
		$response = $client->ingest( array_column( $items, 'document' ) );
		if ( ! is_wp_error( $response ) ) {
			return self::settle( $rows, $response );
		}

		// A proxy with a lower limit than the backend's answers 413 without a code.
		$code = 413 === $response->get_error_data()['status'] ? 'too_large' : $response->get_error_code();

		if ( in_array( $code, self::REFUSALS, true ) ) {
			if ( count( $items ) > 1 ) {
				return self::send_singly( $client, $items );
			}
			Queue::mark_failed( $rows[0], $code );

			return self::result( 0, 1 );
		}

		if ( Client::is_retryable( $response ) ) {
			Queue::mark_retry( $rows, $code );
		}

		return self::result( 0, 0, $code );
	}

	/**
	 * Sends each item in its own request, until one meets an error that is not about the item.
	 *
	 * @param Client $client The client.
	 * @param array  $items  Items.
	 */
	private static function send_singly( Client $client, array $items ): array {
		$total = self::result( 0, 0 );

		foreach ( $items as $item ) {
			$result           = self::send( $client, array( $item ) );
			$total['sent']   += $result['sent'];
			$total['failed'] += $result['failed'];
			$total['error']   = $result['error'];
			if ( null !== $total['error'] ) {
				break;
			}
		}

		return $total;
	}

	/**
	 * Records the backend's answer to a batch.
	 *
	 * @param object[] $rows     The rows sent.
	 * @param array    $response The answer.
	 */
	private static function settle( array $rows, array $response ): array {
		$queued   = (array) ( $response['queued'] ?? array() );
		$rejected = array_column( array_filter( (array) ( $response['rejected'] ?? array() ), 'is_array' ), 'reason', 'id' );
		$sent     = array();
		$unknown  = array();
		$failed   = 0;

		foreach ( $rows as $row ) {
			if ( isset( $rejected[ $row->post_id ] ) ) {
				Queue::mark_failed( $row, is_string( $rejected[ $row->post_id ] ) ? $rejected[ $row->post_id ] : 'rejected' );
				++$failed;
			} elseif ( in_array( (string) $row->post_id, $queued, true ) ) {
				$sent[] = $row;
			} else {
				$unknown[] = $row;
			}
		}

		Queue::mark_sent( $sent );
		Queue::mark_retry( $unknown, 'wprag_bad_response' );

		return self::result( count( $sent ), $failed, array() === $unknown ? null : 'wprag_bad_response' );
	}

	/**
	 * Makes a result.
	 *
	 * @param int         $sent   Documents the backend took.
	 * @param int         $failed Documents marked failed.
	 * @param string|null $error  An error code.
	 */
	private static function result( int $sent, int $failed, ?string $error = null ): array {
		return array(
			'sent'      => $sent,
			'failed'    => $failed,
			'remaining' => 0,
			'error'     => $error,
		);
	}

	/**
	 * Whether the cron event is still needed.
	 */
	private static function has_work(): bool {
		return Queue::counts()['pending'] > 0 || false !== get_option( self::RUN_OPTION );
	}

	// The lock is one row, changed by single statements that tell from the affected rows who won. The
	// options API cannot do that: add_option() overwrites a row that another process has just added.
	// phpcs:disable WordPress.DB.DirectDatabaseQuery

	/**
	 * Takes the lock, unless another process holds it and has shown a sign of life lately.
	 */
	private static function take_lock(): bool {
		global $wpdb;

		$now   = time();
		$taken = $wpdb->query(
			$wpdb->prepare( "INSERT IGNORE INTO %i (option_name, option_value, autoload) VALUES (%s, %s, 'off')", $wpdb->options, self::LOCK_OPTION, $now )
		);

		if ( ! $taken ) {
			$held = $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, self::LOCK_OPTION ) );
			if ( null === $held || abs( $now - (int) $held ) < self::LOCK_SECONDS ) {
				return false;
			}
			$taken = self::swap_lock( $held, $now );
		}

		if ( ! $taken ) {
			return false;
		}

		self::$lock = $now;
		wp_cache_delete( self::LOCK_OPTION, 'options' );

		return true;
	}

	/**
	 * Shows that this process is still at work.
	 *
	 * @return bool False if another process has taken the lock over.
	 */
	private static function renew_lock(): bool {
		$now = time();
		// Writing the same value again would affect no row.
		if ( $now !== self::$lock ) {
			if ( ! self::swap_lock( (string) self::$lock, $now ) ) {
				return false;
			}
			self::$lock = $now;
		}

		return true;
	}

	/**
	 * Writes a new time into the lock if it still holds the old one.
	 *
	 * @param string $old The value read or written before.
	 * @param int    $now The new time.
	 */
	private static function swap_lock( string $old, int $now ): bool {
		global $wpdb;

		return 1 === $wpdb->query(
			$wpdb->prepare( 'UPDATE %i SET option_value = %s WHERE option_name = %s AND option_value = %s', $wpdb->options, $now, self::LOCK_OPTION, $old )
		);
	}

	/**
	 * Releases the lock, unless another process has taken it over.
	 */
	private static function release_lock(): void {
		global $wpdb;

		$wpdb->query(
			$wpdb->prepare( 'DELETE FROM %i WHERE option_name = %s AND option_value = %s', $wpdb->options, self::LOCK_OPTION, self::$lock )
		);
		self::$lock = null;
		wp_cache_delete( self::LOCK_OPTION, 'options' );
	}
	// phpcs:enable WordPress.DB.DirectDatabaseQuery
}
