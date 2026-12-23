<?php
/**
 * The backend client.
 *
 * @package WPRAG
 */

namespace WPRAG;

defined( 'ABSPATH' ) || exit;

/**
 * The one place PHP talks to the backend. Every method returns the decoded body, an empty array
 * when there is none, or a WP_Error whose data is array( 'status' => int ), 0 without a response.
 * An error's message is the plugin's own: nothing sent or received is put into it.
 */
final class Client {

	/**
	 * The largest response read, in bytes.
	 */
	private const MAX_RESPONSE = 2 * MB_IN_BYTES;

	/**
	 * How long an ordinary request may take, in seconds.
	 */
	private const TIMEOUT = 15;

	/**
	 * How long the indexing requests may take, in seconds.
	 */
	private const INDEX_TIMEOUT = 60;

	/**
	 * Makes a client.
	 *
	 * @param string $base_url The backend's address as this server uses it.
	 * @param string $api_key  The whole API key.
	 */
	public function __construct( private readonly string $base_url, private readonly string $api_key ) {}

	/**
	 * Makes a client from the saved settings.
	 *
	 * @return Client|\WP_Error
	 */
	public static function from_options(): Client|\WP_Error {
		if ( ! Options::is_configured() ) {
			return self::error( 'wprag_not_configured' );
		}

		return new self( Options::internal_url(), Options::api_key() );
	}

	/**
	 * Tells whether the same request may succeed later.
	 *
	 * @param \WP_Error $error An error returned by this class.
	 */
	public static function is_retryable( \WP_Error $error ): bool {
		$data   = $error->get_error_data();
		$status = (int) ( $data['status'] ?? 0 );

		return in_array( $error->get_error_code(), array( 'wprag_unreachable', 'internal_error', 'too_many_chats' ), true )
			|| 429 === $status
			|| ( $status >= 500 && $status < 600 );
	}

	/**
	 * Tests the connection and the key.
	 */
	public function ping(): array|\WP_Error {
		return $this->request( 'GET', '/v1/ping' );
	}

	/**
	 * Changes the settings the backend keeps.
	 *
	 * @param array $fields dont_know_text, language or both.
	 */
	public function put_settings( array $fields ): array|\WP_Error {
		return $this->request( 'PUT', '/v1/site/settings', $fields );
	}

	/**
	 * Queues pages to index or remove.
	 *
	 * @param array $documents From 1 to 20 documents.
	 */
	public function ingest( array $documents ): array|\WP_Error {
		return $this->request( 'POST', '/v1/ingest', array( 'documents' => array_values( $documents ) ), self::INDEX_TIMEOUT );
	}

	/**
	 * Ends a full index run: documents that are not listed are removed.
	 *
	 * @param array $valid_ids The post ids to keep.
	 */
	public function finish( array $valid_ids ): array|\WP_Error {
		// The backend refuses numbers, and a list with gaps would be encoded as an object.
		$ids = array_map( 'strval', array_values( $valid_ids ) );

		return $this->request( 'POST', '/v1/ingest/finish', array( 'valid_ids' => $ids ), self::INDEX_TIMEOUT );
	}

	/**
	 * Returns how far indexing is.
	 */
	public function status(): array|\WP_Error {
		return $this->request( 'GET', '/v1/index/status' );
	}

	/**
	 * Returns a conversation.
	 *
	 * @param string $cid The conversation's UUID.
	 */
	public function get_conversation( string $cid ): array|\WP_Error {
		return $this->conversation_request( 'GET', $cid );
	}

	/**
	 * Erases a conversation.
	 *
	 * @param string $cid The conversation's UUID.
	 */
	public function delete_conversation( string $cid ): array|\WP_Error {
		return $this->conversation_request( 'DELETE', $cid );
	}

	/**
	 * Deletes the site's pages, queued jobs and conversations.
	 *
	 * @param int $timeout In seconds.
	 */
	public function delete_site_data( int $timeout = self::TIMEOUT ): array|\WP_Error {
		return $this->request( 'DELETE', '/v1/site-data', null, $timeout );
	}

	/**
	 * Makes a request about one conversation.
	 *
	 * @param string $method The HTTP method.
	 * @param string $cid    The conversation's UUID, checked here because it goes into the path.
	 */
	private function conversation_request( string $method, string $cid ): array|\WP_Error {
		if ( ! Passes::is_uuid( $cid ) ) {
			return self::error( 'wprag_bad_request' );
		}

		return $this->request( $method, '/v1/conversations/' . rawurlencode( $cid ) );
	}

