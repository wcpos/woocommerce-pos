<?php
/**
 * Route-dispatch pins: a create the store refuses leaves no order behind.
 *
 * The wc/v3 create saves a new order before it applies coupon_lines; when a coupon
 * is then refused it marks that order `checkout-draft` and answers 400 with its id
 * in `new_draft_order_id`. Nothing ever completed or removed that draft. Ruled
 * 2026-12-22: delete the draft when the save is refused.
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
use WC_Product;
use WP_REST_Request;

/**
 * @covers \WCPOS\WooCommercePOS\API\V2\Writers\Order_Writer
 */
class Test_Rest_Dispatch_Refused_Create_Draft extends Sync_REST_Store_Test_Case {
	private const REC  = '6c0f2a8e-3b1d-4e5f-9a7b-1c2d3e4f5a6b';
	private $mutation_seq = 0;

	/** @var WC_Product */
	private $product;

	public function setUp(): void {
		parent::setUp();
		wp_set_current_user( $this->factory->user->create( array( 'role' => 'administrator' ) ) );
		$_SERVER['HTTP_X_WCPOS'] = '1';
		$this->product = ProductHelper::create_simple_product(
			array(
				'regular_price'  => 10,
				'price'          => 10,
				'manage_stock'   => true,
				'stock_quantity' => 5,
			)
		);
		$this->coupon( 'refused-ok', null );
		$this->coupon( 'refused-expired', time() - DAY_IN_SECONDS );
	}

	public function tearDown(): void {
		unset( $_SERVER['HTTP_X_WCPOS'] );
		parent::tearDown();
	}

	private function coupon( string $code, ?int $expires ): void {
		$coupon = new WC_Coupon();
		$coupon->set_code( $code );
		$coupon->set_discount_type( 'fixed_cart' );
		$coupon->set_amount( 1 );
		$coupon->set_date_expires( $expires );
		$coupon->save();
	}

	private function push( string $operation, array $payload, $base_revision = null ) {
		$payload['meta_data'] = array(
			array(
				'key'   => Pos_Uuid::META_KEY,
				'value' => self::REC,
			),
		);
		$request = $this->wp_rest_post_request( '/' . Api::ROUTE_NAMESPACE . '/push/orders' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body(
			(string) wp_json_encode(
				array(
					'mutationId'   => sprintf( '7d1e3b9f-4c2e-4f60-8b8c-%012d', ++$this->mutation_seq ),
					'operation'    => $operation,
					'collection'   => 'orders',
					'recordId'     => self::REC,
					'baseRevision' => $base_revision,
					'payload'      => $payload,
				)
			)
		);

		return $this->server->dispatch( $request );
	}

	private function sale( array $codes ): array {
		return array(
			'status'       => 'pos-open',
			'line_items'   => array(
				array(
					'product_id' => $this->product->get_id(),
					'quantity'   => 2,
				),
			),
			'coupon_lines' => array_map(
				static function ( $code ) {
					return array( 'code' => $code );
				},
				$codes
			),
		);
	}

	/** Every order id on the store, drafts included. */
	private static function order_ids(): array {
		return wc_get_orders(
			array(
				'limit'  => -1,
				'return' => 'ids',
				'status' => array_merge( array_keys( wc_get_order_statuses() ), array( 'wc-checkout-draft', 'trash' ) ),
			)
		);
	}

	private function order_revision( int $order_id ): string {
		$request = new WP_REST_Request( 'GET', '/wc/v3/orders/' . $order_id );
		$request->set_param( 'dp', '6' );
		$data = Meta_Normalizer::normalize( rest_do_request( $request )->get_data() );
		$data = Order_Serializer::add_pos_links( $data, wc_get_order( $order_id ) );

		return Order_Serializer::canonical_revision( $data );
	}

	/** The refused create moved no stock and no coupon usage, so removing the draft is all there is to undo. */
	public function test_create_refused_for_an_expired_coupon_leaves_no_order_behind(): void {
		$before = self::order_ids();

		$response = $this->push( 'create', $this->sale( array( 'refused-ok', 'refused-expired' ) ) );

		$this->assertSame( 400, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$this->assertSame( 'woocommerce_rest_invalid_coupon', $response->get_data()['code'] );
		$this->assertSame( 5, wc_get_product( $this->product->get_id() )->get_stock_quantity() );
		$this->assertSame( 0, ( new WC_Coupon( 'refused-ok' ) )->get_usage_count() );
		$this->assertFalse( wc_get_order( (int) $response->get_data()['data']['new_draft_order_id'] ) );
		$this->assertSame( $before, self::order_ids() );
	}

	/** A refusal naming an order this request did not create removes nothing. */
	public function test_refusal_naming_another_order_leaves_that_order_alone(): void {
		$other = wc_create_order();
		$other->set_status( 'checkout-draft' );
		$other->save();
		$rename = static function ( $response ) use ( $other ) {
			if ( is_wp_error( $response ) && isset( $response->get_error_data()['new_draft_order_id'] ) ) {
				$response->add_data( array_merge( $response->get_error_data(), array( 'new_draft_order_id' => $other->get_id() ) ) );
			}
			return $response;
		};
		add_filter( 'rest_request_after_callbacks', $rename );

		try {
			$response = $this->push( 'create', $this->sale( array( 'refused-expired' ) ) );
		} finally {
			remove_filter( 'rest_request_after_callbacks', $rename );
		}

		$this->assertSame( 400, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$this->assertSame( $other->get_id(), (int) $response->get_data()['data']['new_draft_order_id'] );
		$this->assertSame( 'checkout-draft', wc_get_order( $other->get_id() )->get_status() );
	}

	/** The draft carried the till's uuid, so the retry used to be answered with the draft itself. */
	public function test_retry_after_a_refused_create_is_a_first_attempt(): void {
		$refused = $this->push( 'create', $this->sale( array( 'refused-expired' ) ) );
		$this->assertSame( 400, $refused->get_status() );
		$draft_id = (int) $refused->get_data()['data']['new_draft_order_id'];

		$response = $this->push( 'create', $this->sale( array( 'refused-ok' ) ) );

		$this->assertSame( 201, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$order = wc_get_order( (int) $response->get_data()['document']['id'] );
		$this->assertNotSame( $draft_id, $order->get_id() );
		$this->assertSame( 'pos-open', $order->get_status() );
		$this->assertSame( array( 'refused-ok' ), array_values( $order->get_coupon_codes() ) );
		$this->assertSame( array( $order->get_id() ), self::order_ids() );
	}

	/** wc/v3 names no draft on an update, so the existing order is never removed or touched. */
	public function test_update_refused_for_an_expired_coupon_leaves_the_order_as_it_was(): void {
		$created  = $this->push( 'create', $this->sale( array( 'refused-ok' ) ) );
		$this->assertSame( 201, $created->get_status(), wp_json_encode( $created->get_data() ) );
		$order_id = (int) $created->get_data()['document']['id'];
		$revision = $this->order_revision( $order_id );
		$before   = self::order_ids();

		$response = $this->push( 'update', array( 'coupon_lines' => $this->sale( array( 'refused-ok', 'refused-expired' ) )['coupon_lines'] ), $revision );

		$this->assertSame( 400, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$this->assertSame( $before, self::order_ids() );
		$order = wc_get_order( $order_id );
		$this->assertSame( 'pos-open', $order->get_status() );
		$this->assertSame( array( 'refused-ok' ), array_values( $order->get_coupon_codes() ) );
		$this->assertSame( $revision, $this->order_revision( $order_id ) );
	}
}
