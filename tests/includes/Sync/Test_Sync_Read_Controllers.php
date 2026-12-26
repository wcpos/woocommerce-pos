<?php
/**
 * Tests for catalog sync read controllers.
 *
 * @package WCPOS\WooCommercePOS\Tests\Sync
 */

namespace WCPOS\WooCommercePOS\Tests\Sync;

use Automattic\WooCommerce\RestApi\UnitTests\Helpers\OrderHelper;
use Automattic\WooCommerce\RestApi\UnitTests\Helpers\ProductHelper;
use WC_Product_Variation;
use WCPOS\WooCommercePOS\API\V2\Catalog_Proxy_Controller;
use WCPOS\WooCommercePOS\API\V2\Changes_Controller;
use WCPOS\WooCommercePOS\API\V2\Digests_Controller;
use WCPOS\WooCommercePOS\API\V2\Integrity_Controller;
use WCPOS\WooCommercePOS\API\V2\Resolve_Controller;
use WCPOS\WooCommercePOS\API\V2\Variations_Controller;
use WCPOS\WooCommercePOS\Services\Barcode_Field;
use WCPOS\WooCommercePOS\Sync\Collections;
use WCPOS\WooCommercePOS\Sync\Config_Fingerprint;
use WCPOS\WooCommercePOS\Sync\Digest_Index;
use WCPOS\WooCommercePOS\Sync\Sync_Journal;
use WCPOS\WooCommercePOS\Sync\Integrity_Digest;
use WCPOS\WooCommercePOS\Sync\Meta_Normalizer;
use WCPOS\WooCommercePOS\Sync\Pos_Uuid;
use WCPOS\WooCommercePOS\Sync\Pos_Visibility;
use WCPOS\WooCommercePOS\Sync\Proxy_Uuid_Stamper;
use WCPOS\WooCommercePOS\Sync\Response_Telemetry;
use WCPOS\WooCommercePOS\Sync\Revision;
use WP_REST_Request;

/**
 * Read controller behavior tests.
 *
 * @covers \WCPOS\WooCommercePOS\API\V2\Changes_Controller
 * @covers \WCPOS\WooCommercePOS\API\V2\Digests_Controller
 * @covers \WCPOS\WooCommercePOS\API\V2\Integrity_Controller
 * @covers \WCPOS\WooCommercePOS\API\V2\Resolve_Controller
 * @covers \WCPOS\WooCommercePOS\API\V2\Variations_Controller
 */
class Test_Sync_Read_Controllers extends Sync_REST_Store_Test_Case {
	use Journal_Anchor_Trait;
	use Seeds_Stored_Digests;

	/**
	 * Start each case after an old journal row (see Journal_Anchor_Trait).
	 */
	public function setUp(): void {
		parent::setUp();
		$this->anchor_journal();
	}

	/**
	 * Remove read settings after each test.
	 */
	public function tearDown(): void {
		delete_option( Pos_Visibility::OPTION );
		delete_option( 'woocommerce_pos_settings_general' );
		Meta_Normalizer::unregister_hooks();
		Revision::unregister_proxy_stamps();
		Proxy_Uuid_Stamper::unregister_proxy_stampers();
		parent::tearDown();
	}

	/**
	 * Build a GET request with query parameters.
	 *
	 * @param array $params Query parameters.
	 */
	private function request( array $params = array() ): WP_REST_Request {
		$request = new WP_REST_Request( 'GET', '/' );
		$request->set_query_params( $params );

		return $request;
	}

	/**
	 * Remove one stored digest so a test controls the prime-pass state.
	 *
	 * @param string $object_type Stored digest object type.
	 * @param int    $object_id   Stored digest object id.
	 */
	private function delete_stored_digest( string $object_type, int $object_id ): void {
		global $wpdb;

		$wpdb->delete(
			( new Integrity_Digest() )->table_name(),
			array(
				'object_type' => $object_type,
				'object_id'   => $object_id,
			),
			array( '%s', '%d' )
		);
	}

	/**
	 * Digests preserve request order across stored and deleted rows.
	 */
	public function test_digests_returns_stored_and_deleted_rows_in_request_order(): void {
		$first   = ProductHelper::create_simple_product();
		$second  = ProductHelper::create_simple_product();
		$deleted = ProductHelper::create_simple_product();
		$this->seed_digests( 'products', $first->get_id(), $second->get_id() );
		wp_delete_post( $deleted->get_id(), true );

		$response = ( new Digests_Controller() )->get_digests(
			$this->request(
				array(
					'include' => $second->get_id() . ',' . $deleted->get_id() . ',' . $first->get_id(),
					'absence' => 'explicit',
				)
			)
		);
		$rows = $response->get_data()['digests'];

		$this->assertSame( array( $second->get_id(), $deleted->get_id(), $first->get_id() ), array_column( $rows, 'id' ) );
		$this->assertArrayHasKey( 'digest', $rows[0] );
		$this->assertSame(
			array(
				'id'      => $deleted->get_id(),
				'deleted' => true,
			),
			$rows[1]
		);
		$this->assertArrayHasKey( 'digest', $rows[2] );
	}

	/**
	 * A deleted product with no stored digest is authoritative absence.
	 */
	public function test_digests_marks_deleted_product_as_deleted(): void {
		$product_id = ProductHelper::create_simple_product()->get_id();
		wp_delete_post( $product_id, true );

		$response = ( new Digests_Controller() )->get_digests(
			$this->request(
				array(
					'include' => (string) $product_id,
					'absence' => 'explicit',
				)
			)
		);

		$this->assertSame(
			array(
				array(
					'id'      => $product_id,
					'deleted' => true,
				),
			),
			$response->get_data()['digests']
		);
	}

	/**
	 * A deleted product remains absent unless explicit absence is requested.
	 */
	public function test_digests_omits_deleted_product_without_explicit_absence(): void {
		$product_id = ProductHelper::create_simple_product()->get_id();
		wp_delete_post( $product_id, true );

		$response = ( new Digests_Controller() )->get_digests(
			$this->request( array( 'include' => (string) $product_id ) )
		);

		$this->assertSame( array(), $response->get_data()['digests'] );
	}

	/**
	 * A trashed product with no stored digest is authoritative absence.
	 */
	public function test_digests_marks_trashed_product_as_deleted(): void {
		$product_id = ProductHelper::create_simple_product()->get_id();
		wp_trash_post( $product_id );

		$response = ( new Digests_Controller() )->get_digests(
			$this->request(
				array(
					'include' => (string) $product_id,
					'absence' => 'explicit',
				)
			)
		);

		$this->assertSame(
			array(
				array(
					'id'      => $product_id,
					'deleted' => true,
				),
			),
			$response->get_data()['digests']
		);
	}

	/**
	 * A draft product with no stored digest is authoritative absence.
	 */
	public function test_digests_marks_draft_product_as_deleted(): void {
		$product = ProductHelper::create_simple_product();
		$product->set_status( 'draft' );
		$product->save();
		$this->delete_stored_digest( 'product', $product->get_id() );

		$response = ( new Digests_Controller() )->get_digests(
			$this->request(
				array(
					'include' => (string) $product->get_id(),
					'status'  => 'publish',
					'absence' => 'explicit',
				)
			)
		);

		$this->assertSame(
			array(
				array(
					'id'      => $product->get_id(),
					'deleted' => true,
				),
			),
			$response->get_data()['digests']
		);
	}

