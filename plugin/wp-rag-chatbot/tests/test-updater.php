<?php
/**
 * The private updater.
 */

class WPRAG_Updater_Test extends WP_UnitTestCase {

	private const MANIFEST = 'https://updates.example.com/wp-rag-chatbot.json';
	private const PACKAGE  = 'https://updates.example.com/wp-rag-chatbot-9.9.9.zip';
	private const FILE     = 'wp-rag-chatbot/wp-rag-chatbot.php';

	private array $requests = array();
	private string $body    = '';
	private int $status     = 200;
	private $reply          = null;

	public function set_up() {
		parent::set_up();
		delete_site_transient( 'wprag_update_manifest' );
		$this->requests = array();
		$this->status   = 200;
		$this->reply    = null;
		$this->manifest();
		add_filter( 'pre_http_request', array( $this, 'respond' ), 10, 3 );
	}

	public function respond( $pre, $args, $url ) {
		$this->requests[] = array( $url, $args );
		return $this->reply ?? array(
			'response' => array(
				'code'    => $this->status,
				'message' => '',
			),
			'headers'  => array(),
			'body'     => $this->body,
			'cookies'  => array(),
		);
	}

	private function manifest( array $fields = array() ): void {
		$this->body = wp_json_encode(
			$fields + array(
				'version'      => '9.9.9',
				'download_url' => self::PACKAGE,
				'requires'     => '6.8',
				'requires_php' => '8.1',
				'tested'       => '7.2',
				'changelog'    => '<p>Better.</p><script>alert(1)</script>',
			)
		);
	}

	/** Runs a plugin update check as WordPress does, with the updater registered. */
	private function check( string $url = self::MANIFEST ): object {
		\WPRAG\Updater::register( $url );
		return apply_filters( 'pre_set_site_transient_update_plugins', (object) array( 'response' => array() ) );
	}

	private function assert_no_update( string $message = '' ): void {
		delete_site_transient( 'wprag_update_manifest' );
		$this->assertArrayNotHasKey( self::FILE, $this->check()->response, $message );
	}

	public function test_without_the_constant_no_filter_is_added() {
		$this->assertFalse( defined( 'WPRAG_UPDATE_URL' ) );
		\WPRAG\Updater::register();
		\WPRAG\Plugin::boot();

		$this->assertFalse( has_filter( 'pre_set_site_transient_update_plugins', array( \WPRAG\Updater::class, 'offer' ) ) );
		$this->assertFalse( has_filter( 'plugins_api', array( \WPRAG\Updater::class, 'details' ) ) );
	}

	public function test_an_address_that_is_not_https_adds_no_filter() {
		foreach ( array( '', 'http://updates.example.com/m.json', 'https://user:pw@updates.example.com/m.json', 'updates.example.com/m.json' ) as $url ) {
			\WPRAG\Updater::register( $url );
			$this->assertFalse( has_filter( 'pre_set_site_transient_update_plugins', array( \WPRAG\Updater::class, 'offer' ) ), $url );
		}
	}

	public function test_a_newer_version_is_offered_with_its_package() {
		$update = $this->check()->response[ self::FILE ];

		$this->assertSame( '9.9.9', $update->new_version );
		$this->assertSame( self::PACKAGE, $update->package );
		$this->assertSame( 'wp-rag-chatbot', $update->slug );
		$this->assertSame( self::FILE, $update->plugin );
		$this->assertSame( '6.8', $update->requires );
		$this->assertSame( '8.1', $update->requires_php );
		$this->assertSame( '7.2', $update->tested );
	}

	public function test_the_manifest_is_requested_safely() {
		$this->check();

		list( $url, $args ) = $this->requests[0];
		$this->assertSame( self::MANIFEST, $url );
		$this->assertSame( 10, $args['timeout'] );
		$this->assertSame( 0, $args['redirection'] );
		$this->assertTrue( $args['reject_unsafe_urls'] );
		$this->assertSame( 102401, $args['limit_response_size'] );
	}

	public function test_the_same_or_an_older_version_is_not_offered() {
		foreach ( array( WPRAG_VERSION, '0.0.9', '0.1.0-beta.1' ) as $version ) {
			$this->manifest( array( 'version' => $version ) );
			$this->assert_no_update( $version );
		}
	}

	public function test_an_offer_from_elsewhere_under_our_name_is_removed() {
		$this->manifest( array( 'version' => WPRAG_VERSION ) );
		\WPRAG\Updater::register( self::MANIFEST );

		$value = apply_filters( 'pre_set_site_transient_update_plugins', (object) array( 'response' => array( self::FILE => (object) array() ) ) );

		$this->assertArrayNotHasKey( self::FILE, $value->response );
	}

