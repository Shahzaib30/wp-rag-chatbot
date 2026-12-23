<?php

class WPRAG_Options_Test extends WPRAG_TestCase {

	const KEY          = 'wprag_0123456789ab_00112233445566778899aabbccddeeff00112233445566778899aabbccddeeff';
	const CONSTANT_KEY = 'wprag_ba9876543210_ffeeddccbbaa99887766554433221100ffeeddccbbaa99887766554433221100';

	public function test_defaults_are_returned_when_nothing_is_saved() {
		$expected = array(
			'backend_url'         => '',
			'enabled'             => false,
			'color'               => '#1f6feb',
			'greeting'            => 'Hi! Ask me about our site.',
			'position'            => 'right',
			'post_types'          => array( 'page', 'post' ),
			'lead_after'          => 3,
			'lead_skippable'      => true,
			'lead_consent_text'   => 'I agree to be contacted about my enquiry.',
			'dont_know_text'      => 'Sorry, I could not find that on this site.',
			'privacy_text'        => 'AI answers can be wrong.',
			'privacy_url'         => '',
			'rate_visitor_minute' => 10,
			'rate_visitor_day'    => 100,
			'rate_ip_minute'      => 30,
			'rate_ip_day'         => 300,
			'trusted_proxies'     => array(),
			'delete_on_uninstall' => false,
		);

		$this->assertSame( $expected, \WPRAG\Options::defaults() );
		$this->assertSame( $expected, \WPRAG\Options::all() );
		$this->assertSame( 3, \WPRAG\Options::get( 'lead_after' ) );
		$this->assertNull( \WPRAG\Options::get( 'unknown' ) );
	}

	public function test_update_saves_sanitized_values_and_keeps_the_others() {
		\WPRAG\Options::update( array( 'greeting' => 'Hello' ) );
		\WPRAG\Options::update(
			array(
				'color'   => 'red',
				'unknown' => 'x',
			)
		);

		$saved = get_option( \WPRAG\Options::OPTION );
		$this->assertSame( 'Hello', $saved['greeting'] );
		$this->assertSame( '#1f6feb', $saved['color'] );
		$this->assertArrayNotHasKey( 'unknown', $saved );
		$this->assertArrayHasKey( 'wprag_settings', wp_load_alloptions( true ) );
	}

	public function test_key_is_stored_apart_and_not_autoloaded() {
		$this->assertTrue( \WPRAG\Options::set_api_key( self::KEY ) );

		$this->assertSame( self::KEY, get_option( 'wprag_api_key' ) );
		$this->assertArrayNotHasKey( 'wprag_api_key', wp_load_alloptions( true ) );
		$this->assertSame( self::KEY, \WPRAG\Options::api_key() );
		$this->assertSame( 'option', \WPRAG\Options::key_source() );
		$this->assertStringNotContainsString( self::KEY, wp_json_encode( \WPRAG\Options::all() ) );
	}

	public function test_without_a_key_there_is_no_source_or_hint() {
		$this->assertSame( '', \WPRAG\Options::api_key() );
		$this->assertSame( 'none', \WPRAG\Options::key_source() );
		$this->assertSame( '', \WPRAG\Options::key_hint() );
	}

	public function test_key_hint_is_the_last_four_characters() {
		\WPRAG\Options::set_api_key( self::KEY );

		$this->assertSame( 'eeff', \WPRAG\Options::key_hint() );
	}

