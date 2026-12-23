<?php
/**
 * Tests of the visitor cookie and address.
 *
 * @package WPRAG
 */

use WPRAG\Options;
use WPRAG\Passes;
use WPRAG\Visitor;

class WPRAG_Visitor_Test extends WPRAG_TestCase {

	private array $server;
	private array $cookie;
	private array $written = array();

	public function set_up() {
		parent::set_up();
		$this->server  = $_SERVER;
		$this->cookie  = $_COOKIE;
		$this->written = array();
		unset( $_COOKIE[ Visitor::COOKIE ], $_SERVER['HTTP_X_FORWARDED_FOR'] );
		Visitor::write_cookies_with(
			function ( string $name, string $value, array $options ): void {
				$this->written[] = array(
					'name'    => $name,
					'value'   => $value,
					'options' => $options,
				);
			}
		);
	}

	public function tear_down() {
		$_SERVER = $this->server;
		$_COOKIE = $this->cookie;
		Visitor::write_cookies_with( null );
		parent::tear_down();
	}

	private function peer( string $remote, ?string $forwarded = null, array $proxies = array() ): string {
		Options::update( array( 'trusted_proxies' => $proxies ) );
		$_SERVER['REMOTE_ADDR'] = $remote;
		unset( $_SERVER['HTTP_X_FORWARDED_FOR'] );
		if ( null !== $forwarded ) {
			$_SERVER['HTTP_X_FORWARDED_FOR'] = $forwarded;
		}

		return Visitor::ip();
	}

	public function test_ensure_sets_a_uuid_cookie_once() {
		$this->assertNull( Visitor::id() );

		$id = Visitor::ensure();

		$this->assertTrue( Passes::is_uuid( $id ) );
		$this->assertSame( '4', $id[14] );
		$this->assertSame( $id, Visitor::id() );
		$this->assertSame( $id, Visitor::ensure() );
		$this->assertCount( 1, $this->written, 'The expiry is not renewed.' );
		$this->assertSame( 'wprag_vid', $this->written[0]['name'] );
		$this->assertSame( $id, $this->written[0]['value'] );

		$options = $this->written[0]['options'];
		$this->assertEqualsWithDelta( time() + 30 * DAY_IN_SECONDS, $options['expires'], 2 );
		$this->assertSame( COOKIEPATH ? COOKIEPATH : '/', $options['path'] );
		$this->assertSame( (string) COOKIE_DOMAIN, $options['domain'] );
		$this->assertSame( is_ssl(), $options['secure'] );
		$this->assertTrue( $options['httponly'] );
		$this->assertSame( 'Lax', $options['samesite'] );
	}

	public function test_the_cookie_is_secure_over_https() {
		$_SERVER['HTTPS'] = 'on';

		Visitor::ensure();

		$this->assertTrue( $this->written[0]['options']['secure'] );
	}

	public function test_a_cookie_that_is_not_a_uuid_is_replaced() {
		foreach ( array( 'abc', '', array( Passes::uuid4() ), Passes::uuid4() . "\n" ) as $bad ) {
			$_COOKIE[ Visitor::COOKIE ] = $bad;

			$this->assertNull( Visitor::id() );
			$this->assertTrue( Passes::is_uuid( Visitor::ensure() ) );
		}
		$this->assertCount( 4, $this->written );
	}

	public function test_ip_ignores_forwarded_header_unless_the_peer_is_a_trusted_proxy() {
		$this->assertSame( '203.0.113.5', $this->peer( '203.0.113.5', '198.51.100.1' ) );
		$this->assertSame( '203.0.113.5', $this->peer( '203.0.113.5', '198.51.100.1', array( '10.0.0.0/8' ) ) );
		$this->assertSame( '198.51.100.1', $this->peer( '10.1.2.3', '198.51.100.1', array( '10.0.0.0/8' ) ) );
		$this->assertSame( '10.1.2.3', $this->peer( '10.1.2.3', null, array( '10.0.0.0/8' ) ) );

		$_SERVER['HTTP_CLIENT_IP'] = '198.51.100.9';
		$_SERVER['HTTP_X_REAL_IP'] = '198.51.100.9';
		$this->assertSame( '10.1.2.3', $this->peer( '10.1.2.3', null, array( '10.1.2.3' ) ) );
	}

