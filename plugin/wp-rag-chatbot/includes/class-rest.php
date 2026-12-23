<?php
/**
 * The visitor endpoints.
 *
 * @package WPRAG
 */

namespace WPRAG;

use WP_Error;
use WP_HTTP_Response;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * The only routes an anonymous visitor's browser calls: one opens a session, one hands out a chat pass,
 * one takes a lead.
 * Every pass pays for one message at the site owner's cost, so the rate limits here are what stops abuse.
 *
 * No route uses X-WP-Nonce: without it WordPress treats a REST request as logged out.
 */
final class Rest {

	private const REST_NAMESPACE = 'wprag/v1';

	private const PURGE_EVENT = 'wprag_daily';

	/**
	 * The most /session calls, and the most /pass calls without a valid session, from one address in a minute.
	 */
	private const OPEN_LIMIT = 60;

	/**
	 * The most leads from one visitor, and from one address, in an hour.
	 */
	private const LEAD_VISITOR_LIMIT = 5;
	private const LEAD_IP_LIMIT      = 20;

	/**
	 * Hooks the routes, their response headers and the daily cleaning.
	 */
	public static function register(): void {
		add_action( 'rest_api_init', array( self::class, 'register_routes' ) );
		add_filter( 'rest_pre_dispatch', array( self::class, 'refuse_wrappers' ), 10, 3 );
		add_filter( 'rest_post_dispatch', array( self::class, 'add_headers' ), 10, 3 );
		// Before 10, where core appends Vary: Origin to the header sent here.
		add_filter( 'rest_pre_serve_request', array( self::class, 'send_headers' ), 5, 4 );
		add_action( 'init', array( self::class, 'schedule_purge' ) );
		add_action( self::PURGE_EVENT, array( Rate_Limiter::class, 'purge' ) );
	}

	/**
	 * Schedules the daily cleaning unless it already is.
	 */
	public static function schedule_purge(): void {
		if ( ! wp_next_scheduled( self::PURGE_EVENT ) ) {
			wp_schedule_event( time(), 'daily', self::PURGE_EVENT );
		}
	}