	/**
	 * A trashed variation is absent from the integrity scan even while its parent remains published.
	 */
	public function test_digests_marks_trashed_variation_as_deleted(): void {
		$parent       = ProductHelper::create_variation_product();
		$variation_id = (int) $parent->get_children()[0];
		wp_trash_post( $variation_id );
		$this->delete_stored_digest( 'variation', $variation_id );

		$response = ( new Digests_Controller() )->get_digests(
			$this->request(
				array(
					'include' => (string) $variation_id,
					'absence' => 'explicit',
				)
			)
		);

		$this->assertSame(
			array(
				array(
					'id'      => $variation_id,
					'deleted' => true,
				),
			),
			$response->get_data()['digests']
		);
	}

	/**
	 * A live variation under a published parent remains servable without a stored digest.
	 */
	public function test_digests_omits_live_variation_without_stored_digest(): void {
		$parent       = ProductHelper::create_variation_product();
		$variation_id = (int) $parent->get_children()[0];
		$this->delete_stored_digest( 'variation', $variation_id );

		$response = ( new Digests_Controller() )->get_digests(
			$this->request(
				array(
					'include' => (string) $variation_id,
					'absence' => 'explicit',
				)
			)
		);

		$this->assertSame( array(), $response->get_data()['digests'] );
	}

	/**
	 * A published product hidden from the POS is absent from the integrity scan.
	 */
	public function test_digests_marks_online_only_product_as_deleted(): void {
		$product_id = ProductHelper::create_simple_product()->get_id();
		$this->delete_stored_digest( 'product', $product_id );
		update_option( 'woocommerce_pos_settings_general', array( 'pos_only_products' => true ) );
		update_option(
			Pos_Visibility::OPTION,
			array(
				'products' => array(
					'default' => array(
						'online_only' => array( 'ids' => array( $product_id ) ),
					),
				),
			)
		);

		$response = ( new Digests_Controller() )->get_digests(
			$this->request(
				array(
					'include' => (string) $product_id,
					'absence' => 'explicit',
				)
			)
		);

		$this->assertSame(
			array(
				array(
					'id'      => $product_id,
					'deleted' => true,
				),
			),
			$response->get_data()['digests']
		);
	}

	/**
	 * A servable product without a stored digest remains absent.
	 */
	public function test_digests_omits_servable_product_without_stored_digest(): void {
		$product_id = ProductHelper::create_simple_product()->get_id();
		$this->delete_stored_digest( 'product', $product_id );

		$response = ( new Digests_Controller() )->get_digests(
			$this->request(
				array(
					'include' => (string) $product_id,
					'absence' => 'explicit',
				)
			)
		);

		$this->assertSame( array(), $response->get_data()['digests'] );
	}

	/**
	 * A deleted order with no stored digest is authoritative absence.
	 */
	public function test_digests_marks_deleted_order_as_deleted(): void {
		$order    = OrderHelper::create_order();
		$order_id = $order->get_id();
		$order->delete( true );
		$this->delete_stored_digest( 'order', $order_id );

		$response = ( new Digests_Controller() )->get_digests(
			$this->request(
				array(
					'include'    => (string) $order_id,
					'collection' => 'orders',
					'absence'    => 'explicit',
				)
			)
		);

		$this->assertSame(
			array(
				array(
					'id'      => $order_id,
					'deleted' => true,
				),
			),
			$response->get_data()['digests']
		);
	}

	/**
	 * A deleted customer with no stored digest is authoritative absence.
	 */
	public function test_digests_marks_deleted_customer_as_deleted(): void {
		$customer_id = $this->factory->user->create( array( 'role' => 'customer' ) );
		wp_delete_user( $customer_id );
		$this->delete_stored_digest( 'customer', $customer_id );

		$response = ( new Digests_Controller() )->get_digests(
			$this->request(
				array(
					'include'    => (string) $customer_id,
					'collection' => 'customers',
					'absence'    => 'explicit',
				)
			)
		);

		$this->assertSame(
			array(
				array(
					'id'      => $customer_id,
					'deleted' => true,
				),
			),
			$response->get_data()['digests']
		);
	}

	/**
	 * Explicit absence resolves each collection's missing ids with one servability query.
	 */
	public function test_digests_batches_absent_servability_queries_per_collection(): void {
		global $wpdb;
		$queries       = array();
		$capture_query = static function ( string $query ) use ( &$queries ): string {
			$queries[] = $query;
			return $query;
		};
		$ids       = array( 900000001, 900000002, 900000003 );
		$responses = array();

		add_filter( 'query', $capture_query );
		try {
			foreach ( array( 'products', 'customers', 'orders' ) as $collection ) {
				$responses[ $collection ] = ( new Digests_Controller() )->get_digests(
					$this->request(
						array(
							'include'    => implode( ',', $ids ),
							'collection' => $collection,
							'absence'    => 'explicit',
						)
					)
				);
			}
		} finally {
			remove_filter( 'query', $capture_query );
		}

		$product_queries  = array_filter( $queries, static fn( string $query ): bool => false !== strpos( $query, 'SELECT catalog_post.ID' ) );
		$customer_queries = array_filter( $queries, static fn( string $query ): bool => false !== strpos( $query, "EXISTS (SELECT 1 FROM {$wpdb->users} lu" ) );
		$order_queries    = array_filter(
			$queries,
			static fn( string $query ): bool => false !== strpos( $query, "EXISTS (SELECT 1 FROM {$wpdb->posts} lp" )
				|| false !== strpos( $query, "EXISTS (SELECT 1 FROM {$wpdb->prefix}wc_orders lo" )
		);

		$this->assertCount( 1, $product_queries );
		$this->assertCount( 1, $customer_queries );
		$this->assertCount( 1, $order_queries );
		$expected = array_map(
			static fn( int $id ): array => array(
				'id'      => $id,
				'deleted' => true,
			),
			$ids
		);
		foreach ( $responses as $response ) {
			$this->assertSame( $expected, $response->get_data()['digests'] );
		}
	}

	/**
	 * Sequence-log unified mode tags rows with their client collection.
	 */
	public function test_sequence_log_all_maps_object_type_to_collection(): void {
		$product = ProductHelper::create_simple_product();
		$log     = new Sync_Journal();
		$log->record( 'product', $product->get_id(), false, 'revision:product', 'test', false );

		$response = ( new Changes_Controller( $log ) )->sequence_log(
			$this->request(
				array(
					'collection' => 'all',
					'since' => 0,
					'limit' => 10,
				)
			)
		);
		$data = $response->get_data();

		$this->assertSame( 'products', $data['changes'][0]['collection'] );
		$this->assertSame( $product->get_id(), $data['changes'][0]['id'] );
		$this->assertSame( 0, $data['changes'][0]['deleted'] );
		$this->assertSame( 'revision:product', $data['changes'][0]['revision'] );
		$this->assertArrayNotHasKey( 'type', $data['changes'][0] );
	}

	/**
	 * A customer-0 row journalled before record() refused it is not served, and the cursor still passes it.
	 */
	public function test_sequence_log_drops_a_stored_customer_zero_row_and_advances_past_it(): void {
		// Arrange: a row written by an older plugin, before the id guard.
		global $wpdb;
		$journal = new Sync_Journal();
		$wpdb->insert(
			$journal->table_name(),
			array(
				'object_type' => 'customer',
				'object_id' => 0,
				'deleted' => 0,
				'revision' => '',
				'modified_gmt' => gmdate( 'Y-m-d H:i:s' ),
				'origin' => 'hook',
				'created_gmt' => gmdate( 'Y-m-d H:i:s' ),
			)
		);
		$zero_sequence = (int) $wpdb->insert_id;

		// Act.
		$data = ( new Changes_Controller( $journal ) )->sequence_log(
			$this->request(
				array(
					'collection' => 'all',
					'since' => 0,
					'limit' => 10,
				)
			)
		)->get_data();

		// Assert.
		$this->assertSame( array(), $data['changes'] );
		$this->assertSame( $zero_sequence, $data['checkpoint']['since'] );
		$this->assertSame( $zero_sequence, $data['checkpoint']['head'] );
	}

