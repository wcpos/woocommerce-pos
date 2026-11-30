<?php
/**
 * Cash payment responses when a listener holds the order during its paid transition.
 *
 * @package WCPOS\WooCommercePOS\Tests\API\V2
 */

namespace WCPOS\WooCommercePOS\Tests\API\V2;

use Automattic\WooCommerce\RestApi\UnitTests\Helpers\OrderHelper;
use WCPOS\WooCommercePOS\Payments\Contract\Completion_History;
use WCPOS\WooCommercePOS\Payments\Contract\Completion_Stamp;
use WCPOS\WooCommercePOS\Payments\Contract\Ledger;
use WCPOS\WooCommercePOS\Payments\Contract\Ledger_Draft;
use WCPOS\WooCommercePOS\Payments\Contract\Ledger_Persistence_Exception;
use WCPOS\WooCommercePOS\Payments\Contract\Payment_Index;
use WCPOS\WooCommercePOS\Payments\Contract\Payments_Sweeper;
use WCPOS\WooCommercePOS\Tests\API\WCPOS_REST_Unit_Test_Case;
use WCPOS\WooCommercePOS\Tests\Helpers\Ledger_Seed;
use WCPOS\WooCommercePOS\Tests\Helpers\Money_Route_Envelope;

/** Tests the first record, its replay, and a new tender on the held order. */
class Test_Paid_Transition_Held extends WCPOS_REST_Unit_Test_Case {
	use Money_Route_Envelope;

	private int $held_order_id = 0;
	private array $listener_statuses = array( 'on-hold' );
	private array $announced = array();

	public function setUp(): void {
		parent::setUp();
		add_action( 'wcpos_sale_completed', array( $this, 'announce' ), 10, 2 );
		add_action( 'woocommerce_order_status_completed', array( $this, 'hold_for_review' ) );
		add_action( 'woocommerce_order_status_processing', array( $this, 'hold_for_review' ) );
	}

	public function tearDown(): void {
		remove_action( 'wcpos_sale_completed', array( $this, 'announce' ), 10 );
		remove_action( 'woocommerce_order_status_completed', array( $this, 'hold_for_review' ) );
		remove_action( 'woocommerce_order_status_processing', array( $this, 'hold_for_review' ) );
		parent::tearDown();
	}

	public function hold_for_review( $order_id ): void {
		if ( (int) $order_id === $this->held_order_id ) {
			foreach ( $this->listener_statuses as $status ) {
				wc_get_order( $order_id )->update_status( $status );
			}
		}
	}

	public function announce( $order, $n ): void {
		$this->announced[] = $n;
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

	public function test_record_when_a_listener_holds_the_order_appends_no_completion(): void {
		// Arrange.
		$order               = $this->create_pos_order();
		$this->held_order_id = $order->get_id();

		// Act.
		$this->post( $order, $this->envelope( $order, array( 'payment' => $this->payment() ) ) );
		Ledger::flush_all();

		// Assert.
		$this->assertTrue( Completion_History::of( wc_get_order( $order->get_id() ) )->is_empty() );
		$this->assertSame( array(), $this->announced );
	}

	public function test_record_when_a_listener_cancels_the_order_answers_the_stored_payment(): void {
		// Arrange.
		$order                 = $this->create_pos_order();
		$id                    = $order->get_id();
		$this->held_order_id   = $id;
		$this->listener_statuses = array( 'cancelled' );
		$payment               = $this->payment();

		// Act.
		$response = $this->post( $order, $this->envelope( $order, array( 'payment' => $payment ) ) );
		Ledger::flush_all();

		// Assert.
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'captured', $response->get_data()['payment']['status'] );
		$this->assertSame( $payment['id'], $response->get_data()['payment']['id'] );
		$this->assertCount( 1, $this->captured( $id ) );
		$this->assertSame( 'cancelled', wc_get_order( $id )->get_status() );
		$this->assertTrue( Completion_History::of( wc_get_order( $id ) )->is_empty() );
	}

