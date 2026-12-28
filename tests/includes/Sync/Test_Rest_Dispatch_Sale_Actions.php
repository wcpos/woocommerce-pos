<?php
/**
 * Route-dispatch pins for the void, refund, reopen and order-status permissions on a v2 order
 * push (roadmap#626).
 *
 * Each permission gates its action outright: a push the cashier may not make is rejected with
 * a 403 and nothing is written. The ordinary till flow (a new cart, un-parking, an echoed
 * status, deleting or cancelling an empty cart) needs none of them. These pins drive the real
 * push route and read storage back on a fresh order.
 *
 * @package WCPOS\WooCommercePOS\Tests\Sync
 */

namespace WCPOS\WooCommercePOS\Tests\Sync;

// phpcs:disable Squiz.Commenting, Generic.Commenting -- Compact pin scenarios.

use WCPOS\WooCommercePOS\Payments\Contract\Ledger;
use WCPOS\WooCommercePOS\Services\Sale_Action_Guard;
use WCPOS\WooCommercePOS\Sync\Api;
use WCPOS\WooCommercePOS\Sync\Meta_Normalizer;
use WCPOS\WooCommercePOS\Sync\Order_Serializer;
use WCPOS\WooCommercePOS\Tests\Helpers\Ledger_Seed;
use WCPOS\WooCommercePOS\Tests\Helpers\Money_Route_Envelope;
use WP_REST_Request;

/**
 * @covers \WCPOS\WooCommercePOS\Services\Sale_Action_Guard
 * @covers \WCPOS\WooCommercePOS\API\V2\Writers\Order_Writer
 */
class Test_Rest_Dispatch_Sale_Actions extends Sync_REST_Store_Test_Case {
	use Money_Route_Envelope;

	protected const REC   = '7d3f9a2b-1c4e-4f5a-8b6c-3e2d1f0a9b8c';
	protected const REC_2 = '7d3f9a2b-1c4e-4f5a-8b6c-3e2d1f0a9b8d';
	private $mutation_seq = 0;

	public function setUp(): void {
		parent::setUp();
		$_SERVER['HTTP_X_WCPOS'] = '1';
	}

	public function tearDown(): void {
		unset( $_SERVER['HTTP_X_WCPOS'], $GLOBALS['wp_rest_additional_fields']['shop_order']['stored_value'] );
		parent::tearDown();
	}

