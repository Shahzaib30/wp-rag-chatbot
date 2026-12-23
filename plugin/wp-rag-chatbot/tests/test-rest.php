<?php
/**
 * Tests of the visitor endpoints.
 *
 * @package WPRAG
 */

// The server and hooks are core's, and base64 is the pass format.
// phpcs:disable WordPress.Security.NonceVerification.Recommended, WordPress.NamingConventions.PrefixAllGlobals, WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode, WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode

use WPRAG\Options;
use WPRAG\Passes;
use WPRAG\Visitor;

class WPRAG_Rest_Test extends WPRAG_TestCase {

	private const KID    = '0123456789ab';
	private const SECRET = '00112233445566778899aabbccddeeff00112233445566778899aabbccddeeff';
	private const IP     = '203.0.113.5';
	private const CID    = '33333333-3333-4333-8333-333333333333';

	private array $server;
	private array $cookie;
	private array $query;

	public function set_up() {
		parent::set_up();

		// Keeps a test from straddling two minute windows.
		if ( time() % 60 > 50 ) {
			sleep( 60 - time() % 60 );
		}

		$this->server           = $_SERVER;
		$this->cookie           = $_COOKIE;
		$this->query            = $_GET;
		$_SERVER['REMOTE_ADDR'] = self::IP;
		unset( $_COOKIE[ Visitor::COOKIE ] );
		Visitor::write_cookies_with( static function (): void {} );

		Options::set_api_key( 'wprag_' . self::KID . '_' . self::SECRET );
		$this->options( array() );

		global $wp_rest_server;
		$wp_rest_server = new Spy_REST_Server();
		do_action( 'rest_api_init', $wp_rest_server );
	}

	public function tear_down() {
		global $wp_rest_server;
		$wp_rest_server = null;
		$_SERVER        = $this->server;
		$_COOKIE        = $this->cookie;
		$_GET           = $this->query;
		Visitor::write_cookies_with( null );
		parent::tear_down();
	}

	private function options( array $values ): void {
		Options::update(
			$values + array(
				'enabled'     => true,
				'backend_url' => 'https://api.example.test',
			)
		);
	}

	/** Dispatches and filters as serve_request() does, and checks what every response owes. */
	private function call( WP_REST_Request $request ): WP_REST_Response {
		$server   = rest_get_server();
		$response = apply_filters( 'rest_post_dispatch', rest_ensure_response( $server->dispatch( $request ) ), $server, $request );
		$headers  = $response->get_headers();

		$this->assertSame( 'no-store, private', $headers['Cache-Control'] );
		$this->assertSame( 'Cookie', $headers['Vary'] );
		$this->assertArrayHasKey( 'Expires', $headers );
		$this->assert_leaks_nothing( wp_json_encode( array( $response->get_data(), $headers ), JSON_UNESCAPED_SLASHES ) );

		return $response;
	}

	private function assert_leaks_nothing( string $json ): void {
		$pass_key = Passes::pass_key( self::SECRET );
		$secrets  = array( self::SECRET, bin2hex( $pass_key ), rtrim( base64_encode( $pass_key ), '=' ), rtrim( strtr( base64_encode( $pass_key ), '+/', '-_' ), '=' ), self::IP, Visitor::ip_hash() );
		if ( null !== Visitor::id() ) {
			$secrets[] = Visitor::id();
		}
		foreach ( $secrets as $secret ) {
			$this->assertStringNotContainsString( $secret, $json );
		}
	}

	private function session(): WP_REST_Response {
		return $this->call( new WP_REST_Request( 'GET', '/wprag/v1/session' ) );
	}

	private function pass( ?string $nonce, ?string $body = null ): WP_REST_Response {
		$request = new WP_REST_Request( 'POST', '/wprag/v1/pass' );
		if ( null !== $nonce ) {
			$request->set_header( 'X-WPRAG-Nonce', $nonce );
		}
		if ( null !== $body ) {
			$request->set_header( 'Content-Type', 'application/json' );
			$request->set_body( $body );
		}

		return $this->call( $request );
	}

	/** Opens a session as a new visitor and returns its nonce. */
	private function open(): string {
		unset( $_COOKIE[ Visitor::COOKIE ] );

		return $this->session()->get_data()['nonce'];
	}

	private function assert_error( string $code, int $status, WP_REST_Response $response ): void {
		$this->assertSame( $code, $response->get_data()['code'] ?? null );
		$this->assertSame( $status, $response->get_status() );
	}

