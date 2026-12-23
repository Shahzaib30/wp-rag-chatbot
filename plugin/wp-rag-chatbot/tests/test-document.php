<?php

use WPRAG\Document;

class WPRAG_Document_Test extends WPRAG_TestCase {

	public function tear_down() {
		foreach ( array( 'members', 'drafts', 'signals', 'boom' ) as $tag ) {
			remove_shortcode( $tag );
		}
		unset( $GLOBALS['current_screen'] );
		$_COOKIE = array();
		parent::tear_down();
	}

	private function post( array $args = array() ): WP_Post {
		return get_post( self::factory()->post->create( $args ) );
	}

	private function log_in(): int {
		$id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $id );

		return $id;
	}

	public function test_document_is_rendered_as_a_logged_out_visitor() {
		add_shortcode( 'members', fn() => is_user_logged_in() ? 'SECRET' : 'public text' );
		$user = $this->log_in();

		$doc = Document::build( $this->post( array( 'post_content' => '[members]' ) ) );

		$this->assertStringContainsString( 'public text', $doc['html'] );
		$this->assertStringNotContainsString( 'SECRET', $doc['html'] );
		$this->assertTrue( is_user_logged_in() );
		$this->assertSame( $user, get_current_user_id() );
	}

	public function test_document_has_string_id_permalink_type_locale_and_utc_modified() {
		$post = $this->post(
			array(
				'post_type'    => 'page',
				'post_title'   => 'Fast <em>shipping</em>',
				'post_content' => 'Hello',
			)
		);
		// A site that is not on UTC.
		$post->post_modified     = '2026-12-01 15:00:00';
		$post->post_modified_gmt = '2026-12-01 10:00:00';

		$this->assertSame(
			array(
				'id'       => (string) $post->ID,
				'action'   => 'upsert',
				'title'    => 'Fast shipping',
				'url'      => get_permalink( $post ),
				'type'     => 'page',
				'language' => get_locale(),
				'modified' => '2026-12-01T10:00:00Z',
				'html'     => "<p>Hello</p>\n",
			),
			Document::build( $post )
		);
	}

	public function test_a_zero_modified_date_is_left_out() {
		$post                    = $this->post();
		$post->post_modified_gmt = '0000-00-00 00:00:00';

		$this->assertArrayNotHasKey( 'modified', Document::build( $post ) );
	}

	public function test_an_empty_title_becomes_the_permalink_path_and_empty_content_stays() {
		$this->set_permalink_structure( '/%postname%/' );
		$post = $this->post(
			array(
				'post_title'   => '',
				'post_name'    => 'untitled-page',
				'post_content' => '',
				'post_excerpt' => 'x',
			)
		);

		$doc = Document::build( $post );

		$this->assertSame( '/untitled-page/', $doc['title'] );
		$this->assertSame( '', $doc['html'] );
	}

	public function test_invalid_utf8_is_replaced_and_the_rest_kept() {
		$post               = clone $this->post();
		$post->post_title   = "Caf\xE9 menu";
		$post->post_content = "Soup \xFF of the day";

		$doc = Document::build( $post );

		$this->assertNotFalse( json_encode( $doc ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- wp_json_encode would repair it.
		$this->assertStringContainsString( ' menu', $doc['title'] );
		$this->assertStringContainsString( 'of the day', $doc['html'] );
	}

	public function test_text_lost_in_cleaning_is_an_error_not_an_empty_page() {
		// Only a server without mbstring loses text, so the check is called directly.
		$check = new ReflectionMethod( Document::class, 'not_lost' );
		$this->assertSame( '', $check->invoke( null, '', '' ) );
		$this->assertSame( 'a', $check->invoke( null, 'a', 'a' ) );

		$this->expectException( UnexpectedValueException::class );
		$check->invoke( null, "\xFF", '' );
	}

	public function test_filter_can_change_or_skip_a_document() {
		$post   = $this->post();
		$answer = null;
		$seen   = null;
		add_filter(
			'wprag_document',
			static function ( $document, $filtered ) use ( &$answer, &$seen ) {
				$seen = $filtered->ID;
				return is_array( $answer ) ? $answer + $document : $answer;
			},
			10,
			2
		);

		$this->assertNull( Document::build( $post ) );
		$this->assertSame( $post->ID, $seen );
		$answer = false;
		$this->assertNull( Document::build( $post ) );

		$answer = array(
			'id'     => 'other',
			'action' => 'delete',
			'title'  => 'Changed',
		);
		$doc    = Document::build( $post );
		$this->assertSame( 'Changed', $doc['title'] );
		// The answer to a batch is matched by id.
		$this->assertSame( (string) $post->ID, $doc['id'] );
		$this->assertSame( 'upsert', $doc['action'] );
	}

	public function test_a_post_that_may_not_be_indexed_is_never_rendered() {
		$posts = array(
			$this->post( array( 'post_password' => 'secret' ) ),
			$this->post( array( 'post_status' => 'draft' ) ),
			$this->post( array( 'post_status' => 'private' ) ),
		);
		$this->log_in();
		add_filter(
			'the_content',
			function () {
				$this->fail( 'Rendered' );
			}
		);

		foreach ( $posts as $post ) {
			$this->assertNull( Document::build( $post ) );
		}
	}

	public function test_a_query_in_the_content_lists_no_drafts_when_rendered_from_the_admin() {
		$this->post(
			array(
				'post_title'  => 'HIDDEN DRAFT',
				'post_status' => 'draft',
			)
		);
		add_shortcode( 'drafts', fn() => implode( ',', wp_list_pluck( ( new WP_Query( array( 'posts_per_page' => -1 ) ) )->posts, 'post_title' ) ) );
		$post = $this->post( array( 'post_content' => '[drafts]' ) );
		set_current_screen( 'dashboard' );
		$this->assertTrue( is_admin() );
		// The leak is real: this is what rendering in the admin would send.
		$this->assertStringContainsString( 'HIDDEN DRAFT', do_shortcode( '[drafts]' ) );

		$doc = Document::build( $post );

		$this->assertStringContainsString( $post->post_title, $doc['html'] );
		$this->assertStringNotContainsString( 'HIDDEN DRAFT', $doc['html'] );
		$this->assertTrue( is_admin() );
	}

	public function test_content_sees_its_own_page_and_no_cookies_or_ajax_request() {
		$seen = array();
		add_shortcode(
			'signals',
			static function () use ( &$seen ) {
				$seen[] = array(
					'post'      => get_the_ID(),
					'object'    => get_queried_object_id(),
					'singular'  => is_singular(),
					'main_loop' => in_the_loop() && is_main_query(),
					'preview'   => is_preview(),
					'ajax'      => wp_doing_ajax(),
					'cookies'   => $_COOKIE,
					'request'   => $_REQUEST, // phpcs:ignore WordPress.Security.NonceVerification.Recommended
				);
				echo 'printed';
				return '';
			}
		);
		add_filter( 'wp_doing_ajax', '__return_true' );
		$_COOKIE['wp-postpass_x'] = 'secret';
		$_REQUEST['preview']      = 'true';
		$page                     = $this->post(
			array(
				'post_type'    => 'page',
				'post_content' => '[signals]',
			)
		);
		$post                     = $this->post( array( 'post_content' => '[signals]' ) );

		foreach ( array( $page, $post ) as $one ) {
			Document::build( $one );
			$this->assertSame(
				array(
					'post'      => $one->ID,
					'object'    => $one->ID,
					'singular'  => true,
					'main_loop' => true,
					'preview'   => false,
					'ajax'      => false,
					'cookies'   => array(),
					'request'   => array(),
				),
				array_pop( $seen )
			);
		}

		$this->assertSame( array( 'wp-postpass_x' => 'secret' ), $_COOKIE );
		$this->assertSame( 'true', $_REQUEST['preview'] ); // phpcs:ignore
		$this->assertTrue( wp_doing_ajax() );
		unset( $_REQUEST['preview'] );
	}

	public function test_everything_is_restored_when_rendering_throws() {
		$user  = $this->log_in();
		$outer = $this->post( array( 'post_content' => "one\n<!--nextpage-->\ntwo" ) );
		$this->go_to( get_permalink( $outer ) );
		$GLOBALS['post'] = $outer; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		setup_postdata( $outer );
		$before = array( $GLOBALS['wp_query'], $GLOBALS['wp_the_query'], $GLOBALS['post'], $GLOBALS['id'], $GLOBALS['pages'], $GLOBALS['multipage'] );
		$level  = ob_get_level();
		add_shortcode(
			'boom',
			static function () {
				ob_start();
				throw new Error( 'boom' );
			}
		);
		$inner = $this->post( array( 'post_content' => '[boom]' ) );

		try {
			Document::build( $inner );
			$this->fail( 'Nothing was thrown' );
		} catch ( Error $e ) {
			$this->assertSame( 'boom', $e->getMessage() );
		}

		$this->assertSame( $before, array( $GLOBALS['wp_query'], $GLOBALS['wp_the_query'], $GLOBALS['post'], $GLOBALS['id'], $GLOBALS['pages'], $GLOBALS['multipage'] ) );
		$this->assertSame( $user, get_current_user_id() );
		$this->assertSame( $level, ob_get_level() );
	}
}
