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
	 * Registers the hooks. Nothing is translated here: it is too early.
	 */
	public static function register(): void {
		add_action( 'admin_menu', array( self::class, 'register_menu' ) );
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue' ) );
		add_action( 'admin_post_' . self::SAVE_ACTION, array( self::class, 'handle_save' ) );
		add_action( 'wp_ajax_wprag_test_connection', array( self::class, 'test_connection' ) );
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
		wp_enqueue_script( self::HANDLE, plugins_url( 'admin/settings.js', WPRAG_FILE ), array(), WPRAG_VERSION, true );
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
				),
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
			default                => __( 'The chat service reported a problem. Try again later.', 'wp-rag-chatbot' ),
		};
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

		$code = is_wp_error( $result ) ? (string) $result->get_error_code() : 'wprag_bad_response';

		wp_send_json(
			array(
				'ok'      => false,
				'code'    => $code,
				'message' => self::message_for( $code ),
			)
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
		if ( 'constant' === Options::key_source() ) {
			return true;
		}

		$key = isset( $_POST['wprag_api_key'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['wprag_api_key'] ) ) ) : '';
		if ( '' !== $key ) {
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
				// The backend takes at most 10 characters; some locales, like de_DE_formal, are longer.
				'language'       => substr( get_locale(), 0, 10 ),
			)
		);

		return is_wp_error( $result ) ? (string) $result->get_error_code() : null;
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

		if ( 'option' === $source ) {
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
		$types = get_post_types( array( 'public' => true ), 'objects' );
		unset( $types['attachment'] );

		self::open_section( __( 'Indexing', 'wp-rag-chatbot' ) );
		echo '<tr><th scope="row">' . esc_html__( 'Content to index', 'wp-rag-chatbot' ) . '</th><td><fieldset>';
		echo '<legend class="screen-reader-text">' . esc_html__( 'Content to index', 'wp-rag-chatbot' ) . '</legend>';
		foreach ( $types as $type ) {
			echo '<label><input type="checkbox" name="wprag[post_types][]" value="' . esc_attr( $type->name ) . '"';
			checked( in_array( $type->name, $settings['post_types'], true ) );
			echo '> ' . esc_html( $type->labels->name ) . '</label><br>';
		}
		echo '</fieldset></td></tr>';
		self::close_section();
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
