<?php

// Tests read and prepare real rows; caching would hide what is being checked.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

use WPRAG\Queue;
use WPRAG\Schema;

class WPRAG_Queue_Test extends WPRAG_TestCase {

	private function row( int $id ): ?object {
		global $wpdb;

		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE post_id = %d', Schema::table( 'queue' ), $id ) );
	}

	private function set( int $id, array $values ): void {
		global $wpdb;

		$wpdb->update( Schema::table( 'queue' ), $values, array( 'post_id' => $id ) );
	}

	private function read( int $id ): object {
		foreach ( Queue::due( 100 ) as $row ) {
			if ( (int) $row->post_id === $id ) {
				return $row;
			}
		}
		$this->fail( "Row $id is not due" );
	}

	public function test_enqueue_stores_one_pending_row_and_overwrites_it() {
		Queue::enqueue( 5, 'upsert' );
		$this->set(
			5,
			array(
				'status'          => 'failed',
				'attempts'        => 5,
				'last_error'      => 'boom',
				'next_attempt_at' => '2099-01-01 00:00:00',
			)
		);
		$before = $this->row( 5 )->version;

		Queue::enqueue( 5, 'delete' );

		$row = $this->row( 5 );
		$this->assertSame( 'delete', $row->action );
		$this->assertSame( 'pending', $row->status );
		$this->assertSame( '0', $row->attempts );
		$this->assertSame( '', $row->last_error );
		$this->assertEqualsWithDelta( time(), strtotime( $row->next_attempt_at . ' UTC' ), 5 );
		$this->assertNotSame( $before, $row->version );
	}

	public function test_enqueue_is_one_statement() {
		global $wpdb;
		// Scheduling the cron event is done once, not for each post.
		\WPRAG\Indexer::schedule();
		$queries = array();
		$log     = static function ( $query ) use ( &$queries ) {
			$queries[] = $query;
			return $query;
		};

		add_filter( 'query', $log );
		Queue::enqueue( 5, 'upsert' );
		remove_filter( 'query', $log );

		$this->assertCount( 1, $queries );
		$this->assertStringContainsString( 'ON DUPLICATE KEY UPDATE', $queries[0] );
	}

	public function test_due_returns_deletes_first_and_skips_future_retries() {
		foreach ( array(
			1 => 'upsert',
			2 => 'upsert',
			3 => 'delete',
			4 => 'upsert',
			5 => 'upsert',
			6 => 'upsert',
		) as $id => $action ) {
			Queue::enqueue( $id, $action );
		}
		$this->set( 1, array( 'updated_at' => '2026-01-02 00:00:00' ) );
		$this->set( 2, array( 'updated_at' => '2026-01-01 00:00:00' ) );
		$this->set( 4, array( 'next_attempt_at' => '2099-01-01 00:00:00' ) );
		$this->set( 5, array( 'status' => 'sent' ) );
		$this->set( 6, array( 'status' => 'failed' ) );

		$rows = Queue::due();

		$this->assertSame( array( '3', '2', '1' ), wp_list_pluck( $rows, 'post_id' ) );
		$this->assertSame( 'delete', $rows[0]->action );
		$this->assertSame( '0', $rows[0]->attempts );
		$this->assertCount( 1, Queue::due( 1 ) );
	}

	public function test_mark_sent_keeps_upserts_as_sent_and_removes_deletes() {
		Queue::enqueue( 1, 'upsert' );
		Queue::enqueue( 2, 'delete' );

		Queue::mark_sent( Queue::due() );

		$this->assertSame( 'sent', $this->row( 1 )->status );
		$this->assertNull( $this->row( 2 ) );
	}

