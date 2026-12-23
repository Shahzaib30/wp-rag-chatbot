<?php
/**
 * Tests for the settings page and the connection test.
 *
 * @package WPRAG
 */

use WPRAG\Admin;
use WPRAG\Options;
use WPRAG\Plugin;

/**
 * Requests to the backend are answered by the pre_http_request filter.
 */
class WPRAG_Admin_Test extends WPRAG_TestCase {

	/**
	 * The requests made, each with its URL and arguments.
	 *
	 * @var array
	 */
	private $requests = array();

	/**
	 * What the backend answers.
	 *
	 * @var array
	 */
	private $answer;

	public function set_up() {
		parent::set_up();
		$_GET     = array();
		$_POST    = array();
		$_REQUEST = array();

		$this->requests = array();
		$this->respond( 200, array( 'site' => 'Shop' ) );
		add_filter( 'pre_http_request', array( $this, 'fake' ), PHP_INT_MAX, 3 );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	public function tear_down() {
		$_GET     = array();
		$_POST    = array();
		$_REQUEST = array();
		unset( $GLOBALS['wp_scripts'], $GLOBALS['wp_styles'] );
		parent::tear_down();
	}

	public function fake( $preempt, $args, $url ) {
		$this->requests[] = compact( 'url', 'args' );

		return $this->answer;
	}

	private function respond( $status, array $body ) {
		$this->answer = array(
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

	private function key( $last = '9f3a' ) {
		return 'wprag_0123456789ab_' . str_repeat( 'cd', 30 ) . $last;
	}

	private function configure() {
		Options::update( array( 'backend_url' => 'https://backend.test' ) );
		Options::set_api_key( $this->key() );
	}

	/**
	 * What a browser posts for the form: unticked boxes and an empty selection are not there.
	 */
	private function submit( array $fields = array(), array $extra = array() ) {
		$form = array_merge(
			array(
				'backend_url'    => 'https://backend.test',
				'color'          => '#aa0000',
				'greeting'       => 'Hello',
				'position'       => 'left',
				'dont_know_text' => 'No idea.',
			),
			$fields
		);

		$_POST    = wp_slash( array_merge( array( 'wprag' => $form ), $extra ) );
		$_REQUEST = array( '_wpnonce' => wp_create_nonce( 'wprag_save_settings' ) );

		return Admin::save();
	}

	private function query_of( $url ) {
		wp_parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );

		return $query;
	}

	private function page( array $query = array() ) {
		$_GET = $query;
		ob_start();
		Admin::render_settings();

		return ob_get_clean();
	}

	private function call_ajax( $nonce = null ) {
		add_filter( 'wp_doing_ajax', '__return_true' );
		add_filter( 'wp_die_ajax_handler', array( $this, 'get_wp_die_handler' ) );
		$_REQUEST = array( '_ajax_nonce' => $nonce ?? wp_create_nonce( 'wprag_admin' ) );

		ob_start();
		try {
			Admin::test_connection();
		} catch ( WPDieException $e ) {
			unset( $e );
		}

		return json_decode( ob_get_clean(), true );
	}

	public function test_boot_registers_the_hooks() {
		Plugin::boot();

		$this->assertNotFalse( has_action( 'admin_menu', array( Admin::class, 'register_menu' ) ) );
		$this->assertNotFalse( has_action( 'admin_enqueue_scripts', array( Admin::class, 'enqueue' ) ) );
		$this->assertNotFalse( has_action( 'admin_post_wprag_save_settings', array( Admin::class, 'handle_save' ) ) );
		$this->assertNotFalse( has_action( 'wp_ajax_wprag_test_connection', array( Admin::class, 'test_connection' ) ) );
		$this->assertFalse( has_action( 'wp_ajax_nopriv_wprag_test_connection' ) );
	}

	public function test_menu_needs_manage_options() {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';

		Admin::register_menu();

		global $menu;
		$items = array_values( wp_list_filter( $menu, array( 2 => 'wprag' ) ) );
		$this->assertSame( 'RAG Chatbot', $items[0][0] );
		$this->assertSame( 'manage_options', $items[0][1] );
	}

	public function test_saving_without_the_capability_dies_with_403() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );

		try {
			$this->submit();
			$this->fail( 'Expected WPDieException.' );
		} catch ( WPDieException $e ) {
			$this->assertSame( 403, $e->getCode() );
		}
		$this->assertFalse( get_option( Options::OPTION ) );
	}

