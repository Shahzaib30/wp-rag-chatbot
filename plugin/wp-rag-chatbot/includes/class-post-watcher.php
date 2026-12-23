<?php
/**
 * Keeps the queue in step with the site's posts.
 *
 * @package WPRAG
 */

namespace WPRAG;

defined( 'ABSPATH' ) || exit;

/**
 * Queues posts as they are saved and removed. It only writes to the queue: nothing is rendered or sent.
 */
final class Post_Watcher {

	/**
	 * Registers the hooks.
	 */
	public static function register(): void {
		// Fires after terms and meta are saved too.
		add_action( 'wp_after_insert_post', array( self::class, 'sync' ) );
		// The hook above is skipped when a caller defers it and then gives up, as the REST API does when
		// terms or meta are refused. These two run inside the save, and only ever queue deletes.
		add_action( 'post_updated', array( self::class, 'withdraw' ) );
		// Runs before core can return early (a missing page template), and for wp_publish_post() and set_post_type().
		add_action( 'clean_post_cache', array( self::class, 'withdraw' ) );
		add_action( 'trashed_post', array( self::class, 'remove' ) );
		add_action( 'deleted_post', array( self::class, 'remove' ) );
		// The first save of the settings adds the option instead of updating it.
		add_action( 'add_option_' . Options::OPTION, array( self::class, 'settings_added' ), 10, 2 );
		add_action( 'update_option_' . Options::OPTION, array( self::class, 'settings_changed' ), 10, 2 );
	}

	/**
	 * The post types that may be indexed at all.
	 *
	 * @return string[]
	 */
	public static function public_types(): array {
		return array_values( array_diff( get_post_types( array( 'public' => true ) ), array( 'attachment' ) ) );
	}

	/**
	 * Whether a post may be in the index: published, without a password, and of a selected public type.
	 *
	 * @param \WP_Post $post The post.
	 */
	public static function is_indexable( \WP_Post $post ): bool {
		return 'publish' === $post->post_status
			&& '' === $post->post_password
			&& in_array( $post->post_type, (array) Options::get( 'post_types' ), true )
			&& in_array( $post->post_type, self::public_types(), true )
			&& ! wp_is_post_revision( $post )
			&& ! wp_is_post_autosave( $post );
	}

	/**
	 * Queues what a saved post now calls for.
	 *
	 * @param int $post_id The post.
	 */
	public static function sync( int $post_id ): void {
		if ( wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) {
			return;
		}

		$post = get_post( $post_id );
		if ( $post && self::is_indexable( $post ) ) {
			Queue::enqueue( $post_id, 'upsert' );
		} else {
			self::remove( $post_id );
		}
	}

	/**
	 * Queues a delete for a post the queue knows. The post itself may be gone already.
	 *
	 * @param int $post_id The post.
	 */
	public static function remove( int $post_id ): void {
		global $wpdb;

		// An unknown delete is harmless, so a queue that cannot be read gets one too.
		if ( Queue::has( $post_id ) || '' !== $wpdb->last_error ) {
			Queue::enqueue( $post_id, 'delete' );
		}
	}

	/**
	 * Queues a delete when an upsert is queued or sent for a post that may no longer be indexed. It runs
	 * often, so a delete already queued is left to wait out its retries.
	 *
	 * @param int $post_id The post.
	 */
	public static function withdraw( int $post_id ): void {
		global $wpdb;

		$post = get_post( $post_id );
		if ( $post && self::is_indexable( $post ) ) {
			return;
		}

		if ( 'upsert' === Queue::action( $post_id ) || '' !== $wpdb->last_error ) {
			Queue::enqueue( $post_id, 'delete' );
		}
	}

	/**
	 * Handles the first save of the settings, when the defaults were in force until now.
	 *
	 * @param string $option The option's name.
	 * @param mixed  $value  The saved settings.
	 */
	public static function settings_added( string $option, mixed $value ): void {
		self::settings_changed( Options::defaults(), $value );
	}

	/**
	 * Queues deletes for the posts of types that are no longer selected.
	 *
	 * @param mixed $old_value The settings before.
	 * @param mixed $value     The settings now.
	 */
	public static function settings_changed( mixed $old_value, mixed $value ): void {
		Queue::delete_types( array_values( array_diff( self::selected( $old_value ), self::selected( $value ) ) ) );
	}

	/**
	 * The post types a stored settings value selects.
	 *
	 * @param mixed $settings The option's value.
	 */
	private static function selected( mixed $settings ): array {
		return (array) ( $settings['post_types'] ?? Options::defaults()['post_types'] );
	}
}
