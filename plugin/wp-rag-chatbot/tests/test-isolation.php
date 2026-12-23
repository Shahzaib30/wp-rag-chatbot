<?php

// Tests read the real tables directly; caching would hide what is being checked.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

/**
 * Each pair is ordered by @depends: the first test leaves something behind, the second looks for it.
 */
class WPRAG_Isolation_Test extends WPRAG_TestCase {

	public function test_leaves_a_post_and_a_queue_row(): int {
		$post_id = self::factory()->post->create();
		$this->queue_post( $post_id );

		$this->assertSame( 1, $this->queued() );

		return $post_id;
	}

	/**
	 * @depends test_leaves_a_post_and_a_queue_row
	 */
	public function test_sees_neither_the_post_nor_the_row( int $post_id ) {
		$this->assertNull( get_post( $post_id ) );
		$this->assertSame( 0, $this->queued() );
	}

	public function test_commits_a_queue_row() {
		$this->queue_post( 1 );
		$GLOBALS['wpdb']->query( 'COMMIT' );

		$this->assertSame( 1, $this->queued() );
	}

	/**
	 * @depends test_commits_a_queue_row
	 */
	public function test_sees_no_committed_row() {
		$this->assertSame( 0, $this->queued() );
	}

	public function test_drops_the_tables() {
		\WPRAG\Schema::drop();

		$this->assertFalse( $this->table_exists( \WPRAG\Schema::table( 'queue' ) ) );
	}

	/**
	 * @depends test_drops_the_tables
	 */
	public function test_starts_with_the_tables_again() {
		foreach ( \WPRAG\Schema::TABLES as $name ) {
			$this->assertTrue( $this->table_exists( \WPRAG\Schema::table( $name ) ), $name );
		}
	}

	private function queue_post( int $post_id ): void {
		// Replace, not insert: saving a post has queued it already.
		$GLOBALS['wpdb']->replace(
			\WPRAG\Schema::table( 'queue' ),
			array(
				'post_id'         => $post_id,
				'action'          => 'upsert',
				'status'          => 'pending',
				'next_attempt_at' => '2026-01-01 00:00:00',
				'updated_at'      => '2026-01-01 00:00:00',
			)
		);
	}

	private function queued(): int {
		global $wpdb;

		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', \WPRAG\Schema::table( 'queue' ) ) );
	}
}
