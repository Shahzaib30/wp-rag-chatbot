<?php
/**
 * Tests for the index controls and status on the settings page.
 *
 * @package WPRAG
 */

use WPRAG\Admin;
use WPRAG\Options;
use WPRAG\Queue;

/**
 * Requests to the backend are answered by the pre_http_request filter.
 */
class WPRAG_Admin_Index_Test extends WPRAG_TestCase {

	/**
	 * The requests made, each with its method and path.
	 *
	 * @var array
	 */
	private $requests = array();

	/**
	 * What GET /v1/index/status answers, or null when the backend is down.
	 *
	 * @var array|null
	 */
	private $status;

	/**
	 * When set, every ingest request is answered with this status and error code.
	 *
	 * @var array|null
	 */
	private $ingest_error;

	public function set_up() {
		parent::set_up();
		$_GET     = array();
		$_POST    = array();
		$_REQUEST = array();

		$this->requests     = array();
		$this->ingest_error = null;
		$this->status       = array(
			'indexed'   => 12,
			'waiting'   => 2,
			'failed'    => 1,
			'last_sync' => '2026-12-23T15:01:38.727534+00:00',
			'errors'    => array(),
		);
		add_filter( 'pre_http_request', array( $this, 'fake' ), PHP_INT_MAX, 3 );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		Options::update( array( 'backend_url' => 'https://backend.test' ) );
		Options::set_api_key( $this->key() );
	}

	public function tear_down() {
		$_GET     = array();
		$_POST    = array();
		$_REQUEST = array();
		delete_option( 'wprag_full_run' );
		delete_option( 'wprag_index_lock' );
		delete_option( 'wprag_last_index_error' );
		parent::tear_down();
	}

	public function fake( $preempt, $args, $url ) {
		$path             = (string) wp_parse_url( $url, PHP_URL_PATH );
		$this->requests[] = $args['method'] . ' ' . $path;

		if ( '/v1/index/status' === $path ) {
			return null === $this->status ? new WP_Error( 'http_request_failed', 'down' ) : $this->response( 200, $this->status );
		}
		if ( '/v1/ingest/finish' === $path ) {
			return $this->response( 200, array( 'removed' => 0 ) );
		}
		if ( null !== $this->ingest_error ) {
			return $this->response(
				$this->ingest_error[0],
				array(
					'error' => array(
						'code'    => $this->ingest_error[1],
						'message' => $this->key(),
					),
				)
			);
		}

		$ids = wp_list_pluck( json_decode( $args['body'], true )['documents'], 'id' );

		return $this->response(
			202,
			array(
				'queued'   => $ids,
				'rejected' => array(),
			)
		);
	}

	private function response( $status, array $body ) {
		return array(
			'headers'  => array(),
			'body'     => wp_json_encode( $body ),
			'response' => array(
				'code'    => $status,
				'message' => '',
			),
			'cookies'  => array(),
			'filename' => null,
		);
	}

	private function key() {
		return 'wprag_0123456789ab_' . str_repeat( 'cd', 32 );
	}

	private function make_posts( $count, array $args = array() ) {
		$ids = self::factory()->post->create_many( $count, array_merge( array( 'post_type' => 'page' ), $args ) );
		Queue::forget_all();

		return $ids;
	}

	private function fail_post( $post_id, $reason ) {
		Queue::enqueue( $post_id, 'upsert' );
		foreach ( Queue::due( 100 ) as $row ) {
			if ( (int) $row->post_id === $post_id ) {
				Queue::mark_failed( $row, $reason );
			}
		}
	}

	/**
	 * Calls an AJAX handler and returns the decoded answer, or null when it died without one.
	 */
	private function call_ajax( $method, array $post = array(), $nonce = null ) {
		add_filter( 'wp_doing_ajax', '__return_true' );
		add_filter( 'wp_die_ajax_handler', array( $this, 'get_wp_die_handler' ) );
		$_POST    = $post;
		$_REQUEST = array_merge( $post, array( '_ajax_nonce' => $nonce ?? wp_create_nonce( 'wprag_admin' ) ) );

		ob_start();
		try {
			call_user_func( array( Admin::class, $method ) );
		} catch ( WPDieException $e ) {
			unset( $e );
		} finally {
			$output = ob_get_clean();
		}

		return json_decode( $output, true );
	}

