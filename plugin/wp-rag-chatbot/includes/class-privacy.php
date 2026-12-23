<?php
/**
 * The personal data tools: export, erasure and the policy text.
 *
 * @package WPRAG
 */

namespace WPRAG;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Adds leads and their conversations on the backend to WordPress's personal data export and erasure.
 *
 * A conversation that cannot be erased at once is queued in the erasures table and retried daily.
 * After one request finds the backend unreachable, the rest of that page makes no more of them.
 */
final class Privacy {

	private const ID = 'wp-rag-chatbot';

	/**
	 * How many leads one page of the export or erasure handles.
	 */
	private const PAGE_SIZE = 50;

	private const MAX_MESSAGES = 500;

	private const RETRY_LIMIT = 50;

	/**
	 * Hooks the tools, the policy text and the daily retry.
	 */
	public static function register(): void {
		add_filter( 'wp_privacy_personal_data_exporters', array( self::class, 'add_exporter' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( self::class, 'add_eraser' ) );
		add_action( 'admin_init', array( self::class, 'add_policy_content' ) );
		// The event Rest schedules.
		add_action( 'wprag_daily', array( self::class, 'retry_erasures' ) );
	}

	/**
	 * Adds the exporter to core's list.
	 *
	 * @param array $exporters The exporters by id.
	 */
	public static function add_exporter( array $exporters ): array {
		$exporters[ self::ID ] = array(
			'exporter_friendly_name' => 'WP RAG Chatbot',
			'callback'               => array( self::class, 'export' ),
		);

		return $exporters;
	}

	/**
	 * Adds the eraser to core's list.
	 *
	 * @param array $erasers The erasers by id.
	 */
	public static function add_eraser( array $erasers ): array {
		$erasers[ self::ID ] = array(
			'eraser_friendly_name' => 'WP RAG Chatbot',
			'callback'             => array( self::class, 'erase' ),
		);

		return $erasers;
	}

	/**
	 * Exports one page of the leads with an address, and their conversations.
	 *
	 * @param string $email_address As the administrator typed it.
	 * @param int    $page          From 1.
	 * @return array{data: array, done: bool}
	 */
	public static function export( string $email_address, int $page = 1 ): array {
		$ids    = self::leads( $email_address, $page );
		$client = Client::from_options();
		$down   = false;
		$seen   = array();
		$data   = array();

		foreach ( $ids as $id ) {
			$data[] = array(
				'group_id'    => 'wprag-leads',
				'group_label' => __( 'Chatbot leads', 'wp-rag-chatbot' ),
				'item_id'     => 'wprag-lead-' . $id,
				'data'        => array(
					self::row( __( 'Name', 'wp-rag-chatbot' ), esc_html( get_post_meta( $id, '_wprag_name', true ) ) ),
					self::row( __( 'Email', 'wp-rag-chatbot' ), esc_html( get_post_meta( $id, '_wprag_email', true ) ) ),
					self::row( __( 'Page', 'wp-rag-chatbot' ), (string) get_post_meta( $id, '_wprag_page_url', true ) ),
					self::row( __( 'Date (UTC)', 'wp-rag-chatbot' ), (string) get_post_meta( $id, '_wprag_consent_at', true ) ),
					self::row( __( 'Consent', 'wp-rag-chatbot' ), esc_html( get_post_meta( $id, '_wprag_consent_text', true ) ) ),
				),
			);

			$cid = (string) get_post_meta( $id, '_wprag_conversation_id', true );
			if ( ! Passes::is_uuid( $cid ) || isset( $seen[ $cid ] ) ) {
				continue;
			}
			$seen[ $cid ] = true;

			$result = $client;
			if ( $client instanceof Client && ! $down ) {
				$result = $client->get_conversation( $cid );
				$down   = is_wp_error( $result ) && 'wprag_unreachable' === $result->get_error_code();
			} elseif ( $down ) {
				$result = new WP_Error( 'wprag_unreachable' );
			}

			if ( is_wp_error( $result ) ) {
				if ( 'not_found' === $result->get_error_code() ) {
					continue;
				}
				$rows = array( self::row( __( 'Conversation', 'wp-rag-chatbot' ), __( 'The conversation could not be fetched', 'wp-rag-chatbot' ) ) );
			} else {
				$rows = self::message_rows( $result['messages'] ?? null );
			}

			$data[] = array(
				'group_id'    => 'wprag-conversations',
				'group_label' => __( 'Chatbot conversations', 'wp-rag-chatbot' ),
				'item_id'     => 'wprag-conversation-' . $cid,
				'data'        => $rows,
			);
		}//end foreach

		return array(
			'data' => $data,
			'done' => count( $ids ) < self::PAGE_SIZE,
		);
	}

	/**
	 * Erases one page of the leads with an address, and their conversations.
	 *
	 * The page number is not used: what earlier pages handled is gone, so each takes the first leads left.
	 *
	 * @param string $email_address As the administrator typed it.
	 * @param int    $page          From 1.
	 * @return array{items_removed: bool, items_retained: bool, messages: string[], done: bool}
	 */
	public static function erase( string $email_address, int $page = 1 ): array { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- See above.
		$ids      = self::leads( $email_address, 1 );
		$client   = Client::from_options();
		$down     = false;
		$handled  = array();
		$messages = array();
		$removed  = 0;
		$retained = false;

		foreach ( $ids as $id ) {
			$cid = (string) get_post_meta( $id, '_wprag_conversation_id', true );

			// Anything but a UUID names no conversation the backend could have.
			if ( Passes::is_uuid( $cid ) && ! isset( $handled[ $cid ] ) ) {
				$result = $client;
				if ( $client instanceof Client && ! $down ) {
					$result = $client->delete_conversation( $cid );
					$down   = is_wp_error( $result ) && 'wprag_unreachable' === $result->get_error_code();
				} elseif ( $down ) {
					$result = new WP_Error( 'wprag_unreachable' );
				}

				if ( is_wp_error( $result ) && 'not_found' !== $result->get_error_code() ) {
					$retained = true;
					if ( ! self::queue( $cid ) ) {
						// The lead is the only record of the id left, so it stays.
						$messages['failed'] = __( 'A conversation could not be queued for deletion. Please run the erasure again.', 'wp-rag-chatbot' );
						continue;
					}
					$messages['queued'] = __( 'A conversation is queued for deletion on the chat service', 'wp-rag-chatbot' );
				}
				$handled[ $cid ] = true;
			}

			if ( wp_delete_post( $id, true ) ) {
				++$removed;
			} else {
				$retained = true;
			}
		}//end foreach

		return array(
			'items_removed'  => $removed > 0,
			'items_retained' => $retained,
			'messages'       => array_values( $messages ),
			// Without progress, another page would find the same leads again, for ever.
			'done'           => count( $ids ) < self::PAGE_SIZE || 0 === $removed,
		);
	}

	/**
	 * The daily event: erases the queued conversations that are due. A row stays until that succeeds.
	 */
	public static function retry_erasures(): void {
		global $wpdb;

		$client = Client::from_options();
		if ( is_wp_error( $client ) ) {
			return;
		}

		$table = Schema::table( 'erasures' );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery -- The plugin's own queue, which must not be cached.
		$due = $wpdb->get_col(
			$wpdb->prepare( 'SELECT conversation_id FROM %i WHERE next_attempt_at <= %s ORDER BY next_attempt_at LIMIT %d', $table, gmdate( 'Y-m-d H:i:s' ), self::RETRY_LIMIT )
		);

		foreach ( $due as $cid ) {
			$result = $client->delete_conversation( $cid );

			if ( ! is_wp_error( $result ) || 'not_found' === $result->get_error_code() ) {
				$wpdb->delete( $table, array( 'conversation_id' => $cid ) );
				continue;
			}

			// The column holds no more than 255.
			$wpdb->query(
				$wpdb->prepare( 'UPDATE %i SET attempts = LEAST(attempts + 1, 255), next_attempt_at = %s WHERE conversation_id = %s', $table, gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS ), $cid )
			);
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Suggests the text for the site's privacy policy.
	 */
	public static function add_policy_content(): void {
		wp_add_privacy_policy_content( 'WP RAG Chatbot', wp_kses_post( self::policy_content() ) );
	}

	/**
	 * The suggested text.
	 */
	public static function policy_content(): string {
		$paragraphs = array(
			__( 'When you open the chat, a cookie named wprag_vid is set. It lasts 30 days and recognizes your browser in the chat.', 'wp-rag-chatbot' ),
			__( 'Your questions and the answers are stored on the chat service for the retention period set by the operator of this site.', 'wp-rag-chatbot' ),
			__( 'If you leave your name and email address in the chat form, they are stored in this site\'s WordPress database and are not sent to the chat service.', 'wp-rag-chatbot' ),
			__( 'To limit how often the chat can be used, your IP address is used in hashed form and kept for up to two days.', 'wp-rag-chatbot' ),
		);

		return '<p>' . implode( '</p><p>', $paragraphs ) . '</p>';
	}

	/**
	 * One page of the ids of the leads with an address, trashed ones too.
	 *
	 * @param string $email_address In any case.
	 * @param int    $page          From 1.
	 * @return int[]
	 */
	private static function leads( string $email_address, int $page ): array {
		$email = strtolower( trim( $email_address ) );
		if ( '' === $email ) {
			return array();
		}

		return get_posts(
			array(
				'post_type'      => Leads::POST_TYPE,
				// 'any' would leave out the trash.
				'post_status'    => array_values( get_post_stati() ),
				'posts_per_page' => self::PAGE_SIZE,
				'paged'          => max( 1, $page ),
				'orderby'        => 'ID',
				'order'          => 'ASC',
				'fields'         => 'ids',
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Only when an administrator runs a privacy tool.
				'meta_query'     => array(
					array(
						'key'   => '_wprag_email',
						'value' => $email,
					),
				),
			)
		);
	}

	/**
	 * Records a conversation to erase later.
	 *
	 * @param string $cid The conversation's UUID.
	 * @return bool False when it could not be recorded.
	 */
	private static function queue( string $cid ): bool {
		global $wpdb;

		$now = gmdate( 'Y-m-d H:i:s' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- The plugin's own table.
		return false !== $wpdb->query(
			$wpdb->prepare( 'INSERT IGNORE INTO %i (conversation_id, next_attempt_at, created_at) VALUES (%s, %s, %s)', Schema::table( 'erasures' ), $cid, $now, $now )
		);
	}

	/**
	 * A conversation's messages as export rows. Their text was typed by a visitor or written by a model.
	 *
	 * @param mixed $messages The backend's list.
	 */
	private static function message_rows( mixed $messages ): array {
		$messages = is_array( $messages ) ? $messages : array();
		$rows     = array();

		foreach ( array_slice( $messages, 0, self::MAX_MESSAGES ) as $message ) {
			$role = 'user' === ( $message['role'] ?? '' ) ? __( 'Visitor', 'wp-rag-chatbot' ) : __( 'Assistant', 'wp-rag-chatbot' );
			$time = is_string( $message['created_at'] ?? null ) ? $message['created_at'] : '';
			$text = is_string( $message['content'] ?? null ) ? $message['content'] : '';

			$rows[] = self::row( esc_html( $role . ', ' . $time ), esc_html( $text ) );
		}

		if ( count( $messages ) > self::MAX_MESSAGES ) {
			$rows[] = self::row( __( 'Conversation', 'wp-rag-chatbot' ), __( 'Later messages are not included', 'wp-rag-chatbot' ) );
		}

		return $rows;
	}

	/**
	 * One name and value of an export item.
	 *
	 * @param string $name  The label.
	 * @param string $value The value.
	 */
	private static function row( string $name, string $value ): array {
		return array(
			'name'  => $name,
			'value' => $value,
		);
	}
}
