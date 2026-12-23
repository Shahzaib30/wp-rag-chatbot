<?php
/**
 * The anonymous visitor: the session cookie and the address.
 *
 * @package WPRAG
 */

namespace WPRAG;

defined( 'ABSPATH' ) || exit;

/**
 * Identifies who is chatting, by a random cookie and by IP address.
 */
final class Visitor {

	/**
	 * The name of the session cookie.
	 */
	public const COOKIE = 'wprag_vid';

	private const LIFETIME_DAYS = 30;

	/**
	 * Stands in for setcookie() when set.
	 *
	 * @var callable|null
	 */
	private static $cookie_writer = null;

	/**
	 * Replaces the function that sends the cookie, for tests.
	 *
	 * @param callable|null $writer Takes the name, value and setcookie() options; null restores setcookie().
	 */
	public static function write_cookies_with( ?callable $writer ): void {
		self::$cookie_writer = $writer;
	}

	/**
	 * Returns the visitor's id from the cookie, or null when there is no UUID in it. It is lower-cased: the
	 * backend ignores case, so re-casing the cookie must not give fresh rate limits.
	 */
	public static function id(): ?string {
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Only a UUID gets through.
		$value = isset( $_COOKIE[ self::COOKIE ] ) ? wp_unslash( $_COOKIE[ self::COOKIE ] ) : null;

		return is_string( $value ) && Passes::is_uuid( $value ) ? strtolower( $value ) : null;
	}

	/**
	 * Returns the visitor's id, first giving a new visitor one. The expiry of an existing cookie is left as it is.
	 */
	public static function ensure(): string {
		$id = self::id();
		if ( null !== $id ) {
			return $id;
		}

		$id = Passes::uuid4();
		self::write_cookie(
			self::COOKIE,
			$id,
			array(
				'expires'  => time() + self::LIFETIME_DAYS * DAY_IN_SECONDS,
				'path'     => COOKIEPATH ? COOKIEPATH : '/',
				'domain'   => (string) COOKIE_DOMAIN,
				'secure'   => is_ssl(),
				'httponly' => true,
				'samesite' => 'Lax',
			)
		);
		// So that the rest of this request sees it too.
		$_COOKIE[ self::COOKIE ] = $id;

		return $id;
	}

	/**
	 * Returns the visitor's address, or 'unknown'. X-Forwarded-For is read only when a trusted proxy connected:
	 * the right-most address in it that is not a trusted proxy too. Anything further left could be made up.
	 */
	public static function ip(): string {
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Validated by parse_ip().
		$remote = isset( $_SERVER['REMOTE_ADDR'] ) ? self::parse_ip( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : null;
		if ( null === $remote ) {
			return 'unknown';
		}

		$proxies = (array) Options::get( 'trusted_proxies' );
		if ( ! isset( $_SERVER['HTTP_X_FORWARDED_FOR'] ) || ! self::is_trusted( $remote, $proxies ) ) {
			return $remote;
		}

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Each part is validated by parse_ip().
		$forwarded = (string) wp_unslash( $_SERVER['HTTP_X_FORWARDED_FOR'] );
		foreach ( array_reverse( explode( ',', $forwarded ) ) as $entry ) {
			$address = self::parse_ip( self::without_port( trim( $entry ) ) );
			if ( null === $address ) {
				break;
			}
			if ( ! self::is_trusted( $address, $proxies ) ) {
				return $address;
			}
		}

		return $remote;
	}

	/**
	 * Returns a keyed hash of the address, so that the address itself is not stored. An IPv6 address counts
	 * by its /64, which one client usually has to itself.
	 */
	public static function ip_hash(): string {
		$ip = self::ip();
		if ( str_contains( $ip, ':' ) ) {
			$ip = inet_ntop( substr( inet_pton( $ip ), 0, 8 ) . str_repeat( "\0", 8 ) );
		}

		return hash_hmac( 'sha256', $ip, wp_salt( 'nonce' ) );
	}

	/**
	 * Takes the port, and the brackets around IPv6, off an X-Forwarded-For entry.
	 *
	 * @param string $entry One entry of the header.
	 */
	private static function without_port( string $entry ): string {
		// Either [address] with or without a port, or address:port with no other colon.
		if ( preg_match( '/\A\[([^\]]+)\](?::\d{1,5})?\z/', $entry, $matches ) || preg_match( '/\A([^:]+):\d{1,5}\z/', $entry, $matches ) ) {
			return $matches[1];
		}

		return $entry;
	}

	/**
	 * Sends a cookie.
	 *
	 * @param string $name    The cookie's name.
	 * @param string $value   Its value.
	 * @param array  $options The options of setcookie().
	 */
	private static function write_cookie( string $name, string $value, array $options ): void {
		if ( null !== self::$cookie_writer ) {
			( self::$cookie_writer )( $name, $value, $options );
		} elseif ( ! headers_sent() ) {
			setcookie( $name, $value, $options );
		}
	}

	/**
	 * Returns an address in its one standard spelling, with IPv4 written as IPv6 turned back, or null.
	 *
	 * @param mixed $value What may be an address.
	 */
	private static function parse_ip( mixed $value ): ?string {
		if ( ! is_string( $value ) || false === filter_var( $value, FILTER_VALIDATE_IP ) ) {
			return null;
		}

		$bytes = inet_pton( $value );
		if ( 16 === strlen( $bytes ) && str_starts_with( $bytes, str_repeat( "\0", 10 ) . "\xff\xff" ) ) {
			$bytes = substr( $bytes, 12 );
		}

		return inet_ntop( $bytes );
	}

	/**
	 * Tells whether an address is one of the proxies or inside one of their ranges.
	 *
	 * @param string   $address A result of parse_ip().
	 * @param string[] $proxies Addresses and CIDR ranges.
	 */
	private static function is_trusted( string $address, array $proxies ): bool {
		$bytes = inet_pton( $address );

		foreach ( $proxies as $proxy ) {
			$parts = explode( '/', $proxy );
			if ( false === filter_var( $parts[0], FILTER_VALIDATE_IP ) ) {
				continue;
			}

			$range = inet_pton( $parts[0] );
			if ( strlen( $range ) !== strlen( $bytes ) ) {
				continue;
			}

			$bits  = isset( $parts[1] ) ? min( (int) $parts[1], 8 * strlen( $bytes ) ) : 8 * strlen( $bytes );
			$whole = intdiv( $bits, 8 );
			if ( substr( $bytes, 0, $whole ) !== substr( $range, 0, $whole ) ) {
				continue;
			}

			$mask = ( 0xff << ( 8 - $bits % 8 ) ) & 0xff;
			if ( 0 === $bits % 8 || ( ord( $bytes[ $whole ] ) & $mask ) === ( ord( $range[ $whole ] ) & $mask ) ) {
				return true;
			}
		}//end foreach

		return false;
	}
}