	public function test_releasing_a_held_order_completes_the_sale_once(): void {
		// Arrange.
		$order               = $this->create_pos_order();
		$id                  = $order->get_id();
		$this->held_order_id = $id;
		$payment             = $this->payment();
		$this->post( $order, $this->envelope( $order, array( 'payment' => $payment ) ) );
		remove_action( 'woocommerce_order_status_completed', array( $this, 'hold_for_review' ) );
		remove_action( 'woocommerce_order_status_processing', array( $this, 'hold_for_review' ) );

		// Act.
		wc_get_order( $id )->update_status( 'processing' );
		Ledger::flush_all();

		// Assert.
		$history = Completion_History::of( wc_get_order( $id ) );
		$this->assertCount( 1, $history->entries() );
		$this->assertSame( 1, $history->standing()['n'] );
		$this->assertSame( array( $payment['id'] ), $history->standing()['payment_ids'] );
		$this->assertSame( array( 1 ), $this->announced );
	}

	public function test_cancelling_a_held_order_never_completes_the_sale(): void {
		// Arrange.
		$order               = $this->create_pos_order();
		$id                  = $order->get_id();
		$this->held_order_id = $id;
		$this->post( $order, $this->envelope( $order, array( 'payment' => $this->payment() ) ) );
		remove_action( 'woocommerce_order_status_completed', array( $this, 'hold_for_review' ) );
		remove_action( 'woocommerce_order_status_processing', array( $this, 'hold_for_review' ) );

		// Act.
		wc_get_order( $id )->update_status( 'cancelled' );
		Ledger::flush_all();

		// Assert.
		$this->assertTrue( Completion_History::of( wc_get_order( $id ) )->is_empty() );
		$this->assertSame( array(), $this->announced );
		$this->assertCount( 1, $this->captured( $id ) );
	}

	public function test_close_when_a_listener_holds_the_order_is_refused_as_not_stored(): void {
		// Arrange.
		$order               = $this->create_pos_order();
		$this->held_order_id = $order->get_id();
		Ledger_Seed::rows( $order, array( $this->captured_row( '92.95' ) ), false );

		// Act.
		$response = $this->close( $order );
		Ledger::flush_all();

		// Assert.
		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( 'woo_rxdb_sync_record_locked', $response->get_data()['code'] );
		$this->assertNull( Completion_History::of( wc_get_order( $order->get_id() ) )->standing() );
		$this->assertSame( array(), $this->announced );
	}

	public function test_record_when_a_listener_fails_the_order_runs_the_paid_transition_once(): void {
		$this->assert_in_progress_transition_runs_once( 'failed' );
	}

	public function test_record_when_a_listener_moves_the_order_to_pending_runs_the_paid_transition_once(): void {
		$this->assert_in_progress_transition_runs_once( 'pending' );
	}

	public function test_a_refused_paid_save_on_a_reopened_sale_is_refused_as_not_stored(): void {
		// Arrange.
		$order = $this->create_pos_order();
		$id    = $order->get_id();
		$this->post( $order, $this->envelope( $order, array( 'payment' => $this->payment() ) ) );
		Ledger::flush_all();
		$order = wc_get_order( $id );
		$order->set_status( 'pos-open' );
		$order->set_total( '112.95' );
		$order->save();
		Ledger::flush_all();
		$order = wc_get_order( $id );
		$this->assertNotNull( $order->get_date_paid( 'edit' ) );
		$refuse = static fn() => array();
		add_filter( 'woocommerce_valid_order_statuses_for_payment_complete', $refuse, PHP_INT_MAX );

		// Act.
		try {
			$response = $this->post( $order, $this->envelope( $order, array( 'payment' => $this->payment( '20.00' ) ) ) );
		} finally {
			remove_filter( 'woocommerce_valid_order_statuses_for_payment_complete', $refuse, PHP_INT_MAX );
		}

		// Assert.
		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( 'woo_rxdb_sync_record_locked', $response->get_data()['code'] );
	}

