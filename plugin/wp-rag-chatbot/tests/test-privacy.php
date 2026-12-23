<?php
/**
 * Tests of the personal data tools and the erasure retry.
 *
 * @package WPRAG
 */

use WPRAG\Leads;
use WPRAG\Options;
use WPRAG\Privacy;
use WPRAG\Schema;

// The erasures table is read directly to check what is queued, and the filters applied are core's.
// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.NamingConventions.PrefixAllGlobals

class WPRAG_Privacy_Test extends WPRAG_TestCase {

	private const CID   = '44444444-4444-4444-8444-444444444444';
	private const OTHER = '55555555-5555-4555-8555-555555555555';
	private const EMAIL = 'anna@example.com';

	private array $requests = array();

	/** @var callable Takes the method and URL, returns a response. */
	private $backend;

	public function set_up() {
		parent::set_up();

		Options::set_api_key( 'wprag_0123456789ab_' . str_repeat( 'ab', 32 ) );
		Options::update( array( 'backend_url' => 'https://api.example.test' ) );
		Leads::register_post_type();

		$this->requests = array();
		$this->backend  = fn() => $this->response( 204 );
		add_filter(
			'pre_http_request',
			function ( $pre, $args, $url ) {
				$this->requests[] = $args['method'] . ' ' . $url;

				return ( $this->backend )( $args['method'], $url );
			},
			10,
			3
		);
	}

	private function response( int $status, ?array $body = null ): array {
		return array(
			'response' => array( 'code' => $status ),
			'body'     => null === $body ? '' : wp_json_encode( $body ),
		);
	}

	private function down(): void {
		$this->backend = static fn() => new WP_Error( 'http_request_failed', 'Down.' );
	}

	private function lead( string $cid = self::CID, string $email = self::EMAIL ): int {
		return Leads::create(
			array(
				'name'     => 'Anna',
				'email'    => $email,
				'consent'  => true,
				'page_url' => home_url( '/pricing/' ),
				'cid'      => $cid,
			)
		);
	}

	private function conversation( array $messages ): void {
		$this->backend = fn() => $this->response(
			200,
			array(
				'id'       => self::CID,
				'messages' => $messages,
			)
		);
	}

	/** The export's items of one group, each as a list of "name=value" lines. */
	private function group( array $export, string $group ): array {
		$items = array();
		foreach ( $export['data'] as $item ) {
			if ( $group === $item['group_label'] ) {
				$items[] = implode( "\n", array_map( static fn( $row ) => $row['name'] . '=' . $row['value'], $item['data'] ) );
			}
		}

		return $items;
	}

	private function queued(): array {
		global $wpdb;

		return $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY conversation_id', Schema::table( 'erasures' ) ), ARRAY_A );
	}

	private function queue( string $cid, string $due = '2020-01-01 00:00:00' ): void {
		global $wpdb;

		$wpdb->insert(
			Schema::table( 'erasures' ),
			array(
				'conversation_id' => $cid,
				'next_attempt_at' => $due,
				'created_at'      => $due,
			)
		);
	}

	public function test_hooks_are_registered() {
		$exporters = apply_filters( 'wp_privacy_personal_data_exporters', array() );
		$erasers   = apply_filters( 'wp_privacy_personal_data_erasers', array() );

		$this->assertSame( 'WP RAG Chatbot', $exporters['wp-rag-chatbot']['exporter_friendly_name'] );
		$this->assertSame( array( Privacy::class, 'export' ), $exporters['wp-rag-chatbot']['callback'] );
		$this->assertSame( array( Privacy::class, 'erase' ), $erasers['wp-rag-chatbot']['callback'] );
		$this->assertNotFalse( has_action( 'wprag_daily', array( Privacy::class, 'retry_erasures' ) ) );
		$this->assertNotFalse( has_action( 'admin_init', array( Privacy::class, 'add_policy_content' ) ) );
	}

	public function test_policy_text_names_what_is_stored() {
		$text = Privacy::policy_content();

		foreach ( array( 'wprag_vid', '30 days', 'chat service', 'retention period', 'WordPress', 'hashed', 'two days' ) as $part ) {
			$this->assertStringContainsString( $part, $text );
		}
	}