	public function test_a_download_address_elsewhere_or_unsafe_is_ignored() {
		$bad = array(
			'https://evil.example.net/p.zip',
			'http://updates.example.com/p.zip',
			'https://user@updates.example.com/p.zip',
			'https://updates.example.com:pw@evil.example.net/p.zip',
			'https://updates.example.com/p.zip#x',
			'https://updates.example.com\\@evil.example.net/p.zip',
			'//updates.example.com/p.zip',
			'',
			array( self::PACKAGE ),
		);
		foreach ( $bad as $url ) {
			$this->manifest( array( 'download_url' => $url ) );
			$this->assert_no_update( wp_json_encode( $url ) );
		}
	}

	public function test_a_malformed_version_is_ignored() {
		foreach ( array( 'version', 'requires', 'requires_php', 'tested' ) as $field ) {
			foreach ( array( 'new', '9.9.9 ', '9..9', "9.9\n", 9, array() ) as $value ) {
				$this->manifest( array( $field => $value ) );
				$this->assert_no_update( $field . ' ' . wp_json_encode( $value ) );
			}
		}
	}

	public function test_a_broken_answer_is_ignored() {
		foreach ( array( '{', '', '"9.9.9"', '[]', 'null', str_repeat( ' ', 102400 ) . $this->body ) as $body ) {
			$this->body = $body;
			$this->assert_no_update( substr( $body, 0, 20 ) );
		}

		$this->manifest();
		$this->status = 404;
		$this->assert_no_update( '404' );

		$this->reply = new WP_Error( 'http_request_failed', 'down' );
		$this->assert_no_update( 'unreachable' );
	}

	public function test_the_manifest_is_fetched_once_for_two_checks() {
		$this->check();
		$this->assertArrayHasKey( self::FILE, $this->check()->response );

		$this->assertCount( 1, $this->requests );
		$this->assertEqualsWithDelta( time() + 12 * HOUR_IN_SECONDS, get_option( '_site_transient_timeout_wprag_update_manifest' ), 5 );
	}

	public function test_a_failure_is_remembered_for_an_hour() {
		$this->status = 500;
		$this->check();
		$this->check();

		$this->assertCount( 1, $this->requests );
		$this->assertEqualsWithDelta( time() + HOUR_IN_SECONDS, get_option( '_site_transient_timeout_wprag_update_manifest' ), 5 );
	}

	public function test_another_address_is_not_answered_from_the_cache() {
		$this->check();
		$this->check( 'https://other.example.com/m.json' );

		$this->assertSame( 'https://other.example.com/m.json', end( $this->requests )[0] );
	}

	public function test_a_value_that_is_not_an_object_is_left_alone() {
		\WPRAG\Updater::register( self::MANIFEST );

		$this->assertFalse( apply_filters( 'pre_set_site_transient_update_plugins', false ) );
	}

	public function test_the_details_window_gets_a_cleaned_changelog() {
		\WPRAG\Updater::register( self::MANIFEST );

		$info = apply_filters( 'plugins_api', false, 'plugin_information', (object) array( 'slug' => 'wp-rag-chatbot' ) );

		$this->assertSame( 'WP RAG Chatbot', $info->name );
		$this->assertSame( '9.9.9', $info->version );
		$this->assertSame( self::PACKAGE, $info->download_link );
		$this->assertSame( '6.8', $info->requires );
		$this->assertSame( '<p>Better.</p>', $info->sections['changelog'] );
	}

	public function test_the_details_of_other_plugins_are_left_alone() {
		\WPRAG\Updater::register( self::MANIFEST );

		$this->assertFalse( apply_filters( 'plugins_api', false, 'plugin_information', (object) array( 'slug' => 'akismet' ) ) );
		$this->assertFalse( apply_filters( 'plugins_api', false, 'query_plugins', (object) array() ) );
		$this->assertSame( array(), $this->requests );
	}

	public function test_a_plugin_upgrade_forgets_the_manifest() {
		\WPRAG\Updater::register( self::MANIFEST );
		$this->check();

		// Called directly: core's own callbacks on the action start update checks.
		$this->assertNotFalse( has_action( 'upgrader_process_complete', array( \WPRAG\Updater::class, 'forget' ) ) );
		\WPRAG\Updater::forget( new stdClass(), array( 'type' => 'theme' ) );
		$this->assertNotFalse( get_site_transient( 'wprag_update_manifest' ) );

		\WPRAG\Updater::forget( new stdClass(), array( 'type' => 'plugin' ) );
		$this->assertFalse( get_site_transient( 'wprag_update_manifest' ) );
	}

	public function test_uninstalling_forgets_the_manifest() {
		set_site_transient( 'wprag_update_manifest', array( 'url' => self::MANIFEST ), HOUR_IN_SECONDS );

		\WPRAG\Uninstaller::run();

		$this->assertFalse( get_site_transient( 'wprag_update_manifest' ) );
	}
}