	public function test_held_orders_leave_the_sweep_free_for_a_live_one(): void {
		// Arrange.
		$held_ids = array();
		for ( $index = 0; $index < 51; ++$index ) {
			$order                 = $this->create_pos_order();
			$this->held_order_id   = $order->get_id();
			$this->listener_statuses = array( 0 === $index % 2 ? 'on-hold' : 'cancelled' );
			$response              = $this->post( $order, $this->envelope( $order, array( 'payment' => $this->payment() ) ) );
			$this->assertSame( 200, $response->get_status() );
			$held_ids[] = $order->get_id();
		}
		$this->held_order_id = 0;
		$live                = $this->create_pos_order();
		$live_id             = $live->get_id();
		Ledger_Seed::rows( $live, array( $this->captured_row( '92.95' ) ), false );

		// Act.
		$listed = Payment_Index::order_ids_with_live_legs( 50 );
		( new Payments_Sweeper() )->run();
		Ledger::flush_all();

		// Assert.
		$this->assertSame( array(), array_values( array_intersect( $held_ids, $listed ) ) );
		$this->assertContains( $live_id, $listed );
		$this->assertCount( 1, Completion_History::of( wc_get_order( $live_id ) )->entries() );
	}

	public function test_a_sale_completing_onto_a_merchant_on_hold_status_heals_after_a_failed_sweep(): void {
		// Arrange.
		update_option(
			'woocommerce_pos_settings_payment_gateways',
			array(
				'default_gateway' => 'pos_cash',
				'gateways'        => array(
					'pos_cash' => array(
						'enabled'      => true,
						'order_status' => 'wc-on-hold',
					),
					'pos_card' => array( 'enabled' => true ),
				),
			)
		);
		$order = $this->create_pos_order();
		$id    = $order->get_id();
		$lose  = static fn( $sql ) => is_string( $sql ) && false !== strpos( $sql, Completion_Stamp::META_KEY ) && preg_match( '/^\s*(INSERT|UPDATE)/i', $sql ) ? 'SELECT 0' : $sql;
		add_filter( 'query', $lose );

		// Act.
		try {
			$this->post( $order, $this->envelope( $order, array( 'payment' => $this->payment() ) ) );
			( new Payments_Sweeper() )->run();
			Ledger::flush_all();
		} finally {
			remove_filter( 'query', $lose );
		}
		$order = wc_get_order( $id );
		$this->assertSame( 'on-hold', $order->get_status() );
		$this->assertTrue( Completion_History::of( $order )->is_empty() );
		$this->assertContains( $id, Payment_Index::order_ids_with_live_legs( 50 ) );
		( new Payments_Sweeper() )->run();
		Ledger::flush_all();

		// Assert.
		$order = wc_get_order( $id );
		$this->assertCount( 1, Completion_History::of( $order )->entries() );
		$this->assertSame( 'on-hold', $order->get_status() );
	}

	public function test_a_refused_paid_save_on_a_stamped_sale_with_an_earlier_paid_date_still_fails(): void {
		// Arrange.
		$order = $this->create_pos_order();
		$id    = $order->get_id();
		$order->set_status( 'on-hold' );
		$order->set_date_paid( time() - HOUR_IN_SECONDS );
		$order->save();
		Ledger_Seed::attempt( $id, wp_generate_uuid4() );
		$caught = null;
		$refuse = static fn() => array();
		add_filter( 'woocommerce_valid_order_statuses_for_payment_complete', $refuse, PHP_INT_MAX );

		// Act.
		try {
			Ledger::instance()->write( $id, fn( Ledger_Draft $draft ) => $draft->put( $this->captured_row( '92.95' ) ) );
		} catch ( Ledger_Persistence_Exception $error ) {
			$caught = $error;
		} finally {
			remove_filter( 'woocommerce_valid_order_statuses_for_payment_complete', $refuse, PHP_INT_MAX );
		}

		// Assert.
		$this->assertNotNull( $caught );
		$this->assertSame( 'paid', $caught->stage );
	}

