<?php
/**
 * Route-dispatch pins for line-item product identity on the v2 push (issue #1403 row 1).
 *
 * Stock wc/v3 prefers a posted line `sku` over the posted `product_id` and throws
 * `woocommerce_rest_required_product_reference` when both are empty on create — but
 * the POS client sends `sku` on every line and uses product_id 0 for misc/custom
 * products. v1 overrode `get_product_id` (trust the ids, pass product_id 0 through)
 * and `maybe_set_item_meta_data` (`_sku` meta for misc lines). These pins drive the
 * REAL registered route (`POST /wcpos/v2/push/orders`, real inner wc/v3 dispatch,
 * real Mutation_Store) and assert the v1 semantics on v2.
 *
 * @package WCPOS\WooCommercePOS\Tests\Sync
 */

namespace WCPOS\WooCommercePOS\Tests\Sync;

// phpcs:disable Squiz.Commenting, Generic.Commenting -- Compact pin scenarios.

use Automattic\WooCommerce\RestApi\UnitTests\Helpers\ProductHelper;
use WCPOS\WooCommercePOS\Sync\Api;
use WCPOS\WooCommercePOS\Sync\Meta_Normalizer;
use WCPOS\WooCommercePOS\Sync\Order_Serializer;
use WCPOS\WooCommercePOS\Sync\Order_Write_Payload;
use WP_REST_Request;

/**
 * @covers \WCPOS\WooCommercePOS\API\V2\Write_Controller
 */
class Test_Rest_Dispatch_Line_Item_Identity extends Sync_REST_Store_Test_Case {
	private const REC = '8e1b4d6f-5a7c-4d9e-8fb0-4a5b6c7d8e9f';
	private const LINE_UUID = '77777777-8888-4999-8aaa-bbbbccccdddd';
	private $mutation_seq = 0;

	public function setUp(): void {
		parent::setUp();
		wp_set_current_user( $this->factory->user->create( array( 'role' => 'administrator' ) ) );
		$_SERVER['HTTP_X_WCPOS'] = '1';
	}

	public function tearDown(): void {
		unset( $_SERVER['HTTP_X_WCPOS'] );
		Order_Write_Payload::override_custom_line_item_support( null );
		parent::tearDown();
	}