	public function test_export_returns_the_lead_and_the_messages() {
		$this->lead();
		$this->lead( self::OTHER, 'someone@example.com' );
		$this->conversation(
			array(
				array(
					'role'       => 'user',
					'content'    => 'Is <script>x</script> safe?',
					'created_at' => '2026-12-23T15:01:38+00:00',
				),
				array(
					'role'       => 'assistant',
					'content'    => 'Yes.',
					'created_at' => '2026-12-23T15:01:39+00:00',
				),
			)
		);

		$export = Privacy::export( ' Anna@Example.COM ' );

		$this->assertTrue( $export['done'] );
		$leads = $this->group( $export, 'Chatbot leads' );
		$this->assertCount( 1, $leads );
		$this->assertStringContainsString( 'Name=Anna', $leads[0] );
		$this->assertStringContainsString( 'Email=anna@example.com', $leads[0] );
		$this->assertStringContainsString( 'Page=' . home_url( '/pricing/' ), $leads[0] );
		$this->assertStringContainsString( 'Date (UTC)=', $leads[0] );

		$this->assertSame(
			array( "Visitor, 2026-12-23T15:01:38+00:00=Is &lt;script&gt;x&lt;/script&gt; safe?\nAssistant, 2026-12-23T15:01:39+00:00=Yes." ),
			$this->group( $export, 'Chatbot conversations' )
		);
		$this->assertSame( array( 'GET https://api.example.test/v1/conversations/' . self::CID ), $this->requests );
	}

	public function test_export_caps_a_conversation() {
		$this->lead();
		$this->conversation(
			array_fill(
				0,
				502,
				array(
					'role'       => 'user',
					'content'    => 'Hi',
					'created_at' => 'now',
				)
			)
		);

		$items = Privacy::export( self::EMAIL )['data'];

		$this->assertCount( 501, end( $items )['data'], '500 messages and a note that there are more.' );
	}

	public function test_export_with_the_backend_down_still_returns_the_leads() {
		$this->lead();
		$this->lead( self::OTHER );
		$this->down();

		$export = Privacy::export( self::EMAIL );

		$this->assertCount( 2, $this->group( $export, 'Chatbot leads' ) );
		$this->assertSame(
			array_fill( 0, 2, 'Conversation=The conversation could not be fetched' ),
			$this->group( $export, 'Chatbot conversations' )
		);
		$this->assertCount( 1, $this->requests, 'An unreachable backend is asked once a page.' );
	}

	public function test_export_leaves_out_a_conversation_that_is_gone() {
		$this->lead();
		$this->backend = fn() => $this->response( 404, array( 'error' => array( 'code' => 'not_found' ) ) );

		$this->assertSame( array(), $this->group( Privacy::export( self::EMAIL ), 'Chatbot conversations' ) );
	}

	public function test_export_and_erase_work_in_pages_of_50_and_include_trashed_leads() {
		for ( $i = 0; $i < 51; $i++ ) {
			$id = self::factory()->post->create(
				array(
					'post_type'   => Leads::POST_TYPE,
					'post_status' => 0 === $i ? 'trash' : 'private',
					'meta_input'  => array( '_wprag_email' => self::EMAIL ),
				)
			);
			$this->assertGreaterThan( 0, $id );
		}

		$first  = Privacy::export( self::EMAIL, 1 );
		$second = Privacy::export( self::EMAIL, 2 );
		$this->assertCount( 50, $first['data'] );
		$this->assertFalse( $first['done'] );
		$this->assertCount( 1, $second['data'] );
		$this->assertTrue( $second['done'] );

		$this->assertFalse( Privacy::erase( self::EMAIL, 1 )['done'] );
		$this->assertTrue( Privacy::erase( self::EMAIL, 2 )['done'] );
		$this->assertSame( array(), Privacy::export( self::EMAIL )['data'] );
	}

