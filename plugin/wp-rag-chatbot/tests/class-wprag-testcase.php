<?php
/**
 * Base class for tests that need the plugin's real tables.
 */

// Tests read the real tables directly; caching would hide what is being checked.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

abstract class WPRAG_TestCase extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();

		// The test library makes every new table temporary, and SHOW TABLES does not list those.
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );

		// An earlier test may have dropped the tables, and DDL is not rolled back.
		\WPRAG\Schema::install();
	}

	public function tear_down() {
		global $wpdb;

		// Rolls back the test. TRUNCATE before this would commit everything the test wrote.
		parent::tear_down();

		// Rows a test committed (any DDL commits) survive the rollback, so delete them.
		foreach ( \WPRAG\Schema::TABLES as $name ) {
			$table = \WPRAG\Schema::table( $name );
			if ( $this->table_exists( $table ) ) {
				$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', $table ) );
			}
		}

		// The test library leaves autocommit off, so the deletes need this to last.
		$wpdb->query( 'COMMIT' );
	}

	protected function table_exists( string $table ): bool {
		global $wpdb;

		return $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) === $table;
	}
}
