<?php
/**
 * The chat widget on public pages.
 *
 * @package WPRAG
 */

namespace WPRAG;

defined( 'ABSPATH' ) || exit;

/**
 * Loads the widget's scripts with their configuration.
 *
 * Pages may be cached for everyone, so nothing here depends on the visitor. The nonce, the cookie and the
 * chat address come from the REST endpoints once the visitor opens the chat.
 */
final class Widget {

	private const HANDLE = 'wprag-widget';

	/**
	 * Hooks the scripts to public pages.
	 */
	public static function register(): void {
		add_action( 'wp_enqueue_scripts', array( self::class, 'enqueue' ) );
	}

	/**
	 * Loads the widget where it belongs.
	 */
	public static function enqueue(): void {
		if ( ! self::is_shown() ) {
			return;
		}

		$args = array(
			'in_footer' => true,
			'strategy'  => 'defer',
		);
		wp_enqueue_script( self::HANDLE . '-core', plugins_url( 'assets/widget-core.js', WPRAG_FILE ), array(), WPRAG_VERSION, $args );
		wp_enqueue_script( self::HANDLE, plugins_url( 'assets/widget.js', WPRAG_FILE ), array( self::HANDLE . '-core' ), WPRAG_VERSION, $args );

		// The flags keep any text, a closing script tag included, inside the JSON.
		$json = wp_json_encode( self::config(), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT );
		wp_add_inline_script( self::HANDLE, 'window.wpragConfig = ' . $json . ';', 'before' );
	}

	/**
	 * Tells whether this request is a public page that should have the widget.
	 */
	private static function is_shown(): bool {
		if ( is_admin() || is_login() || is_feed() || is_embed() || wp_is_serving_rest_request() ) {
			return false;
		}

		if ( ! Options::get( 'enabled' ) || ! Options::is_configured() ) {
			return false;
		}

		/**
		 * Filters whether the chat widget is on this page.
		 *
		 * @param bool $show Whether to show it.
		 */
		return (bool) apply_filters( 'wprag_show_widget', true );
	}

	/**
	 * Returns what the script needs to know. All of it is public.
	 */
	private static function config(): array {
		$options = Options::all();
		$name    = self::plain( get_bloginfo( 'name' ) );

		return array(
			'restUrl'       => rest_url( 'wprag/v1/' ),
			'cssUrl'        => add_query_arg( 'ver', WPRAG_VERSION, plugins_url( 'assets/widget.css', WPRAG_FILE ) ),
			'title'         => '' !== $name ? $name : (string) wp_parse_url( home_url(), PHP_URL_HOST ),
			'color'         => $options['color'],
			'greeting'      => self::plain( $options['greeting'] ),
			'position'      => $options['position'],
			'privacyText'   => self::plain( $options['privacy_text'] ),
			'privacyUrl'    => $options['privacy_url'],
			'leadAfter'     => $options['lead_after'],
			'leadSkippable' => $options['lead_skippable'],
			'consentText'   => self::plain( $options['lead_consent_text'] ),
			'locale'        => str_replace( '_', '-', determine_locale() ),
			'isRtl'         => is_rtl(),
			'strings'       => self::strings(),
		);
	}

	/**
	 * Undoes the entities WordPress stores in cleaned text. The script inserts it as text, never as HTML.
	 *
	 * @param string $text The stored text.
	 */
	private static function plain( string $text ): string {
		return wp_specialchars_decode( $text, ENT_QUOTES );
	}

	/**
	 * Returns every text of the interface.
	 */
	private static function strings(): array {
		return array(
			// Errors, by the names WPRAGCore.messageFor() knows.
			'rate_limited'       => __( 'You have sent many messages in a short time.', 'wp-rag-chatbot' ),
			'quota_exceeded'     => __( 'The chat has reached its limit for this month.', 'wp-rag-chatbot' ),
			'too_many_chats'     => __( 'The chat is busy right now. Please try again in a few seconds.', 'wp-rag-chatbot' ),
			'message_too_long'   => __( 'Your message is too long. Please shorten it.', 'wp-rag-chatbot' ),
			'unreachable'        => __( 'The chat could not be reached. Please check your connection and try again.', 'wp-rag-chatbot' ),
			'stream_ended'       => __( 'The answer was interrupted.', 'wp-rag-chatbot' ),
			'model_unavailable'  => __( 'The assistant is not available right now. Please try again in a moment.', 'wp-rag-chatbot' ),
			'generic'            => __( 'Something went wrong. Please try again.', 'wp-rag-chatbot' ),

			'launcher'           => __( 'Open chat', 'wp-rag-chatbot' ),
			/* translators: %s: site name. */
			'heading'            => __( 'Ask %s', 'wp-rag-chatbot' ),
			'close'              => __( 'Close chat', 'wp-rag-chatbot' ),
			'conversation'       => __( 'Conversation', 'wp-rag-chatbot' ),
			'you'                => __( 'You:', 'wp-rag-chatbot' ),
			'assistant'          => __( 'Assistant:', 'wp-rag-chatbot' ),
			'thinking'           => __( 'Looking for an answer…', 'wp-rag-chatbot' ),
			'sources'            => __( 'Sources', 'wp-rag-chatbot' ),
			/* translators: %s: number of a source. */
			'show_source'        => __( 'Go to source %s', 'wp-rag-chatbot' ),
			'new_tab'            => __( '(opens in a new tab)', 'wp-rag-chatbot' ),
			'stopped'            => __( 'Stopped', 'wp-rag-chatbot' ),
			'retry'              => __( 'Retry', 'wp-rag-chatbot' ),
			'input_label'        => __( 'Your question', 'wp-rag-chatbot' ),
			'placeholder'        => __( 'Type your question…', 'wp-rag-chatbot' ),
			'send'               => __( 'Send', 'wp-rag-chatbot' ),
			'stop'               => __( 'Stop the answer', 'wp-rag-chatbot' ),
			/* translators: %s: a length of time, such as "40 seconds". */
			'wait'               => __( 'You can send again in %s.', 'wp-rag-chatbot' ),
			'privacy'            => __( 'Privacy', 'wp-rag-chatbot' ),

			'lead_title'         => __( 'Leave your name and email address', 'wp-rag-chatbot' ),
			'lead_name'          => __( 'Name', 'wp-rag-chatbot' ),
			'lead_email'         => __( 'Email', 'wp-rag-chatbot' ),
			'lead_send'          => __( 'Send details', 'wp-rag-chatbot' ),
			'lead_skip'          => __( 'No thanks', 'wp-rag-chatbot' ),
			'lead_thanks'        => __( 'Thank you. Your details have been sent.', 'wp-rag-chatbot' ),
			'lead_locked'        => __( 'Send your details to continue the chat.', 'wp-rag-chatbot' ),
			'lead_name_error'    => __( 'Enter your name.', 'wp-rag-chatbot' ),
			'lead_email_error'   => __( 'Enter a valid email address.', 'wp-rag-chatbot' ),
			'lead_consent_error' => __( 'Tick the box to agree before sending.', 'wp-rag-chatbot' ),
			'lead_failed'        => __( 'Your details could not be sent. Please try again.', 'wp-rag-chatbot' ),
			'lead_rate_limited'  => __( 'Too many attempts. Please try again later.', 'wp-rag-chatbot' ),
		);
	}
}