	public function test_erase_deletes_the_lead_and_the_conversation() {
		$lead  = $this->lead();
		$other = $this->lead( self::OTHER, 'someone@example.com' );

		$result = Privacy::erase( 'ANNA@example.com' );

		$this->assertSame(
			array(
				'items_removed'  => true,
				'items_retained' => false,
				'messages'       => array(),
				'done'           => true,
			),
			$result
		);
		$this->assertNull( get_post( $lead ) );
		$this->assertNotNull( get_post( $other ) );
		$this->assertSame( array( 'DELETE https://api.example.test/v1/conversations/' . self::CID ), $this->requests );
		$this->assertSame( array(), $this->queued() );
	}

	public function test_erase_of_a_lead_without_a_conversation_sends_nothing() {
		$lead = $this->lead( '' );

		$this->assertTrue( Privacy::erase( self::EMAIL )['items_removed'] );
		$this->assertNull( get_post( $lead ) );
		$this->assertSame( array(), $this->requests );
	}

	public function test_erase_with_nothing_to_erase() {
		$result = Privacy::erase( 'nobody@example.com' );

		$this->assertFalse( $result['items_removed'] );
		$this->assertFalse( $result['items_retained'] );
		$this->assertTrue( $result['done'] );
	}

	public function test_erase_with_the_backend_down_queues_and_reports_retained() {
		$first  = $this->lead();
		$second = $this->lead( self::OTHER );
		$this->down();

		$result = Privacy::erase( self::EMAIL );

		$this->assertNull( get_post( $first ) );
		$this->assertNull( get_post( $second ) );
		$this->assertTrue( $result['items_removed'] );
		$this->assertTrue( $result['items_retained'] );
		$this->assertSame( array( 'A conversation is queued for deletion on the chat service' ), $result['messages'] );
		$this->assertSame( array( self::CID, self::OTHER ), array_column( $this->queued(), 'conversation_id' ) );
		$this->assertCount( 1, $this->requests );
	}

	public function test_erase_queues_after_a_refusal_too() {
		$this->lead();
		$this->backend = fn() => $this->response( 401, array( 'error' => array( 'code' => 'invalid_key' ) ) );

		$this->assertTrue( Privacy::erase( self::EMAIL )['items_retained'] );
		$this->assertSame( array( self::CID ), array_column( $this->queued(), 'conversation_id' ) );
	}

	public function test_erase_treats_not_found_as_erased() {
		$this->lead();
		$this->backend = fn() => $this->response( 404, array( 'error' => array( 'code' => 'not_found' ) ) );

		$this->assertFalse( Privacy::erase( self::EMAIL )['items_retained'] );
		$this->assertSame( array(), $this->queued() );
	}

	public function test_retry_removes_a_row_after_a_204() {
		$this->queue( self::CID );
		$this->queue( self::OTHER, '2099-01-01 00:00:00' );

		Privacy::retry_erasures();

		$this->assertSame( array( self::OTHER ), array_column( $this->queued(), 'conversation_id' ) );
		$this->assertCount( 1, $this->requests, 'A row that is not due is left alone.' );
	}

	public function test_retry_keeps_a_row_after_a_failure() {
		$this->queue( self::CID );
		$this->down();

		Privacy::retry_erasures();

		$rows = $this->queued();
		$this->assertSame( '1', $rows[0]['attempts'] );
		$this->assertEqualsWithDelta( time() + DAY_IN_SECONDS, strtotime( $rows[0]['next_attempt_at'] . ' UTC' ), 5 );
	}

	public function test_retry_takes_at_most_50_rows() {
		for ( $i = 10; $i < 61; $i++ ) {
			$this->queue( "66666666-6666-4666-8666-6666666666{$i}" );
		}

		Privacy::retry_erasures();

		$this->assertCount( 50, $this->requests );
		$this->assertCount( 1, $this->queued() );
	}

	public function test_retry_does_nothing_when_not_configured() {
		$this->queue( self::CID );
		Options::delete_api_key();

		Privacy::retry_erasures();

		$this->assertSame( array(), $this->requests );
		$this->assertSame( '0', $this->queued()[0]['attempts'] );
	}
}