	public function test_saving_with_a_bad_nonce_dies() {
		$_POST    = array( 'wprag' => array( 'greeting' => 'Forged' ) );
		$_REQUEST = array( '_wpnonce' => 'wrong' );

		try {
			Admin::save();
			$this->fail( 'Expected WPDieException.' );
		} catch ( WPDieException $e ) {
			$this->assertSame( 403, $e->getCode() );
		}
		$this->assertFalse( get_option( Options::OPTION ) );
	}

	public function test_a_valid_save_stores_sanitized_values() {
		$target = $this->submit(
			array(
				'greeting'        => "  It's <b>here</b>  ",
				'color'           => 'red',
				'lead_after'      => '500',
				'post_types'      => array( 'page', 'nonsense' ),
				'trusted_proxies' => "10.0.0.1\r\nbad\r\n192.168.0.0/24",
				'enabled'         => '1',
				'unknown'         => 'x',
			)
		);

		$saved = get_option( Options::OPTION );
		$this->assertSame( "It's here", $saved['greeting'] );
		$this->assertSame( '#1f6feb', $saved['color'] );
		$this->assertSame( 'left', $saved['position'] );
		$this->assertSame( 50, $saved['lead_after'] );
		$this->assertSame( array( 'page' ), $saved['post_types'] );
		$this->assertSame( array( '10.0.0.1', '192.168.0.0/24' ), $saved['trusted_proxies'] );
		$this->assertTrue( $saved['enabled'] );
		$this->assertArrayNotHasKey( 'unknown', $saved );
		$this->assertStringStartsWith( admin_url( 'admin.php?page=wprag' ), $target );
		$this->assertSame( '1', $this->query_of( $target )['wprag_saved'] );
	}

	public function test_unticked_boxes_and_no_post_types_are_saved() {
		Options::update(
			array(
				'enabled'             => true,
				'lead_skippable'      => true,
				'delete_on_uninstall' => true,
				'post_types'          => array( 'page', 'post' ),
				'trusted_proxies'     => array( '10.0.0.1' ),
			)
		);

		$this->submit( array( 'trusted_proxies' => '' ) );

		$this->assertFalse( Options::get( 'enabled' ) );
		$this->assertFalse( Options::get( 'lead_skippable' ) );
		$this->assertFalse( Options::get( 'delete_on_uninstall' ) );
		$this->assertSame( array(), Options::get( 'post_types' ) );
		$this->assertSame( array(), Options::get( 'trusted_proxies' ) );
	}

	public function test_a_refused_address_keeps_the_old_one_and_says_so() {
		$this->configure();

		$target = $this->submit( array( 'backend_url' => 'http://elsewhere.test' ) );

		$this->assertSame( 'https://backend.test', Options::backend_url() );
		$this->assertStringContainsString( 'address was not accepted', $this->page( $this->query_of( $target ) ) );
	}

	public function test_an_emptied_address_is_saved() {
		$this->configure();

		$this->submit( array( 'backend_url' => '' ) );

		$this->assertSame( '', Options::backend_url() );
		$this->assertCount( 0, $this->requests );
	}

	public function test_a_new_key_is_saved() {
		$this->submit( array(), array( 'wprag_api_key' => ' ' . $this->key( 'beef' ) . ' ' ) );

		$this->assertSame( $this->key( 'beef' ), Options::api_key() );
	}

	public function test_an_empty_key_field_keeps_the_old_key() {
		Options::set_api_key( $this->key() );

		$this->submit( array(), array( 'wprag_api_key' => '' ) );

		$this->assertSame( $this->key(), Options::api_key() );
	}

	public function test_a_malformed_key_shows_an_error_and_keeps_the_old_key() {
		Options::set_api_key( $this->key() );

		$target = $this->submit(
			array(),
			array(
				'wprag_api_key'    => 'wprag_secretive',
				'wprag_remove_key' => '1',
			)
		);

		$this->assertSame( $this->key(), Options::api_key() );
		$this->assertStringNotContainsString( 'secretive', $target );
		$page = $this->page( $this->query_of( $target ) );
		$this->assertStringContainsString( 'notice-error', $page );
		$this->assertStringContainsString( 'API key was not saved', $page );
	}

	public function test_the_saved_key_can_be_removed() {
		$this->configure();

		$this->submit( array(), array( 'wprag_remove_key' => '1' ) );

		$this->assertSame( 'none', Options::key_source() );
		$this->assertFalse( get_option( 'wprag_api_key' ) );
		$this->assertCount( 0, $this->requests );
	}

