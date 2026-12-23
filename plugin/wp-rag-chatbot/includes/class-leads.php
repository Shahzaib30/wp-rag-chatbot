<?php
/**
 * Leads: the names and email addresses visitors leave.
 *
 * @package WPRAG
 */

namespace WPRAG;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Stores leads as a private post type, lists them in the admin area and exports them as CSV.
 *
 * They are personal data: nothing here reaches a public page, a public endpoint or the backend.
 */
final class Leads {

	public const POST_TYPE = 'wprag_lead';

	private const CAPABILITY = 'manage_options';

	private const EXPORT_ACTION = 'wprag_export_leads';

	/**
	 * How many leads the export reads at a time.
	 */
	private const BATCH = 200;

	private const META_KEYS = array( '_wprag_name', '_wprag_email', '_wprag_page_url', '_wprag_conversation_id', '_wprag_visitor_id', '_wprag_consent_at', '_wprag_consent_text' );

	/**
	 * Registers the hooks.
	 */
	public static function register(): void {
		add_action( 'init', array( self::class, 'register_post_type' ) );
		// After the plugin's own menu entry, which this one goes under.
		add_action( 'admin_menu', array( self::class, 'register_menu' ), 11 );
		add_filter( 'parent_file', array( self::class, 'highlight_menu' ) );
		add_filter( 'manage_' . self::POST_TYPE . '_posts_columns', array( self::class, 'columns' ) );
		add_filter( 'list_table_primary_column', array( self::class, 'primary_column' ), 10, 2 );
		add_filter( 'bulk_actions-edit-' . self::POST_TYPE, array( self::class, 'bulk_actions' ) );
		add_filter( 'map_meta_cap', array( self::class, 'forbid_editing' ), 10, 4 );
		add_action( 'manage_' . self::POST_TYPE . '_posts_custom_column', array( self::class, 'render_column' ), 10, 2 );
		add_action( 'manage_posts_extra_tablenav', array( self::class, 'render_export_button' ) );
		add_action( 'admin_post_' . self::EXPORT_ACTION, array( self::class, 'handle_export' ) );
	}

	/**
	 * Registers the post type and its meta.
	 */
	public static function register_post_type(): void {
		register_post_type(
			self::POST_TYPE,
			array(
				'labels'              => array(
					'name'          => __( 'Leads', 'wp-rag-chatbot' ),
					'singular_name' => __( 'Lead', 'wp-rag-chatbot' ),
					'edit_item'     => __( 'Lead', 'wp-rag-chatbot' ),
					'search_items'  => __( 'Search leads', 'wp-rag-chatbot' ),
					'not_found'     => __( 'No leads found.', 'wp-rag-chatbot' ),
				),
				'public'              => false,
				'publicly_queryable'  => false,
				'exclude_from_search' => true,
				'show_ui'             => true,
				// Added by register_menu(): core would add it before the parent exists, and take over the parent's link.
				'show_in_menu'        => false,
				'show_in_nav_menus'   => false,
				'show_in_admin_bar'   => false,
				'show_in_rest'        => false,
				'has_archive'         => false,
				'rewrite'             => false,
				'query_var'           => false,
				// The CSV and the privacy tools are the ways out, not Tools > Export.
				'can_export'          => false,
				'delete_with_user'    => false,
				'supports'            => array( 'title' ),
				'capability_type'     => self::POST_TYPE,
				'map_meta_cap'        => true,
				'capabilities'        => array(
					'create_posts' => 'do_not_allow',
				) + array_fill_keys(
					array( 'read', 'edit_posts', 'edit_others_posts', 'edit_private_posts', 'edit_published_posts', 'publish_posts', 'read_private_posts', 'delete_posts', 'delete_others_posts', 'delete_private_posts', 'delete_published_posts' ),
					self::CAPABILITY
				),
			)
		);

		foreach ( self::META_KEYS as $key ) {
			register_post_meta(
				self::POST_TYPE,
				$key,
				array(
					'type'         => 'string',
					'single'       => true,
					'show_in_rest' => false,
				)
			);
		}
	}