	public function data_handlers() {
		return array(
			'start'   => array( 'wprag_index_start', 'ajax_index_start' ),
			'tick'    => array( 'wprag_index_tick', 'ajax_index_tick' ),
			'status'  => array( 'wprag_index_status', 'ajax_index_status' ),
			'retry'   => array( 'wprag_index_retry', 'ajax_index_retry' ),
			'dismiss' => array( 'wprag_index_dismiss', 'ajax_index_dismiss' ),
		);
	}

	/**
	 * @dataProvider data_handlers
	 */
	public function test_each_action_is_registered_for_logged_in_users_only( $action, $method ) {
		Admin::register();

		$this->assertNotFalse( has_action( 'wp_ajax_' . $action, array( Admin::class, $method ) ) );
		$this->assertFalse( has_action( 'wp_ajax_nopriv_' . $action ) );
	}

	/**
	 * @dataProvider data_handlers
	 */
	public function test_each_action_refuses_a_subscriber( $action, $method ) {
		$ids = $this->make_posts( 1 );
		$this->fail_post( $ids[0], 'render_failed' );
		update_option( 'wprag_last_index_error', 'invalid_key' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );

		$result = $this->call_ajax( $method );

		$this->assertFalse( $result['success'] );
		$this->assertSame( 'forbidden', $result['data']['code'] );
		$this->assertNothingHappened();
	}

	/**
	 * @dataProvider data_handlers
	 */
	public function test_each_action_refuses_a_bad_nonce( $action, $method ) {
		$ids = $this->make_posts( 1 );
		$this->fail_post( $ids[0], 'render_failed' );
		update_option( 'wprag_last_index_error', 'invalid_key' );

		$this->assertNull( $this->call_ajax( $method, array(), 'wrong' ) );
		$this->assertNothingHappened();
	}

	private function assertNothingHappened() {
		$this->assertSame( 1, Queue::counts()['failed'] );
		$this->assertSame( 0, Queue::counts()['pending'] );
		$this->assertSame( 'invalid_key', get_option( 'wprag_last_index_error' ) );
		$this->assertFalse( get_option( 'wprag_full_run' ) );
		$this->assertSame( array(), $this->requests );
	}

	public function test_start_queues_every_published_page_and_returns_the_count() {
		$this->make_posts( 3 );
		$this->make_posts( 1, array( 'post_status' => 'draft' ) );

		$result = $this->call_ajax( 'ajax_index_start' );

		$this->assertTrue( $result['success'] );
		$this->assertSame( array( 'queued' => 3 ), $result['data'] );
		$this->assertSame( 3, Queue::counts()['pending'] );
	}

	public function test_start_is_refused_while_not_configured() {
		delete_option( 'wprag_api_key' );
		$this->make_posts( 1 );

		$result = $this->call_ajax( 'ajax_index_start' );

		$this->assertFalse( $result['success'] );
		$this->assertSame( 'wprag_not_configured', $result['data']['code'] );
		$this->assertSame( 0, Queue::counts()['pending'] );
		$this->assertFalse( get_option( 'wprag_full_run' ) );
	}

	public function test_tick_sends_one_batch_and_returns_what_remains() {
		$this->make_posts( 25 );
		Admin::index_start();

		$result = $this->call_ajax( 'ajax_index_tick' );

		$this->assertTrue( $result['success'] );
		$data = $result['data'];
		$this->assertSame( 20, $data['sent'] );
		$this->assertSame( 0, $data['failed'] );
		$this->assertSame( 5, $data['remaining'] );
		$this->assertNull( $data['error'] );
		$this->assertSame( 5, $data['counts']['pending'] );
		$this->assertSame( 20, $data['counts']['sent'] );
		$this->assertTrue( $data['run_open'] );
		$this->assertSame( array( 'POST /v1/ingest' ), $this->requests );

		$data = Admin::index_tick();
		$this->assertSame( 0, $data['remaining'] );
		$this->assertFalse( $data['run_open'] );
	}

	public function test_tick_returns_at_once_when_another_run_holds_the_lock() {
		$this->make_posts( 1 );
		Admin::index_start();
		add_option( 'wprag_index_lock', time(), '', false );

		$data = Admin::index_tick();

		$this->assertSame( 'locked', $data['error'] );
		$this->assertSame( Admin::message_for( 'locked' ), $data['message'] );
		$this->assertSame( 1, $data['counts']['pending'] );
		$this->assertSame( array(), $this->requests );
	}

