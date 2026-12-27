<?php
/**
 * Route-dispatch pins for a coupon the till honoured offline and the store refuses on sync.
 *
 * Ruled 2026-12-11 ("Keep the discount, name it") and 2026-12-23 (a sale built offline too; the store
 * RECORDS the discount the till applied, line by line, instead of replaying the coupon). The till marks
 * the coupon line `_wcpos_taken_offline`; a claimed code WooCommerce refuses is stored as a manual
 * discount naming it, and the order's line totals and total are the till's posted values.
 *
 * @package WCPOS\WooCommercePOS\Tests\Sync
 */

namespace WCPOS\WooCommercePOS\Tests\Sync;

// phpcs:disable Squiz.Commenting, Generic.Commenting -- Compact route fixtures and scenarios.

use Automattic\WooCommerce\RestApi\UnitTests\Helpers\ProductHelper;
use WC_Coupon;
use WC_Order_Item_Coupon;
use WC_Product;
use WCPOS\WooCommercePOS\Sync\Meta_Normalizer;
use WCPOS\WooCommercePOS\Sync\Order_Serializer;
use WCPOS\WooCommercePOS\Tests\Helpers\TaxHelper;
use WP_REST_Request;
use WP_REST_Response;

/**
 * @covers \WCPOS\WooCommercePOS\Services\Refused_Coupon
 */
class Test_Rest_Dispatch_Refused_Coupon extends Sync_REST_Store_Test_Case {
	private const REC  = '6a0c0f1e-2b3c-4d5e-8f60-7182930a4b5c';
	private const UUID = '7c1d2e3f-4a5b-4c6d-8e7f-8091a2b3c4d5';
	private $sequence = 0;

	public function setUp(): void {
		parent::setUp();
		wp_set_current_user( $this->factory->user->create( array( 'role' => 'administrator' ) ) );
		$_SERVER['HTTP_X_WCPOS'] = '1';
		update_option( 'woocommerce_calc_taxes', 'no' );
		update_option( 'woocommerce_prices_include_tax', 'no' );
	}

	public function tearDown(): void {
		unset( $_SERVER['HTTP_X_WCPOS'] );
		update_option( 'woocommerce_calc_discounts_sequentially', 'no' );
		parent::tearDown();
	}

	private function coupon( string $code, array $props = array() ): WC_Coupon {
		$coupon = new WC_Coupon();
		$coupon->set_code( $code );
		$coupon->set_discount_type( 'percent' );
		$coupon->set_amount( 10 );
		$coupon->set_props( $props );
		$coupon->save();
		return $coupon;
	}

	private function expired( string $code, array $props = array() ): WC_Coupon {
		return $this->coupon( $code, $props + array( 'date_expires' => time() - DAY_IN_SECONDS ) );
	}

	private function product( string $price, string $tax_class = '' ): WC_Product {
		return ProductHelper::create_simple_product(
			array(
				'regular_price' => $price,
				'price'         => $price,
				'tax_class'     => $tax_class,
			)
		);
	}

	private function line( WC_Product $product, string $subtotal, string $total, int $id = 0 ): array {
		$line = array(
			'product_id' => $product->get_id(),
			'quantity'   => 1,
			'subtotal'   => $subtotal,
			'total'      => $total,
		);
		return $id ? array( 'id' => $id ) + $line : $line;
	}

	/** A coupon line the till honoured offline, carrying its discount as wc/v3 serves it. */
	private function claimed( string $code, string $discount, string $discount_tax = '0', bool $claim = true ): array {
		$meta = array(
			array(
				'key'   => '_woocommerce_pos_uuid',
				'value' => self::UUID,
			),
		);
		if ( $claim ) {
			$meta[] = array(
				'key'   => '_wcpos_taken_offline',
				'value' => true,
			);
		}
		return array(
			'code'         => $code,
			'discount'     => $discount,
			'discount_tax' => $discount_tax,
			'meta_data'    => $meta,
		);
	}

	private function order_revision( int $id ): string {
		$request = new WP_REST_Request( 'GET', '/wc/v3/orders/' . $id );
		$request->set_param( 'dp', '6' );
		$data = Meta_Normalizer::normalize( rest_do_request( $request )->get_data() );
		return Order_Serializer::canonical_revision( Order_Serializer::add_pos_links( $data, wc_get_order( $id ) ) );
	}