	/**
	 * Checks what a visitor sent and returns it as it is stored.
	 *
	 * @param array $fields name, email, consent, page_url, cid and visitor_id.
	 * @return array|WP_Error The same keys, cleaned; or an error naming the field that is wrong.
	 */
	public static function validate( array $fields ): array|WP_Error {
		if ( true !== ( $fields['consent'] ?? null ) ) {
			return self::invalid( 'consent' );
		}

		$name = is_string( $fields['name'] ?? null ) ? sanitize_text_field( $fields['name'] ) : '';
		if ( '' === $name || mb_strlen( $name, 'UTF-8' ) > 100 ) {
			return self::invalid( 'name' );
		}

		$email = is_string( $fields['email'] ?? null ) ? strtolower( trim( $fields['email'] ) ) : '';
		if ( strlen( $email ) > 254 || ! is_email( $email ) ) {
			return self::invalid( 'email' );
		}

		$cid = $fields['cid'] ?? '';
		if ( ! is_string( $cid ) || ( '' !== $cid && ! Passes::is_uuid( $cid ) ) ) {
			return self::invalid( 'cid' );
		}

		$vid = $fields['visitor_id'] ?? '';

		return array(
			'name'       => $name,
			'email'      => $email,
			'consent'    => true,
			'page_url'   => self::own_url( $fields['page_url'] ?? '' ),
			'cid'        => strtolower( $cid ),
			'visitor_id' => is_string( $vid ) && Passes::is_uuid( $vid ) ? strtolower( $vid ) : '',
		);
	}

	/**
	 * Stores a lead. The same address in the same conversation within a day updates the lead there is.
	 *
	 * @param array $fields As validate() takes them.
	 * @return int|WP_Error The lead's post id.
	 */
	public static function create( array $fields ): int|WP_Error {
		$lead = self::validate( $fields );
		if ( is_wp_error( $lead ) ) {
			return $lead;
		}

		$meta = array(
			'_wprag_name'            => $lead['name'],
			'_wprag_email'           => $lead['email'],
			'_wprag_page_url'        => $lead['page_url'],
			'_wprag_conversation_id' => $lead['cid'],
			'_wprag_visitor_id'      => $lead['visitor_id'],
			'_wprag_consent_at'      => gmdate( 'Y-m-d\TH:i:s\Z' ),
			// What was agreed to, as the form showed it.
			'_wprag_consent_text'    => wp_specialchars_decode( Options::get( 'lead_consent_text' ), ENT_QUOTES ),
		);

		$existing = self::recent( $lead );
		if ( null !== $existing ) {
			foreach ( $meta as $key => $value ) {
				// False also means "unchanged", so what is stored decides.
				if ( ! update_post_meta( $existing, $key, wp_slash( $value ) ) && get_post_meta( $existing, $key, true ) !== $value ) {
					return new WP_Error( 'wprag_storage_failed', __( 'Your details could not be saved. Please try again.', 'wp-rag-chatbot' ), array( 'status' => 500 ) );
				}
			}

			return $existing;
		}

		return wp_insert_post(
			wp_slash(
				array(
					'post_type'   => self::POST_TYPE,
					'post_status' => 'private',
					'post_author' => 0,
					'post_title'  => $lead['email'],
					// Else the slug would be made from the title, and hold the address.
					'post_name'   => wp_generate_uuid4(),
					'meta_input'  => $meta,
				)
			),
			true
		);
	}

	/**
	 * Adds "Leads" under the plugin's menu.
	 */
	public static function register_menu(): void {
		$title = __( 'Leads', 'wp-rag-chatbot' );

		add_submenu_page( 'wprag', $title, $title, self::CAPABILITY, 'edit.php?post_type=' . self::POST_TYPE );
	}

	/**
	 * Keeps the plugin's menu open on the lead screens.
	 *
	 * @param string $parent_file The menu WordPress would open.
	 */
	public static function highlight_menu( $parent_file ) {
		return 'edit.php?post_type=' . self::POST_TYPE === $parent_file ? 'wprag' : $parent_file;
	}

	/**
	 * Makes leads read-only: they record what a visitor sent and agreed to. Listing and deleting stay.
	 *
	 * @param string[] $caps    What is needed so far.
	 * @param string   $cap     The capability asked about.
	 * @param int      $user_id The user.
	 * @param array    $args    The post's id comes first.
	 */
	public static function forbid_editing( array $caps, string $cap, int $user_id, array $args ): array {
		return 'edit_post' === $cap && isset( $args[0] ) && self::POST_TYPE === get_post_type( $args[0] ) ? array( 'do_not_allow' ) : $caps;
	}