	/**
	 * Adds the three public routes.
	 */
	public static function register_routes(): void {
		register_rest_route(
			self::REST_NAMESPACE,
			'/session',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( self::class, 'session' ),
				'permission_callback' => '__return_true',
			)
		);
		register_rest_route(
			self::REST_NAMESPACE,
			'/pass',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( self::class, 'pass' ),
				'permission_callback' => '__return_true',
			)
		);
		register_rest_route(
			self::REST_NAMESPACE,
			'/lead',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( self::class, 'lead' ),
				'permission_callback' => '__return_true',
			)
		);
	}

	/**
	 * Refuses _envelope and _jsonp on this namespace, before any callback runs. Both rewrite the response,
	 * and neither is of use to the widget.
	 *
	 * @param mixed           $result  Null, unless something else has already answered.
	 * @param WP_REST_Server  $server  The server.
	 * @param WP_REST_Request $request The request.
	 */
	public static function refuse_wrappers( mixed $result, WP_REST_Server $server, WP_REST_Request $request ): mixed {
		$query = $request->get_query_params();
		if ( ! self::is_ours( $request ) || ( ! isset( $query['_envelope'] ) && ! isset( $query['_jsonp'] ) ) ) {
			return $result;
		}

		return self::bad_request();
	}

	/**
	 * Keeps every response of this namespace, errors included, out of caches.
	 *
	 * A page cache must never give one visitor's /session answer to another. For caches that ignore these
	 * headers, the widget also adds a cache-busting query argument.
	 *
	 * @param WP_REST_Response $response The response about to be sent.
	 * @param WP_REST_Server   $server   The server.
	 * @param WP_REST_Request  $request  The request.
	 */
	public static function add_headers( WP_REST_Response $response, WP_REST_Server $server, WP_REST_Request $request ): WP_REST_Response {
		if ( ! self::is_ours( $request ) ) {
			return $response;
		}

		foreach ( self::cache_headers() as $name => $value ) {
			$response->header( $name, $value );
		}

		$data = $response->get_data();
		if ( 429 === $response->get_status() && isset( $data['data']['retry_after'] ) ) {
			$response->header( 'Retry-After', (string) $data['data']['retry_after'] );
		}

		return $response;
	}

	/**
	 * Sends the same headers as the response is served. An envelope is a new response: it carries the
	 * headers of the one inside in its body, where no cache looks.
	 *
	 * @param bool             $served   Whether the request has been served.
	 * @param WP_HTTP_Response $response The response being served.
	 * @param WP_REST_Request  $request  The request.
	 * @param WP_REST_Server   $server   The server.
	 */
	public static function send_headers( bool $served, WP_HTTP_Response $response, WP_REST_Request $request, WP_REST_Server $server ): bool {
		if ( self::is_ours( $request ) ) {
			foreach ( self::cache_headers() as $name => $value ) {
				$server->send_header( $name, $value );
			}
		}

		return $served;
	}

	/**
	 * GET /session: gives the visitor the cookie, and a nonce that is good with that cookie only.
	 */
	public static function session(): array|WP_Error {
		if ( ! self::is_available() ) {
			return self::disabled();
		}

		if ( ! Rate_Limiter::hit( 'session_ip:' . Visitor::ip_hash(), self::OPEN_LIMIT, MINUTE_IN_SECONDS ) ) {
			return self::rate_limited( MINUTE_IN_SECONDS );
		}

		return array( 'nonce' => wp_create_nonce( self::nonce_action( Visitor::ensure() ) ) );
	}

	/**
	 * POST /pass: signs a pass for one message.
	 *
	 * @param WP_REST_Request $request The request.
	 */
	public static function pass( WP_REST_Request $request ): array|WP_Error {
		$key = Api_Key::parse( Options::api_key() );
		if ( null === $key || ! self::is_available() ) {
			return self::disabled();
		}

		$vid = self::visitor( $request );
		if ( is_wp_error( $vid ) ) {
			return $vid;
		}

		$cid = self::conversation_id( (string) $request->get_body() );
		if ( null === $cid ) {
			return self::bad_request();
		}

		$ip_hash = Visitor::ip_hash();
		$limits  = array(
			array( 'visitor_minute:' . $vid, 'rate_visitor_minute', MINUTE_IN_SECONDS ),
			array( 'visitor_day:' . $vid, 'rate_visitor_day', DAY_IN_SECONDS ),
			array( 'ip_minute:' . $ip_hash, 'rate_ip_minute', MINUTE_IN_SECONDS ),
			array( 'ip_day:' . $ip_hash, 'rate_ip_day', DAY_IN_SECONDS ),
		);
		foreach ( $limits as list( $bucket, $option, $window ) ) {
			if ( ! Rate_Limiter::hit( $bucket, (int) Options::get( $option ), $window ) ) {
				return self::rate_limited( $window );
			}
		}

		return array(
			'pass'     => Passes::issue( $key['kid'], Passes::pass_key( $key['secret'] ), $vid, $cid ),
			'cid'      => $cid,
			'chat_url' => Options::backend_url() . '/v1/chat',
		);
	}

	/**
	 * POST /lead: stores the name and email address a visitor leaves. Nothing of it goes to the backend.
	 *
	 * @param WP_REST_Request $request The request.
	 */
	public static function lead( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		if ( ! self::is_available() ) {
			return self::disabled();
		}

		$vid = self::visitor( $request );
		if ( is_wp_error( $vid ) ) {
			return $vid;
		}

		$json = json_decode( (string) $request->get_body() );
		if ( ! is_object( $json ) ) {
			return self::bad_request();
		}

		// Checked before counting, so that a mistyped address does not use up the hour.
		$lead = Leads::validate( array( 'visitor_id' => $vid ) + (array) $json );
		if ( is_wp_error( $lead ) ) {
			return $lead;
		}

		if ( ! Rate_Limiter::hit( 'lead_visitor:' . $vid, self::LEAD_VISITOR_LIMIT, HOUR_IN_SECONDS )
			|| ! Rate_Limiter::hit( 'lead_ip:' . Visitor::ip_hash(), self::LEAD_IP_LIMIT, HOUR_IN_SECONDS ) ) {
			return self::rate_limited( HOUR_IN_SECONDS );
		}

		$id = Leads::create( $lead );
		if ( is_wp_error( $id ) ) {
			return new WP_Error( 'wprag_storage_failed', __( 'Your details could not be saved. Please try again.', 'wp-rag-chatbot' ), array( 'status' => 500 ) );
		}

		return new WP_REST_Response( array( 'ok' => true ), 201 );
	}

	/**
	 * Returns the visitor's id when the request has the cookie and the nonce that goes with it.
	 *
	 * @param WP_REST_Request $request The request.
	 */
	private static function visitor( WP_REST_Request $request ): string|WP_Error {
		$vid = Visitor::id();
		if ( null === $vid ) {
			return self::refuse( 'wprag_no_session', __( 'Your chat session has ended. Please open the chat again.', 'wp-rag-chatbot' ) );
		}

		if ( ! wp_verify_nonce( (string) $request->get_header( 'X-WPRAG-Nonce' ), self::nonce_action( $vid ) ) ) {
			return self::refuse( 'wprag_bad_nonce', __( 'Your chat session has expired. Please open the chat again.', 'wp-rag-chatbot' ) );
		}

		return $vid;
	}

	/**
	 * Tells whether a request is for this namespace. Routes are matched without regard to case.
	 *
	 * @param WP_REST_Request $request The request.
	 */
	private static function is_ours( WP_REST_Request $request ): bool {
		return 0 === stripos( $request->get_route() . '/', '/' . self::REST_NAMESPACE . '/' );
	}

	/**
	 * The headers that keep a response out of caches.
	 *
	 * @return array<string, string>
	 */
	private static function cache_headers(): array {
		return array(
			'Cache-Control' => 'no-store, private',
			'Expires'       => 'Wed, 11 Jan 1984 05:00:00 GMT',
			'Vary'          => 'Cookie',
		);
	}

	/**
	 * The error for a request that is not as the widget makes it.
	 */
	private static function bad_request(): WP_Error {
		return new WP_Error( 'wprag_bad_request', __( 'The request is not valid.', 'wp-rag-chatbot' ), array( 'status' => 400 ) );
	}

	/**
	 * Tells whether the widget is on and has what it needs.
	 */
	private static function is_available(): bool {
		return Options::get( 'enabled' ) && Options::is_configured();
	}

	/**
	 * Names the nonce after the visitor, so that it fails with another visitor's cookie, logged in or not.
	 *
	 * @param string $vid The visitor's id.
	 */
	private static function nonce_action( string $vid ): string {
		return 'wprag_chat|' . $vid;
	}

	/**
	 * Returns the conversation named in a JSON body, a new one when none is, or null when the body is wrong.
	 *
	 * @param string $body The request's body.
	 */
	private static function conversation_id( string $body ): ?string {
		if ( '' === $body ) {
			return Passes::uuid4();
		}

		$json = json_decode( $body );
		if ( ! is_object( $json ) ) {
			return null;
		}
		if ( ! property_exists( $json, 'cid' ) ) {
			return Passes::uuid4();
		}

		return is_string( $json->cid ) && Passes::is_uuid( $json->cid ) ? $json->cid : null;
	}

	/**
	 * Refuses a request without a valid session. These are counted by address, apart from the passes,
	 * so that the route cannot be hammered for free.
	 *
	 * @param string $code    The error's code.
	 * @param string $message The error's message.
	 */
	private static function refuse( string $code, string $message ): WP_Error {
		if ( ! Rate_Limiter::hit( 'refused_ip:' . Visitor::ip_hash(), self::OPEN_LIMIT, MINUTE_IN_SECONDS ) ) {
			return self::rate_limited( MINUTE_IN_SECONDS );
		}

		return new WP_Error( $code, $message, array( 'status' => 403 ) );
	}

	/**
	 * The error for a widget that is off or not set up.
	 */
	private static function disabled(): WP_Error {
		return new WP_Error( 'wprag_disabled', __( 'The chat is not available.', 'wp-rag-chatbot' ), array( 'status' => 503 ) );
	}

	/**
	 * The error for too many requests.
	 *
	 * @param int $window The length of the window that is full.
	 */
	private static function rate_limited( int $window ): WP_Error {
		return new WP_Error(
			'wprag_rate_limited',
			__( 'Too many messages. Please wait and try again.', 'wp-rag-chatbot' ),
			array(
				'status'      => 429,
				'retry_after' => Rate_Limiter::retry_after( $window ),
			)
		);
	}
}
