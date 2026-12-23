<?php

// Tests read and prepare real rows; caching would hide what is being checked.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
// They also fire core's deactivation hook and the plugin's cron event.
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound, WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound

use WPRAG\Indexer;
use WPRAG\Options;
use WPRAG\Queue;
use WPRAG\Schema;

/**
 * The backend is faked by the pre_http_request filter only.
 */
class WPRAG_Indexer_Test extends WPRAG_TestCase {

	/**
	 * The requests made, each with its path, decoded body and size.
	 *
	 * @var array
	 */
	private $requests = array();

	/**
	 * Called with each request: returns array( status, body ), a WP_Error, or null to accept it.
	 *
	 * @var callable|null
	 */
	private $backend;

	public function set_up() {
		parent::set_up();
		Indexer::unschedule();
		Options::update( array( 'backend_url' => 'https://backend.test' ) );
		Options::set_api_key( 'wprag_0123456789ab_' . str_repeat( 'cd', 32 ) );
		$this->requests = array();
		$this->backend  = null;
		add_filter( 'pre_http_request', array( $this, 'fake' ), PHP_INT_MAX, 3 );
	}

	public function tear_down() {
		foreach ( array( 'big', 'boom', 'lock_other' ) as $tag ) {
			remove_shortcode( $tag );
		}
		Indexer::unschedule();
		parent::tear_down();
	}

	public function fake( $preempt, $args, $url ) {
		$request          = array(
			'path' => wp_parse_url( $url, PHP_URL_PATH ),
			'body' => json_decode( $args['body'], true ),
			'size' => strlen( $args['body'] ),
		);
		$this->requests[] = $request;

		$answer = $this->backend ? ( $this->backend )( $request ) : null;
		if ( is_wp_error( $answer ) ) {
			return $answer;
		}
		$answer ??= '/v1/ingest' === $request['path']
			? array(
				202,
				array(
					'queued'   => array_column( $request['body']['documents'], 'id' ),
					'rejected' => array(),
				),
			)
			: array( 200, array( 'removed' => 0 ) );

		return array(
			'headers'  => array(),
			'body'     => is_array( $answer[1] ) ? wp_json_encode( $answer[1] ) : $answer[1],
			'response' => array(
				'code'    => $answer[0],
				'message' => '',
			),
			'cookies'  => array(),
			'filename' => null,
		);
	}

	private function refuse( int $status, string $code ): array {
		return array(
			$status,
			array(
				'error' => array(
					'code'    => $code,
					'message' => 'No.',
				),
			),
		);
	}

	private function row( int $id ): ?object {
		global $wpdb;

		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE post_id = %d', Schema::table( 'queue' ), $id ) );
	}

	private function make_due(): void {
		global $wpdb;

		$wpdb->query( $wpdb->prepare( "UPDATE %i SET next_attempt_at = '2026-01-01 00:00:00'", Schema::table( 'queue' ) ) );
	}

	private function lock_value(): ?string {
		global $wpdb;

		return $wpdb->get_var( "SELECT option_value FROM $wpdb->options WHERE option_name = 'wprag_index_lock'" );
	}

	private function set_lock( int $time ): void {
		global $wpdb;

		$wpdb->replace(
			$wpdb->options,
			array(
				'option_name'  => 'wprag_index_lock',
				'option_value' => $time,
				'autoload'     => 'off',
			)
		);
	}

	private function posts( int $count, array $args = array() ): array {
		return self::factory()->post->create_many( $count, $args );
	}

	/**
	 * The ids and actions of the documents in a request.
	 *
	 * @param int $index The request.
	 */
	private function sent( int $index = 0 ): array {
		return array_column( $this->requests[ $index ]['body']['documents'], 'action', 'id' );
	}

	private function assert_result( int $sent, int $failed, int $remaining, ?string $error, array $result ): void {
		$this->assertSame( compact( 'sent', 'failed', 'remaining', 'error' ), $result );
	}

	public function test_batch_sends_at_most_20_and_marks_them_sent() {
		$ids = $this->posts( 23 );

		$this->assert_result( 20, 0, 3, null, Indexer::run_batch() );
		$this->assertCount( 20, $this->sent() );
		$this->assertSame( 'sent', $this->row( $ids[0] )->status );
		$this->assertSame( 'pending', $this->row( $ids[22] )->status );

		$this->assert_result( 3, 0, 0, null, Indexer::run_batch() );
		$this->assertSame( array_fill_keys( array_slice( $ids, 20 ), 'upsert' ), $this->sent( 1 ) );

		$this->assert_result( 0, 0, 0, null, Indexer::run_batch() );
		$this->assertCount( 2, $this->requests );
	}

