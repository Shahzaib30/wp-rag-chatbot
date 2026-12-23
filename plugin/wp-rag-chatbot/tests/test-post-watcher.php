<?php

// Tests read the real rows; caching would hide what is being checked.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

use WPRAG\Options;
use WPRAG\Post_Watcher;
use WPRAG\Queue;
use WPRAG\Schema;

class WPRAG_Post_Watcher_Test extends WPRAG_TestCase {

	private function row( int $id ): ?object {
		global $wpdb;

		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE post_id = %d', Schema::table( 'queue' ), $id ) );
	}

	private function publish( array $args = array() ): int {
		return self::factory()->post->create( $args );
	}

	private function update( int $id, array $args ): void {
		wp_update_post( array( 'ID' => $id ) + $args );
	}

	public function test_hooks_are_registered() {
		$this->assertNotFalse( has_action( 'wp_after_insert_post', array( Post_Watcher::class, 'sync' ) ) );
		$this->assertNotFalse( has_action( 'trashed_post', array( Post_Watcher::class, 'remove' ) ) );
		$this->assertNotFalse( has_action( 'deleted_post', array( Post_Watcher::class, 'remove' ) ) );
	}

	public function test_saving_a_published_page_queues_an_upsert_and_makes_no_http_request() {
		add_filter(
			'pre_http_request',
			function () {
				$this->fail( 'HTTP during save' );
			}
		);

		$id = $this->publish( array( 'post_type' => 'page' ) );

		$this->assertSame( 'upsert', $this->row( $id )->action );
	}

	public function test_saving_does_not_render_the_content() {
		add_filter(
			'the_content',
			function () {
				$this->fail( 'Rendered during save' );
			}
		);

		$id = $this->publish( array( 'post_content' => '<!-- wp:paragraph --><p>Hi</p><!-- /wp:paragraph -->' ) );

		$this->assertSame( 'upsert', $this->row( $id )->action );
	}

	public function test_a_pending_upsert_becomes_a_delete_when_a_password_is_set() {
		$id = $this->publish();

		$this->update( $id, array( 'post_password' => 'secret' ) );

		$this->assertSame( 'delete', $this->row( $id )->action );
		$this->assertSame( 'pending', $this->row( $id )->status );
	}

	public function test_a_later_save_queues_an_upsert_only_when_indexable_again() {
		$id = $this->publish();
		$this->update( $id, array( 'post_status' => 'private' ) );

		$this->update( $id, array( 'post_title' => 'Still private' ) );
		$this->assertSame( 'delete', $this->row( $id )->action );

		$this->update( $id, array( 'post_status' => 'publish' ) );
		$this->assertSame( 'upsert', $this->row( $id )->action );
	}

	public function test_private_draft_and_trashed_posts_are_deleted_if_known_and_ignored_if_not() {
		foreach ( array( 'private', 'draft', 'pending', 'future', 'trash' ) as $status ) {
			$args = array( 'post_status' => $status );
			if ( 'future' === $status ) {
				$args['post_date']     = '2099-01-01 00:00:00';
				$args['post_date_gmt'] = '2099-01-01 00:00:00';
			}

			$unknown = $this->publish( $args );
			$this->assertNull( $this->row( $unknown ), $status );

			$known = $this->publish();
			// A sent row, as for a post the backend holds.
			Queue::mark_sent( Queue::due( 100 ) );
			if ( 'trash' === $status ) {
				wp_trash_post( $known );
			} else {
				$this->update( $known, $args + array( 'edit_date' => true ) );
			}
			$this->assertSame( $status, get_post_status( $known ) );
			$this->assertSame( 'delete', $this->row( $known )->action, $status );
			$this->assertSame( 'pending', $this->row( $known )->status, $status );
		}
	}

	public function test_trashing_and_deleting_an_unknown_post_queues_nothing() {
		$id = $this->publish( array( 'post_status' => 'draft' ) );

		wp_trash_post( $id );
		wp_delete_post( $id, true );

		$this->assertNull( $this->row( $id ) );
	}

	public function test_deleting_a_post_outright_queues_a_delete() {
		$id = $this->publish();

		wp_delete_post( $id, true );

		$this->assertSame( 'delete', $this->row( $id )->action );
	}

	public function test_trashed_post_queues_a_delete_without_the_save_hook() {
		$id = $this->publish();
		remove_action( 'wp_after_insert_post', array( Post_Watcher::class, 'sync' ) );

		wp_trash_post( $id );

		$this->assertSame( 'delete', $this->row( $id )->action );
	}

	private function sent_post( array $args = array() ): int {
		$id = $this->publish( $args );
		Queue::mark_sent( Queue::due( 100 ) );

		return $id;
	}

	public function test_an_update_with_deferred_after_hooks_queues_a_delete() {
		$id = $this->sent_post();

		wp_update_post(
			array(
				'ID'          => $id,
				'post_status' => 'private',
			),
			false,
			false
		);

		$this->assertSame( 'delete', $this->row( $id )->action );
		$this->assertSame( 'pending', $this->row( $id )->status );
	}

	public function test_an_update_with_deferred_after_hooks_queues_no_upsert() {
		$id = $this->publish( array( 'post_status' => 'draft' ) );

		wp_update_post(
			array(
				'ID'          => $id,
				'post_status' => 'publish',
			),
			false,
			false
		);

		$this->assertNull( $this->row( $id ) );
	}

