<?php
/**
 * Tests of deactivation and uninstalling.
 *
 * @package WPRAG
 */

use WPRAG\Leads;
use WPRAG\Options;
use WPRAG\Plugin;
use WPRAG\Schema;
use WPRAG\Uninstaller;

class WPRAG_Uninstall_Test extends WPRAG_TestCase {

	private const OPTIONS = array( 'wprag_settings', 'wprag_api_key', 'wprag_db_version', 'wprag_full_run', 'wprag_index_lock', 'wprag_last_index_error' );

	private array $requests = array();
	private bool $reachable = true;

	public function set_up() {
		parent::set_up();

		$this->requests  = array();
		$this->reachable = true;
		add_filter(
			'pre_http_request',
			function ( $pre, $args, $url ) {
				$this->requests[] = array( $args['method'], $url, $args['timeout'] );

				return $this->reachable ? array(
					'response' => array( 'code' => 204 ),
					'body'     => '',
				) : new WP_Error( 'http_request_failed', 'Down.' );
			},
			10,
			3
		);
		Leads::register_post_type();
	}

	public function tear_down() {
		// Dropping the tables commits, so what the test wrote is not all rolled back.
		parent::tear_down();
		foreach ( self::OPTIONS as $name ) {
			delete_option( $name );
		}
		foreach ( $this->leads() as $id ) {
			wp_delete_post( $id, true );
		}
		self::commit_transaction();
	}

	private function install_data( bool $delete ): void {
		Options::set_api_key( 'wprag_0123456789ab_' . str_repeat( 'ab', 32 ) );
		Options::update(
			array(
				'backend_url'         => 'https://api.example.test',
				'delete_on_uninstall' => $delete,
			)
		);
		update_option( 'wprag_full_run', array( 'id' => 'x' ) );
		update_option( 'wprag_index_lock', '1' );
		update_option( 'wprag_last_index_error', 'x' );
		foreach ( array( 'private', 'trash' ) as $status ) {
			self::factory()->post->create(
				array(
					'post_type'   => Leads::POST_TYPE,
					'post_status' => $status,
				)
			);
		}
		$this->schedule();
	}

	private function schedule(): void {
		wp_schedule_single_event( time() + HOUR_IN_SECONDS, 'wprag_index_tick' );
		wp_schedule_single_event( time() + HOUR_IN_SECONDS, 'wprag_daily' );
	}

	private function leads(): array {
		return get_posts(
			array(
				'post_type'   => Leads::POST_TYPE,
				'post_status' => array_values( get_post_stati() ),
				'numberposts' => -1,
				'fields'      => 'ids',
			)
		);
	}

	private function assert_no_events(): void {
		$this->assertFalse( wp_next_scheduled( 'wprag_index_tick' ) );
		$this->assertFalse( wp_next_scheduled( 'wprag_daily' ) );
		$this->assertFalse( get_option( 'wprag_index_lock' ) );
	}

	public function test_deactivation_clears_events_and_the_lock_only() {
		$this->install_data( true );

		Plugin::deactivate( false );

		$this->assert_no_events();
		$this->assertNotFalse( get_option( 'wprag_settings' ) );
		$this->assertCount( 2, $this->leads() );
		$this->assertNotFalse( has_action( 'deactivate_' . plugin_basename( WPRAG_FILE ), array( Plugin::class, 'deactivate' ) ) );
	}

	public function test_with_the_setting_off_only_events_are_cleared() {
		$this->install_data( false );

		Uninstaller::run();

		$this->assert_no_events();
		foreach ( array_diff( self::OPTIONS, array( 'wprag_index_lock' ) ) as $name ) {
			$this->assertNotFalse( get_option( $name ), $name );
		}
		$this->assertCount( 2, $this->leads() );
		foreach ( Schema::TABLES as $name ) {
			$this->assertTrue( $this->table_exists( Schema::table( $name ) ) );
		}
		$this->assertSame( array(), $this->requests );
	}

	public function test_with_the_setting_on_everything_is_removed() {
		$this->install_data( true );
		$page = self::factory()->post->create( array( 'post_type' => 'page' ) );

		Uninstaller::run();

		$this->assertSame( array( array( 'DELETE', 'https://api.example.test/v1/site-data', 5 ) ), $this->requests );
		$this->assert_no_events();
		foreach ( self::OPTIONS as $name ) {
			$this->assertFalse( get_option( $name ), $name );
		}
		$this->assertSame( array(), $this->leads() );
		foreach ( Schema::TABLES as $name ) {
			$this->assertFalse( $this->table_exists( Schema::table( $name ) ) );
		}
		$this->assertNotNull( get_post( $page ), 'Other posts stay.' );
	}

	public function test_completes_when_the_backend_is_unreachable() {
		$this->install_data( true );
		$this->reachable = false;

		Uninstaller::run();

		$this->assertCount( 1, $this->requests );
		$this->assertFalse( get_option( 'wprag_api_key' ) );
		$this->assertSame( array(), $this->leads() );
		$this->assertFalse( $this->table_exists( Schema::table( 'queue' ) ) );
	}

	public function test_network_deactivation_and_uninstall_reach_every_site() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Needs WP_MULTISITE=1.' );
		}

		$main = get_current_blog_id();
		$site = self::factory()->blog->create();

		switch_to_blog( $site );
		$this->schedule();
		restore_current_blog();

		Plugin::deactivate( true );

		$this->assertSame( $main, get_current_blog_id() );
		switch_to_blog( $site );
		$this->assert_no_events();
		Schema::install();
		$this->install_data( true );
		restore_current_blog();

		Uninstaller::run();

		$this->assertSame( $main, get_current_blog_id() );
		switch_to_blog( $site );
		$this->assertFalse( get_option( 'wprag_settings' ) );
		$this->assertSame( array(), $this->leads() );
		$this->assertFalse( $this->table_exists( Schema::table( 'queue' ) ) );
		restore_current_blog();
		wp_delete_site( $site );
	}
}
