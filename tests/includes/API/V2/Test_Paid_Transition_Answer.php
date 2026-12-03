<?php
/**
 * Payment response after a listener moves a paid order to review.
 *
 * @package WCPOS\WooCommercePOS\Tests\API\V2
 */

namespace WCPOS\WooCommercePOS\Tests\API\V2;

use Automattic\WooCommerce\RestApi\UnitTests\Helpers\OrderHelper;
use WCPOS\WooCommercePOS\Payments\Contract\Ledger;
use WCPOS\WooCommercePOS\Services\Fiscal_Record_Store;
use WCPOS\WooCommercePOS\Services\Fiscal_Record_Writers;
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

	/** Completing another order does not turn a refused paid transition into a successful record. */
	public function test_record_when_another_order_completes_during_a_refused_paid_transition_keeps_the_retryable_conflict(): void {
		// Arrange.
		$order  = $this->create_pos_order();
		$id     = $order->get_id();
		$other  = $this->create_pos_order();
		$oid    = $other->get_id();
		$refuse = static fn() => array();
		$pre    = static function ( $order_id ) use ( $id, $oid ) {
			if ( (int) $order_id === $id ) {
				wc_get_order( $oid )->update_status( 'completed' );
			}
		};
		add_filter( 'woocommerce_valid_order_statuses_for_payment_complete', $refuse, PHP_INT_MAX );
		add_action( 'woocommerce_pre_payment_complete', $pre );

		// Act.
		try {
			$response = $this->post( $order, $this->envelope( $order, array( 'payment' => $this->payment() ) ) );
		} finally {
			remove_filter( 'woocommerce_valid_order_statuses_for_payment_complete', $refuse, PHP_INT_MAX );
			remove_action( 'woocommerce_pre_payment_complete', $pre );
		}

		// Assert.
		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( 'woo_rxdb_sync_record_locked', $response->get_data()['code'] );
		$this->assertSame( 'pos-open', wc_get_order( $id )->get_status() );
		$this->assertSame( 'completed', wc_get_order( $oid )->get_status() );
		$this->assertCount( 1, $this->captured( $id ) );
	}

	/** The held tender writes the parked fiscal sale document; resending it does not write another. */
	public function test_held_tender_writes_the_parked_fiscal_sale_document_once_across_a_resend(): void {
		// Arrange.
		global $wpdb;
		$table = ( new Fiscal_Record_Store() )->table_name();
		$fail  = static fn( $sql ) => preg_replace( '/^INSERT INTO `' . preg_quote( $table, '/' ) . '`/', 'INSERT INTO `' . $table . '_nope`', $sql );
		$order = $this->create_pos_order();
		$id    = $order->get_id();
		$wpdb->suppress_errors( true );
		add_filter( 'query', $fail );
		try {
			$this->post( $order, $this->envelope( $order, array( 'payment' => $this->payment() ) ) );
		} finally {
			remove_filter( 'query', $fail );
			$wpdb->suppress_errors( false );
		}
		$this->assertSame( 0, $this->sale_count( $id ) );

		wc_get_order( $id )->update_status( 'pending' );
		$order = wc_get_order( $id );
		$order->set_total( '100.00' );
		$order->save();
		$this->held_order_id = $id;
		$tender              = $this->envelope( wc_get_order( $id ), array( 'payment' => $this->payment( '7.05' ) ) );

		// Act.
		$held                = $this->post( wc_get_order( $id ), $tender );
		$after_held          = $this->sale_count( $id );
		$this->held_order_id = 0;
		$resend              = $this->post( wc_get_order( $id ), $tender );
		$after_resend        = $this->sale_count( $id );

		// Assert.
		$this->assertSame( 200, $held->get_status() );
		$this->assertSame( 'on-hold', $held->get_data()['order']['status'] );
		$this->assertSame( 1, $after_held );
		$this->assertSame( 200, $resend->get_status() );
		$this->assertSame( 1, $after_resend );
		$this->assertSame( '', wc_get_order( $id )->get_meta( Fiscal_Record_Writers::PENDING_META_KEY ) );
	}

	private function sale_count( int $id ): int {
		return ( new Fiscal_Record_Store() )->count(
			array(
				'order_id' => $id,
				'type'     => 'sale',
			)
		);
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