	/**
	 * A complete filtered page skips foreign rows in the shared sequence space.
	 */
	public function test_interleaved_order_write_does_not_move_catalogue_head_and_tick_304s(): void {
		$journal = new Sync_Journal();
		$journal->record( 'product', 123, false, 'revision:product', 'test', false );
		$journal->record( 'order', 456, false, 'sha256:order', 'test', false );
		$controller = new Changes_Controller( $journal );

		$page = $controller->sequence_log(
			$this->request(
				array(
					'collection' => 'all',
					'since' => 0,
					'limit' => 10,
				)
			)
		);
		$data = $page->get_data();

		// The order row shares the sequence space but is FOREIGN to this stream:
		// the served head is the catalogue stream's head (the product row), so a
		// drained cursor reaches it naturally and the idle 304 path stays alive.
		$this->assertTrue( $data['complete'] );
		$this->assertCount( 1, $data['changes'] );
		$this->assertSame( 123, $data['changes'][0]['id'] );
		$this->assertSame( $data['changes'][0]['sequence'], $data['checkpoint']['head'] );
		$this->assertSame( $data['checkpoint']['head'], $data['checkpoint']['since'] );
		$this->assertGreaterThan( $data['checkpoint']['head'], $journal->head_sequence() );

		$tick_request = $this->request( array( 'since' => $data['checkpoint']['since'] ) );
		$tick_request->set_header( 'If-None-Match', $page->get_headers()['ETag'] );
		$tick = $controller->tick( $tick_request );

		$this->assertSame( 304, $tick->get_status() );
		$this->assertNull( $tick->get_data() );
	}

	/**
	 * Sequence-log exposes the lossy prune watermark as its horizon.
	 */
	public function test_sequence_log_with_pruned_history_returns_watermark_horizon(): void {
		// Arrange.
		$log = new Sync_Journal();
		$log->record( 'product', 11, false, '', 'test', false );
		$log->record( 'product', 22, false, '', 'test', false );
		$controller = new Changes_Controller( $log );

		// Act.
		$before_pruning = $controller->sequence_log( $this->request() )->get_data();
		$log->advance_prune_watermark( 'product', 7 );
		$after_pruning = $controller->sequence_log( $this->request() )->get_data();
		Sync_Journal::reset_prune_watermarks();

		// Assert: zero until lossy pruning happens, then the pruned boundary.
		$this->assertEquals( 0, $before_pruning['checkpoint']['horizon'] );
		$this->assertEquals( 7, $after_pruning['checkpoint']['horizon'] );
	}

	/**
	 * An ORDER prune must not move the catalogue stream's horizon.
	 *
	 * Both streams share one AUTO_INCREMENT space, so an order watermark sits
	 * above a quiet catalogue head. Serving it here would put every catalogue
	 * cursor below the horizon and rebaseline the lane on every poll, forever
	 * (free#1560 review, blocker B4). The validator must stay stable too, or
	 * the idle 304 path dies with it.
	 */
	public function test_sequence_log_with_pruned_order_history_keeps_catalogue_horizon_and_etag(): void {
		// Arrange.
		$log = new Sync_Journal();
		$log->record( 'product', 11, false, '', 'test', false );
		$controller = new Changes_Controller( $log );
		$before     = $controller->sequence_log( $this->request() );

		// Act: the order lane prunes far above this stream's head.
		$log->advance_prune_watermark( 'order', $log->head_sequence() + 5000 );
		$after = $controller->sequence_log( $this->request() );
		Sync_Journal::reset_prune_watermarks();

		// Assert.
		$this->assertSame( 0, $after->get_data()['checkpoint']['horizon'] );
		$this->assertSame( $before->get_headers()['ETag'], $after->get_headers()['ETag'] );
	}

	/**
	 * Sequence-log embeds the standalone config fingerprint response data.
	 */
	public function test_sequence_log_contains_standalone_config_fingerprint_data(): void {
		update_option( 'woocommerce_pos_settings_general', array( 'barcode_field' => '_sku' ) );
		$controller = new Changes_Controller();

		$sequence_data   = $controller->sequence_log( $this->request() )->get_data();
		$standalone_data = $controller->config_fingerprint( $this->request() )->get_data();

		$this->assertSame( $standalone_data, $sequence_data['config_fingerprint'] );
	}

	/**
	 * A matching ETag at the current head returns no response body.
	 */
	public function test_sequence_log_matching_etag_at_head_returns_not_modified(): void {
		$controller = new Changes_Controller();
		$response   = $controller->sequence_log( $this->request( array( 'since' => 0 ) ) );
		$etag       = $response->get_headers()['ETag'];
		$request    = $this->request( array( 'since' => 0 ) );
		$request->set_header( 'If-None-Match', $etag );
		$request->set_route( '/wcpos/v2/changes/sequence-log' );
		Response_Telemetry::start_request( null, null, $request );

		$not_modified = Response_Telemetry::decorate_callback_response( $controller->sequence_log( $request ), null, $request );

		$this->assertSame( 304, $not_modified->get_status() );
		$this->assertNull( $not_modified->get_data() );
		$this->assertSame( $etag, $not_modified->get_headers()['ETag'] );
		$this->assertSame( 'no-store', $not_modified->get_headers()['Cache-Control'] );
	}

	/**
	 * RFC 9110 If-None-Match forms all match (parser from wcpos-bot's review).
	 *
	 * @param string $header_template Conditional request header template.
	 *
	 * @dataProvider matching_if_none_match_header_provider
	 */
	public function test_sequence_log_matching_if_none_match_form_returns_not_modified( string $header_template ): void {
		$controller = new Changes_Controller();
		$response   = $controller->sequence_log( $this->request( array( 'since' => 0 ) ) );
		$etag       = $response->get_headers()['ETag'];
		$request    = $this->request( array( 'since' => 0 ) );
		$header     = false === strpos( $header_template, '%s' ) ? $header_template : sprintf( $header_template, $etag );
		$request->set_header( 'If-None-Match', $header );

		$not_modified = $controller->sequence_log( $request );

		$this->assertSame( 304, $not_modified->get_status() );
	}

	/**
	 * Matching If-None-Match header forms.
	 */
	public function matching_if_none_match_header_provider(): array {
		return array(
			'weak validator' => array( 'W/%s' ),
			'wildcard'       => array( '*' ),
			'validator list' => array( '"other,tag", W/%s, "another"' ),
		);
	}

	/**
	 * Malformed conditional headers never match — full 200 response.
	 */
	public function test_sequence_log_malformed_if_none_match_returns_full_response(): void {
		$controller = new Changes_Controller();
		$controller->sequence_log( $this->request( array( 'since' => 0 ) ) );
		$request = $this->request( array( 'since' => 0 ) );
		$request->set_header( 'If-None-Match', 'not-a-quoted-tag' );

		$response = $controller->sequence_log( $request );

		$this->assertSame( 200, $response->get_status() );
	}