	protected function push_envelope( string $operation, array $payload, $base_revision = null, string $record_id = self::REC ) {
		$envelope = array(
			'mutationId'   => sprintf( 'b8c9d0e1-7777-4888-9999-%012d', ++$this->mutation_seq ),
			'operation'    => $operation,
			'collection'   => 'orders',
			'recordId'     => $record_id,
			'baseRevision' => $base_revision,
			'payload'      => $payload,
		);
		$request  = $this->wp_rest_post_request( '/' . Api::ROUTE_NAMESPACE . '/push/orders' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_header( 'X-WCPOS-Protocol', '3' );
		$request->set_body( (string) wp_json_encode( $envelope ) );

		return $this->server->dispatch( $request );
	}

	/** Push a delete (trash) of the order, on its current revision unless one is given. */
	protected function push_delete( int $order_id, ?string $revision = null ) {
		$envelope = array(
			'mutationId'   => sprintf( 'b8c9d0e1-7777-4888-9999-%012d', ++$this->mutation_seq ),
			'operation'    => 'delete',
			'collection'   => 'orders',
			'recordId'     => self::REC,
			'baseRevision' => $revision ?? $this->order_revision( $order_id ),
		);
		$request  = $this->wp_rest_post_request( '/' . Api::ROUTE_NAMESPACE . '/push/orders' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_header( 'X-WCPOS-Protocol', '3' );
		$request->set_body( (string) wp_json_encode( $envelope ) );

		return $this->server->dispatch( $request );
	}

	/** Push a status (and whatever else the push carries) on the order's current revision. */
	protected function push_status( int $order_id, string $status, array $extra = array(), string $record_id = self::REC ) {
		$payload = array_merge(
			array(
				'status'    => $status,
				'meta_data' => $this->uuid_meta( $record_id ),
			),
			$extra
		);

		return $this->push_envelope( 'update', $payload, $this->order_revision( $order_id ), $record_id );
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

	protected function uuid_meta( string $record_id = self::REC ): array {
		return array(
			array(
				'key'   => '_woocommerce_pos_uuid',
				'value' => $record_id,
			),
		);
	}

	/** An order the till already pushed: known uuid, the given status, `$quantity` units of a 10.00 product. */
	protected function make_order( string $status, int $quantity = 2, string $record_id = self::REC ): int {
		$order = wc_create_order();
		if ( $quantity > 0 ) {
			$order->add_product( $this->product(), $quantity );
		}
		$order->set_created_via( 'woocommerce-pos' );
		$order->calculate_totals();
		$order->set_status( $status );
		$order->update_meta_data( '_woocommerce_pos_uuid', $record_id );
		$order->save();

		return $order->get_id();
	}

	/** A completed cash sale of one 10.00 unit, paid in full through the payments route. */
	protected function completed_sale(): int {
		$order_id = $this->make_order( 'pos-open', 1 );
		$recorded = $this->record_cash( $order_id, '10.00' );
		$this->assertSame( 200, $recorded->get_status(), 'Response: ' . wp_json_encode( $recorded->get_data() ) );
		$this->assertSame( 'completed', wc_get_order( $order_id )->get_status() );

		return $order_id;
	}

	/** A 20.00 sale with a 5.00 cash leg captured: part-paid between legs. */
	protected function split_sale( string $record_id = self::REC ): int {
		$order_id = $this->make_order( 'pos-open', 2, $record_id );
		$recorded = $this->record_cash( $order_id, '5.00' );
		$this->assertSame( 200, $recorded->get_status(), 'Response: ' . wp_json_encode( $recorded->get_data() ) );
		$this->assertSame( 'pos-partial', wc_get_order( $order_id )->get_status() );

		return $order_id;
	}

	protected function product( string $price = '10' ): \WC_Product {
		return \Automattic\WooCommerce\RestApi\UnitTests\Helpers\ProductHelper::create_simple_product(
			array(
				'regular_price' => $price,
				'price'         => $price,
			)
		);
	}

	protected function deny( string $cap ): void {
		wp_get_current_user()->add_cap( $cap, false );
	}

	protected function order_id_for_uuid( string $record_id ): int {
		$ids = wc_get_orders(
			array(
				'limit'      => -1,
				'return'     => 'ids',
				'meta_key'   => '_woocommerce_pos_uuid', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Test lookup.
				'meta_value' => $record_id, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Test lookup.
			)
		);

		return $ids ? (int) $ids[0] : 0;
	}

	protected function first_item_quantity( int $order_id ): int {
		$items = wc_get_order( $order_id )->get_items();

		return (int) reset( $items )->get_quantity();
	}

	protected function first_item_id( int $order_id ): int {
		return (int) array_key_first( wc_get_order( $order_id )->get_items() );
	}

	/** Assert a refused push: the code, 403 and the message; the order's revision, status and item count unchanged. */
	protected function assert_refused( $response, string $code, string $message, int $order_id, string $revision, string $status, int $items ): void {
		$data = $response->get_data();
		$this->assertSame( 403, $response->get_status(), 'Response: ' . wp_json_encode( $data ) );
		$this->assertSame( $code, $data['code'] );
		$this->assertSame( $message, $data['message'] );
		$this->assertSame( $revision, $this->order_revision( $order_id ) );
		$this->assertSame( $status, wc_get_order( $order_id )->get_status() );
		$this->assertCount( $items, wc_get_order( $order_id )->get_items() );
	}

	/** Deny all four sale-action capabilities to the current user. */
	private function deny_all(): void {
		foreach ( array( Sale_Action_Guard::VOID, Sale_Action_Guard::REFUND, Sale_Action_Guard::REOPEN, Sale_Action_Guard::ORDER_STATUS ) as $cap ) {
			$this->deny( $cap );
		}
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

	public function test_void_cancel_open_sale_with_items_without_capability_returns_403(): void {
		// Arrange.
		$order_id = $this->make_order( 'pos-open', 1 );
		$this->deny( Sale_Action_Guard::VOID );
		$revision = $this->order_revision( $order_id );

		// Act.
		$response = $this->push_status( $order_id, 'cancelled' );

		// Assert.
		$this->assert_refused( $response, 'wcpos_void_not_permitted', 'You are not allowed to void sales.', $order_id, $revision, 'pos-open', 1 );
	}

	public function test_void_cancel_open_sale_with_capability_cancels(): void {
		// Arrange.
		$this->assertTrue( current_user_can( Sale_Action_Guard::VOID ) );
		$order_id = $this->make_order( 'pos-open', 1 );

		// Act.
		$response = $this->push_status( $order_id, 'cancelled' );

		// Assert.
		$this->assertSame( 200, $response->get_status(), 'Response: ' . wp_json_encode( $response->get_data() ) );
		$this->assertSame( 'cancelled', wc_get_order( $order_id )->get_status() );
	}

	public function test_void_delete_open_sale_with_items_without_capability_returns_403(): void {
		// Arrange.
		$order_id = $this->make_order( 'pos-open', 1 );
		$this->deny( Sale_Action_Guard::VOID );
		$revision = $this->order_revision( $order_id );

		// Act.
		$response = $this->push_delete( $order_id );

		// Assert: refused, and the order is not trashed.
		$this->assert_refused( $response, 'wcpos_void_not_permitted', 'You are not allowed to void sales.', $order_id, $revision, 'pos-open', 1 );
	}

	public function test_void_delete_empty_cart_without_capability_deletes(): void {
		// Arrange: an open cart with no items and no money.
		$order_id = $this->make_order( 'pos-open', 0 );
		$this->deny( Sale_Action_Guard::VOID );

		// Act.
		$response = $this->push_delete( $order_id );

		// Assert: trashed, as base trashes any delete without `force`.
		$this->assertSame( 200, $response->get_status(), 'Response: ' . wp_json_encode( $response->get_data() ) );
		$this->assertSame( 'trash', wc_get_order( $order_id )->get_status() );
	}

	public function test_void_cancel_empty_cart_without_capability_cancels(): void {
		// Arrange.
		$order_id = $this->make_order( 'pos-open', 0 );
		$this->deny( Sale_Action_Guard::VOID );

		// Act.
		$response = $this->push_status( $order_id, 'cancelled' );

		// Assert.
		$this->assertSame( 200, $response->get_status(), 'Response: ' . wp_json_encode( $response->get_data() ) );
		$this->assertSame( 'cancelled', wc_get_order( $order_id )->get_status() );
	}

	public function test_void_echoed_cancelled_without_capability_applies(): void {
		// Arrange: a cancelled sale with an item, re-synced with its own status.
		$order_id = $this->make_order( 'cancelled', 1 );
		$this->deny_all();

		// Act.
		$response = $this->push_status( $order_id, 'cancelled' );

		// Assert: an echoed status is no void.
		$this->assertSame( 200, $response->get_status(), 'Response: ' . wp_json_encode( $response->get_data() ) );
		$this->assertSame( 'cancelled', wc_get_order( $order_id )->get_status() );
	}

	public function test_void_create_cancelled_with_line_without_capability_returns_403(): void {
		// Arrange.
		$this->deny( Sale_Action_Guard::VOID );
		$payload = array(
			'status'     => 'cancelled',
			'line_items' => array(
				array(
					'product_id' => $this->product()->get_id(),
					'quantity'   => 1,
				),
			),
			'meta_data'  => $this->uuid_meta( self::REC_2 ),
		);

		// Act.
		$response = $this->push_envelope( 'create', $payload, null, self::REC_2 );

		// Assert: forward lines make it a void, and no order was created.
		$this->assertSame( 403, $response->get_status(), 'Response: ' . wp_json_encode( $response->get_data() ) );
		$this->assertSame( 'wcpos_void_not_permitted', $response->get_data()['code'] );
		$this->assertSame( 0, $this->order_id_for_uuid( self::REC_2 ) );
	}

	public function test_void_delete_itemless_sale_with_money_without_capability_returns_403(): void {
		// Arrange: no items, but a captured cash row, so it is not an empty cart.
		$order_id = $this->make_order( 'pos-open', 0 );
		$captured = $this->cash_payment( '5.00' ) + array(
			'status'       => 'captured',
			'kind'         => 'cash',
			'capture_mode' => 'manual',
		);
		Ledger_Seed::rows( wc_get_order( $order_id ), array( $captured ), false );
		$this->deny( Sale_Action_Guard::VOID );
		$revision = $this->order_revision( $order_id );

		// Act.
		$response = $this->push_delete( $order_id );

		// Assert: refused, and the order is not trashed.
		$this->assert_refused( $response, 'wcpos_void_not_permitted', 'You are not allowed to void sales.', $order_id, $revision, 'pos-open', 0 );
	}

	public function test_void_cancel_with_order_status_capability_only_returns_403(): void {
		// Arrange.
		$order_id = $this->make_order( 'pos-open', 1 );
		$this->deny( Sale_Action_Guard::VOID );
		$this->assertTrue( current_user_can( Sale_Action_Guard::ORDER_STATUS ) );
		$revision = $this->order_revision( $order_id );

		// Act.
		$response = $this->push_status( $order_id, 'cancelled' );

		// Assert.
		$this->assert_refused( $response, 'wcpos_void_not_permitted', 'You are not allowed to void sales.', $order_id, $revision, 'pos-open', 1 );
	}

	public function test_void_cancel_split_sale_without_refund_capability_returns_403(): void {
		// Arrange.
		$order_id = $this->split_sale();
		$this->assertTrue( current_user_can( Sale_Action_Guard::VOID ) );
		$this->deny( Sale_Action_Guard::REFUND );
		$rows     = Ledger::instance()->read( wc_get_order( $order_id ) );
		$revision = $this->order_revision( $order_id );

		// Act.
		$response = $this->push_status( $order_id, 'cancelled' );

		// Assert.
		$this->assert_refused( $response, 'wcpos_refund_not_permitted', 'You are not allowed to refund sales.', $order_id, $revision, 'pos-partial', 1 );
		$this->assertSame( $rows, Ledger::instance()->read( wc_get_order( $order_id ) ) );
	}

	public function test_void_cancel_split_sale_with_both_capabilities_passes_guard(): void {
		// Arrange.
		$this->assertTrue( current_user_can( Sale_Action_Guard::VOID ) );
		$this->assertTrue( current_user_can( Sale_Action_Guard::REFUND ) );
		$order_id = $this->split_sale();

		// Act.
		$response = $this->push_status( $order_id, 'cancelled' );
		$code     = $response->get_data()['code'] ?? null;

		// Assert: neither permission refuses it, and the sale is cancelled.
		$this->assertNotSame( 'wcpos_void_not_permitted', $code );
		$this->assertNotSame( 'wcpos_refund_not_permitted', $code );
		$this->assertSame( 200, $response->get_status(), 'Response: ' . wp_json_encode( $response->get_data() ) );
		$this->assertNull( $code );
		$this->assertSame( 'cancelled', wc_get_order( $order_id )->get_status() );
	}

	public function test_void_cancel_after_payment_void_without_capability_returns_403(): void {
		// Arrange: a split sale whose pending second leg the cashier voided; the captured leg remains.
		$order_id = $this->split_sale();
		$pending  = $this->cash_payment( '15.00' ) + array(
			'status'       => 'pending',
			'kind'         => 'cash',
			'capture_mode' => 'manual',
		);
		Ledger_Seed::rows( wc_get_order( $order_id ), array( $pending ) );
		$this->deny( Sale_Action_Guard::VOID );
		$void = $this->wp_rest_post_request( '/wcpos/v2/orders/' . $order_id . '/payments/' . $pending['id'] . '/void' );
		$void->set_body_params( $this->envelope( $order_id, array( 'reason' => 'Customer cancelled' ) ) );
		$voided = $this->server->dispatch( $void );
		$this->assertSame( 200, $voided->get_status(), 'Response: ' . wp_json_encode( $voided->get_data() ) );
		$this->assertSame( 'voided', $voided->get_data()['payment']['status'] );
		$status   = wc_get_order( $order_id )->get_status();
		$revision = $this->order_revision( $order_id );

		// Act.
		$response = $this->push_status( $order_id, 'cancelled' );

		// Assert: VOID is checked before REFUND.
		$this->assert_refused( $response, 'wcpos_void_not_permitted', 'You are not allowed to void sales.', $order_id, $revision, $status, 1 );
	}

	/**
	 * A ledger row in the given status, as a declined or released card leg leaves it.
	 *
	 * @param string $status `pending`, `authorized`, `captured`, `failed` or `voided`.
	 */
	private function card_row( string $status ): array {
		$row = $this->cash_payment( '10.00' ) + array(
			'status'       => $status,
			'kind'         => 'card',
			'capture_mode' => 'manual',
		);

		return 'failed' === $status ? $row + array( 'failure_reason' => 'declined' ) : $row;
	}

	public function test_void_cancel_with_only_failed_row_with_void_without_refund_applies(): void {
		// Arrange: the only row was declined, so no money is held.
		$order_id = $this->make_order( 'pos-open', 1 );
		Ledger_Seed::rows( wc_get_order( $order_id ), array( $this->card_row( 'failed' ) ), false );
		$this->assertTrue( current_user_can( Sale_Action_Guard::VOID ) );
		$this->deny( Sale_Action_Guard::REFUND );

		// Act.
		$response = $this->push_status( $order_id, 'cancelled' );

		// Assert.
		$this->assertSame( 200, $response->get_status(), 'Response: ' . wp_json_encode( $response->get_data() ) );
		$this->assertSame( 'cancelled', wc_get_order( $order_id )->get_status() );
	}

	public function test_void_cancel_with_only_voided_row_with_void_without_refund_applies(): void {
		// Arrange: the only row was released, so no money is held.
		$order_id = $this->make_order( 'pos-open', 1 );
		Ledger_Seed::rows( wc_get_order( $order_id ), array( $this->card_row( 'voided' ) ), false );
		$this->assertTrue( current_user_can( Sale_Action_Guard::VOID ) );
		$this->deny( Sale_Action_Guard::REFUND );

		// Act.
		$response = $this->push_status( $order_id, 'cancelled' );

		// Assert.
		$this->assertSame( 200, $response->get_status(), 'Response: ' . wp_json_encode( $response->get_data() ) );
		$this->assertSame( 'cancelled', wc_get_order( $order_id )->get_status() );
	}

	public function test_void_cancel_with_failed_and_captured_rows_without_refund_returns_403(): void {
		// Arrange: one declined leg and one captured leg; the captured one is money held.
		$order_id = $this->make_order( 'pos-open', 1 );
		Ledger_Seed::rows( wc_get_order( $order_id ), array( $this->card_row( 'failed' ), $this->card_row( 'captured' ) ), false );
		$this->assertTrue( current_user_can( Sale_Action_Guard::VOID ) );
		$this->deny( Sale_Action_Guard::REFUND );
		$status   = wc_get_order( $order_id )->get_status();
		$revision = $this->order_revision( $order_id );

		// Act.
		$response = $this->push_status( $order_id, 'cancelled' );

		// Assert.
		$this->assert_refused( $response, 'wcpos_refund_not_permitted', 'You are not allowed to refund sales.', $order_id, $revision, $status, 1 );
	}

	public function test_void_cancel_with_only_failed_row_without_void_returns_403(): void {
		// Arrange: no items and a declined row: no money held, but the row keeps it from being an empty cart.
		$order_id = $this->make_order( 'pos-open', 0 );
		Ledger_Seed::rows( wc_get_order( $order_id ), array( $this->card_row( 'failed' ) ), false );
		$this->deny( Sale_Action_Guard::VOID );
		$status   = wc_get_order( $order_id )->get_status();
		$revision = $this->order_revision( $order_id );

		// Act.
		$response = $this->push_status( $order_id, 'cancelled' );

		// Assert.
		$this->assert_refused( $response, 'wcpos_void_not_permitted', 'You are not allowed to void sales.', $order_id, $revision, $status, 0 );
	}

	public function test_void_cancel_with_only_sent_attempt_without_refund_returns_403(): void {
		// Arrange: no ledger row, but a gateway attempt whose outcome is unknown may have taken money.
		$order_id = $this->make_order( 'pos-open', 1 );
		Ledger_Seed::attempt( wc_get_order( $order_id ), wp_generate_uuid4(), 'pos_cash', 'sent' );
		$this->assertTrue( current_user_can( Sale_Action_Guard::VOID ) );
		$this->deny( Sale_Action_Guard::REFUND );
		$status   = wc_get_order( $order_id )->get_status();
		$revision = $this->order_revision( $order_id );

		// Act.
		$response = $this->push_status( $order_id, 'cancelled' );

		// Assert.
		$this->assert_refused( $response, 'wcpos_refund_not_permitted', 'You are not allowed to refund sales.', $order_id, $revision, $status, 1 );
	}

	public function test_void_cancel_with_only_cancelled_attempt_with_void_without_refund_applies(): void {
		// Arrange: the gateway answered the only attempt failed, so no money is held.
		$order_id = $this->make_order( 'pos-open', 1 );
		Ledger_Seed::attempt( wc_get_order( $order_id ), wp_generate_uuid4(), 'pos_cash', 'cancelled' );
		$this->assertTrue( current_user_can( Sale_Action_Guard::VOID ) );
		$this->deny( Sale_Action_Guard::REFUND );

		// Act.
		$response = $this->push_status( $order_id, 'cancelled' );

		// Assert.
		$this->assertSame( 200, $response->get_status(), 'Response: ' . wp_json_encode( $response->get_data() ) );
		$this->assertSame( 'cancelled', wc_get_order( $order_id )->get_status() );
	}

	public function test_void_cancel_with_only_a_refund_without_refund_capability_returns_403(): void {
		// Arrange: a held sale refunded in part outside the ledger: no row, no date_paid, no paid status, no transaction id.
		$order_id = $this->make_order( 'on-hold', 1 );
		$this->assertNotWPError(
			wc_create_refund(
				array(
					'order_id' => $order_id,
					'amount'   => '1.00',
					'reason'   => 'test',
				)
			)
		);
		$order = wc_get_order( $order_id );
		$this->assertNull( $order->get_date_paid( 'edit' ) );
		$this->assertFalse( $order->is_paid() );
		$this->assertSame( '', (string) $order->get_transaction_id( 'edit' ) );
		$this->assertSame( array(), Ledger::instance()->read( $order ) );
		$this->assertCount( 1, $order->get_refunds() );
		$this->assertTrue( current_user_can( Sale_Action_Guard::VOID ) );
		$this->deny( Sale_Action_Guard::REFUND );
		$status   = $order->get_status();
		$revision = $this->order_revision( $order_id );

		// Act.
		$response = $this->push_status( $order_id, 'cancelled' );

		// Assert.
		$this->assert_refused( $response, 'wcpos_refund_not_permitted', 'You are not allowed to refund sales.', $order_id, $revision, $status, 1 );
	}

	public function test_void_cancel_with_only_a_superseded_attempt_without_refund_returns_403(): void {
		// Arrange: no ledger row, but a superseded attempt may still have been paid at the gateway.
		$order_id = $this->make_order( 'pos-open', 1 );
		Ledger_Seed::attempt( wc_get_order( $order_id ), wp_generate_uuid4(), 'pos_cash', 'superseded' );
		$this->assertTrue( current_user_can( Sale_Action_Guard::VOID ) );
		$this->deny( Sale_Action_Guard::REFUND );
		$status   = wc_get_order( $order_id )->get_status();
		$revision = $this->order_revision( $order_id );

		// Act.
		$response = $this->push_status( $order_id, 'cancelled' );

		// Assert.
		$this->assert_refused( $response, 'wcpos_refund_not_permitted', 'You are not allowed to refund sales.', $order_id, $revision, $status, 1 );
	}

	public function test_void_cancel_with_only_a_transaction_id_without_refund_returns_403(): void {
		// Arrange: no ledger row and no attempt, but a gateway transaction id on the order.
		$order_id = $this->make_order( 'pos-open', 1 );
		$order    = wc_get_order( $order_id );
		$order->set_transaction_id( 'ch_test' );
		$order->save();
		$this->assertNull( wc_get_order( $order_id )->get_date_paid( 'edit' ) );
		$this->assertTrue( current_user_can( Sale_Action_Guard::VOID ) );
		$this->deny( Sale_Action_Guard::REFUND );
		$status   = wc_get_order( $order_id )->get_status();
		$revision = $this->order_revision( $order_id );

		// Act.
		$response = $this->push_status( $order_id, 'cancelled' );

		// Assert.
		$this->assert_refused( $response, 'wcpos_refund_not_permitted', 'You are not allowed to refund sales.', $order_id, $revision, $status, 1 );
	}

	public function test_void_cancel_with_only_date_paid_without_refund_returns_403(): void {
		// Arrange: no ledger row, no attempt and an unpaid status, but WooCommerce recorded a payment date.
		$order_id = $this->make_order( 'pos-open', 1 );
		$order    = wc_get_order( $order_id );
		$order->set_date_paid( time() );
		$order->save();
		$this->assertFalse( wc_get_order( $order_id )->is_paid() );
		$this->assertSame( '', (string) wc_get_order( $order_id )->get_transaction_id( 'edit' ) );
		$this->assertTrue( current_user_can( Sale_Action_Guard::VOID ) );
		$this->deny( Sale_Action_Guard::REFUND );
		$status   = wc_get_order( $order_id )->get_status();
		$revision = $this->order_revision( $order_id );

		// Act.
		$response = $this->push_status( $order_id, 'cancelled' );

		// Assert.
		$this->assert_refused( $response, 'wcpos_refund_not_permitted', 'You are not allowed to refund sales.', $order_id, $revision, $status, 1 );
	}

	public function test_order_status_create_pos_open_without_capability_creates(): void {
		// Arrange.
		$this->deny( Sale_Action_Guard::ORDER_STATUS );
		$this->deny( Sale_Action_Guard::REOPEN );
		$payload = array(
			'status'     => 'pos-open',
			'line_items' => array(
				array(
					'product_id' => $this->product()->get_id(),
					'quantity'   => 1,
				),
			),
			'meta_data'  => $this->uuid_meta(),
		);

		// Act.
		$response = $this->push_envelope( 'create', $payload );

		// Assert.
		$this->assertSame( 201, $response->get_status(), 'Response: ' . wp_json_encode( $response->get_data() ) );
		$order_id = $this->order_id_for_uuid( self::REC );
		$this->assertNotSame( 0, $order_id );
		$this->assertSame( 'pos-open', wc_get_order( $order_id )->get_status() );
	}

	public function test_order_status_unpark_pending_to_pos_open_without_capabilities_applies(): void {
		// Arrange.
		$order_id = $this->make_order( 'pending', 1 );
		$this->deny( Sale_Action_Guard::ORDER_STATUS );
		$this->deny( Sale_Action_Guard::REOPEN );

		// Act.
		$response = $this->push_status( $order_id, 'pos-open' );

		// Assert.
		$this->assertSame( 200, $response->get_status(), 'Response: ' . wp_json_encode( $response->get_data() ) );
		$this->assertSame( 'pos-open', wc_get_order( $order_id )->get_status() );
	}

	public function test_order_status_open_to_on_hold_without_capability_returns_403(): void {
		// Arrange.
		$order_id = $this->make_order( 'pos-open', 1 );
		$this->deny( Sale_Action_Guard::ORDER_STATUS );
		$revision = $this->order_revision( $order_id );

		// Act.
		$response = $this->push_status( $order_id, 'on-hold' );

		// Assert.
		$this->assert_refused( $response, 'wcpos_order_status_not_permitted', "You are not allowed to change an order's status.", $order_id, $revision, 'pos-open', 1 );
	}

	public function test_order_status_open_to_pending_without_capability_returns_403(): void {
		// Arrange.
		$order_id = $this->make_order( 'pos-open', 1 );
		$this->deny( Sale_Action_Guard::ORDER_STATUS );
		$revision = $this->order_revision( $order_id );

		// Act.
		$response = $this->push_status( $order_id, 'pending' );

		// Assert.
		$this->assert_refused( $response, 'wcpos_order_status_not_permitted', "You are not allowed to change an order's status.", $order_id, $revision, 'pos-open', 1 );
	}

	public function test_order_status_create_on_hold_without_capability_returns_403(): void {
		// Arrange.
		$this->deny( Sale_Action_Guard::ORDER_STATUS );
		$payload = array(
			'status'     => 'on-hold',
			'line_items' => array(
				array(
					'product_id' => $this->product()->get_id(),
					'quantity'   => 1,
				),
			),
			'meta_data'  => $this->uuid_meta( self::REC_2 ),
		);

		// Act.
		$response = $this->push_envelope( 'create', $payload, null, self::REC_2 );

		// Assert: refused, and no order was created.
		$this->assertSame( 403, $response->get_status(), 'Response: ' . wp_json_encode( $response->get_data() ) );
		$this->assertSame( 'wcpos_order_status_not_permitted', $response->get_data()['code'] );
		$this->assertSame( "You are not allowed to change an order's status.", $response->get_data()['message'] );
		$this->assertSame( 0, $this->order_id_for_uuid( self::REC_2 ) );
	}

	public function test_order_status_echoed_status_with_line_change_without_capability_applies(): void {
		// Arrange.
		$order_id = $this->make_order( 'pos-open', 1 );
		$this->deny( Sale_Action_Guard::ORDER_STATUS );
		$lines = array(
			'line_items' => array(
				array(
					'id'       => $this->first_item_id( $order_id ),
					'quantity' => 2,
				),
			),
		);

		// Act.
		$response = $this->push_status( $order_id, 'pos-open', $lines );

		// Assert.
		$this->assertSame( 200, $response->get_status(), 'Response: ' . wp_json_encode( $response->get_data() ) );
		$this->assertSame( 2, $this->first_item_quantity( $order_id ) );
		$this->assertSame( 'pos-open', wc_get_order( $order_id )->get_status() );
	}

	public function test_order_status_echoed_on_hold_with_line_change_without_capabilities_applies(): void {
		// Arrange: a held sale, re-synced with its own status and a line change.
		$order_id = $this->make_order( 'on-hold', 1 );
		$this->deny_all();
		$lines = array(
			'line_items' => array(
				array(
					'id'       => $this->first_item_id( $order_id ),
					'quantity' => 2,
				),
			),
		);

		// Act.
		$response = $this->push_status( $order_id, 'on-hold', $lines );

		// Assert.
		$this->assertSame( 200, $response->get_status(), 'Response: ' . wp_json_encode( $response->get_data() ) );
		$this->assertSame( 2, $this->first_item_quantity( $order_id ) );
		$this->assertSame( 'on-hold', wc_get_order( $order_id )->get_status() );
	}

	public function test_reopen_completed_sale_without_capability_returns_403(): void {
		// Arrange.
		$order_id = $this->completed_sale();
		$this->deny( Sale_Action_Guard::REOPEN );
		$revision = $this->order_revision( $order_id );

		// Act.
		$response = $this->push_status( $order_id, 'pos-open' );

		// Assert.
		$this->assert_refused( $response, 'wcpos_reopen_not_permitted', 'You are not allowed to reopen or edit a completed sale.', $order_id, $revision, 'completed', 1 );
	}

	public function test_reopen_paid_completed_sale_with_capability_passes_the_guard_and_is_refused_as_paid(): void {
		// Arrange.
		$this->assertTrue( current_user_can( Sale_Action_Guard::REOPEN ) );
		$order_id = $this->completed_sale();

		// Act.
		$response = $this->push_status( $order_id, 'pos-open' );

		// Assert: past the permission, a paid sale is refunded, not reopened (#3184).
		$this->assertSame( 422, $response->get_status(), 'Response: ' . wp_json_encode( $response->get_data() ) );
		$this->assertSame( 'wcpos_reopen_paid', $response->get_data()['code'] );
		$this->assertSame( 'completed', wc_get_order( $order_id )->get_status() );
	}

	public function test_reopen_with_line_edit_without_capability_returns_403_not_422(): void {
		// Arrange.
		$order_id = $this->completed_sale();
		$this->deny( Sale_Action_Guard::REOPEN );
		$revision = $this->order_revision( $order_id );
		$lines    = array(
			'line_items' => array(
				array(
					'id'       => $this->first_item_id( $order_id ),
					'quantity' => 2,
				),
			),
		);

		// Act.
		$response = $this->push_status( $order_id, 'pos-open', $lines );

		// Assert.
		$this->assertNotSame( 'reopen_required', $response->get_data()['code'] ?? null );
		$this->assert_refused( $response, 'wcpos_reopen_not_permitted', 'You are not allowed to reopen or edit a completed sale.', $order_id, $revision, 'completed', 1 );
		$this->assertSame( 1, $this->first_item_quantity( $order_id ) );
	}

	/** Added beyond the spec's table: kills M5, which T22 cannot (a reopen with a line edit is not a 422). */
	public function test_reopen_with_currency_change_without_capability_returns_403_not_422(): void {
		// Arrange: a paid sale, so money_gate() would answer 422 `wcpos_currency_locked` for a currency change.
		$order_id = $this->completed_sale();
		$this->deny( Sale_Action_Guard::REOPEN );
		$revision = $this->order_revision( $order_id );
		$currency = 'EUR' === wc_get_order( $order_id )->get_currency() ? 'GBP' : 'EUR';

		// Act.
		$response = $this->push_status( $order_id, 'pos-open', array( 'currency' => $currency ) );

		// Assert.
		$this->assertNotSame( 'wcpos_currency_locked', $response->get_data()['code'] ?? null );
		$this->assert_refused( $response, 'wcpos_reopen_not_permitted', 'You are not allowed to reopen or edit a completed sale.', $order_id, $revision, 'completed', 1 );
	}

	public function test_reopen_completed_to_pending_with_order_status_only_returns_403(): void {
		// Arrange.
		$order_id = $this->completed_sale();
		$this->deny( Sale_Action_Guard::REOPEN );
		$this->assertTrue( current_user_can( Sale_Action_Guard::ORDER_STATUS ) );
		$revision = $this->order_revision( $order_id );

		// Act.
		$response = $this->push_status( $order_id, 'pending' );

		// Assert.
		$this->assert_refused( $response, 'wcpos_reopen_not_permitted', 'You are not allowed to reopen or edit a completed sale.', $order_id, $revision, 'completed', 1 );
	}

	public function test_void_cancel_completed_sale_without_refund_capability_returns_403(): void {
		// Arrange.
		$order_id = $this->completed_sale();
		$this->assertTrue( current_user_can( Sale_Action_Guard::VOID ) );
		$this->deny( Sale_Action_Guard::REFUND );
		$revision = $this->order_revision( $order_id );

		// Act.
		$response = $this->push_status( $order_id, 'cancelled' );

		// Assert.
		$this->assert_refused( $response, 'wcpos_refund_not_permitted', 'You are not allowed to refund sales.', $order_id, $revision, 'completed', 1 );
	}

	public function test_void_stale_cancel_without_capability_returns_409(): void {
		// Arrange.
		$order_id = $this->make_order( 'pos-open', 1 );
		$this->deny( Sale_Action_Guard::VOID );
		$payload = array(
			'status'    => 'cancelled',
			'meta_data' => $this->uuid_meta(),
		);

		// Act.
		$response = $this->push_envelope( 'update', $payload, 'sha256:stale' );

		// Assert.
		$this->assertSame( 409, $response->get_status(), 'Response: ' . wp_json_encode( $response->get_data() ) );
		$this->assertSame( 'woo_rxdb_sync_conflict', $response->get_data()['code'] );
		$this->assertSame( 'pos-open', wc_get_order( $order_id )->get_status() );
	}

	public function test_void_stale_delete_without_capability_returns_409(): void {
		// Arrange.
		$order_id = $this->make_order( 'pos-open', 1 );
		$this->deny( Sale_Action_Guard::VOID );

		// Act.
		$response = $this->push_delete( $order_id, 'sha256:stale' );

		// Assert.
		$this->assertSame( 409, $response->get_status(), 'Response: ' . wp_json_encode( $response->get_data() ) );
		$this->assertSame( 'woo_rxdb_sync_conflict', $response->get_data()['code'] );
		$this->assertSame( 'pos-open', wc_get_order( $order_id )->get_status() );
	}

	/** An open sale whose only item is the given fee or shipping line: no product line, no money. */
	protected function make_order_with_only( \WC_Order_Item $item ): int {
		$order_id = $this->make_order( 'pos-open', 0 );
		$order    = wc_get_order( $order_id );
		$order->add_item( $item );
		$order->calculate_totals();
		$order->save();

		return $order_id;
	}

	protected function fee_line(): \WC_Order_Item_Fee {
		$fee = new \WC_Order_Item_Fee();
		$fee->set_name( 'Service' );
		$fee->set_amount( '5.00' );
		$fee->set_total( '5.00' );

		return $fee;
	}

	protected function shipping_line(): \WC_Order_Item_Shipping {
		$shipping = new \WC_Order_Item_Shipping();
		$shipping->set_method_title( 'Flat rate' );
		$shipping->set_method_id( 'flat_rate' );
		$shipping->set_total( '5.00' );

		return $shipping;
	}

	public function test_void_delete_completed_sale_without_refund_capability_returns_403(): void {
		// Arrange.
		$order_id = $this->completed_sale();
		$this->assertTrue( current_user_can( Sale_Action_Guard::VOID ) );
		$this->deny( Sale_Action_Guard::REFUND );
		$revision = $this->order_revision( $order_id );

		// Act.
		$response = $this->push_delete( $order_id );

		// Assert: refused, and the order is not trashed.
		$this->assert_refused( $response, 'wcpos_refund_not_permitted', 'You are not allowed to refund sales.', $order_id, $revision, 'completed', 1 );
	}

	public function test_void_delete_open_sale_with_captured_row_without_refund_capability_returns_403(): void {
		// Arrange: an open sale with a captured cash row staged on it.
		$order_id = $this->make_order( 'pos-open', 1 );
		$captured = $this->cash_payment( '5.00' ) + array(
			'status'       => 'captured',
			'kind'         => 'cash',
			'capture_mode' => 'manual',
		);
		Ledger_Seed::rows( wc_get_order( $order_id ), array( $captured ), false );
		$this->assertTrue( current_user_can( Sale_Action_Guard::VOID ) );
		$this->deny( Sale_Action_Guard::REFUND );
		$rows     = Ledger::instance()->read( wc_get_order( $order_id ) );
		$revision = $this->order_revision( $order_id );

		// Act.
		$response = $this->push_delete( $order_id );

		// Assert: refused, the order is not trashed and its ledger is untouched.
		$this->assert_refused( $response, 'wcpos_refund_not_permitted', 'You are not allowed to refund sales.', $order_id, $revision, 'pos-open', 1 );
		$this->assertSame( $rows, Ledger::instance()->read( wc_get_order( $order_id ) ) );
	}

	public function test_void_delete_completed_sale_with_both_capabilities_trashes(): void {
		// Arrange.
		$order_id = $this->completed_sale();
		$this->assertTrue( current_user_can( Sale_Action_Guard::VOID ) );
		$this->assertTrue( current_user_can( Sale_Action_Guard::REFUND ) );

		// Act.
		$response = $this->push_delete( $order_id );
		$data     = (array) $response->get_data(); // A delete answers with an object body.
		$code     = $data['code'] ?? null;

		// Assert: neither permission refuses it, and the sale is trashed.
		$this->assertNotSame( 'wcpos_void_not_permitted', $code );
		$this->assertNotSame( 'wcpos_refund_not_permitted', $code );
		$this->assertSame( 200, $response->get_status(), 'Response: ' . wp_json_encode( $response->get_data() ) );
		$this->assertSame( 'trash', wc_get_order( $order_id )->get_status() );
	}

	public function test_void_cancel_fee_only_sale_without_capability_returns_403(): void {
		// Arrange: no product line, but a fee line makes it more than an empty cart.
		$order_id = $this->make_order_with_only( $this->fee_line() );
		$this->deny( Sale_Action_Guard::VOID );
		$revision = $this->order_revision( $order_id );

		// Act.
		$response = $this->push_status( $order_id, 'cancelled' );

		// Assert.
		$this->assert_refused( $response, 'wcpos_void_not_permitted', 'You are not allowed to void sales.', $order_id, $revision, 'pos-open', 0 );
		$this->assertCount( 1, wc_get_order( $order_id )->get_items( 'fee' ) );
	}

	public function test_void_cancel_shipping_only_sale_without_capability_returns_403(): void {
		// Arrange: no product line, but a shipping line makes it more than an empty cart.
		$order_id = $this->make_order_with_only( $this->shipping_line() );
		$this->deny( Sale_Action_Guard::VOID );
		$revision = $this->order_revision( $order_id );

		// Act.
		$response = $this->push_status( $order_id, 'cancelled' );

		// Assert.
		$this->assert_refused( $response, 'wcpos_void_not_permitted', 'You are not allowed to void sales.', $order_id, $revision, 'pos-open', 0 );
		$this->assertCount( 1, wc_get_order( $order_id )->get_items( 'shipping' ) );
	}

	public function test_void_delete_fee_only_sale_without_capability_returns_403(): void {
		// Arrange.
		$order_id = $this->make_order_with_only( $this->fee_line() );
		$this->deny( Sale_Action_Guard::VOID );
		$revision = $this->order_revision( $order_id );

		// Act.
		$response = $this->push_delete( $order_id );

		// Assert: refused, and the order is not trashed.
		$this->assert_refused( $response, 'wcpos_void_not_permitted', 'You are not allowed to void sales.', $order_id, $revision, 'pos-open', 0 );
		$this->assertCount( 1, wc_get_order( $order_id )->get_items( 'fee' ) );
	}

	public function test_void_cancel_with_only_pending_row_without_refund_returns_403(): void {
		// Arrange: a pending card leg may still take money, so it counts as money held.
		$order_id = $this->make_order( 'pos-open', 1 );
		Ledger_Seed::rows( wc_get_order( $order_id ), array( $this->card_row( 'pending' ) ), false );
		$this->assertTrue( current_user_can( Sale_Action_Guard::VOID ) );
		$this->deny( Sale_Action_Guard::REFUND );
		$status   = wc_get_order( $order_id )->get_status();
		$revision = $this->order_revision( $order_id );

		// Act.
		$response = $this->push_status( $order_id, 'cancelled' );

		// Assert.
		$this->assert_refused( $response, 'wcpos_refund_not_permitted', 'You are not allowed to refund sales.', $order_id, $revision, $status, 1 );
	}

	public function test_void_cancel_with_only_authorized_row_without_refund_returns_403(): void {
		// Arrange: an authorized card leg holds money until it is captured or released.
		$order_id = $this->make_order( 'pos-open', 1 );
		Ledger_Seed::rows( wc_get_order( $order_id ), array( $this->card_row( 'authorized' ) ), false );
		$this->assertTrue( current_user_can( Sale_Action_Guard::VOID ) );
		$this->deny( Sale_Action_Guard::REFUND );
		$status   = wc_get_order( $order_id )->get_status();
		$revision = $this->order_revision( $order_id );

		// Act.
		$response = $this->push_status( $order_id, 'cancelled' );

		// Assert.
		$this->assert_refused( $response, 'wcpos_refund_not_permitted', 'You are not allowed to refund sales.', $order_id, $revision, $status, 1 );
	}

	/**
	 * Register a stand-in for Pro's read-only `stored_value` field on `shop_order` (Pro
	 * `includes/Stored_Value/Order_Field.php`): the stored-value lines each plugin keeps, for this order only.
	 */
	protected function stored_value_lines( int $order_id, array $amounts ): void {
		register_rest_field(
			'shop_order',
			'stored_value',
			array(
				'get_callback' => static function ( array $data ) use ( $order_id, $amounts ): array {
					if ( (int) ( $data['id'] ?? 0 ) !== $order_id ) {
						return array();
					}
					$lines = array();
					foreach ( $amounts as $n => $amount ) {
						$lines[] = array(
							'extension'   => 'fake',
							'kind'        => 'coupon',
							'line_id'     => (string) ( 900 + $n ),
							'code'        => '…FAKE',
							'display'     => 'Store credit …FAKE',
							'amount'      => $amount,
							'order_shape' => 'discount',
						);
					}
					return $lines;
				},
				'schema'       => array(
					'type'     => 'array',
					'context'  => array( 'view', 'edit' ),
					'readonly' => true,
				),
			)
		);
	}

	public function test_void_cancel_open_sale_with_stored_value_without_refund_capability_returns_403(): void {
		// Arrange: an open sale that holds 10.00 of store credit and no ledger row.
		$order_id = $this->make_order( 'pos-open', 1 );
		$this->stored_value_lines( $order_id, array( '10.00' ) );
		$this->assertTrue( current_user_can( Sale_Action_Guard::VOID ) );
		$this->deny( Sale_Action_Guard::REFUND );
		$revision = $this->order_revision( $order_id );

		// Act.
		$response = $this->push_status( $order_id, 'cancelled' );

		// Assert: cancelling gives the balance back, so it is a refund.
		$this->assert_refused( $response, 'wcpos_refund_not_permitted', 'You are not allowed to refund sales.', $order_id, $revision, 'pos-open', 1 );
	}

	public function test_void_delete_open_sale_with_stored_value_without_refund_capability_returns_403(): void {
		// Arrange.
		$order_id = $this->make_order( 'pos-open', 1 );
		$this->stored_value_lines( $order_id, array( '10.00' ) );
		$this->assertTrue( current_user_can( Sale_Action_Guard::VOID ) );
		$this->deny( Sale_Action_Guard::REFUND );
		$revision = $this->order_revision( $order_id );

		// Act.
		$response = $this->push_delete( $order_id );

		// Assert: refused, and the order is not trashed.
		$this->assert_refused( $response, 'wcpos_refund_not_permitted', 'You are not allowed to refund sales.', $order_id, $revision, 'pos-open', 1 );
	}

	public function test_void_delete_itemless_sale_with_stored_value_without_capability_returns_403(): void {
		// Arrange: no items and no ledger row, but 5.00 of store credit, so it is not an empty cart.
		$order_id = $this->make_order( 'pos-open', 0 );
		$this->stored_value_lines( $order_id, array( '5.00' ) );
		$this->deny( Sale_Action_Guard::VOID );
		$revision = $this->order_revision( $order_id );

		// Act.
		$response = $this->push_delete( $order_id );

		// Assert: refused, and the order is not trashed.
		$this->assert_refused( $response, 'wcpos_void_not_permitted', 'You are not allowed to void sales.', $order_id, $revision, 'pos-open', 0 );
	}

	public function test_void_cancel_open_sale_with_stored_value_with_both_capabilities_cancels(): void {
		// Arrange.
		$order_id = $this->make_order( 'pos-open', 1 );
		$this->stored_value_lines( $order_id, array( '10.00' ) );
		$this->assertTrue( current_user_can( Sale_Action_Guard::VOID ) );
		$this->assertTrue( current_user_can( Sale_Action_Guard::REFUND ) );

		// Act.
		$response = $this->push_status( $order_id, 'cancelled' );

		// Assert.
		$this->assertSame( 200, $response->get_status(), 'Response: ' . wp_json_encode( $response->get_data() ) );
		$this->assertSame( 'cancelled', wc_get_order( $order_id )->get_status() );
	}

	public function test_void_cancel_with_only_zero_stored_value_lines_with_void_without_refund_cancels(): void {
		// Arrange: the stored-value lines hold nothing.
		$order_id = $this->make_order( 'pos-open', 1 );
		$this->stored_value_lines( $order_id, array( '0.00', '0' ) );
		$this->deny( Sale_Action_Guard::REFUND );

		// Act.
		$response = $this->push_status( $order_id, 'cancelled' );

		// Assert: the void capability alone suffices.
		$this->assertSame( 200, $response->get_status(), 'Response: ' . wp_json_encode( $response->get_data() ) );
		$this->assertSame( 'cancelled', wc_get_order( $order_id )->get_status() );
	}

	public function test_void_cancel_when_another_order_holds_stored_value_with_void_without_refund_cancels(): void {
		// Arrange: the stored value is on a different order.
		$order_id = $this->make_order( 'pos-open', 1 );
		$this->stored_value_lines( $order_id + 1000, array( '10.00' ) );
		$this->deny( Sale_Action_Guard::REFUND );

		// Act.
		$response = $this->push_status( $order_id, 'cancelled' );

		// Assert.
		$this->assertSame( 200, $response->get_status(), 'Response: ' . wp_json_encode( $response->get_data() ) );
		$this->assertSame( 'cancelled', wc_get_order( $order_id )->get_status() );
	}

	/** The uuid meta plus one `_pos_store` entry, as the till's order sheet sends it. */
	private function store_meta( string $store ): array {
		return array(
			'meta_data' => array_merge(
				$this->uuid_meta(),
				array(
					array(
						'key'   => '_pos_store',
						'value' => $store,
					),
				)
			),
		);
	}

	/** The order's "POS store changed" notes. */
	private function store_change_notes( int $order_id ): array {
		return array_values(
			array_filter(
				array_map( static fn( $note ) => $note->content, wc_get_order_notes( array( 'order_id' => $order_id ) ) ),
				static fn( $content ) => 0 === strpos( $content, 'POS store changed' )
			)
		);
	}

	private function reattributions( int $order_id ): array {
		return ( new \WCPOS\WooCommercePOS\Services\Fiscal_Record_Store() )->list(
			array(
				'order_id' => $order_id,
				'type'     => 'reattribution',
			)
		);
	}

	public function test_store_zero_on_an_order_without_a_store_is_not_a_store_change(): void {
		// Arrange: a Free order carries no `_pos_store`; the till's order sheet sends '0' (the default store).
		$order_id = $this->make_order( 'pos-open', 1 );
		$this->assertFalse( wc_get_order( $order_id )->meta_exists( '_pos_store' ) );

		// Act.
		$response = $this->push_status( $order_id, 'cancelled', $this->store_meta( '0' ) );

		// Assert: the status change applies, the store is left as it was and no note says it moved.
		$this->assertSame( 200, $response->get_status(), 'Response: ' . wp_json_encode( $response->get_data() ) );
		$this->assertSame( 'cancelled', wc_get_order( $order_id )->get_status() );
		$this->assertSame( array(), $this->store_change_notes( $order_id ) );
		$this->assertFalse( wc_get_order( $order_id )->meta_exists( '_pos_store' ) );
	}

	public function test_store_zero_on_a_paid_sale_without_a_store_writes_no_reattribution(): void {
		// Arrange.
		$order_id = $this->completed_sale();
		$this->assertFalse( wc_get_order( $order_id )->meta_exists( '_pos_store' ) );

		// Act.
		$response = $this->push_status( $order_id, 'completed', $this->store_meta( '0' ) );

		// Assert.
		$this->assertSame( 200, $response->get_status(), 'Response: ' . wp_json_encode( $response->get_data() ) );
		$this->assertSame( 'completed', wc_get_order( $order_id )->get_status() );
		$this->assertSame( array(), $this->reattributions( $order_id ) );
		$this->assertSame( array(), $this->store_change_notes( $order_id ) );
		$this->assertFalse( wc_get_order( $order_id )->meta_exists( '_pos_store' ) );
	}

	public function test_a_real_store_change_on_a_paid_sale_still_notes_and_reattributes(): void {
		// Arrange.
		$order_id = $this->completed_sale();
		$order    = wc_get_order( $order_id );
		$order->update_meta_data( '_pos_store', '12' );
		$order->save();

		// Act.
		$response = $this->push_status( $order_id, 'completed', $this->store_meta( '13' ) );

		// Assert.
		$this->assertSame( 200, $response->get_status(), 'Response: ' . wp_json_encode( $response->get_data() ) );
		$this->assertSame( '13', wc_get_order( $order_id )->get_meta( '_pos_store' ) );
		$this->assertSame( array( 'POS store changed from Store #12 to Store #13.' ), $this->store_change_notes( $order_id ) );
		$records = $this->reattributions( $order_id );
		$this->assertCount( 1, $records );
		$this->assertSame(
			array(
				array(
					'field' => 'store',
					'from'  => '12',
					'to'    => '13',
				),
			),
			$records[0]['payload']['changes']
		);
	}
}
