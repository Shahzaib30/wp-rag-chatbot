<?php
/**
 * The backend API key's format.
 *
 * @package WPRAG
 */

namespace WPRAG;

defined( 'ABSPATH' ) || exit;

/**
 * Reads keys of the form wprag_<kid>_<secret>.
 */
final class Api_Key {

	/**
	 * Splits a key into its parts.
	 *
	 * @param string $key The whole key.
	 * @return array{kid: string, secret: string}|null Null when the key is not well formed.
	 */
	public static function parse( string $key ): ?array {
		if ( ! preg_match( '/\Awprag_([0-9a-f]{12})_([0-9a-f]{64})\z/', $key, $matches ) ) {
			return null;
		}

		return array(
			'kid'    => $matches[1],
			'secret' => $matches[2],
		);
	}
}