	private function push_envelope( string $operation, array $payload, $base_revision = null, string $record_id = self::REC ) {
		$envelope = array(
			'mutationId'   => sprintf( 'd4e5f6a7-5555-4666-8777-%012d', ++$this->mutation_seq ),
			'operation'    => $operation,
			'collection'   => 'orders',
			'recordId'     => $record_id,
			'baseRevision' => $base_revision,
			'payload'      => $payload,
		);
		$request  = $this->wp_rest_post_request( '/' . Api::ROUTE_NAMESPACE . '/push/orders' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( (string) wp_json_encode( $envelope ) );

		return $this->server->dispatch( $request );
	}

	private function order_revision( int $order_id ): string {
		$request  = new WP_REST_Request( 'GET', '/wc/v3/orders/' . $order_id );
		$request->set_param( 'dp', '6' );
		$response = rest_do_request( $request );
		$data     = Meta_Normalizer::normalize( $response->get_data() );
		$data     = Order_Serializer::add_pos_links( $data, wc_get_order( $order_id ) );

		return Order_Serializer::canonical_revision( $data );
	}

	private function misc_line( array $over = array() ): array {
		return array_merge(
			array(
				'product_id' => 0,
				'name'       => 'Misc Item',
				'quantity'   => 1,
				'subtotal'   => '5.00',
				'total'      => '5.00',
				'meta_data'  => array(
					array(
						'key'   => '_woocommerce_pos_uuid',
						'value' => self::LINE_UUID,
					),
					array(
						'key'   => '_woocommerce_pos_data',
						'value' => array(
							'price'         => '5.00',
							'regular_price' => '5.00',
							'tax_status'    => 'taxable',
						),
					),
				),
			),
			$over
		);
	}

	private function order_meta(): array {
		return array(
			array(
				'key'   => '_woocommerce_pos_uuid',
				'value' => self::REC,
			),
		);
	}

	private function single_line( int $order_id ): \WC_Order_Item_Product {
		$items = array_values( wc_get_order( $order_id )->get_items() );
		$this->assertCount( 1, $items );

		return $items[0];
	}

	public function test_misc_product_without_sku_creates_through_v2_push(): void {
		// Was 400 woocommerce_rest_required_product_reference before the fix.
		$response = $this->push_envelope(
			'create',
			array(
				'status'     => 'processing',
				'line_items' => array( $this->misc_line() ),
				'meta_data'  => $this->order_meta(),
			)
		);

		$this->assertSame( 201, $response->get_status() );
		$line = $this->single_line( (int) $response->get_data()['document']['id'] );
		$this->assertSame( 0, $line->get_product_id() );
		$this->assertSame( 'Misc Item', $line->get_name() );
		$this->assertSame( self::LINE_UUID, $line->get_meta( '_woocommerce_pos_uuid', true ) );
		// No typed sku → no _sku meta, and the lookup sentinel never persists.
		$this->assertSame( '', (string) $line->get_meta( '_sku', true ) );
	}

	public function test_misc_product_with_colliding_sku_keeps_product_id_zero_and_sku_meta(): void {
		$real = ProductHelper::create_simple_product(
			array(
				'regular_price' => 99,
				'price'         => 99,
			)
		);
		$real->set_sku( 'COLLIDE-PIN-1' );
		$real->save();

		$response = $this->push_envelope(
			'create',
			array(
				'status'     => 'processing',
				'line_items' => array( $this->misc_line( array( 'sku' => 'COLLIDE-PIN-1' ) ) ),
				'meta_data'  => $this->order_meta(),
			)
		);

		$this->assertSame( 201, $response->get_status() );
		$line = $this->single_line( (int) $response->get_data()['document']['id'] );
		// Was silently bound to the catalog product (and its price) before the fix.
		$this->assertSame( 0, $line->get_product_id() );
		$this->assertSame( '5.00', $line->get_subtotal() );
		// The typed sku survives as _sku meta — the synthetic-product read path
		// (Orders::order_item_product) serves it on receipts/re-reads, v1 parity.
		$this->assertSame( 'COLLIDE-PIN-1', $line->get_meta( '_sku', true ) );
	}

	public function test_real_product_line_ignores_a_foreign_sku(): void {
		$a = ProductHelper::create_simple_product(
			array(
				'regular_price' => 10,
				'price'         => 10,
			)
		);
		$a->set_sku( 'PIN-PROD-A' );
		$a->save();
		$b = ProductHelper::create_simple_product(
			array(
				'regular_price' => 20,
				'price'         => 20,
			)
		);
		$b->set_sku( 'PIN-PROD-B' );
		$b->save();

		$response = $this->push_envelope(
			'create',
			array(
				'status'     => 'processing',
				'line_items' => array(
					array(
						'product_id' => $a->get_id(),
						'quantity'   => 1,
						'sku'        => 'PIN-PROD-B',
						'meta_data'  => array(
							array(
								'key'   => '_woocommerce_pos_uuid',
								'value' => self::LINE_UUID,
							),
						),
					),
				),
				'meta_data'  => $this->order_meta(),
			)
		);

		$this->assertSame( 201, $response->get_status() );
		$line = $this->single_line( (int) $response->get_data()['document']['id'] );
		// Was bound to product B (and priced from it) before the fix.
		$this->assertSame( $a->get_id(), $line->get_product_id() );
		$this->assertSame( '10', wc_format_decimal( $line->get_subtotal(), 0 ) );
	}

	public function test_misc_lines_forward_distinct_uuid_sentinels(): void {
		// The shape WooCommerce before 11.4 (no custom line items) receives.
		Order_Write_Payload::override_custom_line_item_support( false );
		$forwarded_skus = array();
		$capture_skus   = static function ( $result, $server, $request ) use ( &$forwarded_skus ) {
			if ( '/wc/v3/orders' === $request->get_route() ) {
				$forwarded_skus = array_column( $request->get_param( 'line_items' ), 'sku' );
			}

			return $result;
		};
		$second_line    = $this->misc_line();
		$second_line['meta_data'][0]['value'] = '88888888-9999-4aaa-8bbb-ccccddddeeee';

		add_filter( 'rest_pre_dispatch', $capture_skus, 20, 3 );
		try {
			$response = $this->push_envelope(
				'create',
				array(
					'status'     => 'processing',
					'line_items' => array( $this->misc_line(), $second_line ),
					'meta_data'  => $this->order_meta(),
				)
			);
		} finally {
			remove_filter( 'rest_pre_dispatch', $capture_skus, 20 );
		}

		// WooCommerce 11.4+ rejects the forced sentinel (a sku that resolves to no product).
		if ( ! Order_Write_Payload::controller_accepts_custom_line_items( 'WC_REST_Orders_Controller' ) ) {
			$this->assertSame( 201, $response->get_status() );
		}
		$this->assertCount( 2, $forwarded_skus );
		$this->assertNotSame( $forwarded_skus[0], $forwarded_skus[1] );
		foreach ( $forwarded_skus as $sku ) {
			$this->assertMatchesRegularExpression(
				'/^wcpos-misc-item-no-sku-lookup-[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/',
				$sku
			);
		}
	}

	public function test_misc_line_forwards_no_sku_when_woocommerce_accepts_custom_lines(): void {
		$this->skip_without_custom_line_items();
		$forwarded = array();
		$capture   = static function ( $result, $server, $request ) use ( &$forwarded ) {
			if ( '/wc/v3/orders' === $request->get_route() ) {
				$forwarded = $request->get_param( 'line_items' );
			}

			return $result;
		};

		add_filter( 'rest_pre_dispatch', $capture, 20, 3 );
		try {
			$response = $this->push_envelope(
				'create',
				array(
					'status'     => 'pending',
					'line_items' => array( $this->misc_line( array( 'sku' => 'GW-1' ) ) ),
					'meta_data'  => $this->order_meta(),
				)
			);
		} finally {
			remove_filter( 'rest_pre_dispatch', $capture, 20 );
		}

		$this->assertCount( 1, $forwarded );
		$this->assertArrayNotHasKey( 'sku', $forwarded[0] );
		$this->assertSame( 201, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$line = $this->single_line( (int) $response->get_data()['document']['id'] );
		$this->assertSame( 0, $line->get_product_id() );
		$this->assertSame( 'GW-1', $line->get_meta( '_sku', true ) );
	}

	public function test_misc_line_added_to_an_existing_order_saves(): void {
		$product = ProductHelper::create_simple_product(
			array(
				'regular_price' => 10,
				'price'         => 10,
			)
		);
		$created = $this->push_envelope(
			'create',
			array(
				'status'     => 'pending',
				'line_items' => array( $this->product_line( $product->get_id() ) ),
				'meta_data'  => $this->order_meta(),
			)
		);
		$this->assertSame( 201, $created->get_status(), wp_json_encode( $created->get_data() ) );
		$order_id = (int) $created->get_data()['document']['id'];
		$line_id  = (int) $created->get_data()['document']['line_items'][0]['id'];

		// The update keeps the stored line and adds a NEW misc line (no id).
		$misc                          = $this->misc_line( array( 'sku' => 'ADD-1' ) );
		$misc['meta_data'][0]['value'] = '88888888-9999-4aaa-8bbb-ccccddddeeee';
		$updated                       = $this->push_envelope(
			'update',
			array(
				'line_items' => array(
					array( 'id' => $line_id ) + $this->product_line( $product->get_id() ),
					$misc,
				),
				'meta_data'  => $this->order_meta(),
			),
			$this->order_revision( $order_id )
		);

		$this->assertSame( 200, $updated->get_status(), wp_json_encode( $updated->get_data() ) );
		$items = array_values( wc_get_order( $order_id )->get_items() );
		$this->assertCount( 2, $items );
		$this->assertSame( array( $product->get_id(), 0 ), array( $items[0]->get_product_id(), $items[1]->get_product_id() ) );
		$this->assertSame( 'ADD-1', $items[1]->get_meta( '_sku', true ) );
	}

	public function test_misc_line_with_a_real_products_sku_stays_a_misc_line_and_moves_no_stock(): void {
		$product = ProductHelper::create_simple_product(
			array(
				'regular_price'  => 10,
				'price'          => 10,
				'manage_stock'   => true,
				'stock_quantity' => 10,
			)
		);
		$product->set_sku( 'REAL-STOCK-1' );
		$product->save();

		// `on-hold` is the pushable status that reduces stock (ADR 0040: the push carries no set_paid).
		$response = $this->push_envelope(
			'create',
			array(
				'status'     => 'on-hold',
				'line_items' => array( $this->misc_line( array( 'sku' => 'REAL-STOCK-1' ) ) ),
				'meta_data'  => $this->order_meta(),
			)
		);

		$this->assertSame( 201, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$line = $this->single_line( (int) $response->get_data()['document']['id'] );
		$this->assertSame( 0, $line->get_product_id() );
		$this->assertSame( 'REAL-STOCK-1', $line->get_meta( '_sku', true ) );
		$this->assertSame( 10.0, (float) wc_get_product( $product->get_id() )->get_stock_quantity() );

		// Control: a REAL line for the same product on the same status does move stock.
		$control = $this->push_envelope(
			'create',
			array(
				'status'     => 'on-hold',
				'line_items' => array(
					array(
						'product_id' => $product->get_id(),
						'quantity'   => 1,
					),
				),
			),
			null,
			'9f2c5e7a-6b8d-4e0f-9a1b-5c6d7e8f9a0b'
		);
		$this->assertSame( 201, $control->get_status(), wp_json_encode( $control->get_data() ) );
		$this->assertSame( 9.0, (float) wc_get_product( $product->get_id() )->get_stock_quantity() );
	}

	public function test_misc_line_with_a_real_variation_id_stays_a_misc_line_and_moves_no_stock(): void {
		$variable  = ProductHelper::create_variation_product();
		$variation = wc_get_product( $variable->get_children()[0] );
		$variation->set_manage_stock( true );
		$variation->set_stock_quantity( 10 );
		$variation->set_sku( 'REAL-VAR-1' );
		$variation->save();

		// `on-hold` is the pushable status that reduces stock (ADR 0040: the push carries no set_paid).
		$response = $this->push_envelope(
			'create',
			array(
				'status'     => 'on-hold',
				'line_items' => array(
					$this->misc_line(
						array(
							'variation_id' => $variation->get_id(),
							'sku'          => 'REAL-VAR-1',
						)
					),
				),
				'meta_data'  => $this->order_meta(),
			)
		);

		$this->assertSame( 201, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$line = $this->single_line( (int) $response->get_data()['document']['id'] );
		$this->assertSame( 0, $line->get_product_id() );
		$this->assertSame( 0, $line->get_variation_id() );
		$this->assertSame( 'REAL-VAR-1', $line->get_meta( '_sku', true ) );
		$this->assertSame( 10.0, (float) wc_get_product( $variation->get_id() )->get_stock_quantity() );

		// Control: a REAL line for the same variation on the same status does move stock.
		$control = $this->push_envelope(
			'create',
			array(
				'status'     => 'on-hold',
				'line_items' => array(
					array(
						'product_id'   => $variable->get_id(),
						'variation_id' => $variation->get_id(),
						'quantity'     => 1,
					),
				),
			),
			null,
			'3a4b5c6d-7e8f-4a9b-8c0d-1e2f3a4b5c6d'
		);
		$this->assertSame( 201, $control->get_status(), wp_json_encode( $control->get_data() ) );
		$this->assertSame( 9.0, (float) wc_get_product( $variation->get_id() )->get_stock_quantity() );
	}

	public function test_existing_misc_line_updated_with_a_real_variation_id_stays_a_misc_line_and_moves_no_stock(): void {
		$variable  = ProductHelper::create_variation_product();
		$variation = wc_get_product( $variable->get_children()[0] );
		$variation->set_manage_stock( true );
		$variation->set_stock_quantity( 10 );
		$variation->set_sku( 'REAL-VAR-2' );
		$variation->save();

		$created = $this->push_envelope(
			'create',
			array(
				'status'     => 'on-hold',
				'line_items' => array( $this->misc_line( array( 'sku' => 'MISC-UPD-1' ) ) ),
				'meta_data'  => $this->order_meta(),
			)
		);
		$this->assertSame( 201, $created->get_status(), wp_json_encode( $created->get_data() ) );
		$document = $created->get_data()['document'];
		$line     = $document['line_items'][0];

		$updated = $this->push_envelope(
			'update',
			array(
				'line_items' => array(
					array(
						'id'           => $line['id'],
						'product_id'   => 0,
						'variation_id' => $variation->get_id(),
						'sku'          => 'MISC-UPD-1',
						'meta_data'    => $line['meta_data'],
					),
				),
				'meta_data'  => $this->order_meta(),
			),
			$this->order_revision( (int) $document['id'] )
		);

		$this->assertSame( 200, $updated->get_status(), wp_json_encode( $updated->get_data() ) );
		$item = $this->single_line( (int) $document['id'] );
		$this->assertSame( 0, $item->get_product_id() );
		$this->assertSame( 0, $item->get_variation_id() );
		$this->assertSame( 'MISC-UPD-1', $item->get_meta( '_sku', true ) );
		$this->assertSame( 10.0, (float) wc_get_product( $variation->get_id() )->get_stock_quantity() );
	}

	public function test_misc_line_with_an_empty_name_saves_as_product_on_woocommerce_with_custom_lines(): void {
		$this->skip_without_custom_line_items();

		$response = $this->push_envelope(
			'create',
			array(
				'status'     => 'pending',
				'line_items' => array( $this->misc_line( array( 'name' => '' ) ) ),
				'meta_data'  => $this->order_meta(),
			)
		);

		$this->assertSame( 201, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$this->assertSame( 'Product', $this->single_line( (int) $response->get_data()['document']['id'] )->get_name() );
	}

	public function test_misc_line_without_a_total_is_rejected_on_woocommerce_with_custom_lines(): void {
		$this->skip_without_custom_line_items();
		$line = $this->misc_line();
		unset( $line['total'] );

		$response = $this->push_envelope(
			'create',
			array(
				'status'     => 'pending',
				'line_items' => array( $line ),
				'meta_data'  => $this->order_meta(),
			)
		);

		$this->assertSame( 400, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$this->assertSame( 'woocommerce_rest_required_product_reference', $response->get_data()['code'] );
	}

	private function skip_without_custom_line_items(): void {
		if ( ! Order_Write_Payload::controller_accepts_custom_line_items( 'WC_REST_Orders_Controller' ) ) {
			$this->markTestSkipped( 'This WooCommerce has no custom line items (added in 11.4).' );
		}
	}

	private function product_line( int $product_id ): array {
		return array(
			'product_id' => $product_id,
			'quantity'   => 1,
			'meta_data'  => array(
				array(
					'key'   => '_woocommerce_pos_uuid',
					'value' => self::LINE_UUID,
				),
			),
		);
	}

	public function test_misc_line_sentinel_literal_sku_is_preserved_as_meta(): void {
		$response = $this->push_envelope(
			'create',
			array(
				'status'     => 'processing',
				'line_items' => array(
					$this->misc_line( array( 'sku' => 'wcpos-misc-item-no-sku-lookup' ) ),
				),
				'meta_data'  => $this->order_meta(),
			)
		);

		$this->assertSame( 201, $response->get_status() );
		$line = $this->single_line( (int) $response->get_data()['document']['id'] );
		$this->assertSame( 'wcpos-misc-item-no-sku-lookup', $line->get_meta( '_sku', true ) );
	}

	public function test_misc_line_non_string_sku_is_rejected_by_wc_v3(): void {
		$response = $this->push_envelope(
			'create',
			array(
				'status'     => 'processing',
				'line_items' => array(
					$this->misc_line( array( 'sku' => array( 'not-a-string' ) ) ),
				),
				'meta_data'  => $this->order_meta(),
			)
		);

		$this->assertSame( 400, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$this->assertSame( 'rest_invalid_param', $response->get_data()['code'] );
	}

	public function test_misc_line_non_array_meta_data_is_rejected_by_wc_v3(): void {
		$response = $this->push_envelope(
			'create',
			array(
				'status'     => 'processing',
				'line_items' => array(
					$this->misc_line(
						array(
							'sku'       => 'MISC-MALFORMED-META',
							'meta_data' => 'not-an-array',
						)
					),
				),
				'meta_data'  => $this->order_meta(),
			)
		);

		$this->assertSame( 400, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$this->assertSame( 'rest_invalid_param', $response->get_data()['code'] );
	}

	public function test_partial_update_line_without_product_id_cannot_be_rebound_by_sku(): void {
		$a = ProductHelper::create_simple_product(
			array(
				'regular_price' => 10,
				'price'         => 10,
			)
		);
		$b = ProductHelper::create_simple_product(
			array(
				'regular_price' => 20,
				'price'         => 20,
			)
		);
		$b->set_sku( 'REBIND-TARGET' );
		$b->save();
		$created = $this->push_envelope(
			'create',
			array(
				'status'     => 'processing',
				'line_items' => array(
					array(
						'product_id' => $a->get_id(),
						'quantity'   => 1,
						'meta_data'  => array(
							array(
								'key'   => '_woocommerce_pos_uuid',
								'value' => self::LINE_UUID,
							),
						),
					),
				),
				'meta_data'  => $this->order_meta(),
			)
		);
		$this->assertSame( 201, $created->get_status() );
		$order_id = (int) $created->get_data()['document']['id'];
		$line_id  = (int) $created->get_data()['document']['line_items'][0]['id'];

		// Partial update: no product_id, foreign sku — v1 stripped the sku for
		// every non-misc shape; the stored line's product must win.
		$updated = $this->push_envelope(
			'update',
			array(
				'line_items' => array(
					array(
						'id'       => $line_id,
						'quantity' => 2,
						'sku'      => 'REBIND-TARGET',
					),
				),
				'meta_data'  => $this->order_meta(),
			),
			$this->order_revision( $order_id )
		);

		$this->assertSame( 200, $updated->get_status() );
		$line = $this->single_line( $order_id );
		$this->assertSame( $a->get_id(), $line->get_product_id() );
		$this->assertSame( 2, $line->get_quantity() );
	}

	public function test_misc_line_posted_sku_overrides_stale_sku_meta(): void {
		$created = $this->push_envelope(
			'create',
			array(
				'status'     => 'processing',
				'line_items' => array( $this->misc_line( array( 'sku' => 'MISC-OLD-SKU' ) ) ),
				'meta_data'  => $this->order_meta(),
			)
		);
		$this->assertSame( 201, $created->get_status() );
		$document = $created->get_data()['document'];
		$line     = $document['line_items'][0];

		$updated = $this->push_envelope(
			'update',
			array(
				'line_items' => array(
					array(
						'id'         => $line['id'],
						'product_id' => 0,
						'sku'        => 'MISC-NEW-SKU',
						'meta_data'  => $line['meta_data'],
					),
				),
				'meta_data'  => $this->order_meta(),
			),
			$this->order_revision( (int) $document['id'] )
		);

		$this->assertSame( 200, $updated->get_status() );
		$this->assertSame( 'MISC-NEW-SKU', $this->single_line( (int) $document['id'] )->get_meta( '_sku', true ) );
	}

	public function test_misc_line_sku_clear_updates_the_sku_meta(): void {
		$created = $this->push_envelope(
			'create',
			array(
				'status'     => 'processing',
				'line_items' => array( $this->misc_line( array( 'sku' => 'MISC-CLEAR-1' ) ) ),
				'meta_data'  => $this->order_meta(),
			)
		);
		$this->assertSame( 201, $created->get_status() );
		$order_id = (int) $created->get_data()['document']['id'];
		$line_id  = (int) $created->get_data()['document']['line_items'][0]['id'];
		$this->assertSame( 'MISC-CLEAR-1', $this->single_line( $order_id )->get_meta( '_sku', true ) );

		// An explicit sku clear on the misc line clears the meta too (v1's
		// maybe_set_item_meta_data replaced _sku with the posted value, '' included).
		$updated = $this->push_envelope(
			'update',
			array(
				'line_items' => array(
					array(
						'id'         => $line_id,
						'product_id' => 0,
						'sku'        => '',
					),
				),
				'meta_data'  => $this->order_meta(),
			),
			$this->order_revision( $order_id )
		);

		$this->assertSame( 200, $updated->get_status() );
		$this->assertSame( '', (string) $this->single_line( $order_id )->get_meta( '_sku', true ) );
	}

	public function test_non_numeric_product_id_is_not_coerced_into_a_misc_line(): void {
		$real = ProductHelper::create_simple_product(
			array(
				'regular_price' => 33,
				'price'         => 33,
			)
		);
		$real->set_sku( 'BOGUS-BAIT-1' );
		$real->save();

		$response = $this->push_envelope(
			'create',
			array(
				'status'     => 'processing',
				'line_items' => array(
					$this->misc_line(
						array(
							'product_id' => 'bogus',
							'sku'        => 'BOGUS-BAIT-1',
						)
					),
				),
				'meta_data'  => $this->order_meta(),
			)
		);

		if ( Order_Write_Payload::controller_accepts_custom_line_items( 'WC_REST_Orders_Controller' ) ) {
			// Had the sku been forwarded, WooCommerce 11.4 would have resolved it to the
			// real product and returned 201, so this 400 proves the sku was stripped.
			$this->assertSame( 400, $response->get_status(), wp_json_encode( $response->get_data() ) );
			$this->assertSame( 'woocommerce_rest_invalid_product_id', $response->get_data()['code'] );
			$this->assertSame( array(), wc_get_orders( array( 'limit' => -1, 'return' => 'ids' ) ) );

			return;
		}

		// Not misc → the sku is stripped (no catalog rebinding) and no misc
		// artifacts are injected; wc/v3 coerces the malformed reference to a
		// product-less line, exactly as it would for any non-POS client.
		$this->assertSame( 201, $response->get_status() );
		$line = $this->single_line( (int) $response->get_data()['document']['id'] );
		$this->assertSame( 0, $line->get_product_id() );
		$this->assertSame( '5.00', $line->get_subtotal() );
		$this->assertSame( '', (string) $line->get_meta( '_sku', true ) );
	}

	/**
	 * A removed VARIATION line is removed. The client tombstones a settled line by
	 * re-posting the full line with `product_id: null` — acked `variation_id`, `sku`
	 * and meta still on it. That shape read as an unchanged variation binding to the
	 * identity dedupe, which dropped `product_id` from the forward, so wc/v3 never saw
	 * its remove-this-line marker and the variation came back on every save (1.10.0+).
	 */
	public function test_removed_variation_line_posted_in_full_is_removed(): void {
		$variable  = ProductHelper::create_variation_product();
		$variation = wc_get_product( $variable->get_children()[0] );

		$created = $this->push_envelope(
			'create',
			array(
				'status'     => 'processing',
				'line_items' => array(
					array(
						'product_id'   => $variable->get_id(),
						'variation_id' => $variation->get_id(),
						'quantity'     => 1,
						'meta_data'    => array(
							array(
								'key'   => '_woocommerce_pos_uuid',
								'value' => self::LINE_UUID,
							),
						),
					),
				),
				'meta_data'  => $this->order_meta(),
			)
		);
		$this->assertSame( 201, $created->get_status() );
		$order_id = (int) $created->get_data()['document']['id'];
		$acked    = $created->get_data()['document']['line_items'][0];
		$this->assertSame( $variation->get_id(), (int) $acked['variation_id'] );

		// The client's tombstone: the acked line, verbatim, with product_id nulled.
		$tombstone               = $acked;
		$tombstone['product_id'] = null;

		$removed = $this->push_envelope(
			'update',
			array(
				'line_items' => array( $tombstone ),
				'meta_data'  => $this->order_meta(),
			),
			$this->order_revision( $order_id )
		);
		$this->assertSame( 200, $removed->get_status() );
		$this->assertCount( 0, wc_get_order( $order_id )->get_items() );
		$this->assertCount( 0, $removed->get_data()['document']['line_items'] );
	}

	public function test_misc_line_survives_a_quantity_update_and_null_as_delete_still_works(): void {
		$created = $this->push_envelope(
			'create',
			array(
				'status'     => 'processing',
				'line_items' => array( $this->misc_line( array( 'sku' => 'MISC-KEEP-1' ) ) ),
				'meta_data'  => $this->order_meta(),
			)
		);
		$this->assertSame( 201, $created->get_status() );
		$order_id = (int) $created->get_data()['document']['id'];
		$line_id  = (int) $created->get_data()['document']['line_items'][0]['id'];

		// Quantity update on the misc line, client shape (sku + uuid meta re-sent).
		$updated = $this->push_envelope(
			'update',
			array(
				'line_items' => array(
					array(
						'id'         => $line_id,
						'product_id' => 0,
						'sku'        => 'MISC-KEEP-1',
						'quantity'   => 3,
						'subtotal'   => '15.00',
						'total'      => '15.00',
						'meta_data'  => array(
							array(
								'key'   => '_woocommerce_pos_uuid',
								'value' => self::LINE_UUID,
							),
						),
					),
				),
				'meta_data'  => $this->order_meta(),
			),
			$this->order_revision( $order_id )
		);
		$this->assertSame( 200, $updated->get_status() );
		$line = $this->single_line( $order_id );
		$this->assertSame( 3, $line->get_quantity() );
		$this->assertSame( 0, $line->get_product_id() );
		$this->assertSame( self::LINE_UUID, $line->get_meta( '_woocommerce_pos_uuid', true ) );

		// wc/v3's null-as-delete marker must remain untouched by the normalization.
		$removed = $this->push_envelope(
			'update',
			array(
				'line_items' => array(
					array(
						'id'         => $line_id,
						'product_id' => null,
					),
				),
				'meta_data'  => $this->order_meta(),
			),
			$this->order_revision( $order_id )
		);
		$this->assertSame( 200, $removed->get_status() );
		$this->assertCount( 0, wc_get_order( $order_id )->get_items() );
	}
}