	public function test_a_row_queued_again_while_in_flight_is_not_marked() {
		foreach ( array( 'mark_sent', 'mark_retry', 'mark_failed' ) as $method ) {
			Queue::enqueue( 1, 'upsert' );
			Queue::enqueue( 2, 'delete' );
			$one = $this->read( 1 );
			$two = $this->read( 2 );

			// Within the same second: only the version can tell.
			Queue::enqueue( 1, 'delete' );
			Queue::enqueue( 2, 'upsert' );

			if ( 'mark_sent' === $method ) {
				Queue::mark_sent( array( $one, $two ) );
			} elseif ( 'mark_retry' === $method ) {
				Queue::mark_retry( array( $one, $two ), 'old' );
			} else {
				Queue::mark_failed( $one, 'old' );
				Queue::mark_failed( $two, 'old' );
			}

			foreach ( array(
				1 => 'delete',
				2 => 'upsert',
			) as $id => $action ) {
				$row = $this->row( $id );
				$this->assertSame( $action, $row->action, $method );
				$this->assertSame( 'pending', $row->status, $method );
				$this->assertSame( '0', $row->attempts, $method );
				$this->assertSame( '', $row->last_error, $method );
			}
		}
	}

	public function test_a_stale_row_does_not_match_a_row_recreated_after_removal() {
		Queue::enqueue( 1, 'delete' );
		$stale = $this->read( 1 );
		Queue::forget_all();
		Queue::enqueue( 1, 'delete' );

		Queue::mark_sent( array( $stale ) );

		$this->assertNotNull( $this->row( 1 ) );
	}

	public function test_retries_wait_longer_each_time() {
		Queue::enqueue( 1, 'upsert' );

		foreach ( array( 60, 300, 1800, 7200 ) as $index => $delay ) {
			$this->set( 1, array( 'next_attempt_at' => '2026-01-01 00:00:00' ) );
			Queue::mark_retry( array( $this->read( 1 ) ), 'Backend unreachable' );

			$row = $this->row( 1 );
			$this->assertSame( 'pending', $row->status );
			$this->assertSame( (string) ( $index + 1 ), $row->attempts );
			$this->assertSame( 'Backend unreachable', $row->last_error );
			$this->assertEqualsWithDelta( time() + $delay, strtotime( $row->next_attempt_at . ' UTC' ), 5 );
		}
	}

	public function test_fifth_failure_marks_the_row_failed() {
		Queue::enqueue( 1, 'upsert' );

		for ( $i = 0; $i < 5; $i++ ) {
			$this->set( 1, array( 'next_attempt_at' => '2026-01-01 00:00:00' ) );
			Queue::mark_retry( array( $this->read( 1 ) ), 'boom' );
		}

		$this->assertSame( 'failed', $this->row( 1 )->status );
		$this->assertSame( '5', $this->row( 1 )->attempts );
		$this->assertSame( array(), Queue::due() );
	}

	public function test_a_delete_never_fails() {
		Queue::enqueue( 1, 'delete' );

		for ( $i = 1; $i <= 7; $i++ ) {
			$this->set( 1, array( 'next_attempt_at' => '2026-01-01 00:00:00' ) );
			Queue::mark_retry( array( $this->read( 1 ) ), "boom $i" );
			$this->assertSame( $i >= 5 ? 1 : 0, Queue::counts()['stuck_deletes'] );
		}

		$row = $this->row( 1 );
		$this->assertSame( 'pending', $row->status );
		$this->assertSame( '7', $row->attempts );
		$this->assertSame( 'boom 7', $row->last_error );
		$this->assertEqualsWithDelta( time() + 7200, strtotime( $row->next_attempt_at . ' UTC' ), 5 );
		$this->assertSame( 0, Queue::counts()['failed'] );
	}

	public function test_mark_failed_on_a_delete_retries_it_instead() {
		Queue::enqueue( 1, 'delete' );

		Queue::mark_failed( $this->read( 1 ), 'refused' );

		$this->assertSame( 'pending', $this->row( 1 )->status );
		$this->assertSame( '1', $this->row( 1 )->attempts );
		$this->assertSame( 'refused', $this->row( 1 )->last_error );
	}

