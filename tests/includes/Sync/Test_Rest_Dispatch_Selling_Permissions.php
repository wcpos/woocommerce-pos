<?php
/**
 * Route-dispatch pins for the discount and coupon permissions on a v2 order push (roadmap#625).
 *
 * A POS user without `apply_woocommerce_pos_discounts` cannot add or raise a quick discount, and
 * one without `apply_woocommerce_pos_coupons` cannot add a store coupon. On an open sale the
 * store drops only that change and the ack names it under `refused`; on a sale that already
 * carries a payment the change is kept and reported. These pins drive the real push route and
 * read storage back on a fresh order.
 *
 * @package WCPOS\WooCommercePOS\Tests\Sync
 */

namespace WCPOS\WooCommercePOS\Tests\Sync;

// phpcs:disable Squiz.Commenting, Generic.Commenting -- Compact pin scenarios.

use WC_Coupon;
use WC_Order_Item_Coupon;
use WCPOS\WooCommercePOS\Services\Quick_Discount;
use WCPOS\WooCommercePOS\Sync\Api;
use WCPOS\WooCommercePOS\Sync\Meta_Normalizer;
use WCPOS\WooCommercePOS\Sync\Order_Serializer;
use WCPOS\WooCommercePOS\Tests\Helpers\Money_Route_Envelope;
use WP_REST_Request;

/**
 * @covers \WCPOS\WooCommercePOS\Services\Selling_Guard
 * @covers \WCPOS\WooCommercePOS\API\V2\Writers\Order_Writer
 * @covers \WCPOS\WooCommercePOS\API\V2\Write_Controller
 */
class Test_Rest_Dispatch_Selling_Permissions extends Sync_REST_Store_Test_Case {
	use Money_Route_Envelope;

	protected const REC = '5b2e8c1d-4a7f-4e3b-9c6d-2e1f0a9b8c7d';
	private $mutation_seq = 0;

	public function setUp(): void {
		parent::setUp();
		$_SERVER['HTTP_X_WCPOS'] = '1';
	}

	public function tearDown(): void {
		unset( $_SERVER['HTTP_X_WCPOS'] );
		parent::tearDown();
	}