	/**
	 * The embedded fingerprint always reports every collection, even when the
	 * stream itself is narrowed (products serves variation rows too).
	 */
	public function test_sequence_log_embedded_fingerprint_ignores_collection_narrowing(): void {
		$controller = new Changes_Controller();

		$sequence_data = $controller->sequence_log( $this->request( array( 'collection' => 'products' ) ) )->get_data();

		$this->assertSame(
			array_values( \WCPOS\WooCommercePOS\Sync\Config_Fingerprint::collections() ),
			array_keys( $sequence_data['config_fingerprint']['fingerprints'] )
		);
	}

	/**
	 * A matching ETag cannot hide rows after a behind cursor.
	 */
	public function test_sequence_log_matching_etag_with_since_behind_head_returns_page(): void {
		$log = new Sync_Journal();
		$log->record( 'product', 123, false, '', 'test', false );
		$controller = new Changes_Controller( $log );
		$latest     = $controller->sequence_log( $this->request( array( 'since' => 0 ) ) );
		$head       = $latest->get_data()['checkpoint']['head'];
		$current    = $controller->sequence_log( $this->request( array( 'since' => $head ) ) );
		$request    = $this->request( array( 'since' => 0 ) );
		$request->set_header( 'If-None-Match', $current->get_headers()['ETag'] );

		$response = $controller->sequence_log( $request );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 123, $response->get_data()['changes'][0]['id'] );
	}

	/**
	 * A representation config change invalidates a sequence-log ETag.
	 */
	public function test_sequence_log_config_change_invalidates_etag(): void {
		update_option( 'woocommerce_pos_settings_general', array( 'barcode_field' => '_sku' ) );
		$controller = new Changes_Controller();
		$before     = $controller->sequence_log( $this->request( array( 'since' => 0 ) ) );
		$request    = $this->request( array( 'since' => 0 ) );
		$request->set_header( 'If-None-Match', $before->get_headers()['ETag'] );
		update_option( 'woocommerce_pos_settings_general', array( 'barcode_field' => '_global_unique_id' ) );

		$after = $controller->sequence_log( $request );

		$this->assertSame( 200, $after->get_status() );
		$this->assertNotSame( $before->get_headers()['ETag'], $after->get_headers()['ETag'] );
		$this->assertSame( 'no-store', $after->get_headers()['Cache-Control'] );
	}

	/**
	 * Revision hash hydrates and hashes the filtered product representation.
	 */
	public function test_revision_hash_returns_product_revision(): void {
		$product  = ProductHelper::create_simple_product();
		$response = ( new Changes_Controller() )->revision_hash(
			$this->request(
				array(
					'collection' => 'products',
					'since_id'   => max( 0, $product->get_id() - 1 ),
					'limit'      => 1,
				)
			)
		);
		$data = $response->get_data();

		$this->assertSame( $product->get_id(), $data['changes'][0]['id'] );
		$this->assertMatchesRegularExpression( '/^[0-9a-f]{32}$/', $data['changes'][0]['revision'] );
	}

	/**
	 * Hide product-space ids from the POS for the default scope.
	 *
	 * @param int[] $product_ids   Product ids to hide.
	 * @param int[] $variation_ids Variation ids to hide.
	 */
	private function hide_from_pos( array $product_ids, array $variation_ids ): void {
		update_option( 'woocommerce_pos_settings_general', array( 'pos_only_products' => true ) );
		update_option(
			Pos_Visibility::OPTION,
			array(
				'products'   => array(
					'default' => array( 'online_only' => array( 'ids' => array_values( $product_ids ) ) ),
				),
				'variations' => array(
					'default' => array( 'online_only' => array( 'ids' => array_values( $variation_ids ) ) ),
				),
			)
		);
	}

	/**
	 * List the range-checksum ids in the bucket containing a product or variation.
	 *
	 * @param int $id Product or variation id.
	 */
	private function range_checksum_bucket_ids( int $id ): array {
		$params = array(
			'collection'  => 'products',
			'bucket_size' => 10000,
			'bucket'      => intdiv( $id, 10000 ),
		);
		$response = ( new Changes_Controller() )->range_checksum( $this->request( $params ) );

		return array_column( $response->get_data()['changes'], 'id' );
	}

	/**
	 * Revision hash lists only ids the catalog lane will serve.
	 *
	 * The repair tiers exist to detect drift between server and client; walking a WIDER set than the
	 * catalog lane serves reports drift no pull can ever resolve, because the client pushes each id as
	 * a pull target and gets nothing back for the hidden ones.
	 */
	public function test_revision_hash_excludes_online_only_products_and_variations(): void {
		// Arrange.
		$variable       = ProductHelper::create_variation_product();
		$variation_ids  = array_map( 'intval', $variable->get_children() );
		$hidden_product = ProductHelper::create_simple_product();
		$visible        = ProductHelper::create_simple_product();
		$this->hide_from_pos( array( $hidden_product->get_id() ), array( $variation_ids[0] ) );

		// Act.
		$response = ( new Changes_Controller() )->revision_hash(
			$this->request(
				array(
					'collection' => 'products',
					'since_id'   => $variable->get_id() - 1,
					'limit'      => 200,
				)
			)
		);
		$ids = array_column( $response->get_data()['changes'], 'id' );

		// Assert.
		$this->assertNotContains( $hidden_product->get_id(), $ids );
		$this->assertNotContains( $variation_ids[0], $ids );
		$this->assertContains( $visible->get_id(), $ids );
		$this->assertContains( $variation_ids[1], $ids );
	}

	/**
	 * The range-checksum drill-down lists only ids the catalog lane will serve.
	 */
	public function test_range_checksum_bucket_excludes_online_only_products_and_variations(): void {
		// Arrange.
		$variable       = ProductHelper::create_variation_product();
		$variation_ids  = array_map( 'intval', $variable->get_children() );
		$hidden_product = ProductHelper::create_simple_product();
		$visible        = ProductHelper::create_simple_product();
		$this->hide_from_pos( array( $hidden_product->get_id() ), array( $variation_ids[0] ) );

		// Act.
		$hidden_product_bucket_ids    = $this->range_checksum_bucket_ids( $hidden_product->get_id() );
		$hidden_variation_bucket_ids  = $this->range_checksum_bucket_ids( $variation_ids[0] );
		$visible_product_bucket_ids   = $this->range_checksum_bucket_ids( $visible->get_id() );
		$visible_variation_bucket_ids = $this->range_checksum_bucket_ids( $variation_ids[1] );

		// Assert.
		$this->assertNotContains( $hidden_product->get_id(), $hidden_product_bucket_ids );
		$this->assertNotContains( $variation_ids[0], $hidden_variation_bucket_ids );
		$this->assertContains( $visible->get_id(), $visible_product_bucket_ids );
		$this->assertContains( $variation_ids[1], $visible_variation_bucket_ids );
	}

	/**
	 * The bucket aggregate counts exactly the records the digest store holds for the same bucket.
	 *
	 * A single hidden record inside a bucket makes the checksum permanently disagree with the client's,
	 * and the bucket never converges — so the two lanes must answer "what may the POS see" identically.
	 */
	public function test_range_checksum_aggregate_matches_digest_lane_membership(): void {
		// Arrange.
		$variable      = ProductHelper::create_variation_product();
		$variation_ids = array_map( 'intval', $variable->get_children() );
		$hidden        = ProductHelper::create_simple_product();
		ProductHelper::create_simple_product();
		$this->hide_from_pos( array( $hidden->get_id() ), array( $variation_ids[0] ) );
		$bucket_size     = 10000;
		$variable_bucket = intdiv( $variable->get_id(), $bucket_size );
		$hidden_bucket   = intdiv( $hidden->get_id(), $bucket_size );

		// Act.
		$response = ( new Changes_Controller() )->range_checksum(
			$this->request(
				array(
					'collection'  => 'products',
					'bucket_size' => $bucket_size,
				)
			)
		);
		$aggregates = array_column( $response->get_data()['changes'], null, 'bucket' );
		$digest_ids = array();
		foreach ( array_unique( array( $variable_bucket, $hidden_bucket ) ) as $bucket ) {
			$range = array(
				'start' => $bucket * $bucket_size,
				'end'   => ( $bucket + 1 ) * $bucket_size,
			);
			$digest_ids[ $bucket ] = array_column( ( new Digest_Index() )->bucket_listing( 'products', $range ), 'id' );
		}

		// Assert.
		$this->assertArrayHasKey( $variable_bucket, $aggregates );
		$this->assertNotContains( $hidden->get_id(), array_map( 'intval', $digest_ids[ $hidden_bucket ] ) );
		foreach ( $digest_ids as $bucket => $ids ) {
			$this->assertSame( \count( $ids ), $aggregates[ $bucket ]['record_count'] ?? 0 );
		}
	}

	/**
	 * Fingerprinting is a universal registry capability (ADR 0036).
	 */
	public function test_every_collection_carries_the_fingerprint_capability(): void {
		$all           = Collections::names();
		$fingerprinted = array_keys( Collections::with( 'fingerprint' ) );
		sort( $all );
		sort( $fingerprinted );

		$this->assertSame( $all, $fingerprinted );
		foreach ( Collections::names() as $collection ) {
			$this->assertNotNull( Collections::row( $collection )['fingerprint'] ?? null );
		}
	}

	/**
	 * Config fingerprint exposes all supported collection snapshots by default.
	 */
	public function test_config_fingerprint_returns_supported_collections(): void {
		update_option( 'woocommerce_pos_settings_general', array( 'barcode_field' => '_sku' ) );
		$response = ( new Changes_Controller() )->config_fingerprint( $this->request() );
		$before   = $response->get_data();

		update_option( 'woocommerce_pos_settings_general', array( 'barcode_field' => '_global_unique_id' ) );
		$response = ( new Changes_Controller() )->config_fingerprint( $this->request() );
		$after    = $response->get_data();

		$this->assertArrayHasKey( 'products', $after['fingerprints'] );
		$this->assertArrayHasKey( 'variations', $after['fingerprints'] );
		$this->assertArrayHasKey( 'tax_rates', $after['fingerprints'] );
		$this->assertNotSame( $before['fingerprints']['products'], $after['fingerprints']['products'] );
		$this->assertSame( array( 'global_unique_id' ), $after['barcode_fields']['products'] );
		$this->assertArrayNotHasKey( 'candidate', $after );
		$this->assertSame( array( 'supported' => true ), $after['meta'] );
	}

	/**
	 * The served route includes every fingerprint without widening barcode recipes.
	 */
	public function test_config_fingerprint_route_reports_every_collection(): void {
		update_option( 'woocommerce_pos_settings_general', array( 'barcode_field' => '_sku' ) );
		$response = $this->server->dispatch(
			$this->wp_rest_get_request( '/wcpos/v2/changes/config-fingerprint' )
		);
		$data     = $response->get_data();

		$expected = Collections::names();
		$actual   = array_keys( $data['fingerprints'] );
		sort( $expected );
		sort( $actual );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( $expected, $actual );

		$barcode_collections = array_keys(
			array_filter(
				Collections::with( 'fingerprint' ),
				static fn ( array $row ): bool => $row['fingerprint']['barcode']
			)
		);
		$this->assertSame( $barcode_collections, array_keys( array_filter( $data['barcode_fields'] ) ) );
		foreach ( $data['barcode_fields'] as $collection => $fields ) {
			if ( in_array( $collection, $barcode_collections, true ) ) {
				$this->assertCount( 1, $fields );
			} else {
				$this->assertSame( array(), $fields );
			}
		}
	}

	/**
	 * A payload contract bump moves the collection's fingerprint on its own.
	 *
	 * This is the whole migration mechanism for a served-SHAPE change: no journal row is written
	 * (no save hook fires), the raw-row digest does not move, and tier 3 is only reached from a
	 * tier-2 mismatch — so without this the client keeps an old-shape record indefinitely. The
	 * fingerprint is the one signal that can ask for a re-pull, and it must respond to the contract
	 * version with every other representation setting held fixed.
	 */
	public function test_payload_contract_version_participates_in_the_fingerprint(): void {
		update_option( 'woocommerce_pos_settings_general', array( 'barcode_field' => '_sku' ) );
		$fingerprint = new Config_Fingerprint();

		$settings = $fingerprint->representation_settings( 'variations' );

		$this->assertArrayHasKey( 'payload_contract', $settings );
		$this->assertSame( Config_Fingerprint::payload_contract_version( 'variations' ), $settings['payload_contract'] );

		// The SERVED fingerprint must be computed over the settings that carry the contract
		// version — asserting only on the settings array would pass even if fingerprint() ignored
		// it, which is the failure that matters.
		$this->assertSame( md5( (string) wp_json_encode( $settings ) ), $fingerprint->fingerprint( 'variations' ) );

		// Same settings, one different contract version => different fingerprint. Computed rather
		// than produced by mutating a constant, so the test states the property, not the value.
		$bumped = $settings;
		$bumped['payload_contract'] = $settings['payload_contract'] + 1;
		ksort( $bumped );
		$this->assertNotSame(
			$fingerprint->fingerprint( 'variations' ),
			md5( (string) wp_json_encode( $bumped ) ),
			'A contract bump must move the fingerprint, or no client re-pulls.'
		);
	}

	/**
	 * The 1.10.1 variation reshape is announced: variations are past contract 1.
	 */
	public function test_variations_payload_contract_is_bumped_for_the_1101_reshape(): void {
		$this->assertGreaterThan(
			1,
			Config_Fingerprint::payload_contract_version( 'variations' ),
			'1.10.0 served variations in the PRODUCTS shape. Without a bump here no client re-pulls, '
			. 'and the collapsed variation name — which client-side shape tolerance cannot repair — survives.'
		);
	}

	/**
	 * Baseline omission preserves the exact pre-Phase-1 wire serialization.
	 *
	 * A moved fingerprint marks the collection stale, and a stale `products`
	 * means a FULL CATALOGUE re-fetch on every active till — the stakes are
	 * spelled out on {@see Config_Fingerprint::representation_settings()}.
	 * LITERALS on both sides on purpose: deriving the expectation from
	 * Barcode_Field::meta_key() would move with the code under test and let a
	 * changed default ship a fleet-wide re-fetch with this test green.
	 */
	public function test_preexisting_fingerprints_are_byte_stable(): void {
		update_option( 'woocommerce_pos_settings_general', array( 'barcode_field' => '_sku' ) );
		$fingerprint = new Config_Fingerprint();

		foreach ( array(
			'products' => 1,
			'tax_rates' => 1,
			'variations' => 2,
		) as $collection => $contract ) {
			$this->assertSame(
				$contract,
				Config_Fingerprint::payload_contract_version( $collection ),
				$collection . ' is expected at this contract version for these literals to mean anything — a deliberate bump must update this test.'
			);
		}
		$this->assertSame(
			array( 'barcode_field' => '_sku' ),
			$fingerprint->representation_settings( 'products' ),
			'products is unbumped, so its serialization — and therefore its fingerprint — must not move.'
		);
		$this->assertSame(
			array(
				'barcode_field'    => '_sku',
				'payload_contract' => 2,
			),
			$fingerprint->representation_settings( 'variations' ),
			'variations at contract 2 must keep the exact serialization 1.10.1 shipped.'
		);
		$this->assertSame(
			array(),
			$fingerprint->representation_settings( 'tax_rates' ),
			'tax_rates is unbumped, so its serialization — and therefore its fingerprint — must not move.'
		);
	}

	/**
	 * Newly modeled recipes degenerate to the shared baseline-only fingerprint.
	 */
	public function test_new_collections_fingerprint_at_the_shared_baseline(): void {
		$fingerprint          = new Config_Fingerprint();
		$tax_rate_fingerprint = $fingerprint->fingerprint( 'tax_rates' );

		foreach ( array( 'orders', 'customers', 'categories', 'brands', 'tags', 'coupons', 'refunds' ) as $collection ) {
			$this->assertArrayHasKey( $collection, Collections::with( 'fingerprint' ) );
			$this->assertSame( 1, Config_Fingerprint::payload_contract_version( $collection ) );
			$this->assertSame( array(), $fingerprint->representation_settings( $collection ) );
			$this->assertSame( $tax_rate_fingerprint, $fingerprint->fingerprint( $collection ) );
		}
	}

	/**
	 * Digest formula key sets cannot change membership without an explicit
	 * fingerprint review (ADR 0036). Compared as SORTED sets: reordering a
	 * constant is a no-op everywhere production uses them (the SQL and the
	 * formula fingerprint both sort), and a red pin on a no-op would instruct a
	 * contract bump — a fleet-wide re-fetch — for a change that altered nothing.
	 */
	public function test_digest_formula_key_sets_are_change_gated(): void {
		$product_keys = Digest_Index::DIGESTED_META_KEYS;
		sort( $product_keys );
		$this->assertSame(
			array( '_global_unique_id', '_price', '_regular_price', '_sale_price', '_sku', '_stock', '_stock_status' ),
			$product_keys,
			'This set feeds the product/variation digest formula AND the served digests clients hold. Membership changes: '
			. 'bump Config_Fingerprint::PAYLOAD_CONTRACT_VERSION for BOTH products and variations (the set is shared) in the '
			. 'same commit — the stored half rebuilds itself via digest_formula_fingerprint — then update this literal (ADR 0036).'
		);

		$customer_keys = Digest_Index::CUSTOMER_DIGESTED_META_KEYS;
		sort( $customer_keys );
		$this->assertSame(
			array( 'billing_email', 'billing_phone', 'first_name', 'last_name' ),
			$customer_keys,
			'This set feeds the customer digest formula, which has NO automatic stored-digest rebuild trigger today. '
			. 'Membership changes: bump Config_Fingerprint::PAYLOAD_CONTRACT_VERSION for customers in the same commit, plan '
			. 'a stored-digest rebuild (see the constant docblock; #1756 phase 2/3), then update this literal (ADR 0036).'
		);

		$order_keys = Digest_Index::ORDER_DIGESTED_META_KEYS;
		sort( $order_keys );
		$this->assertSame(
			array( '_customer_user', '_order_total' ),
			$order_keys,
			'This set feeds the CPT-path order digest formula, which has NO automatic stored-digest rebuild trigger today. '
			. 'Membership changes: bump Config_Fingerprint::PAYLOAD_CONTRACT_VERSION for orders in the same commit, plan a '
			. 'stored-digest rebuild (see the constant docblock; #1756 phase 2/3), then update this literal (ADR 0036).'
		);
	}

	/**
	 * `?collection=` narrowing now accepts every fingerprint collection — the one
	 * non-additive behavior change of universal membership, pinned as intended:
	 * a name that is a valid member scopes the response to that single key
	 * (before #1756 phase 1, `orders` fell through to the full map).
	 */
	public function test_config_fingerprint_collection_param_scopes_to_new_members(): void {
		$request = $this->wp_rest_get_request( '/wcpos/v2/changes/config-fingerprint' );
		$request->set_query_params( array( 'collection' => 'orders' ) );
		$response = $this->server->dispatch( $request );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array( 'orders' ), array_keys( $response->get_data()['fingerprints'] ) );
	}

	/**
	 * An unregistered collection reports the baseline, never zero.
	 */
	public function test_unknown_collection_reports_the_baseline_contract_version(): void {
		$this->assertSame( 1, Config_Fingerprint::payload_contract_version( 'not_a_collection' ) );
	}

	/**
	 * Variation hydration excludes records configured as online-only.
	 */
	public function test_variations_excludes_online_only_ids(): void {
		$product       = ProductHelper::create_variation_product();
		$variation_ids = array_map( 'intval', $product->get_children() );
		update_option( 'woocommerce_pos_settings_general', array( 'pos_only_products' => true ) );
		update_option(
			Pos_Visibility::OPTION,
			array(
				'variations' => array(
					'default' => array(
						'online_only' => array( 'ids' => array( $variation_ids[1] ) ),
					),
				),
			)
		);

		$response = ( new Variations_Controller() )->get_variations(
			$this->request( array( 'include' => $variation_ids ) )
		);
		$data = $response->get_data();

		$this->assertSame( array( $variation_ids[0] ), array_column( $data, 'id' ) );
		$this->assertSame( $product->get_id(), $data[0]['parent_id'] );
	}

	/**
	 * Barcode resolution hydrates the matching product through REST serialization.
	 */
	public function test_resolve_barcode_returns_matching_product(): void {
		$product = ProductHelper::create_simple_product();
		$product->set_sku( 'SYNC-SCAN-001' );
		$product->save();

		$response = ( new Resolve_Controller() )->resolve_barcode(
			$this->request( array( 'code' => 'SYNC-SCAN-001' ) )
		);
		$data = $response->get_data();

		$this->assertTrue( $data['found'] );
		$this->assertSame( $product->get_id(), $data['match']['id'] );
		$this->assertSame( 'simple', $data['match']['type'] );
	}

	/**
	 * Barcode resolution includes the merchant's configured custom meta key.
	 */
	public function test_resolve_barcode_returns_product_matching_configured_custom_field(): void {
		$product = ProductHelper::create_simple_product();
		$product->update_meta_data( '_alg_ean', 'SYNC-CUSTOM-001' );
		$product->save_meta_data();
		update_option( 'woocommerce_pos_settings_general', array( 'barcode_field' => '_alg_ean' ) );

		$response = ( new Resolve_Controller() )->resolve_barcode(
			$this->request( array( 'code' => 'SYNC-CUSTOM-001' ) )
		);
		$data = $response->get_data();

		$this->assertTrue( $data['found'] );
		$this->assertSame( $product->get_id(), $data['match']['id'] );
	}

	/**
	 * Active-field-first (finding 1): a value on an inactive hard-coded key must NOT
	 * beat a match on the merchant's configured active field for the same code.
	 */
	public function test_resolve_barcode_active_field_beats_inactive_key_collision(): void {
		// Active-field match lives on the merchant's configured custom key.
		$active = ProductHelper::create_simple_product();
		$active->update_meta_data( '_alg_ean', 'COLLIDE-1' );
		$active->save_meta_data();

		// A stale value on the inactive hard-coded key (_sku) shares the code.
		$inactive = ProductHelper::create_simple_product();
		$inactive->set_sku( 'COLLIDE-1' );
		$inactive->save();

		update_option( 'woocommerce_pos_settings_general', array( 'barcode_field' => '_alg_ean' ) );

		$response = ( new Resolve_Controller() )->resolve_barcode(
			$this->request( array( 'code' => 'COLLIDE-1' ) )
		);
		$data = $response->get_data();

		$this->assertTrue( $data['found'] );
		$this->assertSame( $active->get_id(), $data['match']['id'] );
		// The inactive-key product is not even a candidate — the active field matched.
		$this->assertSame( array(), $data['ambiguous'] );
	}

	/**
	 * Fallback (finding 1): with no active-field match, the hard-coded keys still resolve.
	 */
	public function test_resolve_barcode_falls_back_to_hardcoded_keys(): void {
		$product = ProductHelper::create_simple_product();
		$product->set_sku( 'FALLBACK-1' );
		$product->save();

		// Active field is a custom key nothing carries → fall back to _sku.
		update_option( 'woocommerce_pos_settings_general', array( 'barcode_field' => '_alg_ean' ) );

		$response = ( new Resolve_Controller() )->resolve_barcode(
			$this->request( array( 'code' => 'FALLBACK-1' ) )
		);
		$data = $response->get_data();

		$this->assertTrue( $data['found'] );
		$this->assertSame( $product->get_id(), $data['match']['id'] );
	}

	/**
	 * BLANK SETTING (Barcode_Field coercion). A blank `barcode_field` used to make
	 * the active-field query a no-op, so every hard-coded key was searched in one
	 * undifferentiated fallback phase. The blank setting now resolves to the
	 * default GTIN key, which means active-field-first applies to it too: a GTIN
	 * match beats a colliding value left on an inactive key, and a code carried
	 * only by a fallback key still resolves.
	 */
	public function test_resolve_barcode_blank_setting_resolves_as_gtin_then_falls_back(): void {
		update_option( 'woocommerce_pos_settings_general', array( 'barcode_field' => '' ) );

		// The GTIN carrier must win over the stale `_sku` collision.
		$gtin_product = ProductHelper::create_simple_product();
		$gtin_product->set_global_unique_id( '4006381333931' );
		$gtin_product->save();
		$sku_collision = ProductHelper::create_simple_product();
		$sku_collision->set_sku( '4006381333931' );
		$sku_collision->save();

		$data = ( new Resolve_Controller() )->resolve_barcode(
			$this->request( array( 'code' => '4006381333931' ) )
		)->get_data();

		$this->assertTrue( $data['found'] );
		$this->assertSame( $gtin_product->get_id(), $data['match']['id'] );

		// A code only a fallback key carries still resolves.
		$sku_only = ProductHelper::create_simple_product();
		$sku_only->set_sku( 'BLANK-FALLBACK-1' );
		$sku_only->save();

		$fallback = ( new Resolve_Controller() )->resolve_barcode(
			$this->request( array( 'code' => 'BLANK-FALLBACK-1' ) )
		)->get_data();

		$this->assertTrue( $fallback['found'] );
		$this->assertSame( $sku_only->get_id(), $fallback['match']['id'] );
	}

	/**
	 * Variation hydration attaches the stored existence digest (finding 3): the
	 * class_exists() guard previously checked a global class name and never fired.
	 */
	public function test_variations_attach_stored_digests(): void {
		$product       = ProductHelper::create_variation_product();
		$variation_ids = array_map( 'intval', $product->get_children() );
		$this->seed_digests( 'variations', ...$variation_ids );

		$response = ( new Variations_Controller() )->get_variations(
			$this->request( array( 'include' => $variation_ids ) )
		);
		$documents = $response->get_data();

		$this->assertNotEmpty( $documents );
		foreach ( $documents as $document ) {
			$this->assertArrayHasKey( '_rxdb_digest', $document );
			$this->assertNotSame( '', $document['_rxdb_digest'] );
		}
	}

	/**
	 * Integrity bucket fails closed for an unsupported collection (finding 7):
	 * an unknown collection must 400 by name, not fall into the products id-space.
	 */
	public function test_integrity_bucket_rejects_unsupported_collection(): void {
		$result = ( new Integrity_Controller() )->bucket_list(
			$this->request( array( 'collection' => 'bogus_collection' ) )
		);

		$this->assertWPError( $result );
		$this->assertSame( 400, $result->get_error_data()['status'] );
		$this->assertStringContainsString( 'bogus_collection', $result->get_error_message() );
	}

	/**
	 * Catalog proxy targeted pull cannot leak a hidden id (finding 8): include=
	 * maps to post__in, which WP_Query cannot combine with post__not_in, so the
	 * hidden id must be subtracted from the include list itself.
	 */
	public function test_catalog_proxy_targeted_pull_of_hidden_id_returns_empty(): void {
		$visible = ProductHelper::create_simple_product();
		$hidden  = ProductHelper::create_simple_product();
		update_option( 'woocommerce_pos_settings_general', array( 'pos_only_products' => true ) );
		update_option(
			Pos_Visibility::OPTION,
			array(
				'products' => array(
					'default' => array(
						'online_only' => array( 'ids' => array( $hidden->get_id() ) ),
					),
				),
			)
		);

		$proxy = new Catalog_Proxy_Controller();

		// Targeted pull of ONLY the hidden id returns empty.
		$hidden_only = $proxy->proxy(
			$this->request( array( 'include' => (string) $hidden->get_id() ) ),
			'/wc/v3/products',
			'products'
		);
		$this->assertSame( array(), array_column( (array) $hidden_only->get_data(), 'id' ) );

		// A mixed targeted pull returns the visible id and drops the hidden one.
		$mixed = $proxy->proxy(
			$this->request( array( 'include' => $visible->get_id() . ',' . $hidden->get_id() ) ),
			'/wc/v3/products',
			'products'
		);
		$ids = array_column( (array) $mixed->get_data(), 'id' );
		$this->assertContains( $visible->get_id(), $ids );
		$this->assertNotContains( $hidden->get_id(), $ids );
	}

	/**
	 * The catalog wire normalizes structured meta before revision and identity stamps.
	 */
	public function test_catalog_proxy_emits_typed_meta_with_a_revision_of_the_normalized_record(): void {
		Meta_Normalizer::register_hooks();
		Revision::register_proxy_stamps();
		Proxy_Uuid_Stamper::register_proxy_stampers();

		$product = ProductHelper::create_simple_product();
		$uuid    = Pos_Uuid::ensure_uuid( $product );
		$product->update_meta_data( 'typed_meta_fixture', '{"source":"catalog"}' );
		$product->update_meta_data( 'php_array_fixture', array( 'already' => 'typed' ) );
		$product->save_meta_data();

		$response = ( new Catalog_Proxy_Controller() )->proxy(
			$this->request( array( 'include' => (string) $product->get_id() ) ),
			'/wc/v3/products',
			'products'
		);
		$served = $response->get_data()[0];
		$meta   = array_column( $served['meta_data'], 'value', 'key' );

		$this->assertSame( '{"source":"catalog"}', wp_json_encode( $meta['typed_meta_fixture'] ) );
		$this->assertSame( array( 'already' => 'typed' ), $meta['php_array_fixture'] );
		$this->assertSame( $uuid, $meta[ Pos_Uuid::META_KEY ] );
		$this->assertIsString( $meta[ Pos_Uuid::META_KEY ] );

		// The revision is stamped at priority 9 over the BARE normalized payload —
		// before the uuid stamper rebuilds presentation meta at 10. The write path's
		// CAS recompute (document_for: bare wc/v3 read + normalize) must therefore
		// reproduce it byte-for-byte; assert exactly that parity.
		$revision = $served['_rxdb_revision'];
		$request  = new WP_REST_Request( 'GET', '/' );
		$bare     = rest_get_server()->response_to_data(
			rest_ensure_response(
				( new \WC_REST_Products_Controller() )->prepare_object_for_response(
					wc_get_product( $product->get_id() ),
					$request
				)
			),
			false
		);
		$bare = Meta_Normalizer::normalize( $bare );

		$this->assertSame( Revision::compute( $bare ), $revision );

		// And the revision genuinely covers the normalized bytes: the historical
		// stringified form hashes differently.
		$historical = $bare;
		foreach ( $historical['meta_data'] as $index => $entry ) {
			$key = $entry instanceof \WC_Meta_Data ? $entry->key : $entry['key'];
			if ( 'typed_meta_fixture' === $key ) {
				$historical['meta_data'][ $index ] = array(
					'id'    => $entry instanceof \WC_Meta_Data ? $entry->id : $entry['id'],
					'key'   => $key,
					'value' => '{"source":"catalog"}',
				);
			}
		}
		$this->assertNotSame( Revision::compute( $historical ), $revision );
	}

	/**
	 * Barcode resolution does not hydrate an online-only product.
	 */
	public function test_resolve_barcode_excludes_online_only_product(): void {
		$product = ProductHelper::create_simple_product();
		$product->set_sku( 'SYNC-HIDDEN-PRODUCT' );
		$product->save();
		update_option( 'woocommerce_pos_settings_general', array( 'pos_only_products' => true ) );
		update_option(
			Pos_Visibility::OPTION,
			array(
				'products' => array(
					'default' => array(
						'online_only' => array( 'ids' => array( $product->get_id() ) ),
					),
				),
			)
		);

		$response = ( new Resolve_Controller() )->resolve_barcode(
			$this->request( array( 'code' => 'SYNC-HIDDEN-PRODUCT' ) )
		);
		$data = $response->get_data();

		$this->assertFalse( $data['found'] );
		$this->assertNull( $data['match'] );
	}

	/**
	 * Barcode resolution honours an extension filter that hides a product.
	 *
	 * The v2 lanes read visibility through Sync\Pos_Visibility, which reads through
	 * Services\Settings — so the public `wcpos_online_only_product_visibility_settings`
	 * filter applies here exactly as it always has on the v1 lanes.
	 */
	public function test_resolve_barcode_excludes_product_hidden_by_extension_filter(): void {
		$product = ProductHelper::create_simple_product();
		$product->set_sku( 'SYNC-FILTER-HIDDEN-PRODUCT' );
		$product->save();
		update_option( 'woocommerce_pos_settings_general', array( 'pos_only_products' => true ) );
		$filter = static function ( $settings ) use ( $product ) {
			$settings['ids'] = array( $product->get_id() );

			return $settings;
		};
		add_filter( 'wcpos_online_only_product_visibility_settings', $filter );

		try {
			$response = ( new Resolve_Controller() )->resolve_barcode(
				$this->request( array( 'code' => 'SYNC-FILTER-HIDDEN-PRODUCT' ) )
			);
		} finally {
			remove_filter( 'wcpos_online_only_product_visibility_settings', $filter );
		}
		$data = $response->get_data();

		$this->assertFalse( $data['found'] );
		$this->assertNull( $data['match'] );
	}

	/**
	 * Barcode resolution does not hydrate an online-only variation.
	 */
	public function test_resolve_barcode_excludes_online_only_variation(): void {
		$product      = ProductHelper::create_variation_product();
		$variation_id = (int) $product->get_children()[0];
		$variation    = new WC_Product_Variation( $variation_id );
		$variation->set_sku( 'SYNC-HIDDEN-VARIATION' );
		$variation->save();
		update_option( 'woocommerce_pos_settings_general', array( 'pos_only_products' => true ) );
		update_option(
			Pos_Visibility::OPTION,
			array(
				'variations' => array(
					'default' => array(
						'online_only' => array( 'ids' => array( $variation_id ) ),
					),
				),
			)
		);

		$response = ( new Resolve_Controller() )->resolve_barcode(
			$this->request( array( 'code' => 'SYNC-HIDDEN-VARIATION' ) )
		);
		$data = $response->get_data();

		$this->assertFalse( $data['found'] );
		$this->assertNull( $data['match'] );
	}

	/**
	 * Integrity bucket lists the authoritative current product digest.
	 */
	public function test_integrity_bucket_lists_current_product_digest(): void {
		$product     = ProductHelper::create_simple_product();
		$bucket_size = 1000;
		$bucket      = (int) floor( $product->get_id() / $bucket_size );

		$response = ( new Integrity_Controller() )->bucket_list(
			$this->request(
				array(
					'collection'  => 'products',
					'bucket_size' => $bucket_size,
					'bucket'      => $bucket,
				)
			)
		);
		$rows = $response->get_data()['ids'];
		$row  = null;
		foreach ( $rows as $candidate ) {
			if ( $product->get_id() === $candidate['id'] ) {
				$row = $candidate;
			}
		}

		$this->assertNotNull( $row );
		$this->assertSame( 'product', $row['object_type'] );
		$this->assertNotSame( '', $row['digest'] );
	}

	/**
	 * Integrity drill-down reports no drift after the stored digest is refreshed.
	 */
	public function test_integrity_scan_bucket_matches_fresh_stored_digest(): void {
		$product     = ProductHelper::create_simple_product();
		$bucket_size = 1000;
		$bucket      = (int) floor( $product->get_id() / $bucket_size );
		$this->seed_digests( 'products', $product->get_id() );

		$response = ( new Integrity_Controller() )->scan(
			$this->request(
				array(
					'bucket_size' => $bucket_size,
					'bucket'      => $bucket,
				)
			)
		);

		$this->assertNotContains( $product->get_id(), array_column( $response->get_data()['changes'], 'id' ) );
	}

	/**
	 * A product ID sent to the variations lane is ignored.
	 */
	public function test_variations_skips_non_variation_ids(): void {
		$product  = ProductHelper::create_simple_product();
		$response = ( new Variations_Controller() )->get_variations(
			$this->request( array( 'include' => array( $product->get_id() ) ) )
		);

		$this->assertSame( array(), $response->get_data() );
		$this->assertNotInstanceOf( WC_Product_Variation::class, wc_get_product( $product->get_id() ) );
	}

	/**
	 * The conditional validator covers every client-visible reset boundary: an
	 * epoch regeneration or a horizon advance invalidates an at-head ETag even
	 * when the stream head and config fingerprint are unchanged.
	 */
	public function test_sequence_log_etag_varies_with_epoch_and_horizon(): void {
		$journal = new Sync_Journal();
		$journal->record( 'product', 11, false, '', 'test', false );
		$controller = new Changes_Controller( $journal );

		$etag = $controller->sequence_log( $this->request() )->get_headers()['ETag'];

		$journal->advance_prune_watermark( 'product', 1 );
		$after_horizon = $controller->sequence_log( $this->request() )->get_headers()['ETag'];
		$this->assertNotSame( $etag, $after_horizon );
		Sync_Journal::reset_prune_watermarks();

		$journal->regenerate_epoch();
		$after_epoch = $controller->sequence_log( $this->request() )->get_headers()['ETag'];
		$this->assertNotSame( $etag, $after_epoch );
	}
}
