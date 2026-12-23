<?php

// Tests read the real tables directly; caching would hide what is being checked.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

class WPRAG_Schema_Test extends WPRAG_TestCase {

	public function test_install_creates_three_tables() {
		\WPRAG\Schema::install();

		foreach ( \WPRAG\Schema::TABLES as $name ) {
			$this->assertTrue( $this->table_exists( \WPRAG\Schema::table( $name ) ), $name );
		}
		$this->assertSame( \WPRAG\Schema::DB_VERSION, (int) get_option( 'wprag_db_version' ) );
	}

	public function test_tables_use_the_site_prefix() {
		$this->assertSame( $GLOBALS['wpdb']->prefix . 'wprag_queue', \WPRAG\Schema::table( 'queue' ) );
	}

	public function test_tables_have_the_expected_columns_keys_and_engine() {
		\WPRAG\Schema::drop();
		\WPRAG\Schema::install();

		$this->assertSame(
			array( 'post_id', 'action', 'status', 'attempts', 'next_attempt_at', 'last_error', 'updated_at', 'version' ),
			$this->columns( 'queue' )
		);
		$this->assertSame( array( 'bucket', 'window_start', 'hits' ), $this->columns( 'rate' ) );
		$this->assertSame( array( 'conversation_id', 'attempts', 'next_attempt_at', 'created_at' ), $this->columns( 'erasures' ) );

		$this->assertSame( array( 'post_id' ), $this->index_columns( 'queue', 'PRIMARY' ) );
		$this->assertSame( array( 'status', 'next_attempt_at' ), $this->index_columns( 'queue', 'status_next_attempt' ) );
		$this->assertSame( array( 'bucket', 'window_start' ), $this->index_columns( 'rate', 'PRIMARY' ) );
		$this->assertSame( array( 'conversation_id' ), $this->index_columns( 'erasures', 'PRIMARY' ) );

		global $wpdb;
		foreach ( \WPRAG\Schema::TABLES as $name ) {
			$status = $wpdb->get_row( $wpdb->prepare( 'SHOW TABLE STATUS LIKE %s', $wpdb->esc_like( \WPRAG\Schema::table( $name ) ) ) );
			$this->assertSame( 'InnoDB', $status->Engine, $name ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		}
	}

	public function test_maybe_upgrade_installs_when_version_is_missing() {
		\WPRAG\Schema::drop();
		delete_option( 'wprag_db_version' );

		\WPRAG\Schema::maybe_upgrade();

		foreach ( \WPRAG\Schema::TABLES as $name ) {
			$this->assertTrue( $this->table_exists( \WPRAG\Schema::table( $name ) ), $name );
		}
		$this->assertSame( \WPRAG\Schema::DB_VERSION, (int) get_option( 'wprag_db_version' ) );
	}

	public function test_maybe_upgrade_adds_the_version_column_to_an_older_queue() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange -- Recreating the old table.
		$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i DROP COLUMN version', \WPRAG\Schema::table( 'queue' ) ) );
		update_option( 'wprag_db_version', 1 );

		\WPRAG\Schema::maybe_upgrade();

		$this->assertContains( 'version', $this->columns( 'queue' ) );
	}

	public function test_maybe_upgrade_does_nothing_when_version_matches() {
		\WPRAG\Schema::drop();
		update_option( 'wprag_db_version', \WPRAG\Schema::DB_VERSION );

		\WPRAG\Schema::maybe_upgrade();

		$this->assertFalse( $this->table_exists( \WPRAG\Schema::table( 'queue' ) ) );
	}

	public function test_install_twice_is_harmless() {
		global $wpdb;
		\WPRAG\Schema::install();
		$wpdb->insert(
			\WPRAG\Schema::table( 'queue' ),
			array(
				'post_id'         => 7,
				'action'          => 'upsert',
				'status'          => 'pending',
				'next_attempt_at' => '2026-01-01 00:00:00',
				'updated_at'      => '2026-01-01 00:00:00',
			)
		);

		\WPRAG\Schema::install();

		$this->assertSame( '', $wpdb->last_error );
		$this->assertSame(
			'7',
			$wpdb->get_var( $wpdb->prepare( 'SELECT post_id FROM %i', \WPRAG\Schema::table( 'queue' ) ) )
		);
	}

	public function test_drop_removes_the_tables_and_the_version() {
		\WPRAG\Schema::install();

		\WPRAG\Schema::drop();

		foreach ( \WPRAG\Schema::TABLES as $name ) {
			$this->assertFalse( $this->table_exists( \WPRAG\Schema::table( $name ) ), $name );
		}
		$this->assertFalse( get_option( 'wprag_db_version' ) );
	}

	public function test_failed_table_creation_leaves_the_version_unset_and_is_retried() {
		\WPRAG\Schema::drop();
		$fail_rate = static function ( string $query ): string {
			$creates_rate = str_starts_with( ltrim( $query ), 'CREATE TABLE' ) && str_contains( $query, 'wprag_rate' );
			return $creates_rate ? 'SELECT 1' : $query;
		};
		add_filter( 'query', $fail_rate );

		\WPRAG\Schema::install();

		$this->assertFalse( $this->table_exists( \WPRAG\Schema::table( 'rate' ) ) );
		$this->assertFalse( get_option( 'wprag_db_version' ) );

		remove_filter( 'query', $fail_rate );
		\WPRAG\Schema::maybe_upgrade();

		$this->assertTrue( $this->table_exists( \WPRAG\Schema::table( 'rate' ) ) );
		$this->assertSame( \WPRAG\Schema::DB_VERSION, (int) get_option( 'wprag_db_version' ) );
	}

	public function test_boot_and_activation_hooks_are_registered() {
		$this->assertSame( 10, has_action( 'plugins_loaded', array( \WPRAG\Plugin::class, 'boot' ) ) );
		$this->assertSame(
			10,
			has_action( 'activate_' . plugin_basename( WPRAG_FILE ), array( \WPRAG\Schema::class, 'install' ) )
		);
	}

	private function columns( string $name ): array {
		global $wpdb;

		return $wpdb->get_col( $wpdb->prepare( 'SHOW COLUMNS FROM %i', \WPRAG\Schema::table( $name ) ) );
	}

	private function index_columns( string $name, string $index ): array {
		global $wpdb;

		$rows = $wpdb->get_results( $wpdb->prepare( 'SHOW INDEX FROM %i WHERE Key_name = %s', \WPRAG\Schema::table( $name ), $index ) );

		return wp_list_pluck( $rows, 'Column_name' );
	}
}