	/**
	 * Sends one request and reads the answer.
	 *
	 * @param string     $method  The HTTP method.
	 * @param string     $path    The path, starting with a slash.
	 * @param array|null $body    Sent as JSON; null for no body.
	 * @param int        $timeout In seconds.
	 */
	private function request( string $method, string $path, ?array $body = null, int $timeout = self::TIMEOUT ): array|\WP_Error {
		if ( null !== $body ) {
			// Not wp_json_encode: it replaces bytes that are not UTF-8 and succeeds, and a damaged page
			// must be reported, not indexed.
			// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- See above.
			$body = json_encode( $body );
			if ( false === $body ) {
				return self::error( 'wprag_bad_request' );
			}
		}

		// Not wp_safe_remote_request: the backend may be on localhost or a private address, as in
		// the Docker demo, and the safe variant refuses those. The address is the administrator's.
		$response = wp_remote_request(
			untrailingslashit( $this->base_url ) . $path,
			array(
				'method'              => $method,
				'timeout'             => $timeout,
				// Following a redirect could hand the key to another address.
				'redirection'         => 0,
				'user-agent'          => 'wp-rag-chatbot/' . WPRAG_VERSION,
				'headers'             => array(
					'Authorization' => 'Bearer ' . $this->api_key,
					'Content-Type'  => 'application/json',
				),
				'body'                => $body,
				// One byte more than allowed, to tell a longer body from one that just fits.
				'limit_response_size' => self::MAX_RESPONSE + 1,
			)
		);

		if ( is_wp_error( $response ) ) {
			return self::error( 'wprag_unreachable' );
		}

		return self::read( (int) wp_remote_retrieve_response_code( $response ), wp_remote_retrieve_body( $response ) );
	}

	/**
	 * Turns a response into the result.
	 *
	 * @param int    $status The HTTP status.
	 * @param string $raw    The body.
	 */
	private static function read( int $status, string $raw ): array|\WP_Error {
		if ( strlen( $raw ) > self::MAX_RESPONSE ) {
			return self::error( 'wprag_bad_response', $status );
		}

		if ( 204 === $status ) {
			return array();
		}

		$data = json_decode( $raw, true );

		if ( $status >= 200 && $status < 300 ) {
			// Only an object will do: a list decodes to an array too.
			return is_array( $data ) && str_starts_with( ltrim( $raw ), '{' ) ? $data : self::error( 'wprag_bad_response', $status );
		}

		$code = $data['error']['code'] ?? null;

		// The length limit also keeps out an echoed API key, or the 64 characters of its secret.
		if ( $status >= 400 && is_string( $code ) && preg_match( '/\A[a-z0-9_]{1,40}\z/', $code ) ) {
			return self::error( $code, $status );
		}

		return self::error( $status >= 500 ? 'wprag_unreachable' : 'wprag_bad_response', $status );
	}

	/**
	 * Makes an error with the plugin's own message for its code.
	 *
	 * @param string $code   The backend's code or one of the plugin's.
	 * @param int    $status The HTTP status, or 0.
	 */
	private static function error( string $code, int $status = 0 ): \WP_Error {
		$message = match ( $code ) {
			'wprag_not_configured' => __( 'The chat backend is not set up. Enter its address and API key.', 'wp-rag-chatbot' ),
			'wprag_unreachable'    => __( 'The chat backend could not be reached.', 'wp-rag-chatbot' ),
			'wprag_bad_response'   => __( 'The chat backend sent an answer that could not be read. Check its address.', 'wp-rag-chatbot' ),
			'wprag_bad_request'    => __( 'The request could not be made from the data given.', 'wp-rag-chatbot' ),
			'invalid_key'          => __( 'The chat backend did not accept the API key.', 'wp-rag-chatbot' ),
			'too_large'            => __( 'The data is too large for the chat backend.', 'wp-rag-chatbot' ),
			'invalid_request'      => __( 'The chat backend did not accept the request.', 'wp-rag-chatbot' ),
			'not_found'            => __( 'The chat backend has no such record.', 'wp-rag-chatbot' ),
			'quota_exceeded'       => __( 'This site has used its chat messages for this month.', 'wp-rag-chatbot' ),
			'too_many_chats'       => __( 'Too many chats are running. Try again shortly.', 'wp-rag-chatbot' ),
			'internal_error'       => __( 'The chat backend had an internal error.', 'wp-rag-chatbot' ),
			default                => __( 'The chat backend refused the request.', 'wp-rag-chatbot' ),
		};

		return new \WP_Error( $code, $message, array( 'status' => $status ) );
	}
}