	public function test_a_post_that_got_a_password_since_queueing_is_sent_as_a_delete() {
		global $wpdb;
		list( $locked, $gone, $open ) = $this->posts( 3, array( 'post_content' => 'TOP SECRET' ) );
		// As an import does it: straight in the database, so no hook corrects the queue.
		$wpdb->update( $wpdb->posts, array( 'post_password' => 'pw' ), array( 'ID' => $locked ) );
		$wpdb->delete( $wpdb->posts, array( 'ID' => $gone ) );
		wp_cache_delete( $locked, 'posts' );
		wp_cache_delete( $gone, 'posts' );
		$this->assertSame( 'upsert', $this->row( $locked )->action );

		$this->assert_result( 3, 0, 0, null, Indexer::run_batch() );

		$this->assertSame(
			array(
				$locked => 'delete',
				$gone   => 'delete',
				$open   => 'upsert',
			),
			$this->sent()
		);
		$this->assertSame(
			array(
				'id'     => (string) $locked,
				'action' => 'delete',
			),
			$this->requests[0]['body']['documents'][0]
		);
		$this->assertNull( $this->row( $locked ) );
		$this->assertNull( $this->row( $gone ) );
		$this->assertSame( 'sent', $this->row( $open )->status );
	}

	public function test_a_password_set_while_the_batch_is_being_built_stops_the_content() {
		$first = $this->posts( 1, array( 'post_content' => 'TOP SECRET' ) )[0];
		$last  = $this->posts( 1, array( 'post_content' => '[lock_other]' ) )[0];
		// The first post has been rendered by the time the second one is.
		add_shortcode(
			'lock_other',
			static function () use ( $first ) {
				wp_update_post(
					array(
						'ID'            => $first,
						'post_password' => 'pw',
					)
				);
				return 'done';
			}
		);

		Indexer::run_batch();

		$this->assertStringNotContainsString( 'TOP SECRET', wp_json_encode( $this->requests ) );
		$this->assertSame(
			array(
				$first => 'delete',
				$last  => 'upsert',
			),
			$this->sent()
		);
		// Queued again by the save, so this batch does not settle it.
		$this->assertSame( 'delete', $this->row( $first )->action );
		$this->assertSame( 'pending', $this->row( $first )->status );
	}

	public function test_a_substituted_delete_is_retried_and_never_fails() {
		global $wpdb;
		$id = $this->posts( 1 )[0];
		$wpdb->update( $wpdb->posts, array( 'post_status' => 'private' ), array( 'ID' => $id ) );
		wp_cache_delete( $id, 'posts' );
		$this->backend = static fn() => new WP_Error( 'http_request_failed', 'Down' );

		for ( $i = 0; $i < 6; $i++ ) {
			$this->make_due();
			$this->assertSame( 'wprag_unreachable', Indexer::run_batch()['error'] );
			$this->assertSame( array( $id => 'delete' ), $this->sent( $i ) );
		}

		$this->assertSame( 'pending', $this->row( $id )->status );
	}

	public function test_a_skipped_document_is_sent_as_a_delete_once_and_its_row_kept() {
		$id = $this->posts( 1 )[0];
		add_filter( 'wprag_document', '__return_null' );

		$this->assert_result( 1, 0, 0, null, Indexer::run_batch() );

		$this->assertSame( array( $id => 'delete' ), $this->sent() );
		$this->assertSame( 'upsert', $this->row( $id )->action );
		$this->assertSame( 'skipped', $this->row( $id )->status );
		$this->assertSame( '0', $this->row( $id )->attempts );
		$this->assertSame( '', $this->row( $id )->last_error );
		$this->assertSame( array(), Queue::valid_ids() );

		Indexer::run_batch();
		$this->assertCount( 1, $this->requests );
	}

	public function test_the_delete_of_a_skipped_document_is_retried_until_it_is_taken() {
		$id = $this->posts( 1 )[0];
		add_filter( 'wprag_document', '__return_null' );
		$this->backend = static fn() => new WP_Error( 'http_request_failed', 'Down' );
		for ( $i = 0; $i < 6; $i++ ) {
			$this->make_due();
			Indexer::run_batch();
		}
		$this->assertSame( 'pending', $this->row( $id )->status );

		$this->backend = null;
		$this->make_due();
		Indexer::run_batch();
		$this->assertSame( 'skipped', $this->row( $id )->status );
	}

	public function test_rejected_documents_are_failed_with_the_reason_and_others_sent() {
		list( $good, $bad ) = $this->posts( 2 );
		$this->backend      = static fn() => array(
			202,
			array(
				'queued'   => array( (string) $good ),
				'rejected' => array(
					array(
						'id'     => (string) $bad,
						'reason' => 'url_not_allowed',
					),
				),
			),
		);

		$this->assert_result( 1, 1, 0, null, Indexer::run_batch() );

		$this->assertSame( 'sent', $this->row( $good )->status );
		$this->assertSame( 'failed', $this->row( $bad )->status );
		$this->assertSame( 'url_not_allowed', $this->row( $bad )->last_error );
	}

	public function test_documents_missing_from_the_answer_are_retried() {
		$id            = $this->posts( 1 )[0];
		$this->backend = static fn() => array( 202, array( 'queued' => array() ) );

		$this->assert_result( 0, 0, 1, 'wprag_bad_response', Indexer::run_batch() );

		$this->assertSame( '1', $this->row( $id )->attempts );
	}

	/**
	 * Refusals of a whole batch: the backend's own, and a proxy's without a code.
	 */
	public function refusals(): array {
		return array(
			'invalid_request' => array( 422, 'invalid_request' ),
			'too_large'       => array( 413, 'too_large' ),
			'proxy'           => array( 413, null ),
		);
	}