	protected function push_envelope( string $operation, array $payload, $base_revision = null ) {
		$envelope = array(
			'mutationId'   => sprintf( 'a7b8c9d0-6666-4777-8888-%012d', ++$this->mutation_seq ),
			'operation'    => $operation,
			'collection'   => 'orders',
			'recordId'     => self::REC,
			'baseRevision' => $base_revision,
			'payload'      => $payload,
		);
		$request  = $this->wp_rest_post_request( '/' . Api::ROUTE_NAMESPACE . '/push/orders' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_header( 'X-WCPOS-Protocol', '3' );
		$request->set_body( (string) wp_json_encode( $envelope ) );

		return $this->server->dispatch( $request );
	}

	protected function order_document( int $order_id ): array {
		$request = new WP_REST_Request( 'GET', '/wc/v3/orders/' . $order_id );
		$request->set_param( 'dp', '6' );
		$data = Meta_Normalizer::normalize( rest_do_request( $request )->get_data() );

		return Order_Serializer::add_pos_links( $data, wc_get_order( $order_id ) );
	}

	protected function order_revision( int $order_id ): string {
		return Order_Serializer::canonical_revision( $this->order_document( $order_id ) );
	}

	protected function uuid_meta(): array {
		return array(
			array(
				'key'   => '_woocommerce_pos_uuid',
				'value' => self::REC,
			),
		);
	}

	/** An order the till already pushed: known uuid, the given status, one product line. */
	protected function make_order( string $status, int $quantity = 2 ): int {
		$order = wc_create_order();
		$order->add_product( $this->product(), $quantity );
		$order->set_created_via( 'woocommerce-pos' );
		$order->calculate_totals();
		$order->set_status( $status );
		$order->update_meta_data( '_woocommerce_pos_uuid', self::REC );
		$order->save();

		return $order->get_id();
	}

	protected function product( string $price = '10' ): \WC_Product {
		return \Automattic\WooCommerce\RestApi\UnitTests\Helpers\ProductHelper::create_simple_product(
			array(
				'regular_price' => $price,
				'price'         => $price,
			)
		);
	}

	protected function store_coupon( string $code ): void {
		$coupon = new WC_Coupon();
		$coupon->set_code( $code );
		$coupon->set_discount_type( 'fixed_cart' );
		$coupon->set_amount( 1 );
		$coupon->save();
	}

	private function quick_line( string $amount, ?string $label = null ): array {
		$intent = array(
			'discount_type' => 'fixed_cart',
			'amount'        => $amount,
		);
		if ( null !== $label ) {
			$intent['label'] = $label;
		}

		return array(
			'code'      => 'pos-discount',
			'meta_data' => array(
				array(
					'key'   => Quick_Discount::META_KEY,
					'value' => $intent,
				),
			),
		);
	}

	/** Push a coupon-line change on the order, with whatever else the push carries. */
	private function push_coupons( int $order_id, array $coupon_lines, array $extra = array() ) {
		$payload = array_merge(
			array(
				'coupon_lines' => $coupon_lines,
				'meta_data'    => $this->uuid_meta(),
			),
			$extra
		);

		return $this->push_envelope( 'update', $payload, $this->order_revision( $order_id ) );
	}

	/** Store a quick discount of the given amount through a push the user may make. */
	private function seed_discount( int $order_id, string $amount ): void {
		$response = $this->push_coupons( $order_id, array( $this->quick_line( $amount ) ) );
		$this->assertSame( 200, $response->get_status(), 'Response: ' . wp_json_encode( $response->get_data() ) );
		$this->assertSame( $amount, $this->stored_intent( $order_id )['amount'] );
	}

	private function deny( string $cap ): void {
		wp_get_current_user()->add_cap( $cap, false );
	}

	/** @return WC_Order_Item_Coupon[] */
	private function coupons( int $order_id ): array {
		return array_values( wc_get_order( $order_id )->get_coupons() );
	}

	private function stored_intent( int $order_id ): ?array {
		$coupons = $this->coupons( $order_id );
		$this->assertCount( 1, $coupons );

		return Quick_Discount::intent_from_item( $coupons[0] );
	}

	private function refusal( string $permission, bool $kept ): array {
		if ( 'apply_woocommerce_pos_discounts' === $permission ) {
			return array(
				'permission' => $permission,
				'code'       => 'wcpos_discount_not_permitted',
				'message'    => 'You are not allowed to give discounts.',
				'kept'       => $kept,
			);
		}

		return array(
			'permission' => $permission,
			'code'       => 'wcpos_coupon_not_permitted',
			'message'    => 'You are not allowed to apply coupons.',
			'kept'       => $kept,
		);
	}

	/** Notes on the order whose plain text starts with the prefix. */
	private function notes_starting( int $order_id, string $prefix ): array {
		return array_values(
			array_filter(
				wc_get_order_notes( array( 'order_id' => $order_id ) ),
				static function ( $note ) use ( $prefix ) {
					return 0 === strpos( wp_strip_all_tags( $note->content ), $prefix );
				}
			)
		);
	}

	public function test_selling_discount_open_sale_without_permission_drops_only_the_discount(): void {
		// Arrange.
		$order_id = $this->make_order( 'pos-open', 2 );
		$item_id  = array_key_first( wc_get_order( $order_id )->get_items() );
		$this->deny( 'apply_woocommerce_pos_discounts' );
		$logged  = array();
		$capture = static function ( $enabled, $message ) use ( &$logged ) {
			$logged[] = $message;
			return $enabled;
		};
		add_filter( 'wcpos_logging', $capture, 10, 2 );

		// Act.
		try {
			$response = $this->push_coupons(
				$order_id,
				array( $this->quick_line( '2' ) ),
				array(
					'line_items' => array(
						array(
							'id'       => $item_id,
							'quantity' => 3,
						),
					),
				)
			);
		} finally {
			remove_filter( 'wcpos_logging', $capture, 10 );
		}

		// Assert.
		$this->assertSame( 200, $response->get_status(), 'Response: ' . wp_json_encode( $response->get_data() ) );
		$this->assertSame( 3, wc_get_order( $order_id )->get_item( $item_id )->get_quantity() );
		$this->assertSame( array(), $this->coupons( $order_id ) );
		$this->assertSame( array( $this->refusal( 'apply_woocommerce_pos_discounts', false ) ), $response->get_data()['refused'] );
		$this->assertCount( 0, $this->notes_starting( $order_id, 'Kept without permission' ) );
		$lines = wp_json_encode( $logged );
		$this->assertStringNotContainsString( 'not_permitted', $lines, 'Logged: ' . $lines );
	}

	public function test_selling_coupon_open_sale_without_permission_keeps_the_permitted_discount(): void {
		// Arrange.
		$order_id = $this->make_order( 'pos-open', 2 );
		$this->store_coupon( 'store-coupon' );
		$this->deny( 'apply_woocommerce_pos_coupons' );

		// Act.
		$response = $this->push_coupons( $order_id, array( $this->quick_line( '2' ), array( 'code' => 'store-coupon' ) ) );

		// Assert.
		$this->assertSame( 200, $response->get_status(), 'Response: ' . wp_json_encode( $response->get_data() ) );
		$coupons = $this->coupons( $order_id );
		$this->assertCount( 1, $coupons );
		$this->assertSame( 'pos-discount', $coupons[0]->get_code() );
		$this->assertSame( '2', Quick_Discount::intent_from_item( $coupons[0] )['amount'] );
		$this->assertSame( '18.00', wc_get_order( $order_id )->get_total() );
		$this->assertSame( array( $this->refusal( 'apply_woocommerce_pos_coupons', false ) ), $response->get_data()['refused'] );
	}

	public function test_selling_coupon_on_a_stored_quick_discount_code_without_permission_is_refused(): void {
		// Arrange.
		$order_id = $this->make_order( 'pos-open', 2 );
		$this->seed_discount( $order_id, '1' );
		$coupon = new WC_Coupon();
		$coupon->set_code( 'pos-discount' );
		$coupon->set_discount_type( 'fixed_cart' );
		$coupon->set_amount( 15 );
		$coupon->save();
		$this->deny( 'apply_woocommerce_pos_coupons' );
		$this->deny( 'apply_woocommerce_pos_discounts' );

		// Swapping the stored quick discount for a coupon under its code: the removal needs no permission, the coupon is refused.
		// Act.
		$response = $this->push_coupons(
			$order_id,
			array(
				array(
					'code'          => 'pos-discount',
					'discount_type' => 'percent',
				),
			)
		);

		// Assert.
		$this->assertSame( 200, $response->get_status(), 'Response: ' . wp_json_encode( $response->get_data() ) );
		$this->assertSame( array( $this->refusal( 'apply_woocommerce_pos_coupons', false ) ), $response->get_data()['refused'] );
		$this->assertSame( '20.00', wc_get_order( $order_id )->get_total() );
		$this->assertSame( array(), $this->coupons( $order_id ) );
	}

	public function test_selling_discount_change_without_permission_restores_the_stored_discount(): void {
		// Arrange: 20.00 of goods with a stored 10.00 quick discount.
		$order_id = $this->make_order( 'pos-open', 2 );
		$this->seed_discount( $order_id, '10' );
		$this->deny( 'apply_woocommerce_pos_discounts' );

		// Act.
		$response = $this->push_coupons( $order_id, array( $this->quick_line( '20' ) ) );

		// Assert.
		$this->assertSame( 200, $response->get_status(), 'Response: ' . wp_json_encode( $response->get_data() ) );
		$this->assertSame(
			array(
				'discount_type' => 'fixed_cart',
				'amount'        => '10',
			),
			$this->stored_intent( $order_id )
		);
		$this->assertSame( '10.00', wc_get_order( $order_id )->get_total() );
		$this->assertSame( array( $this->refusal( 'apply_woocommerce_pos_discounts', false ) ), $response->get_data()['refused'] );
	}

	public function test_selling_discount_label_only_change_is_not_refused(): void {
		// Arrange.
		$order_id = $this->make_order( 'pos-open', 2 );
		$this->seed_discount( $order_id, '10' );
		$this->deny( 'apply_woocommerce_pos_discounts' );

		// Act.
		$response = $this->push_coupons( $order_id, array( $this->quick_line( '10', 'Staff' ) ) );

		// Assert.
		$this->assertSame( 200, $response->get_status(), 'Response: ' . wp_json_encode( $response->get_data() ) );
		$this->assertSame(
			array(
				'discount_type' => 'fixed_cart',
				'amount'        => '10',
				'label'         => 'Staff',
			),
			$this->stored_intent( $order_id )
		);
		$this->assertSame( array( 'document', 'currentRevision' ), array_keys( $response->get_data() ) );
	}

	public function test_selling_discount_removal_is_not_refused(): void {
		// Arrange.
		$order_id = $this->make_order( 'pos-open', 2 );
		$this->seed_discount( $order_id, '10' );
		$coupon_id = $this->coupons( $order_id )[0]->get_id();
		$this->deny( 'apply_woocommerce_pos_discounts' );

		// Act: the till's deletion marker for the synced line.
		$response = $this->push_coupons(
			$order_id,
			array(
				array(
					'id'   => $coupon_id,
					'code' => null,
				),
			)
		);

		// Assert.
		$this->assertSame( 200, $response->get_status(), 'Response: ' . wp_json_encode( $response->get_data() ) );
		$this->assertSame( array(), $this->coupons( $order_id ) );
		$this->assertSame( '20.00', wc_get_order( $order_id )->get_total() );
		$this->assertSame( array( 'document', 'currentRevision' ), array_keys( $response->get_data() ) );
	}

	public function test_selling_discount_unchanged_repush_is_not_refused(): void {
		// Arrange: the full document the till holds, stored discount and all.
		$order_id = $this->make_order( 'pos-open', 2 );
		$this->seed_discount( $order_id, '10' );
		$this->deny( 'apply_woocommerce_pos_discounts' );
		$document                  = $this->order_document( $order_id );
		$document['customer_note'] = 'Gift wrap please';

		// Act.
		$response = $this->push_envelope( 'update', $document, $this->order_revision( $order_id ) );

		// Assert.
		$this->assertSame( 200, $response->get_status(), 'Response: ' . wp_json_encode( $response->get_data() ) );
		$this->assertSame( 'Gift wrap please', wc_get_order( $order_id )->get_customer_note() );
		$this->assertSame( '10', $this->stored_intent( $order_id )['amount'] );
		$this->assertSame( array( 'document', 'currentRevision' ), array_keys( $response->get_data() ) );
	}

	public function test_selling_create_without_permissions_drops_discount_and_coupon(): void {
		// Arrange.
		$this->store_coupon( 'store-coupon' );
		$this->deny( 'apply_woocommerce_pos_discounts' );
		$this->deny( 'apply_woocommerce_pos_coupons' );
		$payload = array(
			'line_items'   => array(
				array(
					'product_id' => $this->product()->get_id(),
					'quantity'   => 2,
				),
			),
			'coupon_lines' => array( $this->quick_line( '2' ), array( 'code' => 'store-coupon' ) ),
			'meta_data'    => $this->uuid_meta(),
		);

		// Act.
		$response = $this->push_envelope( 'create', $payload );

		// Assert.
		$this->assertSame( 201, $response->get_status(), 'Response: ' . wp_json_encode( $response->get_data() ) );
		$order_id = (int) $response->get_data()['document']['id'];
		$this->assertSame( array(), $this->coupons( $order_id ) );
		$this->assertSame( '20.00', wc_get_order( $order_id )->get_total() );
		$this->assertSame(
			array(
				$this->refusal( 'apply_woocommerce_pos_discounts', false ),
				$this->refusal( 'apply_woocommerce_pos_coupons', false ),
			),
			$response->get_data()['refused']
		);
	}

	public function test_selling_discount_on_a_sale_carrying_a_payment_is_kept_and_reported(): void {
		// Arrange: 10.00 of goods with 1.00 cash recorded, so the sale is part-paid.
		$order_id = $this->make_order( 'pos-open', 1 );
		$recorded = $this->record_cash( $order_id, '1.00' );
		$this->assertSame( 200, $recorded->get_status(), 'Response: ' . wp_json_encode( $recorded->get_data() ) );
		$this->assertSame( 'pos-partial', wc_get_order( $order_id )->get_status() );
		$this->deny( 'apply_woocommerce_pos_discounts' );
		$logged  = array();
		$capture = static function ( $enabled, $message ) use ( &$logged ) {
			$logged[] = $message;
			return $enabled;
		};
		add_filter( 'wcpos_logging', $capture, 10, 2 );

		// Act.
		try {
			$response = $this->push_coupons( $order_id, array( $this->quick_line( '2' ) ) );
		} finally {
			remove_filter( 'wcpos_logging', $capture, 10 );
		}

		// Assert.
		$this->assertSame( 200, $response->get_status(), 'Response: ' . wp_json_encode( $response->get_data() ) );
		$this->assertSame( '2', $this->stored_intent( $order_id )['amount'] );
		$this->assertSame( '8.00', wc_get_order( $order_id )->get_total() );
		$this->assertSame( array( $this->refusal( 'apply_woocommerce_pos_discounts', true ) ), $response->get_data()['refused'] );
		$this->assertCount( 1, $this->notes_starting( $order_id, 'Kept without permission because the sale already carries a payment: You are not allowed to give discounts.' ) );
		$expected = sprintf( 'WCPOS order #%d: wcpos_discount_not_permitted kept without apply_woocommerce_pos_discounts because the sale carries a payment.', $order_id );
		$lines    = array_filter(
			$logged,
			static function ( $message ) use ( $expected ) {
				return 0 === strpos( (string) $message, $expected );
			}
		);
		$this->assertCount( 1, $lines, 'Logged: ' . wp_json_encode( $logged ) );
	}

	public function test_selling_discount_with_permission_ack_is_unchanged(): void {
		// Arrange.
		$order_id = $this->make_order( 'pos-open', 2 );

		// Act.
		$response = $this->push_coupons( $order_id, array( $this->quick_line( '2' ) ) );

		// Assert.
		$this->assertSame( 200, $response->get_status(), 'Response: ' . wp_json_encode( $response->get_data() ) );
		$this->assertSame( array( 'document', 'currentRevision' ), array_keys( $response->get_data() ) );
		$this->assertSame( '2', $this->stored_intent( $order_id )['amount'] );
		$this->assertSame( '18.00', wc_get_order( $order_id )->get_total() );
	}

	/**
	 * The offline edge (pinned, not fixed). A till holding stale permissions gives a 2.00
	 * discount offline and defers cash for the discounted 8.00. The push reaches the store
	 * first: the sale is open, so the discount is dropped and the total stays 10.00. The cash
	 * then lands for 8.00 and the sale is left part-paid with a 2.00 balance.
	 */
	public function test_selling_offline_edge_cash_for_the_stripped_discount_leaves_a_balance(): void {
		// Arrange.
		$order_id = $this->make_order( 'pos-open', 1 );
		$this->deny( 'apply_woocommerce_pos_discounts' );

		// Act.
		$pushed   = $this->push_coupons( $order_id, array( $this->quick_line( '2' ) ) );
		$recorded = $this->record_cash( $order_id, '8.00' );

		// Assert.
		$this->assertSame( 200, $pushed->get_status(), 'Response: ' . wp_json_encode( $pushed->get_data() ) );
		$this->assertSame( array( $this->refusal( 'apply_woocommerce_pos_discounts', false ) ), $pushed->get_data()['refused'] );
		$this->assertSame( 200, $recorded->get_status(), 'Response: ' . wp_json_encode( $recorded->get_data() ) );
		$order = wc_get_order( $order_id );
		$this->assertSame( '10.00', $order->get_total() );
		$this->assertNotSame( 'completed', $order->get_status() );
		$this->assertSame( 'pos-partial', $order->get_status() );
	}

	protected function cash_payment( string $amount ): array {
		return array(
			'id'        => wp_generate_uuid4(),
			'method_id' => 'pos_cash',
			'amount'    => $amount,
			'currency'  => get_woocommerce_currency(),
		);
	}

	protected function record_cash( int $order_id, string $amount ) {
		$record = $this->wp_rest_post_request( '/wcpos/v2/orders/' . $order_id . '/payments' );
		$record->set_body_params( $this->envelope( $order_id, array( 'payment' => $this->cash_payment( $amount ) ) ) );

		return $this->server->dispatch( $record );
	}
}
