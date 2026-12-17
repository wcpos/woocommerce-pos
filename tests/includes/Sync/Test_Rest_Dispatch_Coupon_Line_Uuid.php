<?php
/**
 * Route-dispatch pins: a coupon line the till posts keeps the till's line uuid.
 *
 * The till pairs its pushed lines with the acked ones by the line's own
 * `_woocommerce_pos_uuid` and nothing else (graft-server-line-identity.ts). wc/v3
 * applies coupon_lines by code (remove-and-reapply), so the posted meta_data never
 * reached the coupon item: the store minted a fresh uuid on the next read and the
 * till could not pair the line it authored with the one the store kept.
 *
 * @package WCPOS\WooCommercePOS\Tests\Sync
 */

namespace WCPOS\WooCommercePOS\Tests\Sync;

// phpcs:disable Squiz.Commenting, Generic.Commenting -- Compact pin scenarios.

use Automattic\WooCommerce\RestApi\UnitTests\Helpers\ProductHelper;
use WCPOS\WooCommercePOS\Sync\Api;
use WCPOS\WooCommercePOS\Sync\Meta_Normalizer;
use WCPOS\WooCommercePOS\Sync\Order_Serializer;
use WCPOS\WooCommercePOS\Sync\Pos_Uuid;
use WC_Coupon;
use WP_REST_Request;

/**
 * @covers \WCPOS\WooCommercePOS\API\V2\Writers\Order_Writer
 */
class Test_Rest_Dispatch_Coupon_Line_Uuid extends Sync_REST_Store_Test_Case {
	private const REC        = '8e1b4d6f-5a7c-4d9e-8fb0-4a5b6c7d8e9f';
	private const FIRST_UUID = '1a2b3c4d-1111-4222-8333-444455556666';
	private const NEW_UUID   = '9f8e7d6c-5555-4666-8777-888899990000';
	private $mutation_seq    = 0;

	public function setUp(): void {
		parent::setUp();
		wp_set_current_user( $this->factory->user->create( array( 'role' => 'administrator' ) ) );
		$_SERVER['HTTP_X_WCPOS'] = '1';
	}

	public function tearDown(): void {
		unset( $_SERVER['HTTP_X_WCPOS'] );
		parent::tearDown();
	}

	private function make_coupon( string $code, float $amount ): void {
		$coupon = new WC_Coupon();
		$coupon->set_code( $code );
		$coupon->set_discount_type( 'fixed_cart' );
		$coupon->set_amount( $amount );
		$coupon->save();
	}

