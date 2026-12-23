<?php
/**
 * The settings page.
 *
 * @package WPRAG
 */

namespace WPRAG;

defined( 'ABSPATH' ) || exit;

/**
 * The "RAG Chatbot" menu page, its save handler and the connection test.
 */
final class Admin {

	/**
	 * The page's menu slug.
	 */
	private const PAGE = 'wprag';

	/**
	 * What WordPress calls the page when it enqueues assets.
	 */
	private const HOOK_SUFFIX = 'toplevel_page_wprag';

	private const CAPABILITY = 'manage_options';

	private const HANDLE = 'wprag-settings';

	private const SAVE_ACTION = 'wprag_save_settings';

	private const AJAX_NONCE = 'wprag_admin';

	/**
	 * The error codes that may be put into an address or an answer. Any other, which only the backend
	 * can have made up, becomes GENERIC_CODE.
	 */
	private const CODES = array(
		'invalid_key',
		'invalid_request',
		'too_large',
		'not_found',
		'quota_exceeded',
		'too_many_chats',
		'internal_error',
		'missing_fields',
		'url_not_allowed',
		'rejected',
		'locked',
		'render_failed',
		'render_interrupted',
		'incomplete_list',
		'wprag_queue_failed',
		'wprag_database_error',
		'wprag_unreachable',
		'wprag_bad_response',
		'wprag_bad_request',
		'wprag_not_configured',
	);

	private const GENERIC_CODE = 'wprag_error';

	/**
	 * The query arguments that carry what a save reports.
	 */
	private const NOTICE_ARGS = array( 'wprag_saved', 'wprag_bad_key', 'wprag_bad_url', 'wprag_push_error' );

	/**
	 * The most characters of a title or a reason from the backend that are passed on.
	 */
	private const MAX_TEXT = 200;

	/**
	 * The most failed rows of the queue that are listed.
	 */
	private const LISTED = 50;

	/**
	 * Registers the hooks. Nothing is translated here: it is too early.
	 */
	public static function register(): void {
		add_action( 'admin_menu', array( self::class, 'register_menu' ) );
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue' ) );
		add_action( 'admin_post_' . self::SAVE_ACTION, array( self::class, 'handle_save' ) );
		add_action( 'wp_ajax_wprag_test_connection', array( self::class, 'test_connection' ) );
		foreach ( array( 'start', 'tick', 'status', 'retry', 'dismiss' ) as $name ) {
			add_action( 'wp_ajax_wprag_index_' . $name, array( self::class, 'ajax_index_' . $name ) );
		}
		add_filter( 'removable_query_args', array( self::class, 'removable_query_args' ) );
	}

	/**
	 * Takes the notices out of the address bar, so that reloading does not repeat them.
	 *
	 * @param string[] $args The names WordPress removes.
	 */
	public static function removable_query_args( array $args ): array {
		return array_merge( $args, self::NOTICE_ARGS );
	}

	/**
	 * Adds the menu entry.
	 */
	public static function register_menu(): void {
		$title = __( 'RAG Chatbot', 'wp-rag-chatbot' );

		add_menu_page( $title, $title, self::CAPABILITY, self::PAGE, array( self::class, 'render_settings' ), 'dashicons-format-chat' );
	}

