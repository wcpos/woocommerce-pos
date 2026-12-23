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

use ReflectionProperty;
use WC_Coupon;
use WC_Order_Item_Coupon;
use WC_Payment_Gateways;
use WCPOS\WooCommercePOS\Gateways;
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
	private const PRICES       = 'edit_woocommerce_pos_prices';
	private const DISCOUNTS    = 'apply_woocommerce_pos_discounts';
	private const COUPONS      = 'apply_woocommerce_pos_coupons';
	private const CUSTOM_LINES = 'add_woocommerce_pos_custom_lines';
	private const TAXES        = 'edit_woocommerce_pos_taxes';
	private $mutation_seq = 0;
	private $gateways_built_early = false;

	public function setUp(): void {
		parent::setUp();
		$_SERVER['HTTP_X_WCPOS'] = '1';
	}

	public function tearDown(): void {
		unset( $_SERVER['HTTP_X_WCPOS'] );
		remove_all_filters( 'wcpos_selling_reference' );
		remove_all_filters( 'wcpos_get_store' );
		if ( $this->gateways_built_early ) {
			$this->reset_gateway_singleton();
			WC()->payment_gateways();
		}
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
		$entries = array(
			'apply_woocommerce_pos_discounts'  => array( 'wcpos_discount_not_permitted', 'You are not allowed to give discounts.' ),
			'edit_woocommerce_pos_prices'      => array( 'wcpos_price_not_permitted', 'You are not allowed to change prices.' ),
			'apply_woocommerce_pos_coupons'    => array( 'wcpos_coupon_not_permitted', 'You are not allowed to apply coupons.' ),
			'add_woocommerce_pos_custom_lines' => array( 'wcpos_custom_line_not_permitted', 'You are not allowed to add custom items, fees or shipping.' ),
			'edit_woocommerce_pos_taxes'       => array( 'wcpos_tax_not_permitted', 'You are not allowed to change tax.' ),
		);

		return array(
			'permission' => $permission,
			'code'       => $entries[ $permission ][0],
			'message'    => $entries[ $permission ][1],
			'kept'       => $kept,
		);
	}

	private function deny_all(): void {
		foreach ( array( self::DISCOUNTS, self::PRICES, self::COUPONS, self::CUSTOM_LINES, self::TAXES ) as $cap ) {
			$this->deny( $cap );
		}
	}

	private function pos_data( string $price, string $regular, array $extra = array() ): array {
		return array_merge(
			array(
				'price'         => $price,
				'regular_price' => $regular,
				'tax_status'    => 'taxable',
			),
			$extra
		);
	}

	/** Like make_order, but the line carries the till's `_woocommerce_pos_data`. */
	protected function make_pos_order( string $status, int $qty, string $price = '10', string $regular = '10' ): int {
		$order = wc_create_order();
		$item  = new \WC_Order_Item_Product();
		$item->set_product( $this->product( $price ) );
		$item->set_quantity( $qty );
		$item->set_subtotal( (string) ( (float) $price * $qty ) );
		$item->set_total( (string) ( (float) $price * $qty ) );
		$item->add_meta_data( '_woocommerce_pos_data', wp_json_encode( $this->pos_data( $price, $regular ) ) );
		$order->add_item( $item );
		$order->set_created_via( 'woocommerce-pos' );
		$order->calculate_totals();
		$order->set_status( $status );
		$order->update_meta_data( '_woocommerce_pos_uuid', self::REC );
		$order->save();

		return $order->get_id();
	}

	/** A pushed line: subtotal and total are price × quantity, ex-tax, as the till sends them. */
	private function pos_line( int $item_id, string $price, string $regular, int $qty, array $extra = array() ): array {
		$amount = wc_format_decimal( (float) $price * $qty, 2 );

		return array(
			'id'        => $item_id,
			'quantity'  => $qty,
			'subtotal'  => $amount,
			'total'     => $amount,
			'meta_data' => array(
				array(
					'key'   => '_woocommerce_pos_data',
					'value' => wp_json_encode( $this->pos_data( $price, $regular, $extra ) ),
				),
			),
		);
	}

	private function push_update( int $order_id, array $payload ) {
		return $this->push_envelope( 'update', array_merge( array( 'meta_data' => $this->uuid_meta() ), $payload ), $this->order_revision( $order_id ) );
	}

	private function first_item( int $order_id ): \WC_Order_Item_Product {
		$items = wc_get_order( $order_id )->get_items();
		$this->assertCount( 1, $items );

		return reset( $items );
	}

	private function stored_pos( int $order_id ): array {
		return Meta_Normalizer::decode_to_array( $this->first_item( $order_id )->get_meta( '_woocommerce_pos_data' ) );
	}

	private function subtotal( int $order_id ): string {
		return wc_format_decimal( $this->first_item( $order_id )->get_subtotal(), 2 );
	}

	private function add_fee( int $order_id, string $name, string $total ): int {
		$order = wc_get_order( $order_id );
		$fee   = new \WC_Order_Item_Fee();
		$fee->set_name( $name );
		$fee->set_total( $total );
		$order->add_item( $fee );
		$order->calculate_totals();
		$order->save();

		return $fee->get_id();
	}

	private function add_shipping( int $order_id, string $title, string $total ): int {
		$order    = wc_get_order( $order_id );
		$shipping = new \WC_Order_Item_Shipping();
		$shipping->set_method_id( 'flat_rate' );
		$shipping->set_method_title( $title );
		$shipping->set_total( $total );
		$order->add_item( $shipping );
		$order->calculate_totals();
		$order->save();

		return $shipping->get_id();
	}

	private function capture_log( array &$logged ): callable {
		$capture = static function ( $enabled, $message ) use ( &$logged ) {
			$logged[] = $message;
			return $enabled;
		};
		add_filter( 'wcpos_logging', $capture, 10, 2 );

		return $capture;
	}

	private function store_basis(): string {
		return (string) wcpos_get_store()->get_tax_based_on();
	}

	private function create_with_basis( ?string $basis ) {
		$meta = $this->uuid_meta();
		if ( null !== $basis ) {
			$meta[] = array(
				'key'   => '_woocommerce_pos_tax_based_on',
				'value' => $basis,
			);
		}

		return $this->push_envelope(
			'create',
			array(
				'line_items' => array( $this->catalogue_line( $this->product() ) ),
				'meta_data'  => $meta,
			)
		);
	}

	private function catalogue_line( \WC_Product $product, ?string $price = null, int $qty = 1 ): array {
		$price   = $price ?? (string) $product->get_price();
		$regular = (string) $product->get_regular_price();
		$amount  = wc_format_decimal( (float) $price * $qty, 2 );

		return array(
			'product_id' => $product->get_id(),
			'quantity'   => $qty,
			'subtotal'   => $amount,
			'total'      => $amount,
			'meta_data'  => array(
				array(
					'key'   => '_woocommerce_pos_data',
					'value' => wp_json_encode( $this->pos_data( $price, $regular ) ),
				),
			),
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

		// Act: the quantity edit carries its money; without it wc/v3 keeps the q 2 money at q 3, a cut (#2986 round 2e, B).
		try {
			$response = $this->push_coupons(
				$order_id,
				array( $this->quick_line( '2' ) ),
				array(
					'line_items' => array(
						array(
							'id'       => $item_id,
							'quantity' => 3,
							'subtotal' => '30',
							'total'    => '30',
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

	public function test_selling_price_raise_open_sale_without_permission_restores_the_line(): void {
		// Arrange.
		$order_id = $this->make_pos_order( 'pos-open', 2 );
		$item_id  = $this->first_item( $order_id )->get_id();
		$this->deny( self::PRICES );
		$logged  = array();
		$capture = $this->capture_log( $logged );

		// Act.
		try {
			$response = $this->push_update( $order_id, array( 'line_items' => array( $this->pos_line( $item_id, '12', '10', 3 ) ) ) );
		} finally {
			remove_filter( 'wcpos_logging', $capture, 10 );
		}

		// Assert.
		$this->assertSame( 200, $response->get_status(), 'Response: ' . wp_json_encode( $response->get_data() ) );
		$this->assertSame( array( $this->refusal( self::PRICES, false ) ), $response->get_data()['refused'] );
		$this->assertSame( 3, $this->first_item( $order_id )->get_quantity() );
		$this->assertSame( '30.00', $this->subtotal( $order_id ) );
		$this->assertSame( '30.00', wc_format_decimal( $this->first_item( $order_id )->get_total(), 2 ) );
		$this->assertSame( '10', $this->stored_pos( $order_id )['price'] );
		$this->assertCount( 0, $this->notes_starting( $order_id, 'Kept without permission' ) );
		$lines = wp_json_encode( $logged );
		$this->assertStringNotContainsString( 'not_permitted', $lines, 'Logged: ' . $lines );
	}

	public function test_selling_line_price_lowered_open_sale_without_discount_permission_is_a_discount(): void {
		// Arrange.
		$order_id = $this->make_pos_order( 'pos-open', 2 );
		$item_id  = $this->first_item( $order_id )->get_id();
		$this->deny( self::DISCOUNTS );

		// Act.
		$response = $this->push_update( $order_id, array( 'line_items' => array( $this->pos_line( $item_id, '8', '10', 2 ) ) ) );

		// Assert.
		$this->assertSame( 200, $response->get_status(), 'Response: ' . wp_json_encode( $response->get_data() ) );
		$this->assertSame( array( $this->refusal( self::DISCOUNTS, false ) ), $response->get_data()['refused'] );
		$this->assertSame( '20.00', $this->subtotal( $order_id ) );
		$this->assertSame( '10', $this->stored_pos( $order_id )['price'] );
	}

	public function test_selling_create_at_catalogue_prices_without_any_permission_is_not_refused(): void {
		// Arrange: A at 10, and B a catalogue sale item at 8 with a regular price of 10.
		$a = $this->product();
		$b = \Automattic\WooCommerce\RestApi\UnitTests\Helpers\ProductHelper::create_simple_product(
			array(
				'regular_price' => '10',
				'sale_price'    => '8',
			)
		);
		$this->assertSame( '8', $b->get_price() );
		$this->deny_all();

		// Act.
		$response = $this->push_envelope(
			'create',
			array(
				'line_items' => array( $this->catalogue_line( $a ), $this->catalogue_line( $b ) ),
				'meta_data'  => $this->uuid_meta(),
			)
		);

		// Assert.
		$this->assertSame( 201, $response->get_status(), 'Response: ' . wp_json_encode( $response->get_data() ) );
		$this->assertArrayNotHasKey( 'refused', $response->get_data() );
		$order_id = (int) $response->get_data()['document']['id'];
		$subtotals = array();
		foreach ( wc_get_order( $order_id )->get_items() as $item ) {
			$subtotals[ $item->get_product_id() ] = wc_format_decimal( $item->get_subtotal(), 2 );
		}
		$this->assertSame( '10.00', $subtotals[ $a->get_id() ] );
		$this->assertSame( '8.00', $subtotals[ $b->get_id() ] );
	}

	public function test_selling_price_below_catalogue_on_create_without_discount_permission_is_priced_from_the_catalogue(): void {
		// Arrange.
		$product = $this->product();
		$this->deny( self::DISCOUNTS );

		// Act.
		$response = $this->push_envelope(
			'create',
			array(
				'line_items' => array( $this->catalogue_line( $product, '7' ) ),
				'meta_data'  => $this->uuid_meta(),
			)
		);

		// Assert.
		$this->assertSame( 201, $response->get_status(), 'Response: ' . wp_json_encode( $response->get_data() ) );
		$this->assertSame( array( $this->refusal( self::DISCOUNTS, false ) ), $response->get_data()['refused'] );
		$order_id = (int) $response->get_data()['document']['id'];
		$this->assertSame( '10.00', $this->subtotal( $order_id ) );
		$this->assertSame( '10', $this->stored_pos( $order_id )['price'] );
	}

	public function test_selling_regular_price_change_without_price_permission_is_refused(): void {
		// Arrange.
		$order_id = $this->make_pos_order( 'pos-open', 2 );
		$item_id  = $this->first_item( $order_id )->get_id();
		$this->deny( self::PRICES );

		// Act.
		$response = $this->push_update( $order_id, array( 'line_items' => array( $this->pos_line( $item_id, '10', '12', 2 ) ) ) );

		// Assert.
		$this->assertSame( 200, $response->get_status(), 'Response: ' . wp_json_encode( $response->get_data() ) );
		$this->assertSame( array( $this->refusal( self::PRICES, false ) ), $response->get_data()['refused'] );
		$this->assertSame( '10', $this->stored_pos( $order_id )['regular_price'] );
	}

	public function test_selling_price_edit_and_discount_in_one_push_report_each_permission_once_in_registry_order(): void {
		// Arrange.
		$order_id = $this->make_pos_order( 'pos-open', 2 );
		$item_id  = $this->first_item( $order_id )->get_id();
		$this->deny( self::DISCOUNTS );
		$this->deny( self::PRICES );

		// Act.
		$response = $this->push_update(
			$order_id,
			array(
				'line_items'   => array( $this->pos_line( $item_id, '9', '12', 2 ) ),
				'coupon_lines' => array( $this->quick_line( '2' ) ),
			)
		);

		// Assert.
		$this->assertSame( 200, $response->get_status(), 'Response: ' . wp_json_encode( $response->get_data() ) );
		$this->assertSame( array( $this->refusal( self::DISCOUNTS, false ), $this->refusal( self::PRICES, false ) ), $response->get_data()['refused'] );
		$this->assertSame( array(), $this->coupons( $order_id ) );
		$pos = $this->stored_pos( $order_id );
		$this->assertSame( array( '10', '10' ), array( $pos['price'], $pos['regular_price'] ) );
	}

	public function test_selling_price_edit_with_only_one_permission_restores_the_whole_line(): void {
		// Arrange.
		$order_id = $this->make_pos_order( 'pos-open', 2 );
		$item_id  = $this->first_item( $order_id )->get_id();
		$this->deny( self::DISCOUNTS );

		// Act.
		$response = $this->push_update( $order_id, array( 'line_items' => array( $this->pos_line( $item_id, '9', '12', 2 ) ) ) );

		// Assert.
		$this->assertSame( 200, $response->get_status(), 'Response: ' . wp_json_encode( $response->get_data() ) );
		$this->assertSame( array( $this->refusal( self::DISCOUNTS, false ) ), $response->get_data()['refused'] );
		$pos = $this->stored_pos( $order_id );
		$this->assertSame( array( '10', '10' ), array( $pos['price'], $pos['regular_price'] ) );
		$this->assertSame( '20.00', $this->subtotal( $order_id ) );
	}

	public function test_selling_subtotal_lowered_with_unchanged_pos_data_is_a_discount(): void {
		// Arrange.
		$order_id = $this->make_pos_order( 'pos-open', 2 );
		$item_id  = $this->first_item( $order_id )->get_id();
		$this->deny( self::DISCOUNTS );
		$line             = $this->pos_line( $item_id, '10', '10', 2 );
		$line['subtotal'] = '14.00';
		$line['total']    = '14.00';

		// Act.
		$response = $this->push_update( $order_id, array( 'line_items' => array( $line ) ) );

		// Assert.
		$this->assertSame( 200, $response->get_status(), 'Response: ' . wp_json_encode( $response->get_data() ) );
		$this->assertSame( array( $this->refusal( self::DISCOUNTS, false ) ), $response->get_data()['refused'] );
		$this->assertSame( '20.00', $this->subtotal( $order_id ) );
	}

	public function test_selling_price_change_on_a_sale_carrying_a_payment_is_kept_and_reported(): void {
		// Arrange: 10.00 of goods with 1.00 cash recorded, so the sale is part-paid.
		$order_id = $this->make_pos_order( 'pos-open', 1 );
		$item_id  = $this->first_item( $order_id )->get_id();
		$recorded = $this->record_cash( $order_id, '1.00' );
		$this->assertSame( 200, $recorded->get_status(), 'Response: ' . wp_json_encode( $recorded->get_data() ) );
		$this->assertSame( 'pos-partial', wc_get_order( $order_id )->get_status() );
		$this->deny( self::PRICES );
		$logged  = array();
		$capture = $this->capture_log( $logged );

		// Act.
		try {
			$response = $this->push_update( $order_id, array( 'line_items' => array( $this->pos_line( $item_id, '12', '10', 1 ) ) ) );
		} finally {
			remove_filter( 'wcpos_logging', $capture, 10 );
		}

		// Assert.
		$this->assertSame( 200, $response->get_status(), 'Response: ' . wp_json_encode( $response->get_data() ) );
		$this->assertSame( '12.00', $this->subtotal( $order_id ) );
		$this->assertSame( array( $this->refusal( self::PRICES, true ) ), $response->get_data()['refused'] );
		$this->assertCount( 1, $this->notes_starting( $order_id, 'Kept without permission because the sale already carries a payment: You are not allowed to change prices.' ) );
		$expected = sprintf( 'WCPOS order #%d: wcpos_price_not_permitted kept without edit_woocommerce_pos_prices because the sale carries a payment.', $order_id );
		$lines    = array_filter(
			$logged,
			static function ( $message ) use ( $expected ) {
				return 0 === strpos( (string) $message, $expected );
			}
		);
		$this->assertCount( 1, $lines, 'Logged: ' . wp_json_encode( $logged ) );
	}

	public function test_selling_custom_item_on_open_sale_without_permission_is_dropped(): void {
		// Arrange.
		$order_id = $this->make_pos_order( 'pos-open', 2 );
		$item_id  = $this->first_item( $order_id )->get_id();
		$this->deny( self::CUSTOM_LINES );

		// Act.
		$response = $this->push_update(
			$order_id,
			array(
				'line_items' => array(
					$this->pos_line( $item_id, '10', '10', 3 ),
					array(
						'product_id' => 0,
						'name'       => 'Gift wrap',
						'quantity'   => 1,
						'subtotal'   => '5',
						'total'      => '5',
						'meta_data'  => array(
							array(
								'key'   => '_woocommerce_pos_data',
								'value' => wp_json_encode( $this->pos_data( '5', '5' ) ),
							),
						),
					),
				),
			)
		);

		// Assert.
		$this->assertSame( 200, $response->get_status(), 'Response: ' . wp_json_encode( $response->get_data() ) );
		$this->assertSame( array( $this->refusal( self::CUSTOM_LINES, false ) ), $response->get_data()['refused'] );
		$this->assertSame( 3, $this->first_item( $order_id )->get_quantity() );
	}

	public function test_selling_fee_and_shipping_added_without_permission_are_dropped(): void {
		// Arrange.
		$order_id = $this->make_pos_order( 'pos-open', 2 );
		$this->deny( self::CUSTOM_LINES );

		// Act.
		$response = $this->push_update(
			$order_id,
			array(
				'fee_lines'      => array(
					array(
						'name'  => 'Service',
						'total' => '5',
					),
				),
				'shipping_lines' => array(
					array(
						'method_id' => 'flat_rate',
						'total'     => '4',
					),
				),
			)
		);

		// Assert.
		$this->assertSame( 200, $response->get_status(), 'Response: ' . wp_json_encode( $response->get_data() ) );
		$this->assertSame( array( $this->refusal( self::CUSTOM_LINES, false ) ), $response->get_data()['refused'] );
		$order = wc_get_order( $order_id );
		$this->assertSame( array(), $order->get_fees() );
		$this->assertSame( array(), $order->get_shipping_methods() );
	}

	public function test_selling_fee_amount_change_without_permission_restores_the_stored_amount(): void {
		// Arrange.
		$order_id = $this->make_pos_order( 'pos-open', 2 );
		$fee_id   = $this->add_fee( $order_id, 'Service', '5' );
		$this->deny( self::CUSTOM_LINES );

		// Act.
		$response = $this->push_update(
			$order_id,
			array(
				'fee_lines' => array(
					array(
						'id'    => $fee_id,
						'name'  => 'Service',
						'total' => '7',
					),
				),
			)
		);

		// Assert.
		$this->assertSame( 200, $response->get_status(), 'Response: ' . wp_json_encode( $response->get_data() ) );
		$this->assertSame( array( $this->refusal( self::CUSTOM_LINES, false ) ), $response->get_data()['refused'] );
		$this->assertSame( '5.00', wc_format_decimal( wc_get_order( $order_id )->get_item( $fee_id )->get_total(), 2 ) );
	}

	public function test_selling_custom_line_label_only_change_is_not_refused(): void {
		// Arrange: a stored fee, shipping line and custom item.
		$order_id    = $this->make_pos_order( 'pos-open', 2 );
		$fee_id      = $this->add_fee( $order_id, 'Service', '5' );
		$shipping_id = $this->add_shipping( $order_id, 'Flat rate', '4' );
		$order       = wc_get_order( $order_id );
		$custom      = new \WC_Order_Item_Product();
		$custom->set_name( 'Gift wrap' );
		$custom->set_quantity( 1 );
		$custom->set_subtotal( '5' );
		$custom->set_total( '5' );
		$custom->add_meta_data( '_woocommerce_pos_data', wp_json_encode( $this->pos_data( '5', '5' ) ) );
		$order->add_item( $custom );
		$order->calculate_totals();
		$order->save();
		$product_line = array_key_first( $order->get_items() );
		$custom_line  = $this->pos_line( $custom->get_id(), '5', '5', 1 );
		$custom_line['name'] = 'Ribbon';
		$this->deny_all();

		// Act.
		$response = $this->push_update(
			$order_id,
			array(
				'line_items'     => array( $this->pos_line( $product_line, '10', '10', 2 ), $custom_line ),
				'fee_lines'      => array(
					array(
						'id'    => $fee_id,
						'name'  => 'Service charge',
						'total' => '5',
					),
				),
				'shipping_lines' => array(
					array(
						'id'           => $shipping_id,
						'method_id'    => 'flat_rate',
						'method_title' => 'Courier',
						'total'        => '4',
					),
				),
			)
		);

		// Assert.
		$this->assertSame( 200, $response->get_status(), 'Response: ' . wp_json_encode( $response->get_data() ) );
		$this->assertArrayNotHasKey( 'refused', $response->get_data() );
		$order = wc_get_order( $order_id );
		$this->assertSame( 'Service charge', $order->get_item( $fee_id )->get_name() );
		$this->assertSame( 'Courier', $order->get_item( $shipping_id )->get_method_title() );
		$this->assertSame( 'Ribbon', $order->get_item( $custom->get_id() )->get_name() );
	}

	public function test_selling_custom_line_and_coupon_in_one_push_report_both(): void {
		// Arrange.
		$order_id = $this->make_pos_order( 'pos-open', 2 );
		$this->store_coupon( 'store-coupon' );
		$this->deny( self::COUPONS );
		$this->deny( self::CUSTOM_LINES );

		// Act.
		$response = $this->push_update(
			$order_id,
			array(
				'coupon_lines' => array( array( 'code' => 'store-coupon' ) ),
				'fee_lines'    => array(
					array(
						'name'  => 'Service',
						'total' => '5',
					),
				),
			)
		);

		// Assert.
		$this->assertSame( 200, $response->get_status(), 'Response: ' . wp_json_encode( $response->get_data() ) );
		$this->assertSame( array( $this->refusal( self::COUPONS, false ), $this->refusal( self::CUSTOM_LINES, false ) ), $response->get_data()['refused'] );
		$this->assertSame( array(), $this->coupons( $order_id ) );
		$this->assertSame( array(), wc_get_order( $order_id )->get_fees() );
	}

	public function test_selling_tax_status_change_without_permission_is_restored(): void {
		// Arrange: a 10% standard rate, so a taxable line carries tax.
		update_option( 'woocommerce_calc_taxes', 'yes' );
		\WC_Tax::_insert_tax_rate(
			array(
				'tax_rate_country'  => '',
				'tax_rate'          => '10.0000',
				'tax_rate_name'     => 'VAT',
				'tax_rate_priority' => 1,
				'tax_rate_compound' => 0,
				'tax_rate_shipping' => 1,
				'tax_rate_order'    => 1,
				'tax_rate_class'    => '',
			)
		);
		$order_id = $this->make_pos_order( 'pos-open', 2 );
		$item_id  = $this->first_item( $order_id )->get_id();
		$this->deny( self::TAXES );

		// Act.
		$response = $this->push_update( $order_id, array( 'line_items' => array( $this->pos_line( $item_id, '10', '10', 2, array( 'tax_status' => 'none' ) ) ) ) );

		// Assert.
		$this->assertSame( 200, $response->get_status(), 'Response: ' . wp_json_encode( $response->get_data() ) );
		$this->assertSame( array( $this->refusal( self::TAXES, false ) ), $response->get_data()['refused'] );
		$this->assertSame( 'taxable', $this->stored_pos( $order_id )['tax_status'] );
		$this->assertNotEmpty( array_filter( $this->first_item( $order_id )->get_taxes()['total'] ) );
	}

	public function test_selling_line_tax_class_change_without_permission_is_restored(): void {
		// Arrange.
		$order_id = $this->make_pos_order( 'pos-open', 2 );
		$item_id  = $this->first_item( $order_id )->get_id();
		$this->deny( self::TAXES );

		// Act.
		$response = $this->push_update( $order_id, array( 'line_items' => array( array_merge( $this->pos_line( $item_id, '10', '10', 2 ), array( 'tax_class' => 'reduced-rate' ) ) ) ) );

		// Assert.
		$this->assertSame( 200, $response->get_status(), 'Response: ' . wp_json_encode( $response->get_data() ) );
		$this->assertSame( array( $this->refusal( self::TAXES, false ) ), $response->get_data()['refused'] );
		$this->assertSame( '', $this->first_item( $order_id )->get_tax_class() );
	}

	/** Give the order's one line a line uuid, as the till stamps it; returns the uuid. */
	private function stamp_line_uuid( int $order_id ): string {
		$item = $this->first_item( $order_id );
		$uuid = wp_generate_uuid4();
		$item->update_meta_data( '_woocommerce_pos_uuid', $uuid );
		$item->save();

		return $uuid;
	}

	/** The stored line rebound to $product at a price of 1, quantity 2, carrying its line uuid. */
	private function rebound_line( int $item_id, \WC_Product $product, string $uuid ): array {
		$line                = array_merge( $this->pos_line( $item_id, '1', '1', 2 ), array( 'product_id' => $product->get_id() ) );
		$line['meta_data'][] = array(
			'key'   => '_woocommerce_pos_uuid',
			'value' => $uuid,
		);

		return $line;
	}

	private function lines_with_uuid( int $order_id, string $uuid ): array {
		return array_values( array_filter( wc_get_order( $order_id )->get_items(), static fn( $item ) => $uuid === $item->get_meta( '_woocommerce_pos_uuid' ) ) );
	}

	public function test_selling_refused_rebound_on_open_sale_is_priced_as_the_new_product(): void {
		// Arrange: a line of product A at its catalogue 10; product B's catalogue price is 25.
		$order_id  = $this->make_pos_order( 'pos-open', 2 );
		$item_id   = $this->first_item( $order_id )->get_id();
		$uuid      = $this->stamp_line_uuid( $order_id );
		$product_b = $this->product( '25' );
		$this->deny( self::PRICES );

		// Act: the stored line rebound to B at a price of 1.
		$response = $this->push_update( $order_id, array( 'line_items' => array( $this->rebound_line( $item_id, $product_b, $uuid ) ) ) );

		// Assert: one line, B at its catalogue 25 × 2, never A's 10 or the pushed 1.
		$this->assertSame( 200, $response->get_status(), 'Response: ' . wp_json_encode( $response->get_data() ) );
		$this->assertSame( array( $this->refusal( self::PRICES, false ) ), $response->get_data()['refused'] );
		$this->assertSame( $product_b->get_id(), $this->first_item( $order_id )->get_product_id() );
		$this->assertSame( '50.00', $this->subtotal( $order_id ) );
		$this->assertSame( '50.00', wc_format_decimal( $this->first_item( $order_id )->get_total(), 2 ) );
		$this->assertCount( 1, $this->lines_with_uuid( $order_id, $uuid ) );
	}

	public function test_selling_refused_rebound_on_part_paid_sale_keeps_the_push_and_reports(): void {
		// Arrange: 20.00 of product A with 1.00 cash recorded, so the sale is part-paid; product B's catalogue price is 25.
		$order_id  = $this->make_pos_order( 'pos-open', 2 );
		$item_id   = $this->first_item( $order_id )->get_id();
		$uuid      = $this->stamp_line_uuid( $order_id );
		$product_b = $this->product( '25' );
		$recorded  = $this->record_cash( $order_id, '1.00' );
		$this->assertSame( 200, $recorded->get_status(), 'Response: ' . wp_json_encode( $recorded->get_data() ) );
		$this->assertSame( 'pos-partial', wc_get_order( $order_id )->get_status() );
		$this->deny( self::PRICES );

		// Act.
		$response = $this->push_update( $order_id, array( 'line_items' => array( $this->rebound_line( $item_id, $product_b, $uuid ) ) ) );

		// Assert: the push stands as sent, B at the pushed 1 × 2 on the same line, and the refusal is reported.
		$this->assertSame( 200, $response->get_status(), 'Response: ' . wp_json_encode( $response->get_data() ) );
		$this->assertSame( array( $this->refusal( self::PRICES, true ) ), $response->get_data()['refused'] );
		$this->assertSame( $item_id, $this->first_item( $order_id )->get_id() );
		$this->assertSame( $product_b->get_id(), $this->first_item( $order_id )->get_product_id() );
		$this->assertSame( '2.00', $this->subtotal( $order_id ) );
		$this->assertCount( 1, $this->notes_starting( $order_id, 'Kept without permission because the sale already carries a payment: You are not allowed to change prices.' ) );
		$this->assertCount( 1, $this->lines_with_uuid( $order_id, $uuid ) );
	}

	public function test_selling_vat_exempt_and_tax_basis_change_without_permission_are_restored(): void {
		// Arrange.
		$order_id = $this->make_pos_order( 'pos-open', 2 );
		$order    = wc_get_order( $order_id );
		$order->update_meta_data( '_woocommerce_pos_tax_based_on', 'billing' );
		$order->save();
		$this->deny( self::TAXES );

		// Act.
		$response = $this->push_update(
			$order_id,
			array(
				'meta_data' => array_merge(
					$this->uuid_meta(),
					array(
						array(
							'key'   => 'is_vat_exempt',
							'value' => 'yes',
						),
						array(
							'key'   => '_woocommerce_pos_tax_based_on',
							'value' => 'base',
						),
					)
				),
			)
		);

		// Assert.
		$this->assertSame( 200, $response->get_status(), 'Response: ' . wp_json_encode( $response->get_data() ) );
		$this->assertSame( array( $this->refusal( self::TAXES, false ) ), $response->get_data()['refused'] );
		$order = wc_get_order( $order_id );
		$this->assertSame( 'billing', $order->get_meta( '_woocommerce_pos_tax_based_on' ) );
		$this->assertNotSame( 'yes', $order->get_meta( 'is_vat_exempt' ) );
	}

	public function test_selling_create_with_vat_exempt_without_permission_is_dropped(): void {
		// Arrange.
		$this->deny( self::TAXES );

		// Act.
		$response = $this->push_envelope(
			'create',
			array(
				'line_items' => array( $this->catalogue_line( $this->product() ) ),
				'meta_data'  => array_merge(
					$this->uuid_meta(),
					array(
						array(
							'key'   => 'is_vat_exempt',
							'value' => 'yes',
						),
					)
				),
			)
		);

		// Assert.
		$this->assertSame( 201, $response->get_status(), 'Response: ' . wp_json_encode( $response->get_data() ) );
		$this->assertSame( array( $this->refusal( self::TAXES, false ) ), $response->get_data()['refused'] );
		$order_id = (int) $response->get_data()['document']['id'];
		$this->assertNotSame( 'yes', wc_get_order( $order_id )->get_meta( 'is_vat_exempt' ) );
	}

	public function test_selling_create_with_the_store_tax_basis_without_permission_is_not_refused(): void {
		// Arrange.
		update_option( 'woocommerce_tax_based_on', 'billing' );
		$this->deny( self::TAXES );

		// Act.
		$response = $this->create_with_basis( $this->store_basis() );

		// Assert.
		$this->assertSame( 201, $response->get_status(), 'Response: ' . wp_json_encode( $response->get_data() ) );
		$this->assertArrayNotHasKey( 'refused', $response->get_data() );
		$order_id = (int) $response->get_data()['document']['id'];
		$this->assertSame( 'billing', wc_get_order( $order_id )->get_meta( '_woocommerce_pos_tax_based_on' ) );
	}

	public function test_selling_create_with_another_tax_basis_without_permission_takes_the_store_basis(): void {
		// Arrange.
		update_option( 'woocommerce_tax_based_on', 'billing' );
		$this->deny( self::TAXES );

		// Act.
		$response = $this->create_with_basis( 'base' );

		// Assert.
		$this->assertSame( 201, $response->get_status(), 'Response: ' . wp_json_encode( $response->get_data() ) );
		$this->assertSame( array( $this->refusal( self::TAXES, false ) ), $response->get_data()['refused'] );
		$order_id = (int) $response->get_data()['document']['id'];
		$this->assertSame( 'billing', wc_get_order( $order_id )->get_meta( '_woocommerce_pos_tax_based_on' ) );
	}

	public function test_selling_create_with_another_tax_basis_with_permission_is_kept(): void {
		// Arrange.
		update_option( 'woocommerce_tax_based_on', 'billing' );

		// Act.
		$response = $this->create_with_basis( 'base' );

		// Assert.
		$this->assertSame( 201, $response->get_status(), 'Response: ' . wp_json_encode( $response->get_data() ) );
		$this->assertArrayNotHasKey( 'refused', $response->get_data() );
		$order_id = (int) $response->get_data()['document']['id'];
		$this->assertSame( 'base', wc_get_order( $order_id )->get_meta( '_woocommerce_pos_tax_based_on' ) );
	}

	public function test_selling_create_without_a_tax_basis_without_permission_is_not_refused(): void {
		// Arrange.
		update_option( 'woocommerce_tax_based_on', 'billing' );
		$this->deny( self::TAXES );

		// Act.
		$response = $this->create_with_basis( null );

		// Assert.
		$this->assertSame( 201, $response->get_status(), 'Response: ' . wp_json_encode( $response->get_data() ) );
		$this->assertArrayNotHasKey( 'refused', $response->get_data() );
	}

	public function test_selling_create_with_the_till_store_tax_basis_without_permission_is_not_refused(): void {
		// Arrange.
		$this->store_seven_bases_on_shipping();
		$this->assertNotSame( 'shipping', $this->store_basis() );
		$this->deny( self::TAXES );

		// Act.
		$response = $this->create_at_store_seven( 'shipping' );

		// Assert.
		$this->assertSame( 201, $response->get_status(), 'Response: ' . wp_json_encode( $response->get_data() ) );
		$this->assertArrayNotHasKey( 'refused', $response->get_data() );
		$order_id = (int) $response->get_data()['document']['id'];
		$this->assertSame( 'shipping', wc_get_order( $order_id )->get_meta( '_woocommerce_pos_tax_based_on' ) );
	}

	public function test_selling_create_with_neither_store_tax_basis_without_permission_takes_the_till_store_basis(): void {
		// Arrange.
		$this->store_seven_bases_on_shipping();
		$this->assertNotSame( 'shipping', $this->store_basis() );
		$this->deny( self::TAXES );

		// Act.
		$response = $this->create_at_store_seven( 'billing' );

		// Assert.
		$this->assertSame( 201, $response->get_status(), 'Response: ' . wp_json_encode( $response->get_data() ) );
		$this->assertSame( array( $this->refusal( self::TAXES, false ) ), $response->get_data()['refused'] );
		$order_id = (int) $response->get_data()['document']['id'];
		$this->assertSame( 'shipping', wc_get_order( $order_id )->get_meta( '_woocommerce_pos_tax_based_on' ) );
	}

	/** The default store bases tax on the shop base; till store 7 bases it on the shipping address. */
	private function store_seven_bases_on_shipping(): void {
		update_option( 'woocommerce_tax_based_on', 'base' );
		add_filter(
			'wcpos_get_store',
			static function ( $store, $the_store ) {
				return 7 === (int) $the_store ? new class() {
					public function get_tax_based_on(): string {
						return 'shipping';
					}
				} : $store;
			},
			10,
			2
		);
	}

	private function create_at_store_seven( string $basis ) {
		$meta   = $this->uuid_meta();
		$meta[] = array(
			'key'   => '_pos_store',
			'value' => '7',
		);
		$meta[] = array(
			'key'   => '_woocommerce_pos_tax_based_on',
			'value' => $basis,
		);

		return $this->push_envelope(
			'create',
			array(
				'line_items' => array( $this->catalogue_line( $this->product() ) ),
				'meta_data'  => $meta,
			)
		);
	}

	public function test_selling_every_permission_leaves_price_custom_line_and_tax_changes_and_the_ack_unchanged(): void {
		// Arrange.
		$order_id = $this->make_pos_order( 'pos-open', 2 );
		$item_id  = $this->first_item( $order_id )->get_id();

		// Act.
		$response = $this->push_update(
			$order_id,
			array(
				'line_items' => array( $this->pos_line( $item_id, '12', '10', 2, array( 'tax_status' => 'none' ) ) ),
				'fee_lines'  => array(
					array(
						'name'  => 'Service',
						'total' => '5',
					),
				),
			)
		);

		// Assert.
		$this->assertSame( 200, $response->get_status(), 'Response: ' . wp_json_encode( $response->get_data() ) );
		$this->assertSame( array( 'document', 'currentRevision' ), array_keys( $response->get_data() ) );
		$this->assertSame( '24.00', $this->subtotal( $order_id ) );
		$this->assertCount( 1, wc_get_order( $order_id )->get_fees() );
		$this->assertSame( 'none', $this->stored_pos( $order_id )['tax_status'] );
	}

	public function test_selling_stale_push_is_a_conflict_not_a_refusal(): void {
		// Arrange.
		$order_id = $this->make_pos_order( 'pos-open', 2 );
		$item_id  = $this->first_item( $order_id )->get_id();
		$this->deny( self::PRICES );
		$stale = $this->order_revision( $order_id );
		$order = wc_get_order( $order_id );
		$order->set_customer_note( 'Changed elsewhere' );
		$order->save();

		// Act.
		$response = $this->push_envelope(
			'update',
			array(
				'line_items' => array( $this->pos_line( $item_id, '12', '10', 2 ) ),
				'meta_data'  => $this->uuid_meta(),
			),
			$stale
		);

		// Assert.
		$this->assertSame( 409, $response->get_status(), 'Response: ' . wp_json_encode( $response->get_data() ) );
		$this->assertSame( 'woo_rxdb_sync_conflict', $response->get_data()['code'] );
		$this->assertArrayNotHasKey( 'refused', $response->get_data() );
		$this->assertSame( '10', $this->stored_pos( $order_id )['price'] );
	}

	public function test_selling_echo_of_the_stored_document_without_any_permission_is_not_refused(): void {
		// Arrange.
		$order_id = $this->make_pos_order( 'pos-open', 2 );
		$this->add_fee( $order_id, 'Service', '5' );
		$this->add_shipping( $order_id, 'Flat rate', '4' );
		$order = wc_get_order( $order_id );
		$order->update_meta_data( '_woocommerce_pos_tax_based_on', 'billing' );
		$order->save();
		$this->deny_all();

		// Act.
		$response = $this->push_envelope( 'update', $this->order_document( $order_id ), $this->order_revision( $order_id ) );

		// Assert.
		$this->assertSame( 200, $response->get_status(), 'Response: ' . wp_json_encode( $response->get_data() ) );
		$this->assertArrayNotHasKey( 'refused', $response->get_data() );
	}

	/** A new fee as the app's tender flow pushes it for cash rounding (monorepo use-tender-flow.ts). */
	private function rounding_fee( string $total, string $tax_status = 'none', bool $rounding = true ): array {
		$pos = array(
			'amount'             => $total,
			'percent'            => false,
			'prices_include_tax' => false,
		);
		if ( $rounding ) {
			$pos['rounding'] = array(
				'increment'   => '0.05',
				'payment_ref' => null,
			);
		}

		return array(
			'name'       => 'Rounding',
			'tax_class'  => '',
			'tax_status' => $tax_status,
			'total'      => $total . '0000',
			'meta_data'  => array(
				array(
					'key'   => '_woocommerce_pos_data',
					'value' => $pos,
				),
				array(
					'key'   => '_woocommerce_pos_uuid',
					'value' => wp_generate_uuid4(),
				),
			),
		);
	}

	private function cash_rounding_increment( string $increment ): void {
		update_option( 'woocommerce_pos_settings_payment_gateways', array( 'gateways' => array( 'pos_cash' => array( 'rounding_increment' => $increment ) ) ) );
	}

	public function test_selling_cash_rounding_fee_without_custom_line_permission_is_kept(): void {
		// Arrange: an open sale of 10.02, cash rounds to 0.05.
		$order_id = $this->make_pos_order( 'pos-open', 1, '10.02', '10.02' );
		$this->cash_rounding_increment( '0.05' );
		$this->deny( self::CUSTOM_LINES );

		// Act.
		$response = $this->push_update( $order_id, array( 'fee_lines' => array( $this->rounding_fee( '-0.02' ) ) ) );

		// Assert.
		$this->assertSame( 200, $response->get_status(), 'Response: ' . wp_json_encode( $response->get_data() ) );
		$this->assertArrayNotHasKey( 'refused', $response->get_data() );
		$this->assertCount( 1, wc_get_order( $order_id )->get_fees() );
		$this->assertSame( '10.00', wc_format_decimal( wc_get_order( $order_id )->get_total(), 2 ) );
	}

	public function cash_rounding_fee_refused_cases(): array {
		return array(
			'taxable_fee'          => array( '-0.02', 'taxable', true, '0.05' ),
			'no_rounding_pos_data' => array( '-0.02', 'none', false, '0.05' ),
			'a_whole_increment'    => array( '-0.05', 'none', true, '0.05' ),
			'no_increment_set'     => array( '-0.02', 'none', true, '' ),
		);
	}

	/** @dataProvider cash_rounding_fee_refused_cases */
	public function test_selling_fee_not_a_cash_rounding_fee_without_custom_line_permission_is_dropped( string $total, string $tax_status, bool $rounding, string $increment ): void {
		// Arrange.
		$order_id = $this->make_pos_order( 'pos-open', 1, '10.02', '10.02' );
		$this->cash_rounding_increment( $increment );
		$this->deny( self::CUSTOM_LINES );

		// Act.
		$response = $this->push_update( $order_id, array( 'fee_lines' => array( $this->rounding_fee( $total, $tax_status, $rounding ) ) ) );

		// Assert.
		$this->assertSame( 200, $response->get_status(), 'Response: ' . wp_json_encode( $response->get_data() ) );
		$this->assertSame( array( $this->refusal( self::CUSTOM_LINES, false ) ), $response->get_data()['refused'] );
		$this->assertSame( array(), wc_get_order( $order_id )->get_fees() );
	}

	public function test_selling_rounding_shaped_fee_under_an_increment_the_settings_do_not_offer_is_dropped(): void {
		// Arrange: the settings read blanks an unoffered stored increment, so a read filter is what can hand one over.
		$order_id  = $this->make_pos_order( 'pos-open', 1, '10.02', '10.02' );
		$unoffered = static function ( $settings ) {
			$settings['gateways']['pos_cash']['rounding_increment'] = '100';
			return $settings;
		};
		add_filter( 'wcpos_payment_gateways_settings', $unoffered );
		$this->deny( self::CUSTOM_LINES );

		// Act.
		try {
			$response = $this->push_update( $order_id, array( 'fee_lines' => array( $this->rounding_fee( '-50.00' ) ) ) );
		} finally {
			remove_filter( 'wcpos_payment_gateways_settings', $unoffered );
		}

		// Assert.
		$this->assertSame( 200, $response->get_status(), 'Response: ' . wp_json_encode( $response->get_data() ) );
		$this->assertSame( array( $this->refusal( self::CUSTOM_LINES, false ) ), $response->get_data()['refused'] );
		$this->assertSame( array(), wc_get_order( $order_id )->get_fees() );
	}

	public function test_selling_stored_fee_edited_to_a_rounding_shape_without_custom_line_permission_is_restored(): void {
		// Arrange: a stored 3.00 fee; the push makes it look like the cash rounding fee.
		$order_id = $this->make_pos_order( 'pos-open', 1, '10.02', '10.02' );
		$fee_id   = $this->add_fee( $order_id, 'Service', '3' );
		$this->cash_rounding_increment( '0.05' );
		$this->deny( self::CUSTOM_LINES );
		$fee = array_merge(
			$this->rounding_fee( '-0.02' ),
			array(
				'id'   => $fee_id,
				'name' => 'Service',
			)
		);

		// Act.
		$response = $this->push_update( $order_id, array( 'fee_lines' => array( $fee ) ) );

		// Assert: the rounding exemption is for a new fee only.
		$this->assertSame( 200, $response->get_status(), 'Response: ' . wp_json_encode( $response->get_data() ) );
		$this->assertSame( array( $this->refusal( self::CUSTOM_LINES, false ) ), $response->get_data()['refused'] );
		$this->assertSame( '3.00', wc_format_decimal( wc_get_order( $order_id )->get_item( $fee_id )->get_total(), 2 ) );
	}

	/** A reference stub: the product sells at 8 at the store, against a global price of 10. */
	private function store_price_reference( array $patch ): callable {
		$stub = static function ( $ref ) use ( $patch ) {
			return array_filter( array_merge( $ref, array( 'price' => '8' ), $patch ), static fn( $value ) => null !== $value );
		};
		add_filter( 'wcpos_selling_reference', $stub );

		return $stub;
	}

	public function test_selling_create_at_the_filtered_store_price_without_price_permissions_is_not_refused(): void {
		// Arrange.
		$product = $this->product();
		$this->store_price_reference( array() );
		$this->deny( self::DISCOUNTS );
		$this->deny( self::PRICES );

		// Act.
		$response = $this->push_envelope(
			'create',
			array(
				'line_items' => array( $this->catalogue_line( $product, '8' ) ),
				'meta_data'  => $this->uuid_meta(),
			)
		);

		// Assert.
		$this->assertSame( 201, $response->get_status(), 'Response: ' . wp_json_encode( $response->get_data() ) );
		$this->assertArrayNotHasKey( 'refused', $response->get_data() );
		$order_id = (int) $response->get_data()['document']['id'];
		$this->assertSame( '8.00', $this->subtotal( $order_id ) );
		$this->assertSame( '8', $this->stored_pos( $order_id )['price'] );
	}

	public function test_selling_create_at_the_filtered_store_tax_class_without_tax_permission_is_not_refused(): void {
		// Arrange: the store sells the product at the reduced rate; the catalogue product is standard rate.
		if ( ! in_array( 'reduced-rate', \WC_Tax::get_tax_class_slugs(), true ) ) {
			\WC_Tax::create_tax_class( 'Reduced rate' );
		}
		$product = $this->product();
		$this->store_price_reference( array( 'tax_class' => 'reduced-rate' ) );
		$this->deny( self::TAXES );
		$line              = $this->catalogue_line( $product, '8' );
		$line['tax_class'] = 'reduced-rate';

		// Act.
		$response = $this->push_envelope(
			'create',
			array(
				'line_items' => array( $line ),
				'meta_data'  => $this->uuid_meta(),
			)
		);

		// Assert.
		$this->assertSame( '', $product->get_tax_class() );
		$this->assertSame( 201, $response->get_status(), 'Response: ' . wp_json_encode( $response->get_data() ) );
		$this->assertArrayNotHasKey( 'refused', $response->get_data() );
		$this->assertSame( 'reduced-rate', $this->first_item( (int) $response->get_data()['document']['id'] )->get_tax_class() );
	}

	public function broken_reference_cases(): array {
		return array(
			'missing_key'              => array( array( 'tax_status' => null ) ),
			'non_numeric_price'        => array( array( 'regular_price' => 'ten' ) ),
			'unknown_tax_class'        => array( array( 'tax_class' => 'no-such-class' ) ),
			'extra_key'                => array( array( 'extra' => 'x' ) ),
			'renamed_key'              => array(
				array(
					'regular_price' => null,
					'regular'       => '10',
				),
			),
			'non_numeric_active_price' => array( array( 'price' => 'ten' ) ),
			'unknown_tax_status'       => array( array( 'tax_status' => 'bogus' ) ),
		);
	}

	/** @dataProvider broken_reference_cases */
	public function test_selling_create_with_a_broken_filtered_reference_judges_the_global_price( array $patch ): void {
		// Arrange.
		$product = $this->product();
		$this->store_price_reference( $patch );
		$this->deny( self::DISCOUNTS );
		$this->deny( self::PRICES );
		$logged  = array();
		$capture = $this->capture_log( $logged );

		// Act.
		try {
			$response = $this->push_envelope(
				'create',
				array(
					'line_items' => array( $this->catalogue_line( $product, '8' ) ),
					'meta_data'  => $this->uuid_meta(),
				)
			);
		} finally {
			remove_filter( 'wcpos_logging', $capture, 10 );
		}

		// Assert.
		$this->assertSame( 201, $response->get_status(), 'Response: ' . wp_json_encode( $response->get_data() ) );
		$this->assertSame( array( $this->refusal( self::DISCOUNTS, false ) ), $response->get_data()['refused'] );
		$warning = 'wcpos_selling_reference returned an invalid reference; the catalogue reference is used.';
		$this->assertNotEmpty( array_filter( $logged, static fn( $message ) => 0 === strpos( (string) $message, $warning ) ), 'Logged: ' . wp_json_encode( $logged ) );
		$order_id = (int) $response->get_data()['document']['id'];
		$this->assertSame( '10.00', $this->subtotal( $order_id ) );
		$this->assertSame( '10', $this->stored_pos( $order_id )['price'] );
	}

	public function test_selling_new_line_with_an_unresolvable_product_id_without_custom_line_permission_is_dropped(): void {
		// Arrange.
		$order_id = $this->make_pos_order( 'pos-open', 2 );
		$item_id  = $this->first_item( $order_id )->get_id();
		$this->deny( self::CUSTOM_LINES );
		$unknown = array(
			'product_id' => 999999,
			'name'       => 'Anything',
			'quantity'   => 1,
			'subtotal'   => '1',
			'total'      => '1',
		);

		// Act.
		$response = $this->push_update( $order_id, array( 'line_items' => array( $this->pos_line( $item_id, '10', '10', 2 ), $unknown ) ) );

		// Assert.
		$this->assertSame( 200, $response->get_status(), 'Response: ' . wp_json_encode( $response->get_data() ) );
		$this->assertSame( array( $this->refusal( self::CUSTOM_LINES, false ) ), $response->get_data()['refused'] );
		$this->assertSame( $item_id, $this->first_item( $order_id )->get_id() );
	}

	public function test_selling_create_with_a_variation_only_line_tax_class_change_without_permission_is_restored(): void {
		// Arrange.
		if ( ! in_array( 'reduced-rate', \WC_Tax::get_tax_class_slugs(), true ) ) {
			\WC_Tax::create_tax_class( 'Reduced rate' );
		}
		$parent    = \Automattic\WooCommerce\RestApi\UnitTests\Helpers\ProductHelper::create_variation_product();
		$variation = wc_get_product( $parent->get_children()[0] );
		$this->deny( self::TAXES );
		$line = $this->catalogue_line( $variation );
		unset( $line['product_id'] );
		$line['variation_id'] = $variation->get_id();
		$line['tax_class']    = 'reduced-rate';

		// Act.
		$response = $this->push_envelope(
			'create',
			array(
				'line_items' => array( $line ),
				'meta_data'  => $this->uuid_meta(),
			)
		);

		// Assert.
		$this->assertSame( 201, $response->get_status(), 'Response: ' . wp_json_encode( $response->get_data() ) );
		$this->assertSame( array( $this->refusal( self::TAXES, false ) ), $response->get_data()['refused'] );
		$this->assertSame( '', $this->first_item( (int) $response->get_data()['document']['id'] )->get_tax_class() );
	}

	public function test_selling_tax_status_change_with_a_subtotal_cut_in_a_tax_exclusive_store_is_a_discount(): void {
		// Arrange: taxes held, prices and discounts not.
		$order_id = $this->make_pos_order( 'pos-open', 2 );
		$item_id  = $this->first_item( $order_id )->get_id();
		$this->deny( self::PRICES );
		$this->deny( self::DISCOUNTS );
		$line             = $this->pos_line( $item_id, '10', '10', 2, array( 'tax_status' => 'none' ) );
		$line['subtotal'] = '2.00';
		$line['total']    = '2.00';

		// Act.
		$response = $this->push_update( $order_id, array( 'line_items' => array( $line ) ) );

		// Assert.
		$this->assertSame( 200, $response->get_status(), 'Response: ' . wp_json_encode( $response->get_data() ) );
		$this->assertSame( array( $this->refusal( self::DISCOUNTS, false ) ), $response->get_data()['refused'] );
		$this->assertSame( '20.00', $this->subtotal( $order_id ) );
	}

	public function test_selling_tax_status_change_moving_the_ex_tax_subtotal_in_a_tax_inclusive_store_is_refused_prices_and_put_back(): void {
		// Arrange: taxes held, prices and discounts not; the new status moves the ex-tax subtotal, which is a price change.
		update_option( 'woocommerce_calc_taxes', 'yes' );
		update_option( 'woocommerce_prices_include_tax', 'yes' );
		$order_id = $this->make_pos_order( 'pos-open', 2 );
		$item_id  = $this->first_item( $order_id )->get_id();
		$this->deny( self::PRICES );
		$this->deny( self::DISCOUNTS );
		$line             = $this->pos_line( $item_id, '10', '10', 2, array( 'tax_status' => 'none' ) );
		$line['subtotal'] = '24.00';
		$line['total']    = '24.00';

		// Act.
		$response = $this->push_update( $order_id, array( 'line_items' => array( $line ) ) );

		// Assert.
		$this->assertSame( 200, $response->get_status(), 'Response: ' . wp_json_encode( $response->get_data() ) );
		$this->assertSame( array( $this->refusal( self::PRICES, false ) ), $response->get_data()['refused'] );
		$this->assertSame( '20.00', $this->subtotal( $order_id ) );
	}

	public function test_selling_refused_rebound_by_taxes_alone_on_open_sale_replaces_the_line(): void {
		// Arrange: prices held, taxes not; the stored line is rebound to B with a tax status change.
		$order_id  = $this->make_pos_order( 'pos-open', 2 );
		$item_id   = $this->first_item( $order_id )->get_id();
		$uuid      = $this->stamp_line_uuid( $order_id );
		$product_b = $this->product( '25' );
		$this->deny( self::TAXES );
		$line                          = $this->rebound_line( $item_id, $product_b, $uuid );
		$line['meta_data'][0]['value'] = wp_json_encode( $this->pos_data( '1', '1', array( 'tax_status' => 'none' ) ) );

		// Act.
		$response = $this->push_update( $order_id, array( 'line_items' => array( $line ) ) );

		// Assert: one line, of B, carrying the line uuid once.
		$this->assertSame( 200, $response->get_status(), 'Response: ' . wp_json_encode( $response->get_data() ) );
		$this->assertSame( array( $this->refusal( self::TAXES, false ) ), $response->get_data()['refused'] );
		$this->assertSame( $product_b->get_id(), $this->first_item( $order_id )->get_product_id() );
		$this->assertCount( 1, $this->lines_with_uuid( $order_id, $uuid ) );
	}

	/** The app's copy of the order's one line after its product is force-deleted: WooCommerce zeroed the item's `_product_id`, the app still names the product. */
	private function line_after_product_delete( int $order_id, int $qty ): array {
		$item = $this->first_item( $order_id );
		$pid  = $item->get_product_id();
		wc_get_product( $pid )->delete( true );
		$this->assertSame( 0, $this->first_item( $order_id )->get_product_id() );

		return array_merge( $this->pos_line( $item->get_id(), '10', '10', $qty ), array( 'product_id' => $pid ) );
	}

	public function deleted_product_denials(): array {
		return array(
			'custom_lines_denied'     => array( array( self::CUSTOM_LINES ) ),
			'every_permission_denied' => array( array( self::DISCOUNTS, self::PRICES, self::COUPONS, self::CUSTOM_LINES, self::TAXES ) ),
		);
	}

	/** @dataProvider deleted_product_denials */
	public function test_selling_echo_of_a_stored_line_whose_product_was_deleted_is_not_refused( array $denied ): void {
		// Arrange.
		$order_id = $this->make_pos_order( 'pos-open', 2 );
		$item_id  = $this->first_item( $order_id )->get_id();
		$line     = $this->line_after_product_delete( $order_id, 2 );
		foreach ( $denied as $cap ) {
			$this->deny( $cap );
		}

		// Act.
		$response = $this->push_update( $order_id, array( 'line_items' => array( $line ) ) );

		// Assert: wc/v3 never rebinds the item to a product that does not resolve, so the line is kept as stored.
		$this->assertSame( 200, $response->get_status(), 'Response: ' . wp_json_encode( $response->get_data() ) );
		$this->assertArrayNotHasKey( 'refused', $response->get_data() );
		$this->assertSame( $item_id, $this->first_item( $order_id )->get_id() );
		$this->assertSame( '20.00', $this->subtotal( $order_id ) );
	}

	public function test_selling_quantity_change_on_a_stored_line_whose_product_was_deleted_is_applied(): void {
		// Arrange.
		$order_id = $this->make_pos_order( 'pos-open', 2 );
		$item_id  = $this->first_item( $order_id )->get_id();
		$line     = $this->line_after_product_delete( $order_id, 3 );
		$this->deny_all();

		// Act.
		$response = $this->push_update( $order_id, array( 'line_items' => array( $line ) ) );

		// Assert.
		$this->assertSame( 200, $response->get_status(), 'Response: ' . wp_json_encode( $response->get_data() ) );
		$this->assertArrayNotHasKey( 'refused', $response->get_data() );
		$this->assertSame( $item_id, $this->first_item( $order_id )->get_id() );
		$this->assertSame( 3, $this->first_item( $order_id )->get_quantity() );
		$this->assertSame( '30.00', $this->subtotal( $order_id ) );
	}

	public function test_selling_echo_of_a_stored_line_whose_product_was_deleted_on_a_paid_sale_is_not_reported(): void {
		// Arrange: 20.00 with 1.00 cash recorded, so the sale is part-paid.
		$order_id = $this->make_pos_order( 'pos-open', 2 );
		$recorded = $this->record_cash( $order_id, '1.00' );
		$this->assertSame( 200, $recorded->get_status(), 'Response: ' . wp_json_encode( $recorded->get_data() ) );
		$this->assertSame( 'pos-partial', wc_get_order( $order_id )->get_status() );
		$line = $this->line_after_product_delete( $order_id, 2 );
		$this->deny_all();

		// Act.
		$response = $this->push_update( $order_id, array( 'line_items' => array( $line ) ) );

		// Assert: no refusal, not even a kept one.
		$this->assertSame( 200, $response->get_status(), 'Response: ' . wp_json_encode( $response->get_data() ) );
		$this->assertArrayNotHasKey( 'refused', $response->get_data() );
		$this->assertSame( array(), $this->notes_starting( $order_id, 'Kept without permission' ) );
	}

	public function test_selling_stored_custom_item_pushed_with_an_unresolvable_product_id_and_a_new_price_is_restored(): void {
		// Arrange: a stored custom item at 5; the push names a product that does not exist and prices it at 7.
		$order_id = $this->make_pos_order( 'pos-open', 2 );
		$order    = wc_get_order( $order_id );
		$custom   = new \WC_Order_Item_Product();
		$custom->set_name( 'Gift wrap' );
		$custom->set_quantity( 1 );
		$custom->set_subtotal( '5' );
		$custom->set_total( '5' );
		$custom->add_meta_data( '_woocommerce_pos_data', wp_json_encode( $this->pos_data( '5', '5' ) ) );
		$order->add_item( $custom );
		$order->calculate_totals();
		$order->save();
		$this->deny( self::CUSTOM_LINES );
		$line = array_merge( $this->pos_line( $custom->get_id(), '7', '7', 1 ), array( 'product_id' => 999999 ) );

		// Act.
		$response = $this->push_update( $order_id, array( 'line_items' => array( $line ) ) );

		// Assert: still the stored custom item, judged and restored as one.
		$this->assertSame( 200, $response->get_status(), 'Response: ' . wp_json_encode( $response->get_data() ) );
		$this->assertSame( array( $this->refusal( self::CUSTOM_LINES, false ) ), $response->get_data()['refused'] );
		$stored = wc_get_order( $order_id )->get_item( $custom->get_id() );
		$this->assertSame( 0, $stored->get_product_id() );
		$this->assertSame( '5.00', wc_format_decimal( $stored->get_subtotal(), 2 ) );
		$this->assertSame( '5', Meta_Normalizer::decode_to_array( $stored->get_meta( '_woocommerce_pos_data' ) )['price'] );
	}

	public function test_selling_create_with_a_filtered_tax_status_without_tax_permission_is_not_refused(): void {
		// Arrange: the store sells the product untaxed; only tax_status is filtered.
		$product = $this->product();
		add_filter(
			'wcpos_selling_reference',
			static function ( $ref ) {
				$ref['tax_status'] = 'none';
				return $ref;
			}
		);
		$this->deny( self::TAXES );
		$line                          = $this->catalogue_line( $product );
		$line['meta_data'][0]['value'] = wp_json_encode( $this->pos_data( '10', '10', array( 'tax_status' => 'none' ) ) );

		// Act.
		$response = $this->push_envelope(
			'create',
			array(
				'line_items' => array( $line ),
				'meta_data'  => $this->uuid_meta(),
			)
		);

		// Assert.
		$this->assertSame( 201, $response->get_status(), 'Response: ' . wp_json_encode( $response->get_data() ) );
		$this->assertArrayNotHasKey( 'refused', $response->get_data() );
	}

	public function test_selling_new_shipping_line_in_the_rounding_shape_without_custom_line_permission_is_dropped(): void {
		// Arrange: cash rounds to 0.05; the rounding exemption is for a fee only.
		$order_id = $this->make_pos_order( 'pos-open', 1, '10.02', '10.02' );
		$this->cash_rounding_increment( '0.05' );
		$this->deny( self::CUSTOM_LINES );
		$shipping = array_merge(
			$this->rounding_fee( '-0.02' ),
			array(
				'method_id'    => 'flat_rate',
				'method_title' => 'Rounding',
			)
		);
		unset( $shipping['name'] );

		// Act.
		$response = $this->push_update( $order_id, array( 'shipping_lines' => array( $shipping ) ) );

		// Assert.
		$this->assertSame( 200, $response->get_status(), 'Response: ' . wp_json_encode( $response->get_data() ) );
		$this->assertSame( array( $this->refusal( self::CUSTOM_LINES, false ) ), $response->get_data()['refused'] );
		$this->assertSame( array(), wc_get_order( $order_id )->get_shipping_methods() );
	}

	public function test_selling_rounding_fee_under_an_increment_set_only_on_a_non_cash_gateway_is_dropped(): void {
		// Arrange: no cash increment; bacs carries one, but only a cash gateway offers rounding.
		$order_id = $this->make_pos_order( 'pos-open', 1, '10.02', '10.02' );
		update_option(
			'woocommerce_pos_settings_payment_gateways',
			array(
				'gateways' => array(
					'pos_cash' => array( 'rounding_increment' => '' ),
					'bacs'     => array( 'rounding_increment' => '1' ),
				),
			)
		);
		$this->deny( self::CUSTOM_LINES );

		// Act.
		$response = $this->push_update( $order_id, array( 'fee_lines' => array( $this->rounding_fee( '-0.90' ) ) ) );

		// Assert.
		$this->assertSame( 200, $response->get_status(), 'Response: ' . wp_json_encode( $response->get_data() ) );
		$this->assertSame( array( $this->refusal( self::CUSTOM_LINES, false ) ), $response->get_data()['refused'] );
		$this->assertSame( array(), wc_get_order( $order_id )->get_fees() );
	}

	public function test_selling_create_tells_the_reference_filter_the_till_store(): void {
		// Arrange: the shaped forward loses `_pos_store`; the guard is told the store the order is stamped with.
		$stores  = array();
		$capture = static function ( $ref, $product, $store_id ) use ( &$stores ) {
			$stores[] = $store_id;
			return $ref;
		};
		add_filter( 'wcpos_selling_reference', $capture, 10, 3 );
		$this->deny( self::PRICES );
		$meta   = $this->uuid_meta();
		$meta[] = array(
			'key'   => '_pos_store',
			'value' => '7',
		);

		// Act.
		$response = $this->push_envelope(
			'create',
			array(
				'line_items' => array( $this->catalogue_line( $this->product() ) ),
				'meta_data'  => $meta,
			)
		);

		// Assert.
		$this->assertSame( 201, $response->get_status(), 'Response: ' . wp_json_encode( $response->get_data() ) );
		$this->assertSame( array( 7 ), array_values( array_unique( $stores ) ) );
	}

	/** Forget WooCommerce's gateway singleton so the next accessor call rebuilds it. */
	private function reset_gateway_singleton(): void {
		$property = new ReflectionProperty( WC_Payment_Gateways::class, '_instance' );
		wcpos_tests_reflection_access( $property );
		$property->setValue( null, null );
	}

	/** Build the gateway singleton the way a plugin calling it at plugins_loaded would: before the WCPOS filter exists (#2642). */
	private function build_gateway_singleton_before_wcpos_filter(): void {
		global $wp_filter;
		$removed = array();
		foreach ( $wp_filter['woocommerce_payment_gateways']->callbacks ?? array() as $priority => $callbacks ) {
			foreach ( $callbacks as $callback ) {
				if ( array( Gateways::class, 'payment_gateways' ) === $callback['function'] ) {
					$removed[] = array( $callback['function'], $priority );
					remove_filter( 'woocommerce_payment_gateways', $callback['function'], $priority );
				}
			}
		}
		$this->assertNotEmpty( $removed, 'The WCPOS gateway filter was expected to be registered.' );

		$this->gateways_built_early = true;
		$this->reset_gateway_singleton();
		WC()->payment_gateways();

		// Then the WCPOS filter is registered, after the list is already cached.
		foreach ( $removed as $entry ) {
			add_filter( 'woocommerce_payment_gateways', $entry[0], $entry[1] );
		}
	}

	public function test_selling_cash_rounding_fee_with_gateway_list_built_early_is_kept(): void {
		// Arrange: an open sale of 10.02, cash rounds to 0.05, and WooCommerce's cached gateway list lacks pos_cash.
		$order_id = $this->make_pos_order( 'pos-open', 1, '10.02', '10.02' );
		$this->cash_rounding_increment( '0.05' );
		$this->build_gateway_singleton_before_wcpos_filter();
		$this->assertArrayNotHasKey( 'pos_cash', WC()->payment_gateways()->payment_gateways() );
		$this->deny( self::CUSTOM_LINES );

		// Act.
		$response = $this->push_update( $order_id, array( 'fee_lines' => array( $this->rounding_fee( '-0.02' ) ) ) );

		// Assert.
		$this->assertSame( 200, $response->get_status(), 'Response: ' . wp_json_encode( $response->get_data() ) );
		$this->assertArrayNotHasKey( 'refused', $response->get_data() );
		$this->assertCount( 1, wc_get_order( $order_id )->get_fees() );
		$this->assertSame( '10.00', wc_format_decimal( wc_get_order( $order_id )->get_total(), 2 ) );
	}

	public function test_selling_echo_of_a_line_whose_variation_was_deleted_is_not_refused(): void {
		// Arrange: an open sale of one variation line (2 × 10); the variation is deleted while its parent lives on.
		$parent    = \Automattic\WooCommerce\RestApi\UnitTests\Helpers\ProductHelper::create_variation_product();
		$variation = wc_get_product( $parent->get_children()[0] );
		$variation->set_regular_price( '10' );
		$variation->set_price( '10' );
		$variation->save();
		$order = wc_create_order();
		$item  = new \WC_Order_Item_Product();
		$item->set_product( $variation );
		$item->set_quantity( 2 );
		$item->set_subtotal( '20' );
		$item->set_total( '20' );
		$item->add_meta_data( '_woocommerce_pos_data', wp_json_encode( $this->pos_data( '10', '10' ) ) );
		$order->add_item( $item );
		$order->set_created_via( 'woocommerce-pos' );
		$order->calculate_totals();
		$order->set_status( 'pos-open' );
		$order->update_meta_data( '_woocommerce_pos_uuid', self::REC );
		$order->save();
		$order_id = $order->get_id();
		$item_id  = $item->get_id();
		$pid      = $parent->get_id();
		$vid      = $variation->get_id();
		$variation->delete( true );
		wp_cache_flush();
		$this->assertSame( array( $pid, 0 ), array( $this->first_item( $order_id )->get_product_id(), $this->first_item( $order_id )->get_variation_id() ) );
		$this->deny( self::CUSTOM_LINES );
		$line = array_merge(
			$this->pos_line( $item_id, '10', '10', 2 ),
			array(
				'product_id'   => $pid,
				'variation_id' => $vid,
			)
		);

		// Act: the app still names (parent, variation).
		$response = $this->push_update( $order_id, array( 'line_items' => array( $line ) ) );

		// Assert: wc/v3 rebinds only to the variation when it resolves, so the line is kept as stored.
		$this->assertSame( 200, $response->get_status(), 'Response: ' . wp_json_encode( $response->get_data() ) );
		$this->assertArrayNotHasKey( 'refused', $response->get_data() );
		$this->assertSame( $item_id, $this->first_item( $order_id )->get_id() );
		$this->assertSame( 2, $this->first_item( $order_id )->get_quantity() );
		$this->assertSame( '20.00', $this->subtotal( $order_id ) );
	}

	public function test_selling_create_tax_class_reference_is_judged_at_the_till_store(): void {
		// Arrange: till store 7 sells at the reduced rate; the default store and the catalogue product are standard rate.
		if ( ! in_array( 'reduced-rate', \WC_Tax::get_tax_class_slugs(), true ) ) {
			\WC_Tax::create_tax_class( 'Reduced rate' );
		}
		add_filter(
			'wcpos_selling_reference',
			static function ( $ref, $product, $store_id ) {
				if ( 7 === $store_id ) {
					$ref['tax_class'] = 'reduced-rate';
				}
				return $ref;
			},
			10,
			3
		);
		$this->deny( self::TAXES );
		$meta              = $this->uuid_meta();
		$meta[]            = array(
			'key'   => '_pos_store',
			'value' => '7',
		);
		$line              = $this->catalogue_line( $this->product() );
		$line['tax_class'] = 'reduced-rate';

		// Act.
		$response = $this->push_envelope(
			'create',
			array(
				'line_items' => array( $line ),
				'meta_data'  => $meta,
			)
		);

		// Assert.
		$this->assertSame( 201, $response->get_status(), 'Response: ' . wp_json_encode( $response->get_data() ) );
		$this->assertArrayNotHasKey( 'refused', $response->get_data() );
		$this->assertSame( 'reduced-rate', $this->first_item( (int) $response->get_data()['document']['id'] )->get_tax_class() );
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

	private function correction_note( string $cashier, string $qty, string $item, string $refused, string $kept, string $words ): string {
		return sprintf( '%1$s rang %2$s × %3$s at %4$s; not permitted (%5$s); kept the store price %6$s.', $cashier, $qty, $item, $refused, $words, $kept );
	}

	public function test_selling_price_correction_on_open_sale_writes_one_note_and_one_log_line(): void {
		// Arrange.
		$order_id = $this->make_pos_order( 'pos-open', 1, '12', '12' );
		$item     = $this->first_item( $order_id );
		$expected = $this->correction_note( wp_get_current_user()->display_name, '1', $item->get_name(), '$11.00', '$12.00', 'discounts' );
		$prefix   = sprintf( 'WCPOS order #%d: ', $order_id ) . $expected;
		$this->deny( self::DISCOUNTS );
		$logged  = array();
		$capture = $this->capture_log( $logged );

		// Act.
		try {
			$response = $this->push_update( $order_id, array( 'line_items' => array( $this->pos_line( $item->get_id(), '11', '12', 1 ) ) ) );
		} finally {
			remove_filter( 'wcpos_logging', $capture, 10 );
		}

		// Assert.
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( '12.00', $this->subtotal( $order_id ) );
		$notes = $this->notes_starting( $order_id, $expected );
		$this->assertCount( 1, $notes );
		$this->assertSame( $expected, $notes[0]->content );
		$this->assertFalse( $notes[0]->customer_note );
		$this->assertCount( 1, array_filter( $logged, static fn( $message ) => 0 === strpos( $message, $prefix ) ) );
	}

	public function test_selling_price_raise_correction_on_open_sale_names_price_changes(): void {
		// Arrange.
		$order_id = $this->make_pos_order( 'pos-open', 2 );
		$item     = $this->first_item( $order_id );
		$expected = $this->correction_note( wp_get_current_user()->display_name, '2', $item->get_name(), '$24.00', '$20.00', 'price changes' );
		$this->deny( self::PRICES );

		// Act.
		$response = $this->push_update( $order_id, array( 'line_items' => array( $this->pos_line( $item->get_id(), '12', '10', 2 ) ) ) );

		// Assert.
		$this->assertSame( 200, $response->get_status() );
		$this->assertCount( 1, $this->notes_starting( $order_id, $expected ) );
	}

	public function test_selling_price_correction_repeat_push_adds_no_second_note(): void {
		// Arrange.
		$order_id = $this->make_pos_order( 'pos-open', 1, '12', '12' );
		$item     = $this->first_item( $order_id );
		$payload  = array( 'line_items' => array( $this->pos_line( $item->get_id(), '11', '12', 1 ) ) );
		$expected = $this->correction_note( wp_get_current_user()->display_name, '1', $item->get_name(), '$11.00', '$12.00', 'discounts' );
		$prefix   = sprintf( 'WCPOS order #%d: ', $order_id );
		$this->deny( self::DISCOUNTS );

		// Act.
		$first   = $this->push_update( $order_id, $payload );
		$logged  = array();
		$capture = $this->capture_log( $logged );
		try {
			$second = $this->push_update( $order_id, $payload );
		} finally {
			remove_filter( 'wcpos_logging', $capture, 10 );
		}

		// Assert.
		$this->assertSame( 200, $first->get_status() );
		$this->assertSame( 200, $second->get_status() );
		$this->assertCount( 1, $this->notes_starting( $order_id, $expected ) );
		$this->assertCount( 0, array_filter( $logged, static fn( $message ) => 0 === strpos( $message, $prefix ) && false !== strpos( $message, 'rang' ) ) );
	}

	public function test_selling_price_correction_different_refused_price_adds_one_more_note(): void {
		// Arrange.
		$order_id = $this->make_pos_order( 'pos-open', 1, '12', '12' );
		$item     = $this->first_item( $order_id );
		$cashier  = wp_get_current_user()->display_name;
		$this->deny( self::DISCOUNTS );

		// Act.
		$first  = $this->push_update( $order_id, array( 'line_items' => array( $this->pos_line( $item->get_id(), '11', '12', 1 ) ) ) );
		$second = $this->push_update( $order_id, array( 'line_items' => array( $this->pos_line( $item->get_id(), '10', '12', 1 ) ) ) );

		// Assert.
		$this->assertSame( 200, $first->get_status() );
		$this->assertSame( 200, $second->get_status() );
		$this->assertCount( 2, $this->notes_starting( $order_id, $cashier . ' rang ' ) );
		foreach ( array( '$11.00', '$10.00' ) as $refused ) {
			$expected = $this->correction_note( $cashier, '1', $item->get_name(), $refused, '$12.00', 'discounts' );
			$this->assertCount( 1, $this->notes_starting( $order_id, $expected ) );
		}
	}

	public function test_selling_price_edit_with_permission_writes_no_correction_note(): void {
		// Arrange.
		$order_id = $this->make_pos_order( 'pos-open', 1, '12', '12' );
		$item_id  = $this->first_item( $order_id )->get_id();

		// Act.
		$response = $this->push_update( $order_id, array( 'line_items' => array( $this->pos_line( $item_id, '11', '12', 1 ) ) ) );

		// Assert.
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( '11.00', $this->subtotal( $order_id ) );
		$notes = wc_get_order_notes( array( 'order_id' => $order_id ) );
		$this->assertCount( 0, array_filter( $notes, static fn( $note ) => false !== strpos( $note->content, ' rang ' ) ) );
	}

	public function test_selling_price_change_on_paid_sale_adds_no_correction_note(): void {
		// Arrange.
		$order_id = $this->make_pos_order( 'pos-open', 1 );
		$item_id  = $this->first_item( $order_id )->get_id();
		$recorded = $this->record_cash( $order_id, '1.00' );
		$this->assertSame( 200, $recorded->get_status() );
		$this->assertSame( 'pos-partial', wc_get_order( $order_id )->get_status() );
		$this->deny( self::PRICES );

		// Act.
		$response = $this->push_update( $order_id, array( 'line_items' => array( $this->pos_line( $item_id, '12', '10', 1 ) ) ) );

		// Assert.
		$this->assertSame( 200, $response->get_status() );
		$this->assertCount( 1, $this->notes_starting( $order_id, 'Kept without permission' ) );
		$notes = wc_get_order_notes( array( 'order_id' => $order_id ) );
		$this->assertCount( 0, array_filter( $notes, static fn( $note ) => false !== strpos( $note->content, ' rang ' ) ) );
	}

	public function test_selling_offline_record_after_price_correction_leaves_balance_explained(): void {
		// Arrange.
		$order_id = $this->make_pos_order( 'pos-open', 1, '12', '12' );
		$item     = $this->first_item( $order_id );
		$expected = $this->correction_note( wp_get_current_user()->display_name, '1', $item->get_name(), '$11.00', '$12.00', 'discounts' );
		$this->deny( self::DISCOUNTS );

		// Act.
		$pushed   = $this->push_update( $order_id, array( 'line_items' => array( $this->pos_line( $item->get_id(), '11', '12', 1 ) ) ) );
		$on_push  = $this->notes_starting( $order_id, $expected );
		$recorded = $this->record_cash( $order_id, '11.00' );

		// Assert.
		$this->assertSame( 200, $pushed->get_status() );
		$this->assertCount( 1, $on_push );
		$this->assertSame( 200, $recorded->get_status() );
		$order = wc_get_order( $order_id );
		$this->assertSame( '12.00', $order->get_total() );
		$this->assertSame( 'pos-partial', $order->get_status() );
		$this->assertCount( 1, $this->notes_starting( $order_id, $expected ) );
		$notes = wc_get_order_notes( array( 'order_id' => $order_id ) );
		$this->assertCount( 1, array_filter( $notes, static fn( $note ) => false !== strpos( $note->content, ' rang ' ) ) );
	}

	public function test_selling_regular_price_correction_at_same_total_writes_no_correction_note(): void {
		$order_id = $this->make_pos_order( 'pos-open', 1 );
		$item_id  = $this->first_item( $order_id )->get_id();
		$this->deny( self::PRICES );

		$response = $this->push_update( $order_id, array( 'line_items' => array( $this->pos_line( $item_id, '10', '12', 1 ) ) ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array( $this->refusal( self::PRICES, false ) ), $response->get_data()['refused'] );
		$this->assertSame( '10.00', $this->subtotal( $order_id ) );
		$notes = wc_get_order_notes( array( 'order_id' => $order_id ) );
		$this->assertCount( 0, array_filter( $notes, static fn( $note ) => false !== strpos( $note->content, ' rang ' ) ) );
	}

	public function test_selling_price_correction_repeat_push_with_entity_in_cashier_name_adds_no_second_note(): void {
		$user_id = get_current_user_id();
		wp_update_user( array( 'ID' => $user_id, 'display_name' => 'Tom & Jerry' ) );
		$this->assertSame( 'Tom &amp; Jerry', get_userdata( $user_id )->display_name );
		$order_id = $this->make_pos_order( 'pos-open', 1, '12', '12' );
		$item_id  = $this->first_item( $order_id )->get_id();
		$payload  = array( 'line_items' => array( $this->pos_line( $item_id, '11', '12', 1 ) ) );
		$this->deny( self::DISCOUNTS );

		$first  = $this->push_update( $order_id, $payload );
		$second = $this->push_update( $order_id, $payload );
		$third  = $this->push_update( $order_id, $payload );

		$this->assertSame( 200, $first->get_status() );
		$this->assertSame( 200, $second->get_status() );
		$this->assertSame( 200, $third->get_status() );
		$notes = wc_get_order_notes( array( 'order_id' => $order_id ) );
		$this->assertCount( 1, array_filter( $notes, static fn( $note ) => false !== strpos( $note->content, ' rang ' ) ) );
	}

	public function test_selling_price_correction_on_create_writes_one_note_and_one_log_line(): void {
		// Arrange.
		$product  = $this->product( '10' );
		$expected = $this->correction_note( wp_get_current_user()->display_name, '1', $product->get_name(), '$7.00', '$10.00', 'discounts' );
		$this->deny( self::DISCOUNTS );
		$logged  = array();
		$capture = $this->capture_log( $logged );

		// Act.
		try {
			$response = $this->push_envelope(
				'create',
				array(
					'line_items' => array( $this->catalogue_line( $product, '7' ) ),
					'meta_data'  => $this->uuid_meta(),
				)
			);
		} finally {
			remove_filter( 'wcpos_logging', $capture, 10 );
		}

		// Assert.
		$this->assertSame( 201, $response->get_status() );
		$order_id = (int) $response->get_data()['document']['id'];
		$notes    = $this->notes_starting( $order_id, $expected );
		$this->assertCount( 1, $notes );
		$this->assertSame( $expected, $notes[0]->content );
		$this->assertFalse( $notes[0]->customer_note );
		$prefix = sprintf( 'WCPOS order #%d: ', $order_id ) . $expected;
		$this->assertCount( 1, array_filter( $logged, static fn( $message ) => 0 === strpos( $message, $prefix ) ) );
	}

	public function test_selling_create_with_nothing_refused_writes_no_correction_note(): void {
		// Arrange.
		$product = $this->product( '10' );
		$this->deny( self::DISCOUNTS );

		// Act.
		$response = $this->push_envelope(
			'create',
			array(
				'line_items' => array( $this->catalogue_line( $product ) ),
				'meta_data'  => $this->uuid_meta(),
			)
		);

		// Assert.
		$this->assertSame( 201, $response->get_status() );
		$this->assertArrayNotHasKey( 'refused', $response->get_data() );
		$notes = wc_get_order_notes( array( 'order_id' => (int) $response->get_data()['document']['id'] ) );
		$this->assertCount( 0, array_filter( $notes, static fn( $note ) => false !== strpos( $note->content, ' rang ' ) ) );
	}

	public function test_selling_price_correction_repeat_push_with_ampersand_and_quote_in_item_name_adds_no_second_note(): void {
		// Arrange.
		$order_id = $this->make_pos_order( 'pos-open', 1, '12', '12' );
		$item     = $this->first_item( $order_id );
		$item->set_name( 'Fish & "Chips"' );
		$item->save();
		$this->deny( self::DISCOUNTS );
		$payload = array( 'line_items' => array( $this->pos_line( $item->get_id(), '11', '12', 1 ) ) );

		// Act.
		$first  = $this->push_update( $order_id, $payload );
		$second = $this->push_update( $order_id, $payload );

		// Assert.
		$this->assertSame( 200, $first->get_status() );
		$this->assertSame( 200, $second->get_status() );
		$notes = wc_get_order_notes( array( 'order_id' => $order_id ) );
		$this->assertCount( 1, array_filter( $notes, static fn( $note ) => false !== strpos( $note->content, ' rang ' ) ) );
	}
}