	public function test_a_released_held_sale_that_is_reopened_completes_again(): void {
		// Arrange.
		$id = $this->hold();
		wc_get_order( $id )->update_status( 'processing' );
		Ledger::flush_all();
		$order = wc_get_order( $id );
		$order->set_status( 'pos-open' );
		$order->set_total( '112.95' );
		$order->save();
		Ledger::flush_all();

		// Act.
		$response = $this->post( wc_get_order( $id ), $this->envelope( wc_get_order( $id ), array( 'payment' => $this->payment( '20.00' ) ) ) );
		Ledger::flush_all();

		// Assert.
		$this->assertSame( 200, $response->get_status() );
		$this->assertContains( wc_get_order( $id )->get_status(), wc_get_is_paid_statuses() );
	}

	public function test_a_held_sale_the_merchant_reopened_completes_once_on_its_top_up(): void {
		// Arrange.
		$id     = $this->hold();
		$before = did_action( 'woocommerce_payment_complete' );
		$order  = wc_get_order( $id );
		$order->set_status( 'pos-open' );
		$order->set_total( '112.95' );
		$order->save();
		Ledger::flush_all();

		// Act.
		$order    = wc_get_order( $id );
		$response = $this->post( $order, $this->envelope( $order, array( 'payment' => $this->payment( '20.00' ) ) ) );
		Ledger::flush_all();

		// Assert.
		$order   = wc_get_order( $id );
		$history = Completion_History::of( $order );
		$this->assertSame( 200, $response->get_status() );
		$this->assertContains( $order->get_status(), wc_get_is_paid_statuses() );
		$this->assertCount( 1, $history->entries() );
		$this->assertSame( 1, $history->standing()['n'] );
		$this->assertSame( array( 1 ), $this->announced );
		$this->assertSame( 1, did_action( 'woocommerce_payment_complete' ) - $before );
		$this->assertSame( '', $order->get_meta( Ledger::PAID_HELD_META_KEY ) );
	}

	public function test_a_held_sale_the_merchant_moved_to_pending_completes_once_on_close(): void {
		// Arrange.
		$id     = $this->hold();
		$before = did_action( 'woocommerce_payment_complete' );
		wc_get_order( $id )->update_status( 'pending' );
		Ledger::flush_all();

		// Act.
		$response = $this->close( wc_get_order( $id ) );
		Ledger::flush_all();
		( new Payments_Sweeper() )->run();
		Ledger::flush_all();

		// Assert.
		$order   = wc_get_order( $id );
		$history = Completion_History::of( $order );
		$this->assertSame( 200, $response->get_status() );
		$this->assertContains( $order->get_status(), wc_get_is_paid_statuses() );
		$this->assertCount( 1, $history->entries() );
		$this->assertSame( 1, $history->standing()['n'] );
		$this->assertSame( array( 1 ), $this->announced );
		$this->assertSame( 1, did_action( 'woocommerce_payment_complete' ) - $before );
	}

	public function test_a_held_order_moved_to_pending_unseen_by_the_observer_completes_once_on_close(): void {
		// Arrange.
		$id     = $this->hold();
		$before = did_action( 'woocommerce_payment_complete' );
		remove_action( 'woocommerce_order_status_changed', array( Completion_Stamp::class, 'on_status_changed' ), 5 );
		try {
			wc_get_order( $id )->update_status( 'pending' );
			Ledger::flush_all();
		} finally {
			add_action( 'woocommerce_order_status_changed', array( Completion_Stamp::class, 'on_status_changed' ), 5, 4 );
		}
		$this->assertNotSame( '', wc_get_order( $id )->get_meta( Ledger::PAID_HELD_META_KEY ) );

		// Act.
		$response = $this->close( wc_get_order( $id ) );
		Ledger::flush_all();

		// Assert.
		$order   = wc_get_order( $id );
		$history = Completion_History::of( $order );
		$this->assertSame( 200, $response->get_status() );
		$this->assertContains( $order->get_status(), wc_get_is_paid_statuses() );
		$this->assertCount( 1, $history->entries() );
		$this->assertSame( 1, $history->standing()['n'] );
		$this->assertSame( array( 1 ), $this->announced );
		$this->assertSame( 1, did_action( 'woocommerce_payment_complete' ) - $before );
	}

