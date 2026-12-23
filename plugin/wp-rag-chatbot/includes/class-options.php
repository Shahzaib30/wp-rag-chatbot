<?php
/**
 * The plugin's settings and API key.
 *
 * @package WPRAG
 */

namespace WPRAG;

defined( 'ABSPATH' ) || exit;

/**
 * Reads, checks and saves the settings. The API key is kept apart, in an option that is not autoloaded.
 */
final class Options {

	/**
	 * The option holding every setting except the key.
	 */
	public const OPTION = 'wprag_settings';

	private const KEY_OPTION = 'wprag_api_key';

	/**
	 * Returns every setting's default value.
	 */
	public static function defaults(): array {
		return array(
			'backend_url'         => '',
			'enabled'             => false,
			'color'               => '#1f6feb',
			'greeting'            => __( 'Hi! Ask me about our site.', 'wp-rag-chatbot' ),
			'position'            => 'right',
			'post_types'          => array( 'page', 'post' ),
			'lead_after'          => 3,
			'lead_skippable'      => true,
			'lead_consent_text'   => __( 'I agree to be contacted about my enquiry.', 'wp-rag-chatbot' ),
			'dont_know_text'      => __( 'Sorry, I could not find that on this site.', 'wp-rag-chatbot' ),
			'privacy_text'        => __( 'AI answers can be wrong.', 'wp-rag-chatbot' ),
			'privacy_url'         => '',
			'rate_visitor_minute' => 10,
			'rate_visitor_day'    => 100,
			'rate_ip_minute'      => 30,
			'rate_ip_day'         => 300,
			'trusted_proxies'     => array(),
			'delete_on_uninstall' => false,
		);
	}

	/**
	 * Returns the saved settings, with defaults for those never saved.
	 */
	public static function all(): array {
		$defaults = self::defaults();
		$saved    = get_option( self::OPTION );

		return is_array( $saved ) ? array_merge( $defaults, array_intersect_key( $saved, $defaults ) ) : $defaults;
	}

	/**
	 * Returns one setting, or null for an unknown name.
	 *
	 * @param string $name A key of defaults().
	 */
	public static function get( string $name ): mixed {
		return self::all()[ $name ] ?? null;
	}

	/**
	 * Saves some settings and keeps the rest.
	 *
	 * @param array $values Settings by name.
	 */
	public static function update( array $values ): void {
		update_option( self::OPTION, self::sanitize( $values ), true );
	}

	/**
	 * Returns a complete, valid set of settings: the given ones checked, the others as they are now.
	 *
	 * @param array $input Settings by name. Unknown names are dropped.
	 */
	public static function sanitize( array $input ): array {
		$defaults = self::defaults();
		$clean    = self::all();

		foreach ( array_intersect_key( $input, $defaults ) as $name => $value ) {
			$clean[ $name ] = self::sanitize_value( $name, $value, $defaults[ $name ] );
		}

		return $clean;
	}

	/**
	 * Returns the API key: the WPRAG_API_KEY constant when set, else the saved one, else ''.
	 */
	public static function api_key(): string {
		return 'constant' === self::key_source() ? (string) WPRAG_API_KEY : (string) get_option( self::KEY_OPTION, '' );
	}

	/**
	 * Tells where the key comes from: constant, option or none.
	 */
	public static function key_source(): string {
		if ( defined( 'WPRAG_API_KEY' ) && '' !== (string) WPRAG_API_KEY ) {
			return 'constant';
		}

		return self::has_saved_key() ? 'option' : 'none';
	}

	/**
	 * Tells whether a key is stored in the database, also while the constant is the one in use.
	 */
	public static function has_saved_key(): bool {
		return '' !== (string) get_option( self::KEY_OPTION, '' );
	}

	/**
	 * Returns the only part of the key that may be shown: its last four characters.
	 */
	public static function key_hint(): string {
		return substr( self::api_key(), -4 );
	}

	/**
	 * Saves the key, without autoload.
	 *
	 * @param string $key The whole key.
	 * @return bool False, with nothing changed, when the key is not well formed.
	 */
	public static function set_api_key( string $key ): bool {
		if ( null === Api_Key::parse( $key ) ) {
			return false;
		}

		update_option( self::KEY_OPTION, $key, false );

		return true;
	}

	/**
	 * Removes the saved key. A key set by the constant stays.
	 */
	public static function delete_api_key(): void {
		delete_option( self::KEY_OPTION );
	}

	/**
	 * Returns the backend's address as browsers use it.
	 */
	public static function backend_url(): string {
		return (string) self::get( 'backend_url' );
	}

	/**
	 * Returns the backend's address as this server uses it.
	 */
	public static function internal_url(): string {
		return defined( 'WPRAG_INTERNAL_BACKEND_URL' ) ? untrailingslashit( (string) WPRAG_INTERNAL_BACKEND_URL ) : self::backend_url();
	}