	public function test_a_save_sends_the_backend_its_settings() {
		Options::set_api_key( $this->key() );

		$target = $this->submit();

		$this->assertCount( 1, $this->requests );
		$this->assertSame( 'https://backend.test/v1/site/settings', $this->requests[0]['url'] );
		$this->assertSame( 'PUT', $this->requests[0]['args']['method'] );
		$this->assertSame(
			array(
				'dont_know_text' => 'No idea.',
				'language'       => get_locale(),
			),
			json_decode( $this->requests[0]['args']['body'], true )
		);
		$this->assertArrayNotHasKey( 'wprag_push_error', $this->query_of( $target ) );
		$this->assertStringContainsString( 'notice-success', $this->page( $this->query_of( $target ) ) );
	}

	public function test_a_long_locale_is_cut_to_what_the_backend_accepts() {
		Options::set_api_key( $this->key() );
		add_filter(
			'locale',
			static function () {
				return 'de_DE_formal';
			}
		);

		$this->submit();

		$this->assertSame( 'de_DE', json_decode( $this->requests[0]['args']['body'], true )['language'] );
	}

	public function test_an_unknown_code_does_not_reach_the_address() {
		Options::set_api_key( $this->key() );
		$this->respond( 401, array( 'error' => array( 'code' => str_repeat( 'ab', 20 ) ) ) );

		$target = $this->submit();

		$this->assertSame( 'wprag_error', $this->query_of( $target )['wprag_push_error'] );
		$this->assertStringNotContainsString( 'abababab', $target );
	}

	public function test_the_connection_test_passes_on_only_known_codes() {
		$this->configure();
		$this->respond( 401, array( 'error' => array( 'code' => str_repeat( 'ab', 20 ) ) ) );

		$result = $this->call_ajax();

		$this->assertSame( 'wprag_error', $result['code'] );
		$this->assertSame( Admin::message_for( 'wprag_error' ), $result['message'] );
	}

	public function test_the_notice_arguments_are_removed_from_the_address_bar() {
		Admin::register();

		$args = wp_removable_query_args();

		foreach ( array( 'wprag_saved', 'wprag_bad_key', 'wprag_bad_url', 'wprag_push_error' ) as $name ) {
			$this->assertContains( $name, $args );
		}
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_a_stored_key_can_be_removed_while_the_constant_is_in_use() {
		Options::set_api_key( $this->key( 'beef' ) );
		define( 'WPRAG_API_KEY', $this->key( 'c0de' ) );

		$this->assertStringContainsString( 'name="wprag_remove_key"', $this->page() );

		$this->submit( array(), array( 'wprag_remove_key' => '1' ) );

		$this->assertFalse( get_option( 'wprag_api_key' ) );
		$this->assertStringNotContainsString( 'name="wprag_remove_key"', $this->page() );
	}

	public function test_a_failed_update_of_the_backend_warns_and_keeps_the_save() {
		Options::set_api_key( $this->key() );
		$this->respond( 401, array( 'error' => array( 'code' => 'invalid_key' ) ) );

		$target = $this->submit();

		$this->assertSame( 'Hello', Options::get( 'greeting' ) );
		$this->assertSame( 'invalid_key', $this->query_of( $target )['wprag_push_error'] );
		$page = $this->page( $this->query_of( $target ) );
		$this->assertStringContainsString( 'notice-warning', $page );
		$this->assertStringContainsString( 'chat service could not be updated', $page );
		$this->assertStringContainsString( esc_html( Admin::message_for( 'invalid_key' ) ), $page );
	}

	public function test_the_page_shows_only_the_last_four_characters_of_the_key() {
		$this->configure();

		$page = $this->page();

		$this->assertStringContainsString( 'Saved key ends in 9f3a', $page );
		$this->assertStringNotContainsString( 'cdcd', $page );
		$this->assertStringNotContainsString( '0123456789ab', $page );
		$this->assertMatchesRegularExpression( '/<input type="password"[^>]*name="wprag_api_key"[^>]*value=""/', $page );
		$this->assertStringContainsString( 'unencrypted', $page );
		$this->assertStringContainsString( 'name="wprag_remove_key"', $page );
		foreach ( array( 'Connection', 'Widget', 'Indexing', 'Leads', 'Limits', 'Privacy and data' ) as $heading ) {
			$this->assertStringContainsString( '<h2>' . $heading . '</h2>', $page );
		}
	}

	public function test_saved_values_are_escaped_and_shown() {
		update_option( Options::OPTION, array( 'greeting' => '"><script>x</script>' ) );

		$page = $this->page();

		$this->assertStringNotContainsString( '<script>x', $page );
		$this->assertStringContainsString( '&quot;&gt;&lt;script&gt;', $page );
	}

	public function test_the_page_is_not_shown_without_the_capability() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );

