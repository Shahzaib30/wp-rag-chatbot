<?php
/**
 * Tests of leads: the endpoint, the post type and the CSV export.
 *
 * @package WPRAG
 */

// The server is core's, and the export is read back from its output.
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals, WordPress.Security.NonceVerification.Recommended

use WPRAG\Leads;
use WPRAG\Options;
use WPRAG\Visitor;

class WPRAG_Leads_Test extends WPRAG_TestCase {

	private const CID = '33333333-3333-4333-8333-333333333333';

	private array $server;
	private array $cookie;
	private array $query;
	private array $requests = array();

	public function set_up() {
		parent::set_up();

		// Keeps a test from straddling two hour windows.
		if ( time() % HOUR_IN_SECONDS > HOUR_IN_SECONDS - 10 ) {
			sleep( HOUR_IN_SECONDS - time() % HOUR_IN_SECONDS );
		}

		$this->server           = $_SERVER;
		$this->cookie           = $_COOKIE;
		$this->query            = $_REQUEST;
		$_SERVER['REMOTE_ADDR'] = '203.0.113.9';
		unset( $_COOKIE[ Visitor::COOKIE ] );
		Visitor::write_cookies_with( static function (): void {} );

		Options::set_api_key( 'wprag_0123456789ab_' . str_repeat( 'ab', 32 ) );
		Options::update(
			array(
				'enabled'     => true,
				'backend_url' => 'https://api.example.test',
			)
		);

		// The test library unregisters post types between tests.
		Leads::register_post_type();

		// No test here may reach the backend, or anything else.
		$this->requests = array();
		add_filter(
			'pre_http_request',
			function ( $pre, $args, $url ) {
				$this->requests[] = $url;

				return new WP_Error( 'blocked', 'No requests.' );
			},
			10,
			3
		);

		global $wp_rest_server;
		$wp_rest_server = new Spy_REST_Server();
		do_action( 'rest_api_init', $wp_rest_server );
	}

	public function tear_down() {
		global $wp_rest_server;
		$wp_rest_server = null;
		$_SERVER        = $this->server;
		$_COOKIE        = $this->cookie;
		$_REQUEST       = $this->query;
		$_GET           = array();
		Visitor::write_cookies_with( null );
		unset( $GLOBALS['current_screen'] );
		$this->assertSame( array(), $this->requests, 'Nothing may be sent anywhere.' );
		parent::tear_down();
	}

	/** Opens a session as a new visitor and returns its nonce. */
	private function open(): string {
		unset( $_COOKIE[ Visitor::COOKIE ] );

		return rest_get_server()->dispatch( new WP_REST_Request( 'GET', '/wprag/v1/session' ) )->get_data()['nonce'];
	}

	private function fields( array $changes = array() ): array {
		return $changes + array(
			'name'     => 'Anna',
			'email'    => 'anna@example.com',
			'consent'  => true,
			'page_url' => home_url( '/pricing/?a=1' ),
			'cid'      => self::CID,
		);
	}

	private function post( ?string $nonce, $body ): WP_REST_Response {
		$request = new WP_REST_Request( 'POST', '/wprag/v1/lead' );
		if ( null !== $nonce ) {
			$request->set_header( 'X-WPRAG-Nonce', $nonce );
		}
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( is_string( $body ) ? $body : wp_json_encode( $body ) );

		$server   = rest_get_server();
		$response = apply_filters( 'rest_post_dispatch', rest_ensure_response( $server->dispatch( $request ) ), $server, $request );
		$this->assertSame( 'no-store, private', $response->get_headers()['Cache-Control'] );
		$this->assertSame( 'Cookie', $response->get_headers()['Vary'] );

		return $response;
	}

	private function assert_error( string $code, int $status, WP_REST_Response $response ): void {
		$this->assertSame( $code, $response->get_data()['code'] ?? null );
		$this->assertSame( $status, $response->get_status() );
	}

	private function leads(): array {
		return get_posts(
			array(
				'post_type'   => Leads::POST_TYPE,
				'post_status' => 'any',
				'numberposts' => -1,
				'orderby'     => 'ID',
				'order'       => 'ASC',
			)
		);
	}

