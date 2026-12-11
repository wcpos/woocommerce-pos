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

	public function test_claim_on_create_is_ignored_and_keeps_the_draft(): void {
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
		$draft = wc_get_order( $response->get_data()['data']['new_draft_order_id'] );
		$this->assertSame( 'checkout-draft', $draft->get_status() );
		$this->assertCount( 0, $draft->get_coupons() );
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

	public function test_tax_inclusive_store_keeps_the_tills_total(): void {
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
		$this->coupon(
			'offline12',
			array(
				'discount_type' => 'fixed_cart',
				'amount'        => 12,
				'date_expires'  => time() - DAY_IN_SECONDS,
			)
		);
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

	public static function price_modes(): array {
		return array(
			'tax exclusive' => array( 'no' ),
			'tax inclusive' => array( 'yes' ),
		);
	}

	/** Standard 10% and reduced-rate 20% in GB; products A (standard) and B (reduced), $100 net each. */
	private function two_rate_cart( string $inclusive, string $b_net = '100' ): array {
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
		$a = $this->product( 'yes' === $inclusive ? '110' : '100' );
		$b = $this->product( 'yes' === $inclusive ? (string) ( 1.2 * $b_net ) : $b_net, 'reduced-rate' );
		list( $id, $line_ids ) = $this->saved_cart( array( $this->line( $a, '100', '100' ), $this->line( $b, $b_net, $b_net ) ) );
		return array( $id, $a, $b, $line_ids );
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