	public function test_tick_passes_on_only_known_error_codes() {
		$this->make_posts( 1 );
		Admin::index_start();
		$this->ingest_error = array( 401, str_repeat( 'ab', 20 ) );

		$result = $this->call_ajax( 'ajax_index_tick' );

		$this->assertSame( 'wprag_error', $result['data']['error'] );
		$this->assertStringNotContainsString( 'abababab', wp_json_encode( $result ) );
		$this->assertStringNotContainsString( 'cdcd', wp_json_encode( $result ) );
	}

	public function test_status_returns_local_and_backend_counts() {
		update_option( 'timezone_string', 'Asia/Karachi' );
		update_option( 'date_format', 'Y-m-d' );
		update_option( 'time_format', 'H:i' );
		$this->make_posts( 2 );
		Admin::index_start();

		$result = $this->call_ajax( 'ajax_index_status' );

		$data = $result['data'];
		$this->assertSame( 2, $data['counts']['pending'] );
		$this->assertSame( 0, $data['counts']['stuck_deletes'] );
		$this->assertSame(
			array(
				'indexed'   => 12,
				'waiting'   => 2,
				'failed'    => 1,
				'last_sync' => '2026-12-23 20:01',
			),
			$data['backend']
		);
		$this->assertTrue( $data['configured'] );
		$this->assertTrue( $data['run_open'] );
		$this->assertNull( $data['last_error'] );
		$this->assertSame( array(), $data['failures'] );
	}

	public function test_status_keeps_the_local_counts_when_the_backend_is_down() {
		$this->make_posts( 2 );
		Admin::index_start();
		$this->status = null;

		$data = $this->call_ajax( 'ajax_index_status' )['data'];

		$this->assertSame( array( 'error' => 'wprag_unreachable' ), $data['backend'] );
		$this->assertSame( Admin::message_for( 'wprag_unreachable' ), $data['backend_message'] );
		$this->assertSame( 2, $data['counts']['pending'] );
	}

	public function test_status_refuses_an_answer_that_is_not_a_status() {
		$this->status = array( 'hello' => 'world' );

		$this->assertSame( array( 'error' => 'wprag_bad_response' ), Admin::index_status()['backend'] );
	}

	public function test_status_merges_the_failures_of_both_sides() {
		list( $local, $remote ) = $this->make_posts( 2 );
		wp_update_post(
			array(
				'ID'         => $local,
				'post_title' => 'Tom &amp; Jerry',
			)
		);
		wp_update_post(
			array(
				'ID'         => $remote,
				'post_title' => 'Remote page',
			)
		);
		Queue::forget_all();
		Queue::enqueue( $remote, 'upsert' );
		Queue::mark_sent( Queue::due() );
		$this->fail_post( $local, 'render_failed' );
		$this->status['errors'] = array(
			array(
				'id'    => (string) $remote,
				'title' => 'Old title',
				'error' => 'embedding failed (RuntimeError)',
			),
			array(
				'id'    => (string) $local,
				'title' => 'x',
				'error' => 'older',
			),
			array(
				'id'    => 'sku-9',
				'title' => '<img src=x>',
				'error' => '<b>bad</b>',
			),
		);

		$failures = Admin::index_status()['failures'];

		$this->assertSame(
			array(
				array(
					'post_id' => $local,
					'title'   => 'Tom & Jerry',
					'link'    => get_edit_post_link( $local, 'raw' ),
					'reason'  => Admin::message_for( 'render_failed' ),
					'retry'   => true,
				),
				array(
					'post_id' => $remote,
					'title'   => 'Remote page',
					'link'    => get_edit_post_link( $remote, 'raw' ),
					'reason'  => 'embedding failed (RuntimeError)',
					'retry'   => true,
				),
				// Untrusted text is passed as it is: the script shows it as text.
				array(
					'post_id' => 0,
					'title'   => '<img src=x>',
					'link'    => '',
					'reason'  => '<b>bad</b>',
					'retry'   => false,
				),
			),
			$failures
		);
	}

	public function test_a_reason_without_a_text_is_shown_as_its_code_only_if_it_looks_like_one() {
		list( $first, $second ) = $this->make_posts( 2 );
		$this->fail_post( $first, 'brand_new_reason' );
		$this->fail_post( $second, 'Something long with ' . $this->key() );

		$reasons = wp_list_pluck( Admin::index_status()['failures'], 'reason', 'post_id' );

		$this->assertSame( 'brand_new_reason', $reasons[ $first ] );
		$this->assertSame( Admin::message_for( 'wprag_error' ), $reasons[ $second ] );
	}