	private function push_envelope( string $operation, array $payload, $base_revision = null ) {
		$envelope = array(
			'mutationId'   => sprintf( 'd4e5f6a7-4444-4555-8666-%012d', ++$this->mutation_seq ),
			'operation'    => $operation,
			'collection'   => 'orders',
			'recordId'     => self::REC,
			'baseRevision' => $base_revision,
			'payload'      => $payload,
		);
		$request  = $this->wp_rest_post_request( '/' . Api::ROUTE_NAMESPACE . '/push/orders' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( (string) wp_json_encode( $envelope ) );

		return $this->server->dispatch( $request );
	}

	private function order_revision( int $order_id ): string {
		$request = new WP_REST_Request( 'GET', '/wc/v3/orders/' . $order_id );
		$request->set_param( 'dp', '6' );
		$data = Meta_Normalizer::normalize( rest_do_request( $request )->get_data() );
		$data = Order_Serializer::add_pos_links( $data, wc_get_order( $order_id ) );

		return Order_Serializer::canonical_revision( $data );
	}

	private static function uuid_meta( string $uuid ): array {
		return array(
			array(
				'key'   => Pos_Uuid::META_KEY,
				'value' => $uuid,
			),
		);
	}

	/** Each acked coupon line's uuid, keyed by code. */
	private static function acked_uuids( $response ): array {
		$uuids = array();
		foreach ( $response->get_data()['document']['coupon_lines'] as $line ) {
			$uuids[ $line['code'] ] = Pos_Uuid::read_valid_uuid_from_meta( $line['meta_data'] );
		}
		ksort( $uuids );

		return $uuids;
	}

	/** Each stored coupon item's uuid, keyed by code. */
	private static function stored_uuids( int $order_id ): array {
		$uuids = array();
		foreach ( wc_get_order( $order_id )->get_items( 'coupon' ) as $item ) {
			$uuids[ $item->get_code() ] = $item->get_meta( Pos_Uuid::META_KEY, true );
		}
		ksort( $uuids );

		return $uuids;
	}

	/** A pending sale with one $10 line and the till's pin10 coupon line; returns the create response. */
	private function create_couponed_order() {
		$this->make_coupon( 'pin10', 1.00 );
		$product = ProductHelper::create_simple_product(
			array(
				'regular_price' => 10,
				'price'         => 10,
			)
		);

		return $this->push_envelope(
			'create',
			array(
				'status'       => 'pending',
				'line_items'   => array(
					array(
						'product_id' => $product->get_id(),
						'quantity'   => 1,
					),
				),
				'coupon_lines' => array(
					array(
						'code'      => 'pin10',
						'meta_data' => self::uuid_meta( self::FIRST_UUID ),
					),
				),
				'meta_data'    => self::uuid_meta( self::REC ),
			)
		);
	}

	public function test_create_keeps_the_posted_coupon_line_uuid(): void {
		$response = $this->create_couponed_order();

		$this->assertSame( 201, $response->get_status() );
		$this->assertSame( array( 'pin10' => self::FIRST_UUID ), self::acked_uuids( $response ) );
		$this->assertSame( array( 'pin10' => self::FIRST_UUID ), self::stored_uuids( (int) $response->get_data()['document']['id'] ) );
	}

	public function test_update_adding_a_coupon_keeps_both_posted_coupon_line_uuids(): void {
		$created  = $this->create_couponed_order()->get_data()['document'];
		$order_id = (int) $created['id'];
		$this->make_coupon( 'pin20', 2.00 );

		$response = $this->push_envelope(
			'update',
			array(
				'coupon_lines' => array(
					array(
						'id'        => $created['coupon_lines'][0]['id'],
						'code'      => 'pin10',
						'meta_data' => self::uuid_meta( self::FIRST_UUID ),
					),
					array(
						'code'      => 'pin20',
						'meta_data' => self::uuid_meta( self::NEW_UUID ),
					),
				),
				'meta_data'    => self::uuid_meta( self::REC ),
			),
			$this->order_revision( $order_id )
		);

		$this->assertSame( 200, $response->get_status() );
		$expected = array(
			'pin10' => self::FIRST_UUID,
			'pin20' => self::NEW_UUID,
		);
		$this->assertSame( $expected, self::acked_uuids( $response ) );
		$this->assertSame( $expected, self::stored_uuids( $order_id ) );
		$this->assertSame( '7.00', wc_get_order( $order_id )->get_total() );
	}

	public function test_coupon_line_posted_without_a_uuid_gets_a_store_made_one(): void {
		$created  = $this->create_couponed_order()->get_data()['document'];
		$order_id = (int) $created['id'];
		$this->make_coupon( 'pin20', 2.00 );

		$response = $this->push_envelope(
			'update',
			array(
				'coupon_lines' => array(
					array(
						'code'      => 'pin10',
						'meta_data' => self::uuid_meta( self::FIRST_UUID ),
					),
					array( 'code' => 'pin20' ),
				),
				'meta_data'    => self::uuid_meta( self::REC ),
			),
			$this->order_revision( $order_id )
		);

		$this->assertSame( 200, $response->get_status() );
		$acked = self::acked_uuids( $response );
		$this->assertSame( self::FIRST_UUID, $acked['pin10'] );
		$this->assertTrue( Pos_Uuid::is_uuid( $acked['pin20'] ) );
		$this->assertNotSame( self::FIRST_UUID, $acked['pin20'] );
		$this->assertSame( $acked, self::stored_uuids( $order_id ) );
	}

	/** One uuid posted on two codes would make two lines look like one: neither keeps it. */
	public function test_a_uuid_posted_on_two_coupon_codes_is_kept_on_neither(): void {
		$created  = $this->create_couponed_order()->get_data()['document'];
		$order_id = (int) $created['id'];
		$this->make_coupon( 'pin20', 2.00 );

		$response = $this->push_envelope(
			'update',
			array(
				'coupon_lines' => array(
					array(
						'code'      => 'pin10',
						'meta_data' => self::uuid_meta( self::NEW_UUID ),
					),
					array(
						'code'      => 'pin20',
						'meta_data' => self::uuid_meta( self::NEW_UUID ),
					),
				),
				'meta_data'    => self::uuid_meta( self::REC ),
			),
			$this->order_revision( $order_id )
		);

		$this->assertSame( 200, $response->get_status() );
		$acked = self::acked_uuids( $response );
		$this->assertCount( 2, array_unique( $acked ) );
		$this->assertNotContains( self::NEW_UUID, $acked );
		$this->assertSame( $acked, self::stored_uuids( $order_id ) );
	}

	/** Line items, fees and shipping lines already keep a posted uuid: wc/v3 applies their meta_data. */
	public function test_new_product_fee_and_shipping_lines_keep_their_posted_uuids(): void {
		$created  = $this->create_couponed_order()->get_data()['document'];
		$order_id = (int) $created['id'];
		$product  = ProductHelper::create_simple_product(
			array(
				'regular_price' => 5,
				'price'         => 5,
			)
		);
		$uuids    = array(
			'line_items'     => '2b3c4d5e-1111-4222-8333-444455556666',
			'fee_lines'      => '3c4d5e6f-1111-4222-8333-444455556666',
			'shipping_lines' => '4d5e6f7a-1111-4222-8333-444455556666',
		);

		$response = $this->push_envelope(
			'update',
			array(
				'line_items'     => array(
					array(
						'id'         => $created['line_items'][0]['id'],
						'product_id' => $created['line_items'][0]['product_id'],
						'quantity'   => 1,
					),
					array(
						'product_id' => $product->get_id(),
						'quantity'   => 1,
						'meta_data'  => self::uuid_meta( $uuids['line_items'] ),
					),
				),
				'fee_lines'      => array(
					array(
						'name'      => 'Bag',
						'total'     => '1.00',
						'meta_data' => self::uuid_meta( $uuids['fee_lines'] ),
					),
				),
				'shipping_lines' => array(
					array(
						'method_id'    => 'flat_rate',
						'method_title' => 'Flat rate',
						'total'        => '2.00',
						'meta_data'    => self::uuid_meta( $uuids['shipping_lines'] ),
					),
				),
				'meta_data'      => self::uuid_meta( self::REC ),
			),
			$this->order_revision( $order_id )
		);

		$this->assertSame( 200, $response->get_status() );
		$document = $response->get_data()['document'];
		$this->assertSame( $uuids['line_items'], Pos_Uuid::read_valid_uuid_from_meta( end( $document['line_items'] )['meta_data'] ) );
		$this->assertSame( $uuids['fee_lines'], Pos_Uuid::read_valid_uuid_from_meta( $document['fee_lines'][0]['meta_data'] ) );
		$this->assertSame( $uuids['shipping_lines'], Pos_Uuid::read_valid_uuid_from_meta( $document['shipping_lines'][0]['meta_data'] ) );
	}
}