	/**
	 * @dataProvider refusals
	 */
	public function test_a_refused_batch_is_resent_one_by_one( int $status, ?string $code ) {
		$ids           = $this->posts( 3 );
		$answer        = $code ? $this->refuse( $status, $code ) : array( $status, '<html>Too large</html>' );
		$this->backend = static fn( $request ) => in_array( (string) $ids[1], array_column( $request['body']['documents'], 'id' ), true ) ? $answer : null;

		$this->assert_result( 2, 1, 0, null, Indexer::run_batch() );

		$this->assertCount( 4, $this->requests );
		$this->assertSame( 'sent', $this->row( $ids[0] )->status );
		$this->assertSame( 'failed', $this->row( $ids[1] )->status );
		$this->assertSame( $code ?? 'too_large', $this->row( $ids[1] )->last_error );
		$this->assertSame( 'sent', $this->row( $ids[2] )->status );
	}

	public function test_a_backend_lost_during_the_resend_leaves_the_rest_queued() {
		$ids           = $this->posts( 3 );
		$this->backend = function ( $request ) {
			if ( count( $request['body']['documents'] ) > 1 ) {
				return $this->refuse( 422, 'invalid_request' );
			}
			return 3 === count( $this->requests ) ? new WP_Error( 'http_request_failed', 'Down' ) : null;
		};

		$this->assert_result( 1, 0, 2, 'wprag_unreachable', Indexer::run_batch() );

		$this->assertCount( 3, $this->requests );
		$this->assertSame( '1', $this->row( $ids[1] )->attempts );
		$this->assertSame( '0', $this->row( $ids[2] )->attempts );
	}

	public function test_an_oversized_document_fails_alone() {
		add_shortcode( 'big', fn( $atts ) => str_repeat( 'x', (int) $atts['size'] ) );
		$huge  = $this->posts( 1, array( 'post_content' => '[big size=4500000]' ) )[0];
		$large = $this->posts( 2, array( 'post_content' => '[big size=3000000]' ) );

		$this->assert_result( 1, 1, 1, null, Indexer::run_batch() );
		$this->assertSame( 'failed', $this->row( $huge )->status );
		$this->assertSame( 'too_large', $this->row( $huge )->last_error );

		// Two that fit alone but not together take two requests.
		$this->assert_result( 1, 0, 0, null, Indexer::run_batch() );
		$this->assertSame( array( $large[0] => 'upsert' ), $this->sent( 0 ) );
		$this->assertSame( array( $large[1] => 'upsert' ), $this->sent( 1 ) );
		$this->assertLessThanOrEqual( 4500000, max( array_column( $this->requests, 'size' ) ) );
	}

	public function test_a_post_that_cannot_be_rendered_fails_alone() {
		add_shortcode(
			'boom',
			static function () {
				throw new Error( 'boom' );
			}
		);
		$bad  = $this->posts( 1, array( 'post_content' => '[boom]' ) )[0];
		$good = $this->posts( 1 )[0];

		$this->assert_result( 1, 1, 0, null, Indexer::run_batch() );

		$this->assertSame( 'failed', $this->row( $bad )->status );
		$this->assertSame( 'render_failed', $this->row( $bad )->last_error );
		$this->assertSame( array( $good => 'upsert' ), $this->sent() );
	}

	public function test_a_document_a_filter_broke_fails_alone() {
		list( $bad, $good ) = $this->posts( 2 );
		add_filter(
			'wprag_document',
			static function ( $document, $post ) use ( $bad ) {
				if ( $post->ID === $bad ) {
					$document['title'] = "\xFF";
				}
				return $document;
			},
			10,
			2
		);

		$this->assert_result( 1, 1, 0, null, Indexer::run_batch() );

		$this->assertSame( 'wprag_bad_request', $this->row( $bad )->last_error );
		$this->assertSame( array( $good => 'upsert' ), $this->sent() );
	}

	public function test_unreachable_backend_schedules_retries_and_keeps_rows() {
		$ids           = $this->posts( 2 );
		$this->backend = static fn() => new WP_Error( 'http_request_failed', 'Down' );

		$this->assert_result( 0, 0, 2, 'wprag_unreachable', Indexer::run_batch() );

		foreach ( $ids as $id ) {
			$row = $this->row( $id );
			$this->assertSame( 'pending', $row->status );
			$this->assertSame( '1', $row->attempts );
			$this->assertSame( 'wprag_unreachable', $row->last_error );
			$this->assertGreaterThan( time() + 30, strtotime( $row->next_attempt_at . ' UTC' ) );
		}
		$this->assertNull( $this->lock_value() );
	}

	public function test_invalid_key_changes_no_rows() {
		$id     = $this->posts( 1 )[0];
		$before = $this->row( $id );

		$this->backend = fn() => $this->refuse( 401, 'invalid_key' );
		$this->assert_result( 0, 0, 1, 'invalid_key', Indexer::run_batch() );
		$this->assertEquals( $before, $this->row( $id ) );

		Options::delete_api_key();
		$this->assert_result( 0, 0, 1, 'wprag_not_configured', Indexer::run_batch() );
		$this->assertEquals( $before, $this->row( $id ) );
		$this->assertCount( 1, $this->requests );
	}

