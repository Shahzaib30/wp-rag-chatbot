<?php
/**
 * Tests for the backend client.
 *
 * @package WPRAG
 */

use WPRAG\Client;
use WPRAG\Options;

/**
 * Every request is answered by the pre_http_request filter, so none reaches the network.
 */
class WPRAG_Client_Test extends WPRAG_TestCase {

	private const BASE = 'https://backend.test';
	private const CID  = '61160268-7772-4fa3-a7eb-b5082c84ed20';

	/**
	 * The requests made, each with its URL and arguments.
	 *
	 * @var array
	 */
	private $requests = array();

	/**
	 * What the next requests get back, or null when a test expects no request.
	 *
	 * @var array|WP_Error|null
	 */
	private $answer;

	public function set_up() {
		parent::set_up();
		$this->requests = array();
		$this->answer   = null;
		add_filter( 'pre_http_request', array( $this, 'fake' ), PHP_INT_MAX, 3 );
	}

	/**
	 * Stands in for the network.
	 *
	 * @param mixed  $preempt Not used.
	 * @param array  $args    The request's arguments.
	 * @param string $url     The address.
	 */
	public function fake( $preempt, $args, $url ) {
		$this->requests[] = compact( 'url', 'args' );

		return $this->answer ?? new WP_Error( 'unexpected_request', 'No request was expected.' );
	}

	private function key() {
		return 'wprag_0123456789ab_' . str_repeat( 'cd', 32 );
	}

	private function client() {
		return new Client( self::BASE, $this->key() );
	}

	private function respond( $status, $body = '' ) {
		$this->answer = array(
			'headers'  => array(),
			'body'     => is_array( $body ) ? wp_json_encode( $body ) : $body,
			'response' => array(
				'code'    => $status,
				'message' => '',
			),
			'cookies'  => array(),
			'filename' => null,
		);
	}

	private function error_body( $code ) {
		return array(
			'error' => array(
				'code'    => $code,
				'message' => 'From the backend ' . $this->key(),
			),
		);
	}

	private function assert_error( $code, $status, $result ) {
		$this->assertWPError( $result );
		$this->assertSame( $code, $result->get_error_code() );
		$this->assertSame( array( 'status' => $status ), $result->get_error_data() );
		$this->assertNotSame( '', $result->get_error_message() );

		$everything = $result->get_error_code() . $result->get_error_message() . wp_json_encode( $result->get_error_data() );
		$this->assertStringNotContainsString( $this->key(), $everything );
		$this->assertStringNotContainsString( 'From the backend', $everything );
		$this->assertStringNotContainsString( 'secret page text', $everything );
	}

	public function data_endpoints() {
		return array(
			'ping'                => array( 'ping', array(), 'GET', '/v1/ping', null, 15 ),
			'put_settings'        => array( 'put_settings', array( array( 'language' => 'en' ) ), 'PUT', '/v1/site/settings', '{"language":"en"}', 15 ),
			'ingest'              => array(
				'ingest',
				array(
					array(
						7 => array(
							'id'     => '43',
							'action' => 'delete',
						),
					),
				),
				'POST',
				'/v1/ingest',
				'{"documents":[{"id":"43","action":"delete"}]}',
				60,
			),
			'finish'              => array(
				'finish',
				array(
					array(
						3 => 42,
						9 => '57',
					),
				),
				'POST',
				'/v1/ingest/finish',
				'{"valid_ids":["42","57"]}',
				60,
			),
			'finish with no ids'  => array( 'finish', array( array() ), 'POST', '/v1/ingest/finish', '{"valid_ids":[]}', 60 ),
			'status'              => array( 'status', array(), 'GET', '/v1/index/status', null, 15 ),
			'get_conversation'    => array( 'get_conversation', array( self::CID ), 'GET', '/v1/conversations/' . self::CID, null, 15 ),
			'delete_conversation' => array( 'delete_conversation', array( self::CID ), 'DELETE', '/v1/conversations/' . self::CID, null, 15 ),
			'delete_site_data'    => array( 'delete_site_data', array(), 'DELETE', '/v1/site-data', null, 15 ),
		);
	}

