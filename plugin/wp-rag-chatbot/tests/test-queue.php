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

	public function test_mark_failed_and_retry_failed() {
		Queue::enqueue( 1, 'upsert' );
		Queue::enqueue( 2, 'upsert' );
		Queue::enqueue( 3, 'upsert' );
		Queue::mark_failed( $this->read( 1 ), str_repeat( 'é', 300 ) );
		Queue::mark_failed( $this->read( 2 ), 'too big' );

		$this->assertSame( str_repeat( 'é', 255 ), $this->row( 1 )->last_error );
		$this->assertSame(
			array(
				'pending' => 1,
				'sent'    => 0,
				'failed'  => 2,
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
