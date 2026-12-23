<?php
/**
 * Tests of the rate limiter.
 *
 * @package WPRAG
 */

// The limiter's own table is read and written directly.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

use WPRAG\Rate_Limiter;
use WPRAG\Rest;
use WPRAG\Schema;

class WPRAG_Rate_Limiter_Test extends WPRAG_TestCase {

	public function set_up() {
		parent::set_up();

		// Keeps a test from straddling two minute windows.
		if ( time() % 60 > 55 ) {
			sleep( 60 - time() % 60 );
		}
	}

	private function rows(): array {
		global $wpdb;

		return $wpdb->get_results( $wpdb->prepare( 'SELECT bucket, window_start, hits FROM %i ORDER BY window_start', Schema::table( 'rate' ) ), ARRAY_A );
	}

	private function insert( string $bucket, int $window_start, int $hits ): void {
		global $wpdb;

		$wpdb->insert(
			Schema::table( 'rate' ),
			array(
				'bucket'       => hash( 'sha256', $bucket ),
				'window_start' => $window_start,
				'hits'         => $hits,
			)
		);
	}

	public function test_hit_allows_up_to_the_limit_then_refuses() {
		$this->assertTrue( Rate_Limiter::hit( 'a', 3, 60 ) );
		$this->assertTrue( Rate_Limiter::hit( 'a', 3, 60 ) );
		$this->assertTrue( Rate_Limiter::hit( 'a', 3, 60 ) );
		$this->assertFalse( Rate_Limiter::hit( 'a', 3, 60 ) );
		$this->assertFalse( Rate_Limiter::hit( 'a', 3, 60 ) );
		$this->assertTrue( Rate_Limiter::hit( 'b', 3, 60 ), 'Buckets are separate.' );

		$hits = array_column( $this->rows(), 'hits', 'bucket' );
		$this->assertSame( '5', $hits[ hash( 'sha256', 'a' ) ], 'A refused request still counts.' );
		$this->assertSame( '1', $hits[ hash( 'sha256', 'b' ) ] );
	}

	public function test_hit_counts_in_one_statement_and_sees_other_increments() {
		$this->assertTrue( Rate_Limiter::hit( 'a', 10, 60 ) );

		// As if nine other requests had been counted meanwhile.
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET hits = 10', Schema::table( 'rate' ) ) );

		$queries = array();
		$log     = static function ( $query ) use ( &$queries ) {
			$queries[] = $query;
			return $query;
		};
		add_filter( 'query', $log );
		$allowed = Rate_Limiter::hit( 'a', 10, 60 );
		remove_filter( 'query', $log );

		$this->assertFalse( $allowed );
		$this->assertCount( 1, $queries );
		$this->assertStringContainsString( 'ON DUPLICATE KEY UPDATE', $queries[0] );
	}

	public function test_hit_refuses_when_the_count_cannot_be_written() {
		global $wpdb;

		$break      = static fn() => 'SELECT nothing FROM wprag_no_such_table';
		$suppressed = $wpdb->suppress_errors( true );
		add_filter( 'query', $break );
		$allowed = Rate_Limiter::hit( 'a', 10, 60 );
		remove_filter( 'query', $break );
		$wpdb->suppress_errors( $suppressed );

		$this->assertFalse( $allowed );
	}

	public function test_windows_are_separate_and_purge_removes_old_ones() {
		$current = time() - time() % 60;
		$this->insert( 'a', $current - 60, 99 );
		$this->insert( 'old', $current - 3 * DAY_IN_SECONDS, 1 );
		$this->insert( 'yesterday', $current - DAY_IN_SECONDS, 1 );

		$this->assertTrue( Rate_Limiter::hit( 'a', 1, 60 ), 'An earlier window does not count.' );

		Rate_Limiter::purge();

		$this->assertSame(
			array( hash( 'sha256', 'yesterday' ), hash( 'sha256', 'a' ), hash( 'sha256', 'a' ) ),
			array_column( $this->rows(), 'bucket' )
		);
	}

	public function test_retry_after_is_the_rest_of_the_window() {
		$expected = 60 - time() % 60;

		$this->assertEqualsWithDelta( $expected, Rate_Limiter::retry_after( 60 ), 1 );
		$this->assertGreaterThanOrEqual( 1, Rate_Limiter::retry_after( 1 ) );
		$this->assertLessThanOrEqual( DAY_IN_SECONDS, Rate_Limiter::retry_after( DAY_IN_SECONDS ) );
	}

	public function test_purge_runs_on_a_daily_event() {
		wp_clear_scheduled_hook( 'wprag_daily' );

		Rest::schedule_purge();
		$first = wp_next_scheduled( 'wprag_daily' );
		Rest::schedule_purge();

		$this->assertIsInt( $first );
		$this->assertSame( $first, wp_next_scheduled( 'wprag_daily' ) );
		$this->assertSame( 'daily', wp_get_schedule( 'wprag_daily' ) );
		$this->assertNotFalse( has_action( 'wprag_daily', array( Rate_Limiter::class, 'purge' ) ) );
		$this->assertNotFalse( has_action( 'init', array( Rest::class, 'schedule_purge' ) ) );
	}
}
