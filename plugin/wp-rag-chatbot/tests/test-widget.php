<?php
/**
 * Tests of what the plugin adds to public pages.
 *
 * @package WPRAG
 */

use WPRAG\Options;
use WPRAG\Widget;

class WPRAG_Widget_Test extends WPRAG_TestCase {

	private const KEY = 'wprag_0123456789ab_00112233445566778899aabbccddeeff00112233445566778899aabbccddeeff';

	private ?WP_Scripts $scripts;

	public function set_up() {
		parent::set_up();

		// Registrations outlive a test otherwise.
		$this->scripts         = $GLOBALS['wp_scripts'] ?? null;
		$GLOBALS['wp_scripts'] = new WP_Scripts(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Put back in tear_down.

		Options::set_api_key( self::KEY );
		Options::update(
			array(
				'enabled'     => true,
				'backend_url' => 'https://api.example.test',
				'greeting'    => 'Hello from the shop',
			)
		);
		$this->go_to( home_url( '/' ) );
	}

	public function tear_down() {
		$GLOBALS['wp_scripts'] = $this->scripts; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- The original.
		set_current_screen( 'front' );
		parent::tear_down();
	}

	private function assert_absent(): void {
		Widget::enqueue();
		$this->assertFalse( wp_script_is( 'wprag-widget' ) );
		$this->assertFalse( wp_script_is( 'wprag-widget-core' ) );
	}

	/** Everything the plugin prints in the footer. */
	private function printed(): string {
		Widget::enqueue();
		ob_start();
		wp_scripts()->do_items( array( 'wprag-widget' ) );

		return ob_get_clean();
	}

	private function config(): array {
		$this->assertSame( 1, preg_match( '/window\.wpragConfig = (\{.*\});/', $this->printed(), $match ) );

		return json_decode( $match[1], true, 512, JSON_THROW_ON_ERROR );
	}

	public function test_is_hooked_to_the_front_end() {
		$this->assertSame( 10, has_action( 'wp_enqueue_scripts', array( Widget::class, 'enqueue' ) ) );
	}

	public function test_nothing_when_disabled() {
		Options::update( array( 'enabled' => false ) );
		$this->assert_absent();
	}

	public function test_nothing_when_there_is_no_backend_url() {
		Options::update( array( 'backend_url' => '' ) );
		$this->assert_absent();
	}

	public function test_nothing_when_there_is_no_key() {
		Options::delete_api_key();
		$this->assert_absent();
	}

	public function test_nothing_in_the_admin() {
		set_current_screen( 'dashboard' );
		$this->assert_absent();
	}

	public function test_nothing_in_feeds() {
		$this->go_to( home_url( '/?feed=rss2' ) );
		$this->assertTrue( is_feed() );
		$this->assert_absent();
	}

	public function test_nothing_in_embeds() {
		$this->go_to( home_url( '/?embed=true&p=' . self::factory()->post->create() ) );
		$this->assertTrue( is_embed() );
		$this->assert_absent();
	}

	public function test_nothing_on_the_login_page() {
		$script = $_SERVER['SCRIPT_NAME'] ?? null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Put back as it was.

		$_SERVER['SCRIPT_NAME'] = '/wp-login.php';
		$is_login               = is_login();
		Widget::enqueue();
		$_SERVER['SCRIPT_NAME'] = $script;

		$this->assertTrue( $is_login );
		$this->assertFalse( wp_script_is( 'wprag-widget' ) );
		$this->assertFalse( wp_script_is( 'wprag-widget-core' ) );
	}

	/**
	 * In a process of its own, because the constant cannot be undone.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_nothing_in_rest_requests() {
		define( 'REST_REQUEST', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Core's constant.
		$this->assertTrue( wp_is_serving_rest_request() );
		$this->assert_absent();
	}

	public function test_nothing_when_the_filter_says_so() {
		add_filter( 'wprag_show_widget', '__return_false' );
		$this->assert_absent();
	}

	public function test_both_scripts_are_deferred_and_in_the_footer() {
		$html = $this->printed();

		foreach ( array( 'wprag-widget-core', 'wprag-widget' ) as $handle ) {
			$this->assertTrue( wp_script_is( $handle, 'done' ) );
			$script = wp_scripts()->registered[ $handle ];
			$this->assertSame( WPRAG_VERSION, $script->ver );
			$this->assertSame( 'defer', $script->extra['strategy'] );
			$this->assertSame( 1, $script->extra['group'] );
		}

		$this->assertMatchesRegularExpression( '#<script [^>]*\bdefer [^>]*assets/widget-core\.js#', $html );
		$this->assertMatchesRegularExpression( '#<script [^>]*\bdefer [^>]*assets/widget\.js#', $html );
		$this->assertLessThan( strpos( $html, 'assets/widget.js' ), strpos( $html, 'window.wpragConfig' ) );
	}

	public function test_configuration() {
		update_option( 'blogname', 'Tom &amp; Co' );
		Options::update(
			array(
				'lead_after'     => 2,
				'lead_skippable' => false,
				'position'       => 'left',
				'privacy_url'    => 'https://example.test/privacy',
			)
		);

		$config  = $this->config();
		$strings = $config['strings'];
		unset( $config['strings'] );

		$this->assertSame(
			array(
				'restUrl'       => rest_url( 'wprag/v1/' ),
				'cssUrl'        => plugins_url( 'assets/widget.css', WPRAG_FILE ) . '?ver=' . WPRAG_VERSION,
				'title'         => 'Tom & Co',
				'color'         => '#1f6feb',
				'greeting'      => 'Hello from the shop',
				'position'      => 'left',
				'privacyText'   => 'AI answers can be wrong.',
				'privacyUrl'    => 'https://example.test/privacy',
				'leadAfter'     => 2,
				'leadSkippable' => false,
				'consentText'   => 'I agree to be contacted about my enquiry.',
				'locale'        => 'en-US',
				'isRtl'         => false,
			),
			$config
		);
		foreach ( array( 'rate_limited', 'quota_exceeded', 'too_many_chats', 'message_too_long', 'unreachable', 'stream_ended', 'model_unavailable', 'generic' ) as $code ) {
			$this->assertNotEmpty( $strings[ $code ] );
		}
	}

	public function test_the_lead_form_has_its_texts() {
		$strings = $this->config()['strings'];

		foreach ( array( 'title', 'name', 'email', 'send', 'skip', 'thanks', 'locked', 'name_error', 'email_error', 'consent_error', 'failed', 'rate_limited' ) as $text ) {
			$this->assertNotEmpty( $strings[ 'lead_' . $text ] ?? '', $text );
		}
	}

	public function test_every_string_the_script_uses_is_sent_and_no_other() {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A local file.
		$source = file_get_contents( WPRAG_DIR . 'assets/widget.js' );
		preg_match_all( '/\bstrings\.([a-z_]+)/', $source, $match );
		$codes = array( 'rate_limited', 'quota_exceeded', 'too_many_chats', 'message_too_long', 'unreachable', 'stream_ended', 'model_unavailable', 'generic' );

		$this->assertEqualsCanonicalizing( array_unique( array_merge( $match[1], $codes ) ), array_keys( $this->config()['strings'] ) );
	}

	public function test_no_secret_is_printed() {
		$html = $this->printed();

		$this->assertStringNotContainsString( self::KEY, $html );
		$this->assertStringNotContainsString( substr( self::KEY, -64 ), $html );
		$this->assertStringNotContainsString( '0123456789ab', $html );
		$this->assertStringNotContainsString( 'nonce', $html );
		$this->assertStringNotContainsString( 'wprag_vid', $html );
		$this->assertStringNotContainsString( 'api.example.test', $html );
	}

	/**
	 * @dataProvider hostile_greetings
	 */
	public function test_a_greeting_cannot_leave_the_script( string $greeting ) {
		$clean = substr_count( $this->printed(), '<script' );
		$this->assertSame( 3, $clean );

		// As if saved past the settings page, whose cleaning would strip the tags.
		$GLOBALS['wp_scripts'] = new WP_Scripts(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Put back in tear_down.
		add_filter( 'option_' . Options::OPTION, static fn( $saved ) => array( 'greeting' => $greeting ) + $saved );
		$html = $this->printed();

		$this->assertSame( $clean, substr_count( $html, '<script' ) );
		$this->assertSame( $clean, substr_count( $html, '</script' ) );
		$this->assertStringContainsString( 'alert(1)', $html );
	}

	public function hostile_greetings(): array {
		return array(
			'tags'     => array( '</script><script>alert(1)</script>' ),
			'entities' => array( '&lt;/script&gt;&lt;script&gt;alert(1)&lt;/script&gt;' ),
		);
	}
}