	private function meta( int $id, string $name ): string {
		return get_post_meta( $id, '_wprag_' . $name, true );
	}

	private function lead( array $changes = array() ): int {
		$id = Leads::create( $this->fields( $changes ) );
		$this->assertIsInt( $id );

		return $id;
	}

	private function log_in( string $role ): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => $role ) ) );
	}

	/** Runs the export as the button would and returns what it sends. */
	private function download( ?string $nonce = null ): string {
		$_REQUEST['_wpnonce'] = $nonce ?? wp_create_nonce( 'wprag_export_leads' );

		ob_start();
		try {
			Leads::export();
		} finally {
			$output = ob_get_clean();
		}

		return $output;
	}

	public function test_post_type_is_not_public_and_not_in_rest() {
		$type = get_post_type_object( Leads::POST_TYPE );

		foreach ( array( 'public', 'publicly_queryable', 'show_in_rest', 'show_in_nav_menus', 'has_archive', 'rewrite', 'query_var', 'can_export' ) as $flag ) {
			$this->assertFalse( $type->$flag, $flag );
		}
		$this->assertTrue( $type->exclude_from_search );
		$this->assertTrue( $type->show_ui );
		$this->assertSame( array( 'title' => true ), get_all_post_type_supports( Leads::POST_TYPE ) );
		$this->assertArrayNotHasKey( Leads::POST_TYPE, get_post_types( array( 'public' => true ) ) );
		$this->assertArrayNotHasKey( '/wp/v2/' . Leads::POST_TYPE, rest_get_server()->get_routes() );
		foreach ( get_registered_meta_keys( 'post', Leads::POST_TYPE ) as $key => $meta ) {
			$this->assertStringStartsWith( '_wprag_', $key );
			$this->assertFalse( $meta['show_in_rest'], $key );
		}
		$this->assertCount( 7, get_registered_meta_keys( 'post', Leads::POST_TYPE ) );
	}

	public function test_only_administrators_can_read_leads_and_nobody_creates_them_by_hand() {
		$id   = $this->lead();
		$type = get_post_type_object( Leads::POST_TYPE );

		foreach ( array( 'subscriber', 'editor' ) as $role ) {
			$this->log_in( $role );
			foreach ( array( 'read_post', 'edit_post', 'delete_post' ) as $cap ) {
				$this->assertFalse( current_user_can( $cap, $id ), "$role $cap" );
			}
			$this->assertFalse( current_user_can( $type->cap->edit_posts ), $role );
		}
		wp_update_post(
			array(
				'ID'          => $id,
				'post_status' => 'publish',
			)
		);
		$this->assertFalse( current_user_can( 'read_post', $id ), 'Even a published one.' );

		$this->log_in( 'administrator' );
		wp_update_post(
			array(
				'ID'          => $id,
				'post_status' => 'private',
			)
		);
		foreach ( array( 'read_post', 'delete_post' ) as $cap ) {
			$this->assertTrue( current_user_can( $cap, $id ), $cap );
		}
		$this->assertTrue( current_user_can( $type->cap->edit_posts ), 'The list.' );
		$this->assertFalse( current_user_can( 'edit_post', $id ), 'Leads are read-only.' );
		$this->assertFalse( current_user_can( $type->cap->edit_post, $id ) );
		$this->assertFalse( current_user_can( $type->cap->create_posts ) );
		$this->assertTrue( current_user_can( 'edit_post', self::factory()->post->create() ), 'Other posts are left alone.' );
		$actions = array(
			'edit'  => 'Edit',
			'trash' => 'Trash',
		);
		// phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores -- Core's name for the hook.
		$this->assertSame( array( 'trash' => 'Trash' ), apply_filters( 'bulk_actions-edit-wprag_lead', $actions ) );
	}

	public function test_lead_is_stored() {
		$nonce  = $this->open();
		$before = time();

		$response = $this->post(
			$nonce,
			$this->fields(
				array(
					'name'  => ' Anna "A" O\\Neil <b>x</b> ',
					'email' => '  Anna@Example.COM ',
				)
			)
		);

		$this->assertSame( 201, $response->get_status() );
		$this->assertSame( array( 'ok' => true ), $response->get_data() );

		$leads = $this->leads();
		$this->assertCount( 1, $leads );
		$id = $leads[0]->ID;
		$this->assertSame( 'private', $leads[0]->post_status );
		$this->assertSame( 0, (int) $leads[0]->post_author );
		$this->assertSame( 'anna@example.com', $leads[0]->post_title );
		$this->assertSame( 'Anna "A" O\\Neil x', $this->meta( $id, 'name' ) );
		$this->assertSame( 'anna@example.com', $this->meta( $id, 'email' ) );
		$this->assertSame( home_url( '/pricing/?a=1' ), $this->meta( $id, 'page_url' ) );
		$this->assertSame( self::CID, $this->meta( $id, 'conversation_id' ) );
		$this->assertSame( Visitor::id(), $this->meta( $id, 'visitor_id' ) );
		$this->assertMatchesRegularExpression( '/\A\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ\z/', $this->meta( $id, 'consent_at' ) );
		$this->assertEqualsWithDelta( $before, strtotime( $this->meta( $id, 'consent_at' ) ), 5 );

		$all = wp_json_encode( get_post_meta( $id ) );
		$this->assertStringNotContainsString( '203.0.113.9', $all );
		$this->assertStringNotContainsString( Visitor::ip_hash(), $all );
	}

	public function test_the_address_is_in_no_url_shaped_field() {
		$post = get_post( $this->lead() );

		$this->assertTrue( wp_is_uuid( $post->post_name ) );
		$this->assertStringNotContainsString( 'anna', $post->guid );
	}

	public function test_wrong_fields_are_named() {
		$nonce = $this->open();
		$cases = array(
			array( 'consent', array( 'consent' => false ) ),
			array( 'consent', array( 'consent' => 'true' ) ),
			array( 'consent', array( 'consent' => 1 ) ),
			array( 'name', array( 'name' => '' ) ),
			array( 'name', array( 'name' => '  <br> ' ) ),
			array( 'name', array( 'name' => str_repeat( 'a', 101 ) ) ),
			array( 'name', array( 'name' => array( 'a' ) ) ),
			array( 'email', array( 'email' => 'anna' ) ),
			array( 'email', array( 'email' => str_repeat( 'a', 60 ) . '@' . str_repeat( 'b.', 100 ) . 'com' ) ),
			array( 'email', array( 'email' => null ) ),
			array( 'cid', array( 'cid' => 'x' ) ),
			array( 'cid', array( 'cid' => 5 ) ),
		);
		foreach ( $cases as list( $field, $changes ) ) {
			$response = $this->post( $nonce, $this->fields( $changes ) );
			$this->assert_error( 'wprag_bad_request', 400, $response );
			$this->assertSame( $field, $response->get_data()['data']['field'], wp_json_encode( $changes ) );
		}
		foreach ( array( '', '[]', '"x"' ) as $body ) {
			$this->assert_error( 'wprag_bad_request', 400, $this->post( $nonce, $body ) );
		}
		$this->assertSame( array(), $this->leads() );

		// None of that was counted, and a name of 100 characters is not too long.
		$this->assertSame( 201, $this->post( $nonce, $this->fields( array( 'name' => str_repeat( 'é', 100 ) ) ) )->get_status() );
	}

	public function test_only_this_sites_pages_are_stored() {
		$host  = wp_parse_url( home_url(), PHP_URL_HOST );
		$cases = array(
			'https://evil.example/pricing',
			'https://' . $host . '.evil.example/',
			'https://' . $host . '@evil.example/',
			'https://evil.example\\@' . $host . '.evil.example/',
			'//' . $host . '/x',
			'/pricing',
			'javascript://' . $host . '/%0Aalert(1)',
			'ftp://' . $host . '/',
		);
		foreach ( $cases as $i => $url ) {
			$id = $this->lead(
				array(
					'email'    => "a$i@example.com",
					'page_url' => $url,
				)
			);
			$this->assertSame( '', $this->meta( $id, 'page_url' ), $url );
		}

		$id = $this->lead( array( 'page_url' => null ) );
		$this->assertSame( '', $this->meta( $id, 'page_url' ) );
	}

	public function test_the_same_address_in_the_same_conversation_updates_the_lead() {
		$first = $this->lead();
		$this->assertSame(
			$first,
			$this->lead(
				array(
					'name'  => 'Anna B',
					'email' => 'ANNA@example.com',
				)
			)
		);
		$this->assertSame( 'Anna B', $this->meta( $first, 'name' ) );

		$this->assertNotSame( $first, $this->lead( array( 'cid' => '44444444-4444-4444-8444-444444444444' ) ) );
		$this->assertNotSame( $first, $this->lead( array( 'email' => 'bo@example.com' ) ) );
		$this->assertCount( 3, $this->leads() );

		wp_update_post(
			array(
				'ID'            => $first,
				'post_date'     => gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS - 60 ),
				'post_date_gmt' => gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS - 60 ),
				'edit_date'     => true,
			)
		);
		$this->assertNotSame( $first, $this->lead(), 'A day later it is a new lead.' );
	}

	public function test_without_a_conversation_only_the_same_visitor_updates_a_lead() {
		$mine = array(
			'cid'        => '',
			'visitor_id' => '11111111-1111-4111-8111-111111111111',
		);

		$first = $this->lead( $mine );
		$this->assertSame( $first, $this->lead( $mine ) );
		$this->assertNotSame( $first, $this->lead( array( 'visitor_id' => '22222222-2222-4222-8222-222222222222' ) + $mine ) );
	}

	public function test_lead_needs_the_cookie_and_matching_nonce_and_a_widget_that_is_on() {
		$this->assert_error( 'wprag_no_session', 403, $this->post( 'anything', $this->fields() ) );

		$nonce = $this->open();
		$this->assert_error( 'wprag_bad_nonce', 403, $this->post( null, $this->fields() ) );
		$this->open();
		$this->assert_error( 'wprag_bad_nonce', 403, $this->post( $nonce, $this->fields() ) );

		$nonce = $this->open();
		Options::update( array( 'enabled' => false ) );
		$this->assert_error( 'wprag_disabled', 503, $this->post( $nonce, $this->fields() ) );
		$this->assertSame( array(), $this->leads() );
	}

	public function test_refused_requests_are_limited() {
		for ( $i = 0; $i < 60; $i++ ) {
			$this->post( null, $this->fields() );
		}
		$this->assert_error( 'wprag_rate_limited', 429, $this->post( null, $this->fields() ) );
	}

	public function test_envelope_and_jsonp_are_refused() {
		$nonce = $this->open();
		foreach ( array( '_envelope', '_jsonp' ) as $argument ) {
			$_GET                      = array( $argument => 'x' );
			$_SERVER['REQUEST_METHOD'] = 'POST';
			rest_get_server()->serve_request( '/wprag/v1/lead' );
			$this->assertStringContainsString( 'wprag_bad_request', rest_get_server()->sent_body );
			$this->assertSame( 'no-store, private', rest_get_server()->sent_headers['Cache-Control'] );
		}
		$this->assertNotEmpty( $nonce );
		$this->assertSame( array(), $this->leads() );
	}

	public function test_the_sixth_lead_in_an_hour_from_one_visitor_is_refused() {
		$nonce = $this->open();
		for ( $i = 0; $i < 5; $i++ ) {
			$this->assertSame( 201, $this->post( $nonce, $this->fields( array( 'email' => "a$i@example.com" ) ) )->get_status() );
		}

		$response = $this->post( $nonce, $this->fields() );
		$this->assert_error( 'wprag_rate_limited', 429, $response );
		$this->assertArrayHasKey( 'Retry-After', $response->get_headers() );
		$this->assertCount( 5, $this->leads() );
	}

	public function test_the_twenty_first_lead_in_an_hour_from_one_address_is_refused() {
		for ( $i = 0; $i < 20; $i++ ) {
			$this->assertSame( 201, $this->post( $this->open(), $this->fields( array( 'email' => "a$i@example.com" ) ) )->get_status() );
		}

		$this->assert_error( 'wprag_rate_limited', 429, $this->post( $this->open(), $this->fields() ) );
	}

	public function test_list_columns_and_export_button() {
		$id = $this->lead( array( 'name' => 'Anna & Bo' ) );

		$this->assertSame( array( 'cb', 'wprag_name', 'wprag_email', 'wprag_page', 'date' ), array_keys( apply_filters( 'manage_wprag_lead_posts_columns', array( 'cb' => '<input>' ) ) ) );
		$this->assertSame( 'Anna &amp; Bo', get_echo( 'do_action', array( 'manage_wprag_lead_posts_custom_column', 'wprag_name', $id ) ) );
		update_post_meta( $id, '_wprag_email', 'meta@example.com' );
		$this->assertSame( 'meta@example.com', get_echo( 'do_action', array( 'manage_wprag_lead_posts_custom_column', 'wprag_email', $id ) ), 'From the meta, not the title.' );
		$this->assertSame( 'wprag_email', apply_filters( 'list_table_primary_column', 'title', 'edit-wprag_lead' ) );
		$this->assertSame( 'title', apply_filters( 'list_table_primary_column', 'title', 'edit-post' ) );
		$this->assertStringContainsString( 'href="' . esc_url( home_url( '/pricing/?a=1' ) ) . '"', get_echo( 'do_action', array( 'manage_wprag_lead_posts_custom_column', 'wprag_page', $id ) ) );

		$this->log_in( 'administrator' );
		set_current_screen( 'edit-wprag_lead' );
		$button = get_echo( array( Leads::class, 'render_export_button' ), array( 'top' ) );
		$this->assertStringContainsString( 'action=wprag_export_leads', $button );
		$this->assertStringContainsString( '_wpnonce=', $button );
		$this->assertSame( '', get_echo( array( Leads::class, 'render_export_button' ), array( 'bottom' ) ) );
		set_current_screen( 'edit-post' );
		$this->assertSame( '', get_echo( array( Leads::class, 'render_export_button' ), array( 'top' ) ) );

		$this->assertSame( 10, has_action( 'admin_post_wprag_export_leads', array( Leads::class, 'handle_export' ) ) );
		$this->assertFalse( has_action( 'admin_post_nopriv_wprag_export_leads' ) );
	}

	public function test_export_refuses_a_subscriber_and_a_bad_nonce() {
		$this->lead();

		$this->log_in( 'subscriber' );
		try {
			$this->download();
			$this->fail( 'A subscriber exported.' );
		} catch ( WPDieException $e ) {
			$this->assertStringContainsString( 'not allowed', $e->getMessage() );
		}

		$this->log_in( 'administrator' );
		$this->expectException( WPDieException::class );
		$this->download( 'wrong' );
	}

	public function test_formulas_are_neutralized() {
		foreach ( array( '=HYPERLINK("x")', '+1', '-1', '@a', "\tx", "\rx" ) as $value ) {
			$this->assertSame( "'" . $value, Leads::csv_cell( $value ) );
		}
		foreach ( array( 'Anna', '', 'a=b', '1-1' ) as $value ) {
			$this->assertSame( $value, Leads::csv_cell( $value ) );
		}
	}

	public function test_csv_has_the_header_and_one_row_per_lead() {
		$this->lead( array( 'name' => '=1+1' ) );
		$second = $this->lead(
			array(
				'name'     => 'Bo "B", Jr \\',
				'email'    => '=bo@example.com',
				'page_url' => '',
				'cid'      => '',
			)
		);
		$this->log_in( 'administrator' );

		$csv = $this->download();

		$this->assertStringStartsWith( "\xEF\xBB\xBF", $csv );
		$rows = array_map(
			static fn( string $line ): array => str_getcsv( $line, ',', '"', '' ),
			explode( "\n", trim( substr( $csv, 3 ) ) )
		);
		$this->assertCount( 3, $rows );
		$this->assertSame( array( 'Name', 'Email', 'Page', 'Conversation', 'Date (UTC)', 'Consent' ), $rows[0] );
		$this->assertSame( array( "'=1+1", 'anna@example.com', home_url( '/pricing/?a=1' ), self::CID ), array_slice( $rows[1], 0, 4 ) );
		$this->assertSame( array( 'Bo "B", Jr \\', "'=bo@example.com", '', '', $this->meta( $second, 'consent_at' ), 'I agree to be contacted about my enquiry.' ), $rows[2] );
	}

	public function test_formulas_after_a_separator_inside_a_cell_are_neutralized() {
		foreach ( array( ';', "\t", "\r", "\n" ) as $separator ) {
			foreach ( array( '=', '+', '-', '@' ) as $start ) {
				$this->assertSame( "x$separator'{$start}1", Leads::csv_cell( "x$separator{$start}1" ) );
			}
		}
		$this->assertSame( "x;'\"=1", Leads::csv_cell( 'x;"=1' ) );
		$this->assertSame( "'=a;'=b", Leads::csv_cell( '=a;=b' ) );
		$this->assertSame( 'a; b = c;d', Leads::csv_cell( 'a; b = c;d' ) );
	}

	public function test_the_written_file_has_no_formula_after_a_semicolon() {
		$this->lead(
			array(
				'name'     => 'x;=1+1;y',
				'page_url' => home_url( '/?a;=1+1;b' ),
			)
		);
		$this->lead(
			array(
				'name'  => "x;=cmd|'/Ccalc'!A0;y",
				'email' => 'bo@example.com',
			)
		);
		$id = $this->lead( array( 'email' => 'cy@example.com' ) );
		update_post_meta( $id, '_wprag_name', "a\tb\r\n=c" );
		$this->log_in( 'administrator' );

		$csv = $this->download();

		$this->assertStringContainsString( "x;'=1+1;y,anna@example.com", $csv );
		$this->assertStringContainsString( "/?a;'=1+1;b,", $csv );
		// fputcsv() does not quote this one, so only the added quote marks protect it.
		$this->assertStringContainsString( "\nx;'=cmd|'/Ccalc'!A0;y,bo@example.com,", $csv );
		$this->assertStringContainsString( '"a b  =c",', $csv );
		$this->assertDoesNotMatchRegularExpression( '/[;\t\r\n][=+\-@]/', $csv );
	}

	public function test_the_consent_text_is_stored_with_the_lead() {
		Options::update( array( 'lead_consent_text' => "Call me & 'write' to me." ) );
		$first = $this->lead();
		$this->assertSame( "Call me & 'write' to me.", $this->meta( $first, 'consent_text' ) );

		Options::update( array( 'lead_consent_text' => 'Newer text.' ) );
		$this->assertSame( "Call me & 'write' to me.", $this->meta( $first, 'consent_text' ) );
		$this->assertSame( $first, $this->lead() );
		$this->assertSame( 'Newer text.', $this->meta( $first, 'consent_text' ) );
	}

	public function test_a_repeat_lead_that_cannot_be_written_is_not_reported_as_sent() {
		$nonce = $this->open();
		$this->assertSame( 201, $this->post( $nonce, $this->fields() )->get_status() );
		// Unchanged values are not a failure.
		$this->assertSame( 201, $this->post( $nonce, $this->fields() )->get_status() );

		add_filter( 'update_post_metadata', static fn( $check, $id, $key ) => '_wprag_name' === $key ? false : $check, 10, 3 );
		$this->assert_error( 'wprag_storage_failed', 500, $this->post( $nonce, $this->fields( array( 'name' => 'Anna B' ) ) ) );
	}

	public function test_export_reads_past_one_batch() {
		for ( $i = 0; $i < 201; $i++ ) {
			self::factory()->post->create(
				array(
					'post_type'   => Leads::POST_TYPE,
					'post_status' => 'private',
					'meta_input'  => array( '_wprag_email' => "a$i@example.com" ),
				)
			);
		}

		$emails = array_column( iterator_to_array( Leads::csv_rows(), false ), 1 );

		$this->assertCount( 202, array_unique( $emails ) );
		$this->assertSame( 'a200@example.com', end( $emails ) );
	}
}