	/**
	 * Leaves out the bulk edit, which would be refused.
	 *
	 * @param array $actions The bulk actions.
	 */
	public static function bulk_actions( array $actions ): array {
		unset( $actions['edit'] );

		return $actions;
	}

	/**
	 * Puts the row's actions under the email address.
	 *
	 * @param string $column    The primary column.
	 * @param string $screen_id The list's screen.
	 */
	public static function primary_column( $column, $screen_id ) {
		return 'edit-' . self::POST_TYPE === $screen_id ? 'wprag_email' : $column;
	}

	/**
	 * The list's columns, filled from the meta.
	 *
	 * @param array $columns The default columns.
	 */
	public static function columns( array $columns ): array {
		return array(
			'cb'          => $columns['cb'] ?? '',
			'wprag_name'  => __( 'Name', 'wp-rag-chatbot' ),
			'wprag_email' => __( 'Email', 'wp-rag-chatbot' ),
			'wprag_page'  => __( 'Page', 'wp-rag-chatbot' ),
			'date'        => __( 'Date', 'wp-rag-chatbot' ),
		);
	}

	/**
	 * Draws one cell of the list.
	 *
	 * @param string $column  The column.
	 * @param int    $post_id The lead.
	 */
	public static function render_column( string $column, int $post_id ): void {
		if ( 'wprag_name' === $column ) {
			echo esc_html( get_post_meta( $post_id, '_wprag_name', true ) );
		} elseif ( 'wprag_email' === $column ) {
			echo esc_html( get_post_meta( $post_id, '_wprag_email', true ) );
		} elseif ( 'wprag_page' === $column ) {
			$url = get_post_meta( $post_id, '_wprag_page_url', true );
			if ( '' !== $url ) {
				echo '<a href="' . esc_url( $url ) . '">' . esc_html( $url ) . '</a>';
			}
		}
	}

	/**
	 * Draws the export button above the list of leads.
	 *
	 * @param string $which top or bottom.
	 */
	public static function render_export_button( string $which ): void {
		$screen = get_current_screen();
		if ( 'top' !== $which || null === $screen || 'edit-' . self::POST_TYPE !== $screen->id || ! current_user_can( self::CAPABILITY ) ) {
			return;
		}

		// A link, not a form: the list table is already inside one.
		$url = wp_nonce_url( add_query_arg( 'action', self::EXPORT_ACTION, admin_url( 'admin-post.php' ) ), self::EXPORT_ACTION );

		echo '<div class="alignleft actions"><a class="button" href="' . esc_url( $url ) . '">' . esc_html__( 'Export CSV', 'wp-rag-chatbot' ) . '</a></div>';
	}

	/**
	 * Answers the export button.
	 */
	public static function handle_export(): void {
		self::export();
		exit;
	}

	/**
	 * Sends the CSV file. Dies when the request is not allowed.
	 */
	public static function export(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You are not allowed to export leads.', 'wp-rag-chatbot' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::EXPORT_ACTION );

		if ( ! headers_sent() ) {
			nocache_headers();
			header( 'Content-Type: text/csv; charset=utf-8' );
			header( 'Content-Disposition: attachment; filename="wprag-leads-' . gmdate( 'Y-m-d' ) . '.csv"' );
		}

		// phpcs:disable WordPress.WP.AlternativeFunctions -- A stream to the browser, not a file.
		$output = fopen( 'php://output', 'w' );
		// The byte order mark tells spreadsheets the file is UTF-8.
		fwrite( $output, "\xEF\xBB\xBF" );
		foreach ( self::csv_rows() as $row ) {
			fputcsv( $output, $row, ',', '"', '' );
		}
		fclose( $output );
		// phpcs:enable WordPress.WP.AlternativeFunctions
	}