	public function test_status_reports_the_last_index_error_until_it_is_dismissed() {
		update_option( 'wprag_last_index_error', 'invalid_key' );

		$this->assertSame(
			array(
				'code'    => 'invalid_key',
				'message' => Admin::message_for( 'invalid_key' ),
			),
			Admin::index_status()['last_error']
		);

		$this->assertTrue( $this->call_ajax( 'ajax_index_dismiss' )['success'] );
		$this->assertFalse( get_option( 'wprag_last_index_error' ) );
		$this->assertNull( Admin::index_status()['last_error'] );
	}

	public function test_retry_puts_every_failed_row_back_to_pending() {
		list( $first, $second ) = $this->make_posts( 2 );
		$this->fail_post( $first, 'render_failed' );
		$this->fail_post( $second, 'too_large' );

		$result = $this->call_ajax( 'ajax_index_retry' );

		$this->assertSame( 2, $result['data']['retried'] );
		$this->assertSame( 2, Queue::counts()['pending'] );
		$this->assertSame( 0, Queue::counts()['failed'] );
	}

	public function test_retry_with_a_post_id_retries_that_row_only() {
		list( $first, $second ) = $this->make_posts( 2 );
		$this->fail_post( $first, 'render_failed' );
		$this->fail_post( $second, 'too_large' );

		$result = $this->call_ajax( 'ajax_index_retry', array( 'post_id' => (string) $second ) );

		$this->assertSame( 1, $result['data']['retried'] );
		$this->assertSame( 1, Queue::counts()['pending'] );
		$this->assertSame( (string) $second, Queue::due()[0]->post_id );
	}

	public function test_retry_with_a_bad_post_id_retries_nothing() {
		$ids = $this->make_posts( 1 );
		$this->fail_post( $ids[0], 'render_failed' );

		$result = $this->call_ajax( 'ajax_index_retry', array( 'post_id' => 'abc' ) );

		$this->assertSame( 0, $result['data']['retried'] );
		$this->assertSame( 1, Queue::counts()['failed'] );
	}

	public function test_retry_queues_again_what_the_backend_could_not_index() {
		list( $first, $second ) = $this->make_posts( 2 );
		foreach ( array( $first, $second ) as $id ) {
			Queue::enqueue( $id, 'upsert' );
		}
		Queue::mark_sent( Queue::due() );
		$this->status['errors'] = array(
			array(
				'id'    => (string) $first,
				'title' => 'a',
				'error' => 'x',
			),
			array(
				'id'    => (string) $second,
				'title' => 'b',
				'error' => 'x',
			),
			array(
				'id'    => '999999',
				'title' => 'gone',
				'error' => 'x',
			),
		);

		$this->assertSame( 1, Admin::index_retry( $first )['retried'] );
		$this->assertSame( 1, Queue::counts()['pending'] );

		Queue::mark_sent( Queue::due() );
		$this->assertSame( 2, Admin::index_retry()['retried'] );
		$this->assertSame( 2, Queue::counts()['pending'] );
	}

	public function test_no_response_contains_the_key() {
		$ids = $this->make_posts( 1 );
		Admin::index_start();
		$this->fail_post( $ids[0], $this->key() );
		update_option( 'wprag_last_index_error', $this->key() );
		$this->status['errors']    = array(
			array(
				'id'    => $this->key(),
				'title' => 'Key ' . $this->key(),
				'error' => $this->key(),
			),
		);
		$this->status['last_sync'] = $this->key();
		$this->status['extra']     = $this->key();

		$answers = array();
		foreach ( wp_list_pluck( $this->data_handlers(), 1 ) as $method ) {
			$answers[] = wp_json_encode( $this->call_ajax( $method ) );
		}
		$this->status = null;
		$answers[]    = wp_json_encode( $this->call_ajax( 'ajax_index_status' ) );

		$this->assertStringNotContainsString( 'cdcd', implode( '', $answers ) );
	}

	public function test_start_reports_that_the_pages_could_not_be_queued() {
		global $wpdb;

		$this->make_posts( 1 );
		$break = static function ( $query ) {
			return str_contains( $query, "SELECT ID, 'upsert'" ) ? 'BROKEN' : $query;
		};
		add_filter( 'query', $break );
		$suppressed = $wpdb->suppress_errors();

		$result = $this->call_ajax( 'ajax_index_start' );

		$wpdb->suppress_errors( $suppressed );
		remove_filter( 'query', $break );
		$this->assertFalse( $result['success'] );
		$this->assertSame(
			array(
				'code'    => 'wprag_queue_failed',
				'message' => 'The pages could not be queued. Please try again.',
			),
			$result['data']
		);
	}