	/**
	 * Tells whether there is a backend address and a well-formed key.
	 */
	public static function is_configured(): bool {
		return '' !== self::backend_url() && null !== Api_Key::parse( self::api_key() );
	}

	/**
	 * Checks one setting.
	 *
	 * @param string $name     The setting's name.
	 * @param mixed  $value    The value to check.
	 * @param mixed  $fallback The setting's default.
	 */
	private static function sanitize_value( string $name, mixed $value, mixed $fallback ): mixed {
		$string = is_scalar( $value ) ? (string) $value : '';

		switch ( $name ) {
			case 'backend_url':
				return self::sanitize_backend_url( $string );
			case 'color':
				return preg_match( '/\A#[0-9a-fA-F]{6}\z/', $string ) ? $string : $fallback;
			case 'position':
				return in_array( $string, array( 'left', 'right' ), true ) ? $string : $fallback;
			case 'post_types':
				$public = Post_Watcher::public_types();
				return array_values( array_unique( array_intersect( array_filter( is_array( $value ) ? $value : array(), 'is_string' ), $public ) ) );
			case 'lead_after':
				return self::sanitize_number( $value, 0, 50, $fallback );
			case 'rate_visitor_minute':
			case 'rate_visitor_day':
			case 'rate_ip_minute':
			case 'rate_ip_day':
				return self::sanitize_number( $value, 1, 100000, $fallback );
			case 'greeting':
			case 'privacy_text':
				return self::sanitize_text( $string, 300 );
			case 'lead_consent_text':
				$text = self::sanitize_text( $string, 300 );
				return '' === $text ? $fallback : $text;
			case 'dont_know_text':
				$text = self::sanitize_text( $string, 500 );
				return '' === $text ? $fallback : $text;
			case 'privacy_url':
				return esc_url_raw( trim( $string ), array( 'http', 'https' ) );
			case 'trusted_proxies':
				return self::sanitize_proxies( $value );
			default:
				// What is left are the on/off settings.
				return ! empty( $value );
		}//end switch
	}

	/**
	 * Keeps an https address, or an http one for this machine or when WPRAG_ALLOW_HTTP is true.
	 *
	 * @param string $url The address to check.
	 * @return string The address without a trailing slash, or ''.
	 */
	private static function sanitize_backend_url( string $url ): string {
		$url = rtrim( trim( $url ), '/' );

		// Refused outright: parsers disagree about these, or they start a query or fragment.
		if ( preg_match( '/[\s\x00-\x1f\x7f\\\\"\'<>?#]/', $url ) ) {
			return '';
		}

		$parts = wp_parse_url( $url );
		if ( empty( $parts['host'] ) || empty( $parts['scheme'] ) || isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			return '';
		}

		$scheme = strtolower( $parts['scheme'] );
		if ( 'https' === $scheme ) {
			return $url;
		}

		$local = in_array( strtolower( $parts['host'] ), array( 'localhost', '127.0.0.1' ), true );
		$allow = defined( 'WPRAG_ALLOW_HTTP' ) && true === WPRAG_ALLOW_HTTP;

		return 'http' === $scheme && ( $local || $allow ) ? $url : '';
	}

	/**
	 * Holds a number within its range.
	 *
	 * @param mixed $value    The value to check.
	 * @param int   $min      The smallest allowed.
	 * @param int   $max      The largest allowed.
	 * @param int   $fallback Used when the value is not a number.
	 */
	private static function sanitize_number( mixed $value, int $min, int $max, int $fallback ): int {
		return is_numeric( $value ) ? (int) max( $min, min( $max, $value ) ) : $fallback;
	}

	/**
	 * Strips markup and cuts to a length in characters.
	 *
	 * @param string $text   The text to clean.
	 * @param int    $length The most characters to keep.
	 */
	private static function sanitize_text( string $text, int $length ): string {
		return trim( mb_substr( sanitize_text_field( $text ), 0, $length ) );
	}

	/**
	 * Keeps the valid IP addresses and CIDR ranges.
	 *
	 * @param mixed $value A list, or text with one entry per line.
	 * @return string[]
	 */
	private static function sanitize_proxies( mixed $value ): array {
		$lines = is_string( $value ) ? explode( "\n", $value ) : (array) $value;
		$valid = array();

		foreach ( array_filter( $lines, 'is_string' ) as $line ) {
			$line  = trim( $line );
			$parts = explode( '/', $line );
			$ip    = filter_var( $parts[0], FILTER_VALIDATE_IP );

			if ( false === $ip || count( $parts ) > 2 ) {
				continue;
			}

			$bits = str_contains( $ip, ':' ) ? 128 : 32;
			if ( isset( $parts[1] ) && ( ! preg_match( '/\A\d{1,3}\z/', $parts[1] ) || (int) $parts[1] > $bits ) ) {
				continue;
			}

			$valid[] = $line;
		}

		return array_values( array_unique( $valid ) );
	}
}