	/**
	 * The export's rows, the header first, oldest lead first. Every cell has been through csv_cell().
	 */
	public static function csv_rows(): iterable {
		yield array_map(
			array( self::class, 'csv_cell' ),
			array(
				__( 'Name', 'wp-rag-chatbot' ),
				__( 'Email', 'wp-rag-chatbot' ),
				__( 'Page', 'wp-rag-chatbot' ),
				__( 'Conversation', 'wp-rag-chatbot' ),
				__( 'Date (UTC)', 'wp-rag-chatbot' ),
				__( 'Consent', 'wp-rag-chatbot' ),
			)
		);

		$page = 1;
		do {
			$ids = get_posts(
				array(
					'post_type'      => self::POST_TYPE,
					'post_status'    => 'any',
					'posts_per_page' => self::BATCH,
					'paged'          => $page++,
					'orderby'        => 'ID',
					'order'          => 'ASC',
					'fields'         => 'ids',
				)
			);
			update_meta_cache( 'post', $ids );
			$count = count( $ids );

			foreach ( $ids as $id ) {
				$row = array();
				foreach ( array( '_wprag_name', '_wprag_email', '_wprag_page_url', '_wprag_conversation_id', '_wprag_consent_at', '_wprag_consent_text' ) as $key ) {
					$value = (string) get_post_meta( $id, $key, true );
					if ( '_wprag_name' === $key ) {
						$value = str_replace( array( "\t", "\r", "\n" ), ' ', $value );
					}
					$row[] = self::csv_cell( $value );
				}

				yield $row;

				// So that memory does not grow with the number of leads.
				wp_cache_delete( $id, 'post_meta' );
			}
		} while ( self::BATCH === $count );
	}

	/**
	 * Keeps a spreadsheet from reading a cell, or a piece of one, as a formula. Where the list separator
	 * is a semicolon, a spreadsheet splits at one inside a cell that fputcsv() did not quote.
	 *
	 * @param string $value The cell.
	 */
	public static function csv_cell( string $value ): string {
		$value = (string) preg_replace( '/(?<=[;\t\r\n])(?="*[=+\-@])/', "'", $value );

		return '' !== $value && str_contains( "=+-@\t\r", $value[0] ) ? "'" . $value : $value;
	}

	/**
	 * The lead this one repeats, if there is one. Without a conversation, only the same visitor's lead counts,
	 * so that knowing an address is not enough to change what is stored for it.
	 *
	 * @param array $lead The validated fields.
	 */
	private static function recent( array $lead ): ?int {
		$same = array(
			array(
				'key'   => '_wprag_email',
				'value' => $lead['email'],
			),
			array(
				'key'   => '_wprag_conversation_id',
				'value' => $lead['cid'],
			),
		);
		if ( '' === $lead['cid'] ) {
			$same[] = array(
				'key'   => '_wprag_visitor_id',
				'value' => $lead['visitor_id'],
			);
		}

		$ids = get_posts(
			array(
				'post_type'      => self::POST_TYPE,
				'post_status'    => 'any',
				'posts_per_page' => 1,
				'fields'         => 'ids',
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Once per lead sent, which is rate limited.
				'meta_query'     => $same,
				'date_query'     => array(
					array(
						'column' => 'post_date_gmt',
						'after'  => gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS ),
					),
				),
			)
		);

		return $ids ? $ids[0] : null;
	}

	/**
	 * The address if it is a page of this site, else nothing.
	 *
	 * @param mixed $url What the visitor's browser sent.
	 */
	private static function own_url( mixed $url ): string {
		if ( ! is_string( $url ) || strlen( $url ) > 2000 ) {
			return '';
		}

		// Checked after cleaning: that is what gets stored.
		$url  = esc_url_raw( $url, array( 'http', 'https' ) );
		$host = wp_parse_url( $url, PHP_URL_HOST );
		$own  = wp_parse_url( home_url(), PHP_URL_HOST );

		return is_string( $host ) && is_string( $own ) && wp_parse_url( $url, PHP_URL_SCHEME ) && 0 === strcasecmp( $host, $own ) ? $url : '';
	}

	/**
	 * The error for a field that is wrong.
	 *
	 * @param string $field The field.
	 */
	private static function invalid( string $field ): WP_Error {
		return new WP_Error(
			'wprag_bad_request',
			__( 'The request is not valid.', 'wp-rag-chatbot' ),
			array(
				'status' => 400,
				'field'  => $field,
			)
		);
	}
}
