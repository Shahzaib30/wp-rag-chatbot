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
	}

	public function tear_down() {
		global $wpdb;

		// Real tables outlive the test's transaction, so empty them by hand.
		foreach ( array( 'queue', 'rate', 'erasures' ) as $name ) {
			$table = $wpdb->prefix . 'wprag_' . $name;
			if ( $this->table_exists( $table ) ) {
				$wpdb->query( $wpdb->prepare( 'TRUNCATE TABLE %i', $table ) );
			}
		}

		parent::tear_down();
	}

	protected function table_exists( string $table ): bool {
		global $wpdb;

		return $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) === $table;
	}
}