	public function test_attempts_stop_at_the_columns_limit() {
		Queue::enqueue( 1, 'delete' );
		$this->set( 1, array( 'attempts' => 255 ) );

		Queue::mark_retry( array( $this->read( 1 ) ), 'boom' );

		$this->assertSame( '255', $this->row( 1 )->attempts );
		$this->assertSame( 'boom', $this->row( 1 )->last_error );
		$this->assertSame( array(), Queue::due() );
	}

	public function test_an_upsert_that_failed_is_not_a_stuck_delete() {
		Queue::enqueue( 1, 'upsert' );
		$this->set( 1, array( 'attempts' => 5 ) );

		$this->assertSame( 0, Queue::counts()['stuck_deletes'] );
	}

	public function test_an_error_with_invalid_utf8_is_stored() {
		Queue::enqueue( 1, 'upsert' );

		Queue::mark_failed( $this->read( 1 ), "bad \xC3 byte" );

		$this->assertSame( 'failed', $this->row( 1 )->status );
		$this->assertNotFalse( mb_check_encoding( $this->row( 1 )->last_error, 'UTF-8' ) );
	}

	public function test_reconcile_turns_upserts_that_may_not_stay_into_deletes() {
		global $wpdb;
		$keep    = self::factory()->post->create();
		$changes = array(
			'draft'    => array( 'post_status' => 'draft' ),
			'private'  => array( 'post_status' => 'private' ),
			'password' => array( 'post_password' => 'secret' ),
			'spaces'   => array( 'post_password' => ' ' ),
			'type'     => array( 'post_type' => 'wprag_gone' ),
		);
		$ids     = array();
		foreach ( $changes as $name => $change ) {
			$ids[ $name ] = self::factory()->post->create();
		}
		$ids['gone'] = 999999;
		Queue::enqueue( $ids['gone'], 'upsert' );
		Queue::mark_sent( Queue::due( 100 ) );
		$this->set( $ids['draft'], array( 'status' => 'failed' ) );
		$this->set( $ids['private'], array( 'status' => 'skipped' ) );
		$known_delete = self::factory()->post->create( array( 'post_status' => 'draft' ) );
		Queue::enqueue( $known_delete, 'delete' );
		$before = $this->row( $keep );
		// Behind the hooks' backs.
		foreach ( $changes as $name => $change ) {
			$wpdb->update( $wpdb->posts, $change, array( 'ID' => $ids[ $name ] ) );
		}

		$this->assertSame( count( $ids ), Queue::reconcile() );

		foreach ( $ids as $name => $id ) {
			$this->assertSame( 'delete', $this->row( $id )->action, $name );
			$this->assertSame( 'pending', $this->row( $id )->status, $name );
		}
		$this->assertEquals( $before, $this->row( $keep ) );
		$this->assertSame( 0, Queue::reconcile() );
	}

	public function test_reconcile_with_no_selected_type_removes_everything() {
		$id = self::factory()->post->create();
		update_option( 'wprag_settings', array( 'post_types' => array() ) );
		Queue::enqueue( $id, 'upsert' );

		$this->assertSame( 1, Queue::reconcile() );
		$this->assertSame( 'delete', $this->row( $id )->action );
	}

	public function test_mark_failed_and_retry_failed() {
		Queue::enqueue( 1, 'upsert' );
		Queue::enqueue( 2, 'upsert' );
		Queue::enqueue( 3, 'upsert' );
		Queue::mark_failed( $this->read( 1 ), str_repeat( 'é', 300 ) );
		Queue::mark_failed( $this->read( 2 ), 'too big' );

		$this->assertSame( str_repeat( 'é', 255 ), $this->row( 1 )->last_error );
		$this->assertSame(
			array(
				'pending'       => 1,
				'sent'          => 0,
				'failed'        => 2,
				'skipped'       => 0,
				'stuck_deletes' => 0,
			),
			Queue::counts()
		);
		$failed = Queue::failed();
		$this->assertEqualsCanonicalizing( array( '1', '2' ), wp_list_pluck( $failed, 'post_id' ) );
		$this->assertSame( 'upsert', $failed[0]->action );
		$this->assertCount( 1, Queue::failed( 1 ) );

		$this->assertSame( 1, Queue::retry_failed( 2 ) );
		$this->assertSame( 'pending', $this->row( 2 )->status );
		$this->assertSame( '0', $this->row( 2 )->attempts );
		$this->assertSame( '', $this->row( 2 )->last_error );
		$this->assertSame( 'failed', $this->row( 1 )->status );

		$this->assertSame( 1, Queue::retry_failed() );
		$this->assertSame( 0, Queue::retry_failed() );
		$this->assertCount( 3, Queue::due() );
	}