	private function push( array $payload, int $id = 0, string $lane = 'wcpos/v2' ): WP_REST_Response {
		$payload['meta_data'] = array(
			array(
				'key'   => '_woocommerce_pos_uuid',
				'value' => self::REC,
			),
		);
		$request = $this->wp_rest_post_request( '/' . $lane . '/push/orders' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body(
			(string) wp_json_encode(
				array(
					'mutationId'   => sprintf( '6b000000-0000-4000-8000-%012d', ++$this->sequence ),
					'operation'    => $id ? 'update' : 'create',
					'collection'   => 'orders',
					'recordId'     => self::REC,
					'baseRevision' => $id ? $this->order_revision( $id ) : null,
					'payload'      => $payload,
				)
			)
		);
		return $this->server->dispatch( $request );
	}

	/** The cart saved online, without the coupon. Returns [order id, line ids in order]. */
	private function saved_cart( array $lines ): array {
		$response = $this->push(
			array(
				'status'     => 'pos-open',
				'line_items' => $lines,
			)
		);
		$this->assertSame( 201, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$document = $response->get_data()['document'];
		return array( (int) $document['id'], array_map( 'intval', array_column( $document['line_items'], 'id' ) ) );
	}

	/** A cart saved at $16; the till took 10% off offline with the given coupon line. */
	private function offline_sale( array $coupon_line ): array {
		$product = $this->product( '16' );
		list( $id, $line_ids ) = $this->saved_cart( array( $this->line( $product, '16', '16' ) ) );
		$payload = array(
			'line_items'   => array( $this->line( $product, '16', '14.4', $line_ids[0] ) ),
			'coupon_lines' => array( $coupon_line ),
		);
		return array( $id, $payload, $this->push( $payload, $id ) );
	}

	private function single_coupon( int $id ): WC_Order_Item_Coupon {
		$items = array_values( wc_get_order( $id )->get_coupons() );
		$this->assertCount( 1, $items );
		return $items[0];
	}

	/**
	 * The invariant: the stored lines, coupon row and total are the till's posted values.
	 *
	 * @param array $lines Posted [subtotal, total] per line, in order.
	 */
	private function assert_recorded( int $id, string $refused, array $lines, string $discount, string $discount_tax, string $total ): WC_Order_Item_Coupon {
		$order = wc_get_order( $id );
		$item  = $this->single_coupon( $id );
		$this->assertSame( 'pos-discount', $item->get_code() );
		$this->assertSame( 0, wc_get_coupon_id_by_code( 'pos-discount' ) );
		$named = $item->get_meta( '_wcpos_refused_coupon', true );
		$this->assertSame( $refused, $named['code'] ?? null );
		$this->assertNotSame( '', $named['reason'] ?? '' );
		$this->assertSame( self::UUID, $item->get_meta( '_woocommerce_pos_uuid', true ) );
		$this->assertSame( $discount, wc_format_decimal( $item->get_discount(), 2 ) );
		$this->assertSame( $discount_tax, wc_format_decimal( $item->get_discount_tax(), 2 ) );
		$stored = array();
		foreach ( $order->get_items() as $line ) {
			$stored[] = array( wc_format_decimal( $line->get_subtotal(), 2 ), wc_format_decimal( $line->get_total(), 2 ) );
		}
		$this->assertSame( $lines, $stored );
		$this->assertSame( $total, wc_format_decimal( $order->get_total(), 2 ) );
		$this->assertSame( $discount, wc_format_decimal( $order->get_discount_total(), 2 ) );
		return $item;
	}

	public static function refusals(): array {
		return array(
			'expired'       => array( array( 'date_expires' => time() - DAY_IN_SECONDS ) ),
			'usage limited' => array(
				array(
					'usage_limit' => 1,
					'usage_count' => 1,
				),
			),
			'minimum spend' => array( array( 'minimum_amount' => 50 ) ),
			'maximum spend' => array( array( 'maximum_amount' => 10 ) ),
			'deleted'       => array( null ),
		);
	}

	/** @dataProvider refusals */
	public function test_claimed_refused_coupon_records_the_tills_discount( ?array $props ): void {
		$coupon = $this->coupon( 'offline10', $props ?? array() );
		$usage  = $coupon->get_usage_count();
		if ( null === $props ) {
			$coupon->delete( true );
		}

		list( $id, , $response ) = $this->offline_sale( $this->claimed( 'offline10', '1.6' ) );

		$this->assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$this->assert_recorded( $id, 'offline10', array( array( '16.00', '14.40' ) ), '1.60', '0.00', '14.40' );
		$this->assertSame(
			array(
				'discount_type' => 'fixed_cart',
				'amount'        => '1.6',
			),
			$this->single_coupon( $id )->get_meta( '_wcpos_quick_discount', true )
		);
		if ( null !== $props ) {
			$this->assertSame( $usage, ( new WC_Coupon( $coupon->get_id() ) )->get_usage_count() );
		}
		$notes = implode( "\n", wp_list_pluck( wc_get_order_notes( array( 'order_id' => $id ) ), 'content' ) );
		$this->assertStringContainsString( 'offline10', $notes );
		$this->assertStringContainsString( '1.60', $notes );
		$document = $response->get_data()['document'];
		$this->assertSame( '14.40', wc_format_decimal( $document['total'], 2 ) );
		$this->assertSame( 'pos-discount', $document['coupon_lines'][0]['code'] );
	}

	public function test_claim_on_a_sale_built_offline_is_recorded_on_create(): void {
		$this->expired( 'offline10' );
		$product = $this->product( '16' );

		$response = $this->push(
			array(
				'status'       => 'pos-open',
				'line_items'   => array( $this->line( $product, '16', '14.4' ) ),
				'coupon_lines' => array( $this->claimed( 'offline10', '1.6' ) ),
			)
		);

		$this->assertSame( 201, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$id = (int) $response->get_data()['document']['id'];
		$this->assert_recorded( $id, 'offline10', array( array( '16.00', '14.40' ) ), '1.60', '0.00', '14.40' );
		$this->assertSame( 'pos-open', wc_get_order( $id )->get_status() );
		$all = array(
			'limit'  => -1,
			'return' => 'ids',
			'status' => array_merge( array_keys( wc_get_order_statuses() ), array( 'wc-checkout-draft' ) ),
		);
		$this->assertSame( array( $id ), wc_get_orders( $all ), 'no draft is left beside the recorded sale' );
	}

	/** Two tax classes, an odd split no fixed_cart or percent replay gives: the till's lines are kept. */
	public function test_mixed_tax_classes_keep_the_tills_split(): void {
		$this->rates(
			'no',
			array(
				''             => '10.0000',
				'reduced-rate' => '5.0000',
			)
		);
		$a = $this->product( '10' );
		$b = $this->product( '10', 'reduced-rate' );
		list( $id, $line_ids ) = $this->saved_cart( array( $this->line( $a, '10', '10' ), $this->line( $b, '10', '10' ) ) );
		$this->expired( 'offline' );

		$response = $this->push(
			array(
				'line_items'   => array( $this->line( $a, '10', '8.67', $line_ids[0] ), $this->line( $b, '10', '9.33', $line_ids[1] ) ),
				'coupon_lines' => array( $this->claimed( 'offline', '2', '0.16' ) ),
			),
			$id
		);

		$this->assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$this->assert_recorded( $id, 'offline', array( array( '10.00', '8.67' ), array( '10.00', '9.33' ) ), '2.00', '0.16', '19.34' );
	}

	/** Per-line rounding: 50% of 10.10 + 20.20 at 10% tax is 16.67 at the till, and on the store. */
	public function test_per_line_rounding_keeps_the_tills_total(): void {
		$this->rates( 'no', array( '' => '10.0000' ) );
		$a = $this->product( '10.10' );
		$b = $this->product( '20.20' );
		list( $id, $line_ids ) = $this->saved_cart( array( $this->line( $a, '10.10', '10.10' ), $this->line( $b, '20.20', '20.20' ) ) );
		$this->coupon( 'half', array( 'amount' => 50 ) )->delete( true );

		$response = $this->push(
			array(
				'line_items'   => array( $this->line( $a, '10.10', '5.05', $line_ids[0] ), $this->line( $b, '20.20', '10.10', $line_ids[1] ) ),
				'coupon_lines' => array( $this->claimed( 'half', '15.15', '1.51' ) ),
			),
			$id
		);

		$this->assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$this->assert_recorded( $id, 'half', array( array( '10.10', '5.05' ), array( '20.20', '10.10' ) ), '15.15', '1.51', '16.67' );
	}

	public function test_sequential_discounts_store_keeps_the_tills_lines(): void {
		update_option( 'woocommerce_calc_discounts_sequentially', 'yes' );
		$this->expired( 'offline10' );

		list( $id, , $response ) = $this->offline_sale( $this->claimed( 'offline10', '1.6' ) );

		$this->assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$this->assert_recorded( $id, 'offline10', array( array( '16.00', '14.40' ) ), '1.60', '0.00', '14.40' );
	}

	/** A tax-inclusive store: 12.00 off 120.00 gross, served as 10.00 discount + 2.00 discount tax. */
	public function test_tax_inclusive_store_keeps_the_tills_total(): void {
		$this->rates( 'yes', array( '' => '20.0000' ) );
		$this->expired( 'offline12', array( 'discount_type' => 'fixed_cart', 'amount' => 12 ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
		$product = $this->product( '120' );
		list( $id, $line_ids ) = $this->saved_cart( array( $this->line( $product, '100', '100' ) ) );

		$response = $this->push(
			array(
				'line_items'   => array( $this->line( $product, '100', '90', $line_ids[0] ) ),
				'coupon_lines' => array( $this->claimed( 'offline12', '10', '2' ) ),
			),
			$id
		);

		$this->assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$item = $this->assert_recorded( $id, 'offline12', array( array( '100.00', '90.00' ) ), '10.00', '2.00', '108.00' );
		$this->assertSame( '12', $item->get_meta( '_wcpos_quick_discount', true )['amount'] );
		$this->assertSame( '18.00', wc_format_decimal( wc_get_order( $id )->get_total_tax(), 2 ) );
	}

	public function test_line_removed_in_the_same_push_is_not_counted(): void {
		$this->expired( 'offline10' );
		$product = $this->product( '16' );
		$other   = $this->product( '10' );
		list( $id, $line_ids ) = $this->saved_cart( array( $this->line( $product, '16', '16' ), $this->line( $other, '10', '10' ) ) );

		$response = $this->push(
			array(
				'line_items'   => array( $this->line( $product, '16', '14.4', $line_ids[0] ), array( 'product_id' => null ) + $this->line( $other, '10', '10', $line_ids[1] ) ),
				'coupon_lines' => array( $this->claimed( 'offline10', '1.6' ) ),
			),
			$id
		);

		$this->assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$this->assert_recorded( $id, 'offline10', array( array( '16.00', '14.40' ) ), '1.60', '0.00', '14.40' );
	}

	/** A claimed coupon the store accepts applies as the real coupon and counts its use. */
	public function test_claimed_valid_coupon_applies_as_the_real_coupon(): void {
		$coupon = $this->coupon( 'valid10' );

		list( $id, , $response ) = $this->offline_sale( $this->claimed( 'valid10', '1.6' ) );

		$this->assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$item = $this->single_coupon( $id );
		$this->assertSame( 'valid10', $item->get_code() );
		$this->assertSame( '', $item->get_meta( '_wcpos_refused_coupon', true ) );
		$this->assertSame( '14.40', wc_format_decimal( wc_get_order( $id )->get_total(), 2 ) );
		wc_get_order( $id )->update_status( 'completed' );
		$this->assertSame( 1, ( new WC_Coupon( $coupon->get_id() ) )->get_usage_count() );
	}

	public function test_unclaimed_refused_coupon_is_still_refused(): void {
		$this->expired( 'offline10' );

		list( $id, , $response ) = $this->offline_sale( $this->claimed( 'offline10', '1.6', '0', false ) );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'woocommerce_rest_invalid_coupon', $response->get_data()['code'] );
		$this->assertCount( 0, wc_get_order( $id )->get_coupons() );
	}

	public static function out_of_bounds(): array {
		return array(
			'claim larger than the lines'      => array( '16', '14.4', '2.6' ),
			'claim smaller than the lines'     => array( '16', '14.4', '1' ),
			'line total above its subtotal'    => array( '16', '17.6', '-1.6' ),
			'negative line total'              => array( '16', '-1', '17' ),
			'negative discount tax'            => array( '16', '14.4', '1.6', '-0.5' ),
			'discount tax the lines do not owe' => array( '16', '14.4', '1.6', '0.5' ),
			'exponent discount'                 => array( '16', '14.4', '1.6e0' ),
			'exponent discount tax'             => array( '16', '14.4', '1.6', '0e0' ),
			'20-digit integer discount'         => array( '16', '14.4', '12345678901234567890' ),
			'20-digit integer discount tax'     => array( '16', '14.4', '1.6', '12345678901234567890' ),
			'2^62 discount, scaled to 0'        => array( '16', '16', '4611686018427387904' ),
			'2^62 discount tax, scaled to 0'    => array( '16', '14.4', '1.6', '4611686018427387904' ),
			'400-digit discount'                => array( '16', '14.4', '1' . str_repeat( '0', 399 ) ),
			'oversized discount tax'            => array( '16', '14.4', '1.6', '1' . str_repeat( '0', 399 ) ),
		);
	}

	/** @dataProvider out_of_bounds */
	public function test_claim_out_of_bounds_keeps_todays_refusal( string $subtotal, string $total, string $discount, string $discount_tax = '0' ): void {
		$this->expired( 'offline10' );
		$product = $this->product( '16' );
		list( $id, $line_ids ) = $this->saved_cart( array( $this->line( $product, '16', '16' ) ) );

		$response = $this->push(
			array(
				'line_items'   => array( $this->line( $product, $subtotal, $total, $line_ids[0] ) ),
				'coupon_lines' => array( $this->claimed( 'offline10', $discount, $discount_tax ) ),
			),
			$id
		);

		$this->assertSame( 400, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$this->assertSame( 'woocommerce_rest_invalid_coupon', $response->get_data()['code'] );
		$this->assertCount( 0, wc_get_order( $id )->get_coupons() );
	}

	/** A zero claim records nothing: a 0 fixed_cart intent is one the write path itself refuses. */
	public function test_zero_claim_keeps_todays_refusal(): void {
		$this->expired( 'offline10' );
		$product = $this->product( '16' );
		list( $id, $line_ids ) = $this->saved_cart( array( $this->line( $product, '16', '16' ) ) );
		$response = $this->push(
			array(
				'line_items'   => array( $this->line( $product, '16', '16', $line_ids[0] ) ),
				'coupon_lines' => array( $this->claimed( 'offline10', '0' ) ),
			),
			$id
		);

		$this->assertSame( 400, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$this->assertCount( 0, wc_get_order( $id )->get_coupons() );
	}

	public static function unusable_uuids(): array {
		return array(
			'no uuid'               => array( false ),
			'one uuid on two claims' => array( true ),
		);
	}

	/**
	 * A recorded row keeps the claim's uuid so an exact re-push finds it: a claim without a uuid of its own is not recorded.
	 *
	 * @dataProvider unusable_uuids
	 */
	public function test_claim_without_its_own_uuid_keeps_todays_refusal( bool $shared ): void {
		$this->expired( 'offline-a' );
		$this->expired( 'offline-b' );
		$product = $this->product( '20' );
		list( $id, $line_ids ) = $this->saved_cart( array( $this->line( $product, '20', '20' ) ) );
		$claims = array( $this->claimed( 'offline-a', '1' ), $this->claimed( 'offline-b', '2' ) );
		if ( ! $shared ) {
			$claims = array( array( 'meta_data' => array_slice( $claims[0]['meta_data'], 1 ) ) + $claims[0], $claims[1] );
		}

		$response = $this->push(
			array(
				'line_items'   => array( $this->line( $product, '20', $shared ? '17' : '19', $line_ids[0] ) ),
				'coupon_lines' => $shared ? $claims : array( $claims[0] ),
			),
			$id
		);

		$this->assertSame( 400, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$this->assertCount( 0, wc_get_order( $id )->get_coupons() );
	}

	/** An amount within the digit bound but past the integer range once scaled to minor units is refused before scaling. */
	public function test_claim_that_overflows_minor_units_keeps_todays_refusal(): void {
		update_option( 'woocommerce_price_num_decimals', 8 );
		$this->expired( 'offline10' );
		$product = $this->product( '16' );
		list( $id, $line_ids ) = $this->saved_cart( array( $this->line( $product, '16', '16' ) ) );

		$response = $this->push(
			array(
				'line_items'   => array( $this->line( $product, '16', '16', $line_ids[0] ) ),
				'coupon_lines' => array( $this->claimed( 'offline10', '0.00000001', '999999999999.99999999' ) ),
			),
			$id
		);
		update_option( 'woocommerce_price_num_decimals', 2 );

		$this->assertSame( 400, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$this->assertCount( 0, wc_get_order( $id )->get_coupons() );
	}

	/** A refused claim beside another coupon change is not recorded in this slice. */
	public function test_refused_claim_beside_a_new_valid_coupon_keeps_todays_refusal(): void {
		$this->expired( 'offline10' );
		$this->coupon( 'valid5', array( 'amount' => 5 ) );
		$product = $this->product( '20' );
		list( $id, $line_ids ) = $this->saved_cart( array( $this->line( $product, '20', '20' ) ) );
		$response = $this->push(
			array(
				'line_items'   => array( $this->line( $product, '20', '17', $line_ids[0] ) ),
				'coupon_lines' => array( array( 'code' => 'valid5' ), $this->claimed( 'offline10', '2' ) ),
			),
			$id
		);

		$this->assertSame( 400, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$this->assertCount( 0, wc_get_order( $id )->get_coupons() );
	}

	public function test_repush_of_the_recorded_claim_records_once(): void {
		$this->expired( 'offline10' );
		list( $id, $payload, $first ) = $this->offline_sale( $this->claimed( 'offline10', '1.6' ) );
		$this->assertSame( 200, $first->get_status(), wp_json_encode( $first->get_data() ) );
		$item_id = $this->single_coupon( $id )->get_id();

		$again = $this->push( $payload, $id );

		$this->assertSame( 200, $again->get_status(), wp_json_encode( $again->get_data() ) );
		$item = $this->assert_recorded( $id, 'offline10', array( array( '16.00', '14.40' ) ), '1.60', '0.00', '14.40' );
		$this->assertSame( $item_id, $item->get_id() );
		$notes = wp_list_pluck( wc_get_order_notes( array( 'order_id' => $id ) ), 'content' );
		$this->assertCount( 1, preg_grep( '/offline10/', $notes ) );
	}

	/** The recorded row is a manual discount: a later coupon-set edit echoing it does not 400 on an unknown code. */
	public function test_later_coupon_edit_echoing_the_recorded_row_is_accepted(): void {
		$this->expired( 'offline10' );
		$this->coupon( 'valid5', array( 'amount' => 5 ) );
		list( $id, $payload, $first ) = $this->offline_sale( $this->claimed( 'offline10', '1.6' ) );
		$this->assertSame( 200, $first->get_status(), wp_json_encode( $first->get_data() ) );

		$payload['coupon_lines'] = array( $first->get_data()['document']['coupon_lines'][0], array( 'code' => 'valid5' ) );
		$again                   = $this->push( $payload, $id );

		$this->assertSame( 200, $again->get_status(), wp_json_encode( $again->get_data() ) );
		$codes = wc_get_order( $id )->get_coupon_codes();
		sort( $codes );
		$this->assertSame( array( 'pos-discount', 'valid5' ), $codes );
		$this->assertSame( 0, ( new WC_Coupon( 'offline10' ) )->get_usage_count() );
	}

	/** The recorded row as the till echoes it from the ack, carrying a refusal name of its own the store must not take. */
	private function recorded_echo( WP_REST_Response $response ): array {
		$echo = null;
		foreach ( $response->get_data()['document']['coupon_lines'] as $line ) {
			$echo = 'pos-discount' === $line['code'] ? $line : $echo;
		}
		$this->assertIsArray( $echo );
		$echo['meta_data']   = array_values(
			array_filter(
				$echo['meta_data'] ?? array(),
				static function ( $entry ) {
					return '_wcpos_refused_coupon' !== ( $entry['key'] ?? null );
				}
			)
		);
		$echo['meta_data'][] = array(
			'key'   => '_wcpos_refused_coupon',
			'value' => array(
				'code'   => 'forged',
				'reason' => 'Not the store.',
			),
		);
		return $echo;
	}

	private function assert_named( int $id, string $uuid = self::UUID ): void {
		$named = array();
		foreach ( wc_get_order( $id )->get_coupons() as $item ) {
			if ( 'pos-discount' === $item->get_code() ) {
				$named[] = array( $item->get_meta( '_wcpos_refused_coupon', true )['code'] ?? null, $item->get_meta( '_woocommerce_pos_uuid', true ) );
			}
		}
		$this->assertSame( array( array( 'offline10', $uuid ) ), $named );
	}

	public static function coupon_set_changes(): array {
		return array(
			'another coupon added'          => array( 'added' ),
			'another coupon removed'        => array( 'removed' ),
			'unchanged re-push'             => array( 'unchanged' ),
			're-push among other coupons'   => array( 'among others' ),
			'unacked claim beside a coupon' => array( 'unacked claim' ),
			'wcpos/v1 coupon-set edit'      => array( 'v1 edit' ),
		);
	}

	/**
	 * A later push that changes the coupon set re-applies it (wc/v3 removes every coupon item and adds new ones by code):
	 * the recorded row keeps the store's name and its uuid, never a name the till posts. The legacy wcpos/v1 update does the same.
	 *
	 * @dataProvider coupon_set_changes
	 */
	public function test_recorded_row_keeps_its_name_and_uuid_across_a_coupon_set_change( string $change ): void {
		$this->expired( 'offline10' );
		$this->coupon( 'valid5', array( 'amount' => 5 ) );
		list( $id, $payload, $first ) = $this->offline_sale( $this->claimed( 'offline10', '1.6' ) );
		$this->assertSame( 200, $first->get_status(), wp_json_encode( $first->get_data() ) );

		$payload['coupon_lines'] = 'unacked claim' === $change ? array( $this->claimed( 'offline10', '1.6' ), array( 'code' => 'valid5' ) )
			: array_merge( array( $this->recorded_echo( $first ) ), 'unchanged' === $change ? array() : array( array( 'code' => 'valid5' ) ) );
		if ( 'v1 edit' === $change ) {
			$request = $this->wp_rest_patch_request( '/wcpos/v1/orders/' . $id );
			$request->set_body_params( array( 'coupon_lines' => $payload['coupon_lines'] ) );
			$again = $this->server->dispatch( $request );
		} else {
			$again = $this->push( $payload, $id, 'wcpos/v2' );
		}
		$this->assertSame( 200, $again->get_status(), wp_json_encode( $again->get_data() ) );
		if ( in_array( $change, array( 'removed', 'among others' ), true ) ) {
			$payload['coupon_lines'] = $again->get_data()['document']['coupon_lines'];
			if ( 'removed' === $change ) {
				$payload['coupon_lines'] = array( $this->recorded_echo( $again ) );
			}
			$again = $this->push( $payload, $id );
			$this->assertSame( 200, $again->get_status(), wp_json_encode( $again->get_data() ) );
		}

		$codes = wc_get_order( $id )->get_coupon_codes();
		sort( $codes );
		$this->assertSame( in_array( $change, array( 'removed', 'unchanged' ), true ) ? array( 'pos-discount' ) : array( 'pos-discount', 'valid5' ), $codes );
		$this->assert_named( $id );
	}

	public static function not_the_recorded_row(): array {
		return array(
			'its uuid posted on another coupon too' => array( 'shared uuid' ),
			'a store coupon took its code (v1)'     => array( 'store coupon' ),
		);
	}

	/**
	 * The name goes back only on the recorded row itself: never through a uuid two posted lines share, never onto a store coupon.
	 *
	 * @dataProvider not_the_recorded_row
	 */
	public function test_name_is_not_put_on_a_row_that_is_not_the_recorded_one( string $case ): void {
		$this->expired( 'offline10' );
		$this->coupon( 'valid5', array( 'amount' => 5 ) );
		list( $id, $payload, $first ) = $this->offline_sale( $this->claimed( 'offline10', '1.6' ) );
		$this->assertSame( 200, $first->get_status(), wp_json_encode( $first->get_data() ) );
		$echo = $this->recorded_echo( $first );

		if ( 'shared uuid' === $case ) {
			$payload['coupon_lines'] = array( $echo, $this->claimed( 'valid5', '0', '0', false ) );
			$again                   = $this->push( $payload, $id, 'wcpos/v2' );
		} else {
			$this->coupon( 'pos-discount', array( 'discount_type' => 'fixed_cart', 'amount' => 2 ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
			$echo['meta_data'] = array_values(
				array_filter(
					$echo['meta_data'],
					static function ( $entry ) {
						return '_wcpos_quick_discount' !== ( $entry['key'] ?? null );
					}
				)
			);
			$request           = $this->wp_rest_patch_request( '/wcpos/v1/orders/' . $id );
			$request->set_body_params( array( 'coupon_lines' => array( $echo, array( 'code' => 'valid5' ) ) ) );
			$again = $this->server->dispatch( $request );
		}

		$this->assertSame( 200, $again->get_status(), wp_json_encode( $again->get_data() ) );
		$codes = array();
		foreach ( wc_get_order( $id )->get_coupons() as $item ) {
			$codes[] = $item->get_code();
			$this->assertSame( '', $item->get_meta( '_wcpos_refused_coupon', true ), $item->get_code() );
		}
		sort( $codes );
		$this->assertSame( array( 'pos-discount', 'valid5' ), $codes );
	}

	/** The cashier removes the recorded discount: it and its name are gone. */
	public function test_removed_recorded_discount_stays_removed(): void {
		$this->expired( 'offline10' );
		list( $id, $payload, $first ) = $this->offline_sale( $this->claimed( 'offline10', '1.6' ) );
		$this->assertSame( 200, $first->get_status(), wp_json_encode( $first->get_data() ) );
		$echo = $this->recorded_echo( $first );

		$payload['line_items'][0]['total'] = '16';
		$payload['coupon_lines']           = array(
			array(
				'id'   => $echo['id'],
				'code' => null,
			),
		);
		$removed                           = $this->push( $payload, $id );
		$this->assertSame( 200, $removed->get_status(), wp_json_encode( $removed->get_data() ) );
		$this->assertSame( array(), wc_get_order( $id )->get_coupons() );
		$this->assertSame( '16.00', wc_format_decimal( wc_get_order( $id )->get_total(), 2 ) );
	}

	public static function lanes(): array {
		return array(
			'wcpos/v2 push'   => array( 'wcpos/v2' ),
			'wcpos/v1 update' => array( 'wcpos/v1' ),
		);
	}

	/**
	 * Removed and a new manual discount under the same code and amount, in one push: the new row carries its own uuid and no name.
	 *
	 * @dataProvider lanes
	 */
	public function test_new_discount_under_a_removed_recorded_code_is_not_named( string $lane ): void {
		$this->expired( 'offline10' );
		list( $id, $payload, $first ) = $this->offline_sale( $this->claimed( 'offline10', '1.6' ) );
		$this->assertSame( 200, $first->get_status(), wp_json_encode( $first->get_data() ) );

		$payload['coupon_lines'] = array(
			array(
				'id'   => $this->single_coupon( $id )->get_id(),
				'code' => null,
			),
			array(
				'code'      => 'pos-discount',
				'meta_data' => array(
					array(
						'key'   => '_woocommerce_pos_uuid',
						'value' => '8d2e3f40-5b6c-4d7e-9f80-91a2b3c4d5e6',
					),
					array(
						'key'   => '_wcpos_quick_discount',
						'value' => array(
							'discount_type' => 'fixed_cart',
							'amount'        => '1.6',
						),
					),
				),
			),
		);
		if ( 'wcpos/v1' === $lane ) {
			$request = $this->wp_rest_patch_request( '/wcpos/v1/orders/' . $id );
			$request->set_body_params( array( 'coupon_lines' => $payload['coupon_lines'] ) );
			$again = $this->server->dispatch( $request );
		} else {
			$again = $this->push( $payload, $id );
		}

		$this->assertSame( 200, $again->get_status(), wp_json_encode( $again->get_data() ) );
		$item = $this->single_coupon( $id );
		$this->assertSame( 'pos-discount', $item->get_code() );
		$this->assertSame( '', $item->get_meta( '_wcpos_refused_coupon', true ) );
		$this->assertNotSame( self::UUID, $item->get_meta( '_woocommerce_pos_uuid', true ) );
		if ( 'wcpos/v2' === $lane ) { // The v1 lane mints a re-applied coupon line's uuid on its next read.
			$this->assertSame( '8d2e3f40-5b6c-4d7e-9f80-91a2b3c4d5e6', $item->get_meta( '_woocommerce_pos_uuid', true ) );
		}
	}

	/**
	 * A completed sale reopened with a line edit re-spreads the recorded discount over the new lines: its name stays.
	 * The sale has no money taken (a paid one is refunded, not reopened).
	 */
	public function test_reopen_and_edit_that_re_spreads_keeps_the_name(): void {
		$this->expired( 'offline10' );
		list( $id, $payload, $first ) = $this->offline_sale( $this->claimed( 'offline10', '1.6' ) );
		$this->assertSame( 200, $first->get_status(), wp_json_encode( $first->get_data() ) );
		wc_get_order( $id )->update_status( 'completed' );
		$order = wc_get_order( $id );
		$order->set_date_paid( null );
		$order->save();

		$payload['status']                    = 'pos-open';
		$payload['line_items'][0]['quantity'] = 2;
		$payload['line_items'][0]['subtotal'] = '32';
		$payload['line_items'][0]['total']    = '32';
		$payload['coupon_lines']              = array( $this->recorded_echo( $first ) );
		$again                                = $this->push( $payload, $id );

		$this->assertSame( 200, $again->get_status(), wp_json_encode( $again->get_data() ) );
		$order = wc_get_order( $id );
		$this->assertSame( 'pos-open', $order->get_status() );
		$this->assertSame( '30.40', wc_format_decimal( $order->get_total(), 2 ) );
		$this->assert_named( $id );
	}

	/** A claim naming a recorded code with another amount is not the recorded row: it keeps today's refusal. */
	public function test_changed_claim_of_a_recorded_code_is_not_mapped_to_the_row(): void {
		$this->expired( 'offline10' );
		list( $id, $payload, $first ) = $this->offline_sale( $this->claimed( 'offline10', '1.6' ) );
		$this->assertSame( 200, $first->get_status(), wp_json_encode( $first->get_data() ) );

		$payload['line_items'][0]['total'] = '13.4';
		$payload['coupon_lines']           = array( $this->claimed( 'offline10', '2.6' ) );
		$again                             = $this->push( $payload, $id );

		$this->assertSame( 400, $again->get_status(), wp_json_encode( $again->get_data() ) );
		$item = $this->single_coupon( $id );
		$this->assertSame( 'pos-discount', $item->get_code() );
		$this->assertSame( '1.60', wc_format_decimal( $item->get_discount(), 2 ) );
	}

	/** At 8 price decimals 184467440738.09551616 wraps to 0.99999744 in minor units: that changed claim is not the recorded row. */
	public function test_oversized_claim_that_wraps_to_a_recorded_amount_is_not_mapped_to_the_row(): void {
		update_option( 'woocommerce_price_num_decimals', 8 );
		$this->expired( 'offline10' );
		$product = $this->product( '16' );
		list( $id, $line_ids ) = $this->saved_cart( array( $this->line( $product, '16', '16' ) ) );
		$payload = array(
			'line_items'   => array( $this->line( $product, '16', '15.00000256', $line_ids[0] ) ),
			'coupon_lines' => array( $this->claimed( 'offline10', '0.99999744' ) ),
		);
		$first   = $this->push( $payload, $id );
		$this->assertSame( 200, $first->get_status(), wp_json_encode( $first->get_data() ) );

		$payload['coupon_lines'] = array( $this->claimed( 'offline10', '184467440738.09551616' ) );
		$again                   = $this->push( $payload, $id );
		update_option( 'woocommerce_price_num_decimals', 2 );

		$this->assertSame( 400, $again->get_status(), wp_json_encode( $again->get_data() ) );
		$item = $this->single_coupon( $id );
		$this->assertSame( 'pos-discount', $item->get_code() );
		$this->assertSame( '0.99999744', wc_format_decimal( $item->get_discount(), 8 ) );
	}

	/** The note naming the refused code is written only once the row it describes is saved. */
	public function test_note_is_written_after_the_row_is_saved(): void {
		$this->expired( 'offline10' );
		$rows_at_note = array();
		$spy          = static function ( $data, $args ) use ( &$rows_at_note ) {
			if ( false !== strpos( (string) ( $data['comment_content'] ?? '' ), 'offline10' ) ) {
				$rows_at_note[] = count( wc_get_order( $args['order_id'] )->get_coupons() );
			}
			return $data;
		};
		add_filter( 'woocommerce_new_order_note_data', $spy, 10, 2 );
		try {
			list( , , $response ) = $this->offline_sale( $this->claimed( 'offline10', '1.6' ) );
		} finally {
			remove_filter( 'woocommerce_new_order_note_data', $spy, 10 );
		}

		$this->assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$this->assertSame( array( 1 ), $rows_at_note );
	}

	/** Admin recalculate, completion and a partial refund keep the recorded discount and total. */
	public function test_recorded_discount_survives_recalculate_completion_and_refund(): void {
		$this->rates( 'no', array( '' => '10.0000' ) );
		$coupon  = $this->expired( 'offline10' );
		$product = $this->product( '16' );
		list( $id, $line_ids ) = $this->saved_cart( array( $this->line( $product, '16', '16' ) ) );
		$response = $this->push(
			array(
				'line_items'   => array( $this->line( $product, '16', '14.4', $line_ids[0] ) ),
				'coupon_lines' => array( $this->claimed( 'offline10', '1.6', '0.16' ) ),
			),
			$id
		);
		$this->assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );

		$order = wc_get_order( $id );
		$order->calculate_taxes();
		$order->calculate_totals( false );
		$this->assert_recorded( $id, 'offline10', array( array( '16.00', '14.40' ) ), '1.60', '0.16', '15.84' );

		wc_get_order( $id )->update_status( 'completed' );
		$this->assert_recorded( $id, 'offline10', array( array( '16.00', '14.40' ) ), '1.60', '0.16', '15.84' );
		$this->assertSame( 0, ( new WC_Coupon( $coupon->get_id() ) )->get_usage_count() );

		$refund = wc_create_refund(
			array(
				'order_id' => $id,
				'amount'   => '5.00',
			)
		);
		$this->assertNotWPError( $refund );
		$this->assert_recorded( $id, 'offline10', array( array( '16.00', '14.40' ) ), '1.60', '0.16', '15.84' );
		$this->assertSame( '10.84', wc_format_decimal( wc_get_order( $id )->get_remaining_refund_amount(), 2 ) );
	}

	/** The store's name for a refused coupon is server meta: a till-posted one is not stored, on either lane. */
	public function test_posted_refusal_name_is_not_stored(): void {
		$product = $this->product( '16' );
		$forged  = array(
			'key'   => '_wcpos_refused_coupon',
			'value' => array(
				'code'   => 'forged',
				'reason' => 'Not the store.',
			),
		);
		$line    = $this->line( $product, '16', '14.4' ) + array( 'meta_data' => array( $forged ) );
		$quick   = array(
			'code'      => 'till-discount',
			'meta_data' => array(
				array(
					'key'   => '_wcpos_quick_discount',
					'value' => array(
						'discount_type' => 'fixed_cart',
						'amount'        => '1.6',
					),
				),
				$forged,
			),
		);

		$response = $this->push(
			array(
				'status'       => 'pos-open',
				'line_items'   => array( $line ),
				'coupon_lines' => array( $quick ),
			),
			0,
			'wcpos/v2'
		);

		$this->assertSame( 201, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$order = wc_get_order( (int) $response->get_data()['document']['id'] );
		foreach ( $order->get_items( array( 'line_item', 'coupon' ) ) as $item ) {
			$this->assertSame( '', $item->get_meta( '_wcpos_refused_coupon', true ), $item->get_type() );
		}
		$this->assertSame( 'till-discount', $this->single_coupon( $order->get_id() )->get_code() );

		// The legacy wcpos/v1 lane, create and update, strips it too.
		$forged  = array( $forged );
		$request = $this->wp_rest_post_request( '/wcpos/v1/orders' );
		$request->set_body_params(
			array(
				'line_items' => array( $this->line( $product, '16', '16' ) + array( 'meta_data' => $forged ) ),
			)
		);
		$created = $this->server->dispatch( $request );
		$this->assertSame( 201, $created->get_status(), wp_json_encode( $created->get_data() ) );
		$id      = (int) $created->get_data()['id'];
		$item_id = (int) $created->get_data()['line_items'][0]['id'];

		$request = $this->wp_rest_patch_request( '/wcpos/v1/orders/' . $id );
		$request->set_body_params(
			array(
				'line_items' => array( array( 'id' => $item_id, 'meta_data' => $forged ) ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
			)
		);
		$updated = $this->server->dispatch( $request );
		$this->assertSame( 200, $updated->get_status(), wp_json_encode( $updated->get_data() ) );

		foreach ( wc_get_order( $id )->get_items() as $item ) {
			$this->assertSame( '', $item->get_meta( '_wcpos_refused_coupon', true ) );
		}
	}

	/** GB rates by tax class. */
	private function rates( string $inclusive, array $rates ): void {
		update_option( 'woocommerce_calc_taxes', 'yes' );
		update_option( 'woocommerce_prices_include_tax', $inclusive );
		update_option( 'woocommerce_tax_based_on', 'base' );
		update_option( 'woocommerce_default_country', 'GB' );
		foreach ( $rates as $class => $rate ) {
			TaxHelper::create_tax_rate(
				array(
					'country'  => 'GB',
					'rate'     => $rate,
					'name'     => 'VAT',
					'priority' => 1,
					'compound' => false,
					'shipping' => true,
					'class'    => $class,
				)
			);
		}
	}
}