	/**
	 * Loads the page's script and style, on this page only.
	 *
	 * @param string $hook_suffix The admin page being shown.
	 */
	public static function enqueue( string $hook_suffix ): void {
		if ( self::HOOK_SUFFIX !== $hook_suffix ) {
			return;
		}

		wp_enqueue_style( self::HANDLE, plugins_url( 'admin/settings.css', WPRAG_FILE ), array(), WPRAG_VERSION );
		wp_enqueue_script( 'wprag-index-loop', plugins_url( 'admin/index-loop.js', WPRAG_FILE ), array(), WPRAG_VERSION, true );
		wp_enqueue_script( self::HANDLE, plugins_url( 'admin/settings.js', WPRAG_FILE ), array( 'wprag-index-loop' ), WPRAG_VERSION, true );
		wp_localize_script(
			self::HANDLE,
			'wpragAdmin',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( self::AJAX_NONCE ),
				'i18n'    => array(
					'testing'   => __( 'Testing the connection...', 'wp-rag-chatbot' ),
					/* translators: %s: the site's name as the chat service knows it. */
					'connected' => __( 'Connected. The chat service knows this site as %s.', 'wp-rag-chatbot' ),
					'failed'    => __( 'The test could not be run. Reload the page and try again.', 'wp-rag-chatbot' ),
				) + self::index_texts(),
			)
		);
	}

	/**
	 * Returns the plugin's text for an error code, its own or the backend's.
	 *
	 * @param string $code The error code.
	 */
	public static function message_for( string $code ): string {
		return match ( $code ) {
			'invalid_key'          => __( 'The API key was not accepted. Check that you copied the whole key.', 'wp-rag-chatbot' ),
			'wprag_unreachable'    => __( 'The chat service could not be reached. Check the address and that the service is running.', 'wp-rag-chatbot' ),
			'wprag_bad_response'   => __( 'The address answered, but not like the chat service. Check the backend address.', 'wp-rag-chatbot' ),
			'wprag_not_configured' => __( 'Enter the backend address and an API key, then save.', 'wp-rag-chatbot' ),
			'too_large'            => __( 'The data sent was too large for the chat service.', 'wp-rag-chatbot' ),
			'invalid_request'      => __( 'The chat service did not accept the data sent.', 'wp-rag-chatbot' ),
			'wprag_bad_request'    => __( 'The page could not be turned into data that can be sent. Check it for damaged characters.', 'wp-rag-chatbot' ),
			'not_found'            => __( 'The chat service has no such record.', 'wp-rag-chatbot' ),
			'quota_exceeded'       => __( 'This site has used up what its plan allows this month.', 'wp-rag-chatbot' ),
			'too_many_chats'       => __( 'The chat service is busy. Try again shortly.', 'wp-rag-chatbot' ),
			'internal_error'       => __( 'The chat service had an internal error. Try again later.', 'wp-rag-chatbot' ),
			'locked'               => __( 'Another indexing run is at work. Waiting for it.', 'wp-rag-chatbot' ),
			'render_failed'        => __( 'The page could not be rendered. A block, shortcode or plugin on it failed.', 'wp-rag-chatbot' ),
			'render_interrupted'   => __( 'Rendering stopped the indexing run on this page. A block, shortcode or plugin on it may be at fault.', 'wp-rag-chatbot' ),
			'incomplete_list'      => __( 'The site\'s page list could not be confirmed, so nothing was removed from the chat service. Run the index again.', 'wp-rag-chatbot' ),
			'wprag_queue_failed'   => __( 'The pages could not be queued. Please try again.', 'wp-rag-chatbot' ),
			'wprag_database_error' => __( 'The site\'s database did not answer. This will be tried again.', 'wp-rag-chatbot' ),
			'missing_fields'       => __( 'The page lacks something the chat service needs, such as a title or content.', 'wp-rag-chatbot' ),
			'url_not_allowed'      => __( 'The page\'s address is not one the chat service accepts for this site.', 'wp-rag-chatbot' ),
			'rejected'             => __( 'The chat service refused the page.', 'wp-rag-chatbot' ),
			'stuck_deletes'        => __( 'Some removed pages could not yet be removed from the chat service. This will be retried.', 'wp-rag-chatbot' ),
			default                => __( 'The chat service reported a problem. Try again later.', 'wp-rag-chatbot' ),
		};//end match
	}

	/**
	 * Handles the form post.
	 */
	public static function handle_save(): void {
		wp_safe_redirect( self::save() );
		exit;
	}

	/**
	 * Saves the posted form and tells the backend. Dies when the request is not allowed.
	 *
	 * @return string Where to send the browser, with what to report in its query.
	 */
	public static function save(): string {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You are not allowed to change these settings.', 'wp-rag-chatbot' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::SAVE_ACTION );

		// Options::update() checks every value.
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$posted = isset( $_POST['wprag'] ) && is_array( $_POST['wprag'] ) ? wp_unslash( $_POST['wprag'] ) : array();
		$report = array(
			'page'        => self::PAGE,
			'wprag_saved' => '1',
		);

		// A browser leaves out unticked boxes and empty selections, and a setting left out is kept.
		foreach ( array( 'enabled', 'lead_skippable', 'delete_on_uninstall' ) as $name ) {
			$posted[ $name ] = ! empty( $posted[ $name ] );
		}
		$posted['post_types'] = (array) ( $posted['post_types'] ?? array() );

		// A refused address would be saved as none, so keep the one that works.
		$url = $posted['backend_url'] ?? '';
		if ( is_string( $url ) && '' !== trim( $url ) && '' === Options::sanitize( array( 'backend_url' => $url ) )['backend_url'] ) {
			unset( $posted['backend_url'] );
			$report['wprag_bad_url'] = '1';
		}

		Options::update( $posted );

		if ( ! self::save_key() ) {
			$report['wprag_bad_key'] = '1';
		}

		$error = self::push_settings();
		if ( null !== $error ) {
			$report['wprag_push_error'] = $error;
		}

		return add_query_arg( $report, admin_url( 'admin.php' ) );
	}

	/**
	 * Answers the "Test connection" button. It tests the saved settings.
	 */
	public static function test_connection(): void {
		check_ajax_referer( self::AJAX_NONCE );
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_send_json(
				array(
					'ok'      => false,
					'code'    => 'forbidden',
					'message' => __( 'You are not allowed to test the connection.', 'wp-rag-chatbot' ),
				),
				403
			);
		}

		$client = Client::from_options();
		$result = is_wp_error( $client ) ? $client : $client->ping();

		if ( ! is_wp_error( $result ) && is_string( $result['site'] ?? null ) ) {
			wp_send_json(
				array(
					'ok'   => true,
					'site' => $result['site'],
				)
			);
		}

		$code = self::known_code( is_wp_error( $result ) ? (string) $result->get_error_code() : 'wprag_bad_response' );

		wp_send_json(
			array(
				'ok'      => false,
				'code'    => $code,
				'message' => self::message_for( $code ),
			)
		);
	}

	/**
	 * Queues every page, as the "Index my site" button asks.
	 *
	 * @return array{queued: int}|\WP_Error
	 */
	public static function index_start(): array|\WP_Error {
		if ( ! Options::is_configured() ) {
			return new \WP_Error( 'wprag_not_configured', self::message_for( 'wprag_not_configured' ) );
		}

		$queued = Indexer::start_full_run();
		if ( is_wp_error( $queued ) ) {
			$code = self::known_code( (string) $queued->get_error_code() );

			return new \WP_Error( $code, self::message_for( $code ) );
		}

		return array( 'queued' => $queued );
	}

	/**
	 * Sends one batch.
	 *
	 * @return array Indexer::run_batch()'s result, with the error's text, the queue's counts and whether
	 *               a full run is open.
	 */
	public static function index_tick(): array {
		$result = Indexer::run_batch();
		if ( null !== $result['error'] ) {
			$result['error'] = self::known_code( $result['error'] );
		}

		$result['message']  = null === $result['error'] ? '' : self::message_for( $result['error'] );
		$result['counts']   = Queue::counts();
		$result['run_open'] = self::run_open();

		return $result;
	}

	/**
	 * Gathers what the status panel shows. The backend's titles and reasons are untrusted: the script
	 * inserts them as text only.
	 */
	public static function index_status(): array {
		$backend = self::backend_status();
		$errors  = array();
		$status  = array(
			'configured'      => Options::is_configured(),
			'counts'          => Queue::counts(),
			'run_open'        => self::run_open(),
			'backend_message' => '',
			'last_error'      => null,
		);

		if ( is_wp_error( $backend ) ) {
			$code                      = self::known_code( (string) $backend->get_error_code() );
			$status['backend']         = array( 'error' => $code );
			$status['backend_message'] = self::message_for( $code );
		} else {
			$errors            = $backend['errors'];
			$status['backend'] = array_diff_key( $backend, array( 'errors' => null ) );
		}

		$error = get_option( Indexer::ERROR_OPTION );
		if ( is_string( $error ) && '' !== $error ) {
			$code                 = self::known_code( $error );
			$status['last_error'] = array(
				'code'    => $code,
				'message' => self::message_for( $code ),
			);
		}

		$status['failures']      = self::failures( $errors );
		$status['failures_note'] = $status['counts']['failed'] > self::LISTED
			/* translators: 1: failed pages listed, 2: failed pages in all. */
			? sprintf( __( 'Showing %1$s of %2$s', 'wp-rag-chatbot' ), number_format_i18n( self::LISTED ), number_format_i18n( $status['counts']['failed'] ) )
			: '';

		return $status;
	}

	/**
	 * Queues failed pages again: those the queue gave up on and those the backend could not index.
	 *
	 * @param int|null $post_id One post, or null for all.
	 * @return array{retried: int, counts: array}
	 */
	public static function index_retry( ?int $post_id = null ): array {
		if ( null !== $post_id ) {
			$retried = Queue::retry_failed( $post_id );
			if ( 0 === $retried && Queue::has( $post_id ) ) {
				Post_Watcher::sync( $post_id );
				$retried = 1;
			}
		} else {
			// What only the backend failed comes first: queuing it takes it out of the failed rows, so that
			// nothing is queued or counted twice.
			$retried = 0;
			$backend = self::backend_status();
			$ids     = is_wp_error( $backend ) ? array() : array_column( $backend['errors'], 'post_id' );
			foreach ( array_unique( array_filter( $ids ) ) as $id ) {
				if ( Queue::has( $id ) ) {
					Post_Watcher::sync( $id );
					++$retried;
				}
			}
			$retried += Queue::retry_failed();
		}

		return array(
			'retried' => $retried,
			'counts'  => Queue::counts(),
		);
	}

	/**
	 * Answers "Index my site".
	 */
	public static function ajax_index_start(): void {
		self::check_ajax();

		$result = self::index_start();
		if ( is_wp_error( $result ) ) {
			wp_send_json_error(
				array(
					'code'    => $result->get_error_code(),
					'message' => $result->get_error_message(),
				)
			);
		}

		wp_send_json_success( $result );
	}

	/**
	 * Sends one batch for the settings page.
	 */
	public static function ajax_index_tick(): void {
		self::check_ajax();

		wp_send_json_success( self::index_tick() );
	}

	/**
	 * Answers the status panel.
	 */
	public static function ajax_index_status(): void {
		self::check_ajax();

		wp_send_json_success( self::index_status() );
	}

	/**
	 * Answers the "Retry" and "Retry all" buttons.
	 */
	public static function ajax_index_retry(): void {
		self::check_ajax();

		// check_ajax() has checked the nonce.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$post_id = isset( $_POST['post_id'] ) ? absint( wp_unslash( $_POST['post_id'] ) ) : null;

		// A post_id that is not one must not mean all of them.
		wp_send_json_success(
			0 === $post_id ? array(
				'retried' => 0,
				'counts'  => Queue::counts(),
			) : self::index_retry( $post_id )
		);
	}

	/**
	 * Forgets the last index error.
	 */
	public static function ajax_index_dismiss(): void {
		self::check_ajax();

		delete_option( Indexer::ERROR_OPTION );

		wp_send_json_success();
	}

	/**
	 * Dies unless the request carries the page's nonce and comes from an administrator.
	 */
	private static function check_ajax(): void {
		check_ajax_referer( self::AJAX_NONCE );
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_send_json_error(
				array(
					'code'    => 'forbidden',
					'message' => __( 'You are not allowed to manage the index.', 'wp-rag-chatbot' ),
				),
				403
			);
		}
	}

	/**
	 * Returns the code if it is one of the plugin's or a known one of the backend's.
	 *
	 * @param string $code The code.
	 */
	private static function known_code( string $code ): string {
		return in_array( $code, self::CODES, true ) ? $code : self::GENERIC_CODE;
	}

	/**
	 * The site's locale in the at most 10 characters the backend takes. A variant that does not fit is
	 * left out whole: de_DE_formal becomes de_DE.
	 */
	private static function language(): string {
		$locale = '';
		foreach ( explode( '_', get_locale() ) as $part ) {
			$longer = '' === $locale ? $part : $locale . '_' . $part;
			if ( strlen( $longer ) > 10 ) {
				break;
			}
			$locale = $longer;
		}

		return $locale;
	}

	/**
	 * Whether a full run has not ended yet.
	 */
	private static function run_open(): bool {
		return false !== get_option( Indexer::RUN_OPTION );
	}

	/**
	 * Asks the backend how far indexing is, and keeps only what is shown.
	 *
	 * @return array|\WP_Error The counts indexed, waiting and failed, last_sync as the site shows times, and
	 *                         errors, each with post_id (0 if not a post's), title and error.
	 */
	private static function backend_status(): array|\WP_Error {
		$client = Client::from_options();
		$result = is_wp_error( $client ) ? $client : $client->status();
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		if ( ! isset( $result['indexed'], $result['waiting'], $result['failed'] ) ) {
			return new \WP_Error( 'wprag_bad_response' );
		}

		$time   = is_string( $result['last_sync'] ?? null ) ? strtotime( $result['last_sync'] ) : false;
		$errors = array();
		foreach ( array_slice( array_filter( (array) ( $result['errors'] ?? array() ), 'is_array' ), 0, 50 ) as $error ) {
			$id       = self::clean_text( $error['id'] ?? '' );
			$errors[] = array(
				'post_id' => ctype_digit( $id ) && get_post( (int) $id ) ? (int) $id : 0,
				'title'   => self::clean_text( $error['title'] ?? '' ),
				'error'   => self::clean_text( $error['error'] ?? '' ),
			);
		}

		return array(
			'indexed'   => (int) $result['indexed'],
			'waiting'   => (int) $result['waiting'],
			'failed'    => (int) $result['failed'],
			'last_sync' => false === $time ? '' : (string) wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $time ),
			'errors'    => $errors,
		);
	}

	/**
	 * Cuts a value from the backend to a length, with the key taken out in case it was echoed.
	 *
	 * @param mixed $value The value.
	 */
	private static function clean_text( mixed $value ): string {
		$text = is_scalar( $value ) ? (string) $value : '';
		$key  = Options::api_key();
		if ( '' !== $key ) {
			// The whole key, and the secret in case it was echoed without the rest.
			$parts = Api_Key::parse( $key );
			$text  = str_replace( array_filter( array( $key, $parts['secret'] ?? '' ) ), '...', $text );
		}

		return mb_substr( wp_check_invalid_utf8( $text, true ), 0, self::MAX_TEXT, 'UTF-8' );
	}

	/**
	 * Lists the failures of both sides, one row per post.
	 *
	 * @param array $errors The backend's errors, as backend_status() returns them.
	 * @return array[] Each with post_id, title, link, reason and retry.
	 */
	private static function failures( array $errors ): array {
		$rows = array();

		foreach ( Queue::failed( self::LISTED ) as $row ) {
			$code   = (string) $row->last_error;
			$reason = $code;
			if ( in_array( $code, self::CODES, true ) ) {
				$reason = self::message_for( $code );
			} elseif ( ! preg_match( '/\A[a-z0-9_]{1,40}\z/', $code ) ) {
				// Only something shaped like a code is shown as it is.
				$reason = self::message_for( self::GENERIC_CODE );
			}

			$rows[ (int) $row->post_id ] = self::failure( (int) $row->post_id, '', $reason, true );
		}

		foreach ( $errors as $error ) {
			$id  = $error['post_id'];
			$key = $id ? $id : 'other-' . count( $rows );
			// The queue's own reason is the newer one.
			$rows[ $key ] ??= self::failure( $id, $error['title'], $error['error'], $id && Queue::has( $id ) );
		}

		return array_values( $rows );
	}

	/**
	 * Makes a row of the failures table.
	 *
	 * @param int    $post_id The post, or 0.
	 * @param string $title   Used when there is no post.
	 * @param string $reason  Why it failed.
	 * @param bool   $retry   Whether it can be queued again.
	 */
	private static function failure( int $post_id, string $title, string $reason, bool $retry ): array {
		$post = $post_id ? get_post( $post_id ) : null;
		if ( $post ) {
			// Sent as data, so without the entities the title may be stored with.
			$title = html_entity_decode( wp_strip_all_tags( $post->post_title ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		}

		return array(
			'post_id' => $post_id,
			'title'   => '' === $title ? __( '(no title)', 'wp-rag-chatbot' ) : $title,
			'link'    => $post && current_user_can( 'edit_post', $post_id ) ? (string) get_edit_post_link( $post_id, 'raw' ) : '',
			'reason'  => $reason,
			'retry'   => $retry,
		);
	}

	/**
	 * The texts the script needs for the index controls.
	 */
	private static function index_texts(): array {
		return array(
			'confirmRestart' => __( 'Indexing is already running. Start again from the beginning?', 'wp-rag-chatbot' ),
			'starting'       => __( 'Queuing your pages...', 'wp-rag-chatbot' ),
			/* translators: %s: a number of pages. */
			'queued'         => __( 'Pages queued: %s', 'wp-rag-chatbot' ),
			/* translators: 1: pages sent, 2: pages in all. */
			'progress'       => __( 'Sent %1$s of %2$s', 'wp-rag-chatbot' ),
			/* translators: 1: pages waiting to be sent, 2: pages that failed. */
			'local'          => __( 'On this site: %1$s waiting to be sent, %2$s failed.', 'wp-rag-chatbot' ),
			/* translators: 1: pages indexed, 2: pages waiting, 3: pages that failed. */
			'backend'        => __( 'At the chat service: %1$s indexed, %2$s waiting, %3$s failed.', 'wp-rag-chatbot' ),
			/* translators: %s: a date and time. */
			'lastSync'       => __( 'Last sync: %s', 'wp-rag-chatbot' ),
			'never'          => __( 'never', 'wp-rag-chatbot' ),
			'retry'          => __( 'Retry', 'wp-rag-chatbot' ),
			'stopped'        => __( 'Stopped after 10 errors in a row. Reload the page to try again.', 'wp-rag-chatbot' ),
			'stalled'        => __( 'The chat service has not confirmed the end of the run yet. It will be retried in the background.', 'wp-rag-chatbot' ),
			'requestFailed'  => __( 'The request failed. Reload the page and try again.', 'wp-rag-chatbot' ),
		);
	}

	/**
	 * Draws the page. Each section has its own method, inside one form.
	 */
	public static function render_settings(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return;
		}

		$settings = Options::all();

		echo '<div class="wrap wprag-settings">';
		echo '<h1>' . esc_html__( 'RAG Chatbot', 'wp-rag-chatbot' ) . '</h1>';
		self::render_notices();

		echo '<form id="wprag-settings-form" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="' . esc_attr( self::SAVE_ACTION ) . '">';
		wp_nonce_field( self::SAVE_ACTION );

		self::render_connection( $settings );
		self::render_widget( $settings );
		self::render_indexing( $settings );
		self::render_leads( $settings );
		self::render_limits( $settings );
		self::render_privacy( $settings );

		echo '<p class="submit"><button type="submit" class="button button-primary">' . esc_html__( 'Save changes', 'wp-rag-chatbot' ) . '</button></p>';
		echo '</form></div>';
	}

	/**
	 * Saves or removes the key as the form asks. A typed key counts before the removal box.
	 *
	 * @return bool False when a typed key is not well formed; the old one is then kept.
	 */
	private static function save_key(): bool {
		// Called only by save(), after its nonce check.
		// phpcs:disable WordPress.Security.NonceVerification.Missing
		// With the constant a typed key counts for nothing, but a stored one can still be removed.
		$key = isset( $_POST['wprag_api_key'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['wprag_api_key'] ) ) ) : '';
		if ( '' !== $key && 'constant' !== Options::key_source() ) {
			return Options::set_api_key( $key );
		}

		if ( ! empty( $_POST['wprag_remove_key'] ) ) {
			Options::delete_api_key();
		}

		return true;
		// phpcs:enable WordPress.Security.NonceVerification.Missing
	}

	/**
	 * Sends the backend the settings it keeps.
	 *
	 * @return string|null The error code, or null when sent or when there is no backend yet.
	 */
	private static function push_settings(): ?string {
		if ( ! Options::is_configured() ) {
			return null;
		}

		$client = Client::from_options();
		$result = is_wp_error( $client ) ? $client : $client->put_settings(
			array(
				'dont_know_text' => Options::get( 'dont_know_text' ),
				'language'       => self::language(),
			)
		);

		return is_wp_error( $result ) ? self::known_code( (string) $result->get_error_code() ) : null;
	}

	/**
	 * Shows what the last save reported. The query only picks among fixed texts.
	 */
	private static function render_notices(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		if ( isset( $_GET['wprag_push_error'] ) ) {
			$code = sanitize_key( wp_unslash( $_GET['wprag_push_error'] ) );
			self::notice(
				'warning',
				__( 'Settings saved, but the chat service could not be updated.', 'wp-rag-chatbot' ) . ' ' . self::message_for( $code )
			);
		} elseif ( isset( $_GET['wprag_saved'] ) ) {
			self::notice( 'success', __( 'Settings saved.', 'wp-rag-chatbot' ) );
		}

		if ( isset( $_GET['wprag_bad_key'] ) ) {
			self::notice( 'error', __( 'The API key was not saved: it is not a complete key. The previous key is unchanged.', 'wp-rag-chatbot' ) );
		}
		if ( isset( $_GET['wprag_bad_url'] ) ) {
			self::notice( 'error', __( 'The backend address was not accepted, so the previous one is unchanged. It must start with https://.', 'wp-rag-chatbot' ) );
		}
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
	}

	/**
	 * Draws one notice.
	 *
	 * @param string $type success, warning or error.
	 * @param string $text The message.
	 */
	private static function notice( string $type, string $text ): void {
		echo '<div class="notice notice-' . esc_attr( $type ) . '"><p>' . esc_html( $text ) . '</p></div>';
	}

	/**
	 * The backend's address, the key and the connection test.
	 *
	 * @param array $settings The saved settings.
	 */
	private static function render_connection( array $settings ): void {
		$source = Options::key_source();

		self::open_section( __( 'Connection', 'wp-rag-chatbot' ) );
		self::input_row( 'backend_url', __( 'Backend address', 'wp-rag-chatbot' ), 'url', $settings['backend_url'] );

		echo '<tr><th scope="row"><label for="wprag-api-key">' . esc_html__( 'API key', 'wp-rag-chatbot' ) . '</label></th><td>';
		// Never filled in: the key must not reach the page.
		echo '<input type="password" id="wprag-api-key" class="regular-text" name="wprag_api_key" value="" autocomplete="new-password"';
		disabled( 'constant', $source );
		echo '>';

		if ( 'none' !== $source ) {
			/* translators: %s: the last four characters of the API key. */
			self::help( sprintf( __( 'Saved key ends in %s', 'wp-rag-chatbot' ), Options::key_hint() ) );
		}

		if ( 'constant' === $source ) {
			self::help( __( 'The key is set by the WPRAG_API_KEY constant, so it cannot be changed here.', 'wp-rag-chatbot' ) );
		} else {
			self::help( __( 'Leave empty to keep the saved key. A key saved here is stored unencrypted in the options table of the database. To keep it out of the database, define WPRAG_API_KEY in wp-config.php.', 'wp-rag-chatbot' ) );
		}

		if ( Options::has_saved_key() ) {
			echo '<label><input type="checkbox" name="wprag_remove_key" value="1"> ' . esc_html__( 'Remove saved key', 'wp-rag-chatbot' ) . '</label>';
		}
		echo '</td></tr>';

		echo '<tr><th scope="row">' . esc_html__( 'Connection test', 'wp-rag-chatbot' ) . '</th><td>';
		echo '<button type="button" class="button" id="wprag-test-connection">' . esc_html__( 'Test connection', 'wp-rag-chatbot' ) . '</button>';
		self::help( __( 'Tests the saved settings.', 'wp-rag-chatbot' ) );
		echo '<p id="wprag-unsaved" class="description" hidden>' . esc_html__( 'You have unsaved changes. Save them before testing the connection.', 'wp-rag-chatbot' ) . '</p>';
		echo '<p id="wprag-test-result" role="status" aria-live="polite"></p>';
		echo '</td></tr>';
		self::close_section();
	}

	/**
	 * How the chat widget looks and speaks.
	 *
	 * @param array $settings The saved settings.
	 */
	private static function render_widget( array $settings ): void {
		self::open_section( __( 'Widget', 'wp-rag-chatbot' ) );
		self::checkbox_row( 'enabled', __( 'Chat widget', 'wp-rag-chatbot' ), __( 'Show the chat widget on the site', 'wp-rag-chatbot' ), $settings['enabled'] );
		self::input_row( 'color', __( 'Color', 'wp-rag-chatbot' ), 'color', $settings['color'] );
		self::input_row( 'greeting', __( 'Greeting', 'wp-rag-chatbot' ), 'text', $settings['greeting'], array( 'maxlength' => 300 ) );

		echo '<tr><th scope="row"><label for="wprag-position">' . esc_html__( 'Position', 'wp-rag-chatbot' ) . '</label></th>';
		echo '<td><select id="wprag-position" name="wprag[position]">';
		$positions = array(
			'right' => __( 'Bottom right', 'wp-rag-chatbot' ),
			'left'  => __( 'Bottom left', 'wp-rag-chatbot' ),
		);
		foreach ( $positions as $value => $label ) {
			echo '<option value="' . esc_attr( $value ) . '"';
			selected( $settings['position'], $value );
			echo '>' . esc_html( $label ) . '</option>';
		}
		echo '</select></td></tr>';

		self::input_row( 'dont_know_text', __( '"I don\'t know" answer', 'wp-rag-chatbot' ), 'text', $settings['dont_know_text'], array( 'maxlength' => 500 ) );
		self::close_section();
	}

	/**
	 * Which content is indexed.
	 *
	 * @param array $settings The saved settings.
	 */
	private static function render_indexing( array $settings ): void {
		$types = array_map( 'get_post_type_object', Post_Watcher::public_types() );

		self::open_section( __( 'Indexing', 'wp-rag-chatbot' ) );
		echo '<tr><th scope="row">' . esc_html__( 'Content to index', 'wp-rag-chatbot' ) . '</th><td><fieldset>';
		echo '<legend class="screen-reader-text">' . esc_html__( 'Content to index', 'wp-rag-chatbot' ) . '</legend>';
		foreach ( $types as $type ) {
			echo '<label><input type="checkbox" name="wprag[post_types][]" value="' . esc_attr( $type->name ) . '"';
			checked( in_array( $type->name, $settings['post_types'], true ) );
			echo '> ' . esc_html( $type->labels->name ) . '</label><br>';
		}
		echo '</fieldset></td></tr>';
		self::render_index_controls();
		self::close_section();
	}

	/**
	 * The "Index my site" button and the status panel, which the script fills in.
	 */
	private static function render_index_controls(): void {
		echo '<tr><th scope="row">' . esc_html__( 'Index', 'wp-rag-chatbot' ) . '</th><td id="wprag-index"';
		echo ' data-configured="' . ( Options::is_configured() ? '1' : '0' ) . '"';
		echo ' data-run-open="' . ( self::run_open() ? '1' : '0' ) . '">';
		echo '<button type="button" class="button button-secondary" id="wprag-index-start"';
		disabled( Options::is_configured(), false );
		echo '>' . esc_html__( 'Index my site', 'wp-rag-chatbot' ) . '</button>';
		self::help( __( 'Uses the saved settings. Indexing continues in the background if you close this page.', 'wp-rag-chatbot' ) );
		if ( ! Options::is_configured() ) {
			self::help( self::message_for( 'wprag_not_configured' ) );
		}

		echo '<p id="wprag-index-progress" role="status" aria-live="polite"></p>';
		echo '<p id="wprag-index-message" class="wprag-error" role="alert"></p>';
		echo '<div id="wprag-index-stuck" class="notice notice-warning inline" hidden><p>' . esc_html( self::message_for( 'stuck_deletes' ) ) . '</p></div>';
		echo '<div id="wprag-index-last-error" class="notice notice-error inline" hidden><p></p>';
		echo '<p><button type="button" class="button-link" id="wprag-index-dismiss">' . esc_html__( 'Dismiss', 'wp-rag-chatbot' ) . '</button></p></div>';
		echo '<p id="wprag-index-local"></p><p id="wprag-index-backend"></p><p id="wprag-index-sync"></p>';

		echo '<div id="wprag-index-failures" hidden><h3>' . esc_html__( 'Failed pages', 'wp-rag-chatbot' ) . '</h3>';
		echo '<p><button type="button" class="button" id="wprag-index-retry-all">' . esc_html__( 'Retry all', 'wp-rag-chatbot' ) . '</button></p>';
		echo '<table class="widefat striped"><thead><tr><th scope="col">' . esc_html__( 'Page', 'wp-rag-chatbot' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'Reason', 'wp-rag-chatbot' ) . '</th>';
		echo '<th scope="col"><span class="screen-reader-text">' . esc_html__( 'Action', 'wp-rag-chatbot' ) . '</span></th></tr></thead><tbody></tbody></table>';
		echo '<p id="wprag-index-failures-note" class="description"></p></div>';
		echo '</td></tr>';
	}

	/**
	 * The lead form.
	 *
	 * @param array $settings The saved settings.
	 */
	private static function render_leads( array $settings ): void {
		self::open_section( __( 'Leads', 'wp-rag-chatbot' ) );
		self::input_row(
			'lead_after',
			__( 'Answers before the lead form', 'wp-rag-chatbot' ),
			'number',
			$settings['lead_after'],
			array(
				'min' => 0,
				'max' => 50,
			)
		);
		self::checkbox_row( 'lead_skippable', __( 'Skipping', 'wp-rag-chatbot' ), __( 'Visitors may skip the lead form', 'wp-rag-chatbot' ), $settings['lead_skippable'] );
		self::input_row( 'lead_consent_text', __( 'Consent text', 'wp-rag-chatbot' ), 'text', $settings['lead_consent_text'], array( 'maxlength' => 300 ) );
		self::close_section();
	}

	/**
	 * Rate limits and proxies.
	 *
	 * @param array $settings The saved settings.
	 */
	private static function render_limits( array $settings ): void {
		$limits = array(
			'rate_visitor_minute' => __( 'Messages per visitor per minute', 'wp-rag-chatbot' ),
			'rate_visitor_day'    => __( 'Messages per visitor per day', 'wp-rag-chatbot' ),
			'rate_ip_minute'      => __( 'Messages per IP address per minute', 'wp-rag-chatbot' ),
			'rate_ip_day'         => __( 'Messages per IP address per day', 'wp-rag-chatbot' ),
		);

		self::open_section( __( 'Limits', 'wp-rag-chatbot' ) );
		foreach ( $limits as $name => $label ) {
			self::input_row(
				$name,
				$label,
				'number',
				$settings[ $name ],
				array(
					'min' => 1,
					'max' => 100000,
				)
			);
		}

		echo '<tr><th scope="row"><label for="wprag-trusted_proxies">' . esc_html__( 'Trusted proxies', 'wp-rag-chatbot' ) . '</label></th><td>';
		echo '<textarea id="wprag-trusted_proxies" class="regular-text" rows="4" name="wprag[trusted_proxies]">';
		echo esc_textarea( implode( "\n", $settings['trusted_proxies'] ) );
		echo '</textarea>';
		self::help( __( 'IP addresses or CIDR ranges of your proxies, one per line. Leave empty if the site is not behind a proxy.', 'wp-rag-chatbot' ) );
		echo '</td></tr>';
		self::close_section();
	}

	/**
	 * The privacy notice and what uninstalling does.
	 *
	 * @param array $settings The saved settings.
	 */
	private static function render_privacy( array $settings ): void {
		self::open_section( __( 'Privacy and data', 'wp-rag-chatbot' ) );
		self::input_row( 'privacy_text', __( 'Privacy notice', 'wp-rag-chatbot' ), 'text', $settings['privacy_text'], array( 'maxlength' => 300 ) );
		self::input_row( 'privacy_url', __( 'Privacy policy address', 'wp-rag-chatbot' ), 'url', $settings['privacy_url'] );
		self::checkbox_row( 'delete_on_uninstall', __( 'Uninstalling', 'wp-rag-chatbot' ), __( 'Delete the plugin\'s data when it is uninstalled', 'wp-rag-chatbot' ), $settings['delete_on_uninstall'] );
		self::close_section();
	}

	/**
	 * Starts a section with its heading and table.
	 *
	 * @param string $heading The heading.
	 */
	private static function open_section( string $heading ): void {
		echo '<h2>' . esc_html( $heading ) . '</h2><table class="form-table" role="presentation"><tbody>';
	}

	/**
	 * Ends a section.
	 */
	private static function close_section(): void {
		echo '</tbody></table>';
	}

	/**
	 * A row with one input.
	 *
	 * @param string     $name       The setting's name.
	 * @param string     $label      The row's label.
	 * @param string     $type       The input type.
	 * @param string|int $value      The saved value.
	 * @param array      $attributes More attributes, by name.
	 */
	private static function input_row( string $name, string $label, string $type, string|int $value, array $attributes = array() ): void {
		$id = 'wprag-' . $name;

		echo '<tr><th scope="row"><label for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label></th><td>';
		echo '<input type="' . esc_attr( $type ) . '" id="' . esc_attr( $id ) . '" name="wprag[' . esc_attr( $name ) . ']" value="' . esc_attr( (string) $value ) . '"';
		if ( 'color' !== $type && 'number' !== $type ) {
			echo ' class="regular-text"';
		}
		foreach ( $attributes as $attribute => $attribute_value ) {
			echo ' ' . esc_attr( $attribute ) . '="' . esc_attr( (string) $attribute_value ) . '"';
		}
		echo '></td></tr>';
	}

	/**
	 * A row with one checkbox.
	 *
	 * @param string $name    The setting's name.
	 * @param string $heading The row's heading.
	 * @param string $label   The checkbox's label.
	 * @param bool   $on      Whether it is ticked.
	 */
	private static function checkbox_row( string $name, string $heading, string $label, bool $on ): void {
		echo '<tr><th scope="row">' . esc_html( $heading ) . '</th><td>';
		echo '<label><input type="checkbox" name="wprag[' . esc_attr( $name ) . ']" value="1"';
		checked( $on );
		echo '> ' . esc_html( $label ) . '</label></td></tr>';
	}

	/**
	 * A line of help under a field.
	 *
	 * @param string $text The text.
	 */
	private static function help( string $text ): void {
		echo '<p class="description">' . esc_html( $text ) . '</p>';
	}
}