	public function test_second_run_while_locked_does_nothing_and_a_stale_lock_is_replaced() {
		$ids    = $this->posts( 1 );
		$second = null;
		// The second caller comes while the first one waits for the backend.
		$this->backend = function () use ( &$second ) {
			$this->assertNotNull( $this->lock_value() );
			$second = Indexer::run_batch();
			return null;
		};

		$this->assert_result( 1, 0, 0, null, Indexer::run_batch() );
		$this->assert_result( 0, 0, 1, 'locked', $second );
		$this->assertCount( 1, $this->requests );
		$this->assertNull( $this->lock_value() );

		$this->backend = null;
		Queue::enqueue( $ids[0], 'upsert' );
		$this->set_lock( time() - 290 );
		$this->assertSame( 'locked', Indexer::run_batch()['error'] );
		$this->assertCount( 1, $this->requests );

		$this->set_lock( time() - 301 );
		$this->assert_result( 1, 0, 0, null, Indexer::run_batch() );
		$this->assertNull( $this->lock_value() );
	}

	public function test_two_processes_cannot_both_replace_a_stale_lock() {
		$this->posts( 25 );
		$this->set_lock( time() - 301 );
		$other = null;
		// Both have read the stale lock; the other one replaces it and runs a whole batch first.
		$race = static function ( $query ) use ( &$race, &$other ) {
			if ( str_starts_with( $query, 'UPDATE' ) && str_contains( $query, 'wprag_index_lock' ) ) {
				remove_filter( 'query', $race );
				$other = Indexer::run_batch();
			}
			return $query;
		};
		add_filter( 'query', $race );

		$this->assert_result( 0, 0, 5, 'locked', Indexer::run_batch() );

		$this->assert_result( 20, 0, 5, null, $other );
		$this->assertCount( 1, $this->requests );

		// The same, with the other one still at work.
		$this->set_lock( time() - 301 );
		$held = time() - 5;
		$race = function ( $query ) use ( &$race, $held ) {
			if ( str_starts_with( $query, 'UPDATE' ) && str_contains( $query, 'wprag_index_lock' ) ) {
				remove_filter( 'query', $race );
				$this->set_lock( $held );
			}
			return $query;
		};
		add_filter( 'query', $race );

		$this->assert_result( 0, 0, 5, 'locked', Indexer::run_batch() );
		$this->assertSame( (string) $held, $this->lock_value() );
	}

	public function test_a_lock_taken_just_before_ours_is_respected() {
		$this->posts( 1 );
		$held = time() - 5;
		$race = function ( $query ) use ( &$race, $held ) {
			if ( str_starts_with( $query, 'INSERT' ) && str_contains( $query, 'wprag_index_lock' ) ) {
				remove_filter( 'query', $race );
				$this->set_lock( $held );
			}
			return $query;
		};
		add_filter( 'query', $race );

		$this->assert_result( 0, 0, 1, 'locked', Indexer::run_batch() );

		$this->assertSame( (string) $held, $this->lock_value() );
	}

	public function test_a_run_that_lost_its_lock_stops_and_leaves_the_new_owners_lock() {
		$this->posts( 3 );
		$taken         = time() + 100;
		$this->backend = function () use ( $taken ) {
			// Another process took over while this one was stuck.
			$this->set_lock( $taken );
			sleep( 1 );
			return $this->refuse( 422, 'invalid_request' );
		};

		$this->assert_result( 0, 0, 3, 'locked', Indexer::run_batch() );

		$this->assertCount( 1, $this->requests );
		$this->assertSame( (string) $taken, $this->lock_value() );
	}

	public function test_the_lock_is_released_when_sending_throws() {
		$this->posts( 1 );
		$this->backend = static function () {
			throw new RuntimeException( 'boom' );
		};

		try {
			Indexer::run_batch();
			$this->fail( 'Nothing was thrown' );
		} catch ( RuntimeException $e ) {
			$this->assertNull( $this->lock_value() );
		}
	}

	public function test_full_run_sends_finish_with_every_upsert_id_once_the_queue_is_empty() {
		$ids = $this->posts( 21 );
		Queue::forget_all();

		$this->assertSame( 21, Indexer::start_full_run() );
		$this->assertEqualsWithDelta( time(), get_option( 'wprag_full_run' )['started'], 5 );
		$this->assertNotFalse( wp_next_scheduled( Indexer::HOOK ) );

		Indexer::run_batch();
		$this->assertCount( 1, $this->requests );
		$this->assertNotFalse( get_option( 'wprag_full_run' ) );

		Indexer::run_batch();
		$this->assertCount( 3, $this->requests );
		$this->assertSame( '/v1/ingest/finish', $this->requests[2]['path'] );
		$this->assertSame( array( 'valid_ids' => array_map( 'strval', $ids ) ), $this->requests[2]['body'] );
		$this->assertFalse( get_option( 'wprag_full_run' ) );

		Indexer::run_batch();
		$this->assertCount( 3, $this->requests );
	}

