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
