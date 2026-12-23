<?php

class WPRAG_Passes_Test extends WPRAG_TestCase {

	const KEY = 'wprag_0123456789ab_00112233445566778899aabbccddeeff00112233445566778899aabbccddeeff';

	private function pass_key(): string {
		return \WPRAG\Passes::pass_key( \WPRAG\Api_Key::parse( self::KEY )['secret'] );
	}

	private function payload( string $pass ): array {
		$payload = explode( '.', $pass )[0];

		// Reads back what issue() encoded.
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		return json_decode( base64_decode( strtr( $payload, '-_', '+/' ) ), true );
	}

	public function test_parse_returns_kid_and_secret() {
		$this->assertSame(
			array(
				'kid'    => '0123456789ab',
				'secret' => '00112233445566778899aabbccddeeff00112233445566778899aabbccddeeff',
			),
			\WPRAG\Api_Key::parse( self::KEY )
		);
	}

	public function test_pass_key_matches_the_backend_vector() {
		$this->assertSame( '5cd78db1e2bdd230c422ca5dab7a9227bad8e921ad49bf7ed764c8105634001e', bin2hex( $this->pass_key() ) );
	}

	public function test_pass_matches_the_backend_vector() {
		$pass = \WPRAG\Passes::issue( '0123456789ab', $this->pass_key(), '22222222-2222-4222-8222-222222222222', '33333333-3333-4333-8333-333333333333', 1800000000, '11111111-1111-4111-8111-111111111111' );

		$this->assertSame( 'eyJraWQiOiIwMTIzNDU2Nzg5YWIiLCJqdGkiOiIxMTExMTExMS0xMTExLTQxMTEtODExMS0xMTExMTExMTExMTEiLCJ2aWQiOiIyMjIyMjIyMi0yMjIyLTQyMjItODIyMi0yMjIyMjIyMjIyMjIiLCJjaWQiOiIzMzMzMzMzMy0zMzMzLTQzMzMtODMzMy0zMzMzMzMzMzMzMzMiLCJpYXQiOjE4MDAwMDAwMDAsImV4cCI6MTgwMDAwMDA2MH0.envUCF--eIVqWgflFK7Mvd-O8NN-n0tGoJ8IRXvUjC8', $pass );
	}

	public function test_each_pass_has_a_new_jti_and_expires_60_seconds_after_iat() {
		$vid    = \WPRAG\Passes::uuid4();
		$cid    = \WPRAG\Passes::uuid4();
		$before = time();
		$first  = $this->payload( \WPRAG\Passes::issue( '0123456789ab', $this->pass_key(), $vid, $cid ) );
		$second = $this->payload( \WPRAG\Passes::issue( '0123456789ab', $this->pass_key(), $vid, $cid ) );
		$after  = time();

		$this->assertNotSame( $first['jti'], $second['jti'] );
		$this->assertTrue( \WPRAG\Passes::is_uuid( $first['jti'] ) );
		$this->assertGreaterThanOrEqual( $before, $first['iat'] );
		$this->assertLessThanOrEqual( $after, $first['iat'] );
		$this->assertSame( $first['iat'] + 60, $first['exp'] );
	}

	public function test_uuid4_is_a_version_4_uuid() {
		$uuid = \WPRAG\Passes::uuid4();

		$this->assertMatchesRegularExpression( '/\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/', $uuid );
		$this->assertNotSame( $uuid, \WPRAG\Passes::uuid4() );
	}

	public function test_is_uuid_accepts_only_a_hyphenated_uuid() {
		$this->assertTrue( \WPRAG\Passes::is_uuid( '22222222-2222-4222-8222-222222222222' ) );
		$this->assertTrue( \WPRAG\Passes::is_uuid( 'ABCDEF01-2222-4222-8222-222222222222' ) );
		$this->assertFalse( \WPRAG\Passes::is_uuid( '' ) );
		$this->assertFalse( \WPRAG\Passes::is_uuid( '22222222222242228222222222222222' ) );
		$this->assertFalse( \WPRAG\Passes::is_uuid( "22222222-2222-4222-8222-222222222222\n" ) );
		$this->assertFalse( \WPRAG\Passes::is_uuid( 'g2222222-2222-4222-8222-222222222222' ) );
	}

	public function test_parse_refuses_upper_case_short_and_padded_keys() {
		$bad = array(
			'',
			'nonsense',
			strtoupper( self::KEY ),
			'wprag_0123456789AB_' . str_repeat( 'a', 64 ),
			substr( self::KEY, 0, -1 ),
			self::KEY . '0',
			' ' . self::KEY,
			self::KEY . ' ',
			self::KEY . "\n",
		);

		foreach ( $bad as $key ) {
			$this->assertNull( \WPRAG\Api_Key::parse( $key ), wp_json_encode( $key ) );
		}
	}
}