	/**
	 * @dataProvider data_endpoints
	 */
	public function test_request( $method, $arguments, $verb, $path, $body, $timeout ) {
		$this->respond( 200, '{"ok":true}' );

		$this->assertSame( array( 'ok' => true ), $this->client()->$method( ...$arguments ) );
		$this->assertCount( 1, $this->requests );
		$this->assertSame( self::BASE . $path, $this->requests[0]['url'] );

		$args = $this->requests[0]['args'];
		$this->assertSame( $verb, $args['method'] );
		$this->assertSame( $body, $args['body'] );
		$this->assertSame( $timeout, $args['timeout'] );
		$this->assertSame( 0, $args['redirection'] );
		$this->assertSame( 'wp-rag-chatbot/' . WPRAG_VERSION, $args['user-agent'] );
		$this->assertSame( 2 * MB_IN_BYTES + 1, $args['limit_response_size'] );
		$this->assertSame(
			array(
				'Authorization' => 'Bearer ' . $this->key(),
				'Content-Type'  => 'application/json',
			),
			$args['headers']
		);
	}

	public function test_ingest_returns_queued_and_rejected() {
		$answer = array(
			'queued'   => array( '42' ),
			'rejected' => array(
				array(
					'id'     => '44',
					'reason' => 'url_not_allowed',
				),
			),
		);
		$this->respond( 202, $answer );

		$this->assertSame( $answer, $this->client()->ingest( array( array( 'id' => '42' ) ) ) );
	}

	public function test_204_is_an_empty_array() {
		$this->respond( 204 );

		$this->assertSame( array(), $this->client()->delete_site_data() );
	}

	public function test_empty_object_is_accepted() {
		$this->respond( 200, '{}' );

		$this->assertSame( array(), $this->client()->ping() );
	}

	public function data_failures() {
		return array(
			'error shape'           => array( 401, 'invalid_key', 'invalid_key' ),
			'too large'             => array( 413, 'too_large', 'too_large' ),
			'invalid request'       => array( 422, 'invalid_request', 'invalid_request' ),
			'wrong method'          => array( 405, 'invalid_request', 'invalid_request' ),
			'code with no own text' => array( 409, 'key_limit', 'key_limit' ),
			'5xx with the shape'    => array( 500, 'internal_error', 'internal_error' ),
		);
	}

	/**
	 * @dataProvider data_failures
	 */
	public function test_backend_error_code_is_kept( $status, $backend_code, $expected ) {
		$this->respond( $status, $this->error_body( $backend_code ) );

		$this->assert_error( $expected, $status, $this->client()->ingest( array( array( 'html' => 'secret page text' ) ) ) );
	}

	public function test_a_code_of_40_characters_is_kept() {
		$code = str_repeat( 'a', 40 );
		$this->respond( 422, $this->error_body( $code ) );

		$this->assertSame( $code, $this->client()->ping()->get_error_code() );
	}

	public function data_too_long_codes() {
		return array(
			'41 characters'         => array( str_repeat( 'a', 41 ) ),
			'a 64-character secret' => array( str_repeat( 'cd', 32 ) ),
		);
	}

	/**
	 * @dataProvider data_too_long_codes
	 */
	public function test_a_longer_string_is_never_taken_for_a_code( $code ) {
		$this->respond( 422, $this->error_body( $code ) );

		$this->assertSame( 'wprag_bad_response', $this->client()->ping()->get_error_code() );
	}