	public function test_a_full_run_withdraws_posts_changed_without_hooks() {
		global $wpdb;
		list( $hidden, $open ) = $this->posts( 2 );
		Indexer::run_batch();
		$wpdb->update( $wpdb->posts, array( 'post_status' => 'private' ), array( 'ID' => $hidden ) );
		wp_cache_delete( $hidden, 'posts' );

		Indexer::start_full_run();
		Indexer::run_batch();

		$this->assertSame( array( $hidden => 'delete' ), $this->sent( 1 ) );
		$this->assertSame( array( $open => 'upsert' ), $this->sent( 2 ) );
		$this->assertSame( array( (string) $open ), $this->requests[3]['body']['valid_ids'] );
	}

	public function test_finish_is_not_sent_while_rows_are_pending_or_over_50000_ids() {
		global $wpdb;
		$this->posts( 1 );
		Indexer::start_full_run();

		Indexer::maybe_finish_run();
		$this->assertSame( array(), $this->requests );
		$this->assertNotFalse( get_option( 'wprag_full_run' ) );

		Queue::forget_all();
		foreach ( array_chunk( range( 1, 50001 ), 10000 ) as $ids ) {
			$rows = implode( ',', array_map( static fn( $id ) => "($id,'upsert','sent','2026-01-01','2026-01-01')", $ids ) );
			$wpdb->query( $wpdb->prepare( 'INSERT INTO %i (post_id, action, status, next_attempt_at, updated_at) VALUES ', Schema::table( 'queue' ) ) . $rows ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Numbers only.
		}
		Indexer::maybe_finish_run();
		$this->assertSame( array(), $this->requests );
		$this->assertFalse( get_option( 'wprag_full_run' ) );

		// One fewer is allowed.
		$wpdb->delete( Schema::table( 'queue' ), array( 'post_id' => 1 ) );
		update_option( 'wprag_full_run', array( 'started' => time() ), false );
		Indexer::maybe_finish_run();
		$this->assertCount( 50000, $this->requests[0]['body']['valid_ids'] );
	}

	public function test_an_empty_list_is_sent_only_after_a_run_that_queued_nothing() {
		$id = $this->posts( 1 )[0];
		Indexer::start_full_run();
		wp_delete_post( $id, true );

		Indexer::run_batch();
		$this->assertCount( 1, $this->requests );
		$this->assertSame( array( $id => 'delete' ), $this->sent() );
		$this->assertFalse( get_option( 'wprag_full_run' ) );

		// Nor when it is not known how many the run queued.
		update_option( 'wprag_full_run', array( 'started' => time() ), false );
		Indexer::maybe_finish_run();
		$this->assertCount( 1, $this->requests );

		$this->assertSame( 0, Indexer::start_full_run() );
		Indexer::maybe_finish_run();
		$this->assertCount( 2, $this->requests );
		$this->assertSame( array( 'valid_ids' => array() ), $this->requests[1]['body'] );
	}

	public function test_a_database_error_never_sends_a_list() {
		global $wpdb;
		update_option(
			'wprag_full_run',
			array(
				'started' => time(),
				'queued'  => 0,
			),
			false
		);
		$break      = static fn( $query ) => str_contains( $query, 'wprag_queue' ) ? 'SELECT broken FROM' : $query;
		$suppressed = $wpdb->suppress_errors( true );
		add_filter( 'query', $break );
		Indexer::maybe_finish_run();
		remove_filter( 'query', $break );

		$this->assertSame( array(), $this->requests );
		$this->assertNotFalse( get_option( 'wprag_full_run' ) );

		delete_option( 'wprag_full_run' );
		$break  = static fn( $query ) => str_starts_with( $query, 'SELECT COUNT' ) ? 'SELECT broken FROM' : $query;
		add_filter( 'query', $break );
		$result = Indexer::start_full_run();
		remove_filter( 'query', $break );
		$wpdb->suppress_errors( $suppressed );

		$this->assertWPError( $result );
		$this->assertFalse( get_option( 'wprag_full_run' ) );
	}

	/**
	 * Runs a function while queries that match are broken, as by a lock timeout.
	 *
	 * @param string   $pattern  A regular expression.
	 * @param callable $callback The function.
	 */
	private function with_broken_queries( string $pattern, callable $callback ): mixed {
		global $wpdb;
		$break      = static fn( $query ) => preg_match( $pattern, $query ) ? 'SELECT broken FROM' : $query;
		$suppressed = $wpdb->suppress_errors( true );
		add_filter( 'query', $break );
		try {
			return $callback();
		} finally {
			remove_filter( 'query', $break );
			$wpdb->suppress_errors( $suppressed );
		}
	}

	public function test_a_failed_queue_insert_opens_no_run_and_closes_an_older_one() {
		$old = $this->posts( 1 )[0];
		Indexer::run_batch();
		$this->posts( 2 );
		Queue::forget_all();
		Queue::enqueue( $old, 'upsert' );
		Queue::mark_sent( Queue::due() );
		update_option(
			'wprag_full_run',
			array(
				'started' => time() - 60,
				'queued'  => 1,
			),
			false
		);

		$result = $this->with_broken_queries( '/^INSERT INTO .*wprag_queue/s', array( Indexer::class, 'start_full_run' ) );

		$this->assertWPError( $result );
		$this->assertSame( 'wprag_queue_failed', $result->get_error_code() );
		$this->assertFalse( get_option( 'wprag_full_run' ) );
		Indexer::run_batch();
		$this->assertCount( 1, $this->requests );
	}

	public function test_a_list_shorter_than_the_indexable_posts_is_never_sent() {
		global $wpdb;
		$ids = $this->posts( 3 );
		Indexer::start_full_run();
		$wpdb->delete( Schema::table( 'queue' ), array( 'post_id' => $ids[1] ) );

		Indexer::run_batch();

		$this->assertCount( 1, $this->requests );
		$this->assertFalse( get_option( 'wprag_full_run' ) );
		$this->assertSame( 'incomplete_list', get_option( 'wprag_last_index_error' ) );
	}

	public function test_posts_the_filter_skips_do_not_make_the_list_incomplete() {
		$ids     = $this->posts( 4 );
		$skipped = array( $ids[0], $ids[2] );
		add_filter( 'wprag_document', static fn( $document, $post ) => in_array( $post->ID, $skipped, true ) ? null : $document, 10, 2 );
		Indexer::start_full_run();

		Indexer::run_batch();

		$this->assertCount( 2, $this->requests );
		$this->assertSame( array( (string) $ids[1], (string) $ids[3] ), $this->requests[1]['body']['valid_ids'] );
		$this->assertFalse( get_option( 'wprag_last_index_error' ) );
	}

	public function test_a_post_skipped_twice_does_not_hide_a_missing_row() {
		global $wpdb;
		list( $skipped, , $missing ) = $this->posts( 3 );
		add_filter( 'wprag_document', static fn( $document, $post ) => $post->ID === $skipped ? null : $document, 10, 2 );
		Indexer::start_full_run();
		$wpdb->delete( Schema::table( 'queue' ), array( 'post_id' => $missing ) );
		// Saved while its batch is on its way, so it is skipped a second time in the same run.
		$this->backend = function () use ( $skipped ) {
			$this->backend = null;
			wp_update_post(
				array(
					'ID'         => $skipped,
					'post_title' => 'Saved again',
				)
			);
			return null;
		};

		Indexer::run_batch();
		$this->assertSame( 'pending', $this->row( $skipped )->status );
		Indexer::run_batch();

		$this->assertSame( 'skipped', $this->row( $skipped )->status );
		$this->assertSame( array( '/v1/ingest', '/v1/ingest' ), array_column( $this->requests, 'path' ) );
		$this->assertFalse( Indexer::run_is_open() );
		$this->assertSame( 'incomplete_list', get_option( 'wprag_last_index_error' ) );
	}

	public function test_other_rows_do_not_make_up_for_a_missing_one() {
		global $wpdb;
		$ids = $this->posts( 2 );
		Indexer::start_full_run();
		$wpdb->delete( Schema::table( 'queue' ), array( 'post_id' => $ids[1] ) );
		// A post that is gone leaves the totals even.
		Queue::enqueue( 999999, 'upsert' );
		$wpdb->update( Schema::table( 'queue' ), array( 'status' => 'failed' ), array( 'post_id' => 999999 ) );

		Indexer::run_batch();

		$this->assertCount( 1, $this->requests );
		$this->assertSame( 'incomplete_list', get_option( 'wprag_last_index_error' ) );
	}

	public function test_a_skipped_post_the_filter_later_accepts_is_sent_and_listed() {
		$id   = $this->posts( 1 )[0];
		$skip = static fn() => null;
		add_filter( 'wprag_document', $skip );
		Indexer::run_batch();
		$this->assertSame( 'skipped', $this->row( $id )->status );
		remove_filter( 'wprag_document', $skip );

		Indexer::start_full_run();
		Indexer::run_batch();

		$this->assertSame( array( $id => 'upsert' ), $this->sent( 1 ) );
		$this->assertSame( array( (string) $id ), $this->requests[2]['body']['valid_ids'] );
	}

	public function test_a_failed_reconcile_opens_no_run_and_closes_an_older_one() {
		$this->posts( 1 );
		Indexer::start_full_run();
		$this->assertTrue( Indexer::run_is_open() );

		$result = $this->with_broken_queries( '/^UPDATE .*wprag_queue`? AS q LEFT JOIN/s', array( Indexer::class, 'start_full_run' ) );

		$this->assertWPError( $result );
		$this->assertSame( 'wprag_queue_failed', $result->get_error_code() );
		$this->assertFalse( Indexer::run_is_open() );
	}

	public function test_an_unanswered_check_for_missing_rows_keeps_the_run_open() {
		$this->posts( 1 );
		Indexer::start_full_run();

		$this->with_broken_queries( '/^SELECT COUNT.*LEFT JOIN/s', array( Indexer::class, 'run_batch' ) );
		$this->assertCount( 1, $this->requests );
		$this->assertTrue( Indexer::run_is_open() );

		Indexer::run_batch();
		$this->assertSame( '/v1/ingest/finish', $this->requests[1]['path'] );
	}

	public function test_a_run_opened_by_another_process_is_seen_and_finished() {
		global $wpdb;
		$this->posts( 1 );
		Indexer::run_batch();
		// This process has looked before and remembers that there is none.
		$this->assertFalse( get_option( 'wprag_full_run' ) );
		$this->assertFalse( Indexer::run_is_open() );
		$wpdb->insert(
			$wpdb->options,
			array(
				'option_name'  => 'wprag_full_run',
				'option_value' => 'a:2:{s:7:"started";i:1;s:6:"queued";i:1;}',
				'autoload'     => 'off',
			)
		);
		$this->assertTrue( Indexer::run_is_open() );

		do_action( Indexer::HOOK );

		$this->assertSame( '/v1/ingest/finish', $this->requests[1]['path'] );
		$this->assertNull( $wpdb->get_var( "SELECT option_value FROM $wpdb->options WHERE option_name = 'wprag_full_run'" ) );
	}

	public function test_a_run_started_during_finish_stays_open() {
		$this->posts( 1 );
		Indexer::start_full_run();
		$this->backend = static function ( $request ) {
			if ( '/v1/ingest/finish' === $request['path'] ) {
				Indexer::start_full_run();
			}
			return null;
		};

		Indexer::run_batch();
		$this->assertCount( 2, $this->requests );
		$this->assertNotFalse( get_option( 'wprag_full_run' ) );

		$this->backend = null;
		Indexer::run_batch();
		$this->assertCount( 4, $this->requests );
		$this->assertFalse( get_option( 'wprag_full_run' ) );
	}

	public function test_due_deletes_are_sent_before_anything_is_rendered() {
		$id     = $this->posts( 1, array( 'post_content' => '[boom]' ) )[0];
		$events = array();
		add_shortcode(
			'boom',
			static function () use ( &$events ) {
				$events[] = 'render';
				return 'x';
			}
		);
		Queue::enqueue( 999999, 'delete' );
		$this->backend = static function ( $request ) use ( &$events ) {
			$events[] = $request['body']['documents'][0]['action'];
			return null;
		};

		$this->assert_result( 2, 0, 0, null, Indexer::run_batch() );

		$this->assertSame( array( 'delete', 'render', 'upsert' ), $events );
		$this->assertSame( array( 999999 => 'delete' ), $this->sent( 0 ) );
		$this->assertSame( array( $id => 'upsert' ), $this->sent( 1 ) );
	}

	public function test_the_attempt_is_recorded_before_rendering() {
		$id   = $this->posts( 1, array( 'post_content' => '[boom]' ) )[0];
		$seen = null;
		add_shortcode(
			'boom',
			function () use ( &$seen, $id ) {
				$seen = $this->row( $id );
				return 'x';
			}
		);

		Indexer::run_batch();

		$this->assertSame( '1', $seen->attempts );
		$this->assertSame( 'pending', $seen->status );
		$this->assertSame( 'render_interrupted', $seen->last_error );
		$this->assertGreaterThan( time() + 30, strtotime( $seen->next_attempt_at . ' UTC' ) );
		$this->assertSame( 'sent', $this->row( $id )->status );
		$this->assertSame( '0', $this->row( $id )->attempts );
		$this->assertSame( '', $this->row( $id )->last_error );
	}

	public function test_a_page_that_was_interrupted_is_rendered_alone_and_fails_in_the_end() {
		global $wpdb;
		list( $suspect, $second, $third ) = $this->posts( 3 );
		$wpdb->update(
			Schema::table( 'queue' ),
			array(
				'attempts'   => 4,
				'last_error' => 'render_interrupted',
			),
			array( 'post_id' => $second )
		);

		$this->assert_result( 1, 0, 2, null, Indexer::run_batch() );
		$this->assertSame( array( $suspect => 'upsert' ), $this->sent( 0 ) );

		$seen = null;
		add_filter(
			'the_content',
			function ( $content ) use ( &$seen, $second ) {
				$seen ??= $this->row( $second );
				return $content;
			}
		);
		$this->assert_result( 1, 0, 1, null, Indexer::run_batch() );
		$this->assertSame( array( $second => 'upsert' ), $this->sent( 1 ) );
		// Had the process died here, that was the last attempt.
		$this->assertSame( 'failed', $seen->status );
		$this->assertSame( 'sent', $this->row( $second )->status );

		$this->assert_result( 1, 0, 0, null, Indexer::run_batch() );
		$this->assertSame( array( $third => 'upsert' ), $this->sent( 2 ) );
	}

	public function test_a_document_left_for_the_next_batch_keeps_its_row_as_it_was() {
		add_shortcode( 'big', fn( $atts ) => str_repeat( 'x', (int) $atts['size'] ) );
		$ids    = $this->posts( 2, array( 'post_content' => '[big size=3000000]' ) );
		$before = $this->row( $ids[1] );

		$this->assert_result( 1, 0, 1, null, Indexer::run_batch() );

		$this->assertEquals( $before, $this->row( $ids[1] ) );
	}

	public function test_a_batch_that_takes_long_to_build_is_sent_as_far_as_it_is() {
		$seconds = new ReflectionProperty( Indexer::class, 'build_seconds' );
		$normal  = $seconds->getValue();
		$this->assertSame( 10, $normal );
		$ids = $this->posts( 2 );

		$seconds->setValue( null, 0 );
		try {
			$this->assert_result( 1, 0, 1, null, Indexer::run_batch() );
		} finally {
			$seconds->setValue( null, $normal );
		}

		$this->assertSame( array( $ids[0] => 'upsert' ), $this->sent() );
		$this->assertSame( '0', $this->row( $ids[1] )->attempts );
	}

	public function test_the_shutdown_handler_releases_only_our_lock() {
		$this->posts( 1, array( 'post_content' => '[boom]' ) );
		$after = false;
		// As when the page ends the process.
		add_shortcode(
			'boom',
			function () use ( &$after ) {
				$this->assertNotNull( $this->lock_value() );
				Indexer::release_on_shutdown();
				$after = $this->lock_value();
				return 'x';
			}
		);

		Indexer::run_batch();
		$this->assertNull( $after );

		$this->set_lock( time() );
		Indexer::release_on_shutdown();
		$this->assertNotNull( $this->lock_value() );
	}

	public function test_a_post_that_cannot_be_read_is_retried_not_deleted() {
		$id = $this->posts( 1 )[0];
		wp_cache_delete( $id, 'posts' );

		$this->with_broken_queries( "/FROM \\w+posts WHERE ID = $id LIMIT 1/", array( Indexer::class, 'run_batch' ) );

		$this->assertSame( array(), $this->requests );
		$this->assertSame( 'upsert', $this->row( $id )->action );
		$this->assertSame( 'pending', $this->row( $id )->status );
		$this->assertSame( 'wprag_database_error', $this->row( $id )->last_error );

		// The same when only the check before sending cannot read it.
		$this->make_due();
		get_post( $id );
		$this->with_broken_queries( "/FROM \\w+posts WHERE ID = $id LIMIT 1/", array( Indexer::class, 'run_batch' ) );

		$this->assertSame( array(), $this->requests );
		$this->assertSame( '2', $this->row( $id )->attempts );
	}

	public function test_a_failed_finish_is_tried_again_only_if_that_may_help() {
		$this->posts( 1 );
		Indexer::start_full_run();
		$this->backend = fn( $request ) => '/v1/ingest' === $request['path'] ? null : $this->refuse( 500, 'internal_error' );
		Indexer::run_batch();
		$this->assertNotFalse( get_option( 'wprag_full_run' ) );
		$this->assertFalse( get_option( 'wprag_last_index_error' ) );
		$this->assertNull( $this->lock_value() );

		$this->backend = fn() => $this->refuse( 401, 'invalid_key' );
		Indexer::run_batch();
		$this->assertCount( 3, $this->requests );
		$this->assertFalse( get_option( 'wprag_full_run' ) );
		$this->assertSame( 'invalid_key', get_option( 'wprag_last_index_error' ) );

		Indexer::start_full_run();
		$this->assertFalse( get_option( 'wprag_last_index_error' ) );
	}

	public function test_no_batch_is_sent_between_reading_the_ids_and_the_end_of_finish() {
		$this->posts( 1 );
		Indexer::start_full_run();
		$during        = null;
		$new           = null;
		$this->backend = function ( $request ) use ( &$during, &$new ) {
			if ( '/v1/ingest/finish' === $request['path'] ) {
				$new    = $this->posts( 1 )[0];
				$during = Indexer::run_batch();
			}
			return null;
		};

		Indexer::run_batch();

		$this->assertSame( 'locked', $during['error'] );
		$this->assertCount( 2, $this->requests );
		$this->assertSame( 'pending', $this->row( $new )->status );
	}

	public function test_queueing_schedules_one_event_a_minute() {
		$this->assertFalse( wp_next_scheduled( Indexer::HOOK ) );

		$id = $this->posts( 1 )[0];

		$this->assertSame( 'wprag_minute', wp_get_schedule( Indexer::HOOK ) );
		$this->assertSame( MINUTE_IN_SECONDS, wp_get_schedules()['wprag_minute']['interval'] );

		// The other ways to make rows pending.
		$ways = array(
			static fn() => Queue::delete_types( array( 'post' ) ),
			static fn() => Queue::retry_failed(),
			static fn() => Queue::reconcile(),
		);
		foreach ( $ways as $way ) {
			Indexer::unschedule();
			$way();
			$this->assertNotFalse( wp_next_scheduled( Indexer::HOOK ) );
		}

		Indexer::unschedule();
		Queue::enqueue( $id, 'upsert' );
		$this->assertNotFalse( wp_next_scheduled( Indexer::HOOK ) );
		do_action( 'deactivate_' . plugin_basename( WPRAG_FILE ) );
		$this->assertFalse( wp_next_scheduled( Indexer::HOOK ) );
	}

	public function test_the_cron_event_sends_every_batch_and_then_stops() {
		$this->posts( 45 );
		Indexer::start_full_run();

		do_action( Indexer::HOOK );

		$this->assertCount( 4, $this->requests );
		$this->assertSame( '/v1/ingest/finish', $this->requests[3]['path'] );
		$this->assertFalse( wp_next_scheduled( Indexer::HOOK ) );
	}

	public function test_the_cron_event_stops_at_an_error_and_stays_scheduled() {
		$this->posts( 45 );
		$this->backend = fn() => $this->refuse( 401, 'invalid_key' );

		do_action( Indexer::HOOK );

		$this->assertCount( 1, $this->requests );
		$this->assertNotFalse( wp_next_scheduled( Indexer::HOOK ) );
	}
}