	private function payload( WP_REST_Response $response ): array {
		$this->assertSame( 200, $response->get_status() );
		list( $payload, $signature ) = explode( '.', $response->get_data()['pass'] );

		$key      = hash_hmac( 'sha256', 'chat-pass-v1', self::SECRET, true );
		$expected = rtrim( strtr( base64_encode( hash_hmac( 'sha256', $payload, $key, true ) ), '+/', '-_' ), '=' );
		$this->assertSame( $expected, $signature );

		return json_decode( base64_decode( strtr( $payload, '-_', '+/' ) ), true );
	}

	private function counted(): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- The limiter's own table.
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COALESCE(SUM(hits), 0) FROM %i', \WPRAG\Schema::table( 'rate' ) ) );
	}

	public function test_session_sets_an_httponly_cookie_and_sends_no_store() {
		$written = array();
		Visitor::write_cookies_with(
			static function ( string $name, string $value, array $options ) use ( &$written ): void {
				$written[] = $options + compact( 'name', 'value' );
			}
		);

		$response = $this->session();

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array( 'nonce' ), array_keys( $response->get_data() ) );
		$this->assertCount( 1, $written );
		$this->assertTrue( $written[0]['httponly'] );
		$this->assertSame( $written[0]['value'], Visitor::id() );
	}

	public function test_the_served_responses_carry_the_headers() {
		$server                    = rest_get_server();
		$_SERVER['REQUEST_METHOD'] = 'GET';
		$server->serve_request( '/wprag/v1/session' );

		$this->assertSame( 'no-store, private', $server->sent_headers['Cache-Control'] );
		$this->assertSame( 'Cookie', $server->sent_headers['Vary'] );
		$this->assertArrayHasKey( 'nonce', json_decode( $server->sent_body, true ) );

		$_SERVER['REQUEST_METHOD'] = 'POST';
		$server->serve_request( '/wprag/v1/pass' );

		$this->assertSame( 403, $server->status );
		$this->assertSame( 'no-store, private', $server->sent_headers['Cache-Control'] );
		$this->assertSame( 'Cookie', $server->sent_headers['Vary'] );
	}

	public function test_envelope_and_jsonp_are_refused_and_still_not_cacheable() {
		$server  = rest_get_server();
		$written = 0;
		Visitor::write_cookies_with(
			static function () use ( &$written ): void {
				++$written;
			}
		);

		$arguments = array(
			'_envelope' => '1',
			'_jsonp'    => 'steal',
		);
		$routes    = array(
			'/wprag/v1/session' => 'GET',
			'/wprag/v1/pass'    => 'POST',
		);
		foreach ( $arguments as $argument => $value ) {
			foreach ( $routes as $route => $method ) {
				$_GET                      = array( $argument => $value );
				$_SERVER['REQUEST_METHOD'] = $method;
				$server->sent_headers      = array();
				$server->serve_request( $route );

				$this->assertSame( 'no-store, private', $server->sent_headers['Cache-Control'] ?? null );
				$this->assertSame( 'Cookie', $server->sent_headers['Vary'] ?? null );
				$this->assertArrayHasKey( 'Expires', $server->sent_headers );
				$this->assertStringContainsString( 'wprag_bad_request', $server->sent_body );
				$this->assertStringContainsString( '400', '_envelope' === $argument ? $server->sent_body : (string) $server->status );
				$this->assertStringNotContainsString( 'nonce', $server->sent_body );
			}
		}

		$this->assertSame( 0, $written );
		$this->assertSame( 0, $this->counted() );
	}

	public function test_addresses_in_one_ipv6_64_share_the_limits() {
		$this->options( array( 'rate_ip_minute' => 2 ) );

		foreach ( array( '2001:db8:1:2::1', '2001:db8:1:2:ffff:ffff:ffff:ffff' ) as $address ) {
			$_SERVER['REMOTE_ADDR'] = $address;
			$this->assertSame( 200, $this->pass( $this->open() )->get_status() );
		}
		$this->assert_error( 'wprag_rate_limited', 429, $this->pass( $this->open() ) );

		$_SERVER['REMOTE_ADDR'] = '2001:db8:1:3::1';
		$this->assertSame( 200, $this->pass( $this->open() )->get_status() );
	}

	public function test_other_namespaces_are_left_alone() {
		$request  = new WP_REST_Request( 'GET', '/wp/v2/types' );
		$response = apply_filters( 'rest_post_dispatch', rest_get_server()->dispatch( $request ), rest_get_server(), $request );

		$this->assertArrayNotHasKey( 'Cache-Control', $response->get_headers() );
		$this->assertArrayNotHasKey( 'Vary', $response->get_headers() );

		$_SERVER['REQUEST_METHOD'] = 'GET';
		$_GET                      = array( '_envelope' => '1' );
		rest_get_server()->serve_request( '/wp/v2/types' );
		$this->assertArrayNotHasKey( 'Cache-Control', rest_get_server()->sent_headers );
		$this->assertStringNotContainsString( 'wprag_bad_request', rest_get_server()->sent_body );
	}

	public function test_pass_needs_cookie_and_matching_nonce() {
		$this->assert_error( 'wprag_no_session', 403, $this->pass( 'anything' ) );
		$_COOKIE[ Visitor::COOKIE ] = 'not-a-uuid';
		$this->assert_error( 'wprag_no_session', 403, $this->pass( 'anything' ) );

		foreach ( array( 0, self::factory()->user->create( array( 'role' => 'administrator' ) ) ) as $user ) {
			wp_set_current_user( $user );

			$nonce_a = $this->open();
			$a       = Visitor::id();
			$this->open();

			$this->assert_error( 'wprag_bad_nonce', 403, $this->pass( $nonce_a ) );
			$this->assert_error( 'wprag_bad_nonce', 403, $this->pass( null ) );
			$this->assert_error( 'wprag_bad_nonce', 403, $this->pass( wp_create_nonce( 'wprag_chat' ) ) );

			$_COOKIE[ Visitor::COOKIE ] = $a;
			$this->assertSame( 200, $this->pass( $nonce_a )->get_status() );
		}
	}

	public function test_pass_verifies_against_the_derived_key_and_carries_vid_and_cid() {
		$nonce    = $this->open();
		$before   = time();
		$response = $this->pass( $nonce );
		$payload  = $this->payload( $response );
		$data     = $response->get_data();

		$this->assertSame( array( 'pass', 'cid', 'chat_url' ), array_keys( $data ) );
		$this->assertSame( 'https://api.example.test/v1/chat', $data['chat_url'] );
		$this->assertSame( self::KID, $payload['kid'] );
		$this->assertSame( Visitor::id(), $payload['vid'] );
		$this->assertSame( $data['cid'], $payload['cid'] );
		$this->assertTrue( Passes::is_uuid( $data['cid'] ) );
		$this->assertGreaterThanOrEqual( $before, $payload['iat'] );
		$this->assertSame( 60, $payload['exp'] - $payload['iat'] );
		$this->assertNotSame( $payload['jti'], $this->payload( $this->pass( $nonce ) )['jti'] );
	}

	public function test_pass_keeps_a_given_cid_and_refuses_a_malformed_one() {
		$nonce = $this->open();

		$response = $this->pass( $nonce, wp_json_encode( array( 'cid' => self::CID ) ) );
		$this->assertSame( self::CID, $response->get_data()['cid'] );
		$this->assertSame( self::CID, $this->payload( $response )['cid'] );

		foreach ( array( '', '{}' ) as $body ) {
			$this->assertTrue( Passes::is_uuid( $this->pass( $nonce, $body )->get_data()['cid'] ) );
		}

		$counted = $this->counted();
		foreach ( array( '{"cid":"abc"}', '{"cid":""}', '{"cid":null}', '{"cid":5}', '{"cid":["' . self::CID . '"]}', '[]', '"text"' ) as $body ) {
			$this->assert_error( 'wprag_bad_request', 400, $this->pass( $nonce, $body ) );
		}
		$this->assertSame( $counted, $this->counted(), 'Refused before the limits.' );
	}

	public function test_eleventh_pass_in_a_minute_is_429_with_retry_after() {
		$nonce = $this->open();
		for ( $i = 0; $i < 10; $i++ ) {
			$this->assertSame( 200, $this->pass( $nonce )->get_status() );
		}

		$response = $this->pass( $nonce );

		$this->assert_error( 'wprag_rate_limited', 429, $response );
		$retry = $response->get_data()['data']['retry_after'];
		$this->assertGreaterThanOrEqual( 1, $retry );
		$this->assertLessThanOrEqual( 60, $retry );
		$this->assertSame( (string) $retry, $response->get_headers()['Retry-After'] );
	}

	public function test_the_daily_limit_gives_the_rest_of_the_day_and_stops_there() {
		$this->options( array( 'rate_visitor_day' => 1 ) );
		$nonce = $this->open();
		$this->assertSame( 200, $this->pass( $nonce )->get_status() );
		$counted = $this->counted();

		$response = $this->pass( $nonce );

		$this->assert_error( 'wprag_rate_limited', 429, $response );
		$this->assertEqualsWithDelta( DAY_IN_SECONDS - time() % DAY_IN_SECONDS, $response->get_data()['data']['retry_after'], 2 );
		$this->assertSame( $counted + 2, $this->counted(), 'The IP buckets are not reached.' );
	}

	public function test_ip_limit_applies_across_different_cookies() {
		foreach ( array( 'rate_ip_minute', 'rate_ip_day' ) as $i => $limit ) {
			$_SERVER['REMOTE_ADDR'] = '198.51.100.' . $i;
			$this->options(
				array(
					'rate_ip_minute' => 30,
					'rate_ip_day'    => 300,
					$limit           => 2,
				)
			);

			$this->assertSame( 200, $this->pass( $this->open() )->get_status() );
			$this->assertSame( 200, $this->pass( $this->open() )->get_status() );
			$this->assert_error( 'wprag_rate_limited', 429, $this->pass( $this->open() ) );
		}
	}

	public function test_requests_without_a_session_are_limited_without_using_up_passes() {
		$nonce = $this->open();
		$vid   = Visitor::id();

		for ( $i = 0; $i < 30; $i++ ) {
			unset( $_COOKIE[ Visitor::COOKIE ] );
			$this->assert_error( 'wprag_no_session', 403, $this->pass( null ) );
			$_COOKIE[ Visitor::COOKIE ] = $vid;
			$this->assert_error( 'wprag_bad_nonce', 403, $this->pass( 'wrong' ) );
		}
		$this->assert_error( 'wprag_rate_limited', 429, $this->pass( 'wrong' ) );
		unset( $_COOKIE[ Visitor::COOKIE ] );
		$this->assert_error( 'wprag_rate_limited', 429, $this->pass( null ) );

		$_COOKIE[ Visitor::COOKIE ] = $vid;
		$this->assertSame( 200, $this->pass( $nonce )->get_status(), 'A separate bucket.' );
	}

	public function test_session_is_limited_to_sixty_a_minute_for_one_address() {
		for ( $i = 0; $i < 60; $i++ ) {
			$this->assertSame( 200, $this->session()->get_status() );
		}
		unset( $_COOKIE[ Visitor::COOKIE ] );

		$response = $this->session();

		$this->assert_error( 'wprag_rate_limited', 429, $response );
		$this->assertArrayHasKey( 'Retry-After', $response->get_headers() );
		$this->assertNull( Visitor::id(), 'No cookie for a refused request.' );
	}

	public function test_responses_never_contain_the_api_key_or_the_pass_key() {
		// call() checks every response in this class; this walks the successful ones and an unknown route.
		$nonce = $this->open();
		$this->assertSame( 200, $this->pass( $nonce )->get_status() );
		$this->assertSame( 404, $this->call( new WP_REST_Request( 'GET', '/wprag/v1/nothing' ) )->get_status() );
		$this->assertStringNotContainsString( self::SECRET, wp_json_encode( rest_get_server()->get_data_for_route( '/wprag/v1/pass', rest_get_server()->get_routes()['/wprag/v1/pass'] ) ) );
	}

	public function test_disabled_or_unconfigured_plugin_gives_503() {
		$nonce = $this->open();

		$cases = array(
			fn() => $this->options( array( 'enabled' => false ) ),
			fn() => $this->options( array( 'backend_url' => '' ) ),
			static fn() => Options::delete_api_key(),
			static fn() => update_option( 'wprag_api_key', 'not-a-key' ),
		);
		foreach ( $cases as $case ) {
			Options::set_api_key( 'wprag_' . self::KID . '_' . self::SECRET );
			$this->options( array() );
			$case();
			$counted = $this->counted();

			$this->assert_error( 'wprag_disabled', 503, $this->pass( $nonce ) );
			$this->assert_error( 'wprag_disabled', 503, $this->session() );
			$this->assertSame( $counted, $this->counted() );
		}
	}
}