	public function test_ip_takes_the_rightmost_untrusted_forwarded_address() {
		$proxies = array( '10.0.0.0/8', '192.0.2.1' );

		$this->assertSame( '198.51.100.7', $this->peer( '10.0.0.1', '1.1.1.1, 198.51.100.7, 192.0.2.1,10.9.9.9', $proxies ) );
		$this->assertSame( '10.0.0.1', $this->peer( '10.0.0.1', '10.0.0.2, 192.0.2.1', $proxies ), 'Only proxies.' );
		$this->assertSame( '10.0.0.1', $this->peer( '10.0.0.1', '1.1.1.1, nonsense, 10.0.0.2', $proxies ), 'Nothing left of a bad entry is believed.' );
		$this->assertSame( '10.0.0.1', $this->peer( '10.0.0.1', '', $proxies ) );
	}

	public function test_ip_matches_ranges_on_any_bit_boundary_and_ipv6() {
		$forwarded = '198.51.100.7';

		$this->assertSame( $forwarded, $this->peer( '172.31.255.255', $forwarded, array( '172.16.0.0/12' ) ) );
		$this->assertSame( '172.32.0.0', $this->peer( '172.32.0.0', $forwarded, array( '172.16.0.0/12' ) ) );
		$this->assertSame( $forwarded, $this->peer( '8.8.8.8', $forwarded, array( '0.0.0.0/1' ) ) );
		$this->assertSame( $forwarded, $this->peer( '2001:db8:ffff::1', $forwarded, array( '2001:db8::/32' ) ) );
		$this->assertSame( '2001:db9::1', $this->peer( '2001:db9::1', $forwarded, array( '2001:db8::/32' ) ) );
		$this->assertSame( '2001:db8::5', $this->peer( '::1', '2001:DB8:0:0:0:0:0:5', array( '0:0:0:0:0:0:0:1' ) ) );
		$this->assertSame( '::1', $this->peer( '::1', $forwarded, array( '0.0.0.0/0' ) ), 'An IPv4 range holds no IPv6 address.' );
		$this->assertSame( $forwarded, $this->peer( '::ffff:10.0.0.1', $forwarded, array( '10.0.0.0/8' ) ) );
	}

	public function test_a_port_on_a_forwarded_address_is_stripped() {
		$proxies = array( '10.0.0.0/8' );

		$this->assertSame( '198.51.100.7', $this->peer( '10.0.0.1', '198.51.100.7:51234', $proxies ) );
		$this->assertSame( '2001:db8::1', $this->peer( '10.0.0.1', '[2001:db8::1]:443', $proxies ) );
		$this->assertSame( '2001:db8::1', $this->peer( '10.0.0.1', '[2001:db8::1]', $proxies ) );
		$this->assertSame( '198.51.100.7', $this->peer( '10.0.0.1', '198.51.100.7, 10.0.0.2:80', $proxies ) );
		$this->assertSame( '10.0.0.1', $this->peer( '10.0.0.1', '198.51.100.7:abc', $proxies ) );
	}

	public function test_ip_hash_takes_an_ipv6_address_by_its_64() {
		$hash = function ( string $address ): string {
			$this->peer( $address );
			return Visitor::ip_hash();
		};

		$this->assertSame( $hash( '2001:db8:1:2::1' ), $hash( '2001:DB8:1:2:ffff:ffff:ffff:ffff' ) );
		$this->assertNotSame( $hash( '2001:db8:1:2::1' ), $hash( '2001:db8:1:3::1' ) );
		$this->assertSame( $hash( '203.0.113.5' ), $hash( '::ffff:203.0.113.5' ) );
		$this->assertNotSame( $hash( '::ffff:203.0.113.5' ), $hash( '::ffff:203.0.113.6' ) );
	}

	public function test_the_case_of_the_cookie_does_not_make_a_new_visitor() {
		$id                         = 'abcdef01-2345-4678-9abc-def012345678';
		$_COOKIE[ Visitor::COOKIE ] = strtoupper( $id );

		$this->assertSame( $id, Visitor::id() );
		$this->assertSame( $id, Visitor::ensure() );
		$this->assertSame( array(), $this->written );
	}

	public function test_an_unusable_peer_address_is_unknown() {
		$this->assertSame( 'unknown', $this->peer( 'garbage', '198.51.100.1', array( '0.0.0.0/0' ) ) );
		unset( $_SERVER['REMOTE_ADDR'] );
		$this->assertSame( 'unknown', Visitor::ip() );
	}

	public function test_ip_hash_is_keyed_and_hides_the_address() {
		$this->peer( '203.0.113.5' );
		$first = Visitor::ip_hash();

		$this->assertSame( hash_hmac( 'sha256', '203.0.113.5', wp_salt( 'nonce' ) ), $first );
		$this->peer( '203.0.113.6' );
		$this->assertNotSame( $first, Visitor::ip_hash() );
	}
}