		$this->assertSame( '', $this->page() );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_a_key_from_the_constant_cannot_be_edited() {
		define( 'WPRAG_API_KEY', $this->key( 'c0de' ) );

		$this->submit(
			array(),
			array(
				'wprag_api_key'    => $this->key( 'beef' ),
				'wprag_remove_key' => '1',
			)
		);
		$page = $this->page();

		$this->assertFalse( get_option( 'wprag_api_key' ) );
		$this->assertMatchesRegularExpression( '/name="wprag_api_key"[^>]*disabled/', $page );
		$this->assertStringContainsString( 'WPRAG_API_KEY', $page );
		$this->assertStringContainsString( 'Saved key ends in c0de', $page );
		$this->assertStringNotContainsString( 'cdcd', $page );
		$this->assertStringNotContainsString( 'name="wprag_remove_key"', $page );
	}

	public function test_assets_load_only_on_this_page_and_hold_no_key() {
		$this->configure();

		Admin::enqueue( 'index.php' );
		$this->assertFalse( wp_script_is( 'wprag-settings' ) );
		$this->assertFalse( wp_style_is( 'wprag-settings' ) );

		Admin::enqueue( 'toplevel_page_wprag' );
		$this->assertTrue( wp_script_is( 'wprag-settings' ) );
		$this->assertTrue( wp_style_is( 'wprag-settings' ) );
		$this->assertSame( WPRAG_VERSION, wp_scripts()->registered['wprag-settings']->ver );
		$this->assertSame( WPRAG_VERSION, wp_styles()->registered['wprag-settings']->ver );
		$data = wp_scripts()->get_data( 'wprag-settings', 'data' );
		$this->assertStringContainsString( 'wpragAdmin', $data );
		$this->assertStringNotContainsString( 'cdcd', $data );
	}

	public function test_the_connection_test_refuses_a_subscriber() {
		$this->configure();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );

		$result = $this->call_ajax();

		$this->assertFalse( $result['ok'] );
		$this->assertArrayNotHasKey( 'site', $result );
		$this->assertCount( 0, $this->requests );
	}

	public function test_the_connection_test_refuses_a_bad_nonce() {
		$this->configure();

		$this->assertNull( $this->call_ajax( 'wrong' ) );
		$this->assertCount( 0, $this->requests );
	}

	public function test_the_connection_test_returns_the_site_name() {
		$this->configure();

		$this->assertSame(
			array(
				'ok'   => true,
				'site' => 'Shop',
			),
			$this->call_ajax()
		);
		$this->assertSame( 'https://backend.test/v1/ping', $this->requests[0]['url'] );
	}

	public function test_the_connection_test_reports_a_refused_key_in_its_own_words() {
		$this->configure();
		$this->respond(
			401,
			array(
				'error' => array(
					'code'    => 'invalid_key',
					'message' => 'Backend words ' . $this->key(),
				),
			)
		);

		$this->assertSame(
			array(
				'ok'      => false,
				'code'    => 'invalid_key',
				'message' => Admin::message_for( 'invalid_key' ),
			),
			$this->call_ajax()
		);
	}

	public function test_the_connection_test_without_settings_says_so() {
		$result = $this->call_ajax();

		$this->assertSame( 'wprag_not_configured', $result['code'] );
		$this->assertCount( 0, $this->requests );
	}

	public function test_the_connection_test_refuses_an_answer_without_a_site() {
		$this->configure();
		$this->respond( 200, array( 'hello' => 'world' ) );

		$this->assertSame( 'wprag_bad_response', $this->call_ajax()['code'] );
	}

	public function test_each_known_code_has_its_own_message() {
		$codes    = array( 'invalid_key', 'wprag_unreachable', 'wprag_bad_response', 'wprag_not_configured', 'wprag_bad_request', 'too_large', 'invalid_request', 'not_found', 'quota_exceeded', 'too_many_chats', 'internal_error', 'locked', 'render_failed', 'missing_fields', 'url_not_allowed', 'rejected', 'stuck_deletes', 'something_else' );
		$messages = array_map( array( Admin::class, 'message_for' ), $codes );

		$this->assertSame( $messages, array_unique( $messages ) );
		$this->assertSame( Admin::message_for( 'something_else' ), Admin::message_for( '' ) );
	}
}
