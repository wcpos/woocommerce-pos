<?php
/**
 * Cash payment responses when a listener holds the order during its paid transition.
 *
 * @package WCPOS\WooCommercePOS\Tests\API\V2
 */

namespace WCPOS\WooCommercePOS\Tests\API\V2;

use Automattic\WooCommerce\RestApi\UnitTests\Helpers\OrderHelper;
use WCPOS\WooCommercePOS\Payments\Contract\Ledger;
use WCPOS\WooCommercePOS\Tests\API\WCPOS_REST_Unit_Test_Case;
use WCPOS\WooCommercePOS\Tests\Helpers\Money_Route_Envelope;

/** Tests the first record, its replay, and a new tender on the held order. */
class Test_Paid_Transition_Held extends WCPOS_REST_Unit_Test_Case {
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
			wc_get_order( $order_id )->update_status( 'on-hold', 'Held for review by a listener.' );
		}
	}

	/**
	 * The payment is stored, so the answer must not tell the till it was not.
	 * This test fails until the fix lands.
	 */
	public function test_record_when_a_listener_holds_the_order_answers_the_stored_payment(): void {
		// Arrange.
		$order               = $this->create_pos_order();
		$id                  = $order->get_id();
		$this->held_order_id = $id;
		$payment             = $this->payment();
		$body                = $this->envelope( $order, array( 'payment' => $payment ) );

		// Act.
		$response = $this->post( $order, $body );

		// Assert.
		$this->assertCount( 1, $this->captured( $id ) );
		$this->assertSame( 'on-hold', wc_get_order( $id )->get_status() );
		$this->assertNotNull( wc_get_order( $id )->get_date_paid() );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'captured', $response->get_data()['payment']['status'] );
		$this->assertSame( $payment['id'], $response->get_data()['payment']['id'] );
	}

	/** Replaying the till's command leaves the original capture in place. */
	public function test_record_resent_after_a_held_paid_transition_takes_no_second_payment(): void {
		// Arrange.
		$order               = $this->create_pos_order();
		$id                  = $order->get_id();
		$this->held_order_id = $id;
		$payment             = $this->payment();
		$body                = $this->envelope( $order, array( 'payment' => $payment ) );
		$this->post( $order, $body );

		// Act.
		$again = $this->post( $order, $body );

		// Assert.
		$this->assertSame( 200, $again->get_status() );
		$this->assertCount( 1, $this->captured( $id ) );
		$this->assertSame( $payment['id'], $this->captured( $id )[0]['id'] );
	}

	/** A fresh tender cannot capture money again on the held, paid order. */
	public function test_a_new_tender_after_a_held_paid_transition_is_refused_as_already_paid(): void {
		// Arrange.
		$order               = $this->create_pos_order();
		$id                  = $order->get_id();
		$this->held_order_id = $id;
		$payment             = $this->payment();
		$this->post( $order, $this->envelope( $order, array( 'payment' => $payment ) ) );

		// Act.
		$body   = $this->envelope( wc_get_order( $id ), array( 'payment' => $this->payment() ) );
		$second = $this->post( $order, $body );

		// Assert.
		$this->assertSame( 409, $second->get_status() );
		$this->assertSame( 'wcpos_order_already_paid', $second->get_data()['code'] );
		$this->assertCount( 1, $this->captured( $id ) );
		$this->assertSame( $payment['id'], $this->captured( $id )[0]['id'] );
	}

	private function create_pos_order(): \WC_Order {
		$order = OrderHelper::create_order();
		$order->set_created_via( 'woocommerce-pos' );
		$order->set_status( 'pos-open' );
		$order->set_total( '92.95' );
		$order->save();

		return $order;
	}

	private function payment(): array {
		return array(
			'id'        => wp_generate_uuid4(),
			'method_id' => 'pos_cash',
			'amount'    => '92.95',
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
