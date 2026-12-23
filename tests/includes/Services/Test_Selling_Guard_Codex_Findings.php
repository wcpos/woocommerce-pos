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
			Selling_Guard::PRICES    => array( 'wcpos_price_not_permitted', 'You are not allowed to change prices.' ),
			Selling_Guard::TAXES     => array( 'wcpos_tax_not_permitted', 'You are not allowed to change tax.' ),
			Selling_Guard::CUSTOM_LINES => array( 'wcpos_custom_line_not_permitted', 'You are not allowed to add custom items, fees or shipping.' ),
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

	// ---- G1: a new line's pushed money is judged against the store reference (#2986 re-derive). ----

	/** A new line at pos_data $price × $qty with the pushed subtotal and total as given, unrounded as the till sends them. */
	private function g1_line( \WC_Product $product, string $price, int $qty, string $subtotal, ?string $total = null, array $extra = array() ): array {
		return array_merge(
			$this->new_line( $product, $price, $price, null, $extra ),
			array(
				'quantity' => $qty,
				'subtotal' => $subtotal,
				'total'    => $total ?? $subtotal,
			)
		);
	}

	private function money( \WC_Order_Item_Product $item ): array {
		return array( wc_format_decimal( $item->get_subtotal(), 2 ), wc_format_decimal( $item->get_total(), 2 ) );
	}

	private function gross( \WC_Order_Item_Product $item ): array {
		return array(
			wc_format_decimal( (float) $item->get_subtotal() + (float) $item->get_subtotal_tax(), 2 ),
			wc_format_decimal( (float) $item->get_total() + (float) $item->get_total_tax(), 2 ),
		);
	}

	/** A stored open POS sale with one line of $product at its price × $qty; returns the order and item ids. */
	private function open_sale( \WC_Product $product, int $qty, string $tax_status = 'taxable' ): array {
		$order = wc_create_order();
		$item  = new \WC_Order_Item_Product();
		$item->set_product( $product );
		$item->set_quantity( $qty );
		$item->set_subtotal( (string) ( (float) $product->get_price() * $qty ) );
		$item->set_total( (string) ( (float) $product->get_price() * $qty ) );
		$item->add_meta_data(
			'_woocommerce_pos_data',
			wp_json_encode(
				array(
					'price'         => $product->get_price(),
					'regular_price' => $product->get_price(),
					'tax_status'    => $tax_status,
				)
			)
		);
		$order->add_item( $item );
		$order->set_created_via( 'woocommerce-pos' );
		$order->calculate_totals();
		$order->set_status( 'pos-open' );
		$order->update_meta_data( '_woocommerce_pos_uuid', self::REC );
		$order->save();

		return array( $order->get_id(), $item->get_id() );
	}

	/** A tax class `higher-rate` taxed at 20%. */
	private function higher_rate_class(): void {
		if ( ! in_array( 'higher-rate', \WC_Tax::get_tax_class_slugs(), true ) ) {
			\WC_Tax::create_tax_class( 'Higher rate' );
		}
		\WC_Tax::_insert_tax_rate(
			array(
				'tax_rate_country'  => '',
				'tax_rate'          => '20.0000',
				'tax_rate_name'     => 'VAT high',
				'tax_rate_priority' => 1,
				'tax_rate_compound' => 0,
				'tax_rate_shipping' => 1,
				'tax_rate_order'    => 1,
				'tax_rate_class'    => 'higher-rate',
			)
		);
	}

	public function test_g1_new_excl_subtotal_cut_without_discount_permission_is_refused_and_stored_at_the_reference(): void {
		// Arrange: the product is 10; the cashier may not discount.
		$product = $this->product();
		$this->deny( Selling_Guard::DISCOUNTS );

		// Act: pos_data shows the reference price, the money is cut from 20 to 14.
		$response = $this->create( $this->g1_line( $product, '10', 2, '14.00' ) );

		// Assert.
		$this->assertSame( 201, $response->get_status(), 'Response: ' . wp_json_encode( $response->get_data() ) );
		$this->assertSame( array( $this->refusal( Selling_Guard::DISCOUNTS ) ), $response->get_data()['refused'] ?? array() );
		$this->assertSame( array( '20.00', '20.00' ), $this->money( $this->only_item( $response ) ) );
	}

	public function test_g1_new_excl_subtotal_cut_with_discount_permission_is_kept(): void {
		// Arrange: the cashier may discount but not change prices, so the judge runs.
		$product = $this->product();
		$this->deny( Selling_Guard::PRICES );

		// Act.
		$response = $this->create( $this->g1_line( $product, '10', 2, '14.00' ) );

		// Assert.
		$this->assertSame( 201, $response->get_status(), 'Response: ' . wp_json_encode( $response->get_data() ) );
		$this->assertArrayNotHasKey( 'refused', $response->get_data() );
		$this->assertSame( array( '14.00', '14.00' ), $this->money( $this->only_item( $response ) ) );
	}

	public function test_g1_new_excl_subtotal_raised_without_price_permission_is_refused_and_stored_at_the_reference(): void {
		// Arrange.
		$product = $this->product();
		$this->deny( Selling_Guard::PRICES );

		// Act: the money is raised from 20 to 26.
		$response = $this->create( $this->g1_line( $product, '10', 2, '26.00' ) );

		// Assert.
		$this->assertSame( 201, $response->get_status(), 'Response: ' . wp_json_encode( $response->get_data() ) );
		$this->assertSame( array( $this->refusal( Selling_Guard::PRICES ) ), $response->get_data()['refused'] ?? array() );
		$this->assertSame( array( '20.00', '20.00' ), $this->money( $this->only_item( $response ) ) );
	}

	public function test_g1_new_excl_honest_push_is_not_refused(): void {
		// Arrange.
		$product = $this->product();
		$this->deny( Selling_Guard::DISCOUNTS );
		$this->deny( Selling_Guard::PRICES );

		// Act.
		$response = $this->create( $this->g1_line( $product, '10', 2, '20.00' ) );

		// Assert.
		$this->assertSame( 201, $response->get_status(), 'Response: ' . wp_json_encode( $response->get_data() ) );
		$this->assertArrayNotHasKey( 'refused', $response->get_data() );
		$this->assertSame( array( '20.00', '20.00' ), $this->money( $this->only_item( $response ) ) );
	}

	public function test_g1_new_incl_subtotal_cut_without_discount_permission_is_refused_and_stored_at_the_reference(): void {
		// Arrange: prices include 10% tax; the product is 10.
		$this->ten_percent_tax( true );
		$product = $this->product();
		$this->deny( Selling_Guard::DISCOUNTS );

		// Act: the ex-tax money for a gross 19.50 instead of 20 (45 minor units below, more than the one-unit tolerance).
		$response = $this->create( $this->g1_line( $product, '10', 2, '17.727273' ) );

		// Assert: the line's gross is the reference 10 × 2.
		$this->assertSame( 201, $response->get_status(), 'Response: ' . wp_json_encode( $response->get_data() ) );
		$this->assertSame( array( $this->refusal( Selling_Guard::DISCOUNTS ) ), $response->get_data()['refused'] ?? array() );
		$item = $this->only_item( $response );
		$this->assertSame( array( '18.18', '18.18' ), $this->money( $item ) );
		$this->assertSame( array( '20.00', '20.00' ), $this->gross( $item ) );
	}

	public function test_g1_new_incl_honest_push_at_qty_3_is_not_refused(): void {
		// Arrange: 10 × 3 at 10% inclusive: the app sends 30 - 30/11 at six decimals.
		$this->ten_percent_tax( true );
		$product = $this->product();
		$this->deny( Selling_Guard::DISCOUNTS );
		$this->deny( Selling_Guard::PRICES );

		// Act.
		$response = $this->create( $this->g1_line( $product, '10', 3, '27.272727' ) );

		// Assert.
		$this->assertSame( 201, $response->get_status(), 'Response: ' . wp_json_encode( $response->get_data() ) );
		$this->assertArrayNotHasKey( 'refused', $response->get_data() );
		$this->assertSame( array( '30.00', '30.00' ), $this->gross( $this->only_item( $response ) ) );
	}

	public function test_g1_rebound_excl_subtotal_cut_without_discount_permission_is_refused(): void {
		// Arrange: a stored line of product A at 10 × 2; product B's catalogue price is 25.
		list( $order_id, $item_id ) = $this->open_sale( $this->product(), 2 );
		$product_b                  = $this->product( '25' );
		$this->deny( Selling_Guard::DISCOUNTS );

		// Act: the stored line rebound to B at its reference 25, the money cut from 50 to 30.
		$response = $this->push_line( $order_id, 'line_items', array( 'id' => $item_id ) + $this->g1_line( $product_b, '25', 2, '30.00' ) );

		// Assert: one line, B at 25 × 2.
		$this->assertSame( 200, $response->get_status(), 'Response: ' . wp_json_encode( $response->get_data() ) );
		$this->assertSame( array( $this->refusal( Selling_Guard::DISCOUNTS ) ), $response->get_data()['refused'] ?? array() );
		$items = wc_get_order( $order_id )->get_items();
		$this->assertCount( 1, $items );
		$item = reset( $items );
		$this->assertSame( $product_b->get_id(), $item->get_product_id() );
		$this->assertSame( array( '50.00', '50.00' ), $this->money( $item ) );
	}

	public function test_g1_variation_excl_subtotal_cut_without_discount_permission_is_refused(): void {
		// Arrange: the variation is 10.
		$variation = $this->variation();
		$this->deny( Selling_Guard::DISCOUNTS );
		$extra = array(
			'product_id'   => $variation->get_parent_id(),
			'variation_id' => $variation->get_id(),
		);

		// Act: 10 × 3, the money cut from 30 to 21.
		$response = $this->create( $this->g1_line( $variation, '10', 3, '21.00', null, $extra ) );

		// Assert.
		$this->assertSame( 201, $response->get_status(), 'Response: ' . wp_json_encode( $response->get_data() ) );
		$this->assertSame( array( $this->refusal( Selling_Guard::DISCOUNTS ) ), $response->get_data()['refused'] ?? array() );
		$item = $this->only_item( $response );
		$this->assertSame( $variation->get_id(), $item->get_variation_id() );
		$this->assertSame( array( '30.00', '30.00' ), $this->money( $item ) );
	}

	public function test_g1_new_excl_total_cut_with_honest_subtotal_without_discount_permission_is_refused(): void {
		// Arrange: no coupon on the sale.
		$product = $this->product();
		$this->deny( Selling_Guard::DISCOUNTS );

		// Act: subtotal 20, total cut to 15.
		$response = $this->create( $this->g1_line( $product, '10', 2, '20.00', '15.00' ) );

		// Assert.
		$this->assertSame( 201, $response->get_status(), 'Response: ' . wp_json_encode( $response->get_data() ) );
		$this->assertSame( array( $this->refusal( Selling_Guard::DISCOUNTS ) ), $response->get_data()['refused'] ?? array() );
		$this->assertSame( array( '20.00', '20.00' ), $this->money( $this->only_item( $response ) ) );
	}

	public function test_g1_new_excl_subtotal_cut_on_a_paid_sale_is_kept_and_reported(): void {
		// Arrange: a stored sale; a new line of another product is added to it.
		list( $order_id ) = $this->open_sale( $this->product( '12' ), 1 );
		$product          = $this->product();
		$this->deny( Selling_Guard::DISCOUNTS );
		$forward = array( 'line_items' => array( $this->g1_line( $product, '10', 2, '14.00' ) ) );

		// Act: the judge on a sale that carries a payment.
		$judged = Selling_Guard::judge_prices( wc_get_order( $order_id ), $forward, true, Selling_Guard::judge_taxes( wc_get_order( $order_id ), $forward, true )['state'] );

		// Assert.
		$this->assertSame( $forward, $judged['forward'] );
		$this->assertSame( array( array_merge( $this->refusal( Selling_Guard::DISCOUNTS ), array( 'kept' => true ) ) ), $judged['refused'] );
	}

	public function test_g1_new_incl_tax_class_moved_with_tax_permission_is_not_a_discount(): void {
		// Arrange: prices include tax; standard 10%, higher-rate 20%; the cashier may change tax but not discount.
		$this->ten_percent_tax( true );
		$this->higher_rate_class();
		$product = $this->product();
		$this->deny( Selling_Guard::DISCOUNTS );

		// Act: 10 × 2 moved to the 20% class, so the ex-tax money is 20/1.2, below the standard-class 18.18.
		$response = $this->create( $this->g1_line( $product, '10', 2, '16.666667', null, array( 'tax_class' => 'higher-rate' ) ) );

		// Assert.
		$this->assertSame( 201, $response->get_status(), 'Response: ' . wp_json_encode( $response->get_data() ) );
		$this->assertArrayNotHasKey( 'refused', $response->get_data() );
		$item = $this->only_item( $response );
		$this->assertSame( 'higher-rate', $item->get_tax_class() );
		$this->assertSame( array( '20.00', '20.00' ), $this->gross( $item ) );
	}

	public function test_g1_new_excl_subtotal_cut_without_pos_data_is_refused(): void {
		// Arrange.
		$product = $this->product();
		$this->deny( Selling_Guard::DISCOUNTS );
		$line = $this->g1_line( $product, '10', 2, '14.00' );
		unset( $line['meta_data'] );

		// Act: no pos_data at all, the money cut from 20 to 14.
		$response = $this->create( $line );

		// Assert.
		$this->assertSame( 201, $response->get_status(), 'Response: ' . wp_json_encode( $response->get_data() ) );
		$this->assertSame( array( $this->refusal( Selling_Guard::DISCOUNTS ) ), $response->get_data()['refused'] ?? array() );
		$this->assertSame( array( '20.00', '20.00' ), $this->money( $this->only_item( $response ) ) );
	}

	public function test_g1_new_excl_permitted_price_raise_with_money_cut_is_a_discount(): void {
		// Arrange: the cashier may change prices but not discount.
		$product = $this->product();
		$this->deny( Selling_Guard::DISCOUNTS );

		// Act: pos_data raised to 12 (permitted), the money 18 for 12 × 2 = 24.
		$response = $this->create( $this->g1_line( $product, '12', 2, '18.00' ) );

		// Assert: refused and put back at the reference.
		$this->assertSame( 201, $response->get_status(), 'Response: ' . wp_json_encode( $response->get_data() ) );
		$this->assertSame( array( $this->refusal( Selling_Guard::DISCOUNTS ) ), $response->get_data()['refused'] ?? array() );
		$this->assertSame( array( '20.00', '20.00' ), $this->money( $this->only_item( $response ) ) );
	}

	public function test_g1_new_excl_total_below_subtotal_with_a_store_coupon_is_not_refused(): void {
		// Arrange: a 10% store coupon; the cashier may apply coupons but not discount.
		\Automattic\WooCommerce\RestApi\UnitTests\Helpers\CouponHelper::create_coupon(
			'g1tenpct',
			'publish',
			array(
				'discount_type' => 'percent',
				'coupon_amount' => '10',
			)
		);
		$product = $this->product();
		$this->deny( Selling_Guard::DISCOUNTS );

		// Act: the app sends the line's share of the coupon in its total.
		$response = $this->push_envelope(
			'create',
			array(
				'line_items'   => array( $this->g1_line( $product, '10', 2, '20.00', '18.00' ) ),
				'coupon_lines' => array( array( 'code' => 'g1tenpct' ) ),
				'meta_data'    => $this->uuid_meta(),
			)
		);

		// Assert.
		$this->assertSame( 201, $response->get_status(), 'Response: ' . wp_json_encode( $response->get_data() ) );
		$this->assertArrayNotHasKey( 'refused', $response->get_data() );
		$this->assertSame( array( '20.00', '18.00' ), $this->money( $this->only_item( $response ) ) );
	}

	// ---- G1e: a new line is modelled at the order's tax location (#2986). ----

	/**
	 * Taxes on, the base country taxed at 10%; with $rate, a second country taxed at $rate where the till store
	 * taxes its sales (as Pro's store tax address does, on the same filter after the free plugin's).
	 */
	private function g1e_location( ?string $rate, bool $inclusive = true ): void {
		update_option( 'woocommerce_calc_taxes', 'yes' );
		update_option( 'woocommerce_prices_include_tax', $inclusive ? 'yes' : 'no' );
		$base  = WC()->countries->get_base_country();
		$store = 'DE' === $base ? 'FR' : 'DE';
		foreach ( null === $rate ? array( $base => '10.0000' ) : array(
			$base => '10.0000',
			$store => $rate,
		) as $country => $percent ) {
			\WC_Tax::_insert_tax_rate(
				array(
					'tax_rate_country'  => $country,
					'tax_rate'          => $percent,
					'tax_rate_name'     => 'VAT ' . $country,
					'tax_rate_priority' => 1,
					'tax_rate_compound' => 0,
					'tax_rate_shipping' => 1,
					'tax_rate_order'    => 1,
					'tax_rate_class'    => '',
				)
			);
		}
		if ( null !== $rate ) {
			add_filter(
				'woocommerce_order_get_tax_location',
				static function ( $args, $order ) use ( $store ) {
					return wcpos_is_pos_order( $order ) ? array(
						'country'  => $store,
						'state'    => '',
						'postcode' => '',
						'city'     => '',
					) : $args;
				},
				20,
				2
			);
		}
	}

	/** @return array<string, array{0: ?string, 1: string}> Store location rate and the app's honest ex-tax money for 12 gross. */
	public function g1e_locations(): array {
		return array(
			'store at 20%' => array( '20.0000', '10.000000' ),
			'store at 0%'  => array( '0.0000', '12.000000' ),
			'base at 10%'  => array( null, '10.909091' ),
		);
	}

	/** @dataProvider g1e_locations */
	public function test_g1e_new_incl_honest_push_at_the_store_location_is_not_refused( ?string $rate, string $honest ): void {
		// Arrange: a product at 12 gross; the cashier may neither discount nor change prices.
		$this->g1e_location( $rate );
		$product = $this->product( '12' );
		$this->deny( Selling_Guard::DISCOUNTS );
		$this->deny( Selling_Guard::PRICES );

		// Act: the app takes the tax off 12 at the store location's rate.
		$response = $this->create( $this->g1_line( $product, '12', 1, $honest ) );

		// Assert.
		$this->assertSame( 201, $response->get_status(), 'Response: ' . wp_json_encode( $response->get_data() ) );
		$this->assertArrayNotHasKey( 'refused', $response->get_data() );
		$this->assertSame( array( '12.00', '12.00' ), $this->gross( $this->only_item( $response ) ) );
	}

	/** @dataProvider g1e_locations */
	public function test_g1e_new_incl_cut_at_the_store_location_is_refused_and_stored_at_the_reference_gross( ?string $rate ): void {
		// Arrange.
		$this->g1e_location( $rate );
		$product = $this->product( '12' );
		$this->deny( Selling_Guard::DISCOUNTS );

		// Act: the ex-tax money cut to 6.
		$response = $this->create( $this->g1_line( $product, '12', 1, '6.000000' ) );

		// Assert: refused, and after calculate_totals the line's gross is the reference 12.
		$this->assertSame( 201, $response->get_status(), 'Response: ' . wp_json_encode( $response->get_data() ) );
		$this->assertSame( array( $this->refusal( Selling_Guard::DISCOUNTS ) ), $response->get_data()['refused'] ?? array() );
		$this->assertSame( array( '12.00', '12.00' ), $this->gross( $this->only_item( $response ) ) );
	}

	public function test_g1e_control_new_excl_at_the_store_location_is_judged_ex_tax(): void {
		// Arrange: a tax-exclusive store; the store location is taxed at 20%.
		$this->g1e_location( '20.0000', false );
		$product = $this->product( '12' );
		$this->deny( Selling_Guard::DISCOUNTS );
		$this->deny( Selling_Guard::PRICES );

		// Act.
		$honest = $this->create( $this->g1_line( $product, '12', 1, '12.00' ) );

		// Assert: the money is the price; the tax is added at the store location.
		$this->assertSame( 201, $honest->get_status(), 'Response: ' . wp_json_encode( $honest->get_data() ) );
		$this->assertArrayNotHasKey( 'refused', $honest->get_data() );
		$item = $this->only_item( $honest );
		$this->assertSame( array( '12.00', '12.00' ), $this->money( $item ) );
		$this->assertSame( '2.40', wc_format_decimal( $item->get_total_tax(), 2 ) );
	}

	// ---- C1: a supplied pos_data that drops the stored tax status override (#2986 Codex C1). ----

	/** The stored line pushed back unchanged except for its pos_data, which carries $pos as given. */
	private function c1_line( int $item_id, \WC_Product $product, array $pos ): array {
		return array(
			'id'         => $item_id,
			'product_id' => $product->get_id(),
			'quantity'   => 1,
			'subtotal'   => '10.00',
			'total'      => '10.00',
			'meta_data'  => array(
				array(
					'key'   => '_woocommerce_pos_data',
					'value' => wp_json_encode( $pos ),
				),
			),
		);
	}

	private function only_line( int $order_id ): \WC_Order_Item_Product {
		$items = wc_get_order( $order_id )->get_items();
		$this->assertCount( 1, $items );

		return reset( $items );
	}

	public function test_c1_stored_tax_status_dropped_from_pos_data_without_tax_permission_is_refused(): void {
		// Arrange: a taxable product at 10 (10% exclusive), sold untaxed through the stored pos_data override.
		$this->ten_percent_tax();
		$product                    = $this->product();
		list( $order_id, $item_id ) = $this->open_sale( $product, 1, 'none' );
		$this->deny( Selling_Guard::TAXES );

		// Act: the pos_data is replaced by one without tax_status; price and money unchanged.
		$response = $this->push_line(
			$order_id,
			'line_items',
			$this->c1_line(
				$item_id,
				$product,
				array(
					'price' => '10',
					'regular_price' => '10',
				)
			)
		);

		// Assert: refused, and the line stays untaxed with its override.
		$this->assertSame( 200, $response->get_status(), 'Response: ' . wp_json_encode( $response->get_data() ) );
		$this->assertSame( array( $this->refusal( Selling_Guard::TAXES ) ), $response->get_data()['refused'] ?? array() );
		$item = $this->only_line( $order_id );
		$this->assertSame( '0.00', wc_format_decimal( $item->get_total_tax(), 2 ) );
		$this->assertSame( 'none', Meta_Normalizer::decode_to_array( $item->get_meta( '_woocommerce_pos_data' ) )['tax_status'] ?? null );
	}

	public function test_c1_control_stored_tax_status_dropped_from_pos_data_with_tax_permission_stands(): void {
		// Arrange.
		$this->ten_percent_tax();
		$product                    = $this->product();
		list( $order_id, $item_id ) = $this->open_sale( $product, 1, 'none' );

		// Act.
		$response = $this->push_line(
			$order_id,
			'line_items',
			$this->c1_line(
				$item_id,
				$product,
				array(
					'price' => '10',
					'regular_price' => '10',
				)
			)
		);

		// Assert: the line falls back to the catalogue's taxable status.
		$this->assertSame( 200, $response->get_status(), 'Response: ' . wp_json_encode( $response->get_data() ) );
		$this->assertArrayNotHasKey( 'refused', $response->get_data() );
		$this->assertSame( '1.00', wc_format_decimal( $this->only_line( $order_id )->get_total_tax(), 2 ) );
	}

	public function test_c1_control_status_matching_the_catalogue_dropped_from_pos_data_without_tax_permission_is_not_refused(): void {
		// Arrange: the stored status is the catalogue's own.
		$this->ten_percent_tax();
		$product                    = $this->product();
		list( $order_id, $item_id ) = $this->open_sale( $product, 1 );
		$this->deny( Selling_Guard::TAXES );

		// Act.
		$response = $this->push_line(
			$order_id,
			'line_items',
			$this->c1_line(
				$item_id,
				$product,
				array(
					'price' => '10',
					'regular_price' => '10',
				)
			)
		);

		// Assert: nothing moves.
		$this->assertSame( 200, $response->get_status(), 'Response: ' . wp_json_encode( $response->get_data() ) );
		$this->assertArrayNotHasKey( 'refused', $response->get_data() );
		$this->assertSame( '1.00', wc_format_decimal( $this->only_line( $order_id )->get_total_tax(), 2 ) );
	}

	public function test_c1_sibling_stored_price_dropped_from_pos_data_without_price_permission_is_refused(): void {
		// Arrange: a stored line at 10; the cashier may not change prices.
		$product                    = $this->product();
		list( $order_id, $item_id ) = $this->open_sale( $product, 1 );
		$this->deny( Selling_Guard::PRICES );

		// Act: the pos_data is replaced by one without price and regular price (the coupon sale state reads them).
		$response = $this->push_line( $order_id, 'line_items', $this->c1_line( $item_id, $product, array( 'tax_status' => 'taxable' ) ) );

		// Assert: refused, and the stored price and regular price are put back.
		$this->assertSame( 200, $response->get_status(), 'Response: ' . wp_json_encode( $response->get_data() ) );
		$this->assertSame( array( $this->refusal( Selling_Guard::PRICES ) ), $response->get_data()['refused'] ?? array() );
		$pos = Meta_Normalizer::decode_to_array( $this->only_line( $order_id )->get_meta( '_woocommerce_pos_data' ) );
		$this->assertSame( array( '10', '10' ), array( $pos['price'] ?? null, $pos['regular_price'] ?? null ) );
	}

	public function test_c1_control_sibling_stored_price_dropped_from_pos_data_with_price_permission_stands(): void {
		// Arrange: the cashier may change prices but not discount, so the judge runs.
		$product                    = $this->product();
		list( $order_id, $item_id ) = $this->open_sale( $product, 1 );
		$this->deny( Selling_Guard::DISCOUNTS );

		// Act.
		$response = $this->push_line( $order_id, 'line_items', $this->c1_line( $item_id, $product, array( 'tax_status' => 'taxable' ) ) );

		// Assert.
		$this->assertSame( 200, $response->get_status(), 'Response: ' . wp_json_encode( $response->get_data() ) );
		$this->assertArrayNotHasKey( 'refused', $response->get_data() );
		$this->assertArrayNotHasKey( 'price', Meta_Normalizer::decode_to_array( $this->only_line( $order_id )->get_meta( '_woocommerce_pos_data' ) ) );
	}

	public function test_c1_stored_tax_status_dropped_on_a_paid_sale_is_kept_and_reported(): void {
		// Arrange.
		$this->ten_percent_tax();
		$product                    = $this->product();
		list( $order_id, $item_id ) = $this->open_sale( $product, 1, 'none' );
		$this->deny( Selling_Guard::TAXES );
		$forward = array(
			'line_items' => array(
				$this->c1_line(
					$item_id,
					$product,
					array(
						'price' => '10',
						'regular_price' => '10',
					)
				),
			),
		);

		// Act.
		$judged = Selling_Guard::judge_taxes( wc_get_order( $order_id ), $forward, true );

		// Assert.
		$this->assertSame( $forward, $judged['forward'] );
		$this->assertSame( array( array_merge( $this->refusal( Selling_Guard::TAXES ), array( 'kept' => true ) ) ), $judged['refused'] );
	}

	// ---- C2: a restored new line's money is taken at its effective tax class and status (#2986 Codex C2). ----

	/** Standard 10%; `reduced-rate` taxed at 5%; `zero-rate` taxed at 0%. */
	private function c2_classes( bool $inclusive ): void {
		$this->ten_percent_tax( $inclusive );
		foreach ( array(
			'reduced-rate' => array( 'Reduced rate', '5.0000' ),
			'zero-rate' => array( 'Zero rate', '0.0000' ),
		) as $slug => $class ) {
			if ( ! in_array( $slug, \WC_Tax::get_tax_class_slugs(), true ) ) {
				\WC_Tax::create_tax_class( $class[0] );
			}
			\WC_Tax::_insert_tax_rate(
				array(
					'tax_rate_country'  => '',
					'tax_rate'          => $class[1],
					'tax_rate_name'     => 'VAT ' . $slug,
					'tax_rate_priority' => 1,
					'tax_rate_compound' => 0,
					'tax_rate_shipping' => 1,
					'tax_rate_order'    => 1,
					'tax_rate_class'    => $slug,
				)
			);
		}
	}

	/** A new line of $product in tax class $class with pos_data price $price (regular 10) and status $status, its money as given. */
	private function c2_line( \WC_Product $product, string $class, string $status, string $price, string $money ): array {
		return array(
			'product_id' => $product->get_id(),
			'quantity'   => 1,
			'tax_class'  => $class,
			'subtotal'   => $money,
			'total'      => $money,
			'meta_data'  => array(
				array(
					'key'   => '_woocommerce_pos_data',
					'value' => wp_json_encode(
						array(
							'price'         => $price,
							'regular_price' => '10',
							'tax_status'    => $status,
						)
					),
				),
			),
		);
	}

	/** @return array<string, array{0: bool, 1: string, 2: string}> Prices include tax, the pushed class and pos_data status. */
	public function c2_effective_taxes(): array {
		return array(
			'incl, zero class'            => array( true, 'zero-rate', 'taxable' ),
			'incl, reduced 5% class'      => array( true, 'reduced-rate', 'taxable' ),
			'incl, standard, status none' => array( true, '', 'none' ),
			'excl, zero class (control)'  => array( false, 'zero-rate', 'taxable' ),
		);
	}

	/** @dataProvider c2_effective_taxes */
	public function test_c2_refused_cut_with_a_permitted_tax_change_is_stored_at_the_reference_gross( bool $inclusive, string $class, string $status ): void {
		// Arrange: a product at 10; the cashier may change tax but not discount.
		$this->c2_classes( $inclusive );
		$product = $this->product();
		$this->deny( Selling_Guard::DISCOUNTS );

		// Act: the pos_data price is cut to 8.
		$response = $this->create( $this->c2_line( $product, $class, $status, '8', '8.00' ) );

		// Assert: refused; the permitted class and status stand and the line's gross is the reference 10.
		$this->assertSame( 201, $response->get_status(), 'Response: ' . wp_json_encode( $response->get_data() ) );
		$this->assertSame( array( $this->refusal( Selling_Guard::DISCOUNTS ) ), $response->get_data()['refused'] ?? array() );
		$item = $this->only_item( $response );
		$this->assertSame( $class, $item->get_tax_class() );
		$this->assertSame( array( '10.00', '10.00' ), $this->gross( $item ) );
	}

	public function test_c2_refused_cut_with_a_refused_tax_change_is_stored_at_the_reference_class_and_gross(): void {
		// Arrange: the cashier may neither discount nor change tax.
		$this->c2_classes( true );
		$product = $this->product();
		$this->deny( Selling_Guard::DISCOUNTS );
		$this->deny( Selling_Guard::TAXES );

		// Act.
		$response = $this->create( $this->c2_line( $product, 'zero-rate', 'taxable', '8', '8.00' ) );

		// Assert: the tax change refused (judged first, its put-back takes the line to its reference price, so no discount is left to refuse); the reference class and gross.
		$this->assertSame( 201, $response->get_status(), 'Response: ' . wp_json_encode( $response->get_data() ) );
		$this->assertSame( array( $this->refusal( Selling_Guard::TAXES ) ), $response->get_data()['refused'] ?? array() );
		$item = $this->only_item( $response );
		$this->assertSame( '', $item->get_tax_class() );
		$this->assertSame( array( '10.00', '10.00' ), $this->gross( $item ) );
	}

	public function test_c2_refused_cut_at_the_store_location_with_tax_permission_is_stored_at_the_reference_gross(): void {
		// Arrange: base 10%, the till store's location 20%; reference class.
		$this->g1e_location( '20.0000' );
		$product = $this->product( '12' );
		$this->deny( Selling_Guard::DISCOUNTS );

		// Act.
		$response = $this->create(
			$this->g1_line(
				$product,
				'12',
				1,
				'10.000000',
				null,
				array(
					'meta_data' => array(
						array(
							'key' => '_woocommerce_pos_data',
							'value' => wp_json_encode(
								array(
									'price' => '9',
									'regular_price' => '12',
									'tax_status' => 'taxable',
								)
							),
						),
					),
				)
			)
		);

		// Assert.
		$this->assertSame( 201, $response->get_status(), 'Response: ' . wp_json_encode( $response->get_data() ) );
		$this->assertSame( array( $this->refusal( Selling_Guard::DISCOUNTS ) ), $response->get_data()['refused'] ?? array() );
		$this->assertSame( array( '12.00', '12.00' ), $this->gross( $this->only_item( $response ) ) );
	}

	public function test_c2_sibling_money_cut_with_a_permitted_tax_class_change_is_refused(): void {
		// Arrange: prices include tax; the cashier may change tax but not discount.
		$this->c2_classes( true );
		$product = $this->product();
		$this->deny( Selling_Guard::DISCOUNTS );

		// Act: pos_data at the reference price in the 5% class (honest money 9.523810), the money cut to 6.
		$response = $this->create( $this->c2_line( $product, 'reduced-rate', 'taxable', '10', '6.000000' ) );

		// Assert: refused and stored at the reference gross in the permitted class.
		$this->assertSame( 201, $response->get_status(), 'Response: ' . wp_json_encode( $response->get_data() ) );
		$this->assertSame( array( $this->refusal( Selling_Guard::DISCOUNTS ) ), $response->get_data()['refused'] ?? array() );
		$item = $this->only_item( $response );
		$this->assertSame( 'reduced-rate', $item->get_tax_class() );
		$this->assertSame( array( '10.00', '10.00' ), $this->gross( $item ) );
	}

	public function test_c2_control_sibling_honest_money_with_a_permitted_tax_class_change_is_not_refused(): void {
		// Arrange.
		$this->c2_classes( true );
		$product = $this->product();
		$this->deny( Selling_Guard::DISCOUNTS );
		$this->deny( Selling_Guard::PRICES );

		// Act: 10 gross less 5%.
		$response = $this->create( $this->c2_line( $product, 'reduced-rate', 'taxable', '10', '9.523810' ) );

		// Assert.
		$this->assertSame( 201, $response->get_status(), 'Response: ' . wp_json_encode( $response->get_data() ) );
		$this->assertArrayNotHasKey( 'refused', $response->get_data() );
		$this->assertSame( array( '10.00', '10.00' ), $this->gross( $this->only_item( $response ) ) );
	}

	// ---- C3: the cash rounding fee is judged against the sale as a whole (#2986 Codex C3). ----

	/** A new fee as the app's tender flow pushes it for cash rounding (monorepo use-tender-flow.ts), at $total. */
	private function c3_rounding_fee( string $total ): array {
		return array(
			'name'       => 'Rounding',
			'tax_class'  => '',
			'tax_status' => 'none',
			'total'      => $total,
			'meta_data'  => array(
				array(
					'key'   => '_woocommerce_pos_data',
					'value' => array(
						'amount'             => $total,
						'percent'            => false,
						'prices_include_tax' => false,
						'rounding'           => array(
							'increment'   => '0.05',
							'payment_ref' => null,
						),
					),
				),
			),
		);
	}

	/** An open sale of 10 where cash rounds to 0.05, with $stored rounding fees of -0.02 already on it; returns order id and fee ids. */
	private function c3_sale( int $stored ): array {
		update_option( 'woocommerce_pos_settings_payment_gateways', array( 'gateways' => array( 'pos_cash' => array( 'rounding_increment' => '0.05' ) ) ) );
		list( $order_id ) = $this->open_sale( $this->product(), 1 );
		$order            = wc_get_order( $order_id );
		$fees             = array();
		for ( $n = 0; $n < $stored; $n++ ) {
			$fee = new \WC_Order_Item_Fee();
			$fee->set_name( 'Rounding' );
			$fee->set_total( '-0.02' );
			$fee->set_tax_status( 'none' );
			$fee->add_meta_data( '_woocommerce_pos_data', $this->c3_rounding_fee( '-0.02' )['meta_data'][0]['value'] );
			$order->add_item( $fee );
			$fees[] = $fee;
		}
		$order->save();

		return array( $order_id, array_map( static fn( $fee ) => $fee->get_id(), $fees ) );
	}

	private function push_fees( int $order_id, array $fees ) {
		return $this->push_envelope(
			'update',
			array(
				'fee_lines' => $fees,
				'meta_data' => $this->uuid_meta(),
			),
			$this->order_revision( $order_id )
		);
	}

	public function test_c3_several_new_rounding_fees_without_custom_line_permission_keep_only_one(): void {
		// Arrange.
		list( $order_id ) = $this->c3_sale( 0 );
		$this->deny( Selling_Guard::CUSTOM_LINES );

		// Act: five fees of -0.04, each under the increment, -0.20 together.
		$response = $this->push_fees( $order_id, array_fill( 0, 5, $this->c3_rounding_fee( '-0.04' ) ) );

		// Assert: refused, and only the first stands.
		$this->assertSame( 200, $response->get_status(), 'Response: ' . wp_json_encode( $response->get_data() ) );
		$this->assertSame( array( $this->refusal( Selling_Guard::CUSTOM_LINES ) ), $response->get_data()['refused'] ?? array() );
		$this->assertCount( 1, wc_get_order( $order_id )->get_fees() );
		$this->assertSame( '9.96', wc_format_decimal( wc_get_order( $order_id )->get_total(), 2 ) );
	}

	public function test_c3_new_rounding_fee_beside_a_stored_one_without_custom_line_permission_is_refused(): void {
		// Arrange: the sale already carries a rounding fee.
		list( $order_id, $fee_ids ) = $this->c3_sale( 1 );
		$this->deny( Selling_Guard::CUSTOM_LINES );
		$stored                     = array_merge( $this->c3_rounding_fee( '-0.02' ), array( 'id' => $fee_ids[0] ) );

		// Act.
		$response = $this->push_fees( $order_id, array( $stored, $this->c3_rounding_fee( '-0.04' ) ) );

		// Assert.
		$this->assertSame( 200, $response->get_status(), 'Response: ' . wp_json_encode( $response->get_data() ) );
		$this->assertSame( array( $this->refusal( Selling_Guard::CUSTOM_LINES ) ), $response->get_data()['refused'] ?? array() );
		$this->assertSame( $fee_ids, array_keys( wc_get_order( $order_id )->get_fees() ) );
	}

	public function test_c3_control_new_rounding_fee_replacing_a_removed_one_without_custom_line_permission_stands(): void {
		// Arrange.
		list( $order_id, $fee_ids ) = $this->c3_sale( 1 );
		$this->deny( Selling_Guard::CUSTOM_LINES );

		// Act: the stored fee is removed and a new one written (a re-tender after a voided leg).
		$response = $this->push_fees(
			$order_id,
			array(
				array(
					'id'   => $fee_ids[0],
					'name' => null,
				),
				$this->c3_rounding_fee( '-0.04' ),
			)
		);

		// Assert.
		$this->assertSame( 200, $response->get_status(), 'Response: ' . wp_json_encode( $response->get_data() ) );
		$this->assertArrayNotHasKey( 'refused', $response->get_data() );
		$fees = wc_get_order( $order_id )->get_fees();
		$this->assertCount( 1, $fees );
		$this->assertSame( '-0.04', wc_format_decimal( reset( $fees )->get_total(), 2 ) );
	}

	public function test_c3_control_several_new_rounding_fees_with_custom_line_permission_stand(): void {
		// Arrange.
		list( $order_id ) = $this->c3_sale( 0 );

		// Act.
		$response = $this->push_fees( $order_id, array_fill( 0, 5, $this->c3_rounding_fee( '-0.04' ) ) );

		// Assert.
		$this->assertSame( 200, $response->get_status(), 'Response: ' . wp_json_encode( $response->get_data() ) );
		$this->assertArrayNotHasKey( 'refused', $response->get_data() );
		$this->assertCount( 5, wc_get_order( $order_id )->get_fees() );
	}

	public function test_c3_several_new_rounding_fees_on_a_paid_sale_are_kept_and_reported(): void {
		// Arrange.
		list( $order_id ) = $this->c3_sale( 0 );
		$this->deny( Selling_Guard::CUSTOM_LINES );
		$forward          = array( 'fee_lines' => array_fill( 0, 2, $this->c3_rounding_fee( '-0.04' ) ) );

		// Act.
		$judged = Selling_Guard::judge_custom_lines( wc_get_order( $order_id ), $forward, true, Selling_Guard::judge_taxes( wc_get_order( $order_id ), $forward, true )['state'] );

		// Assert.
		$this->assertSame( $forward, $judged['forward'] );
		$this->assertSame( array( array_merge( $this->refusal( Selling_Guard::CUSTOM_LINES ), array( 'kept' => true ) ) ), $judged['refused'] );
	}

	// ---- C4: a tax meta value equal to the stored one only once trimmed is forwarded as stored (#2986 Codex C4). ----

	/** An open sale whose order meta carries $meta; returns the order id and the stored rows' ids by key. */
	private function sale_with_order_meta( array $meta ): array {
		list( $order_id ) = $this->open_sale( $this->product(), 1 );
		$order            = wc_get_order( $order_id );
		foreach ( $meta as $key => $value ) {
			$order->update_meta_data( $key, $value );
		}
		$order->save();
		$ids = array();
		foreach ( wc_get_order( $order_id )->get_meta_data() as $row ) {
			$ids[ $row->key ] = (int) $row->id;
		}

		return array( $order_id, $ids );
	}

	private function push_order_meta( int $order_id, array $entries ) {
		return $this->push_envelope(
			'update',
			array( 'meta_data' => array_merge( $this->uuid_meta(), $entries ) ),
			$this->order_revision( $order_id )
		);
	}

	public function test_c4_padded_tax_basis_without_tax_permission_is_stored_as_the_stored_basis(): void {
		// Arrange: the sale is taxed at the billing address.
		list( $order_id ) = $this->sale_with_order_meta( array( '_woocommerce_pos_tax_based_on' => 'billing' ) );
		$this->deny( Selling_Guard::TAXES );

		// Act: the same basis padded (Orders::get_tax_location() compares it exactly, so it would fall back to the shop base).
		$response = $this->push_order_meta(
			$order_id,
			array(
				array(
					'key'   => '_woocommerce_pos_tax_based_on',
					'value' => 'billing ',
				),
			)
		);

		// Assert: not a change, and the stored basis stays as it was.
		$this->assertSame( 200, $response->get_status(), 'Response: ' . wp_json_encode( $response->get_data() ) );
		$this->assertArrayNotHasKey( 'refused', $response->get_data() );
		$this->assertSame( 'billing', wc_get_order( $order_id )->get_meta( '_woocommerce_pos_tax_based_on' ) );
	}

	public function test_c4_sibling_vat_exemption_spelt_differently_without_tax_permission_is_stored_as_the_stored_value(): void {
		// Arrange: the sale is VAT exempt (WooCommerce reads `yes` only).
		list( $order_id ) = $this->sale_with_order_meta( array( 'is_vat_exempt' => 'yes' ) );
		$this->deny( Selling_Guard::TAXES );

		// Act: `true` is the same to wc_string_to_bool(), not to WooCommerce.
		$response = $this->push_order_meta(
			$order_id,
			array(
				array(
					'key'   => 'is_vat_exempt',
					'value' => 'true',
				),
			)
		);

		// Assert.
		$this->assertSame( 200, $response->get_status(), 'Response: ' . wp_json_encode( $response->get_data() ) );
		$this->assertArrayNotHasKey( 'refused', $response->get_data() );
		$this->assertSame( 'yes', wc_get_order( $order_id )->get_meta( 'is_vat_exempt' ) );
	}

	public function test_c4_control_padded_tax_basis_with_tax_permission_is_forwarded(): void {
		// Arrange.
		list( $order_id ) = $this->sale_with_order_meta( array( '_woocommerce_pos_tax_based_on' => 'billing' ) );

		// Act.
		$response = $this->push_order_meta(
			$order_id,
			array(
				array(
					'key'   => '_woocommerce_pos_tax_based_on',
					'value' => 'billing ',
				),
			)
		);

		// Assert.
		$this->assertSame( 200, $response->get_status(), 'Response: ' . wp_json_encode( $response->get_data() ) );
		$this->assertArrayNotHasKey( 'refused', $response->get_data() );
		$this->assertSame( 'billing ', wc_get_order( $order_id )->get_meta( '_woocommerce_pos_tax_based_on' ) );
	}

	public function test_c4_padded_tax_basis_on_a_paid_sale_is_forwarded_as_stored_and_not_reported(): void {
		// Arrange.
		list( $order_id ) = $this->sale_with_order_meta( array( '_woocommerce_pos_tax_based_on' => 'billing' ) );
		$this->deny( Selling_Guard::TAXES );
		$forward          = array(
			'meta_data' => array(
				array(
					'key'   => '_woocommerce_pos_tax_based_on',
					'value' => 'billing ',
				),
			),
		);

		// Act.
		$judged = Selling_Guard::judge_taxes( wc_get_order( $order_id ), $forward, true );

		// Assert.
		$this->assertSame( 'billing', $judged['forward']['meta_data'][0]['value'] );
		$this->assertSame( array(), $judged['refused'] );
	}

	// ---- C5: stored tax meta is matched by its row id as well as its key (#2986 Codex C5). ----

	/** @return array<string, array{0: string, 1: string}> The stored tax meta key and value. */
	public function c5_tax_meta(): array {
		return array(
			'tax basis'     => array( '_woocommerce_pos_tax_based_on', 'billing' ),
			'VAT exemption' => array( 'is_vat_exempt', 'yes' ),
		);
	}

	/** @dataProvider c5_tax_meta */
	public function test_c5_stored_tax_meta_row_renamed_by_id_without_tax_permission_is_refused_and_put_back( string $key, string $value ): void {
		// Arrange.
		list( $order_id, $ids ) = $this->sale_with_order_meta( array( $key => $value ) );
		$this->deny( Selling_Guard::TAXES );

		// Act: the stored row's id under another key (wc/v3 updates the row by id, key and all).
		$response = $this->push_order_meta(
			$order_id,
			array(
				array(
					'id'    => $ids[ $key ],
					'key'   => '_c5_other',
					'value' => 'x',
				),
			)
		);

		// Assert: refused; the row keeps its key and value.
		$this->assertSame( 200, $response->get_status(), 'Response: ' . wp_json_encode( $response->get_data() ) );
		$this->assertSame( array( $this->refusal( Selling_Guard::TAXES ) ), $response->get_data()['refused'] ?? array() );
		$order = wc_get_order( $order_id );
		$this->assertSame( $value, $order->get_meta( $key ) );
		$this->assertSame( '', $order->get_meta( '_c5_other' ) );
	}

	/** @dataProvider c5_tax_meta */
	public function test_c5_control_stored_tax_meta_row_renamed_by_id_with_tax_permission_stands( string $key, string $value ): void {
		// Arrange.
		list( $order_id, $ids ) = $this->sale_with_order_meta( array( $key => $value ) );

		// Act.
		$response = $this->push_order_meta(
			$order_id,
			array(
				array(
					'id'    => $ids[ $key ],
					'key'   => '_c5_other',
					'value' => 'x',
				),
			)
		);

		// Assert.
		$this->assertSame( 200, $response->get_status(), 'Response: ' . wp_json_encode( $response->get_data() ) );
		$this->assertArrayNotHasKey( 'refused', $response->get_data() );
		$this->assertSame( 'x', wc_get_order( $order_id )->get_meta( '_c5_other' ) );
	}

	public function test_c5_stored_tax_basis_row_renamed_on_a_paid_sale_is_kept_and_reported(): void {
		// Arrange.
		list( $order_id, $ids ) = $this->sale_with_order_meta( array( '_woocommerce_pos_tax_based_on' => 'billing' ) );
		$this->deny( Selling_Guard::TAXES );
		$forward                = array(
			'meta_data' => array(
				array(
					'id'    => $ids['_woocommerce_pos_tax_based_on'],
					'key'   => '_c5_other',
					'value' => 'x',
				),
			),
		);

		// Act.
		$judged = Selling_Guard::judge_taxes( wc_get_order( $order_id ), $forward, true );

		// Assert.
		$this->assertSame( $forward, $judged['forward'] );
		$this->assertSame( array( array_merge( $this->refusal( Selling_Guard::TAXES ), array( 'kept' => true ) ) ), $judged['refused'] );
	}

	// ---- D1: a stored pos_data row renamed by its id is the row's removal (#2986 Codex D1). ----

	/** The item's stored pos_data row: its id and raw value. */
	private function pos_row( \WC_Order_Item $item ): array {
		foreach ( $item->get_meta_data() as $row ) {
			if ( '_woocommerce_pos_data' === $row->key ) {
				return array( (int) $row->id, $row->value );
			}
		}
		$this->fail( 'precondition: the stored line carries pos_data' );
	}

	/** $line whose only meta entry is the stored pos_data row's id under another key, its value unchanged. */
	private function renamed( \WC_Order_Item $item, array $line ): array {
		list( $id, $value ) = $this->pos_row( $item );
		$line['meta_data']  = array(
			array(
				'id'    => $id,
				'key'   => '_d1_renamed',
				'value' => $value,
			),
		);

		return $line;
	}

	/** The stored row is back under its key with $expected among its overrides, and nothing carries the other key. */
	private function assert_pos_row_kept( \WC_Order_Item $item, array $expected ): void {
		$this->assertSame( '', $item->get_meta( '_d1_renamed' ), 'no row under the other key' );
		$this->assertSame( $expected, array_intersect_key( (array) Meta_Normalizer::decode_to_array( $item->get_meta( '_woocommerce_pos_data' ) ), $expected ) );
	}

	/** An open sale of $product whose line is sold at 8 through its pos_data (regular 10); returns the order and item ids. */
	private function d1_sale_at_eight( \WC_Product $product ): array {
		list( $order_id, $item_id ) = $this->open_sale( $product, 1 );
		$order                      = wc_get_order( $order_id );
		$item                       = $order->get_item( $item_id );
		$item->set_subtotal( '8' );
		$item->set_total( '8' );
		$item->update_meta_data(
			'_woocommerce_pos_data',
			wp_json_encode(
				array(
					'price'         => '8',
					'regular_price' => '10',
					'tax_status'    => 'taxable',
				)
			)
		);
		$item->save();
		$order->calculate_totals();
		$order->save();

		return array( $order_id, $item_id );
	}

	/** An open sale (10% exclusive) with one product line and $extra (total 5) untaxed through its pos_data override. */
	private function d1_sale_with_untaxed( \WC_Order_Item $extra ): array {
		$this->ten_percent_tax();
		$extra->set_total( '5' );
		$extra->add_meta_data(
			'_woocommerce_pos_data',
			wp_json_encode(
				array(
					'amount'             => '5',
					'percent'            => false,
					'prices_include_tax' => false,
					'tax_status'         => 'none',
				)
			)
		);
		$order = wc_create_order();
		$order->add_product( $this->product(), 1 );
		$order->add_item( $extra );
		$order->set_created_via( 'woocommerce-pos' );
		$order->calculate_totals();
		$order->set_status( 'pos-open' );
		$order->update_meta_data( '_woocommerce_pos_uuid', self::REC );
		$order->save();
		$this->assertSame( '0.00', $this->line_tax( $order->get_id(), $extra->get_id() ), 'precondition: the pos_data override clears the tax' );

		return array( $order->get_id(), $extra->get_id() );
	}

	private function untaxed_fee(): \WC_Order_Item_Fee {
		$fee = new \WC_Order_Item_Fee();
		$fee->set_name( 'Service' );
		$fee->set_tax_status( 'taxable' );
		$fee->set_tax_class( '' );

		return $fee;
	}

	private function untaxed_shipping(): \WC_Order_Item_Shipping {
		$shipping = new \WC_Order_Item_Shipping();
		$shipping->set_method_id( 'flat_rate' );
		$shipping->set_method_title( 'Flat rate' );

		return $shipping;
	}

	public function test_d1_product_pos_data_row_renamed_without_tax_permission_is_refused_and_put_back(): void {
		// Arrange: a taxable product at 10 (10% exclusive), sold untaxed through the stored pos_data override.
		$this->ten_percent_tax();
		$product                    = $this->product();
		list( $order_id, $item_id ) = $this->open_sale( $product, 1, 'none' );
		$this->deny( Selling_Guard::TAXES );
		$item = $this->only_line( $order_id );
		$this->assertSame( '0.00', wc_format_decimal( $item->get_total_tax(), 2 ), 'precondition: untaxed' );

		// Act: the stored row's id under another key, its value unchanged (wc/v3 renames the row by id).
		$response = $this->push_line( $order_id, 'line_items', $this->renamed( $item, $this->c1_line( $item_id, $product, array() ) ) );

		// Assert: refused; the row keeps its key and override, and the line stays untaxed.
		$this->assertSame( 200, $response->get_status(), 'Response: ' . wp_json_encode( $response->get_data() ) );
		$this->assertSame( array( $this->refusal( Selling_Guard::TAXES ) ), $response->get_data()['refused'] ?? array() );
		$item = $this->only_line( $order_id );
		$this->assertSame( '0.00', wc_format_decimal( $item->get_total_tax(), 2 ), 'taxes as stored' );
		$this->assert_pos_row_kept(
			$item,
			array(
				'price'      => '10',
				'tax_status' => 'none',
			)
		);
	}

	public function test_d1_product_pos_data_row_renamed_without_price_permission_is_refused_and_put_back(): void {
		// Arrange: the line is sold at 8 through its pos_data (the catalogue says 10); the cashier may not change prices.
		$product                    = $this->product();
		list( $order_id, $item_id ) = $this->d1_sale_at_eight( $product );
		$this->deny( Selling_Guard::PRICES );
		$line = array_merge(
			$this->c1_line( $item_id, $product, array() ),
			array(
				'subtotal' => '8.00',
				'total'    => '8.00',
			)
		);

		// Act: the renamed row drops the stored price, so the line falls back to the catalogue's.
		$response = $this->push_line( $order_id, 'line_items', $this->renamed( wc_get_order( $order_id )->get_item( $item_id ), $line ) );

		// Assert: refused as a price change; the row keeps its key and price.
		$this->assertSame( 200, $response->get_status(), 'Response: ' . wp_json_encode( $response->get_data() ) );
		$this->assertSame( array( $this->refusal( Selling_Guard::PRICES ) ), $response->get_data()['refused'] ?? array() );
		$item = $this->only_line( $order_id );
		$this->assertSame( '8.00', wc_format_decimal( $item->get_subtotal(), 2 ) );
		$this->assert_pos_row_kept(
			$item,
			array(
				'price'         => '8',
				'regular_price' => '10',
			)
		);
	}

	public function test_d1_fee_pos_data_row_renamed_without_tax_permission_is_refused_and_put_back(): void {
		// Arrange.
		list( $order_id, $fee_id ) = $this->d1_sale_with_untaxed( $this->untaxed_fee() );
		$this->deny( Selling_Guard::TAXES );

		// Act.
		$response = $this->push_line( $order_id, 'fee_lines', $this->renamed( wc_get_order( $order_id )->get_item( $fee_id ), $this->fee_line( $fee_id, null ) ) );

		// Assert.
		$this->assertSame( 200, $response->get_status(), 'Response: ' . wp_json_encode( $response->get_data() ) );
		$this->assertSame( array( $this->refusal( Selling_Guard::TAXES ) ), $response->get_data()['refused'] ?? array() );
		$this->assertSame( '0.00', $this->line_tax( $order_id, $fee_id ), 'fee stays untaxed' );
		$this->assert_pos_row_kept( wc_get_order( $order_id )->get_item( $fee_id ), array( 'tax_status' => 'none' ) );
	}

	public function test_d1_shipping_pos_data_row_renamed_without_tax_permission_is_refused_and_put_back(): void {
		// Arrange.
		list( $order_id, $item_id ) = $this->d1_sale_with_untaxed( $this->untaxed_shipping() );
		$this->deny( Selling_Guard::TAXES );

		// Act.
		$response = $this->push_line( $order_id, 'shipping_lines', $this->renamed( wc_get_order( $order_id )->get_item( $item_id ), $this->shipping_line( $item_id, null ) ) );

		// Assert.
		$this->assertSame( 200, $response->get_status(), 'Response: ' . wp_json_encode( $response->get_data() ) );
		$this->assertSame( array( $this->refusal( Selling_Guard::TAXES ) ), $response->get_data()['refused'] ?? array() );
		$this->assertSame( '0.00', $this->line_tax( $order_id, $item_id ), 'shipping stays untaxed' );
		$this->assert_pos_row_kept( wc_get_order( $order_id )->get_item( $item_id ), array( 'tax_status' => 'none' ) );
	}

	public function test_d1_control_product_pos_data_row_renamed_with_tax_and_price_permission_stands(): void {
		// Arrange.
		$this->ten_percent_tax();
		$product                    = $this->product();
		list( $order_id, $item_id ) = $this->open_sale( $product, 1, 'none' );
		$item                       = $this->only_line( $order_id );

		// Act.
		$response = $this->push_line( $order_id, 'line_items', $this->renamed( $item, $this->c1_line( $item_id, $product, array() ) ) );

		// Assert: the row is renamed and the line falls back to the catalogue's taxable status.
		$this->assertSame( 200, $response->get_status(), 'Response: ' . wp_json_encode( $response->get_data() ) );
		$this->assertArrayNotHasKey( 'refused', $response->get_data() );
		$item = $this->only_line( $order_id );
		$this->assertSame( '', $item->get_meta( '_woocommerce_pos_data' ) );
		$this->assertNotSame( '', $item->get_meta( '_d1_renamed' ) );
		$this->assertSame( '1.00', wc_format_decimal( $item->get_total_tax(), 2 ) );
	}

	public function test_d1_product_pos_data_row_renamed_on_a_paid_sale_is_kept_and_reported(): void {
		// Arrange.
		$this->ten_percent_tax();
		$product                    = $this->product();
		list( $order_id, $item_id ) = $this->open_sale( $product, 1, 'none' );
		$this->deny( Selling_Guard::TAXES );
		$forward = array( 'line_items' => array( $this->renamed( $this->only_line( $order_id ), $this->c1_line( $item_id, $product, array() ) ) ) );

		// Act.
		$judged = Selling_Guard::judge_taxes( wc_get_order( $order_id ), $forward, true );

		// Assert.
		$this->assertSame( $forward, $judged['forward'] );
		$this->assertSame( array( array_merge( $this->refusal( Selling_Guard::TAXES ), array( 'kept' => true ) ) ), $judged['refused'] );
	}

	// ---- D2: a stored line under a moved tax location is judged at its stored gross (#2986 Codex D2). ----

	/** Taxes on; the base country taxed at 20%, a second country at 10% and a third at 0%; returns those two. */
	private function d2_rates( bool $inclusive = true ): array {
		update_option( 'woocommerce_calc_taxes', 'yes' );
		update_option( 'woocommerce_prices_include_tax', $inclusive ? 'yes' : 'no' );
		$base   = WC()->countries->get_base_country();
		$others = array_values( array_diff( array( 'DE', 'FR', 'IT' ), array( $base ) ) );
		foreach ( array(
			$base       => '20.0000',
			$others[0]  => '10.0000',
			$others[1]  => '0.0000',
		) as $country => $rate ) {
			\WC_Tax::_insert_tax_rate(
				array(
					'tax_rate_country'  => $country,
					'tax_rate'          => $rate,
					'tax_rate_name'     => 'VAT ' . $country,
					'tax_rate_priority' => 1,
					'tax_rate_compound' => 0,
					'tax_rate_shipping' => 1,
					'tax_rate_order'    => 1,
					'tax_rate_class'    => '',
				)
			);
		}

		return array( $others[0], $others[1] );
	}

	/**
	 * An open sale billed to $country and taxed at the billing address, with one line at 11 (pos_data) whose stored money is
	 * $money; a custom item when $product is null. Returns the order and item ids.
	 */
	private function d2_sale( ?\WC_Product $product, string $country, string $money, string $gross ): array {
		$order = wc_create_order();
		$order->set_billing_country( $country );
		$order->set_created_via( 'woocommerce-pos' );
		$order->update_meta_data( '_woocommerce_pos_tax_based_on', 'billing' );
		$item = new \WC_Order_Item_Product();
		if ( null === $product ) {
			$item->set_name( 'Gift wrap' );
		} else {
			$item->set_product( $product );
		}
		$item->set_quantity( 1 );
		$item->set_subtotal( $money );
		$item->set_total( $money );
		$item->add_meta_data(
			'_woocommerce_pos_data',
			wp_json_encode(
				array(
					'price'         => '11',
					'regular_price' => '11',
					'tax_status'    => 'taxable',
				)
			)
		);
		$order->add_item( $item );
		$order->calculate_totals();
		$order->set_status( 'pos-open' );
		$order->update_meta_data( '_woocommerce_pos_uuid', self::REC );
		$order->save();
		$this->assertSame( array( $gross, $gross ), $this->gross( $this->only_line( $order->get_id() ) ), 'precondition: the stored gross' );

		return array( $order->get_id(), $item->get_id() );
	}

	/** The stored line pushed at pos_data $price with the ex-tax money $money. */
	private function d2_line( int $item_id, ?\WC_Product $product, string $price, string $money ): array {
		return array(
			'id'         => $item_id,
			'product_id' => null === $product ? 0 : $product->get_id(),
			'quantity'   => 1,
			'subtotal'   => $money,
			'total'      => $money,
			'meta_data'  => array(
				array(
					'key'   => '_woocommerce_pos_data',
					'value' => wp_json_encode(
						array(
							'price'         => $price,
							'regular_price' => '11',
							'tax_status'    => 'taxable',
						)
					),
				),
			),
		);
	}

	/** Push $line with the order fields in $order (a basis entry goes in `basis`). */
	private function d2_push( int $order_id, array $line, array $order = array() ) {
		$basis = isset( $order['basis'] ) ? array(
			array(
				'key'   => '_woocommerce_pos_tax_based_on',
				'value' => $order['basis'],
			),
		) : array();
		unset( $order['basis'] );

		return $this->push_envelope(
			'update',
			array(
				'line_items' => array( $line ),
				'meta_data'  => array_merge( $this->uuid_meta(), $basis ),
			) + $order,
			$this->order_revision( $order_id )
		);
	}

	public function test_d2_incl_basis_moved_without_tax_permission_and_a_price_cut_is_refused_for_both(): void {
		// Arrange.
		list( $billing )            = $this->d2_rates();
		$product                    = $this->product( '11' );
		list( $order_id, $item_id ) = $this->d2_sale( $product, $billing, '10', '11.00' );
		$this->deny( Selling_Guard::TAXES );
		$this->deny( Selling_Guard::DISCOUNTS );

		// Act.
		$response = $this->d2_push( $order_id, $this->d2_line( $item_id, $product, '9', '7.500000' ), array( 'basis' => 'base' ) );

		// Assert.
		$this->assertSame( 200, $response->get_status(), 'Response: ' . wp_json_encode( $response->get_data() ) );
		$this->assertSame( array( $this->refusal( Selling_Guard::DISCOUNTS ), $this->refusal( Selling_Guard::TAXES ) ), $response->get_data()['refused'] ?? array() );
		$this->assertSame( 'billing', wc_get_order( $order_id )->get_meta( '_woocommerce_pos_tax_based_on' ) );
		$this->assertSame( array( '11.00', '11.00' ), $this->gross( $this->only_line( $order_id ) ) );
	}

	public function test_d2_control_incl_price_cut_without_a_move_is_refused(): void {
		// Arrange.
		list( $billing )            = $this->d2_rates();
		$product                    = $this->product( '11' );
		list( $order_id, $item_id ) = $this->d2_sale( $product, $billing, '10', '11.00' );
		$this->deny( Selling_Guard::DISCOUNTS );

		// Act.
		$response = $this->d2_push( $order_id, $this->d2_line( $item_id, $product, '9', '8.181818' ) );

		// Assert.
		$this->assertSame( 200, $response->get_status(), 'Response: ' . wp_json_encode( $response->get_data() ) );
		$this->assertSame( array( $this->refusal( Selling_Guard::DISCOUNTS ) ), $response->get_data()['refused'] ?? array() );
		$this->assertSame( array( '11.00', '11.00' ), $this->gross( $this->only_line( $order_id ) ) );
	}

	public function test_d2_control_excl_basis_moved_with_tax_permission_at_the_same_price_is_not_refused(): void {
		// Arrange: a tax-exclusive store; the line's money is its price.
		list( $billing )            = $this->d2_rates( false );
		$product                    = $this->product( '11' );
		list( $order_id, $item_id ) = $this->d2_sale( $product, $billing, '11', '12.10' );
		$this->deny( Selling_Guard::DISCOUNTS );
		$this->deny( Selling_Guard::PRICES );

		// Act.
		$response = $this->d2_push( $order_id, $this->d2_line( $item_id, $product, '11', '11.00' ), array( 'basis' => 'base' ) );

		// Assert: the money stays; the tax is added at the shop base.
		$this->assertSame( 200, $response->get_status(), 'Response: ' . wp_json_encode( $response->get_data() ) );
		$this->assertArrayNotHasKey( 'refused', $response->get_data() );
		$item = $this->only_line( $order_id );
		$this->assertSame( array( '11.00', '11.00' ), $this->money( $item ) );
		$this->assertSame( '2.20', wc_format_decimal( $item->get_total_tax(), 2 ) );
	}

	public function test_d2_control_incl_vat_exempt_sale_unchanged_line_is_not_refused(): void {
		// Arrange: a VAT-exempt sale (WooCommerce stores no tax; in a tax-inclusive store the app ignores the exemption, so it takes 10% off 11).
		list( $billing )            = $this->d2_rates();
		$product                    = $this->product( '11' );
		list( $order_id, $item_id ) = $this->d2_sale( $product, $billing, '10', '11.00' );
		$order                      = wc_get_order( $order_id );
		$order->update_meta_data( 'is_vat_exempt', 'yes' );
		$order->calculate_totals();
		$order->save();
		$this->assertSame( array( '10.00', '10.00' ), $this->gross( $this->only_line( $order_id ) ), 'precondition: no tax stored' );
		$this->deny( Selling_Guard::PRICES );
		$this->deny( Selling_Guard::DISCOUNTS );

		// Act: the line pushed back as the app holds it.
		$response = $this->d2_push( $order_id, $this->d2_line( $item_id, $product, '11', '10.000000' ) );

		// Assert.
		$this->assertSame( 200, $response->get_status(), 'Response: ' . wp_json_encode( $response->get_data() ) );
		$this->assertArrayNotHasKey( 'refused', $response->get_data() );
		$this->assertSame( array( '10.00', '10.00' ), $this->money( $this->only_line( $order_id ) ) );
	}

	// ---- D4: no stored-line tolerance without a tax move; exempt sales unconverted; a renamed pos_data row is dropped (#2986 re-derive at 9624a4c4). ----

	/** The permissions a push response refused, in order. */
	private function refused( $response ): array {
		return array_column( (array) ( $response->get_data()['refused'] ?? array() ), 'permission' );
	}

	/** Tax-inclusive; the base country taxed at 10% and another at 20%. Returns the 20% country. */
	private function d4_rates_base_low(): string {
		update_option( 'woocommerce_calc_taxes', 'yes' );
		update_option( 'woocommerce_prices_include_tax', 'yes' );
		$base  = WC()->countries->get_base_country();
		$other = array_values( array_diff( array( 'DE', 'FR', 'IT' ), array( $base ) ) )[0];
		foreach ( array(
			$base  => '10.0000',
			$other => '20.0000',
		) as $country => $rate ) {
			\WC_Tax::_insert_tax_rate(
				array(
					'tax_rate_country'  => $country,
					'tax_rate'          => $rate,
					'tax_rate_name'     => 'VAT ' . $country,
					'tax_rate_priority' => 1,
					'tax_rate_compound' => 0,
					'tax_rate_shipping' => 1,
					'tax_rate_order'    => 1,
					'tax_rate_class'    => '',
				)
			);
		}

		return $other;
	}

	/** The pos_data value a line at $price carries. */
	private function d4_pos( string $price ): string {
		return (string) wp_json_encode(
			array(
				'price'         => $price,
				'regular_price' => $price,
				'tax_status'    => 'taxable',
			)
		);
	}

	/** An open sale billed to $country, taxed at the billing address, with one line of $product at pos_data $price and stored money $money. */
	private function d4_sale( \WC_Product $product, string $country, string $price, string $money ): array {
		$order = wc_create_order();
		$order->set_billing_country( $country );
		$order->set_created_via( 'woocommerce-pos' );
		$order->update_meta_data( '_woocommerce_pos_tax_based_on', 'billing' );
		$item = new \WC_Order_Item_Product();
		$item->set_product( $product );
		$item->set_quantity( 1 );
		$item->set_subtotal( $money );
		$item->set_total( $money );
		$item->add_meta_data( '_woocommerce_pos_data', $this->d4_pos( $price ) );
		$order->add_item( $item );
		$order->calculate_totals();
		$order->set_status( 'pos-open' );
		$order->update_meta_data( '_woocommerce_pos_uuid', self::REC );
		$order->save();

		return array( $order->get_id(), $item->get_id() );
	}

	/** The P4/P5 sale: a taxable product at 10 (10% exclusive), sold untaxed through its stored pos_data; TAXES denied. */
	private function d4_untaxed_sale(): array {
		$this->ten_percent_tax();
		$product                    = $this->product();
		list( $order_id, $item_id ) = $this->open_sale( $product, 1, 'none' );
		$this->deny( Selling_Guard::TAXES );
		list( $id, $value )         = $this->pos_row( $this->only_line( $order_id ) );

		return array( $product, $order_id, $item_id, $id, $value );
	}

	/** The stored line with meta $entries, each array( id or null, key ) carrying the stored value $value. */
	private function d4_entries( int $item_id, \WC_Product $product, string $value, array $entries ): array {
		$line              = $this->c1_line( $item_id, $product, array() );
		$line['meta_data'] = array_map(
			static fn( $entry ) => array_filter(
				array(
					'id'    => $entry[0],
					'key'   => $entry[1],
					'value' => $value,
				)
			),
			$entries
		);

		return $line;
	}

	/** Refused as tax only; the line stays untaxed and its stored row is back, unchanged, under its key. */
	private function assert_d4_row_kept( $response, int $order_id, string $value ): void {
		$this->assertSame( 200, $response->get_status(), 'Response: ' . wp_json_encode( $response->get_data() ) );
		$this->assertSame( array( Selling_Guard::TAXES ), $this->refused( $response ) );
		$item = $this->only_line( $order_id );
		$this->assertSame( '0.00', wc_format_decimal( $item->get_total_tax(), 2 ), 'taxes as stored' );
		$this->assertSame( '', $item->get_meta( '_d1_renamed' ), 'no row under the other key' );
		$this->assertSame( Meta_Normalizer::decode_to_array( $value ), Meta_Normalizer::decode_to_array( $item->get_meta( '_woocommerce_pos_data' ) ) );
	}

	public function test_d4_incl_no_move_one_minor_unit_cut_twice_without_discount_permission_is_refused_at_the_stored_gross(): void {
		// Arrange: 11 gross at the billing address (10%); the cashier may neither discount nor change prices.
		list( $billing )            = $this->d2_rates();
		$product                    = $this->product( '11' );
		list( $order_id, $item_id ) = $this->d2_sale( $product, $billing, '10', '11.00' );
		$this->deny( Selling_Guard::DISCOUNTS );
		$this->deny( Selling_Guard::PRICES );

		// Act: nothing moves; the subtotal is cut by one minor unit, then by one more.
		$first  = $this->d2_push( $order_id, $this->d2_line( $item_id, $product, '11', '9.99' ) );
		$second = $this->d2_push( $order_id, $this->d2_line( $item_id, $product, '11', '9.98' ) );

		// Assert: each cut is refused, and the line keeps its stored gross.
		$this->assertSame( array( Selling_Guard::DISCOUNTS ), $this->refused( $first ) );
		$this->assertSame( array( Selling_Guard::DISCOUNTS ), $this->refused( $second ) );
		$this->assertSame( array( '11.00', '11.00' ), $this->gross( $this->only_line( $order_id ) ) );
	}

	public function test_d4_incl_no_move_sub_minor_unit_cut_under_an_unrounded_subtotal_without_discount_permission_is_refused(): void {
		// Arrange: billed at the base (20%), so the stored ex-tax money is the unrounded 9.166667 behind a gross of 11.00.
		$this->d2_rates();
		$product                    = $this->product( '11' );
		list( $order_id, $item_id ) = $this->d2_sale( $product, WC()->countries->get_base_country(), '9.166667', '11.00' );
		$this->deny( Selling_Guard::DISCOUNTS );
		$this->deny( Selling_Guard::PRICES );

		// Act: nothing moves; 9.162 is under half a minor unit off the stored money but stores a gross of 10.99.
		$response = $this->d2_push( $order_id, $this->d2_line( $item_id, $product, '11', '9.162' ) );

		// Assert: with no move the money is compared as stored.
		$this->assertSame( array( Selling_Guard::DISCOUNTS ), $this->refused( $response ) );
		$this->assertSame( array( '11.00', '11.00' ), $this->gross( $this->only_line( $order_id ) ) );
	}

	public function test_d4_incl_no_move_one_minor_unit_raise_without_price_permission_is_refused(): void {
		// Arrange.
		list( $billing )            = $this->d2_rates();
		$product                    = $this->product( '11' );
		list( $order_id, $item_id ) = $this->d2_sale( $product, $billing, '10', '11.00' );
		$this->deny( Selling_Guard::DISCOUNTS );
		$this->deny( Selling_Guard::PRICES );

		// Act.
		$response = $this->d2_push( $order_id, $this->d2_line( $item_id, $product, '11', '10.01' ) );

		// Assert.
		$this->assertSame( array( Selling_Guard::PRICES ), $this->refused( $response ) );
		$this->assertSame( array( '11.00', '11.00' ), $this->gross( $this->only_line( $order_id ) ) );
	}

	public function test_d4_incl_refused_basis_move_with_a_one_minor_unit_cut_is_refused_for_both_at_the_stored_gross(): void {
		// Arrange: the cashier may change neither tax, prices nor discounts.
		list( $billing )            = $this->d2_rates();
		$product                    = $this->product( '11' );
		list( $order_id, $item_id ) = $this->d2_sale( $product, $billing, '10', '11.00' );
		$this->deny( Selling_Guard::DISCOUNTS );
		$this->deny( Selling_Guard::PRICES );
		$this->deny( Selling_Guard::TAXES );

		// Act: the basis moves to the shop base (20%) and the subtotal is 9.16, a cent under the model's 9.1667.
		$response = $this->d2_push( $order_id, $this->d2_line( $item_id, $product, '11', '9.16' ), array( 'basis' => 'base' ) );

		// Assert.
		$this->assertSame( array( Selling_Guard::DISCOUNTS, Selling_Guard::TAXES ), $this->refused( $response ) );
		$this->assertSame( 'billing', wc_get_order( $order_id )->get_meta( '_woocommerce_pos_tax_based_on' ) );
		$this->assertSame( array( '11.00', '11.00' ), $this->gross( $this->only_line( $order_id ) ) );
	}

	public function test_d4_incl_vat_exempt_sale_billing_moved_to_a_higher_rate_with_a_cut_is_refused_at_the_charged_money(): void {
		// Arrange: an exempt sale at the 0% country, charged 11; the cashier may change neither tax, prices nor discounts.
		list( $billing, $zero )     = $this->d2_rates();
		$product                    = $this->product( '11' );
		list( $order_id, $item_id ) = $this->d2_sale( $product, $zero, '11', '11.00' );
		$order                      = wc_get_order( $order_id );
		$order->update_meta_data( 'is_vat_exempt', 'yes' );
		$order->calculate_totals();
		$order->save();
		$this->deny( Selling_Guard::DISCOUNTS );
		$this->deny( Selling_Guard::PRICES );
		$this->deny( Selling_Guard::TAXES );

		// Act: billing moves to the 10% country and the app takes 10% off 11 there.
		$response = $this->d2_push( $order_id, $this->d2_line( $item_id, $product, '11', '10.000000' ), array( 'billing' => array( 'country' => $billing ) ) );

		// Assert: no tax at either location, so 10 is a cut; the sale keeps the 11 it was charged.
		$this->assertSame( array( Selling_Guard::DISCOUNTS ), $this->refused( $response ) );
		$this->assertSame( array( '11.00', '11.00' ), $this->gross( $this->only_line( $order_id ) ) );
		$this->assertSame( '11.00', wc_format_decimal( wc_get_order( $order_id )->get_total(), 2 ) );
	}

	public function test_d4_product_pos_data_named_entry_then_rename_by_id_without_tax_permission_is_refused_and_put_back(): void {
		// Arrange.
		list( $product, $order_id, $item_id, $id, $value ) = $this->d4_untaxed_sale();

		// Act: the row by id under its key, then the same id under another key.
		$response = $this->push_line( $order_id, 'line_items', $this->d4_entries( $item_id, $product, $value, array( array( $id, '_woocommerce_pos_data' ), array( $id, '_d1_renamed' ) ) ) );

		// Assert.
		$this->assert_d4_row_kept( $response, $order_id, $value );
	}

	public function test_d4_product_pos_data_new_named_entry_then_rename_by_id_without_tax_permission_is_refused_and_put_back(): void {
		// Arrange.
		list( $product, $order_id, $item_id, $id, $value ) = $this->d4_untaxed_sale();

		// Act: an entry under the key with no id, then the stored row's id under another key.
		$response = $this->push_line( $order_id, 'line_items', $this->d4_entries( $item_id, $product, $value, array( array( null, '_woocommerce_pos_data' ), array( $id, '_d1_renamed' ) ) ) );

		// Assert.
		$this->assert_d4_row_kept( $response, $order_id, $value );
	}

	public function test_d4_product_pos_data_rename_by_id_then_new_named_entry_without_tax_permission_is_refused_and_put_back(): void {
		// Arrange.
		list( $product, $order_id, $item_id, $id, $value ) = $this->d4_untaxed_sale();

		// Act: the rename comes first; a later entry under the key does not undo it.
		$response = $this->push_line( $order_id, 'line_items', $this->d4_entries( $item_id, $product, $value, array( array( $id, '_d1_renamed' ), array( null, '_woocommerce_pos_data' ) ) ) );

		// Assert.
		$this->assert_d4_row_kept( $response, $order_id, $value );
	}

	public function test_d4_fee_pos_data_named_entry_then_rename_by_id_without_tax_permission_is_refused(): void {
		// Arrange.
		list( $order_id, $fee_id ) = $this->d1_sale_with_untaxed( $this->untaxed_fee() );
		$this->deny( Selling_Guard::TAXES );
		list( $id, $value )        = $this->pos_row( wc_get_order( $order_id )->get_item( $fee_id ) );
		$line                      = $this->fee_line( $fee_id, null );
		$line['meta_data']         = array(
			array(
				'id'    => $id,
				'key'   => '_woocommerce_pos_data',
				'value' => $value,
			),
			array(
				'id'    => $id,
				'key'   => '_d1_renamed',
				'value' => $value,
			),
		);

		// Act.
		$response = $this->push_line( $order_id, 'fee_lines', $line );

		// Assert.
		$this->assertSame( array( Selling_Guard::TAXES ), $this->refused( $response ) );
		$this->assertSame( '0.00', $this->line_tax( $order_id, $fee_id ) );
		$this->assert_pos_row_kept( wc_get_order( $order_id )->get_item( $fee_id ), array( 'tax_status' => 'none' ) );
	}

	public function test_d4_incl_create_with_a_refused_basis_keeps_the_gross(): void {
		// Arrange: the cashier may change neither tax, prices nor discounts; the push names a basis other than the store's.
		list( $billing ) = $this->d2_rates();
		$product         = $this->product( '11' );
		$this->deny( Selling_Guard::DISCOUNTS );
		$this->deny( Selling_Guard::PRICES );
		$this->deny( Selling_Guard::TAXES );
		$store = wcpos_get_store();
		$was   = is_object( $store ) && method_exists( $store, 'get_tax_based_on' ) ? (string) $store->get_tax_based_on() : '';
		$push  = 'base' !== $was ? 'base' : 'billing';
		$line  = $this->new_line( $product, '11', '11', 'base' === $push ? '9.166667' : '10.000000' );

		// Act.
		$response = $this->push_envelope(
			'create',
			array(
				'line_items' => array( $line ),
				'billing'    => array( 'country' => $billing ),
				'meta_data'  => array_merge(
					$this->uuid_meta(),
					array(
						array(
							'key'   => '_woocommerce_pos_tax_based_on',
							'value' => $push,
						),
					)
				),
			)
		);

		// Assert.
		$this->assertContains( Selling_Guard::TAXES, $this->refused( $response ) );
		$this->assertSame( array( '11.00', '11.00' ), $this->gross( $this->only_item( $response ) ) );
	}

	// ---- D5: a new line's money may be its model rounded, not a minor unit off (#2986 re-derive at d4a51aab). ----

	/** Create a sale billed at the base (20% inclusive) with one new line of an 11 product, pushed at ex-tax $money; model 9.166667. */
	private function d5_create( string $money ) {
		$this->d2_rates();
		$product = $this->product( '11' );
		$this->deny( Selling_Guard::DISCOUNTS );
		$this->deny( Selling_Guard::PRICES );
		$line = $this->new_line(
			$product,
			'11',
			'11',
			null,
			array(
				'subtotal' => $money,
				'total'    => $money,
			)
		);

		return $this->push_envelope(
			'create',
			array(
				'line_items' => array( $line ),
				'billing'    => array( 'country' => WC()->countries->get_base_country() ),
				'meta_data'  => $this->uuid_meta(),
			)
		);
	}

	public function test_d5_incl_new_line_one_minor_unit_under_its_model_without_discount_permission_is_refused_at_the_model(): void {
		// Act: 9.16 against the model's 9.166667, a gross of 10.99 on an 11 item.
		$response = $this->d5_create( '9.16' );

		// Assert.
		$this->assertSame( 201, $response->get_status(), 'Response: ' . wp_json_encode( $response->get_data() ) );
		$this->assertSame( array( Selling_Guard::DISCOUNTS ), $this->refused( $response ) );
		$this->assertSame( array( '11.00', '11.00' ), $this->gross( $this->only_item( $response ) ) );
	}

	public function test_d5_incl_new_line_one_minor_unit_over_its_model_without_price_permission_is_refused_at_the_model(): void {
		// Act: 9.18 is 1.33 minor units over the model's 9.166667 (one unit over 9.17).
		$response = $this->d5_create( '9.18' );

		// Assert.
		$this->assertSame( 201, $response->get_status(), 'Response: ' . wp_json_encode( $response->get_data() ) );
		$this->assertSame( array( Selling_Guard::PRICES ), $this->refused( $response ) );
		$this->assertSame( array( '11.00', '11.00' ), $this->gross( $this->only_item( $response ) ) );
	}

	public function test_d5_incl_new_line_at_the_six_decimal_value_the_app_sends_is_not_refused(): void {
		// Act.
		$response = $this->d5_create( '9.166667' );

		// Assert.
		$this->assertSame( 201, $response->get_status(), 'Response: ' . wp_json_encode( $response->get_data() ) );
		$this->assertSame( array(), $this->refused( $response ) );
		$this->assertSame( array( '11.00', '11.00' ), $this->gross( $this->only_item( $response ) ) );
	}

	// free#3029: judge the product wc/v3 binds and the quantity it keeps.

	public function test_rebind_quantity_omitted_one_unit_money_is_refused_and_restored_at_stored_quantity(): void {
		// Arrange.
		list( $order_id, $item_id ) = $this->open_sale( $this->product(), 3 );
		$product_b                  = $this->product();
		$line                       = $this->g1_line( $product_b, '10', 3, '10.00' );
		unset( $line['quantity'] );
		$this->deny( Selling_Guard::DISCOUNTS );
		$this->deny( Selling_Guard::PRICES );

		// Act.
		$response = $this->push_line( $order_id, 'line_items', array( 'id' => $item_id ) + $line );

		// Assert.
		$this->assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$this->assertContains( $this->refusal( Selling_Guard::DISCOUNTS ), $response->get_data()['refused'] ?? array() );
		$items = wc_get_order( $order_id )->get_items();
		$this->assertCount( 1, $items );
		$item = reset( $items );
		$this->assertSame( $product_b->get_id(), $item->get_product_id() );
		$this->assertSame( 3.0, (float) $item->get_quantity() );
		$this->assertSame( array( '30.00', '30.00' ), $this->money( $item ) );
	}

	public function test_rebind_quantity_omitted_honest_money_is_kept_at_stored_quantity(): void {
		// Arrange.
		list( $order_id, $item_id ) = $this->open_sale( $this->product(), 3 );
		$product_b                  = $this->product();
		$line                       = $this->g1_line( $product_b, '10', 3, '30.00' );
		unset( $line['quantity'] );
		$this->deny( Selling_Guard::DISCOUNTS );
		$this->deny( Selling_Guard::PRICES );

		// Act.
		$response = $this->push_line( $order_id, 'line_items', array( 'id' => $item_id ) + $line );

		// Assert.
		$this->assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$this->assertSame( array(), $response->get_data()['refused'] ?? array() );
		$items = wc_get_order( $order_id )->get_items();
		$this->assertCount( 1, $items );
		$item = reset( $items );
		$this->assertSame( $product_b->get_id(), $item->get_product_id() );
		$this->assertSame( 3.0, (float) $item->get_quantity() );
		$this->assertSame( array( '30.00', '30.00' ), $this->money( $item ) );
	}

	public function test_rebind_return_line_quantity_omitted_flipped_money_is_refused(): void {
		// Arrange.
		list( $order_id, $item_id ) = $this->open_sale( $this->product(), -3 );
		$product_b                  = $this->product();
		$line                       = $this->g1_line( $product_b, '10', -3, '10.00' );
		unset( $line['quantity'] );
		$this->deny( Selling_Guard::DISCOUNTS );
		$this->deny( Selling_Guard::PRICES );

		// Act.
		$response = $this->push_line( $order_id, 'line_items', array( 'id' => $item_id ) + $line );

		// Assert.
		$this->assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$this->assertNotEmpty( $response->get_data()['refused'] ?? array() );
		$items = wc_get_order( $order_id )->get_items();
		$this->assertCount( 1, $items );
		$item = reset( $items );
		$this->assertSame( $product_b->get_id(), $item->get_product_id() );
		$this->assertSame( -3.0, (float) $item->get_quantity() );
		$this->assertSame( array( '-30.00', '-30.00' ), $this->money( $item ) );
	}

	public function test_rebind_variation_id_naming_the_simple_product_is_not_a_rebound(): void {
		// Arrange.
		$product_a                  = $this->product();
		list( $order_id, $item_id ) = $this->open_sale( $product_a, 3 );
		$line                       = $this->g1_line( $product_a, '10', 3, '10.00', null, array( 'variation_id' => $product_a->get_id() ) );
		unset( $line['quantity'] );
		$this->deny( Selling_Guard::DISCOUNTS );
		$this->deny( Selling_Guard::PRICES );

		// Act.
		$response = $this->push_line( $order_id, 'line_items', array( 'id' => $item_id ) + $line );

		// Assert.
		$this->assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$this->assertContains( $this->refusal( Selling_Guard::DISCOUNTS ), $response->get_data()['refused'] ?? array() );
		$items = wc_get_order( $order_id )->get_items();
		$this->assertCount( 1, $items );
		$item = reset( $items );
		$this->assertSame( $item_id, $item->get_id() );
		$this->assertSame( $product_a->get_id(), $item->get_product_id() );
		$this->assertSame( 0, $item->get_variation_id() );
		$this->assertSame( 3.0, (float) $item->get_quantity() );
		$this->assertSame( array( '30.00', '30.00' ), $this->money( $item ) );
	}

	public function test_rebind_variation_line_to_product_with_variation_id_omitted_is_judged_as_that_product(): void {
		// Arrange.
		$variation                  = $this->variation();
		$price                      = $variation->get_price();
		list( $order_id, $item_id ) = $this->open_sale( $variation, 1 );
		$product_b                  = $this->product( '25' );
		$this->assertNotSame( (float) $product_b->get_price(), (float) $price );
		$line = $this->g1_line( $product_b, $price, 1, $price );
		$this->deny( Selling_Guard::DISCOUNTS );
		$this->deny( Selling_Guard::PRICES );

		// Act.
		$response = $this->push_line( $order_id, 'line_items', array( 'id' => $item_id ) + $line );

		// Assert.
		$this->assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$this->assertNotEmpty( $response->get_data()['refused'] ?? array() );
		$items = wc_get_order( $order_id )->get_items();
		$this->assertCount( 1, $items );
		$item = reset( $items );
		$this->assertSame( $product_b->get_id(), $item->get_product_id() );
		$this->assertSame( 0, $item->get_variation_id() );
		$this->assertSame( 1.0, (float) $item->get_quantity() );
		$this->assertSame( array( '25.00', '25.00' ), $this->money( $item ) );
	}

	public function test_rebind_sku_on_a_product_line_does_not_rebind(): void {
		// Arrange.
		$product_a                  = $this->product();
		list( $order_id, $item_id ) = $this->open_sale( $product_a, 3 );
		$product_b                  = $this->product( '25' );
		$product_b->set_sku( 'rebind-' . $product_b->get_id() );
		$product_b->save();
		$line = $this->g1_line( $product_a, '10', 3, '30.00', null, array( 'sku' => $product_b->get_sku() ) );
		$this->deny( Selling_Guard::DISCOUNTS );
		$this->deny( Selling_Guard::PRICES );

		// Act.
		$response = $this->push_line( $order_id, 'line_items', array( 'id' => $item_id ) + $line );

		// Assert.
		$this->assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$this->assertSame( array(), $response->get_data()['refused'] ?? array() );
		$items = wc_get_order( $order_id )->get_items();
		$this->assertCount( 1, $items );
		$item = reset( $items );
		$this->assertSame( $item_id, $item->get_id() );
		$this->assertSame( $product_a->get_id(), $item->get_product_id() );
		$this->assertSame( 3.0, (float) $item->get_quantity() );
		$this->assertSame( array( '30.00', '30.00' ), $this->money( $item ) );
	}

	public function test_rebind_quantity_omitted_with_permissions_is_kept_as_pushed(): void {
		// Arrange.
		list( $order_id, $item_id ) = $this->open_sale( $this->product(), 3 );
		$product_b                  = $this->product();
		$line                       = $this->g1_line( $product_b, '10', 3, '10.00' );
		unset( $line['quantity'] );

		// Act.
		$response = $this->push_line( $order_id, 'line_items', array( 'id' => $item_id ) + $line );

		// Assert.
		$this->assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$this->assertSame( array(), $response->get_data()['refused'] ?? array() );
		$items = wc_get_order( $order_id )->get_items();
		$this->assertCount( 1, $items );
		$item = reset( $items );
		$this->assertSame( $product_b->get_id(), $item->get_product_id() );
		$this->assertSame( 3.0, (float) $item->get_quantity() );
		$this->assertSame( array( '10.00', '10.00' ), $this->money( $item ) );
	}

	public function test_rebind_string_zero_variation_id_is_judged_as_the_product_id(): void {
		$this->deny( Selling_Guard::DISCOUNTS );
		$this->deny( Selling_Guard::PRICES );
		foreach ( array( '0.0', '00', '-0', ' 0' ) as $zero ) {
			list( $order_id, $item_id ) = $this->open_sale( $this->product(), 3 );
			$product_b                  = $this->product( '25' );
			$line                       = $this->g1_line( $product_b, '10', 3, '30.00', null, array( 'variation_id' => $zero ) );

			$response = $this->push_line( $order_id, 'line_items', array( 'id' => $item_id ) + $line );

			$this->assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );
			$this->assertContains( $this->refusal( Selling_Guard::PRICES ), $response->get_data()['refused'] ?? array(), $zero );
			$order = wc_get_order( $order_id );
			$items = $order->get_items();
			$this->assertCount( 1, $items );
			$item = reset( $items );
			$this->assertSame( $product_b->get_id(), $item->get_product_id() );
			$this->assertSame( 3.0, (float) $item->get_quantity() );
			$this->assertSame( array( '75.00', '75.00' ), $this->money( $item ) );
			$order->delete( true );
		}
	}

	public function test_rebind_new_custom_line_carrying_a_variation_id_is_refused_custom_lines(): void {
		$variation = $this->variation();
		$price     = (string) $variation->get_price();
		$extra     = array(
			'product_id'   => 0,
			'variation_id' => $variation->get_id(),
			'name'         => 'Gift',
		);
		$line      = $this->new_line( $variation, $price, $price, null, $extra );
		$this->deny( Selling_Guard::CUSTOM_LINES );

		$response = $this->create( $line );

		$this->assertSame( 201, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$this->assertContains( $this->refusal( Selling_Guard::CUSTOM_LINES ), $response->get_data()['refused'] ?? array() );
		$this->assertCount( 0, wc_get_order( (int) $response->get_data()['document']['id'] )->get_items() );
	}

	public function test_rebind_stored_custom_line_carrying_a_variation_id_keeps_its_money(): void {
		$variation = $this->variation();
		$price     = (string) $variation->get_price();
		$order     = wc_create_order();
		$item      = new \WC_Order_Item_Product();
		$item->set_name( 'Gift' );
		$item->set_quantity( 1 );
		$item->set_subtotal( '50' );
		$item->set_total( '50' );
		$item->add_meta_data(
			'_woocommerce_pos_data',
			wp_json_encode(
				array(
					'price'         => '50',
					'regular_price' => '50',
					'tax_status'    => 'taxable',
				)
			)
		);
		$order->add_item( $item );
		$order->set_created_via( 'woocommerce-pos' );
		$order->calculate_totals();
		$order->set_status( 'pos-open' );
		$order->update_meta_data( '_woocommerce_pos_uuid', self::REC );
		$order->save();
		$this->deny( Selling_Guard::CUSTOM_LINES );
		$this->deny( Selling_Guard::DISCOUNTS );
		$this->deny( Selling_Guard::PRICES );
		$extra = array(
			'product_id'   => 0,
			'variation_id' => $variation->get_id(),
			'name'         => 'Gift',
		);
		$line  = $this->new_line( $variation, $price, $price, null, $extra );

		$response = $this->push_line( $order->get_id(), 'line_items', array( 'id' => $item->get_id() ) + $line );

		$this->assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$this->assertContains( $this->refusal( Selling_Guard::CUSTOM_LINES ), $response->get_data()['refused'] ?? array() );
		$items = wc_get_order( $order->get_id() )->get_items();
		$this->assertCount( 1, $items );
		$saved = reset( $items );
		$this->assertSame( $item->get_id(), $saved->get_id() );
		$this->assertSame( 0, $saved->get_product_id() );
		$this->assertSame( array( '50.00', '50.00' ), $this->money( $saved ) );
	}

	public function test_rebind_stored_product_line_carrying_product_id_zero_and_a_variation_id_is_not_rebound(): void {
		$product_a                  = $this->product();
		list( $order_id, $item_id ) = $this->open_sale( $product_a, 3 );
		$variation                  = $this->variation();
		$variation->set_regular_price( '7' );
		$variation->set_price( '7' );
		$variation->save();
		$extra = array(
			'product_id'   => 0,
			'variation_id' => $variation->get_id(),
		);
		$line  = $this->g1_line( $variation, '7', 3, '21.00', null, $extra );
		$this->deny( Selling_Guard::DISCOUNTS );
		$this->deny( Selling_Guard::PRICES );

		$response = $this->push_line( $order_id, 'line_items', array( 'id' => $item_id ) + $line );

		$this->assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$this->assertContains( $this->refusal( Selling_Guard::DISCOUNTS ), $response->get_data()['refused'] ?? array() );
		$items = wc_get_order( $order_id )->get_items();
		$this->assertCount( 1, $items );
		$item = reset( $items );
		$this->assertSame( $product_a->get_id(), $item->get_product_id() );
		$this->assertSame( 0, $item->get_variation_id() );
		$this->assertSame( 3.0, (float) $item->get_quantity() );
		$this->assertSame( array( '30.00', '30.00' ), $this->money( $item ) );
	}
}
