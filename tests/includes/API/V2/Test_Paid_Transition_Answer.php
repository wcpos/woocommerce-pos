<?php
/**
 * Payment response after a listener moves a paid order to review.
 *
 * @package WCPOS\WooCommercePOS\Tests\API\V2
 */

namespace WCPOS\WooCommercePOS\Tests\API\V2;

use Automattic\WooCommerce\RestApi\UnitTests\Helpers\OrderHelper;
use WCPOS\WooCommercePOS\Payments\Contract\Ledger;
use WCPOS\WooCommercePOS\Tests\API\WCPOS_REST_Unit_Test_Case;
use WCPOS\WooCommercePOS\Tests\Helpers\Money_Route_Envelope;

/** Tests the first record response for a held order. */
class Test_Paid_Transition_Answer extends WCPOS_REST_Unit_Test_Case {
	use Money_Route_Envelope;

	private int $held_order_id = 0;

	public function setUp(): void {
		parent::setUp();
		add_action( 'woocommerce_order_status_completed', array( $this, 'hold_for_review' ) );
		add_action( 'woocommerce_order_status_processing', array( $this, 'hold_for_review' ) );
	}

	public function tearDown(): void {
		remove_action( 'woocommerce_order_status_completed', array( $this, 'hold_for_review' ) );
		remove_action( 'woocommerce_order_status_processing', array( $this, 'hold_for_review' ) );
		parent::tearDown();
	}

	public function hold_for_review( $order_id ): void {
		if ( (int) $order_id === $this->held_order_id ) {
			wc_get_order( $order_id )->update_status( 'on-hold' );
		}
	}

	public function test_record_when_a_listener_holds_the_paid_order_answers_the_stored_payment(): void {
		// Arrange.
		$order               = $this->create_pos_order();
		$id                  = $order->get_id();
		$this->held_order_id = $id;
		$payment             = $this->payment();
		$before              = did_action( 'woocommerce_payment_complete' );

		// Act.
		$response = $this->post( $order, $this->envelope( $order, array( 'payment' => $payment ) ) );

		// Assert.
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( $payment['id'], $response->get_data()['payment']['id'] );
		$this->assertSame( 'captured', $response->get_data()['payment']['status'] );
		$this->assertSame( 'on-hold', $response->get_data()['order']['status'] );
		$this->assertSame( 'on-hold', wc_get_order( $id )->get_status() );
		$this->assertCount( 1, $this->captured( $id ) );
		$this->assertSame( 1, did_action( 'woocommerce_payment_complete' ) - $before );
		$this->assertArrayHasKey( 'revision', $response->get_data() );
	}

	/** A paid status that was never saved keeps the retryable 409, with the payment stored once. */
	public function test_record_whose_paid_status_was_never_saved_keeps_the_retryable_conflict(): void {
		// Arrange.
		$order   = $this->create_pos_order();
		$payment = $this->payment();
		$refuse  = static fn() => array();
		add_filter( 'woocommerce_valid_order_statuses_for_payment_complete', $refuse, PHP_INT_MAX );

		// Act.
		try {
			$response = $this->post( $order, $this->envelope( $order, array( 'payment' => $payment ) ) );
		} finally {
			remove_filter( 'woocommerce_valid_order_statuses_for_payment_complete', $refuse, PHP_INT_MAX );
		}

		// Assert.
		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( 'woo_rxdb_sync_record_locked', $response->get_data()['code'] );
		$this->assertCount( 1, $this->captured( $order->get_id() ) );
	}

	private function create_pos_order(): \WC_Order {
		$order = OrderHelper::create_order();
		$order->set_created_via( 'woocommerce-pos' );
		$order->set_status( 'pos-open' );
		$order->set_total( '92.95' );
		$order->save();

		return $order;
	}

	private function payment( string $amount = '92.95' ): array {
		return array(
			'id'        => wp_generate_uuid4(),
			'method_id' => 'pos_cash',
			'amount'    => $amount,
			'currency'  => 'USD',
		);
	}

	private function post( \WC_Order $order, array $body ): \WP_REST_Response {
		$request = $this->wp_rest_post_request( '/wcpos/v2/orders/' . $order->get_id() . '/payments' );
		$request->set_body_params( $body );

		return $this->server->dispatch( $request );
	}

	private function captured( int $order_id ): array {
		$rows = Ledger::instance()->read( wc_get_order( $order_id ) );
		return array_values( array_filter( $rows, static fn( $row ) => 'captured' === $row['status'] ) );
	}
}