	public function test_set_api_key_refuses_nonsense_and_stores_nothing() {
		$this->assertFalse( \WPRAG\Options::set_api_key( 'nonsense' ) );
		$this->assertFalse( get_option( 'wprag_api_key' ) );

		\WPRAG\Options::set_api_key( self::KEY );
		$this->assertFalse( \WPRAG\Options::set_api_key( 'nonsense' ) );
		$this->assertSame( self::KEY, get_option( 'wprag_api_key' ) );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_the_constant_wins_over_the_option() {
		\WPRAG\Options::set_api_key( self::KEY );
		define( 'WPRAG_API_KEY', self::CONSTANT_KEY );

		$this->assertSame( self::CONSTANT_KEY, \WPRAG\Options::api_key() );
		$this->assertSame( 'constant', \WPRAG\Options::key_source() );
		$this->assertSame( '1100', \WPRAG\Options::key_hint() );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_an_empty_constant_is_ignored() {
		\WPRAG\Options::set_api_key( self::KEY );
		define( 'WPRAG_API_KEY', '' );

		$this->assertSame( self::KEY, \WPRAG\Options::api_key() );
		$this->assertSame( 'option', \WPRAG\Options::key_source() );
	}

	public function test_internal_url_is_the_backend_url_by_default() {
		\WPRAG\Options::update( array( 'backend_url' => 'https://api.example.com' ) );

		$this->assertSame( 'https://api.example.com', \WPRAG\Options::backend_url() );
		$this->assertSame( 'https://api.example.com', \WPRAG\Options::internal_url() );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_internal_url_constant_changes_only_the_server_side_url() {
		define( 'WPRAG_INTERNAL_BACKEND_URL', 'http://backend:8000/' );
		\WPRAG\Options::update( array( 'backend_url' => 'https://api.example.com' ) );

		$this->assertSame( 'https://api.example.com', \WPRAG\Options::backend_url() );
		$this->assertSame( 'http://backend:8000', \WPRAG\Options::internal_url() );
	}

	public function test_is_configured_needs_a_url_and_a_key() {
		$this->assertFalse( \WPRAG\Options::is_configured() );

		\WPRAG\Options::set_api_key( self::KEY );
		$this->assertFalse( \WPRAG\Options::is_configured() );

		\WPRAG\Options::update( array( 'backend_url' => 'https://api.example.com' ) );
		$this->assertTrue( \WPRAG\Options::is_configured() );

		update_option( 'wprag_api_key', 'nonsense' );
		$this->assertFalse( \WPRAG\Options::is_configured() );
	}

	private function sanitized( string $name, $value ) {
		return \WPRAG\Options::sanitize( array( $name => $value ) )[ $name ];
	}

	public function test_sanitize_backend_url() {
		$cases = array(
			'https://api.example.com'         => 'https://api.example.com',
			' https://api.example.com/ '      => 'https://api.example.com',
			'https://example.com:8443/chat/'  => 'https://example.com:8443/chat',
			'http://localhost:8000'           => 'http://localhost:8000',
			'http://127.0.0.1:8000'           => 'http://127.0.0.1:8000',
			'http://example.com'              => '',
			'http://localhost.example.com'    => '',
			'https://user:pw@api.example.com' => '',
			'https://user@api.example.com'    => '',
			'https://api.example.com?a=1'     => '',
			'https://api.example.com?'        => '',
			'https://api.example.com#top'     => '',
			'https://api.example.com\\@evil'  => '',
			'https://api example.com'         => '',
			'ftp://api.example.com'           => '',
			'api.example.com'                 => '',
			'https://'                        => '',
			''                                => '',
		);

		foreach ( $cases as $input => $expected ) {
			$this->assertSame( $expected, $this->sanitized( 'backend_url', $input ), $input );
		}
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_http_is_kept_when_the_constant_allows_it() {
		define( 'WPRAG_ALLOW_HTTP', true );

		$this->assertSame( 'http://example.com', $this->sanitized( 'backend_url', 'http://example.com' ) );
		$this->assertSame( '', $this->sanitized( 'backend_url', 'ftp://example.com' ) );
	}

	public function test_sanitize_color_and_position() {
		$this->assertSame( '#1f6feb', $this->sanitized( 'color', 'red' ) );
		$this->assertSame( '#1f6feb', $this->sanitized( 'color', '#fff' ) );
		$this->assertSame( '#1f6feb', $this->sanitized( 'color', "#abcdef\n" ) );
		$this->assertSame( '#AbCdEf', $this->sanitized( 'color', '#AbCdEf' ) );
		$this->assertSame( 'left', $this->sanitized( 'position', 'left' ) );
		$this->assertSame( 'right', $this->sanitized( 'position', 'top' ) );
	}

	public function test_sanitize_post_types() {
		$this->assertSame( array( 'post', 'page' ), $this->sanitized( 'post_types', array( 'post', 'attachment', 'nope', 'revision', 'page', 'post' ) ) );
		$this->assertSame( array(), $this->sanitized( 'post_types', 'post' ) );
	}

	public function test_sanitize_numbers() {
		$this->assertSame( 0, $this->sanitized( 'lead_after', '0' ) );
		$this->assertSame( 0, $this->sanitized( 'lead_after', -1 ) );
		$this->assertSame( 50, $this->sanitized( 'lead_after', 51 ) );
		$this->assertSame( 3, $this->sanitized( 'lead_after', 'many' ) );

		foreach ( array( 'rate_visitor_minute', 'rate_visitor_day', 'rate_ip_minute', 'rate_ip_day' ) as $name ) {
			$this->assertSame( 1, $this->sanitized( $name, 0 ), $name );
			$this->assertSame( 100000, $this->sanitized( $name, 100001 ), $name );
			$this->assertSame( 7, $this->sanitized( $name, '7' ), $name );
			$this->assertSame( \WPRAG\Options::defaults()[ $name ], $this->sanitized( $name, '' ), $name );
		}
	}

	public function test_sanitize_texts() {
		$this->assertSame( 'Hello there', $this->sanitized( 'greeting', '<b>Hello</b> there<script>x()</script>' ) );
		$this->assertSame( str_repeat( 'é', 300 ), $this->sanitized( 'greeting', str_repeat( 'é', 301 ) ) );
		$this->assertSame( '', $this->sanitized( 'greeting', '' ) );
		$this->assertSame( str_repeat( 'a', 500 ), $this->sanitized( 'dont_know_text', str_repeat( 'a', 501 ) ) );
		$this->assertSame( \WPRAG\Options::defaults()['dont_know_text'], $this->sanitized( 'dont_know_text', '  ' ) );
		$this->assertSame( str_repeat( 'a', 300 ), $this->sanitized( 'privacy_text', str_repeat( 'a', 301 ) ) );
		$this->assertSame( str_repeat( 'a', 300 ), $this->sanitized( 'lead_consent_text', str_repeat( 'a', 301 ) ) );
		$this->assertSame( 'Yes', $this->sanitized( 'lead_consent_text', '<b>Yes</b>' ) );
		$this->assertSame( 'I agree to be contacted about my enquiry.', $this->sanitized( 'lead_consent_text', ' <br> ' ) );
		$this->assertSame( 'https://example.com/privacy', $this->sanitized( 'privacy_url', 'https://example.com/privacy' ) );
		$this->assertSame( '', $this->sanitized( 'privacy_url', 'javascript:alert(1)' ) );
	}

	public function test_sanitize_booleans() {
		foreach ( array( 'enabled', 'lead_skippable', 'delete_on_uninstall' ) as $name ) {
			$this->assertTrue( $this->sanitized( $name, '1' ), $name );
			$this->assertFalse( $this->sanitized( $name, '0' ), $name );
		}
	}

	public function test_sanitize_trusted_proxies() {
		$input = array( '10.0.0.0/8', ' ::1 ', 'banana', '192.168.1.1', '2001:db8::/32', '10.0.0.0/33', '::1/129', '10.0.0.0/', '10.0.0.0/8/8', '10.0.0.0/-1' );
		$valid = array( '10.0.0.0/8', '::1', '192.168.1.1', '2001:db8::/32' );

		$this->assertSame( $valid, $this->sanitized( 'trusted_proxies', $input ) );
		$this->assertSame( array( '10.0.0.1', '::1' ), $this->sanitized( 'trusted_proxies', "10.0.0.1\r\nbanana\r\n\r\n::1\n" ) );
	}
}