	public function test_a_rest_update_that_fails_after_saving_queues_a_delete() {
		register_post_meta(
			'post',
			'wprag_locked',
			array(
				'type'          => 'string',
				'single'        => true,
				'show_in_rest'  => true,
				'auth_callback' => '__return_false',
			)
		);
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$id = $this->sent_post();

		$request = new WP_REST_Request( 'POST', "/wp/v2/posts/$id" );
		$request->set_param( 'status', 'private' );
		$request->set_param( 'meta', array( 'wprag_locked' => 'x' ) );
		$response = rest_get_server()->dispatch( $request );
		unregister_post_meta( 'post', 'wprag_locked' );

		$this->assertTrue( $response->is_error() );
		$this->assertSame( 'private', get_post_status( $id ) );
		$this->assertSame( 'delete', $this->row( $id )->action );
	}

	public function test_an_update_that_errors_on_a_missing_page_template_queues_a_delete() {
		$id = $this->sent_post( array( 'post_type' => 'page' ) );
		// As after a theme switch. Core saves the row, then returns before its update hooks.
		update_post_meta( $id, '_wp_page_template', 'gone.php' );

		$result = wp_update_post(
			array(
				'ID'            => $id,
				'post_password' => 'secret',
			),
			true
		);

		$this->assertWPError( $result );
		$this->assertSame( 'delete', $this->row( $id )->action );
	}

	public function test_a_queued_delete_is_not_queued_again_by_cache_cleaning() {
		$id = $this->sent_post();
		$this->update( $id, array( 'post_status' => 'draft' ) );
		$version = $this->row( $id )->version;

		clean_post_cache( $id );

		$this->assertSame( $version, $this->row( $id )->version );
	}

	public function test_a_delete_is_queued_when_the_queue_cannot_be_read() {
		global $wpdb;
		$id    = $this->publish( array( 'post_status' => 'draft' ) );
		$break = static function ( $query ) {
			return str_starts_with( $query, 'SELECT' ) && str_contains( $query, 'wprag_queue' ) ? 'SELECT broken FROM' : $query;
		};

		foreach ( array( 'remove', 'withdraw' ) as $method ) {
			Queue::forget_all();
			$suppressed = $wpdb->suppress_errors( true );
			add_filter( 'query', $break );
			Post_Watcher::$method( $id );
			remove_filter( 'query', $break );
			$wpdb->suppress_errors( $suppressed );

			$this->assertSame( 'delete', $this->row( $id )->action, $method );
		}
	}

	public function test_activation_reconciles_the_queue() {
		global $wpdb;
		$id = $this->sent_post();
		$wpdb->update( $wpdb->posts, array( 'post_status' => 'draft' ), array( 'ID' => $id ) );
		wp_cache_delete( $id, 'posts' );

		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core's activation hook.
		do_action( 'activate_' . plugin_basename( WPRAG_FILE ) );

		$this->assertSame( 'delete', $this->row( $id )->action );
	}

	public function test_is_indexable() {
		$post = get_post( $this->publish() );
		$this->assertTrue( Post_Watcher::is_indexable( $post ) );

		register_post_type( 'wprag_hidden', array( 'public' => false ) );
		// A stale or tampered option that names types which may never be indexed.
		update_option( Options::OPTION, array( 'post_types' => array( 'post', 'attachment', 'wprag_hidden' ) ) );
		foreach ( array( 'attachment', 'wprag_hidden' ) as $type ) {
			$other              = get_post(
				$this->publish(
					array(
						'post_type'   => $type,
						'post_status' => 'publish',
					)
				)
			);
			$other->post_status = 'publish';
			$this->assertFalse( Post_Watcher::is_indexable( $other ), $type );
		}
		unregister_post_type( 'wprag_hidden' );

		$revision = get_post( wp_save_post_revision( $post->ID ) ?? 0 );
		if ( null === $revision ) {
			$revision = get_post( _wp_put_post_revision( $post ) );
		}
		$this->assertFalse( Post_Watcher::is_indexable( $revision ) );
	}

	public function test_revisions_and_unselected_types_are_ignored() {
		update_option( Options::OPTION, array( 'post_types' => array( 'post', 'revision' ) ) );
		$page = $this->publish( array( 'post_type' => 'page' ) );
		$this->assertNull( $this->row( $page ) );

		$id       = $this->publish();
		$revision = _wp_put_post_revision( get_post( $id ) );
		$autosave = _wp_put_post_revision( get_post( $id ), true );
		Post_Watcher::sync( $revision );
		Post_Watcher::sync( $autosave );

		$this->assertNull( $this->row( $revision ) );
		$this->assertNull( $this->row( $autosave ) );
		$this->assertSame( 'upsert', $this->row( $id )->action );
	}

	public function test_deselecting_a_post_type_queues_deletes_for_its_posts() {
		// The first save adds the option, later ones update it: both must be noticed.
		foreach ( array( 'first save', 'later save' ) as $case ) {
			if ( 'first save' === $case ) {
				delete_option( Options::OPTION );
			} else {
				Options::update( array( 'post_types' => array( 'page', 'post' ) ) );
			}
			$page  = $this->publish( array( 'post_type' => 'page' ) );
			$post  = $this->publish();
			$other = $this->publish();
			Queue::mark_sent( Queue::due( 100 ) );
			$version = $this->row( $page )->version;

			Options::update( array( 'post_types' => array( 'page' ) ) );

			foreach ( array( $post, $other ) as $id ) {
				$this->assertSame( 'delete', $this->row( $id )->action, $case );
				$this->assertSame( 'pending', $this->row( $id )->status, $case );
			}
			$this->assertSame( 'sent', $this->row( $page )->status, $case );
			$this->assertSame( $version, $this->row( $page )->version, $case );
		}
	}

	public function test_selecting_a_post_type_queues_nothing() {
		Options::update( array( 'post_types' => array() ) );
		$id = $this->publish();

		Options::update( array( 'post_types' => array( 'post' ) ) );

		$this->assertNull( $this->row( $id ) );
	}
}
