<?php
/**
 * Updates for the privately distributed build.
 *
 * WordPress.org forbids custom updaters: leave this file out of a build for it.
 *
 * @package WPRAG
 */

namespace WPRAG;

defined( 'ABSPATH' ) || exit;

/**
 * Offers the version named by the manifest at WPRAG_UPDATE_URL. Anything wrong with it means no update.
 */
final class Updater {

	/**
	 * The site transient holding the last answer. The Uninstaller deletes it by the same name.
	 */
	private const TRANSIENT = 'wprag_update_manifest';

	private const SLUG = 'wp-rag-chatbot';

	/**
	 * The most bytes a manifest may have.
	 */
	private const MAX_BYTES = 102400;

	private const VERSION = '/\A\d{1,9}(\.\d{1,9}){0,3}(-[0-9a-z]+(\.[0-9a-z]+)*)?\z/i';

	/**
	 * The manifest's address.
	 *
	 * @var string
	 */
	private static string $url = '';

	/**
	 * Adds the hooks when there is an https:// address to ask.
	 *
	 * @param string|null $url The manifest's address; the WPRAG_UPDATE_URL constant when null.
	 */
	public static function register( ?string $url = null ): void {
		$url ??= defined( 'WPRAG_UPDATE_URL' ) ? (string) WPRAG_UPDATE_URL : '';
		if ( '' === self::https_host( $url ) ) {
			return;
		}
		self::$url = $url;

		add_filter( 'pre_set_site_transient_update_plugins', array( self::class, 'offer' ) );
		add_filter( 'plugins_api', array( self::class, 'details' ), 10, 3 );
		add_action( 'upgrader_process_complete', array( self::class, 'forget' ), 10, 2 );
	}

	/**
	 * Adds a newer version to the updates WordPress is about to store.
	 *
	 * @param mixed $updates The update_plugins site transient.
	 */
	public static function offer( $updates ) {
		if ( ! is_object( $updates ) ) {
			return $updates;
		}

		$file = plugin_basename( WPRAG_FILE );
		// This build comes from the manifest only, never from a plugin of the same name elsewhere.
		unset( $updates->response[ $file ] );

		$manifest = self::manifest();
		if ( null !== $manifest && version_compare( $manifest['version'], WPRAG_VERSION, '>' ) ) {
			$updates->response[ $file ] = (object) array(
				'id'           => self::$url,
				'slug'         => self::SLUG,
				'plugin'       => $file,
				'new_version'  => $manifest['version'],
				'package'      => $manifest['download_url'],
				'requires'     => $manifest['requires'],
				'requires_php' => $manifest['requires_php'],
				'tested'       => $manifest['tested'],
			);
		}

		return $updates;
	}

	/**
	 * Fills the plugin's details window.
	 *
	 * @param mixed  $result What earlier filters answered.
	 * @param string $action What is asked for.
	 * @param object $args   The request.
	 */
	public static function details( $result, $action, $args ) {
		if ( 'plugin_information' !== $action || self::SLUG !== ( $args->slug ?? '' ) ) {
			return $result;
		}

		$manifest = self::manifest();
		if ( null === $manifest ) {
			return $result;
		}

		return (object) array(
			'name'          => 'WP RAG Chatbot',
			'slug'          => self::SLUG,
			'version'       => $manifest['version'],
			'download_link' => $manifest['download_url'],
			'requires'      => $manifest['requires'],
			'requires_php'  => $manifest['requires_php'],
			'tested'        => $manifest['tested'],
			'sections'      => array( 'changelog' => wp_kses_post( $manifest['changelog'] ) ),
		);
	}

	/**
	 * Drops the cached manifest after a plugin was installed or updated.
	 *
	 * @param object $upgrader   The upgrader.
	 * @param array  $hook_extra What it worked on.
	 */
	public static function forget( $upgrader, $hook_extra ): void {
		if ( 'plugin' === ( $hook_extra['type'] ?? '' ) ) {
			delete_site_transient( self::TRANSIENT );
		}
	}

	/**
	 * Returns the manifest, asking at most every 12 hours, or every hour while it cannot be had.
	 */
	private static function manifest(): ?array {
		$cached = get_site_transient( self::TRANSIENT );
		if ( is_array( $cached ) && ( $cached['url'] ?? '' ) === self::$url ) {
			return $cached['manifest'];
		}

		$manifest = self::fetch();
		set_site_transient(
			self::TRANSIENT,
			array(
				'url'      => self::$url,
				'manifest' => $manifest,
			),
			null === $manifest ? HOUR_IN_SECONDS : 12 * HOUR_IN_SECONDS
		);

		return $manifest;
	}

	/**
	 * Asks for the manifest and checks it.
	 */
	private static function fetch(): ?array {
		$response = wp_safe_remote_get(
			self::$url,
			array(
				'timeout'             => 10,
				'redirection'         => 0,
				// One more than allowed, so a longer answer shows.
				'limit_response_size' => self::MAX_BYTES + 1,
			)
		);
		if ( is_wp_error( $response ) || 200 !== wp_remote_retrieve_response_code( $response ) ) {
			return null;
		}

		$body = wp_remote_retrieve_body( $response );
		$data = strlen( $body ) > self::MAX_BYTES ? null : json_decode( $body, true, 8 );
		if ( ! is_array( $data ) ) {
			return null;
		}

		$manifest = array();
		foreach ( array( 'version', 'requires', 'requires_php', 'tested' ) as $field ) {
			$value = $data[ $field ] ?? '';
			// Only the version itself must be there.
			$absent = '' === $value && 'version' !== $field;
			if ( ! $absent && ( ! is_string( $value ) || ! preg_match( self::VERSION, $value ) ) ) {
				return null;
			}
			$manifest[ $field ] = $value;
		}

		$package = $data['download_url'] ?? '';
		if ( ! is_string( $package ) || self::https_host( $package ) !== self::https_host( self::$url ) ) {
			return null;
		}

		$manifest['download_url'] = $package;
		$manifest['changelog']    = is_string( $data['changelog'] ?? null ) ? $data['changelog'] : '';

		return $manifest;
	}

	/**
	 * Returns the host of a plain https:// address, or '' for any other.
	 *
	 * @param string $url The address to check.
	 */
	private static function https_host( string $url ): string {
		// Refused outright: parsers disagree about these, and '#' starts a fragment.
		if ( preg_match( '/[\s\x00-\x1f\x7f\\\\"\'<>#]/', $url ) ) {
			return '';
		}

		$parts = wp_parse_url( $url );
		if ( 'https' !== strtolower( $parts['scheme'] ?? '' ) || isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			return '';
		}

		return strtolower( $parts['host'] ?? '' );
	}
}