	public function data_bad_responses() {
		$key = 'wprag_0123456789ab_' . str_repeat( 'cd', 32 );

		return array(
			'200 with HTML'             => array( 200, '<html>secret page text</html>', 'wprag_bad_response' ),
			'200 with a list'           => array( 200, '[1,2]', 'wprag_bad_response' ),
			'200 with a string'         => array( 200, '"ok"', 'wprag_bad_response' ),
			'200 with nothing'          => array( 200, '', 'wprag_bad_response' ),
			'200 over 2 MB'             => array( 200, '{"a":"' . str_repeat( 'x', 2 * MB_IN_BYTES ) . '"}', 'wprag_bad_response' ),
			'a redirect'                => array( 302, '', 'wprag_bad_response' ),
			'a redirect with the shape' => array( 302, '{"error":{"code":"invalid_key"}}', 'wprag_bad_response' ),
			'4xx without the shape'     => array( 404, 'Not Found', 'wprag_bad_response' ),
			'code that is not a string' => array( 400, '{"error":{"code":["x"]}}', 'wprag_bad_response' ),
			'code that is the key'      => array( 400, '{"error":{"code":"' . $key . '"}}', 'wprag_bad_response' ),
			'502 from a proxy'          => array( 502, '<html>Bad gateway</html>', 'wprag_unreachable' ),
		);
	}

	/**
	 * @dataProvider data_bad_responses
	 */
	public function test_bad_response( $status, $body, $expected ) {
		$this->respond( $status, $body );

		$this->assert_error( $expected, $status, $this->client()->ping() );
		$this->assertCount( 1, $this->requests );
	}

	public function test_transport_failure_is_unreachable() {
		$this->answer = new WP_Error( 'http_request_failed', 'cURL error for Bearer ' . $this->key() );

		$this->assert_error( 'wprag_unreachable', 0, $this->client()->ping() );
	}

	public function test_body_that_is_not_utf8_is_not_sent() {
		$result = $this->client()->ingest( array( array( 'html' => "secret page text \xc3\x28" ) ) );

		$this->assert_error( 'wprag_bad_request', 0, $result );
		$this->assertSame( array(), $this->requests );
	}

	public function test_conversation_id_must_be_a_uuid() {
		foreach ( array( '', '../site-data', self::CID . '/..', self::CID . '?a=1' ) as $cid ) {
			$this->assert_error( 'wprag_bad_request', 0, $this->client()->get_conversation( $cid ) );
			$this->assert_error( 'wprag_bad_request', 0, $this->client()->delete_conversation( $cid ) );
		}
		$this->assertSame( array(), $this->requests );
	}

	public function test_from_options_without_a_key() {
		Options::update( array( 'backend_url' => self::BASE ) );

		$this->assert_error( 'wprag_not_configured', 0, Client::from_options() );
	}

	public function test_from_options_without_an_address() {
		Options::set_api_key( $this->key() );

		$this->assert_error( 'wprag_not_configured', 0, Client::from_options() );
	}

	public function test_from_options_uses_the_saved_address_and_key() {
		Options::update( array( 'backend_url' => 'http://localhost:8000/' ) );
		Options::set_api_key( $this->key() );
		$this->respond( 200, '{"site":"Shop"}' );

		$client = Client::from_options();

		$this->assertInstanceOf( Client::class, $client );
		$this->assertSame( array( 'site' => 'Shop' ), $client->ping() );
		$this->assertSame( 'http://localhost:8000/v1/ping', $this->requests[0]['url'] );
		$this->assertSame( 'Bearer ' . $this->key(), $this->requests[0]['args']['headers']['Authorization'] );
	}

	public function data_retryable() {
		return array(
			'unreachable'     => array( 'wprag_unreachable', 0, true ),
			'internal error'  => array( 'internal_error', 500, true ),
			'too many chats'  => array( 'too_many_chats', 429, true ),
			'any 429'         => array( 'quota_exceeded', 429, true ),
			'503'             => array( 'not_ready', 503, true ),
			'invalid request' => array( 'invalid_request', 422, false ),
			'invalid key'     => array( 'invalid_key', 401, false ),
			'bad response'    => array( 'wprag_bad_response', 200, false ),
			'bad request'     => array( 'wprag_bad_request', 0, false ),
			'not configured'  => array( 'wprag_not_configured', 0, false ),
		);
	}

	/**
	 * @dataProvider data_retryable
	 */
	public function test_is_retryable( $code, $status, $expected ) {
		$this->assertSame( $expected, Client::is_retryable( new WP_Error( $code, 'x', array( 'status' => $status ) ) ) );
	}

	public function test_is_retryable_without_data() {
		$this->assertFalse( Client::is_retryable( new WP_Error( 'other' ) ) );
	}
}
