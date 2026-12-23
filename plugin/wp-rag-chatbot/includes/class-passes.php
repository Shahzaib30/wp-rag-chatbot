<?php
/**
 * Chat passes.
 *
 * @package WPRAG
 */

namespace WPRAG;

defined( 'ABSPATH' ) || exit;

/**
 * Signs the short-lived passes a browser sends to the backend. One pass is good for one message.
 */
final class Passes {

	/**
	 * How long a pass lasts, in seconds. The backend accepts no more.
	 */
	private const LIFETIME = 60;

	/**
	 * Derives the signing key from the API key's secret.
	 *
	 * @param string $secret The 64 hexadecimal characters, used as they are written.
	 * @return string 32 raw bytes.
	 */
	public static function pass_key( string $secret ): string {
		return hash_hmac( 'sha256', 'chat-pass-v1', $secret, true );
	}

	/**
	 * Makes a signed pass.
	 *
	 * @param string      $kid      The kid of the API key.
	 * @param string      $pass_key The result of pass_key().
	 * @param string      $vid      The visitor's UUID.
	 * @param string      $cid      The conversation's UUID.
	 * @param int|null    $now      Unix time; the current time when null.
	 * @param string|null $jti      The pass's UUID; a new one when null.
	 */
	public static function issue( string $kid, string $pass_key, string $vid, string $cid, ?int $now = null, ?string $jti = null ): string {
		$now   ??= time();
		$payload = self::base64url(
			wp_json_encode(
				array(
					'kid' => $kid,
					'jti' => $jti ?? self::uuid4(),
					'vid' => $vid,
					'cid' => $cid,
					'iat' => $now,
					'exp' => $now + self::LIFETIME,
				),
				JSON_UNESCAPED_SLASHES
			)
		);

		return $payload . '.' . self::base64url( hash_hmac( 'sha256', $payload, $pass_key, true ) );
	}

	/**
	 * Returns a random version 4 UUID. wp_generate_uuid4() is not cryptographically random.
	 */
	public static function uuid4(): string {
		$bytes    = random_bytes( 16 );
		$bytes[6] = chr( ( ord( $bytes[6] ) & 0x0f ) | 0x40 );
		$bytes[8] = chr( ( ord( $bytes[8] ) & 0x3f ) | 0x80 );

		return vsprintf( '%s%s-%s-%s-%s-%s%s%s', str_split( bin2hex( $bytes ), 4 ) );
	}

	/**
	 * Tells whether a value is a hyphenated UUID.
	 *
	 * @param string $value The value to check.
	 */
	public static function is_uuid( string $value ): bool {
		return 1 === preg_match( '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i', $value );
	}

	/**
	 * Encodes without padding, in the URL-safe alphabet.
	 *
	 * @param string $bytes The bytes to encode.
	 */
	private static function base64url( string $bytes ): string {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- The pass format.
		return rtrim( strtr( base64_encode( $bytes ), '+/', '-_' ), '=' );
	}
}