	public function test_a_held_order_the_merchant_moved_to_pending_starts_clean(): void {
		// Arrange.
		$id = $this->hold();

		// Act.
		wc_get_order( $id )->update_status( 'pending' );
		Ledger::flush_all();
		wc_get_order( $id )->update_status( 'on-hold' );
		Ledger::instance()->write( $id );
		Ledger::flush_all();

		// Assert.
		$this->assertSame( '', wc_get_order( $id )->get_meta( Ledger::PAID_HELD_META_KEY ) );
		$this->assertContains( $id, Payment_Index::order_ids_with_live_legs( 50 ) );
	}

	public function test_close_on_a_held_order_is_refused_without_a_paid_transition(): void {
		// Arrange.
		$id     = $this->hold();
		$before = did_action( 'woocommerce_payment_complete' );

		// Act.
		$response = $this->close( wc_get_order( $id ) );
		Ledger::flush_all();

		// Assert.
		$order = wc_get_order( $id );
		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( 'woo_rxdb_sync_record_locked', $response->get_data()['code'] );
		$this->assertSame( 'on-hold', $order->get_status() );
		$this->assertNull( Completion_History::of( $order )->standing() );
		$this->assertSame( 0, did_action( 'woocommerce_payment_complete' ) - $before );
		$this->assertSame( array(), $this->announced );
	}

	public function test_an_unheld_on_hold_order_a_tender_covers_stays_indexed(): void {
		// Arrange.
		$order = $this->create_pos_order();
		$id    = $order->get_id();
		$order->set_status( 'on-hold' );
		$order->save();

		// Act.
		$response = $this->post( $order, $this->envelope( $order, array( 'payment' => $this->payment( '92.95' ) ) ) );
		Ledger::flush_all();

		// Assert.
		$order = wc_get_order( $id );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( '', $order->get_meta( Ledger::PAID_HELD_META_KEY ) );
		$this->assertTrue( Completion_History::of( $order )->is_empty() );
		$this->assertContains( $id, Payment_Index::order_ids_with_live_legs( 50 ) );
	}

	public function test_a_two_hop_listener_runs_the_paid_transition_once(): void {
		// Arrange.
		$order                   = $this->create_pos_order();
		$id                      = $order->get_id();
		$this->held_order_id     = $id;
		$this->listener_statuses = array( 'on-hold', 'pending' );
		$body                    = $this->envelope( $order, array( 'payment' => $this->payment() ) );
		$before                  = did_action( 'woocommerce_payment_complete' );

		// Act.
		$response = $this->post( $order, $body );
		Ledger::flush_all();
		( new Payments_Sweeper() )->run();
		Ledger::flush_all();
		( new Payments_Sweeper() )->run();
		Ledger::flush_all();
		$again = $this->post( wc_get_order( $id ), $body );
		Ledger::flush_all();

		// Assert.
		$order   = wc_get_order( $id );
		$history = Completion_History::of( $order );
		$notes   = wc_get_order_notes( array( 'order_id' => $id ) );
		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( 'woo_rxdb_sync_record_locked', $response->get_data()['code'] );
		$this->assertSame( 200, $again->get_status() );
		$this->assertSame( 1, did_action( 'woocommerce_payment_complete' ) - $before );
		$this->assertCount( 1, array_filter( $notes, static fn( $note ) => false !== strpos( $note->content, 'Completed order' ) ) );
		$this->assertSame( 'pending', $order->get_status() );
		$this->assertCount( 1, $history->entries() );
		$this->assertTrue( $history->entries()[0]['legacy'] );
		$this->assertNull( $history->standing() );
		$this->assertNotContains( $id, Payment_Index::order_ids_with_live_legs( 50 ) );
		$this->assertCount( 1, $this->captured( $id ) );
	}