	public function test_valid_ids_lists_upserts_of_every_status_as_strings() {
		foreach ( array( 1, 2, 3 ) as $id ) {
			Queue::enqueue( $id, 'upsert' );
		}
		Queue::enqueue( 4, 'delete' );
		$this->set( 2, array( 'status' => 'sent' ) );
		$this->set( 3, array( 'status' => 'failed' ) );

		$this->assertSame( array( '1', '2', '3' ), Queue::valid_ids() );
	}

	public function test_a_skipped_post_is_counted_not_listed_and_queued_again_by_a_save() {
		$id = self::factory()->post->create();

		Queue::mark_skipped( array( $this->read( $id ) ) );

		$this->assertSame( 1, Queue::counts()['skipped'] );
		$this->assertSame( 0, Queue::counts()['pending'] );
		$this->assertSame( array(), Queue::valid_ids() );
		$this->assertFalse( Queue::lacks_posts( array( 'post' ) ) );

		wp_update_post(
			array(
				'ID'         => $id,
				'post_title' => 'Changed',
			)
		);
		$this->assertSame( 'pending', $this->row( $id )->status );
		$this->assertSame( array( (string) $id ), Queue::valid_ids() );
	}

	public function test_forget_all_empties_the_queue() {
		Queue::enqueue( 1, 'upsert' );

		Queue::forget_all();

		$this->assertNull( $this->row( 1 ) );
	}

	public function test_enqueue_all_skips_drafts_and_password_posts() {
		$page     = self::factory()->post->create( array( 'post_type' => 'page' ) );
		$post     = self::factory()->post->create();
		$draft    = self::factory()->post->create( array( 'post_status' => 'draft' ) );
		$private  = self::factory()->post->create( array( 'post_status' => 'private' ) );
		$password = self::factory()->post->create( array( 'post_password' => 'secret' ) );
		Queue::forget_all();
		Queue::enqueue( $page, 'delete' );

		$this->assertSame( 2, Queue::enqueue_all( array( 'page', 'post' ) ) );

		$this->assertEqualsCanonicalizing( array( (string) $page, (string) $post ), Queue::valid_ids() );
		$this->assertSame( 'pending', $this->row( $page )->status );
		foreach ( array( $draft, $private, $password ) as $id ) {
			$this->assertNull( $this->row( $id ) );
		}
		// Running it again counts the same posts, not the rows MySQL reports as affected.
		$this->assertSame( 2, Queue::enqueue_all( array( 'page', 'post' ) ) );
	}

	public function test_enqueue_all_refuses_attachments_and_types_that_are_not_public() {
		register_post_type( 'wprag_hidden', array( 'public' => false ) );
		self::factory()->post->create( array( 'post_type' => 'wprag_hidden' ) );
		self::factory()->post->create(
			array(
				'post_type'   => 'attachment',
				'post_status' => 'publish',
			)
		);
		Queue::forget_all();

		$this->assertSame( 0, Queue::enqueue_all( array( 'attachment', 'wprag_hidden', 'gone' ) ) );
		$this->assertSame( 0, Queue::enqueue_all( array() ) );
		$this->assertSame( array(), Queue::valid_ids() );

		unregister_post_type( 'wprag_hidden' );
	}
}
