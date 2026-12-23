<?php
/**
 * Turns a post into the document the backend indexes.
 *
 * @package WPRAG
 */

namespace WPRAG;

defined( 'ABSPATH' ) || exit;

/**
 * Renders a post as a logged-out visitor of its page would get it.
 */
final class Document {

	/**
	 * The globals that say who is asking and which page is shown. They are put back after rendering.
	 */
	private const CONTEXT = array(
		'_COOKIE',
		'_GET',
		'_POST',
		'_REQUEST',
		'current_screen',
		'wp_query',
		'wp_the_query',
		'post',
		'id',
		'authordata',
		'currentday',
		'currentmonth',
		'page',
		'pages',
		'multipage',
		'more',
		'numpages',
	);

	/**
	 * Builds the document for a post. A post that may not be indexed is never rendered.
	 *
	 * @param \WP_Post $post The post.
	 * @return array|null Null when the post may not be indexed or the wprag_document filter skips it.
	 * @throws \Throwable Whatever a block, shortcode or filter throws.
	 */
	public static function build( \WP_Post $post ): ?array {
		if ( ! Post_Watcher::is_indexable( $post ) ) {
			return null;
		}

		return self::as_visitor( $post, static fn() => self::fields( $post ) );
	}

	/**
	 * Collects the document's fields. Runs as the visitor.
	 *
	 * @param \WP_Post $post The post.
	 */
	private static function fields( \WP_Post $post ): ?array {
		$url      = (string) get_permalink( $post );
		$title    = wp_strip_all_tags( self::utf8( $post->post_title ) );
		$document = array(
			'id'       => (string) $post->ID,
			'action'   => 'upsert',
			// The backend wants a title, and a path says more than nothing.
			'title'    => '' !== $title ? $title : (string) ( wp_parse_url( $url, PHP_URL_PATH ) ?? $url ),
			'url'      => $url,
			'type'     => $post->post_type,
			'language' => get_locale(),
		);

		if ( '0000-00-00 00:00:00' !== $post->post_modified_gmt ) {
			$document['modified'] = str_replace( ' ', 'T', $post->post_modified_gmt ) . 'Z';
		}

		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- A core hook.
		$document['html'] = self::utf8( (string) apply_filters( 'the_content', $post->post_content ) );

		/**
		 * Filters a document before it is sent to the index. It runs as a logged-out visitor.
		 *
		 * @param array    $document The document. Its id and action cannot be changed.
		 * @param \WP_Post $post     The post.
		 */
		$document = apply_filters( 'wprag_document', $document, $post );
		if ( ! is_array( $document ) ) {
			return null;
		}

		return array(
			'id'     => (string) $post->ID,
			'action' => 'upsert',
		) + $document;
	}

	/**
	 * Calls a function with nobody logged in and the post's own page as the main query, then puts
	 * everything back, also when the function throws. What it prints is discarded.
	 *
	 * @param \WP_Post $post   The post whose page is shown.
	 * @param callable $render The function.
	 */
	private static function as_visitor( \WP_Post $post, callable $render ): mixed {
		$user_id  = get_current_user_id();
		$saved    = array_intersect_key( $GLOBALS, array_flip( self::CONTEXT ) );
		$level    = ob_get_level();
		$not_ajax = static fn() => false;

		ob_start();
		add_filter( 'wp_doing_ajax', $not_ajax, PHP_INT_MAX );

		// phpcs:disable WordPress.WP.GlobalVariablesOverride.Prohibited, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Core's globals, put back below.
		try {
			// Holds the login, and the passwords the user has entered for other posts.
			$GLOBALS['_COOKIE'] = array();
			foreach ( array( '_GET', '_POST', '_REQUEST' ) as $name ) {
				$GLOBALS[ $name ] = array();
			}
			wp_set_current_user( 0 );

			// In the admin, is_admin() makes a WP_Query list drafts and private posts too.
			if ( is_admin() ) {
				require_once ABSPATH . 'wp-admin/includes/class-wp-screen.php';
				$GLOBALS['current_screen'] = \WP_Screen::get( 'front' );
			}

			$query = new \WP_Query();
			$query->parse_query(
				'page' === $post->post_type ? array( 'page_id' => $post->ID ) : array(
					'p'         => $post->ID,
					'post_type' => $post->post_type,
				)
			);
			$query->posts             = array( $post );
			$query->post              = $post;
			$query->post_count        = 1;
			$query->found_posts       = 1;
			$query->current_post      = 0;
			$query->in_the_loop       = true;
			$query->queried_object    = $post;
			$query->queried_object_id = $post->ID;

			$GLOBALS['wp_query']     = $query;
			$GLOBALS['wp_the_query'] = $query;
			$GLOBALS['post']         = $post;
			setup_postdata( $post );

			return $render();
		} finally {
			while ( ob_get_level() > $level ) {
				ob_end_clean();
			}
			remove_filter( 'wp_doing_ajax', $not_ajax, PHP_INT_MAX );

			foreach ( self::CONTEXT as $name ) {
				if ( array_key_exists( $name, $saved ) ) {
					$GLOBALS[ $name ] = $saved[ $name ];
				} else {
					unset( $GLOBALS[ $name ] );
				}
			}
			wp_set_current_user( $user_id );
		}//end try
		// phpcs:enable WordPress.WP.GlobalVariablesOverride.Prohibited, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound
	}

	/**
	 * Replaces bytes that are not UTF-8, which JSON cannot hold.
	 *
	 * @param string $text The text.
	 */
	private static function utf8( string $text ): string {
		// Before WordPress 6.9, wp_check_invalid_utf8() loses the whole text over one bad byte.
		return self::not_lost( $text, (string) wp_check_invalid_utf8( function_exists( 'mb_scrub' ) ? mb_scrub( $text, 'UTF-8' ) : $text, true ) );
	}

	/**
	 * Returns cleaned text, unless cleaning lost all of it: an empty page must not replace a real one.
	 *
	 * @param string $text  The text before.
	 * @param string $clean The text after.
	 * @throws \UnexpectedValueException When there is nothing left.
	 */
	private static function not_lost( string $text, string $clean ): string {
		if ( '' === $clean && '' !== $text ) {
			throw new \UnexpectedValueException( 'The text is not UTF-8.' );
		}

		return $clean;
	}
}