	public function test_a_held_release_whose_completion_write_failed_is_found_by_the_sweep(): void {
		// Arrange.
		$id   = $this->hold();
		$lose = static fn( $sql ) => is_string( $sql ) && false !== strpos( $sql, Completion_Stamp::META_KEY ) && preg_match( '/^\s*(INSERT|UPDATE)/i', $sql ) ? 'SELECT 0' : $sql;
		add_filter( 'query', $lose );
		try {
			wc_get_order( $id )->update_status( 'processing' );
			Ledger::flush_all();
		} finally {
			remove_filter( 'query', $lose );
		}
		$this->assertContains( $id, Payment_Index::order_ids_with_live_legs( 50 ) );

		// Act.
		( new Payments_Sweeper() )->run();
		Ledger::flush_all();

		// Assert.
		$order   = wc_get_order( $id );
		$history = Completion_History::of( $order );
		$this->assertCount( 1, $history->entries() );
		$this->assertSame( 1, $history->standing()['n'] );
		$this->assertNotSame( true, $history->standing()['legacy'] ?? null );
		$this->assertSame( array( 1 ), $this->announced );
		$this->assertSame( '', $order->get_meta( Ledger::PAID_HELD_META_KEY ) );
		$this->assertNotContains( $id, Payment_Index::order_ids_with_live_legs( 50 ) );
	}

	private function hold(): int {
		$order               = $this->create_pos_order();
		$this->held_order_id = $order->get_id();
		$this->post( $order, $this->envelope( $order, array( 'payment' => $this->payment() ) ) );
		remove_action( 'woocommerce_order_status_completed', array( $this, 'hold_for_review' ) );
		remove_action( 'woocommerce_order_status_processing', array( $this, 'hold_for_review' ) );

		return $this->held_order_id;
	}

	private function close( \WC_Order $order ): \WP_REST_Response {
		$request = $this->wp_rest_post_request( '/wcpos/v2/orders/' . $order->get_id() . '/close' );
		$request->set_body_params( $this->envelope( $order ) );
		return $this->server->dispatch( $request );
	}

	private function captured_row( string $amount ): array {
		return array(
			'id' => wp_generate_uuid4(),
			'method_id' => 'pos_cash',
			'kind' => 'cash',
			'capture_mode' => 'manual',
			'amount' => $amount,
			'status' => 'captured',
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

	private function assert_in_progress_transition_runs_once( string $status ): void {
		// Arrange.
		$this->listener_statuses = array( $status );
		$order                 = $this->create_pos_order();
		$id                    = $order->get_id();
		$this->held_order_id   = $id;
		$before                = did_action( 'woocommerce_payment_complete' );

		// Act.
		$response = $this->post( $order, $this->envelope( $order, array( 'payment' => $this->payment() ) ) );
		( new Payments_Sweeper() )->run();
		( new Payments_Sweeper() )->run();
		Ledger::flush_all();

		// Assert.
		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( 'woo_rxdb_sync_record_locked', $response->get_data()['code'] );
		$this->assertSame( 1, did_action( 'woocommerce_payment_complete' ) - $before );
		$notes = wc_get_order_notes( array( 'order_id' => $id ) );
		$this->assertLessThanOrEqual( 1, count( array_filter( $notes, static fn( $note ) => false !== strpos( $note->content, 'Completed order' ) ) ) );
		$this->assertCount( 1, $this->captured( $id ) );
	}
}
