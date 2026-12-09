<?php
/**
 * Pins for three review findings on the #2986 selling judges (roadmap#625): a refused new line is
 * restored to the filtered store reference (price and tax class), and a fee's tax status cannot be
 * changed through its `_woocommerce_pos_data` meta without the tax permission.
 *
 * Each finding test drives the real v2 push route and reads storage back. Each has a control that
 * passes on b338b743, so a failure is the finding, not the fixture.
 *
 * @package WCPOS\WooCommercePOS\Tests\Services
 */

namespace WCPOS\WooCommercePOS\Tests\Services;

// phpcs:disable Squiz.Commenting, Generic.Commenting -- Compact pin scenarios.

use WCPOS\WooCommercePOS\Payments\Contract\Ledger;
use WCPOS\WooCommercePOS\Services\Selling_Guard;
use WCPOS\WooCommercePOS\Sync\Api;
use WCPOS\WooCommercePOS\Sync\Meta_Normalizer;
use WCPOS\WooCommercePOS\Sync\Order_Serializer;
use WCPOS\WooCommercePOS\Tests\Sync\Sync_REST_Store_Test_Case;
use WP_REST_Request;

/**
 * @covers \WCPOS\WooCommercePOS\Services\Selling_Guard
 */
class Test_Selling_Guard_Codex_Findings extends Sync_REST_Store_Test_Case {
	private const REC = '6c3f9d2e-5b8a-4f4c-8d7e-3f2a1b0c9d8e';
	private $mutation_seq = 0;

	public function setUp(): void {
		parent::setUp();
		$_SERVER['HTTP_X_WCPOS'] = '1';
	}

	public function tearDown(): void {
		unset( $_SERVER['HTTP_X_WCPOS'] );
		remove_all_filters( 'wcpos_selling_reference' );
		parent::tearDown();
	}

