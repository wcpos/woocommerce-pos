<?php
/**
 * Route-dispatch pins for a coupon the till honoured with cash taken offline and the store refuses.
 *
 * Owner ruling 2026-12-11 (option A): "Keep the discount, name it." A cart saved online without the
 * coupon, the coupon added offline, cash taken offline, the store refuses the coupon on sync. The till
 * marks such a coupon line `_wcpos_taken_offline`; on UPDATE a claimed line the store refuses becomes a
 * quick discount (fixed_cart, the till's amount) whose item names the refused code. Nothing changes for
 * a push without the claim, or for a claim on create.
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
	private const REC = '6a0c0f1e-2b3c-4d5e-8f60-7182930a4b5c';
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
		return array(
			'code'         => $code,
			'discount'     => $discount,
			'discount_tax' => $discount_tax,
			'meta_data'    => $claim ? array(
				array(
					'key'   => '_wcpos_taken_offline',
					'value' => true,
				),
			) : array(),
		);
	}

	private function order_revision( int $id ): string {
		$request = new WP_REST_Request( 'GET', '/wc/v3/orders/' . $id );
		$request->set_param( 'dp', '6' );
		$data = Meta_Normalizer::normalize( rest_do_request( $request )->get_data() );
		return Order_Serializer::canonical_revision( Order_Serializer::add_pos_links( $data, wc_get_order( $id ) ) );
	}

	private function push( array $payload, int $id = 0 ): WP_REST_Response {
		$payload['meta_data'] = array(
			array(
				'key'   => '_woocommerce_pos_uuid',
				'value' => self::REC,
			),
		);
		$request = $this->wp_rest_post_request( '/wcpos/v2/push/orders' );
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

	/** The $16 cap of the live repro (order 371538) with a $1.60 coupon taken offline. */
	private function offline_sale( array $coupon_lines ): array {
		$product = $this->product( '16' );
		list( $id, $line_ids ) = $this->saved_cart( array( $this->line( $product, '16', '16' ) ) );
		$payload = array(
			'line_items'   => array( $this->line( $product, '16', '14.4', $line_ids[0] ) ),
			'coupon_lines' => $coupon_lines,
		);
		return array( $id, $payload, $this->push( $payload, $id ) );
	}

	private function single_coupon( int $id ): WC_Order_Item_Coupon {
		$items = array_values( wc_get_order( $id )->get_coupons() );
		$this->assertCount( 1, $items );
		return $items[0];
	}

	private function assert_named_discount( int $id, string $refused, string $type, string $amount, string $discount, string $total ): WC_Order_Item_Coupon {
		$item = $this->single_coupon( $id );
		$this->assertSame( 'pos-discount', $item->get_code() );
		$this->assertSame(
			array(
				'discount_type' => $type,
				'amount'        => $amount,
			),
			$item->get_meta( '_wcpos_quick_discount', true )
		);
		$named = $item->get_meta( '_wcpos_refused_coupon', true );
		$this->assertIsArray( $named );
		$this->assertSame( $refused, $named['code'] );
		$this->assertIsString( $named['reason'] );
		$this->assertNotSame( '', $named['reason'] );
		$this->assertSame( $discount, wc_format_decimal( $item->get_discount(), 2 ) );
		$this->assertSame( $total, wc_format_decimal( wc_get_order( $id )->get_total(), 2 ) );
		return $item;
	}

	public static function refusals(): array {
		return array(
			'expired percent'    => array( 'expired' ),
			'expired fixed cart' => array( 'expired_fixed' ),
			'usage limited'      => array( 'usage' ),
			'deleted'            => array( 'deleted' ),
		);
	}

	/**
	 * A percent coupon replays at its percent; a fixed_cart or deleted one at the till's amount.
	 *
	 * @dataProvider refusals
	 */
	public function test_claimed_refused_coupon_becomes_a_named_manual_discount( string $kind ): void {
		$props = array(
			'expired'       => array( 'date_expires' => time() - DAY_IN_SECONDS ),
			'expired_fixed' => array(
				'discount_type' => 'fixed_cart',
				'amount'        => 1.6,
				'date_expires'  => time() - DAY_IN_SECONDS,
			),
			'usage'         => array(
				'usage_limit' => 1,
				'usage_count' => 1,
			),
			'deleted'       => array(),
		);
		$coupon = $this->coupon( 'offline10', $props[ $kind ] );
		if ( 'deleted' === $kind ) {
			$coupon->delete( true );
		}

		list( $id, , $response ) = $this->offline_sale( array( $this->claimed( 'offline10', '1.6' ) ) );

		$this->assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$percent = in_array( $kind, array( 'expired', 'usage' ), true );
		$this->assert_named_discount( $id, 'offline10', $percent ? 'percent' : 'fixed_cart', $percent ? '10' : '1.6', '1.60', '14.40' );
		if ( 'deleted' !== $kind ) {
			$this->assertSame( 'usage' === $kind ? 1 : 0, ( new WC_Coupon( $coupon->get_id() ) )->get_usage_count() );
		}
		$this->assertSame( 0, wc_get_coupon_id_by_code( 'pos-discount' ) );
	}

	/** The merchant raised the percent after the till synced: 20% no longer gives the till's 1.60. */
	public function test_claimed_refused_percent_changed_since_sync_keeps_todays_refusal(): void {
		$this->coupon(
			'offline10',
			array(
				'amount'       => 20,
				'date_expires' => time() - DAY_IN_SECONDS,
			)
		);

		list( $id, , $response ) = $this->offline_sale( array( $this->claimed( 'offline10', '1.6' ) ) );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'woocommerce_rest_invalid_coupon', $response->get_data()['code'] );
		$this->assertCount( 0, wc_get_order( $id )->get_coupons() );
	}

	public function test_unclaimed_refused_coupon_is_still_refused(): void {
		$this->coupon( 'offline10', array( 'date_expires' => time() - DAY_IN_SECONDS ) );

		list( $id, , $response ) = $this->offline_sale( array( $this->claimed( 'offline10', '1.6', '0', false ) ) );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'woocommerce_rest_invalid_coupon', $response->get_data()['code'] );
		$this->assertCount( 0, wc_get_order( $id )->get_coupons() );
	}

	/** The create keeps today's refusal; the draft wc/v3 left is removed (ruled 2026-12-22, #3120). */
	public function test_claim_on_create_is_ignored_and_keeps_todays_refusal(): void {
		$this->coupon( 'offline10', array( 'date_expires' => time() - DAY_IN_SECONDS ) );
		$product = $this->product( '16' );

		$response = $this->push(
			array(
				'status'       => 'pos-open',
				'line_items'   => array( $this->line( $product, '16', '14.4' ) ),
				'coupon_lines' => array( $this->claimed( 'offline10', '1.6' ) ),
			)
		);

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'woocommerce_rest_invalid_coupon', $response->get_data()['code'] );
		$this->assertFalse( wc_get_order( (int) $response->get_data()['data']['new_draft_order_id'] ) );
	}

	public function test_claimed_valid_coupon_applies_as_the_real_coupon(): void {
		$this->coupon( 'valid10' );

		list( $id, , $response ) = $this->offline_sale( array( $this->claimed( 'valid10', '1.6' ) ) );

		$this->assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$item = $this->single_coupon( $id );
		$this->assertSame( 'valid10', $item->get_code() );
		$this->assertSame( '', $item->get_meta( '_wcpos_quick_discount', true ) );
		$this->assertSame( '', $item->get_meta( '_wcpos_refused_coupon', true ) );
		$this->assertSame( '14.40', wc_format_decimal( wc_get_order( $id )->get_total(), 2 ) );
	}

	public function test_valid_coupon_applies_and_refused_one_converts_beside_it(): void {
		$this->coupon( 'valid10' );
		$this->coupon( 'offline10', array( 'date_expires' => time() - DAY_IN_SECONDS ) );
		$product = $this->product( '16' );
		list( $id, $line_ids ) = $this->saved_cart( array( $this->line( $product, '16', '16' ) ) );

		$response = $this->push(
			array(
				'line_items'   => array( $this->line( $product, '16', '12.8', $line_ids[0] ) ),
				'coupon_lines' => array( $this->claimed( 'valid10', '1.6' ), $this->claimed( 'offline10', '1.6' ) ),
			),
			$id
		);

		$this->assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$codes = array_map(
			static function ( $item ) {
				return $item->get_code();
			},
			array_values( wc_get_order( $id )->get_coupons() )
		);
		sort( $codes );
		$this->assertSame( array( 'pos-discount', 'valid10' ), $codes );
		$this->assertSame( '12.80', wc_format_decimal( wc_get_order( $id )->get_total(), 2 ) );
	}

	public function test_repush_of_the_claim_is_a_no_op(): void {
		$this->coupon( 'offline10', array( 'date_expires' => time() - DAY_IN_SECONDS ) );
		list( $id, $payload, $first ) = $this->offline_sale( array( $this->claimed( 'offline10', '1.6' ) ) );
		$this->assertSame( 200, $first->get_status(), wp_json_encode( $first->get_data() ) );
		$item_id = $this->single_coupon( $id )->get_id();

		$again = $this->push( $payload, $id );

		$this->assertSame( 200, $again->get_status(), wp_json_encode( $again->get_data() ) );
		$item = $this->assert_named_discount( $id, 'offline10', 'percent', '10', '1.60', '14.40' );
		$this->assertSame( $item_id, $item->get_id() );
	}

	public static function expired_or_deleted(): array {
		return array(
			'expired' => array( false ),
			'deleted' => array( true ),
		);
	}

	/**
	 * One tax rate: a deleted coupon converts there too.
	 *
	 * @dataProvider expired_or_deleted
	 */
	public function test_tax_inclusive_store_keeps_the_tills_total( bool $deleted ): void {
		$this->inclusive_vat();
		$coupon = $this->coupon(
			'offline12',
			array(
				'discount_type' => 'fixed_cart',
				'amount'        => 12,
				'date_expires'  => time() - DAY_IN_SECONDS,
			)
		);
		if ( $deleted ) {
			$coupon->delete( true );
		}
		$product = $this->product( '120' );
		list( $id, $line_ids ) = $this->saved_cart( array( $this->line( $product, '100', '100' ) ) );

		// The till: 12.00 off 120.00 gross, served as 10.00 discount + 2.00 discount tax.
		$response = $this->push(
			array(
				'line_items'   => array( $this->line( $product, '100', '90', $line_ids[0] ) ),
				'coupon_lines' => array( $this->claimed( 'offline12', '10', '2' ) ),
			),
			$id
		);

		$this->assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$this->assert_named_discount( $id, 'offline12', 'fixed_cart', '12', '10.00', '108.00' );
		$this->assertSame( '18.00', wc_format_decimal( wc_get_order( $id )->get_total_tax(), 2 ) );
	}

	/** One 20% rate on a tax-inclusive GB store. */
	private function inclusive_vat(): void {
		update_option( 'woocommerce_calc_taxes', 'yes' );
		update_option( 'woocommerce_prices_include_tax', 'yes' );
		update_option( 'woocommerce_tax_based_on', 'base' );
		update_option( 'woocommerce_default_country', 'GB' );
		TaxHelper::create_tax_rate(
			array(
				'country'  => 'GB',
				'rate'     => '20.0000',
				'name'     => 'VAT',
				'priority' => 1,
				'compound' => false,
				'shipping' => true,
			)
		);
	}

	/**
	 * A $110 minimum on a tax-inclusive store: the till's line is 100.00 net, 120.00 gross, and carries no
	 * subtotal_tax. The coupon is valid on what wc/v3 writes, so it applies as the real coupon.
	 */
	public function test_valid_coupon_on_a_tax_inclusive_store_applies_as_the_real_coupon(): void {
		$this->inclusive_vat();
		$this->coupon(
			'min110',
			array(
				'discount_type'  => 'fixed_cart',
				'amount'         => 12,
				'minimum_amount' => 110,
			)
		);
		$product = $this->product( '120' );
		list( $id, $line_ids ) = $this->saved_cart( array( $this->line( $product, '100', '100' ) ) );

		$response = $this->push(
			array(
				'line_items'   => array( $this->line( $product, '100', '90', $line_ids[0] ) ),
				'coupon_lines' => array( $this->claimed( 'min110', '10', '2' ) ),
			),
			$id
		);

		$this->assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$item = $this->single_coupon( $id );
		$this->assertSame( 'min110', $item->get_code() );
		$this->assertSame( '', $item->get_meta( '_wcpos_refused_coupon', true ) );
		$this->assertSame( '108.00', wc_format_decimal( wc_get_order( $id )->get_total(), 2 ) );
	}

	/**
	 * A $10 line kept by id without its subtotal: wc/v3 prices it from storage, so 10% of the till's pushed
	 * $16 says nothing about the $26 the coupon would apply to. The claim keeps today's refusal.
	 */
	public function test_line_kept_without_its_subtotal_keeps_todays_refusal(): void {
		$this->coupon( 'offline10', array( 'date_expires' => time() - DAY_IN_SECONDS ) );
		$product = $this->product( '16' );
		$other   = $this->product( '10' );
		list( $id, $line_ids ) = $this->saved_cart( array( $this->line( $product, '16', '16' ), $this->line( $other, '10', '10' ) ) );

		$response = $this->push(
			array(
				'line_items'   => array( $this->line( $product, '16', '14.4', $line_ids[0] ), array( 'id' => $line_ids[1] ) ),
				'coupon_lines' => array( $this->claimed( 'offline10', '1.6' ) ),
			),
			$id
		);

		$this->assertSame( 400, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$this->assertSame( 'woocommerce_rest_invalid_coupon', $response->get_data()['code'] );
		$this->assertCount( 0, wc_get_order( $id )->get_coupons() );
	}

	/** Each shape wc/v3 removes a stored line by, posted with the line's own subtotal kept. */
	public static function removals(): array {
		return array(
			'product_id null' => array( array( 'product_id' => null ) ),
			'quantity 0'      => array( array( 'quantity' => 0 ) ),
		);
	}

	/** The cart saved at $16 + $10; the till keeps the $16 line and removes the $10 one in the given shape. */
	private function push_with_removed_line( array $removal, array $coupon_line ): array {
		$product = $this->product( '16' );
		$other   = $this->product( '10' );
		list( $id, $line_ids ) = $this->saved_cart( array( $this->line( $product, '16', '16' ), $this->line( $other, '10', '10' ) ) );
		$removed               = $removal + $this->line( $other, '10', '10', $line_ids[1] );
		$response              = $this->push(
			array(
				'line_items'   => array( $this->line( $product, '16', '14.4', $line_ids[0] ), $removed ),
				'coupon_lines' => array( $coupon_line ),
			),
			$id
		);
		$this->assertCount( 1, wc_get_order( $id )->get_items() );
		return array( $id, $response );
	}

	/**
	 * A $20 maximum: wc/v3 removes the $10 line, so the coupon is valid on $16 and applies as the real coupon.
	 *
	 * @dataProvider removals
	 */
	public function test_removed_line_does_not_count_toward_spend( array $removal ): void {
		$this->coupon(
			'max20',
			array(
				'discount_type'  => 'fixed_cart',
				'amount'         => 1.6,
				'maximum_amount' => 20,
			)
		);

		list( $id, $response ) = $this->push_with_removed_line( $removal, $this->claimed( 'max20', '1.6' ) );

		$this->assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$item = $this->single_coupon( $id );
		$this->assertSame( 'max20', $item->get_code() );
		$this->assertSame( '', $item->get_meta( '_wcpos_refused_coupon', true ) );
		$this->assertSame( '14.40', wc_format_decimal( wc_get_order( $id )->get_total(), 2 ) );
	}

	/**
	 * An expired 10%: the till's $1.60 is 10% of the $16 left, not of $26, so the claim converts.
	 *
	 * @dataProvider removals
	 */
	public function test_removed_line_does_not_block_the_percent_replay( array $removal ): void {
		$this->coupon( 'offline10', array( 'date_expires' => time() - DAY_IN_SECONDS ) );

		list( $id, $response ) = $this->push_with_removed_line( $removal, $this->claimed( 'offline10', '1.6' ) );

		$this->assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$this->assert_named_discount( $id, 'offline10', 'percent', '10', '1.60', '14.40' );
	}

	/** One refused code claimed twice: the second claim is not converted again, so the push 400s as today. */
	public function test_second_claim_of_one_code_keeps_todays_refusal(): void {
		$this->coupon( 'offline10', array( 'date_expires' => time() - DAY_IN_SECONDS ) );

		list( $id, , $response ) = $this->offline_sale( array( $this->claimed( 'offline10', '1.6' ), $this->claimed( 'offline10', '1.6' ) ) );

		$this->assertSame( 400, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$this->assertSame( 'woocommerce_rest_invalid_coupon', $response->get_data()['code'] );
		$this->assertCount( 0, wc_get_order( $id )->get_coupons() );
	}

	/** One POS uuid posted on two converted lines would make them look like one line: neither keeps it. */
	public function test_one_uuid_on_two_converted_lines_is_kept_on_neither(): void {
		$this->coupon( 'offline10', array( 'date_expires' => time() - DAY_IN_SECONDS ) );
		$this->coupon( 'gone1' )->delete( true );
		$uuid = array(
			'key'   => '_woocommerce_pos_uuid',
			'value' => '7c1d2e3f-4a5b-4c6d-8e7f-8091a2b3c4d5',
		);
		$lines                 = array( $this->claimed( 'offline10', '1.6' ), $this->claimed( 'gone1', '1' ) );
		$lines[0]['meta_data'][] = $uuid;
		$lines[1]['meta_data'][] = $uuid;

		list( $id, , $response ) = $this->offline_sale( $lines );

		$this->assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$coupons = wc_get_order( $id )->get_coupons();
		$this->assertCount( 2, $coupons );
		foreach ( $coupons as $item ) {
			$this->assertNotSame( $uuid['value'], $item->get_meta( '_woocommerce_pos_uuid', true ) );
		}
	}

	/** The till removes the named discount and claims the coupon again, valid by now: the real coupon applies. */
	public function test_removed_named_discount_is_not_restored_for_a_new_claim(): void {
		$coupon = $this->coupon( 'offline10', array( 'date_expires' => time() - DAY_IN_SECONDS ) );
		list( $id, $payload, $first ) = $this->offline_sale( array( $this->claimed( 'offline10', '1.6' ) ) );
		$this->assertSame( 200, $first->get_status(), wp_json_encode( $first->get_data() ) );
		$coupon->set_props( array( 'date_expires' => time() + DAY_IN_SECONDS ) );
		$coupon->save();

		$payload['coupon_lines'] = array(
			array(
				'id'   => $this->single_coupon( $id )->get_id(),
				'code' => null,
			),
			$this->claimed( 'offline10', '1.6' ),
		);
		$again                   = $this->push( $payload, $id );

		$this->assertSame( 200, $again->get_status(), wp_json_encode( $again->get_data() ) );
		$this->assertSame( 'offline10', $this->single_coupon( $id )->get_code() );
		$this->assertSame( '14.40', wc_format_decimal( wc_get_order( $id )->get_total(), 2 ) );
	}

	public static function price_modes(): array {
		return array(
			'tax exclusive' => array( 'no' ),
			'tax inclusive' => array( 'yes' ),
		);
	}

	/** Standard 10% and reduced-rate 20% in GB; products A (standard) and B (reduced), $100 net each. */
	private function two_rate_cart( string $inclusive, string $b_net = '100' ): array {
		$this->two_rates( $inclusive );
		$a = $this->product( 'yes' === $inclusive ? '110' : '100' );
		$b = $this->product( 'yes' === $inclusive ? (string) ( 1.2 * $b_net ) : $b_net, 'reduced-rate' );
		list( $id, $line_ids ) = $this->saved_cart( array( $this->line( $a, '100', '100' ), $this->line( $b, $b_net, $b_net ) ) );
		return array( $id, $a, $b, $line_ids );
	}

	private function two_rates( string $inclusive ): void {
		update_option( 'woocommerce_calc_taxes', 'yes' );
		update_option( 'woocommerce_prices_include_tax', $inclusive );
		update_option( 'woocommerce_tax_based_on', 'base' );
		update_option( 'woocommerce_default_country', 'GB' );
		foreach ( array(
			''             => '10.0000',
			'reduced-rate' => '20.0000',
		) as $class => $rate ) {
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

	public static function tax_overrides(): array {
		$none = array(
			'meta_data' => array(
				array(
					'key'   => '_woocommerce_pos_data',
					'value' => '{"tax_status":"none"}',
				),
			),
		);
		return array(
			'tax_class on the posted line'  => array( array( 'tax_class' => 'reduced-rate' ), false ),
			'POS tax_status none, posted'   => array( $none, false ),
			'POS tax_status none, stored'   => array( $none, true ),
		);
	}

	/**
	 * Two standard-rate products, one line's tax overridden on the line: the lines are taxed differently, so
	 * a deleted coupon's fixed_cart replay would move tax between them. It keeps today's refusal.
	 *
	 * @dataProvider tax_overrides
	 */
	public function test_deleted_coupon_over_a_line_tax_override_keeps_todays_refusal( array $override, bool $stored ): void {
		$this->two_rates( 'no' );
		$a = $this->product( '100' );
		$c = $this->product( '50' );
		list( $id, $line_ids ) = $this->saved_cart( array( ( $stored ? $override : array() ) + $this->line( $a, '100', '100' ) ) );
		$this->coupon( 'gone10' )->delete( true );

		$response = $this->push(
			array(
				'line_items'   => array( $this->line( $a, '100', '90', $line_ids[0] ), ( $stored ? array() : $override ) + $this->line( $c, '50', '45' ) ),
				'coupon_lines' => array( $this->claimed( 'gone10', '15', '1' ) ),
			),
			$id
		);

		$this->assertSame( 400, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$this->assertSame( 'woocommerce_rest_invalid_coupon', $response->get_data()['code'] );
		$this->assertCount( 0, wc_get_order( $id )->get_coupons() );
	}

	/**
	 * An unscoped 10% coupon over a $100 line at 10% and a $50 line at 20%: the till took 153.00 with
	 * 18.00 tax. A fixed_cart replay splits per item and recorded 152.75 (tax exclusive) and 17.81 tax
	 * (tax inclusive); the percent replay matches on both.
	 *
	 * @dataProvider price_modes
	 */
	public function test_unscoped_percent_on_two_tax_rates_keeps_the_tills_total( string $inclusive ): void {
		list( $id, $a, $b, $line_ids ) = $this->two_rate_cart( $inclusive, '50' );
		$this->coupon( 'offline10', array( 'date_expires' => time() - DAY_IN_SECONDS ) );

		$response = $this->push(
			array(
				'line_items'   => array( $this->line( $a, '100', '90', $line_ids[0] ), $this->line( $b, '50', '45', $line_ids[1] ) ),
				'coupon_lines' => array( $this->claimed( 'offline10', '15', '2' ) ),
			),
			$id
		);

		$this->assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$this->assert_named_discount( $id, 'offline10', 'percent', '10', '15.00', '153.00' );
		$this->assertSame( '18.00', wc_format_decimal( wc_get_order( $id )->get_total_tax(), 2 ) );
	}

	/**
	 * A 10% coupon scoped to line A on a tax-exclusive two-rate cart: a fixed_cart replay would spread
	 * it over B and record 218.50 against the till's 219.00, so it keeps today's refusal.
	 */
	public function test_scoped_coupon_on_two_tax_rates_keeps_todays_refusal(): void {
		list( $id, $a, $b, $line_ids ) = $this->two_rate_cart( 'no' );
		$this->coupon(
			'only-a',
			array(
				'product_ids'  => array( $a->get_id() ),
				'date_expires' => time() - DAY_IN_SECONDS,
			)
		);

		$response = $this->push(
			array(
				'line_items'   => array( $this->line( $a, '100', '90', $line_ids[0] ), $this->line( $b, '100', '100', $line_ids[1] ) ),
				'coupon_lines' => array( $this->claimed( 'only-a', '10', '1' ) ),
			),
			$id
		);

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'woocommerce_rest_invalid_coupon', $response->get_data()['code'] );
		$this->assertCount( 0, wc_get_order( $id )->get_coupons() );
	}

	/**
	 * The cart was saved with a standard and a reduced-rate line; the till removed the reduced-rate one. The
	 * lines left after the write share one rate, so the expired fixed_cart coupon converts.
	 */
	public function test_fixed_cart_on_the_one_rate_left_after_a_deletion_converts(): void {
		list( $id, $a, , $line_ids ) = $this->two_rate_cart( 'no' );
		$this->coupon(
			'offline10',
			array(
				'discount_type' => 'fixed_cart',
				'amount'        => 10,
				'date_expires'  => time() - DAY_IN_SECONDS,
			)
		);

		$response = $this->push(
			array(
				'line_items'   => array( $this->line( $a, '100', '90', $line_ids[0] ) ),
				'coupon_lines' => array( $this->claimed( 'offline10', '10', '1' ) ),
			),
			$id
		);

		$this->assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$this->assert_named_discount( $id, 'offline10', 'fixed_cart', '10', '10.00', '99.00' );
		$this->assertCount( 1, wc_get_order( $id )->get_items() );
	}

	/**
	 * A deleted coupon's type is unknown. On lines taxed differently a fixed_cart replay of the till's
	 * 15.00 records 152.75 where a 10% coupon charged 153.00, so it keeps today's refusal.
	 */
	public function test_deleted_coupon_on_two_tax_rates_keeps_todays_refusal(): void {
		list( $id, $a, $b, $line_ids ) = $this->two_rate_cart( 'no', '50' );
		$this->coupon( 'gone10' )->delete( true );

		$response = $this->push(
			array(
				'line_items'   => array( $this->line( $a, '100', '90', $line_ids[0] ), $this->line( $b, '50', '45', $line_ids[1] ) ),
				'coupon_lines' => array( $this->claimed( 'gone10', '15', '2' ) ),
			),
			$id
		);

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'woocommerce_rest_invalid_coupon', $response->get_data()['code'] );
		$this->assertCount( 0, wc_get_order( $id )->get_coupons() );
	}

	/** A cart saved at $16, a $10 line and the coupon added offline: the till's $26 is what is judged. */
	private function offline_sale_with_added_line( array $coupon_line ): array {
		$product = $this->product( '16' );
		$added   = $this->product( '10' );
		list( $id, $line_ids ) = $this->saved_cart( array( $this->line( $product, '16', '16' ) ) );
		$response = $this->push(
			array(
				'line_items'   => array( $this->line( $product, '16', '14.4', $line_ids[0] ), $this->line( $added, '10', '9' ) ),
				'coupon_lines' => array( $coupon_line ),
			),
			$id
		);
		return array( $id, $response );
	}

	public function test_expired_percent_with_a_line_added_offline_becomes_a_named_manual_discount(): void {
		$this->coupon( 'offline10', array( 'date_expires' => time() - DAY_IN_SECONDS ) );

		list( $id, $response ) = $this->offline_sale_with_added_line( $this->claimed( 'offline10', '2.6' ) );

		$this->assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$this->assert_named_discount( $id, 'offline10', 'percent', '10', '2.60', '23.40' );
	}

	/** The $20 minimum spend fails on the stored $16 but the till's $26 meets it: the real coupon applies. */
	public function test_minimum_spend_met_by_a_line_added_offline_applies_the_real_coupon(): void {
		$coupon = $this->coupon(
			'min20',
			array(
				'discount_type'  => 'fixed_cart',
				'amount'         => 2,
				'minimum_amount' => 20,
			)
		);

		list( $id, $response ) = $this->offline_sale_with_added_line( $this->claimed( 'min20', '2' ) );

		$this->assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$item = $this->single_coupon( $id );
		$this->assertSame( 'min20', $item->get_code() );
		$this->assertSame( '', $item->get_meta( '_wcpos_refused_coupon', true ) );
		$this->assertSame( '24.00', wc_format_decimal( wc_get_order( $id )->get_total(), 2 ) );
		$this->assertSame( 1, ( new WC_Coupon( $coupon->get_id() ) )->get_usage_count() );
	}

	public static function spend_limits(): array {
		return array(
			'minimum raised to $20' => array( array( 'minimum_amount' => 20 ) ),
			'maximum cut to $10'    => array( array( 'maximum_amount' => 10 ) ),
		);
	}

	/**
	 * The spend limit changed after the till synced and the till's $16 no longer fits it: that is the
	 * refusal, so the claim becomes the named discount.
	 *
	 * @dataProvider spend_limits
	 */
	public function test_claim_refused_only_on_spend_becomes_a_named_manual_discount( array $limit ): void {
		$this->coupon(
			'spend',
			$limit + array(
				'discount_type' => 'fixed_cart',
				'amount'        => 1.6,
			)
		);

		list( $id, , $response ) = $this->offline_sale( array( $this->claimed( 'spend', '1.6' ) ) );

		$this->assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$this->assert_named_discount( $id, 'spend', 'fixed_cart', '1.6', '1.60', '14.40' );
	}

	/**
	 * The till applied a then-scoped 20% to line A only (20.00 off, 2.00 tax off); the expired coupon is now
	 * an unscoped 10%. The aggregate matches, but 10% on both lines records 207.00 against the till's 208.00.
	 */
	public function test_percent_matching_only_in_aggregate_on_two_tax_rates_keeps_todays_refusal(): void {
		list( $id, $a, $b, $line_ids ) = $this->two_rate_cart( 'no' );
		$this->coupon( 'offline10', array( 'date_expires' => time() - DAY_IN_SECONDS ) );

		$response = $this->push(
			array(
				'line_items'   => array( $this->line( $a, '100', '80', $line_ids[0] ), $this->line( $b, '100', '100', $line_ids[1] ) ),
				'coupon_lines' => array( $this->claimed( 'offline10', '20', '2' ) ),
			),
			$id
		);

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'woocommerce_rest_invalid_coupon', $response->get_data()['code'] );
		$this->assertCount( 0, wc_get_order( $id )->get_coupons() );
	}

	public static function coupon_edits(): array {
		return array(
			'percent raised' => array(
				array(
					'amount'       => 20,
					'date_expires' => time() - DAY_IN_SECONDS,
				),
			),
			're-enabled'     => array( array( 'date_expires' => time() + DAY_IN_SECONDS ) ),
		);
	}

	/**
	 * A claim converted before stays its stored discount on a re-push, whatever the coupon became since.
	 *
	 * @dataProvider coupon_edits
	 */
	public function test_repush_after_the_coupon_is_edited_is_a_no_op( array $edit ): void {
		$coupon = $this->coupon( 'offline10', array( 'date_expires' => time() - DAY_IN_SECONDS ) );
		list( $id, $payload, $first ) = $this->offline_sale( array( $this->claimed( 'offline10', '1.6' ) ) );
		$this->assertSame( 200, $first->get_status(), wp_json_encode( $first->get_data() ) );
		$item_id = $this->single_coupon( $id )->get_id();
		$coupon->set_props( $edit );
		$coupon->save();

		$again = $this->push( $payload, $id );

		$this->assertSame( 200, $again->get_status(), wp_json_encode( $again->get_data() ) );
		$this->assertSame( $item_id, $this->assert_named_discount( $id, 'offline10', 'percent', '10', '1.60', '14.40' )->get_id() );
		$this->assertSame( 0, ( new WC_Coupon( $coupon->get_id() ) )->get_usage_count() );
	}

	/** The converted discount keeps the claimed line's POS uuid, so the till can pair the ack. */
	public function test_named_discount_keeps_the_claimed_lines_uuid(): void {
		$this->coupon( 'offline10', array( 'date_expires' => time() - DAY_IN_SECONDS ) );
		$line                = $this->claimed( 'offline10', '1.6' );
		$line['meta_data'][] = array(
			'key'   => '_woocommerce_pos_uuid',
			'value' => '7c1d2e3f-4a5b-4c6d-8e7f-8091a2b3c4d5',
		);

		list( $id, , $response ) = $this->offline_sale( array( $line ) );

		$this->assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$this->assertSame( '7c1d2e3f-4a5b-4c6d-8e7f-8091a2b3c4d5', $this->single_coupon( $id )->get_meta( '_woocommerce_pos_uuid', true ) );
	}

	/** Adding a coupon re-applies the set: the named discount keeps its stored name, not the till's echo. */
	public function test_named_discount_keeps_its_name_when_another_coupon_is_added(): void {
		$this->coupon( 'offline10', array( 'date_expires' => time() - DAY_IN_SECONDS ) );
		$this->coupon( 'valid5', array( 'amount' => 5 ) );
		list( $id, $payload, $first ) = $this->offline_sale( array( $this->claimed( 'offline10', '1.6' ) ) );
		$this->assertSame( 200, $first->get_status(), wp_json_encode( $first->get_data() ) );
		$echo = $first->get_data()['document']['coupon_lines'][0];
		$uuid = $this->single_coupon( $id )->get_meta( '_woocommerce_pos_uuid', true );

		$payload['coupon_lines'] = array( $echo, array( 'code' => 'valid5' ) );
		$again                   = $this->push( $payload, $id );

		$this->assertSame( 200, $again->get_status(), wp_json_encode( $again->get_data() ) );
		$items = array();
		foreach ( wc_get_order( $id )->get_coupons() as $item ) {
			$items[ $item->get_code() ] = $item;
		}
		$codes = array_keys( $items );
		sort( $codes );
		$this->assertSame( array( 'pos-discount', 'valid5' ), $codes );
		$named = $items['pos-discount']->get_meta( '_wcpos_refused_coupon', true );
		$this->assertSame( 'offline10', $named['code'] ?? null );
		$this->assertSame( $uuid, $items['pos-discount']->get_meta( '_woocommerce_pos_uuid', true ) );
	}

	/** A name the till posts on its own quick discount is server meta: it is not stored. */
	public function test_posted_refusal_name_on_a_quick_discount_is_not_stored(): void {
		list( $id, , $response ) = $this->offline_sale(
			array(
				array(
					'code'      => 'till-discount',
					'meta_data' => array(
						array(
							'key'   => '_wcpos_quick_discount',
							'value' => array(
								'discount_type' => 'fixed_cart',
								'amount'        => '1.6',
							),
						),
						array(
							'key'   => '_wcpos_refused_coupon',
							'value' => array(
								'code'   => 'forged',
								'reason' => 'Not the store.',
							),
						),
					),
				),
			)
		);

		$this->assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$item = $this->single_coupon( $id );
		$this->assertSame( 'till-discount', $item->get_code() );
		$this->assertSame( '', $item->get_meta( '_wcpos_refused_coupon', true ) );
	}

	/** Each property that makes a coupon's discount differ line by line. */
	public static function scopes(): array {
		return array(
			'product_ids'                 => array( 'product_ids' ),
			'excluded_product_ids'        => array( 'excluded_product_ids' ),
			'product_categories'          => array( 'product_categories' ),
			'excluded_product_categories' => array( 'excluded_product_categories' ),
			'exclude_sale_items'          => array( 'exclude_sale_items' ),
			'limit_usage_to_x_items'      => array( 'limit_usage_to_x_items' ),
			'fixed_product type'          => array( 'fixed_product' ),
		);
	}

	/** @dataProvider scopes */
	public function test_claimed_refused_scoped_coupon_keeps_todays_refusal( string $scope ): void {
		$other = $this->product( '5' );
		$term  = (int) $this->factory->term->create( array( 'taxonomy' => 'product_cat' ) );
		$props = array(
			'product_ids'                 => array( 'product_ids' => array( $other->get_id() ) ),
			'excluded_product_ids'        => array( 'excluded_product_ids' => array( $other->get_id() ) ),
			'product_categories'          => array( 'product_categories' => array( $term ) ),
			'excluded_product_categories' => array( 'excluded_product_categories' => array( $term ) ),
			'exclude_sale_items'          => array( 'exclude_sale_items' => true ),
			'limit_usage_to_x_items'      => array( 'limit_usage_to_x_items' => 1 ),
			'fixed_product'               => array( 'discount_type' => 'fixed_product' ),
		);
		$this->coupon( 'offline10', $props[ $scope ] + array( 'date_expires' => time() - DAY_IN_SECONDS ) );

		list( $id, , $response ) = $this->offline_sale( array( $this->claimed( 'offline10', '1.6' ) ) );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'woocommerce_rest_invalid_coupon', $response->get_data()['code'] );
		$this->assertCount( 0, wc_get_order( $id )->get_coupons() );
	}
}