	public function test_the_indexer_codes_have_their_own_texts() {
		$codes    = array( 'incomplete_list', 'wprag_queue_failed', 'render_interrupted', 'wprag_database_error', 'wprag_error' );
		$messages = array_map( array( Admin::class, 'message_for' ), $codes );

		$this->assertSame( $messages, array_unique( $messages ) );
		$this->assertSame( "The site's page list could not be confirmed, so nothing was removed from the chat service. Run the index again.", $messages[0] );

		update_option( 'wprag_last_index_error', 'incomplete_list' );
		$this->assertSame(
			array(
				'code'    => 'incomplete_list',
				'message' => $messages[0],
			),
			Admin::index_status()['last_error']
		);
	}

	public function test_the_secret_alone_is_taken_out_of_the_backend_s_texts() {
		$secret                 = str_repeat( 'cd', 32 );
		$this->status['errors'] = array(
			array(
				'id'    => 'x',
				'title' => 'T ' . $secret,
				'error' => 'bad token ' . $secret,
			),
		);

		$this->assertStringNotContainsString( 'cdcd', wp_json_encode( Admin::index_status() ) );
	}

	public function test_more_than_50_failures_are_announced_and_retried_once_each() {
		$ids = $this->make_posts( 51 );
		foreach ( $ids as $id ) {
			Queue::enqueue( $id, 'upsert' );
		}
		foreach ( Queue::due( 100 ) as $row ) {
			Queue::mark_failed( $row, 'render_failed' );
		}
		$listed                 = array_map( 'intval', wp_list_pluck( Queue::failed(), 'post_id' ) );
		$unlisted               = array_values( array_diff( $ids, $listed ) )[0];
		$this->status['errors'] = array(
			array(
				'id'    => (string) $unlisted,
				'title' => 'a',
				'error' => 'x',
			),
			array(
				'id'    => (string) $listed[0],
				'title' => 'b',
				'error' => 'x',
			),
		);

		$status = Admin::index_status();
		$this->assertSame( 'Showing 50 of 51', $status['failures_note'] );

		$this->assertSame( 51, Admin::index_retry()['retried'] );
		$this->assertSame( 51, Queue::counts()['pending'] );
		$this->assertSame( '', Admin::index_status()['failures_note'] );
	}

	public function test_the_page_says_whether_a_run_is_open() {
		$this->assertStringContainsString( 'data-run-open="0"', $this->page() );

		Admin::index_start();

		$this->assertStringContainsString( 'data-run-open="1"', $this->page() );
		$this->assertStringContainsString( 'id="wprag-index-failures-note"', $this->page() );
	}

	public function test_the_loop_s_rules_load_before_the_page_s_script() {
		unset( $GLOBALS['wp_scripts'] );

		Admin::enqueue( 'toplevel_page_wprag' );

		$this->assertTrue( wp_script_is( 'wprag-index-loop' ) );
		$this->assertContains( 'wprag-index-loop', wp_scripts()->registered['wprag-settings']->deps );
		unset( $GLOBALS['wp_scripts'], $GLOBALS['wp_styles'] );
	}

	public function test_the_page_has_the_index_controls() {
		$page = $this->page();

		$this->assertMatchesRegularExpression( '/<button type="button"[^>]*id="wprag-index-start"[^>]*>Index my site</', $page );
		$this->assertDoesNotMatchRegularExpression( '/id="wprag-index-start"[^>]*disabled/', $page );
		$this->assertStringContainsString( 'continues in the background', $page );
		$this->assertStringContainsString( 'id="wprag-index-failures"', $page );
	}

	public function test_the_button_is_disabled_while_not_configured() {
		delete_option( 'wprag_api_key' );

		$this->assertMatchesRegularExpression( '/id="wprag-index-start"[^>]*disabled/', $this->page() );
	}

	public function test_the_script_gets_its_texts_and_no_key() {
		unset( $GLOBALS['wp_scripts'] );

		Admin::enqueue( 'toplevel_page_wprag' );

		$data = wp_scripts()->get_data( 'wprag-settings', 'data' );
		$this->assertStringContainsString( 'confirmRestart', $data );
		$this->assertStringContainsString( 'Sent %1$s of %2$s', str_replace( '\\/', '/', $data ) );
		$this->assertStringNotContainsString( 'cdcd', $data );
		unset( $GLOBALS['wp_scripts'], $GLOBALS['wp_styles'] );
	}

	private function page() {
		ob_start();
		Admin::render_settings();

		return ob_get_clean();
	}
}