	private function push_envelope( string $operation, array $payload, $base_revision = null ) {
		$envelope = array(
			'mutationId'   => sprintf( 'b8c9d0e1-7777-4888-9999-%012d', ++$this->mutation_seq ),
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

	private function order_revision( int $order_id ): string {
		$request = new WP_REST_Request( 'GET', '/wc/v3/orders/' . $order_id );
		$request->set_param( 'dp', '6' );
		$data = Meta_Normalizer::normalize( rest_do_request( $request )->get_data() );

		return Order_Serializer::canonical_revision( Order_Serializer::add_pos_links( $data, wc_get_order( $order_id ) ) );
	}

	private function uuid_meta(): array {
		return array(
			array(
				'key'   => '_woocommerce_pos_uuid',
				'value' => self::REC,
			),
		);
	}

	private function product( string $price = '10' ): \WC_Product {
		return \Automattic\WooCommerce\RestApi\UnitTests\Helpers\ProductHelper::create_simple_product(
			array(
				'regular_price' => $price,
				'price'         => $price,
			)
		);
	}

	private function deny( string $cap ): void {
		wp_get_current_user()->add_cap( $cap, false );
	}

	private function refusal( string $permission ): array {
		$messages = array(
			Selling_Guard::DISCOUNTS => array( 'wcpos_discount_not_permitted', 'You are not allowed to give discounts.' ),
			Selling_Guard::TAXES     => array( 'wcpos_tax_not_permitted', 'You are not allowed to change tax.' ),
		);

		return array(
			'permission' => $permission,
			'code'       => $messages[ $permission ][0],
			'message'    => $messages[ $permission ][1],
			'kept'       => false,
		);
	}

	/** The store sells the product at $price (regular $price) with the given tax class. */
	private function store_reference( ?string $price, ?string $tax_class = null ): void {
		add_filter(
			'wcpos_selling_reference',
			static function ( $ref ) use ( $price, $tax_class ) {
				if ( null !== $price ) {
					$ref['price']         = $price;
					$ref['regular_price'] = $price;
				}
				if ( null !== $tax_class ) {
					$ref['tax_class'] = $tax_class;
				}
				return $ref;
			}
		);
	}

	/** A new line as the till pushes it: pos_data price/regular, subtotal and total = $money × qty. */
	private function new_line( \WC_Product $product, string $price, string $regular, ?string $money = null, array $extra = array() ): array {
		$amount = wc_format_decimal( (float) ( $money ?? $price ), 2 );

		return array_merge(
			array(
				'product_id' => $product->get_id(),
				'quantity'   => 1,
				'subtotal'   => $amount,
				'total'      => $amount,
				'meta_data'  => array(
					array(
						'key'   => '_woocommerce_pos_data',
						'value' => wp_json_encode(
							array(
								'price'         => $price,
								'regular_price' => $regular,
								'tax_status'    => 'taxable',
							)
						),
					),
				),
			),
			$extra
		);
	}

	private function create( array $line ) {
		return $this->push_envelope(
			'create',
			array(
				'line_items' => array( $line ),
				'meta_data'  => $this->uuid_meta(),
			)
		);
	}

	private function only_item( $response ): \WC_Order_Item_Product {
		$items = wc_get_order( (int) $response->get_data()['document']['id'] )->get_items();
		$this->assertCount( 1, $items );

		return reset( $items );
	}

	private function ten_percent_tax( bool $inclusive = false ): void {
		update_option( 'woocommerce_calc_taxes', 'yes' );
		update_option( 'woocommerce_prices_include_tax', $inclusive ? 'yes' : 'no' );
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
	}

	private function reduced_rate_class(): void {
		if ( ! in_array( 'reduced-rate', \WC_Tax::get_tax_class_slugs(), true ) ) {
			\WC_Tax::create_tax_class( 'Reduced rate' );
		}
	}

	// ---- F1: a refused new line is priced from the unfiltered catalogue. ----

	public function test_f1_new_line_below_the_store_price_without_discount_permission_is_priced_at_the_store_price(): void {
		// Arrange: the product is 10 globally, 8 at the store.
		$product = $this->product();
		$this->store_reference( '8' );
		$this->deny( Selling_Guard::DISCOUNTS );

		// Act.
		$response = $this->create( $this->new_line( $product, '6', '8' ) );

		// Assert.
		$this->assertSame( 201, $response->get_status(), 'Response: ' . wp_json_encode( $response->get_data() ) );
		$this->assertSame( array( $this->refusal( Selling_Guard::DISCOUNTS ) ), $response->get_data()['refused'] );
		$item = $this->only_item( $response );
		$this->assertSame( '8', Meta_Normalizer::decode_to_array( $item->get_meta( '_woocommerce_pos_data' ) )['price'] );
		$this->assertSame( '8.00', wc_format_decimal( $item->get_subtotal(), 2 ), 'subtotal' );
		$this->assertSame( '8.00', wc_format_decimal( $item->get_total(), 2 ), 'total' );
	}

	public function test_f1_new_line_below_the_store_price_in_a_tax_inclusive_store_is_priced_at_the_store_price(): void {
		// Arrange: prices include 10% tax; the product is 10 globally, 8 at the store.
		$this->ten_percent_tax( true );
		$product = $this->product();
		$this->store_reference( '8' );
		$this->deny( Selling_Guard::DISCOUNTS );

		// Act: the till pushes the ex-tax money for a gross 6.
		$response = $this->create( $this->new_line( $product, '6', '8', (string) ( 6 / 1.1 ) ) );

		// Assert: the line's gross is the store price, 8.
		$this->assertSame( 201, $response->get_status(), 'Response: ' . wp_json_encode( $response->get_data() ) );
		$this->assertSame( array( $this->refusal( Selling_Guard::DISCOUNTS ) ), $response->get_data()['refused'] );
		$item = $this->only_item( $response );
		$this->assertSame( '8', Meta_Normalizer::decode_to_array( $item->get_meta( '_woocommerce_pos_data' ) )['price'] );
		$this->assertSame( '8.00', wc_format_decimal( (float) $item->get_subtotal() + (float) $item->get_subtotal_tax(), 2 ), 'gross subtotal' );
		$this->assertSame( '8.00', wc_format_decimal( (float) $item->get_total() + (float) $item->get_total_tax(), 2 ), 'gross total' );
	}

	public function test_f1_control_new_line_below_the_catalogue_price_without_a_store_reference_is_priced_at_the_catalogue(): void {
		// Arrange: no store reference, so the reference is the catalogue's 10.
		$product = $this->product();
		$this->deny( Selling_Guard::DISCOUNTS );

		// Act.
		$response = $this->create( $this->new_line( $product, '6', '10' ) );

		// Assert.
		$this->assertSame( 201, $response->get_status(), 'Response: ' . wp_json_encode( $response->get_data() ) );
		$this->assertSame( array( $this->refusal( Selling_Guard::DISCOUNTS ) ), $response->get_data()['refused'] );
		$item = $this->only_item( $response );
		$this->assertSame( '10', Meta_Normalizer::decode_to_array( $item->get_meta( '_woocommerce_pos_data' ) )['price'] );
		$this->assertSame( '10.00', wc_format_decimal( $item->get_subtotal(), 2 ) );
		$this->assertSame( '10.00', wc_format_decimal( $item->get_total(), 2 ) );
	}

	public function test_f1_control_new_line_below_the_store_price_with_discount_permission_keeps_the_pushed_price(): void {
		// Arrange.
		$product = $this->product();
		$this->store_reference( '8' );

		// Act.
		$response = $this->create( $this->new_line( $product, '6', '8' ) );

		// Assert.
		$this->assertSame( 201, $response->get_status(), 'Response: ' . wp_json_encode( $response->get_data() ) );
		$this->assertArrayNotHasKey( 'refused', $response->get_data() );
		$this->assertSame( '6.00', wc_format_decimal( $this->only_item( $response )->get_subtotal(), 2 ) );
	}

	// ---- F2: a refused new line's tax class falls back to the global product's. ----

	public function test_f2_new_line_tax_class_change_without_tax_permission_takes_the_store_reference_class(): void {
		// Arrange: the store sells the product at the reduced rate; the catalogue product is standard rate.
		$this->reduced_rate_class();
		$product = $this->product();
		$this->store_reference( null, 'reduced-rate' );
		$this->deny( Selling_Guard::TAXES );

		// Act: the cashier pushes the standard class.
		$response = $this->create( $this->new_line( $product, '10', '10', null, array( 'tax_class' => '' ) ) );

		// Assert.
		$this->assertSame( '', $product->get_tax_class() );
		$this->assertSame( 201, $response->get_status(), 'Response: ' . wp_json_encode( $response->get_data() ) );
		$this->assertSame( array( $this->refusal( Selling_Guard::TAXES ) ), $response->get_data()['refused'] );
		$this->assertSame( 'reduced-rate', $this->only_item( $response )->get_tax_class() );
	}

	public function test_f2_control_new_line_tax_class_change_without_a_store_reference_takes_the_catalogue_class(): void {
		// Arrange: no store reference, so the reference class is the product's standard class.
		$this->reduced_rate_class();
		$product = $this->product();
		$this->deny( Selling_Guard::TAXES );

		// Act.
		$response = $this->create( $this->new_line( $product, '10', '10', null, array( 'tax_class' => 'reduced-rate' ) ) );

		// Assert.
		$this->assertSame( 201, $response->get_status(), 'Response: ' . wp_json_encode( $response->get_data() ) );
		$this->assertSame( array( $this->refusal( Selling_Guard::TAXES ) ), $response->get_data()['refused'] );
		$this->assertSame( '', $this->only_item( $response )->get_tax_class() );
	}

	// ---- F3: a fee's tax status changed through its pos_data meta. ----

	/** A stored open POS sale with one product line and a taxable positive fee of 5 carrying tax. */
	private function sale_with_taxed_fee( string $tip = '' ): array {
		$fee = new \WC_Order_Item_Fee();
		$fee->set_name( 'Service' );
		$fee->set_total( '5' );
		$fee->set_tax_status( 'taxable' );
		$fee->set_tax_class( '' );
		if ( '' !== $tip ) {
			$fee->add_meta_data( Ledger::TIP_FEE_META_KEY, $tip );
		}

		return $this->sale_with_taxed( $fee );
	}

	/** A stored open POS sale with one product line and a shipping line of 5 carrying tax. */
	private function sale_with_taxed_shipping(): array {
		$shipping = new \WC_Order_Item_Shipping();
		$shipping->set_method_id( 'flat_rate' );
		$shipping->set_method_title( 'Flat rate' );
		$shipping->set_total( '5' );

		return $this->sale_with_taxed( $shipping );
	}

	private function sale_with_taxed( \WC_Order_Item $extra ): array {
		$this->ten_percent_tax();
		$order = wc_create_order();
		$order->add_product( $this->product(), 1 );
		$order->add_item( $extra );
		$order->set_created_via( 'woocommerce-pos' );
		$order->calculate_totals();
		$order->set_status( 'pos-open' );
		$order->update_meta_data( '_woocommerce_pos_uuid', self::REC );
		$order->save();
		$this->assertSame( '0.50', $this->line_tax( $order->get_id(), $extra->get_id() ), 'precondition: the stored line carries tax' );

		return array( $order->get_id(), $extra->get_id() );
	}

	private function line_tax( int $order_id, int $item_id ): string {
		return wc_format_decimal( wc_get_order( $order_id )->get_item( $item_id )->get_total_tax(), 2 );
	}

	private function only_fee( int $order_id ): \WC_Order_Item_Fee {
		$fees = wc_get_order( $order_id )->get_fees();
		$this->assertCount( 1, $fees );

		return reset( $fees );
	}

	private function pos_data( ?string $tax_status ): array {
		return null === $tax_status ? array() : array(
			'meta_data' => array(
				array(
					'key'   => '_woocommerce_pos_data',
					'value' => wp_json_encode(
						array(
							'amount'             => '5',
							'percent'            => false,
							'prices_include_tax' => false,
							'tax_status'         => $tax_status,
						)
					),
				),
			),
		);
	}

	/** The stored fee pushed back with its top-level fields unchanged, and pos_data carrying $tax_status. */
	private function fee_line( int $fee_id, ?string $tax_status ): array {
		return array(
			'id'         => $fee_id,
			'name'       => 'Service',
			'total'      => '5.00',
			'tax_status' => 'taxable',
			'tax_class'  => '',
		) + $this->pos_data( $tax_status );
	}

	private function push_fee( int $order_id, int $fee_id, ?string $tax_status ) {
		return $this->push_line( $order_id, 'fee_lines', $this->fee_line( $fee_id, $tax_status ) );
	}

	private function push_line( int $order_id, string $key, array $line ) {
		return $this->push_envelope(
			'update',
			array(
				$key        => array( $line ),
				'meta_data' => $this->uuid_meta(),
			),
			$this->order_revision( $order_id )
		);
	}

	public function test_f3_fee_tax_status_none_through_pos_data_without_tax_permission_is_refused(): void {
		// Arrange.
		list( $order_id, $fee_id ) = $this->sale_with_taxed_fee();
		$this->deny( Selling_Guard::TAXES );

		// Act.
		$response = $this->push_fee( $order_id, $fee_id, 'none' );

		// Assert.
		$this->assertSame( 200, $response->get_status(), 'Response: ' . wp_json_encode( $response->get_data() ) );
		$this->assertSame( '0.50', wc_format_decimal( $this->only_fee( $order_id )->get_total_tax(), 2 ), 'fee tax kept' );
		$this->assertSame( array( $this->refusal( Selling_Guard::TAXES ) ), $response->get_data()['refused'] ?? null );
	}

	public function test_f3_control_fee_tax_status_none_through_pos_data_with_tax_permission_clears_the_tax(): void {
		// Arrange.
		list( $order_id, $fee_id ) = $this->sale_with_taxed_fee();

		// Act.
		$response = $this->push_fee( $order_id, $fee_id, 'none' );

		// Assert: the pos_data status is what clears the fee's tax.
		$this->assertSame( 200, $response->get_status(), 'Response: ' . wp_json_encode( $response->get_data() ) );
		$this->assertArrayNotHasKey( 'refused', $response->get_data() );
		$this->assertSame( '0.00', wc_format_decimal( $this->only_fee( $order_id )->get_total_tax(), 2 ) );
	}

	public function test_f3_control_fee_taxable_through_pos_data_without_tax_permission_keeps_the_tax(): void {
		// Arrange.
		list( $order_id, $fee_id ) = $this->sale_with_taxed_fee();
		$this->deny( Selling_Guard::TAXES );

		// Act.
		$response = $this->push_fee( $order_id, $fee_id, 'taxable' );

		// Assert.
		$this->assertSame( 200, $response->get_status(), 'Response: ' . wp_json_encode( $response->get_data() ) );
		$this->assertArrayNotHasKey( 'refused', $response->get_data() );
		$this->assertSame( '0.50', wc_format_decimal( $this->only_fee( $order_id )->get_total_tax(), 2 ) );
	}

	// ---- Pins added with the F1-F3 fix. ----

	private function variation(): \WC_Product_Variation {
		$variable = \Automattic\WooCommerce\RestApi\UnitTests\Helpers\ProductHelper::create_variation_product();

		return wc_get_product( $variable->get_children()[0] );
	}

	public function test_f1_new_variation_line_below_the_store_price_without_discount_permission_is_priced_at_the_store_price(): void {
		// Arrange: the variation is 10 globally, 8 at the store.
		$variation = $this->variation();
		$this->store_reference( '8' );
		$this->deny( Selling_Guard::DISCOUNTS );
		$extra = array(
			'product_id'   => $variation->get_parent_id(),
			'variation_id' => $variation->get_id(),
		);

		// Act.
		$response = $this->create( $this->new_line( $variation, '6', '8', null, $extra ) );

		// Assert.
		$this->assertSame( 201, $response->get_status(), 'Response: ' . wp_json_encode( $response->get_data() ) );
		$this->assertSame( array( $this->refusal( Selling_Guard::DISCOUNTS ) ), $response->get_data()['refused'] );
		$item = $this->only_item( $response );
		$this->assertSame( $variation->get_id(), $item->get_variation_id() );
		$this->assertSame( '8.00', wc_format_decimal( $item->get_subtotal(), 2 ), 'subtotal' );
		$this->assertSame( '8.00', wc_format_decimal( $item->get_total(), 2 ), 'total' );
	}

	public function test_f1_new_line_at_the_store_price_with_a_refused_tax_change_keeps_the_store_price(): void {
		// Arrange: the product is 10 globally, 8 at the store; the cashier may not change tax.
		$this->reduced_rate_class();
		$product = $this->product();
		$this->store_reference( '8' );
		$this->deny( Selling_Guard::TAXES );

		// Act: the line is at the store price; only its class moves.
		$response = $this->create( $this->new_line( $product, '8', '8', null, array( 'tax_class' => 'reduced-rate' ) ) );

		// Assert: the tax change is refused and the line keeps the store price, not the catalogue 10.
		$this->assertSame( 201, $response->get_status(), 'Response: ' . wp_json_encode( $response->get_data() ) );
		$this->assertSame( array( $this->refusal( Selling_Guard::TAXES ) ), $response->get_data()['refused'] );
		$item = $this->only_item( $response );
		$this->assertSame( '', $item->get_tax_class() );
		$this->assertSame( '8.00', wc_format_decimal( $item->get_subtotal(), 2 ), 'subtotal' );
		$this->assertSame( '8.00', wc_format_decimal( $item->get_total(), 2 ), 'total' );
	}

	public function test_f2_new_variation_line_tax_class_change_without_tax_permission_takes_the_store_reference_class(): void {
		// Arrange: the store sells the variation at the reduced rate; the catalogue variation is standard rate.
		$this->reduced_rate_class();
		$variation = $this->variation();
		$this->store_reference( null, 'reduced-rate' );
		$this->deny( Selling_Guard::TAXES );
		$extra = array(
			'product_id'   => $variation->get_parent_id(),
			'variation_id' => $variation->get_id(),
			'tax_class'    => '',
		);

		// Act.
		$response = $this->create( $this->new_line( $variation, '10', '10', null, $extra ) );

		// Assert.
		$this->assertSame( 201, $response->get_status(), 'Response: ' . wp_json_encode( $response->get_data() ) );
		$this->assertSame( array( $this->refusal( Selling_Guard::TAXES ) ), $response->get_data()['refused'] );
		$this->assertSame( 'reduced-rate', $this->only_item( $response )->get_tax_class() );
	}

	public function test_f2_control_new_line_tax_class_change_with_tax_permission_keeps_the_pushed_class(): void {
		// Arrange.
		$this->reduced_rate_class();
		$product = $this->product();
		$this->store_reference( null, 'reduced-rate' );

		// Act.
		$response = $this->create( $this->new_line( $product, '10', '10', null, array( 'tax_class' => '' ) ) );

		// Assert.
		$this->assertSame( 201, $response->get_status(), 'Response: ' . wp_json_encode( $response->get_data() ) );
		$this->assertArrayNotHasKey( 'refused', $response->get_data() );
		$this->assertSame( '', $this->only_item( $response )->get_tax_class() );
	}

	public function test_f2_new_line_store_reference_taxable_on_an_untaxed_product_is_taxed(): void {
		// Arrange: the catalogue product is not taxable; the store taxes it.
		$this->ten_percent_tax();
		$product = $this->product();
		$product->set_tax_status( 'none' );
		$product->save();
		add_filter(
			'wcpos_selling_reference',
			static function ( $ref ) {
				$ref['tax_status'] = 'taxable';
				return $ref;
			}
		);
		$this->deny( Selling_Guard::TAXES );
		$line = $this->new_line( $product, '10', '10' );
		$line['meta_data'][0]['value'] = wp_json_encode(
			array(
				'price'         => '10',
				'regular_price' => '10',
				'tax_status'    => 'none',
			)
		);

		// Act.
		$response = $this->create( $line );

		// Assert: the refused status goes back to the store's, and the line carries the store's tax.
		$this->assertSame( 201, $response->get_status(), 'Response: ' . wp_json_encode( $response->get_data() ) );
		$this->assertSame( array( $this->refusal( Selling_Guard::TAXES ) ), $response->get_data()['refused'] );
		$item = $this->only_item( $response );
		$this->assertSame( 'taxable', Meta_Normalizer::decode_to_array( $item->get_meta( '_woocommerce_pos_data' ) )['tax_status'] );
		$tax = wc_format_decimal( $item->get_total_tax(), 2 );
		$this->assertSame( '1.00', $tax, 'line tax' );
	}

	public function test_f3_tip_fee_tax_status_none_through_pos_data_without_tax_permission_is_exempt(): void {
		// Arrange.
		list( $order_id, $fee_id ) = $this->sale_with_taxed_fee( 'pay-1' );
		$this->deny( Selling_Guard::TAXES );

		// Act.
		$response = $this->push_fee( $order_id, $fee_id, 'none' );

		// Assert: the tip fee is the payment ledger's line, so the guard leaves it alone.
		$this->assertSame( 200, $response->get_status(), 'Response: ' . wp_json_encode( $response->get_data() ) );
		$this->assertArrayNotHasKey( 'refused', $response->get_data() );
		$this->assertSame( '0.00', $this->line_tax( $order_id, $fee_id ) );
	}

	public function test_f3_fee_pos_data_change_on_a_paid_sale_is_kept_and_reported(): void {
		// Arrange.
		list( $order_id, $fee_id ) = $this->sale_with_taxed_fee();
		$this->deny( Selling_Guard::TAXES );
		$forward = array( 'fee_lines' => array( $this->fee_line( $fee_id, 'none' ) ) );

		// Act: the judge on a sale that carries a payment.
		$judged = Selling_Guard::judge_taxes( wc_get_order( $order_id ), $forward, true );

		// Assert.
		$this->assertSame( $forward, $judged['forward'] );
		$this->assertSame( array( array_merge( $this->refusal( Selling_Guard::TAXES ), array( 'kept' => true ) ) ), $judged['refused'] );
	}

	private function shipping_line( int $item_id, ?string $tax_status ): array {
		return array(
			'id'           => $item_id,
			'method_id'    => 'flat_rate',
			'method_title' => 'Flat rate',
			'total'        => '5.00',
		) + $this->pos_data( $tax_status );
	}

	public function test_f3_shipping_tax_status_none_through_pos_data_without_tax_permission_is_refused(): void {
		// Arrange.
		list( $order_id, $item_id ) = $this->sale_with_taxed_shipping();
		$this->deny( Selling_Guard::TAXES );

		// Act.
		$response = $this->push_line( $order_id, 'shipping_lines', $this->shipping_line( $item_id, 'none' ) );

		// Assert.
		$this->assertSame( 200, $response->get_status(), 'Response: ' . wp_json_encode( $response->get_data() ) );
		$this->assertSame( '0.50', $this->line_tax( $order_id, $item_id ), 'shipping tax kept' );
		$this->assertSame( array( $this->refusal( Selling_Guard::TAXES ) ), $response->get_data()['refused'] ?? null );
	}

	public function test_f3_control_shipping_tax_status_none_through_pos_data_with_tax_permission_clears_the_tax(): void {
		// Arrange.
		list( $order_id, $item_id ) = $this->sale_with_taxed_shipping();

		// Act.
		$response = $this->push_line( $order_id, 'shipping_lines', $this->shipping_line( $item_id, 'none' ) );

		// Assert.
		$this->assertSame( 200, $response->get_status(), 'Response: ' . wp_json_encode( $response->get_data() ) );
		$this->assertArrayNotHasKey( 'refused', $response->get_data() );
		$this->assertSame( '0.00', $this->line_tax( $order_id, $item_id ) );
	}
}
