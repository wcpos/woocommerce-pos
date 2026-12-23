<?php
/**
 * Fiscal record writer tests.
 *
 * @package WCPOS\WooCommercePOS\Tests\Services
 */

namespace WCPOS\WooCommercePOS\Tests\Services;

use WCPOS\WooCommercePOS\Payments\Contract\Completion_History;
use WCPOS\WooCommercePOS\Payments\Contract\Completion_Stamp;
use WCPOS\WooCommercePOS\Payments\Contract\Ledger;
use WCPOS\WooCommercePOS\Payments\Contract\Money_Command;
use WCPOS\WooCommercePOS\Payments\Contract\Order_Lock;
use WCPOS\WooCommercePOS\Services\Closure_Store;
use WCPOS\WooCommercePOS\Services\Fiscal_Record_Store;
use WCPOS\WooCommercePOS\Services\Fiscal_Record_Writers;
use WCPOS\WooCommercePOS\Services\Order_Meta_Store;
use WCPOS\WooCommercePOS\Services\Register_Session_Store;
use WCPOS\WooCommercePOS\Services\Service_Groups;
use WCPOS\WooCommercePOS\Services\Session_Figures;
use WCPOS\WooCommercePOS\Sync\Pos_Uuid;
use WCPOS\WooCommercePOS\Tests\API\WCPOS_REST_Unit_Test_Case;
use WCPOS\WooCommercePOS\Tests\Helpers\Money_Route_Envelope;
use WCPOS\WooCommercePOS\Tests\Helpers\Ledger_Seed;
use WCPOS\WooCommercePOS\Tests\Helpers\Register_Sale;

/** Fiscal lifecycle observers and immutable corrections. */
class Test_Fiscal_Record_Writers extends WCPOS_REST_Unit_Test_Case {
	use Closure_Test_Fixture;
	use Money_Route_Envelope;

	/** Restore writer hooks between tests. */
	public function setUp(): void {
		parent::setUp();
		// WP restores hooks between tests, while service singletons survive.
		$writers = Fiscal_Record_Writers::instance();
		add_action( 'wcpos_payment_voided', array( $writers, 'handle_void' ), 10, 4 );
		add_action( 'woocommerce_order_status_cancelled', array( $writers, 'handle_cancellation' ), 10, 2 );
		add_action( 'woocommerce_order_refunded', array( $writers, 'handle_refund' ), 10, 2 );
		add_action( 'wcpos_sale_completed', array( $writers, 'handle_sale_completed' ), 10, 2 );
		add_action( 'wcpos_payment_corrected', array( $writers, 'handle_correction' ), 10, 4 );
		foreach ( Fiscal_Record_Store::TYPES as $type ) {
			delete_option( 'wcpos_fiscal_sequence_' . $type );
		}
	}

	/** Create an order.
	 *
	 * @param bool $pos Whether it originated at POS.
	 */
	private function order( bool $pos = true ): \WC_Order {
		$order = wc_create_order();
		$order->set_created_via( $pos ? 'woocommerce-pos' : 'checkout' );
		$order->set_status( $pos ? 'pos-open' : 'pending' );
		$order->set_total( '100.00' );
		foreach ( array(
			'_wcpos_register' => wp_generate_uuid4(),
			'_wcpos_session' => wp_generate_uuid4(),
			'_pos_store' => 12,
			'_pos_user' => get_current_user_id(),
			'_wcpos_sale_time' => '2026-09-11T10:00:00',
			'_wcpos_sale_tz' => 'Europe/Madrid',
		) as $key => $value ) {
			$order->update_meta_data( $key, $value );
		}
		$order->save();
		return $order;
	}

	/**
	 * Complete the order as a money command at a register would (ADR 0040 rule 1c): the request
	 * context is the register origin, so the completion is stamped and its sale record written.
	 *
	 * @param \WC_Order $order Order.
	 */
	private function pay( \WC_Order $order ): void {
		Register_Sale::complete( $order, array() );
	}

	/**
	 * Give a fixture order a completion entry without completing it, as the anchor its sale record names.
	 *
	 * @param \WC_Order $order Order.
	 */
	private function seed_completion( \WC_Order $order ): void {
		Completion_Fixture::seed( $order );
	}

	/**
	 * Reopen a completed order in place (the push lane's status change, without the push).
	 *
	 * @param \WC_Order $order Order.
	 */
	private function reopen( \WC_Order $order ): \WC_Order {
		$order = wc_get_order( $order->get_id() );
		$order->set_status( 'pos-open' );
		$order->save();
		return wc_get_order( $order->get_id() );
	}

	/**
	 * The order's sale records, oldest first.
	 *
	 * @param int $order_id Order ID.
	 */
	private function sales( int $order_id ): array {
		return array_reverse(
			( new Fiscal_Record_Store() )->list(
				array(
					'order_id' => $order_id,
					'type' => 'sale',
				)
			)
		);
	}

	/** Sale-day corrections name the latest completion without changing any sale or session. */
	public function test_sale_day_correction_appends_to_latest_sale(): void {
		$order = $this->order();
		$this->pay( $order );
		$this->pay( $this->reopen( $order ) );
		$sales = $this->sales( $order->get_id() );
		$actor = get_current_user_id();
		$from = '2026-11-24T09:00:00Z';
		$to = '2026-11-23T09:00:00Z';
		$this->assertTrue( method_exists( Fiscal_Record_Writers::instance(), 'record_sale_day_correction' ) );

		$this->assertTrue( Fiscal_Record_Writers::instance()->record_sale_day_correction( $order, $actor, $from, $to, 'Correct sale day', '2026-11-24 10:11:12' ) );

		$this->assertContains( 'sale_day_correction', Fiscal_Record_Store::TYPES );
		$records = ( new Fiscal_Record_Store() )->list(
			array(
				'order_id' => $order->get_id(),
				'type' => 'sale_day_correction',
			)
		);
		$this->assertCount( 1, $records );
		$this->assertSame( $sales[1]['id'], $records[0]['corrects_record_id'] );
		$this->assertSame( $actor, $records[0]['approver_id'] );
		$this->assertSame( 12, $records[0]['store_id'] );
		$this->assertSame( $actor, $records[0]['cashier_id'] );
		$this->assertSame( '2026-11-24 10:11:12', $records[0]['payload']['changed_at_gmt'] );
		$this->assertSame(
			array(
				array(
					'field' => 'sale_day',
					'from' => $from,
					'to' => $to,
				),
			),
			$records[0]['payload']['changes']
		);
		$this->assertSame( 'Correct sale day', $records[0]['payload']['reason'] );
		$this->assertSame( $actor, $records[0]['payload']['changed_by'] );
		foreach ( array( 'register_id', 'session_id', 'closure_id', 'carried_by_closure_id' ) as $key ) {
			$this->assertNull( $records[0][ $key ], $key );
		}
		$this->assertSame( $sales, $this->sales( $order->get_id() ) );
	}

	/** Non-numeric store identifiers never become numeric record attribution. */
	public function test_sale_day_correction_non_numeric_store_is_not_coerced(): void {
		$order = $this->order();
		$this->pay( $order );
		$order->update_meta_data( '_pos_store', '12-store' );
		$order->save();
		$this->assertTrue( Fiscal_Record_Writers::instance()->record_sale_day_correction( $order, get_current_user_id(), '', '2026-11-23T09:00:00Z', 'Correct sale day', '2026-11-24 10:11:12' ) );
		$records = ( new Fiscal_Record_Store() )->list(
			array(
				'order_id' => $order->get_id(),
				'type' => 'sale_day_correction',
			)
		);
		$this->assertCount( 1, $records );
		$this->assertNull( $records[0]['store_id'] );
		$this->assertSame( get_current_user_id(), $records[0]['cashier_id'] );
	}

	/**
	 * A retry of the same request reuses its record; a later change appends another.
	 */
	public function test_sale_day_correction_retry_reuses_its_record_and_a_later_change_appends(): void {
		$order = $this->order();
		$this->pay( $order );
		$writers = Fiscal_Record_Writers::instance();
		$store   = new Fiscal_Record_Store();
		$query   = array(
			'order_id' => $order->get_id(),
			'type' => 'sale_day_correction',
		);
		$this->assertTrue( $writers->record_sale_day_correction( $order, 1, '2026-11-24T09:00:00Z', '2026-11-23T09:00:00Z', 'Correct sale day', '2026-11-24 10:11:12' ) );
		// The order's meta was not saved (the write after the record failed): the same request again.
		$this->assertTrue( $writers->record_sale_day_correction( $order, 1, '2026-11-24T09:00:00Z', '2026-11-23T09:00:00Z', 'Correct sale day', '2026-11-24 10:11:20' ) );
		$this->assertCount( 1, $store->list( $query ) );
		$order->update_meta_data( '_wcpos_sale_day', '{"at_gmt":"2026-11-23T09:00:00Z","reason":"Correct sale day","by":1,"changed_at_gmt":"2026-11-24T10:11:12Z"}' );
		$order->save();
		$this->assertTrue( $writers->record_sale_day_correction( wc_get_order( $order->get_id() ), 1, '2026-11-23T09:00:00Z', '2026-11-22T09:00:00Z', 'Again', '2026-11-24 10:12:00' ) );
		$this->assertCount( 2, $store->list( $query ) );
	}

	/** Sale-day correction follows the existing attribution record contract. */
	public function test_sale_day_correction_without_sale_returns_true(): void {
		$this->assertTrue( method_exists( Fiscal_Record_Writers::instance(), 'record_sale_day_correction' ) );
		$order = $this->order();
		$this->assertTrue( Fiscal_Record_Writers::instance()->record_sale_day_correction( $order, get_current_user_id(), '', '2026-11-23T09:00:00Z', 'Correct sale day', '2026-11-24 10:11:12' ) );
		$this->assertSame( array(), ( new Fiscal_Record_Store() )->list( array( 'order_id' => $order->get_id() ) ) );
	}

	/** Sale-day correction follows the existing attribution record contract. */
	public function test_sale_day_correction_reopened_legacy_without_sale_returns_true_without_record(): void {
		$this->assertTrue( method_exists( Fiscal_Record_Writers::instance(), 'record_sale_day_correction' ) );
		// Arrange: completing outside a register leaves no history or fiscal sale.
		$order = $this->order();
		$order->set_date_paid( time() );
		$order->set_status( 'completed' );
		$order->save();
		$this->assertNull( Completion_History::of( $order )->latest() );
		$order = $this->reopen( $order );
		$this->assertTrue( Completion_History::of( $order )->latest()['legacy'] );
		$this->assertSame( array(), ( new Fiscal_Record_Store() )->list( array( 'order_id' => $order->get_id() ) ) );

		// Act and assert.
		$this->assertTrue( Fiscal_Record_Writers::instance()->record_sale_day_correction( $order, get_current_user_id(), '2026-11-24T09:00:00Z', '2026-11-23T09:00:00Z', 'Correct sale day', '2026-11-24 10:11:12' ) );
		$this->assertSame( array(), ( new Fiscal_Record_Store() )->list( array( 'order_id' => $order->get_id() ) ) );
	}

	/** Sale-day correction follows the existing attribution record contract. */
	public function test_sale_day_correction_failed_insert_returns_false_without_recovery_note(): void {
		$this->assertTrue( method_exists( Fiscal_Record_Writers::instance(), 'record_sale_day_correction' ) );
		$order = $this->order();
		$this->pay( $order );
		$notes = wc_get_order_notes( array( 'order_id' => $order->get_id() ) );
		$failed = array();
		$observe = static function ( $type ) use ( &$failed ): void {
			$failed[] = $type;
		};
		$stuck = static fn( $value, $old ) => $old;
		add_filter( 'pre_update_option_wcpos_fiscal_sequence_sale_day_correction', $stuck, 10, 2 );
		add_action( 'wcpos_fiscal_record_failed', $observe );
		try {
			$result = Fiscal_Record_Writers::instance()->record_sale_day_correction( $order, get_current_user_id(), '2026-11-24T09:00:00Z', '2026-11-23T09:00:00Z', 'Correct sale day', '2026-11-24 10:11:12' );
		} finally {
			remove_filter( 'pre_update_option_wcpos_fiscal_sequence_sale_day_correction', $stuck, 10 );
			remove_action( 'wcpos_fiscal_record_failed', $observe );
		}

		$this->assertFalse( $result );
		$this->assertSame( array( 'sale_day_correction' ), $failed );
		$this->assertEquals( $notes, wc_get_order_notes( array( 'order_id' => $order->get_id() ) ) );
		$this->assertSame(
			array(),
			( new Fiscal_Record_Store() )->list(
				array(
					'order_id' => $order->get_id(),
					'type' => 'sale_day_correction',
				)
			)
		);
	}

	/** Sale-day correction follows the existing attribution record contract. */
	public function test_sale_day_correction_latest_sale_insert_still_failing_returns_false_without_correction(): void {
		$this->assertTrue( method_exists( Fiscal_Record_Writers::instance(), 'record_sale_day_correction' ) );
		// Arrange: the older completion has a sale, but the latest document is parked.
		$order = $this->order();
		$this->pay( $order );
		$order = $this->reopen( $order );
		$this->with_sale_inserts_failing(
			function () use ( $order ): void {
				$this->pay( $order );
				$order = wc_get_order( $order->get_id() );
				$latest = Completion_History::of( $order )->latest();
				$this->assertSame( array( $latest['id'] ), array_keys( $this->parked( $order->get_id() ) ) );

				// Act and assert: recovery still cannot insert the latest sale.
				$this->assertFalse( Fiscal_Record_Writers::instance()->record_sale_day_correction( $order, get_current_user_id(), '2026-11-24T09:00:00Z', '2026-11-23T09:00:00Z', 'Correct sale day', '2026-11-24 10:11:12' ) );
			}
		);
		$this->assertCount( 1, $this->sales( $order->get_id() ) );
		$this->assertCount( 1, $this->parked( $order->get_id() ) );
		$this->assertSame(
			array(),
			( new Fiscal_Record_Store() )->list(
				array(
					'order_id' => $order->get_id(),
					'type' => 'sale_day_correction',
				)
			)
		);
	}

	/** Sale-day correction follows the existing attribution record contract. */
	public function test_sale_day_correction_latest_parked_sale_recovers_and_corrects_that_sale(): void {
		$this->assertTrue( method_exists( Fiscal_Record_Writers::instance(), 'record_sale_day_correction' ) );
		// Arrange.
		$order = $this->order();
		$this->pay( $order );
		$order = $this->reopen( $order );
		$this->with_sale_inserts_failing(
			function () use ( $order ): void {
				$this->pay( $order );
			}
		);
		$order = wc_get_order( $order->get_id() );
		$latest = Completion_History::of( $order )->latest();
		$this->assertSame( array( $latest['id'] ), array_keys( $this->parked( $order->get_id() ) ) );
		$this->assertCount( 1, $this->sales( $order->get_id() ) );

		// Act.
		$this->assertTrue( Fiscal_Record_Writers::instance()->record_sale_day_correction( $order, get_current_user_id(), '2026-11-24T09:00:00Z', '2026-11-23T09:00:00Z', 'Correct sale day', '2026-11-24 10:11:12' ) );

		// Assert.
		$sales = $this->sales( $order->get_id() );
		$this->assertCount( 2, $sales );
		$this->assertSame( $latest['id'], $sales[1]['source_id'] );
		$this->assertSame( array(), $this->parked( $order->get_id() ) );
		$records = ( new Fiscal_Record_Store() )->list(
			array(
				'order_id' => $order->get_id(),
				'type' => 'sale_day_correction',
			)
		);
		$this->assertCount( 1, $records );
		$this->assertSame( $sales[1]['id'], $records[0]['corrects_record_id'] );
	}

	/** Repeated corrections append to the latest sale without entering a session or closure. */
	public function test_reattribution_appends_changes_to_latest_sale_only(): void {
		// Arrange.
		$order = $this->order();
		$this->pay( $order );
		$this->pay( $this->reopen( $order ) );
		$store = new Fiscal_Record_Store();
		$sales = $this->sales( $order->get_id() );
		$actor_id = get_current_user_id();
		$writers = Fiscal_Record_Writers::instance();
		$this->assertContains( 'reattribution', Fiscal_Record_Store::TYPES );

		// Act: a second correction back to the original values is a new document.
		$this->assertTrue( $writers->record_reattribution( $order, $actor_id, 1, 2, '12', '13' ) );
		$this->assertTrue( $writers->record_reattribution( $order, $actor_id, 2, 1, '13', '12' ) );

		// Assert.
		$records = $store->list(
			array(
				'order_id' => $order->get_id(),
				'type' => 'reattribution',
			)
		);
		$this->assertCount( 2, $records );
		$this->assertNotSame( $records[0]['source_id'], $records[1]['source_id'] );
		$this->assertSame(
			array(
				array(
					'field' => 'cashier',
					'from' => 1,
					'to' => 2,
				),
				array(
					'field' => 'store',
					'from' => '12',
					'to' => '13',
				),
			),
			$records[1]['payload']['changes']
		);
		foreach ( $records as $record ) {
			$this->assertSame( $sales[1]['id'], $record['corrects_record_id'] );
			foreach ( array( 'register_id', 'session_id', 'closure_id', 'carried_by_closure_id' ) as $field ) {
				$this->assertNull( $record[ $field ], $field );
			}
		}
		$this->assertSame( $sales, $this->sales( $order->get_id() ) );
		$this->assertSame(
			0,
			$store->count(
				array(
					'type' => 'reattribution',
					'session_id' => $order->get_meta( '_wcpos_session' ),
				)
			)
		);
	}

	/** Recovering an earlier sale last does not make it the completion a correction names. */
	public function test_reattribution_after_out_of_order_recovery_corrects_latest_completion_sale(): void {
		// Arrange: completion 1's sale is parked, then completion 2's sale lands first.
		$order = $this->order();
		$enrich = static function () {
			throw new \Error( 'boom' );
		};
		add_filter( 'wcpos_fiscal_snapshot_enrich', $enrich );
		try {
			$this->pay( $order );
		} finally {
			remove_filter( 'wcpos_fiscal_snapshot_enrich', $enrich );
		}
		$this->pay( $this->reopen( $order ) );
		$order = wc_get_order( $order->get_id() );
		$writers = Fiscal_Record_Writers::instance();
		$writers->recover( $order );
		$sales = $this->sales( $order->get_id() );
		$history = Completion_History::of( $order )->entries();
		$this->assertCount( 2, $sales );
		$this->assertSame( $history[1]['id'], $sales[0]['source_id'] );
		$this->assertSame( $history[0]['id'], $sales[1]['source_id'] );

		// Act.
		$this->assertTrue( $writers->record_reattribution( $order, get_current_user_id(), 1, 2, '12', '13' ) );

		// Assert.
		$records = ( new Fiscal_Record_Store() )->list(
			array(
				'order_id' => $order->get_id(),
				'type' => 'reattribution',
			)
		);
		$this->assertCount( 1, $records );
		$this->assertSame( $sales[0]['id'], $records[0]['corrects_record_id'] );
	}

	/** A missing latest sale must not redirect a correction to an older completion. */
	public function test_reattribution_latest_sale_insert_still_failing_returns_false_without_correction(): void {
		// Arrange: the older completion has a sale, but the latest document is parked.
		$order = $this->order();
		$this->pay( $order );
		$order = $this->reopen( $order );
		$this->with_sale_inserts_failing(
			function () use ( $order ): void {
				$this->pay( $order );
				$order = wc_get_order( $order->get_id() );
				$latest = Completion_History::of( $order )->latest();
				$this->assertSame( array( $latest['id'] ), array_keys( $this->parked( $order->get_id() ) ) );

				// Act and assert: recovery still cannot insert the latest sale.
				$this->assertFalse( Fiscal_Record_Writers::instance()->record_reattribution( $order, get_current_user_id(), 1, 2, '12', '13' ) );
			}
		);
		$this->assertCount( 1, $this->sales( $order->get_id() ) );
		$this->assertCount( 1, $this->parked( $order->get_id() ) );
		$this->assertSame(
			array(),
			( new Fiscal_Record_Store() )->list(
				array(
					'order_id' => $order->get_id(),
					'type' => 'reattribution',
				)
			)
		);
	}

	/** Recovery inserts the latest completion's parked sale before its attribution correction. */
	public function test_reattribution_latest_parked_sale_recovers_and_corrects_that_sale(): void {
		// Arrange.
		$order = $this->order();
		$this->pay( $order );
		$order = $this->reopen( $order );
		$this->with_sale_inserts_failing(
			function () use ( $order ): void {
				$this->pay( $order );
			}
		);
		$order = wc_get_order( $order->get_id() );
		$latest = Completion_History::of( $order )->latest();
		$this->assertSame( array( $latest['id'] ), array_keys( $this->parked( $order->get_id() ) ) );
		$this->assertCount( 1, $this->sales( $order->get_id() ) );

		// Act.
		$this->assertTrue( Fiscal_Record_Writers::instance()->record_reattribution( $order, get_current_user_id(), 1, 2, '12', '13' ) );

		// Assert.
		$sales = $this->sales( $order->get_id() );
		$this->assertCount( 2, $sales );
		$this->assertSame( $latest['id'], $sales[1]['source_id'] );
		$this->assertSame( array(), $this->parked( $order->get_id() ) );
		$records = ( new Fiscal_Record_Store() )->list(
			array(
				'order_id' => $order->get_id(),
				'type' => 'reattribution',
			)
		);
		$this->assertCount( 1, $records );
		$this->assertSame( $sales[1]['id'], $records[0]['corrects_record_id'] );
	}

	/** Legacy orders without completion history still correct their newest sale row. */
	public function test_reattribution_without_completion_history_corrects_newest_sale(): void {
		// Arrange: legacy rows have no completion history on the order.
		$order = $this->order();
		$store = new Fiscal_Record_Store();
		foreach ( array( 'older', 'newest' ) as $source ) {
			$sale = $store->record(
				array(
					'type' => 'sale',
					'order_id' => $order->get_id(),
					'source_id' => $source,
					'payload' => array(),
				)
			);
			$this->assertIsArray( $sale );
		}
		$this->assertNull( Completion_History::of( $order )->latest() );

		// Act.
		$this->assertTrue( Fiscal_Record_Writers::instance()->record_reattribution( $order, get_current_user_id(), 1, 2, '12', '13' ) );

		// Assert.
		$records = $store->list(
			array(
				'order_id' => $order->get_id(),
				'type' => 'reattribution',
			)
		);
		$this->assertCount( 1, $records );
		$this->assertSame( $sale['id'], $records[0]['corrects_record_id'] );
	}

	/** Orders without a sale may be reassigned without a fiscal correction. */
	public function test_reattribution_without_sale_returns_true(): void {
		$order = $this->order();
		$this->assertTrue( Fiscal_Record_Writers::instance()->record_reattribution( $order, get_current_user_id(), 1, 2, 'store-a', 'store-b' ) );
		$this->assertSame( array(), ( new Fiscal_Record_Store() )->list( array( 'order_id' => $order->get_id() ) ) );
	}

	/** A reopened legacy completion without a sale has nothing to correct. */
	public function test_reattribution_reopened_legacy_without_sale_returns_true_without_record(): void {
		// Arrange: completing outside a register leaves no history or fiscal sale.
		$order = $this->order();
		$order->set_date_paid( time() );
		$order->set_status( 'completed' );
		$order->save();
		$this->assertNull( Completion_History::of( $order )->latest() );
		$order = $this->reopen( $order );
		$this->assertTrue( Completion_History::of( $order )->latest()['legacy'] );
		$this->assertSame( array(), ( new Fiscal_Record_Store() )->list( array( 'order_id' => $order->get_id() ) ) );

		// Act and assert.
		$this->assertTrue( Fiscal_Record_Writers::instance()->record_reattribution( $order, get_current_user_id(), 1, 2, '12', '13' ) );
		$this->assertSame( array(), ( new Fiscal_Record_Store() )->list( array( 'order_id' => $order->get_id() ) ) );
	}

	/** A failed correction signals listeners but must not ask for sale recovery. */
	public function test_reattribution_failed_insert_returns_false_without_recovery_note(): void {
		$order = $this->order();
		$this->pay( $order );
		$notes = wc_get_order_notes( array( 'order_id' => $order->get_id() ) );
		$failed = array();
		$observe = static function ( $type ) use ( &$failed ): void {
			$failed[] = $type;
		};
		$stuck = static fn( $value, $old ) => $old;
		add_filter( 'pre_update_option_wcpos_fiscal_sequence_reattribution', $stuck, 10, 2 );
		add_action( 'wcpos_fiscal_record_failed', $observe );
		try {
			$result = Fiscal_Record_Writers::instance()->record_reattribution( $order, get_current_user_id(), 1, 2, '12', '13' );
		} finally {
			remove_filter( 'pre_update_option_wcpos_fiscal_sequence_reattribution', $stuck, 10 );
			remove_action( 'wcpos_fiscal_record_failed', $observe );
		}

		$this->assertFalse( $result );
		$this->assertSame( array( 'reattribution' ), $failed );
		$this->assertEquals( $notes, wc_get_order_notes( array( 'order_id' => $order->get_id() ) ) );
		$this->assertSame(
			array(),
			( new Fiscal_Record_Store() )->list(
				array(
					'order_id' => $order->get_id(),
					'type' => 'reattribution',
				)
			)
		);
	}

	/** Two completions insert two sale rows through record(), the second superseding the first. */
	public function test_two_completions_write_two_sale_rows_through_record(): void {
		// Arrange.
		$order = $this->order();
		$this->pay( $order );

		// Act: reopened unchanged and completed again.
		$this->pay( $this->reopen( $order ) );

		// Assert.
		$sales   = $this->sales( $order->get_id() );
		$history = Completion_History::of( wc_get_order( $order->get_id() ) )->entries();
		$this->assertCount( 2, $sales );
		$this->assertNotSame( $sales[0]['number'], $sales[1]['number'] );
		$this->assertSame( $history[0]['id'], $sales[0]['source_id'] );
		$this->assertSame( $history[1]['id'], $sales[1]['source_id'] );
		$this->assertNull( $sales[0]['corrects_record_id'] );
		$this->assertSame( 1, $sales[0]['payload']['fiscal']['completion'] );
		$this->assertNull( $sales[0]['payload']['fiscal']['supersedes'] );
		$this->assertNull( $sales[0]['payload']['fiscal']['adjustment'] );
		$this->assertSame( $sales[0]['id'], $sales[1]['corrects_record_id'] );
		$this->assertSame( 2, $sales[1]['payload']['fiscal']['completion'] );
		$this->assertSame(
			array(
				'record_id' => $sales[0]['id'],
				'completion_id' => $history[0]['id'],
				'total' => '100.00',
			),
			$sales[1]['payload']['fiscal']['supersedes']
		);
		$this->assertSame( '0.00', $sales[1]['payload']['fiscal']['adjustment'] );
	}

	/** Completion 2 at another register names that register in its frozen document as well as its columns. */
	public function test_a_recompletion_at_another_register_names_it_in_the_payload_and_the_columns(): void {
		// Arrange: completed at register A (the till tuple), reopened. Free holds one register.
		$this->use_multi_register_repository();
		$registers = new \WCPOS\WooCommercePOS\Services\Register_Store();
		$a         = $registers->create(
			array(
				'name' => 'Register A',
				'store_id' => 12,
			)
		)['id'];
		$b         = $registers->create(
			array(
				'name' => 'Register B',
				'store_id' => 12,
			)
		)['id'];
		$order     = $this->order();
		$order->update_meta_data( '_wcpos_register', $a );
		$order->save();
		$this->pay( $order );
		$reopened = $this->reopen( $order );

		// Act: closed at register B.
		Register_Sale::complete(
			$reopened,
			array(
				'register_id' => $b,
				'sale_time' => '2026-10-20T09:15:00+02:00',
				'sale_tz' => 'Europe/Berlin',
				'sale_counter' => '42',
			)
		);

		// Assert.
		$sales = $this->sales( $order->get_id() );
		$this->assertCount( 2, $sales );
		$this->assertSame( $a, $sales[0]['register_id'] );
		$this->assertSame( $a, $sales[0]['payload']['register']['id'] );
		$this->assertSame( $b, $sales[1]['register_id'] );
		$this->assertSame( $b, $sales[1]['payload']['register']['id'] );
		$this->assertSame( 'Register B', $sales[1]['payload']['register']['name'] );
		$this->assertSame( 'Europe/Berlin', $sales[1]['payload']['fiscal']['sale_tz'] );
		$this->assertSame( 42, $sales[1]['payload']['fiscal']['sale_counter'] );
		$this->assertSame( $a, wc_get_order( $order->get_id() )->get_meta( '_wcpos_register' ) );
	}

	/** Building completion 2's document leaves the order object the later listeners read untouched. */
	public function test_the_completion_copy_shares_no_meta_with_the_order(): void {
		// Arrange.
		$order    = $this->order();
		$till     = (string) $order->get_meta( '_wcpos_register' );
		$this->pay( $order );
		$reopened = $this->reopen( $order );
		$seen     = array();
		$listener = static function ( $completed ) use ( &$seen ): void {
			$seen[] = (string) $completed->get_meta( '_wcpos_register' );
		};
		add_action( 'wcpos_sale_completed', $listener, 20 );

		// Act: completed again at another register, after the sale writer (10) built its document.
		Register_Sale::complete( $reopened, array( 'register_id' => wp_generate_uuid4() ) );
		remove_action( 'wcpos_sale_completed', $listener, 20 );

		// Assert.
		$this->assertCount( 2, $this->sales( $order->get_id() ) );
		$this->assertSame( array( $till ), $seen );
	}

	/** A re-completion in another session is late against that session's closure, not the first sale's. */
	public function test_a_recompletion_in_a_closed_session_is_late_against_that_sessions_closure(): void {
		// Arrange: completed in session A (open, no closure); session B is already closed.
		$session_a = $this->closure_session( null, 'open' );
		$session_b = $this->closure_session();
		$closure_b = ( new \WCPOS\WooCommercePOS\Services\Closure_Store() )->create( $this->closure_fields( $session_b ) );
		$order     = $this->order();
		$order->update_meta_data( '_wcpos_session', $session_a['id'] );
		$order->save();
		$take = static function ( \WC_Order $order, array $session, string $amount ): void {
			Register_Sale::cash(
				wc_get_order( $order->get_id() ),
				array(
					'id' => wp_generate_uuid4(),
					'method_id' => 'pos_cash',
					'amount' => $amount,
					'session_id' => $session['id'],
				),
				array(
					'register_id' => $session['register_id'],
					'session_id' => $session['id'],
				)
			);
		};
		$take( $order, $session_a, '100.00' );
		$reopened = $this->reopen( $order );
		$reopened->set_total( '120.00' );
		$reopened->save();

		// Act: the extra 20.00 is taken in session B, after B's closure.
		$take( $order, $session_b, '20.00' );

		// Assert.
		$late = ( new Fiscal_Record_Store() )->list(
			array(
				'type' => 'late_sale',
				'order_id' => $order->get_id(),
			)
		);
		$this->assertCount( 2, Completion_History::of( wc_get_order( $order->get_id() ) )->entries() );
		$this->assertCount( 1, $late );
		$this->assertSame( $closure_b['id'], $late[0]['closure_id'] );
		$this->assertSame( '20.0000', $late[0]['payload']['expected_delta']['cash'] );
	}

	/** Each completion that lands after its session's closure writes its own late_sale. */
	public function test_each_late_completion_writes_its_own_late_sale(): void {
		// Arrange: sessions A and B are both already closed.
		$closures = new \WCPOS\WooCommercePOS\Services\Closure_Store();
		$session_a = $this->closure_session();
		$session_b = $this->closure_session();
		$closure_a = $closures->create( $this->closure_fields( $session_a ) );
		$closure_b = $closures->create( $this->closure_fields( $session_b ) );
		$order     = $this->order();
		$order->update_meta_data( '_wcpos_session', $session_a['id'] );
		$order->save();
		$take = static function ( \WC_Order $order, array $session, string $amount ): void {
			Register_Sale::cash(
				wc_get_order( $order->get_id() ),
				array(
					'id' => wp_generate_uuid4(),
					'method_id' => 'pos_cash',
					'amount' => $amount,
					'session_id' => $session['id'],
				),
				array(
					'register_id' => $session['register_id'],
					'session_id' => $session['id'],
				)
			);
		};

		// Act: completion 1 in A, then reopened and completion 2 in B.
		$take( $order, $session_a, '100.00' );
		$reopened = $this->reopen( $order );
		$reopened->set_total( '120.00' );
		$reopened->save();
		$take( $order, $session_b, '20.00' );
		$order   = wc_get_order( $order->get_id() );
		$history = Completion_History::of( $order )->entries();
		Fiscal_Record_Writers::instance()->record_sale( $order, $history[1] );

		// Assert.
		$late  = array_reverse(
			( new Fiscal_Record_Store() )->list(
				array(
					'type' => 'late_sale',
					'order_id' => $order->get_id(),
				)
			)
		);
		$sales = $this->sales( $order->get_id() );
		$this->assertCount( 2, $late );
		$this->assertNotSame( $late[0]['source_id'], $late[1]['source_id'] );
		$this->assertSame( $closure_a['id'], $late[0]['closure_id'] );
		$this->assertSame( $sales[0]['id'], $late[0]['corrects_record_id'] );
		$this->assertSame( $closure_b['id'], $late[1]['closure_id'] );
		$this->assertSame( $sales[1]['id'], $late[1]['corrects_record_id'] );
		$this->assertSame( Fiscal_Record_Store::digest_source_id( 'late_sale:' . $sales[1]['id'] ), $late[1]['source_id'] );
	}

	/** A later late correction in the same closed session carries only the legs no earlier one carried. */
	public function test_a_later_late_sale_carries_only_new_legs(): void {
		// Arrange: session S is already closed.
		$session = $this->closure_session();
		( new \WCPOS\WooCommercePOS\Services\Closure_Store() )->create( $this->closure_fields( $session ) );
		$order = $this->order();
		$order->update_meta_data( '_wcpos_session', $session['id'] );
		$order->save();
		$at   = array(
			'register_id' => $session['register_id'],
			'session_id' => $session['id'],
		);
		$cash = static function ( \WC_Order $order, string $amount ) use ( $session, $at ): void {
			Register_Sale::cash(
				$order,
				array(
					'id' => wp_generate_uuid4(),
					'method_id' => 'pos_cash',
					'amount' => $amount,
					'session_id' => $session['id'],
				),
				$at
			);
		};

		// Act: completion 1 (100.00), completion 2 adds 20.00, completion 3 adds nothing.
		$cash( $order, '100.00' );
		$reopened = $this->reopen( $order );
		$reopened->set_total( '120.00' );
		$reopened->save();
		$cash( $order, '20.00' );
		$again = $this->reopen( $order );
		Register_Sale::complete( $again, $at );

		// Assert.
		$this->assertCount( 3, Completion_History::of( wc_get_order( $order->get_id() ) )->entries() );
		$late = array_reverse(
			( new Fiscal_Record_Store() )->list(
				array(
					'type' => 'late_sale',
					'order_id' => $order->get_id(),
				)
			)
		);
		$this->assertCount( 2, $late );
		$this->assertSame( array( '100.00' ), array_column( $late[0]['payload']['tender_rows'], 'amount' ) );
		$this->assertSame( array( '20.00' ), array_column( $late[1]['payload']['tender_rows'], 'amount' ) );
		$this->assertSame( '20.0000', $late[1]['payload']['expected_delta']['cash'] );
	}

	/** A sale opened in A and paid in B completes in B, and is late against B's closure. */
	public function test_a_payment_in_another_closed_session_is_late_against_that_session(): void {
		// Arrange.
		$a = $this->closure_session( null, 'open' );
		$b = $this->closure_session();
		$closures = new Closure_Store();
		$closure = $closures->create( $this->closure_fields( $b ) );
		$order = $this->order();
		$order->update_meta_data( '_wcpos_session', $a['id'] );
		$order->update_meta_data( '_wcpos_register', $a['register_id'] );
		$order->save();

		// Act.
		Register_Sale::cash(
			$order,
			array(
				'method_id' => 'pos_cash',
				'amount' => '100.00',
				'session_id' => $b['id'],
				'register_id' => $b['register_id'],
			),
			array()
		);

		// Assert.
		$entry = Completion_History::of( wc_get_order( $order->get_id() ) )->latest();
		$this->assertSame( $b['id'], $entry['session'] );
		$late = $this->late_sales( $order->get_id() );
		$this->assertCount( 1, $late );
		$this->assertSame( $closure['id'], $late[0]['closure_id'] );
		$this->assertSame( $b['register_id'], $late[0]['register_id'] );
		$this->assertSame( $b['id'], $late[0]['session_id'] );
		$this->assertNull( $late[0]['device_time'] );
		$this->assertNull( $late[0]['device_tz'] );
		$this->assertSame( $this->sales( $order->get_id() )[0]['id'], $late[0]['corrects_record_id'] );
		$this->assertSame( '100.0000', $late[0]['payload']['expected_delta']['cash'] );
		$corrections = $closures->corrections_for( $closure['id'] );
		$this->assertCount( 1, $corrections );
		$this->assertSame( '100.0000', $corrections[0]['figures']['sales_delta'] );
	}

	/**
	 * A late sale inherits the order's clock only in the session that opened it.
	 *
	 * @dataProvider late_sale_sessions
	 *
	 * @param bool $own      Whether the order was paid in its own session.
	 * @param bool $capitals Whether the order stores its till ids in capitals.
	 */
	public function test_a_late_sale_carries_the_orders_clock_only_for_the_orders_own_session( bool $own, bool $capitals ): void {
		// Arrange.
		$a     = $this->closure_session( null, $own ? 'counting' : 'closed' );
		$taken = $own ? $a : $this->closure_session( $a['register_id'] );
		( new Closure_Store() )->create( $this->closure_fields( $taken ) );
		$order = $this->order();
		$order->update_meta_data( '_wcpos_session', $capitals ? strtoupper( $a['id'] ) : $a['id'] );
		$order->update_meta_data( '_wcpos_register', $capitals ? strtoupper( $a['register_id'] ) : $a['register_id'] );
		$order->save();
		$at = array(
			'session_id' => $taken['id'],
			'register_id' => $taken['register_id'],
		);

		// Act.
		Register_Sale::cash(
			$order,
			$at + array(
				'method_id' => 'pos_cash',
				'amount' => '100.00',
			),
			$at
		);

		// Assert.
		$late = $this->late_sales( $order->get_id() );
		$this->assertCount( 1, $late );
		$this->assertSame( $taken['id'], $late[0]['session_id'] );
		$this->assertNotEmpty( $order->get_meta( '_wcpos_sale_time' ) );
		$this->assertSame( $own ? $order->get_meta( '_wcpos_sale_time' ) : null, $late[0]['device_time'] );
		$this->assertSame( $own ? $order->get_meta( '_wcpos_sale_tz' ) : null, $late[0]['device_tz'] );
	}

	/** Sessions that can take a late payment on the same register. */
	public static function late_sale_sessions(): array {
		return array(
			'its own session' => array( true, false ),
			'a later session on the same register' => array( false, false ),
			'its own session, ids sent in capitals' => array( true, true ),
		);
	}

	/** Each closed session gets only its own leg, and the completing session keeps its source id. */
	public function test_a_split_sale_late_in_two_closed_sessions_writes_one_correction_each(): void {
		// Arrange.
		$a = $this->closure_session();
		$b = $this->closure_session();
		$closure_a = ( new Closure_Store() )->create( $this->closure_fields( $a ) );
		$closure_b = ( new Closure_Store() )->create( $this->closure_fields( $b ) );
		$order = $this->order();
		$order->update_meta_data( '_wcpos_session', $a['id'] );
		$order->update_meta_data( '_wcpos_register', $a['register_id'] );
		$order->save();
		$at_a = array(
			'session_id' => $a['id'],
			'register_id' => $a['register_id'],
		);
		$at_b = array(
			'session_id' => $b['id'],
			'register_id' => $b['register_id'],
		);

		// Act.
		$cash = array( 'method_id' => 'pos_cash' );
		$leg_b = Register_Sale::cash( $order, $at_b + $cash + array( 'amount' => '40.00' ), $at_b );
		$leg_a = Register_Sale::cash( $order, $at_a + $cash + array( 'amount' => '60.00' ), $at_a );

		// Assert.
		$late = $this->late_sales( $order->get_id() );
		$this->assertCount( 2, $late );
		$by_closure = array_column( $late, null, 'closure_id' );
		$late_a = $by_closure[ $closure_a['id'] ];
		$late_b = $by_closure[ $closure_b['id'] ];
		$this->assertSame( '60.0000', $late_a['payload']['expected_delta']['cash'] );
		$this->assertSame( '40.0000', $late_b['payload']['expected_delta']['cash'] );
		$this->assertNotSame( $leg_a['id'], $leg_b['id'] );
		$this->assertSame( array( $leg_a['id'] ), array_column( $late_a['payload']['tender_rows'], 'id' ) );
		$this->assertSame( array( $leg_b['id'] ), array_column( $late_b['payload']['tender_rows'], 'id' ) );
		$this->assertNotSame( $late_a['source_id'], $late_b['source_id'] );
		$sale = $this->sales( $order->get_id() )[0];
		$this->assertSame( Fiscal_Record_Store::digest_source_id( 'late_sale:' . $sale['id'] ), $late_a['source_id'] );
	}

	/** Completing the sale in open B still corrects the first payment in closed A. */
	public function test_a_late_leg_is_corrected_when_another_open_session_completes_the_sale(): void {
		// Arrange.
		$a = $this->closure_session();
		$b = $this->closure_session( null, 'open' );
		$closure = ( new Closure_Store() )->create( $this->closure_fields( $a ) );
		$order = $this->order();
		$order->update_meta_data( '_wcpos_session', $a['id'] );
		$order->update_meta_data( '_wcpos_register', $a['register_id'] );
		$order->save();
		$at_a = array(
			'session_id' => $a['id'],
			'register_id' => $a['register_id'],
		);
		$at_b = array(
			'session_id' => $b['id'],
			'register_id' => $b['register_id'],
		);

		// Act.
		$cash = array( 'method_id' => 'pos_cash' );
		Register_Sale::cash( $order, $at_a + $cash + array( 'amount' => '40.00' ), $at_a );
		Register_Sale::cash( $order, $at_b + $cash + array( 'amount' => '60.00' ), $at_b );

		// Assert.
		$late = $this->late_sales( $order->get_id() );
		$this->assertCount( 1, $late );
		$this->assertSame( $closure['id'], $late[0]['closure_id'] );
		$this->assertSame( '40.0000', $late[0]['payload']['expected_delta']['cash'] );
	}

	/** Replaying A and later completing in B never carries B's first payment twice. */
	public function test_another_sessions_late_leg_is_corrected_once_across_replay_and_recompletion(): void {
		// Arrange.
		$a = $this->closure_session( null, 'open' );
		$b = $this->closure_session();
		$closure = ( new Closure_Store() )->create( $this->closure_fields( $b ) );
		$order = $this->order();
		$order->update_meta_data( '_wcpos_session', $a['id'] );
		$order->update_meta_data( '_wcpos_register', $a['register_id'] );
		$order->save();
		$at_a = array(
			'session_id' => $a['id'],
			'register_id' => $a['register_id'],
		);
		$at_b = array(
			'session_id' => $b['id'],
			'register_id' => $b['register_id'],
		);
		$cash = array( 'method_id' => 'pos_cash' );
		Register_Sale::cash( $order, $at_b + $cash + array( 'amount' => '100.00' ), $at_a );
		$this->assertCount( 1, $this->late_sales( $order->get_id() ) );

		// Act.
		Fiscal_Record_Writers::instance()->record_sale( wc_get_order( $order->get_id() ) );
		$this->assertCount( 1, $this->late_sales( $order->get_id() ) );
		$reopened = $this->reopen( $order );
		$reopened->set_total( '120.00' );
		$reopened->save();
		Register_Sale::cash( $reopened, $at_b + $cash + array( 'amount' => '20.00' ), $at_b );

		// Assert.
		$late = array_reverse( $this->late_sales( $order->get_id() ) );
		$this->assertCount( 2, $late );
		$this->assertSame( array( $closure['id'], $closure['id'] ), array_column( $late, 'closure_id' ) );
		$this->assertSame( array( '100.00' ), array_column( $late[0]['payload']['tender_rows'], 'amount' ) );
		$this->assertSame( array( '20.00' ), array_column( $late[1]['payload']['tender_rows'], 'amount' ) );
	}

	/** A refused second correction leaves the sale visible to the payments sweep. */
	public function test_a_late_sale_refused_for_the_second_session_is_written_once_by_the_sweep(): void {
		$a         = $this->closure_session();
		$b         = $this->closure_session();
		$closure_a = ( new Closure_Store() )->create( $this->closure_fields( $a ) );
		$closure_b = ( new Closure_Store() )->create( $this->closure_fields( $b ) );
		$order     = $this->order();
		$id        = $order->get_id();
		$leg_b     = $this->cash_in( $order, $b, '40.00' );
		$calls     = 0;
		$refuse    = static function ( $value, $old ) use ( &$calls ) {
			return 2 === ++$calls ? $old : $value;
		};

		add_filter( 'pre_update_option_wcpos_fiscal_sequence_late_sale', $refuse, 10, 2 );
		try {
			$leg_a = $this->cash_in( $order, $a, '60.00' );
		} finally {
			remove_filter( 'pre_update_option_wcpos_fiscal_sequence_late_sale', $refuse );
		}
		$sale = $this->sales( $id )[0];
		$this->assertSame( array( $closure_a['id'] ), array_column( $this->late_sales( $id ), 'closure_id' ) );
		$document = array(
			'kind'          => 'late_sale',
			'completion_id' => $sale['source_id'],
		);
		$this->assertSame( array( 'late_sale:' . $sale['source_id'] => $document ), $this->parked( $id ) );
		$this->assertContains( $id, Fiscal_Record_Writers::orders_owed_a_sale( 10, 0 ) );

		Fiscal_Record_Writers::instance()->retry( wc_get_order( $id ) );
		$late = $this->late_sales( $id );
		$this->assertCount( 2, $late );
		$by_closure = array_column( $late, null, 'closure_id' );
		$late_a     = $by_closure[ $closure_a['id'] ];
		$late_b     = $by_closure[ $closure_b['id'] ];
		$this->assertSame( '60.0000', $late_a['payload']['expected_delta']['cash'] );
		$this->assertSame( '40.0000', $late_b['payload']['expected_delta']['cash'] );
		$this->assertSame( array( $leg_a['id'] ), array_column( $late_a['payload']['tender_rows'], 'id' ) );
		$this->assertSame( array( $leg_b['id'] ), array_column( $late_b['payload']['tender_rows'], 'id' ) );
		$this->assertSame( $sale['id'], $late_a['corrects_record_id'] );
		$this->assertSame( $sale['id'], $late_b['corrects_record_id'] );
		$this->assertSame( array(), $this->parked( $id ) );
		$this->assertNotContains( $id, Fiscal_Record_Writers::orders_owed_a_sale( 10, 0 ) );

		Fiscal_Record_Writers::instance()->retry( wc_get_order( $id ) );
		$this->assertSame( $late, $this->late_sales( $id ) );
	}

	/** A refusal in the completing session must not block the other session. */
	public function test_a_late_sale_refused_for_the_first_session_still_writes_the_second(): void {
		$a         = $this->closure_session();
		$b         = $this->closure_session();
		$closure_a = ( new Closure_Store() )->create( $this->closure_fields( $a ) );
		$closure_b = ( new Closure_Store() )->create( $this->closure_fields( $b ) );
		$order     = $this->order();
		$id        = $order->get_id();
		$leg_b     = $this->cash_in( $order, $b, '40.00' );
		$calls     = 0;
		$refuse    = static function ( $value, $old ) use ( &$calls ) {
			return 1 === ++$calls ? $old : $value;
		};

		add_filter( 'pre_update_option_wcpos_fiscal_sequence_late_sale', $refuse, 10, 2 );
		try {
			$leg_a = $this->cash_in( $order, $a, '60.00' );
		} finally {
			remove_filter( 'pre_update_option_wcpos_fiscal_sequence_late_sale', $refuse );
		}
		$sale = $this->sales( $id )[0];
		$this->assertSame( array( $closure_b['id'] ), array_column( $this->late_sales( $id ), 'closure_id' ) );
		$this->assertArrayHasKey( 'late_sale:' . $sale['source_id'], $this->parked( $id ) );

		Fiscal_Record_Writers::instance()->retry( wc_get_order( $id ) );
		$late = $this->late_sales( $id );
		$this->assertCount( 2, $late );
		$by_closure = array_column( $late, null, 'closure_id' );
		$late_a     = $by_closure[ $closure_a['id'] ];
		$late_b     = $by_closure[ $closure_b['id'] ];
		$this->assertSame( '60.0000', $late_a['payload']['expected_delta']['cash'] );
		$this->assertSame( '40.0000', $late_b['payload']['expected_delta']['cash'] );
		$this->assertSame( array( $leg_a['id'] ), array_column( $late_a['payload']['tender_rows'], 'id' ) );
		$this->assertSame( array( $leg_b['id'] ), array_column( $late_b['payload']['tender_rows'], 'id' ) );
		$this->assertSame( $sale['id'], $late_a['corrects_record_id'] );
		$this->assertSame( $sale['id'], $late_b['corrects_record_id'] );
		$this->assertSame( array(), $this->parked( $id ) );
	}

	/** The first exception reaches the failure handler after the other session is corrected. */
	public function test_a_late_sale_that_throws_for_the_first_session_still_writes_the_second(): void {
		$a         = $this->closure_session();
		$b         = $this->closure_session();
		$closure_a = ( new Closure_Store() )->create( $this->closure_fields( $a ) );
		$closure_b = ( new Closure_Store() )->create( $this->closure_fields( $b ) );
		$order     = $this->order();
		$id        = $order->get_id();
		$leg_b     = $this->cash_in( $order, $b, '40.00' );
		$calls     = 0;
		$refuse    = static function ( $value ) use ( &$calls ) {
			if ( 1 === ++$calls ) {
				throw new \LogicException( 'The first late_sale insert throws.' );
			}
			return $value;
		};
		$signals = did_action( 'wcpos_fiscal_record_failed' );

		add_filter( 'pre_update_option_wcpos_fiscal_sequence_late_sale', $refuse );
		try {
			$leg_a = $this->cash_in( $order, $a, '60.00' );
		} finally {
			remove_filter( 'pre_update_option_wcpos_fiscal_sequence_late_sale', $refuse );
		}
		$sale = $this->sales( $id )[0];
		$this->assertSame( array( $closure_b['id'] ), array_column( $this->late_sales( $id ), 'closure_id' ) );
		$this->assertArrayHasKey( 'late_sale:' . $sale['source_id'], $this->parked( $id ) );
		$this->assertSame( $signals + 1, did_action( 'wcpos_fiscal_record_failed' ) );
		$notes = wp_list_pluck( wc_get_order_notes( array( 'order_id' => $id ) ), 'content' );
		$this->assertCount( 1, array_filter( $notes, static fn( $note ) => false !== strpos( $note, 'could not be written' ) ) );

		Fiscal_Record_Writers::instance()->retry( wc_get_order( $id ) );
		$late = $this->late_sales( $id );
		$this->assertCount( 2, $late );
		$by_closure = array_column( $late, null, 'closure_id' );
		$late_a     = $by_closure[ $closure_a['id'] ];
		$late_b     = $by_closure[ $closure_b['id'] ];
		$this->assertSame( '60.0000', $late_a['payload']['expected_delta']['cash'] );
		$this->assertSame( '40.0000', $late_b['payload']['expected_delta']['cash'] );
		$this->assertSame( array( $leg_a['id'] ), array_column( $late_a['payload']['tender_rows'], 'id' ) );
		$this->assertSame( array( $leg_b['id'] ), array_column( $late_b['payload']['tender_rows'], 'id' ) );
		$this->assertSame( $sale['id'], $late_a['corrects_record_id'] );
		$this->assertSame( $sale['id'], $late_b['corrects_record_id'] );
		$this->assertSame( array(), $this->parked( $id ) );
	}

	/** A reopen leaves the original completion's correction owed. */
	public function test_a_refused_late_sale_of_a_reopened_order_is_written_by_the_sweep(): void {
		$a       = $this->closure_session();
		$closure = ( new Closure_Store() )->create( $this->closure_fields( $a ) );
		$order   = $this->order();
		$id      = $order->get_id();
		$stuck   = static fn( $value, $old ) => $old;

		add_filter( 'pre_update_option_wcpos_fiscal_sequence_late_sale', $stuck, 10, 2 );
		try {
			$leg = $this->cash_in( $order, $a, '100.00' );
		} finally {
			remove_filter( 'pre_update_option_wcpos_fiscal_sequence_late_sale', $stuck );
		}
		$sale = $this->sales( $id )[0];
		$this->assertSame( array(), $this->late_sales( $id ) );
		$this->assertArrayHasKey( 'late_sale:' . $sale['source_id'], $this->parked( $id ) );

		$reopened = $this->reopen( $order );
		$this->assertNull( Completion_History::of( $reopened )->standing() );
		Fiscal_Record_Writers::instance()->retry( wc_get_order( $id ) );

		$late = $this->late_sales( $id );
		$this->assertCount( 1, $late );
		$this->assertSame( $closure['id'], $late[0]['closure_id'] );
		$this->assertSame( $sale['id'], $late[0]['corrects_record_id'] );
		$this->assertSame( '100.0000', $late[0]['payload']['expected_delta']['cash'] );
		$this->assertSame( array( $leg['id'] ), array_column( $late[0]['payload']['tender_rows'], 'id' ) );
		$this->assertSame( array(), $this->parked( $id ) );
	}

	/**
	 * A payment taken after a reopen and voided after the sweep appears in no write-once record.
	 *
	 * @dataProvider provide_refused_records
	 * @param string $refused Record type refused while the sale completed.
	 */
	public function test_a_payment_voided_after_the_sweep_is_in_no_late_sale( string $refused ): void {
		$a       = $this->closure_session();
		$closure = ( new Closure_Store() )->create( $this->closure_fields( $a ) );
		$order   = $this->order();
		$id      = $order->get_id();
		$stuck   = static fn( $value, $old ) => $old;

		add_filter( 'pre_update_option_wcpos_fiscal_sequence_' . $refused, $stuck, 10, 2 );
		try {
			$counted = $this->cash_in( $order, $a, '100.00' );
		} finally {
			remove_filter( 'pre_update_option_wcpos_fiscal_sequence_' . $refused, $stuck );
		}
		$this->assertNotEmpty( $this->parked( $id ) );
		$this->assertSame( array(), $this->late_sales( $id ) );

		$reopened = $this->reopen( $order );
		$reopened->set_total( '150.00' );
		$reopened->save();
		$extra = $this->cash_in( $order, $a, '20.00' );
		$this->assertIsArray( $extra );
		$this->assertNull( Completion_History::of( wc_get_order( $id ) )->standing() );

		Fiscal_Record_Writers::instance()->retry( wc_get_order( $id ) );
		$late = $this->late_sales( $id );
		$this->assertCount( 1, $late );
		$this->assertSame( array( $counted['id'] ), array_column( $late[0]['payload']['tender_rows'], 'id' ) );
		$this->assertSame( '100.0000', $late[0]['payload']['expected_delta']['cash'] );
		$this->assertSame( $this->sales( $id )[0]['id'], $late[0]['corrects_record_id'] );
		$this->assertSame( array(), $this->parked( $id ) );

		$voided = Ledger::instance()->void( wc_get_order( $id ), $extra['id'], 'Changed mind' );
		$this->assertSame( 'voided', $voided['status'] );
		$last = $this->cash_in( $order, $a, '50.00' );
		$this->assertCount( 2, Completion_History::of( wc_get_order( $id ) )->entries() );
		Fiscal_Record_Writers::instance()->retry( wc_get_order( $id ) );

		$late = $this->late_sales( $id );
		$this->assertCount( 2, $late );
		$this->assertSame( array( $closure['id'], $closure['id'] ), array_column( $late, 'closure_id' ) );
		$expected = array( $counted['id'], $last['id'] );
		$actual   = array_column( array_merge( $late[0]['payload']['tender_rows'], $late[1]['payload']['tender_rows'] ), 'id' );
		sort( $expected );
		sort( $actual );
		$this->assertSame( $expected, $actual );
		$this->assertNotContains( $extra['id'], $actual );

		$cash = 0.0;
		foreach ( ( new Closure_Store() )->corrections_for( $closure['id'] ) as $correction ) {
			$cash += (float) ( $correction['figures']['expected_delta']['cash'] ?? 0 );
		}
		$this->assertSame( 150.0, $cash );
		$this->assertSame( array(), $this->parked( $id ) );
	}

	/** Provides the record types refused during sale completion. */
	public static function provide_refused_records(): array {
		return array(
			'late sale refused' => array( 'late_sale' ),
			'sale refused'      => array( 'sale' ),
		);
	}

	/**
	 * A one-item sale with a known tax breakdown.
	 *
	 * @param array $session Session row.
	 */
	private function sale_for_facts( array $session ): \WC_Order {
		$order = $this->order();
		$order->update_meta_data( Pos_Uuid::META_KEY, wp_generate_uuid4() );
		$order->update_meta_data( '_wcpos_session', $session['id'] );
		$order->update_meta_data( '_wcpos_register', $session['register_id'] );
		$item = new \WC_Order_Item_Product();
		$item->set_name( 'Tea' );
		$item->set_quantity( 1 );
		$item->set_subtotal( '0.99' );
		$item->set_total( '0.99' );
		$item->set_taxes(
			array(
				'total'    => array( 7 => '0.10' ),
				'subtotal' => array( 7 => '0.10' ),
			)
		);
		$order->add_item( $item );
		$tax = new \WC_Order_Item_Tax();
		$tax->set_rate_id( 7 );
		$tax->set_label( 'VAT 10%' );
		$tax->set_rate_percent( '10' );
		$tax->set_tax_total( '0.10' );
		$tax->set_shipping_tax_total( '0' );
		$order->add_item( $tax );
		$order->set_total( '1.09' );
		$order->set_cart_tax( '0.10' );
		$order->save();
		return wc_get_order( $order->get_id() );
	}

	/**
	 * Close a session with the till's counted sales.
	 *
	 * @param array $session       Session row.
	 * @param mixed $counted_sales Submitted breakdown.
	 * @param int   $number        Closure number.
	 */
	private function close_counting( array $session, $counted_sales, int $number = 1 ): array {
		$fields = $this->closure_fields( $session, $number );
		$fields['breakdowns']['counted_sales'] = $counted_sales;
		return ( new Closure_Store() )->create( $fields );
	}

	/**
	 * The till's count of completions for one order.
	 *
	 * @param \WC_Order $order Order.
	 * @param int       $count Completions counted.
	 * @param mixed     $facts Figures the till counted, or null to omit them.
	 */
	private function counted( \WC_Order $order, int $count, $facts = null ): array {
		$entry = array(
			'order_uuid' => $order->get_meta( Pos_Uuid::META_KEY ),
			'count'      => $count,
		);
		if ( null !== $facts ) {
			$entry['counted_facts'] = $facts;
		}
		return $entry;
	}

	/** The full sale figures for one tea. */
	private function tea_facts(): array {
		return array(
			'transaction_count' => 1,
			'items_sold'        => '1',
			'discounts'         => array(
				'count' => 0,
				'amount' => '0.0000',
			),
			'tax_rates'         => array(
				7 => array(
					'rate'  => 7,
					'name'  => 'VAT 10%',
					'net'   => '0.9900',
					'tax'   => '0.1000',
					'gross' => '1.0900',
				),
			),
		);
	}

	/** The late payment carries the whole sale once without changing the closed session. */
	public function test_late_sale_facts_split_payment_after_closure_carries_the_whole_sale(): void {
		// Arrange.
		global $wpdb;
		$session = $this->closure_session();
		$order   = $this->sale_for_facts( $session );
		$id      = $order->get_id();
		$this->cash_in( $order, $session, '0.50' );
		$closure = $this->close_counting( $session, array() );
		$table   = ( new Register_Session_Store() )->table_name();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Owned table; the id is prepared.
		$sql = $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %s", $session['id'] );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Owned table; the id is prepared.
		$before = $wpdb->get_row( $sql, ARRAY_A );

		// Act.
		$this->cash_in( $order, $session, '0.59' );

		// Assert.
		$late = $this->late_sales( $id );
		$this->assertSame( 1, count( $late ) );
		$this->assertSame( $closure['id'], $late[0]['closure_id'] );
		$this->assertSame( '0.5900', $late[0]['payload']['expected_delta']['cash'] );
		$this->assertSame( 1, count( $late[0]['payload']['tender_rows'] ) );
		$this->assertSame( $this->tea_facts(), $late[0]['payload']['sale_facts'] );

		Fiscal_Record_Writers::instance()->record_sale( wc_get_order( $id ) );
		Fiscal_Record_Writers::instance()->retry( wc_get_order( $id ) );
		$this->assertSame( $late, $this->late_sales( $id ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Owned table; the id is prepared.
		$after = $wpdb->get_row( $sql, ARRAY_A );
		$this->assertSame( $before, $after );
		$store = new Closure_Store();
		$this->assertSame( $closure, $store->get( $closure['id'] ) );
		$corrections = $store->corrections_for( $closure['id'] );
		$this->assertSame( 1, count( $corrections ) );
		$this->assertSame(
			array(
				'expected_delta' => array( 'cash' => '0.5900' ),
				'sales_delta'    => '0.5900',
				'refunds_delta'  => '0.0000',
				'sale_facts'     => $this->tea_facts(),
			),
			$corrections[0]['figures']
		);
		$next = Session_Figures::for_session( $this->closure_session( $session['register_id'] ) );
		$this->assertSame( 0, $next->sales_count() );
		$this->assertSame( '0', $next->items_sold() );
		$this->assertSame( array(), $next->tax_rates() );
	}

	/** The sweep recovers the original sale figures even after the cashier replaces the items. */
	public function test_late_sale_facts_refused_then_reopened_and_edited_are_swept_from_the_sale_record(): void {
		// Arrange.
		$session = $this->closure_session();
		$order   = $this->sale_for_facts( $session );
		$id      = $order->get_id();
		$this->cash_in( $order, $session, '0.50' );
		$this->close_counting( $session, array() );
		$stuck = static fn( $value, $old ) => $old;
		add_filter( 'pre_update_option_wcpos_fiscal_sequence_late_sale', $stuck, 10, 2 );
		try {
			$this->cash_in( $order, $session, '0.59' );
		} finally {
			remove_filter( 'pre_update_option_wcpos_fiscal_sequence_late_sale', $stuck );
		}
		$this->assertSame( array(), $this->late_sales( $id ) );
		$key = 'late_sale:' . $this->sales( $id )[0]['source_id'];
		$this->assertSame( true, array_key_exists( $key, $this->parked( $id ) ) );
		$reopened = $this->reopen( $order );
		$reopened->remove_order_items();
		$item = new \WC_Order_Item_Product();
		$item->set_name( 'Coffee' );
		$item->set_quantity( 5 );
		$item->set_subtotal( '50.00' );
		$item->set_total( '50.00' );
		$reopened->add_item( $item );
		$reopened->set_total( '50.00' );
		$reopened->save();

		// Act.
		Fiscal_Record_Writers::instance()->retry( wc_get_order( $id ) );

		// Assert.
		$late = $this->late_sales( $id );
		$this->assertSame( 1, count( $late ) );
		$this->assertSame( '0.5900', $late[0]['payload']['expected_delta']['cash'] );
		$this->assertSame( $this->tea_facts(), $late[0]['payload']['sale_facts'] );
		$this->assertSame( array(), $this->parked( $id ) );
	}

	/** A delayed fiscal record needs no correction when the till counted the sale and its payment. */
	public function test_late_sale_facts_sale_the_closure_lists_writes_no_record(): void {
		// Arrange.
		$session = $this->closure_session();
		$order   = $this->sale_for_facts( $session );
		$id      = $order->get_id();
		$this->with_sale_inserts_failing( fn() => $this->cash_in( $order, $session, '1.09' ) );
		$this->assertSame( array(), $this->sales( $id ) );
		$this->close_counting( $session, array( $this->counted( $order, 1 ) ) );

		// Act.
		Fiscal_Record_Writers::instance()->retry( wc_get_order( $id ) );

		// Assert.
		$this->assertSame( 1, count( $this->sales( $id ) ) );
		$this->assertSame( array(), $this->late_sales( $id ) );
		$this->assertSame( array(), $this->parked( $id ) );
	}

	/** The sweep supplies missing sale figures once when the closure already counted the payment. */
	public function test_late_sale_facts_sale_missing_from_a_closure_with_its_payments_writes_facts_only(): void {
		// Arrange.
		$session = $this->closure_session();
		$order   = $this->sale_for_facts( $session );
		$id      = $order->get_id();
		$this->with_sale_inserts_failing( fn() => $this->cash_in( $order, $session, '1.09' ) );
		$this->assertSame( array(), $this->sales( $id ) );
		$this->close_counting( $session, array() );

		// Act.
		Fiscal_Record_Writers::instance()->retry( wc_get_order( $id ) );

		// Assert.
		$late = $this->late_sales( $id );
		$this->assertSame( 1, count( $late ) );
		$this->assertSame( array(), $late[0]['payload']['tender_rows'] );
		$this->assertSame( array( 'cash' => '0.0000' ), $late[0]['payload']['expected_delta'] );
		$this->assertSame( array( 'cash' => '0.0000' ), $late[0]['payload']['variance_delta'] );
		$this->assertSame( $this->tea_facts(), $late[0]['payload']['sale_facts'] );
		Fiscal_Record_Writers::instance()->retry( wc_get_order( $id ) );
		$this->assertSame( 1, count( $this->late_sales( $id ) ) );
	}

	/**
	 * Each completion carries facts only when its position exceeds the till's count.
	 *
	 * @dataProvider provide_listed_counts
	 * @param int|null $count Listed count, or null for an unlisted order.
	 * @param array    $facts Whether each completion needs facts.
	 */
	public function test_late_sale_facts_two_completions_follow_the_listed_count( ?int $count, array $facts ): void {
		// Arrange.
		$session = $this->closure_session();
		$order   = $this->sale_for_facts( $session );
		$id      = $order->get_id();
		$this->close_counting( $session, null === $count ? array() : array( $this->counted( $order, $count ) ) );

		// Act.
		$this->cash_in( $order, $session, '1.09' );
		Register_Sale::complete(
			$this->reopen( $order ),
			array(
				'register_id' => $session['register_id'],
				'session_id'  => $session['id'],
			)
		);

		// Assert.
		$history = Completion_History::of( wc_get_order( $id ) )->entries();
		$this->assertSame( 2, count( $history ) );
		$this->assertSame( array( $session['id'], $session['id'] ), array_column( $history, 'session' ) );
		$sales = $this->sales( $id );
		$late  = array_reverse( $this->late_sales( $id ) );
		$this->assertSame( $facts[1] ? 2 : 1, count( $late ) );
		$by_sale = array_column( $late, 'payload', 'corrects_record_id' );
		$this->assertSame( true, array_key_exists( $sales[0]['id'], $by_sale ) );
		$first = $by_sale[ $sales[0]['id'] ];
		if ( $facts[0] ) {
			$this->assertSame( $this->tea_facts(), $first['sale_facts'] );
		} else {
			$this->assertSame( false, array_key_exists( 'sale_facts', $first ) );
		}
		$this->assertSame( $facts[1], array_key_exists( $sales[1]['id'], $by_sale ) );
		if ( $facts[1] ) {
			$second = $by_sale[ $sales[1]['id'] ];
			$this->assertSame( array(), $second['tender_rows'] );
			$this->assertSame( $this->tea_facts_times( 0, 1 ), $second['sale_facts'] );
		}
	}

	/** Counts submitted for an order completed twice in the session. */
	public static function provide_listed_counts(): array {
		return array(
			'not listed' => array( null, array( true, true ) ),
			'count 0'    => array( 0, array( true, true ) ),
			'count 1'    => array( 1, array( false, true ) ),
			'count 2'    => array( 2, array( false, false ) ),
		);
	}

	/** An uppercase UUID covers only its own order. */
	public function test_late_sale_facts_order_uuid_matches_without_case_and_only_itself(): void {
		// Arrange.
		$session = $this->closure_session();
		$first   = $this->sale_for_facts( $session );
		$second  = $this->sale_for_facts( $session );
		$entry   = $this->counted( $first, 1 );
		$entry['order_uuid'] = strtoupper( $entry['order_uuid'] );
		$this->close_counting( $session, array( $entry ) );

		// Act.
		$this->cash_in( $first, $session, '1.09' );
		$this->cash_in( $second, $session, '1.09' );

		// Assert.
		$this->assertSame( false, array_key_exists( 'sale_facts', $this->late_sales( $first->get_id() )[0]['payload'] ) );
		$this->assertSame( $this->tea_facts(), $this->late_sales( $second->get_id() )[0]['payload']['sale_facts'] );
	}

	/** An uppercase order UUID matches a lowercase entry in the till's counted sales. */
	public function test_late_sale_facts_uppercase_order_uuid_matches_a_lowercase_entry(): void {
		// Arrange.
		$session = $this->closure_session();
		$order   = $this->sale_for_facts( $session );
		$entry   = $this->counted( $order, 1 );
		$upper   = strtoupper( $entry['order_uuid'] );
		$order->update_meta_data( Pos_Uuid::META_KEY, $upper );
		$order->save();
		$this->close_counting( $session, array( $entry ) );

		// Act.
		$this->cash_in( $order, $session, '1.09' );

		// Assert.
		$this->assertSame( $upper, wc_get_order( $order->get_id() )->get_meta( Pos_Uuid::META_KEY ) );
		$late = $this->late_sales( $order->get_id() );
		$this->assertSame( 1, count( $late ) );
		$this->assertArrayNotHasKey( 'sale_facts', $late[0]['payload'] );
	}

	/** A completion without its own session corrects only the money taken. */
	public function test_late_sale_facts_completion_without_its_own_session_writes_money_only(): void {
		// Arrange.
		$session = $this->closure_session();
		$order   = $this->sale_for_facts( $session );
		$id      = $order->get_id();
		$this->close_counting( $session, array() );
		$stuck = static fn( $value, $old ) => $old;
		add_filter( 'pre_update_option_wcpos_fiscal_sequence_late_sale', $stuck, 10, 2 );
		try {
			$this->cash_in( $order, $session, '1.09' );
		} finally {
			remove_filter( 'pre_update_option_wcpos_fiscal_sequence_late_sale', $stuck );
		}
		$this->assertSame( array(), $this->late_sales( $id ) );
		$order   = wc_get_order( $id );
		$history = json_decode( (string) $order->get_meta( Completion_Stamp::META_KEY ), true );
		$history[0]['session'] = null;
		$order->update_meta_data( Completion_Stamp::META_KEY, wp_json_encode( $history ) );
		$order->save();

		// Act.
		Fiscal_Record_Writers::instance()->retry( wc_get_order( $id ) );

		// Assert.
		$late = $this->late_sales( $id );
		$this->assertSame( 1, count( $late ) );
		$this->assertSame( '1.0900', $late[0]['payload']['expected_delta']['cash'] );
		$this->assertArrayNotHasKey( 'sale_facts', $late[0]['payload'] );
	}

	/** Each session counts only the completions that took place there. */
	public function test_late_sale_facts_position_counts_only_the_sessions_own_completions(): void {
		// Arrange.
		$a         = $this->closure_session();
		$b         = $this->closure_session();
		$order     = $this->sale_for_facts( $a );
		$id        = $order->get_id();
		$listed    = array( $this->counted( $order, 1 ) );
		$closure_a = $this->close_counting( $a, $listed );
		$this->close_counting( $b, $listed );

		// Act.
		$this->cash_in( $order, $a, '1.09' );
		Register_Sale::complete(
			$this->reopen( $order ),
			array(
				'register_id' => $b['register_id'],
				'session_id'  => $b['id'],
			)
		);

		// Assert.
		$history = Completion_History::of( wc_get_order( $id ) )->entries();
		$this->assertSame( array( $a['id'], $b['id'] ), array_column( $history, 'session' ) );
		$sales = $this->sales( $id );
		$late  = array_reverse( $this->late_sales( $id ) );
		$this->assertSame( 2, count( $late ) );
		$this->assertSame( array( $closure_a['id'], $closure_a['id'] ), array_column( $late, 'closure_id' ) );
		$this->assertSame( array( $sales[0]['id'], $sales[1]['id'] ), array_column( $late, 'corrects_record_id' ) );
		$this->assertSame( false, array_key_exists( 'sale_facts', $late[0]['payload'] ) );
		$this->assertSame( $this->tea_facts_times( -1, 0 ), $late[1]['payload']['sale_facts'] );
	}

	/** The sweep still treats the first completion as counted after a second completion. */
	public function test_late_sale_facts_first_completion_keeps_its_place_when_swept_after_a_second(): void {
		// Arrange.
		$session = $this->closure_session();
		$order   = $this->sale_for_facts( $session );
		$id      = $order->get_id();
		$this->close_counting( $session, array( $this->counted( $order, 1 ) ) );
		$stuck = static fn( $value, $old ) => $old;
		add_filter( 'pre_update_option_wcpos_fiscal_sequence_late_sale', $stuck, 10, 2 );
		try {
			$this->cash_in( $order, $session, '1.09' );
		} finally {
			remove_filter( 'pre_update_option_wcpos_fiscal_sequence_late_sale', $stuck );
		}
		$this->assertSame( array(), $this->late_sales( $id ) );
		$this->assertSame( 1, count( $this->parked( $id ) ) );

		// Act.
		Register_Sale::complete(
			$this->reopen( $order ),
			array(
				'register_id' => $session['register_id'],
				'session_id'  => $session['id'],
			)
		);
		Fiscal_Record_Writers::instance()->retry( wc_get_order( $id ) );

		// Assert.
		$sales = $this->sales( $id );
		$late  = $this->late_sales( $id );
		$this->assertSame( 2, count( $sales ) );
		$this->assertSame( 1, count( $late ) );
		$this->assertSame( $sales[1]['id'], $late[0]['corrects_record_id'] );
		$this->assertSame( $this->tea_facts_times( 0, 1 ), $late[0]['payload']['sale_facts'] );
		$this->assertSame( '1.0900', $late[0]['payload']['expected_delta']['cash'] );
		$this->assertSame( array(), $this->parked( $id ) );
	}

	/** Two entries for the same order cover both completions despite a malformed entry. */
	public function test_late_sale_facts_listed_counts_of_one_order_add_up(): void {
		// Arrange.
		$session = $this->closure_session();
		$order   = $this->sale_for_facts( $session );
		$this->close_counting( $session, array( 'x', $this->counted( $order, 1 ), $this->counted( $order, 1 ) ) );

		// Act.
		$this->cash_in( $order, $session, '1.09' );
		Register_Sale::complete(
			$this->reopen( $order ),
			array(
				'register_id' => $session['register_id'],
				'session_id'  => $session['id'],
			)
		);

		// Assert.
		$late = $this->late_sales( $order->get_id() );
		$this->assertSame( 1, count( $late ) );
		$this->assertArrayNotHasKey( 'sale_facts', $late[0]['payload'] );
	}

	/** An order without a UUID cannot match a listed entry that also lacks one. */
	public function test_late_sale_facts_order_without_a_uuid_matches_no_entry(): void {
		// Arrange.
		$session = $this->closure_session();
		$order   = $this->sale_for_facts( $session );
		$order->delete_meta_data( Pos_Uuid::META_KEY );
		$order->save();
		$this->close_counting( $session, array( array( 'count' => 5 ) ) );

		// Act.
		$this->cash_in( $order, $session, '1.09' );

		// Assert.
		$late = $this->late_sales( $order->get_id() );
		$this->assertSame( 1, count( $late ) );
		$this->assertSame( $this->tea_facts(), $late[0]['payload']['sale_facts'] );
	}

	/**
	 * A missing or malformed list preserves the money-only correction.
	 *
	 * @dataProvider provide_unusable_lists
	 * @param mixed $list Submitted value, or false to omit the key.
	 */
	public function test_late_sale_facts_without_a_usable_list_writes_money_only( $list ): void {
		// Arrange.
		$session = $this->closure_session();
		$order   = $this->sale_for_facts( $session );
		$store   = new Closure_Store();
		$closure = false === $list ? $store->create( $this->closure_fields( $session ) ) : $this->close_counting( $session, $list );

		// Act.
		$this->cash_in( $order, $session, '1.09' );

		// Assert.
		$late = $this->late_sales( $order->get_id() );
		$this->assertSame( 1, count( $late ) );
		$keys = array_keys( $late[0]['payload'] );
		sort( $keys );
		$this->assertSame( array( 'expected_delta', 'tender_rows', 'variance_delta' ), $keys );
		$this->assertSame( '1.0900', $late[0]['payload']['expected_delta']['cash'] );
		$corrections = $store->corrections_for( $closure['id'] );
		$this->assertSame( false, array_key_exists( 'sale_facts', $corrections[0]['figures'] ) );
	}

	/** Values that supply no list of counted sales. */
	public static function provide_unusable_lists(): array {
		return array(
			'null'   => array( null ),
			'text'   => array( 'x' ),
			'number' => array( 3 ),
			'object' => array(
				array(
					'order_uuid' => 'x',
					'count' => 1,
				),
			),
			'absent' => array( false ),
		);
	}

	/** Only the session that completed the sale receives its figures across two late payments. */
	public function test_late_sale_facts_only_the_completing_session_gets_them(): void {
		// Arrange.
		$a = $this->closure_session();
		$b = $this->closure_session();
		$closure_a = $this->close_counting( $a, array() );
		$closure_b = $this->close_counting( $b, array() );
		$order = $this->sale_for_facts( $a );

		// Act.
		$this->cash_in( $order, $b, '0.50' );
		$this->cash_in( $order, $a, '0.59' );

		// Assert.
		$late = $this->late_sales( $order->get_id() );
		$this->assertSame( 2, count( $late ) );
		$payloads = array_column( $late, 'payload', 'closure_id' );
		$this->assertSame( $this->tea_facts(), $payloads[ $closure_a['id'] ]['sale_facts'] );
		$this->assertSame( false, array_key_exists( 'sale_facts', $payloads[ $closure_b['id'] ] ) );
		$this->assertSame( '0.5000', $payloads[ $closure_b['id'] ]['expected_delta']['cash'] );
	}

	/** The tender correction carries no sale figures. The close already corrected the sale its list left out. */
	public function test_late_sale_facts_tender_correction_has_none(): void {
		// Arrange.
		$session = $this->closure_session();
		list( $order, $card ) = $this->card_sale_in( $session );
		$closure = $this->close_counting( $session, array() );

		// Act.
		$this->correct_to_cash( $order, $card['id'] );

		// Assert.
		$late = $this->late_sales( $order->get_id() );
		$this->assertSame( 2, count( $late ) );
		$this->assertSame( 'tender_correction', $late[0]['payload']['kind'] );
		$this->assertSame( false, array_key_exists( 'sale_facts', $late[0]['payload'] ) );
		$this->assertSame( true, array_key_exists( 'sale_facts', $late[1]['payload'] ) );
		$this->assertSame( 1, count( $this->facts_on( $order->get_id(), $closure['id'] ) ) );
	}

	/** The late sale matches the open session's item, discount and tax figures. */
	public function test_late_sale_facts_equal_the_session_figures_of_the_same_sale(): void {
		// Arrange.
		$session = $this->closure_session( null, 'open' );
		$order   = $this->order();
		$order->update_meta_data( Pos_Uuid::META_KEY, wp_generate_uuid4() );
		$order->update_meta_data( '_wcpos_session', $session['id'] );
		$order->update_meta_data( '_wcpos_register', $session['register_id'] );
		$item = new \WC_Order_Item_Product();
		$item->set_name( 'Tea' );
		$item->set_quantity( 3 );
		$item->set_subtotal( '12.00' );
		$item->set_total( '10.00' );
		$item->set_taxes(
			array(
				'total'    => array(
					1 => '2.00',
					2 => '0.50',
				),
				'subtotal' => array(
					1 => '2.40',
					2 => '0.60',
				),
			)
		);
		$order->add_item( $item );
		$second = new \WC_Order_Item_Product();
		$second->set_name( 'Coffee' );
		$second->set_quantity( 2 );
		$second->set_subtotal( '4.00' );
		$second->set_total( '4.00' );
		$second->set_taxes(
			array(
				'total'    => array( 2 => '0.20' ),
				'subtotal' => array( 2 => '0.20' ),
			)
		);
		$order->add_item( $second );
		$shipping = new \WC_Order_Item_Shipping();
		$shipping->set_total( '5.00' );
		$shipping->set_taxes( array( 'total' => array( 1 => '1.00' ) ) );
		$order->add_item( $shipping );
		$fee = new \WC_Order_Item_Fee();
		$fee->set_total( '2.00' );
		$fee->set_taxes( array( 'total' => array( 1 => '0.40' ) ) );
		$order->add_item( $fee );
		$coupon = new \WC_Order_Item_Coupon();
		$coupon->set_code( 'tenner' );
		$coupon->set_discount( '2.00' );
		$coupon->set_discount_tax( '0.50' );
		$order->add_item( $coupon );
		foreach ( array( array( 1, '20', '2.40', '1.00' ), array( 2, '5', '0.70', '0' ) ) as list( $rate, $percent, $tax, $shipping_tax ) ) {
			$line = new \WC_Order_Item_Tax();
			$line->set_rate_id( $rate );
			$line->set_label( 'VAT ' . $percent . '%' );
			$line->set_rate_percent( $percent );
			$line->set_tax_total( $tax );
			$line->set_shipping_tax_total( $shipping_tax );
			$order->add_item( $line );
		}
		$order->set_discount_total( '2.00' );
		$order->set_discount_tax( '0.50' );
		$order->set_cart_tax( '3.10' );
		$order->set_shipping_tax( '1.00' );
		$order->set_shipping_total( '5.00' );
		$order->set_total( '25.10' );
		$order->save();
		$this->with_sale_inserts_failing( fn() => $this->cash_in( $order, $session, '25.10' ) );
		$figures = Session_Figures::for_session( $session );
		$expected = array(
			'transaction_count' => $figures->sales_count(),
			'items_sold'        => $figures->items_sold(),
			'discounts'         => $figures->discounts(),
			'tax_rates'         => $figures->tax_rates(),
		);

		// Act.
		$counting = ( new Register_Session_Store() )->transition(
			$session,
			array(
				'status'                  => 'counting',
				'counting_started_at_gmt' => '2026-09-11 11:00:00',
			)
		);
		$this->close_counting( $counting, array() );
		Fiscal_Record_Writers::instance()->retry( wc_get_order( $order->get_id() ) );

		// Assert.
		$late = $this->late_sales( $order->get_id() );
		$this->assertSame( 1, count( $late ) );
		$facts = $late[0]['payload']['sale_facts'];
		$this->assertSame( $expected, $facts );
		$this->assertSame( '5', $facts['items_sold'] );
		$this->assertSame(
			array(
				'count' => 1,
				'amount' => '2.5000',
			),
			$facts['discounts']
		);
		$this->assertSame( '17.0000', $facts['tax_rates'][1]['net'] );
		$this->assertSame( '3.4000', $facts['tax_rates'][1]['tax'] );
		$this->assertSame( '20.4000', $facts['tax_rates'][1]['gross'] );
		$this->assertSame( '14.0000', $facts['tax_rates'][2]['net'] );
		$this->assertSame( '0.7000', $facts['tax_rates'][2]['tax'] );
		$this->assertSame( '14.7000', $facts['tax_rates'][2]['gross'] );
	}

	/**
	 * Start counting an open session.
	 *
	 * @param array $session Open session row.
	 */
	private function start_count( array $session ): array {
		return ( new Register_Session_Store() )->transition(
			$session,
			array(
				'status'                  => 'counting',
				'counting_started_at_gmt' => '2026-09-11 11:00:00',
			)
		);
	}

	/** Closing with the payment counted and the sale unlisted writes one correction for the sale facts alone. */
	public function test_unlisted_recorded_sale_close_writes_one_facts_only_correction(): void {
		// Arrange.
		$session = $this->closure_session( null, 'open' );
		$order   = $this->sale_for_facts( $session );
		$id      = $order->get_id();
		$this->cash_in( $order, $session, '1.09' );
		$sales = $this->sales( $id );
		$this->assertSame( 1, count( $sales ) );
		$this->assertSame( $session['id'], $sales[0]['session_id'] );

		// Act.
		$counting = $this->start_count( $session );
		$closure  = $this->close_counting( $counting, array() );

		// Assert.
		$this->assertSame( '1.0900', $closure['period_sales_total'] );
		$this->assertSame( array( 'cash' => '101.0900' ), $closure['expected'] );
		$this->assertSame( array(), $closure['breakdowns']['counted_sales'] );
		$fresh = wc_get_order( $id );
		$fresh->read_meta_data( true );
		$rows = Ledger::instance()->read( $fresh );
		$this->assertSame( 1, count( $rows ) );
		$this->assertSame( $closure['id'], $rows[0]['closure_id'] );
		$this->assertSame( $closure, ( new Closure_Store() )->get( $closure['id'] ) );

		$late = $this->late_sales( $id );
		$this->assertSame( 1, count( $late ) );
		$this->assertSame( $closure['id'], $late[0]['closure_id'] );
		$this->assertSame( $session['id'], $late[0]['session_id'] );
		$this->assertSame( $sales[0]['id'], $late[0]['corrects_record_id'] );
		$this->assertSame( Fiscal_Record_Store::digest_source_id( 'late_sale:' . $sales[0]['id'] ), $late[0]['source_id'] );
		$this->assertSame(
			array(
				'tender_rows'    => array(),
				'expected_delta' => array( 'cash' => '0.0000' ),
				'variance_delta' => array( 'cash' => '0.0000' ),
				'sale_facts'     => $this->tea_facts(),
			),
			$late[0]['payload']
		);

		$corrections = ( new Closure_Store() )->corrections_for( $closure['id'] );
		$this->assertSame( 1, count( $corrections ) );
		$this->assertSame(
			array(
				'expected_delta' => array( 'cash' => '0.0000' ),
				'sales_delta'    => '0.0000',
				'refunds_delta'  => '0.0000',
				'sale_facts'     => $this->tea_facts(),
			),
			$corrections[0]['figures']
		);
		$this->assertSame( array(), $this->parked( $id ) );
	}

	/** A closure that lists the recorded sale needs no correction. */
	public function test_listed_recorded_sale_close_writes_no_correction(): void {
		// Arrange.
		$session = $this->closure_session( null, 'open' );
		$order   = $this->sale_for_facts( $session );
		$id      = $order->get_id();
		$this->cash_in( $order, $session, '1.09' );
		$sales = $this->sales( $id );
		$this->assertSame( 1, count( $sales ) );
		$this->assertSame( $session['id'], $sales[0]['session_id'] );

		// Act.
		$counting = $this->start_count( $session );
		$this->close_counting( $counting, array( $this->counted( $order, 1 ) ) );

		// Assert.
		$this->assertSame( array(), $this->late_sales( $id ) );
		$this->assertSame( array(), $this->parked( $id ) );
	}

	/** A closure without a counted sales list leaves the recorded sale alone. */
	public function test_recorded_sale_close_without_a_counted_sales_key_writes_no_correction(): void {
		// Arrange.
		$session = $this->closure_session( null, 'open' );
		$order   = $this->sale_for_facts( $session );
		$id      = $order->get_id();
		$this->cash_in( $order, $session, '1.09' );
		$sales = $this->sales( $id );
		$this->assertSame( 1, count( $sales ) );
		$this->assertSame( $session['id'], $sales[0]['session_id'] );

		// Act.
		$counting = $this->start_count( $session );
		$closure  = ( new Closure_Store() )->create( $this->closure_fields( $counting ) );

		// Assert.
		$this->assertArrayNotHasKey( 'counted_sales', $closure['breakdowns'] );
		$this->assertSame( array(), $this->late_sales( $id ) );
		$this->assertSame( array(), $this->parked( $id ) );
	}

	/** Closing with only the first of two recorded sales listed corrects the second alone. */
	public function test_two_recorded_sales_one_listed_close_corrects_only_the_other(): void {
		// Arrange.
		$session = $this->closure_session( null, 'open' );
		$first   = $this->sale_for_facts( $session );
		$second  = $this->sale_for_facts( $session );
		$this->cash_in( $first, $session, '1.09' );
		$this->cash_in( $second, $session, '1.09' );
		foreach ( array( $first, $second ) as $order ) {
			$sales = $this->sales( $order->get_id() );
			$this->assertSame( 1, count( $sales ) );
			$this->assertSame( $session['id'], $sales[0]['session_id'] );
		}

		// Act.
		$counting = $this->start_count( $session );
		$this->close_counting( $counting, array( $this->counted( $first, 1 ) ) );

		// Assert.
		$this->assertSame( array(), $this->late_sales( $first->get_id() ) );
		$late = $this->late_sales( $second->get_id() );
		$this->assertSame( 1, count( $late ) );
		$this->assertSame( array(), $late[0]['payload']['tender_rows'] );
		$this->assertSame( $this->tea_facts(), $late[0]['payload']['sale_facts'] );
	}

	/** Replaying the closure and sweeping the order preserve the original correction. */
	public function test_unlisted_recorded_sale_close_replayed_then_swept_keeps_one_correction(): void {
		// Arrange.
		$session = $this->closure_session( null, 'open' );
		$order   = $this->sale_for_facts( $session );
		$id      = $order->get_id();
		$this->cash_in( $order, $session, '1.09' );
		$sales = $this->sales( $id );
		$this->assertSame( 1, count( $sales ) );
		$this->assertSame( $session['id'], $sales[0]['session_id'] );
		$counting = $this->start_count( $session );
		$fields   = $this->closure_fields( $counting );
		$fields['breakdowns']['counted_sales'] = array();

		// Act.
		$closure = ( new Closure_Store() )->create( $fields );

		// Assert.
		$late = $this->late_sales( $id );
		$this->assertSame( 1, count( $late ) );
		$this->assertSame( $closure, ( new Closure_Store() )->create( $fields ) );
		$this->assertSame( $late, $this->late_sales( $id ) );
		Fiscal_Record_Writers::instance()->retry( wc_get_order( $id ) );
		$this->assertSame( $late, $this->late_sales( $id ) );
	}

	/** Closing A counts its share of a split payment and leaves both sales completed in B alone. */
	public function test_unlisted_recorded_sale_of_another_session_is_not_corrected(): void {
		// Arrange.
		$a     = $this->closure_session( null, 'open' );
		$b     = $this->closure_session( null, 'open' );
		$first = $this->sale_for_facts( $b );
		$split = $this->sale_for_facts( $b );
		$this->cash_in( $first, $b, '1.09' );
		$this->cash_in( $split, $a, '0.50' );
		$this->cash_in( $split, $b, '0.59' );
		foreach ( array( $first, $split ) as $order ) {
			$sales = $this->sales( $order->get_id() );
			$this->assertSame( 1, count( $sales ) );
			$this->assertSame( $b['id'], $sales[0]['session_id'] );
		}

		// Act.
		$counting = $this->start_count( $a );
		$closure  = $this->close_counting( $counting, array() );

		// Assert.
		$this->assertSame( '0.5000', $closure['period_sales_total'] );
		foreach ( array( $first, $split ) as $order ) {
			$this->assertSame( array(), $this->late_sales( $order->get_id() ) );
			$this->assertSame( array(), $this->parked( $order->get_id() ) );
		}
	}

	/**
	 * Record paid orders in the open session, oldest first.
	 *
	 * @param array $session Session row.
	 * @param int   $count   Number of sales.
	 * @return \WC_Order[]
	 */
	private function recorded_sales( array $session, int $count = 1 ): array {
		$orders = array();
		for ( $i = 0; $i < $count; ++$i ) {
			$order = $this->sale_for_facts( $session );
			$this->cash_in( $order, $session, '1.09' );
			$this->assertCount( 1, $this->sales( $order->get_id() ) );
			$orders[] = $order;
		}
		return $orders;
	}

	/**
	 * Post a closure or replay its ID as JSON.
	 *
	 * @param array $fields Closure fields.
	 */
	private function rest_close( array $fields ) {
		wp_get_current_user()->add_cap( 'manage_woocommerce_pos_cash' );
		wp_get_current_user()->add_cap( 'manage_woocommerce_pos_closures' );
		wp_get_current_user()->add_cap( 'view_woocommerce_pos_expected_cash' );
		foreach ( array( 'opened_at', 'closed_at', 'printed_at' ) as $key ) {
			if ( array_key_exists( $key . '_gmt', $fields ) ) {
				$fields[ $key ] = null === $fields[ $key . '_gmt' ] ? null : str_replace( ' ', 'T', $fields[ $key . '_gmt' ] ) . 'Z';
				unset( $fields[ $key . '_gmt' ] );
			}
		}
		$request = $this->wp_rest_post_request( '/wcpos/v2/closures' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( wp_json_encode( $fields ) );
		return $this->server->dispatch( $request );
	}

	/**
	 * Make an open order with discounted teas, two tax rates, a fee and shipping.
	 *
	 * @param array $session Session row.
	 * @param int   $teas    Number of teas.
	 */
	private function basket_sale( array $session, int $teas ): \WC_Order {
		$order = $this->order();
		$order->update_meta_data( Pos_Uuid::META_KEY, wp_generate_uuid4() );
		$order->update_meta_data( '_wcpos_session', $session['id'] );
		$order->update_meta_data( '_wcpos_register', $session['register_id'] );
		$item = new \WC_Order_Item_Product();
		$item->set_name( 'Tea' );
		$item->set_quantity( $teas );
		$item->set_subtotal( $teas + 0.50 );
		$item->set_total( $teas );
		$item->set_taxes(
			array(
				'total'    => array(
					1 => $teas * 0.20,
					2 => $teas * 0.05,
				),
				'subtotal' => array(
					1 => ( $teas + 0.50 ) * 0.20,
					2 => ( $teas + 0.50 ) * 0.05,
				),
			)
		);
		$order->add_item( $item );
		$fee = new \WC_Order_Item_Fee();
		$fee->set_total( '2.00' );
		$fee->set_taxes( array( 'total' => array( 1 => '0.40' ) ) );
		$order->add_item( $fee );
		$shipping = new \WC_Order_Item_Shipping();
		$shipping->set_total( '5.00' );
		$shipping->set_taxes( array( 'total' => array( 1 => '1.00' ) ) );
		$order->add_item( $shipping );
		$coupon = new \WC_Order_Item_Coupon();
		$coupon->set_code( 'tea' );
		$coupon->set_discount( '0.50' );
		$coupon->set_discount_tax( '0.125' );
		$order->add_item( $coupon );
		foreach ( array( array( 1, '20', $teas * 0.20 + 0.40, '1.00' ), array( 2, '5', $teas * 0.05, '0' ) ) as list( $rate, $percent, $tax, $shipping_tax ) ) {
			$line = new \WC_Order_Item_Tax();
			$line->set_rate_id( $rate );
			$line->set_label( 'VAT ' . $percent . '%' );
			$line->set_rate_percent( $percent );
			$line->set_tax_total( $tax );
			$line->set_shipping_tax_total( $shipping_tax );
			$order->add_item( $line );
		}
		$order->set_discount_total( '0.50' );
		$order->set_discount_tax( '0.125' );
		$order->set_cart_tax( $teas * 0.25 + 0.40 );
		$order->set_shipping_tax( '1.00' );
		$order->set_shipping_total( '5.00' );
		$order->set_total( $teas * 1.25 + 8.40 );
		$order->save();
		return wc_get_order( $order->get_id() );
	}

	/** A refusal leaves the session closed and both corrections for the sweep. */
	public function test_unlisted_sales_whose_correction_is_refused_are_parked_and_swept_once(): void {
		// Arrange.
		$session  = $this->closure_session( null, 'open' );
		$orders   = $this->recorded_sales( $session, 2 );
		$counting = $this->start_count( $session );
		$closure  = null;
		$notes    = array();
		foreach ( $orders as $order ) {
			$id           = $order->get_id();
			$notes[ $id ] = wc_get_order_notes( array( 'order_id' => $id ) );
		}
		$failures = 0;
		$observe  = static function () use ( &$failures ): void {
			++$failures;
		};

		// Act.
		add_action( 'wcpos_fiscal_record_failed', $observe );
		try {
			$this->with_late_sales_refused(
				function () use ( $counting, &$closure ): void {
					$closure = $this->close_counting( $counting, array() );
				}
			);
		} finally {
			remove_action( 'wcpos_fiscal_record_failed', $observe );
		}

		// Assert.
		$this->assertSame( 0, $failures );
		$this->assertIsArray( $closure );
		$this->assertSame( $closure, ( new Closure_Store() )->get( $closure['id'] ) );
		$this->assertSame( 'closed', ( new Register_Session_Store() )->get( $session['id'] )['status'] );
		foreach ( $orders as $order ) {
			$id     = $order->get_id();
			$sale   = $this->sales( $id )[0];
			$parked = $this->parked( $id );
			$key    = strtolower( 'late_sale:' . $sale['source_id'] );
			$this->assertEquals( $notes[ $id ], wc_get_order_notes( array( 'order_id' => $id ) ) );
			$this->assertSame( array(), $this->late_sales( $id ) );
			$this->assertSame( array( $key ), array_keys( $parked ) );
			$this->assertArrayNotHasKey( 'attempted_at', $parked[ $key ] );
			$this->assertSame( $sale['source_id'], $parked[ $key ]['completion_id'] );
		}
		foreach ( $orders as $order ) {
			$id = $order->get_id();
			Fiscal_Record_Writers::instance()->retry( wc_get_order( $id ) );
			Fiscal_Record_Writers::instance()->retry( wc_get_order( $id ) );
			$this->assertCount( 1, $this->late_sales( $id ) );
			$this->assertSame( array( $this->tea_facts() ), $this->facts_on( $id, $closure['id'] ) );
			$this->assertSame( array(), $this->parked( $id ) );
		}
	}

	/** A held order stops further waits and only a repeated close can find that order again. */
	public function test_unlisted_sale_whose_order_is_held_stops_the_inline_writing(): void {
		// Arrange.
		$session = $this->closure_session( null, 'open' );
		$orders  = $this->recorded_sales( $session, 2 );
		$older   = $orders[0]->get_id();
		$held    = $orders[1]->get_id();
		$fields  = $this->closure_fields( $this->start_count( $session ) );
		$fields['breakdowns']['counted_sales'] = array();
		$store     = new Closure_Store();
		$name      = 'wcpos_order_' . $held . '_' . get_current_blog_id();
		$contender = new \wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		$committed = false;
		$acquired  = null;
		$locks     = array();
		$hold      = static function ( $sql ) use ( $session, $name, $contender, &$committed, &$acquired, &$locks ) {
			if ( 'COMMIT' === $sql ) {
				$committed = true;
			} elseif ( $committed && null === $acquired && false !== strpos( $sql, "type = 'sale'" ) && false !== strpos( $sql, "session_id = '{$session['id']}'" ) ) {
				$acquired = (string) $contender->get_var( $contender->prepare( 'SELECT GET_LOCK(%s, 0)', $name ) );
			} elseif ( '1' === $acquired && false !== strpos( $sql, 'GET_LOCK(' ) ) {
				$locks[] = $sql;
				return str_replace( "GET_LOCK('{$name}', 5)", "GET_LOCK('{$name}', 0)", $sql );
			}
			return $sql;
		};

		// Act.
		add_filter( 'query', $hold );
		try {
			$closure = $store->create( $fields );
		} finally {
			remove_filter( 'query', $hold );
			$contender->get_var( $contender->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) );
			$contender->close();
		}

		// Assert.
		$this->assertSame( '1', $acquired );
		$this->assertIsArray( $closure );
		$this->assertSame( $closure, $store->get( $fields['id'] ) );
		$this->assertSame( array( "SELECT GET_LOCK('{$name}', 5)" ), array_values( preg_grep( '/, 5\s*\)/', $locks ) ) );
		$this->assertSame( array(), preg_grep( '/wcpos_register_/', $locks ) );
		$this->assertSame( array(), $this->late_sales( $older ) );
		$this->assertSame( array(), $this->late_sales( $held ) );
		$this->assertArrayHasKey( strtolower( 'late_sale:' . $this->sales( $older )[0]['source_id'] ), $this->parked( $older ) );
		$this->assertSame( array(), $this->parked( $held ) );

		Fiscal_Record_Writers::instance()->retry( wc_get_order( $older ) );
		Fiscal_Record_Writers::instance()->retry( wc_get_order( $held ) );
		$this->assertCount( 1, $this->late_sales( $older ) );
		$this->assertSame( array(), $this->late_sales( $held ) );
		$this->assertSame( $closure, $store->create( $fields ) );
		$this->assertCount( 1, $this->late_sales( $older ) );
		$this->assertCount( 1, $this->late_sales( $held ) );
	}

	/** A busy register costs one wait before the sweep takes over both sales. */
	public function test_unlisted_sales_whose_register_is_held_wait_for_the_lock_once(): void {
		// Arrange.
		$session   = $this->closure_session( null, 'open' );
		$orders    = $this->recorded_sales( $session, 2 );
		$counting  = $this->start_count( $session );
		$name      = 'wcpos_register_' . strtolower( $session['register_id'] );
		$contender = new \wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		$committed = false;
		$held      = null;
		$waits     = 0;
		$hold      = static function ( $sql ) use ( $session, $name, $contender, &$committed, &$held, &$waits ) {
			if ( 'COMMIT' === $sql ) {
				$committed = true;
			} elseif ( $committed && null === $held && false !== strpos( $sql, "type = 'sale'" ) && false !== strpos( $sql, "session_id = '{$session['id']}'" ) ) {
				$held = (string) $contender->get_var( $contender->prepare( 'SELECT GET_LOCK(%s, 0)', $name ) );
			} elseif ( '1' === $held && false !== strpos( $sql, "GET_LOCK( '{$name}', 10 )" ) ) {
				++$waits;
				return str_replace( "GET_LOCK( '{$name}', 10 )", "GET_LOCK( '{$name}', 0 )", $sql );
			}
			return $sql;
		};

		// Act.
		add_filter( 'query', $hold );
		try {
			$closure = $this->close_counting( $counting, array() );
		} finally {
			remove_filter( 'query', $hold );
			$contender->get_var( $contender->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) );
			$contender->close();
		}

		// Assert.
		$this->assertSame( '1', $held );
		$this->assertSame( $closure, ( new Closure_Store() )->get( $closure['id'] ) );
		$this->assertSame( 1, $waits );
		foreach ( $orders as $order ) {
			$id = $order->get_id();
			$this->assertSame( array(), $this->late_sales( $id ) );
			$this->assertArrayHasKey( strtolower( 'late_sale:' . $this->sales( $id )[0]['source_id'] ), $this->parked( $id ) );
		}
		foreach ( $orders as $order ) {
			$id = $order->get_id();
			Fiscal_Record_Writers::instance()->retry( wc_get_order( $id ) );
			Fiscal_Record_Writers::instance()->retry( wc_get_order( $id ) );
			$this->assertCount( 1, $this->late_sales( $id ) );
			$this->assertSame( array(), $this->parked( $id ) );
		}
	}

	/** The close reads one page and locks only the unlisted order. */
	public function test_listed_sales_take_no_lock_and_one_lookup_at_the_close(): void {
		// Arrange.
		$session   = $this->closure_session( null, 'open' );
		$orders    = $this->recorded_sales( $session, 3 );
		$list      = array( $this->counted( $orders[1], 1 ), $this->counted( $orders[2], 1 ) );
		$counting  = $this->start_count( $session );
		$committed = false;
		$locked    = array();
		$lookups   = 0;
		$observe   = static function ( $sql ) use ( $session, &$committed, &$locked, &$lookups ) {
			if ( 'COMMIT' === $sql ) {
				$committed = true;
			} elseif ( $committed ) {
				if ( preg_match( "/GET_LOCK\('wcpos_order_(\d+)_/", $sql, $matches ) ) {
					$locked[] = (int) $matches[1];
				}
				if ( false !== strpos( $sql, "type = 'sale'" ) && false !== strpos( $sql, "session_id = '{$session['id']}'" ) ) {
					++$lookups;
				}
			}
			return $sql;
		};

		// Act.
		add_filter( 'query', $observe );
		try {
			$this->close_counting( $counting, $list );
		} finally {
			remove_filter( 'query', $observe );
		}

		// Assert.
		$this->assertSame( array( $orders[0]->get_id() ), array_values( array_unique( $locked ) ) );
		$this->assertSame( 1, $lookups );
		$this->assertCount( 1, $this->late_sales( $orders[0]->get_id() ) );
		$this->assertSame( array(), $this->late_sales( $orders[1]->get_id() ) );
		$this->assertSame( array(), $this->late_sales( $orders[2]->get_id() ) );
		foreach ( $orders as $order ) {
			$this->assertSame( array(), $this->parked( $order->get_id() ) );
		}
	}

	/** Waiting for the first sale record leaves the other sale eligible for correction. */
	public function test_unlisted_sale_waiting_for_an_earlier_record_does_not_stop_the_others(): void {
		// Arrange.
		$session = $this->closure_session( null, 'open' );
		$plain   = $this->recorded_sales( $session )[0];
		$waiting = $this->sale_for_facts( $session );
		$id      = $waiting->get_id();
		$this->with_sale_inserts_failing(
			function () use ( $waiting, $session ): void {
				$this->cash_in( $waiting, $session, '1.09' );
				$this->cash_in( $this->add_tea( $waiting ), $session, '1.09' );
			}
		);
		$history = Completion_History::of( wc_get_order( $id ) )->entries();
		$calls   = 0;
		$refuse  = static function ( $value, $old ) use ( &$calls ) {
			return 1 === ++$calls ? $old : $value;
		};
		add_filter( 'pre_update_option_wcpos_fiscal_sequence_sale', $refuse, 10, 2 );
		try {
			Fiscal_Record_Writers::instance()->retry( wc_get_order( $id ) );
		} finally {
			remove_filter( 'pre_update_option_wcpos_fiscal_sequence_sale', $refuse, 10 );
		}
		$sales = $this->sales( $id );
		$this->assertCount( 1, $sales );
		$this->assertSame( $history[1]['id'], $sales[0]['source_id'] );
		$this->assertArrayHasKey( $history[0]['id'], $this->parked( $id ) );

		// Act.
		$closure = $this->close_counting( $this->start_count( $session ), array( $this->counted( $waiting, 1 ) ) );

		// Assert.
		$this->assertCount( 1, $this->late_sales( $plain->get_id() ) );
		$this->assertSame( array(), $this->parked( $plain->get_id() ) );
		$this->assertSame( array(), $this->late_sales( $id ) );
		$this->assertArrayHasKey( strtolower( 'late_sale:' . $history[1]['id'] ), $this->parked( $id ) );

		Fiscal_Record_Writers::instance()->retry( wc_get_order( $id ) );
		Fiscal_Record_Writers::instance()->retry( wc_get_order( $id ) );
		$this->assertCount( 2, $this->sales( $id ) );
		$this->assertCount( 1, $this->late_sales( $id ) );
		$this->assertSame( array( $this->tea_facts_times( 1, 1 ) ), $this->facts_on( $id, $closure['id'] ) );
		$this->assertSame( array(), $this->parked( $id ) );
	}

	/** A failed sale lookup leaves the caller with the committed closure. */
	public function test_close_returns_its_row_when_the_unlisted_sale_check_throws(): void {
		// Arrange.
		$session   = $this->closure_session( null, 'open' );
		$order     = $this->recorded_sales( $session )[0];
		$counting  = $this->start_count( $session );
		$committed = false;
		$threw     = false;
		$fail      = static function ( $sql ) use ( $session, &$committed, &$threw ) {
			if ( 'COMMIT' === $sql ) {
				$committed = true;
			} elseif ( $committed && ! $threw && false !== strpos( $sql, "type = 'sale'" ) && false !== strpos( $sql, "session_id = '{$session['id']}'" ) ) {
				$threw = true;
				throw new \Error( 'Sale lookup failed.' );
			}
			return $sql;
		};

		// Act.
		add_filter( 'query', $fail );
		try {
			$closure = $this->close_counting( $counting, array() );
		} finally {
			remove_filter( 'query', $fail );
		}

		// Assert.
		$this->assertTrue( $threw );
		$this->assertSame( $closure, ( new Closure_Store() )->get( $closure['id'] ) );
		$this->assertSame( 'closed', ( new Register_Session_Store() )->get( $session['id'] )['status'] );
		$this->assertSame( array(), $this->late_sales( $order->get_id() ) );
	}

	/** An error inserting the first correction leaves both sales for the sweep. */
	public function test_unlisted_sale_whose_insert_throws_is_parked_with_the_rest(): void {
		// Arrange.
		$session  = $this->closure_session( null, 'open' );
		$orders   = $this->recorded_sales( $session, 2 );
		$counting = $this->start_count( $session );
		$table    = ( new Fiscal_Record_Store() )->table_name();
		$throws   = 0;
		$fail     = static function ( $sql ) use ( $table, &$throws ) {
			if ( 0 === $throws && 0 === strpos( $sql, "INSERT INTO `{$table}`" ) && false !== strpos( $sql, "'late_sale'" ) ) {
				++$throws;
				throw new \Error( 'Correction insert failed.' );
			}
			return $sql;
		};

		// Act.
		add_filter( 'query', $fail );
		try {
			$closure = $this->close_counting( $counting, array() );
		} finally {
			remove_filter( 'query', $fail );
		}

		// Assert.
		$this->assertSame( 1, $throws );
		$this->assertSame( $closure, ( new Closure_Store() )->get( $closure['id'] ) );
		foreach ( $orders as $order ) {
			$id = $order->get_id();
			$this->assertSame( array(), $this->late_sales( $id ) );
			$this->assertArrayHasKey( strtolower( 'late_sale:' . $this->sales( $id )[0]['source_id'] ), $this->parked( $id ) );
		}
		foreach ( $orders as $order ) {
			$id = $order->get_id();
			Fiscal_Record_Writers::instance()->retry( wc_get_order( $id ) );
			$this->assertCount( 1, $this->late_sales( $id ) );
		}
	}

	/** Only the sale tried again gets an attempt time on a repeated refusal. */
	public function test_repeated_close_does_not_stamp_a_sale_it_did_not_try(): void {
		// Arrange.
		$session = $this->closure_session( null, 'open' );
		$orders  = $this->recorded_sales( $session, 2 );
		$fields  = $this->closure_fields( $this->start_count( $session ) );
		$fields['breakdowns']['counted_sales'] = array();
		$store = new Closure_Store();
		$close = static fn() => $store->create( $fields );
		$this->with_late_sales_refused( $close );
		$keys = array();
		foreach ( $orders as $order ) {
			$id          = $order->get_id();
			$keys[ $id ] = strtolower( 'late_sale:' . $this->sales( $id )[0]['source_id'] );
			$parked      = $this->parked( $id );
			$this->assertSame( array(), $this->late_sales( $id ) );
			$this->assertArrayHasKey( $keys[ $id ], $parked );
			$this->assertArrayNotHasKey( 'attempted_at', $parked[ $keys[ $id ] ] );
		}

		// Act.
		$this->with_late_sales_refused( $close );

		// Assert.
		$older  = $orders[0]->get_id();
		$newest = $orders[1]->get_id();
		$this->assertSame( array(), $this->late_sales( $newest ) );
		$this->assertSame( array(), $this->late_sales( $older ) );
		$this->assertArrayHasKey( 'attempted_at', $this->parked( $newest )[ $keys[ $newest ] ] );
		$this->assertArrayNotHasKey( 'attempted_at', $this->parked( $older )[ $keys[ $older ] ] );
		$close();
		foreach ( $orders as $order ) {
			$this->assertCount( 1, $this->late_sales( $order->get_id() ) );
			$this->assertSame( array(), $this->parked( $order->get_id() ) );
		}
	}

	/**
	 * A repeated close finds the sale missed when the first request died after commit.
	 *
	 * @dataProvider provide_repeated_closes
	 * @param string $path How the repeated close reaches the stored row.
	 */
	public function test_repeated_close_writes_the_correction_a_dead_request_missed( string $path ): void {
		// Arrange.
		$session = $this->closure_session( null, 'open' );
		$id      = $this->recorded_sales( $session )[0]->get_id();
		$fields  = $this->closure_fields( $this->start_count( $session ) );
		$fields['breakdowns']['counted_sales'] = array();
		$store  = new Closure_Store();
		$stored = null;
		$dead   = function () use ( $store, $fields, $id, &$stored ): void {
			$committed = false;
			$threw     = false;
			$fail      = static function ( $sql ) use ( $fields, &$committed, &$threw ) {
				if ( 'COMMIT' === $sql ) {
					$committed = true;
				} elseif ( $committed && ! $threw && false !== strpos( $sql, "type = 'sale'" ) && false !== strpos( $sql, "session_id = '{$fields['session_id']}'" ) ) {
					$threw = true;
					throw new \Error( 'Request died after commit.' );
				}
				return $sql;
			};
			add_filter( 'query', $fail );
			try {
				$stored = $store->create( $fields );
			} finally {
				remove_filter( 'query', $fail );
			}
			$this->assertTrue( $threw );
			$this->assertIsArray( $stored );
			$this->assertSame( $stored, $store->get( $fields['id'] ) );
			$this->assertSame( array(), $this->late_sales( $id ) );
			$this->assertSame( array(), $this->parked( $id ) );
			Fiscal_Record_Writers::instance()->retry( wc_get_order( $id ) );
			$this->assertSame( array(), $this->late_sales( $id ) );
		};
		if ( 'under the lock' !== $path ) {
			$dead();
		}
		$nested = false;
		$race   = static function ( $sql ) use ( $dead, &$nested ) {
			if ( ! $nested && false !== strpos( $sql, "GET_LOCK( 'wcpos_register_" ) ) {
				$nested = true;
				$dead();
			}
			return $sql;
		};

		// Act.
		$repeat = function () use ( $path, $fields, $store ) {
			if ( 'rest' === $path || 'rest id only' === $path ) {
				$response = $this->rest_close( 'rest' === $path ? $fields : array( 'id' => $fields['id'] ) );
				$this->assertSame( 200, $response->get_status() );
				return $response->get_data();
			}
			$created = true;
			$row     = $store->create( $fields, $created );
			$this->assertFalse( $created );
			return $row;
		};
		if ( 'under the lock' === $path ) {
			add_filter( 'query', $race );
			try {
				$answer = $repeat();
			} finally {
				remove_filter( 'query', $race );
			}
			$this->assertTrue( $nested );
		} else {
			$answer = $repeat();
		}

		// Assert.
		$this->assertSame( $stored, $answer );
		$this->assertSame( $stored, $store->get( $fields['id'] ) );
		$late = $this->late_sales( $id );
		$this->assertCount( 1, $late );
		$this->assertSame( array( $this->tea_facts() ), $this->facts_on( $id, $fields['id'] ) );
		$this->assertSame( $stored, $repeat() );
		$this->assertSame( $late, $this->late_sales( $id ) );
		$this->assertSame( $stored, $store->get( $fields['id'] ) );
	}

	/** Ways a repeated close can find the committed row. */
	public static function provide_repeated_closes(): array {
		return array(
			'rest'           => array( 'rest' ),
			'rest id only'   => array( 'rest id only' ),
			'store'          => array( 'store' ),
			'under the lock' => array( 'under the lock' ),
		);
	}

	/** The REST response stays the same when the close also writes a correction. */
	public function test_rest_close_answers_the_same_with_and_without_an_unlisted_sale(): void {
		// Arrange.
		$first    = $this->closure_session( null, 'open' );
		$second   = $this->closure_session( null, 'open' );
		$listed   = $this->recorded_sales( $first )[0];
		$unlisted = $this->recorded_sales( $second )[0];
		$a        = $this->closure_fields( $this->start_count( $first ) );
		$b        = $this->closure_fields( $this->start_count( $second ) );
		$a['breakdowns']['counted_sales'] = array( $this->counted( $listed, 1 ) );
		$b['breakdowns']['counted_sales'] = array();

		// Act.
		$listed_answer   = $this->rest_close( $a );
		$unlisted_answer = $this->rest_close( $b );

		// Assert.
		$this->assertSame( 201, $listed_answer->get_status() );
		$this->assertSame( 201, $unlisted_answer->get_status() );
		$this->assertSame( array_keys( $listed_answer->get_data() ), array_keys( $unlisted_answer->get_data() ) );
		$store = new Closure_Store();
		$this->assertSame( $store->get( $a['id'] ), $listed_answer->get_data() );
		$this->assertSame( $store->get( $b['id'] ), $unlisted_answer->get_data() );
		$this->assertSame( array(), $this->late_sales( $listed->get_id() ) );
		$this->assertCount( 1, $this->late_sales( $unlisted->get_id() ) );
		$bodies = array();
		foreach ( array( $listed_answer, $unlisted_answer ) as $response ) {
			$body = $response->get_data();
			unset( $body['id'], $body['session_id'], $body['register_id'], $body['received_at_gmt'] );
			unset( $body['first_receipt_id'], $body['last_receipt_id'] );
			unset( $body['breakdowns']['labels']['register_name'], $body['breakdowns']['counted_sales'] );
			$bodies[] = $body;
		}
		$this->assertSame( $bodies[0], $bodies[1] );
	}

	/**
	 * Two completions leave only the figures missing from the till's count.
	 *
	 * @dataProvider provide_counts_of_two_completions
	 * @param int        $listed   Completions counted by the till.
	 * @param array|null $expected Teas and transactions owed, or null for no correction.
	 */
	public function test_sale_completed_twice_in_a_session_is_corrected_for_what_the_list_left_out( int $listed, ?array $expected ): void {
		// Arrange.
		$session = $this->closure_session( null, 'open' );
		$order   = $this->add_tea( $this->recorded_sales( $session )[0] );
		$id      = $order->get_id();
		$this->cash_in( $order, $session, '1.09' );
		$this->assertCount( 2, $this->sales( $id ) );
		$list  = 0 === $listed ? array() : array( $this->counted( $order, $listed ) );
		$facts = null === $expected ? array() : array( $this->tea_facts_times( ...$expected ) );

		// Act.
		$closure = $this->close_counting( $this->start_count( $session ), $list );

		// Assert.
		$late = $this->late_sales( $id );
		$this->assertCount( count( $facts ), $late );
		$this->assertSame( $facts, $this->facts_on( $id, $closure['id'] ) );
		Fiscal_Record_Writers::instance()->retry( wc_get_order( $id ) );
		$this->assertSame( $late, $this->late_sales( $id ) );
	}

	/** A later completion elsewhere leaves the first session with no sale to add. */
	public function test_unlisted_sale_completed_again_in_a_later_session_owes_the_first_nothing(): void {
		// Arrange.
		$session = $this->closure_session( null, 'open' );
		$order   = $this->recorded_sales( $session )[0];
		$id      = $order->get_id();
		$later   = $this->closure_session( null, 'open' );
		$this->complete_in( $order, $later );
		$this->assertSame( array( $session['id'], $later['id'] ), array_column( $this->sales( $id ), 'session_id' ) );

		// Act.
		$this->close_counting( $this->start_count( $session ), array() );

		// Assert.
		$this->assertSame( array(), $this->late_sales( $id ) );
		$this->assertSame( array(), $this->parked( $id ) );
	}

	/** Completing the sale again just before the order lock still counts it once. */
	public function test_unlisted_sale_completed_again_before_the_lock_is_counted_once(): void {
		// Arrange.
		$session = $this->closure_session( null, 'open' );
		$order   = $this->recorded_sales( $session )[0];
		$id      = $order->get_id();
		$fields  = $this->closure_fields( $this->start_count( $session ) );
		$fields['breakdowns']['counted_sales'] = array();
		$store     = new Closure_Store();
		$committed = false;
		$ran       = false;
		$lock      = "GET_LOCK('wcpos_order_{$id}_" . get_current_blog_id() . "', 5)";
		$complete  = function ( $sql ) use ( $session, $order, $lock, &$committed, &$ran ) {
			if ( 'COMMIT' === $sql ) {
				$committed = true;
			} elseif ( $committed && ! $ran && false !== strpos( $sql, $lock ) ) {
				$ran = true;
				$this->complete_in( $order, $session );
			}
			return $sql;
		};

		// Act.
		add_filter( 'query', $complete );
		try {
			$closure = $store->create( $fields );
		} finally {
			remove_filter( 'query', $complete );
		}

		// Assert.
		$this->assertTrue( $ran );
		$this->assertCount( 2, $this->sales( $id ) );
		$total = $this->facts_together( $this->facts_on( $id, $closure['id'] ) );
		$this->assertSame( 1, $total['transaction_count'] );
		$this->assertSame( '1.0000', $total['items_sold'] );
		$late = $this->late_sales( $id );
		$this->assertSame( $closure, $store->create( $fields ) );
		$this->assertSame( $late, $this->late_sales( $id ) );
	}

	/** The sweep and a repeated close finish the two oldest sales beyond the cap. */
	public function test_unlisted_sales_beyond_the_cap_are_parked_and_add_up_once_finished(): void {
		// Arrange.
		$session = $this->closure_session( null, 'open' );
		$orders  = $this->recorded_sales( $session, 27 );
		$before  = $this->session_facts( $session );
		$fields  = $this->closure_fields( $this->start_count( $session ) );
		$fields['breakdowns']['counted_sales'] = array();
		$store = new Closure_Store();

		// Act.
		$closure = $store->create( $fields );

		// Assert.
		foreach ( $orders as $index => $order ) {
			$id = $order->get_id();
			if ( $index < 2 ) {
				$this->assertSame( array(), $this->late_sales( $id ) );
				$this->assertArrayHasKey( strtolower( 'late_sale:' . $this->sales( $id )[0]['source_id'] ), $this->parked( $id ) );
			} else {
				$this->assertCount( 1, $this->late_sales( $id ) );
				$this->assertSame( array(), $this->parked( $id ) );
			}
		}

		Fiscal_Record_Writers::instance()->retry( wc_get_order( $orders[0]->get_id() ) );
		$this->assertCount( 1, $this->late_sales( $orders[0]->get_id() ) );
		$this->assertSame( array(), $this->late_sales( $orders[1]->get_id() ) );
		$this->assertSame( $closure, $store->create( $fields ) );
		$corrections = array();
		foreach ( $orders as $order ) {
			$id = $order->get_id();
			$this->assertCount( 1, $this->late_sales( $id ) );
			$this->assertSame( array(), $this->parked( $id ) );
			$corrections[] = $this->facts_on( $id, $closure['id'] )[0];
		}
		$this->assertSame( $this->facts_together( array( $before ) ), $this->facts_together( $corrections ) );
	}

	/** The close reaches a sale on the second page of records. */
	public function test_unlisted_sale_on_the_second_page_of_sale_records_is_corrected(): void {
		// Arrange.
		global $wpdb;
		$session = $this->closure_session( null, 'open' );
		$id      = $this->recorded_sales( $session )[0]->get_id();
		$sale    = $this->sales( $id )[0];
		$table   = ( new Fiscal_Record_Store() )->table_name();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Owned fiscal table with a prepared ID.
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $sale['id'] ), ARRAY_A );
		// These copies name no completion and only fill the first page.
		unset( $row['id'] );
		$row['source_id'] = null;
		for ( $i = 0; $i < 200; ++$i ) {
			$row['number'] = 900001 + $i;
			$this->assertSame( 1, $wpdb->insert( $table, $row ) );
		}

		// Act.
		$this->close_counting( $this->start_count( $session ), array() );

		// Assert.
		$late = $this->late_sales( $id );
		$this->assertCount( 1, $late );
		$this->assertSame( $sale['id'], $late[0]['corrects_record_id'] );
	}

	/**
	 * A sale without a usable completion leaves the older sale eligible for correction.
	 *
	 * @dataProvider provide_unusable_sale_records
	 * @param string $case What the newer record is missing.
	 */
	public function test_sale_record_that_names_nothing_usable_is_left_alone( string $case ): void {
		// Arrange.
		global $wpdb;
		$session = $this->closure_session( null, 'open' );
		$orders  = $this->recorded_sales( $session, 2 );
		$id      = $orders[1]->get_id();
		$sale    = $this->sales( $id )[0];
		if ( 'deleted order' === $case ) {
			wc_get_order( $id )->delete( true );
		} else {
			$table  = ( new Fiscal_Record_Store() )->table_name();
			$source = 'legacy row' === $case ? null : wp_generate_uuid4();
			$this->assertSame( 1, $wpdb->update( $table, array( 'source_id' => $source ), array( 'id' => $sale['id'] ) ) );
		}
		$counting = $this->start_count( $session );
		$messages = array();
		$observe  = static function ( $write, $message ) use ( &$messages ) {
			$messages[] = $message;
			return $write;
		};

		// Act.
		add_filter( 'wcpos_logging', $observe, 10, 2 );
		try {
			$closure = $this->close_counting( $counting, array() );
		} finally {
			remove_filter( 'wcpos_logging', $observe, 10 );
		}

		// Assert.
		$this->assertSame( array(), array_values( preg_grep( '/Fiscal correction for sale/', $messages ) ) );
		$this->assertSame( $closure, ( new Closure_Store() )->get( $closure['id'] ) );
		$this->assertSame( array(), $this->late_sales( $id ) );
		$this->assertCount( 1, $this->late_sales( $orders[0]->get_id() ) );
	}

	/** Sale records that cannot lead to a completion. */
	public static function provide_unusable_sale_records(): array {
		return array(
			'legacy row'         => array( 'legacy row' ),
			'missing completion' => array( 'missing completion' ),
			'deleted order'      => array( 'deleted order' ),
		);
	}

	/** A missing or malformed list avoids even a lookup of the recorded sales. */
	public function test_closure_without_a_usable_list_runs_no_query(): void {
		// Arrange.
		global $wpdb;
		$session = $this->closure_session( null, 'open' );
		$id      = $this->recorded_sales( $session )[0]->get_id();
		$fields  = $this->closure_fields( $this->start_count( $session ) );
		$closure = ( new Closure_Store() )->create( $fields );
		$writers = Fiscal_Record_Writers::instance();
		$map     = array(
			'order_uuid' => 'x',
			'count'      => 1,
		);
		foreach ( array(
			array(),
			array( 'counted_sales' => null ),
			array( 'counted_sales' => 'x' ),
			array( 'counted_sales' => $map ),
		) as $breakdowns ) {
			$closure['breakdowns'] = $breakdowns;
			$before                = $wpdb->num_queries;

			// Act.
			$writers->correct_unlisted_sales( $closure );

			// Assert.
			$this->assertSame( $before, $wpdb->num_queries );
			$this->assertSame( array(), $this->late_sales( $id ) );
			$this->assertSame( array(), $this->parked( $id ) );
		}
	}

	/** The listed basket and both corrections add up to all the session's sale figures. */
	public function test_unlisted_sales_with_every_kind_of_line_add_up_to_the_session(): void {
		// Arrange.
		$session = $this->closure_session( null, 'open' );
		$first   = $this->basket_sale( $session, 2 );
		$this->cash_in( $first, $session, $first->get_total() );
		$this->assertCount( 1, $this->sales( $first->get_id() ) );
		$listed = $this->session_facts( $session );
		$second = $this->basket_sale( $session, 3 );
		$this->cash_in( $second, $session, $second->get_total() );
		$this->assertCount( 1, $this->sales( $second->get_id() ) );
		$tea   = $this->recorded_sales( $session )[0];
		$total = $this->session_facts( $session );

		// Act.
		$closure = $this->close_counting( $this->start_count( $session ), array( $this->counted( $first, 1 ) ) );

		// Assert.
		$this->assertSame( array(), $this->late_sales( $first->get_id() ) );
		$basket = $this->facts_on( $second->get_id(), $closure['id'] );
		$single = $this->facts_on( $tea->get_id(), $closure['id'] );
		$this->assertCount( 1, $basket );
		$this->assertCount( 1, $single );
		$this->assertSame( '10.0000', $basket[0]['tax_rates'][1]['net'] );
		$this->assertSame( '2.0000', $basket[0]['tax_rates'][1]['tax'] );
		$this->assertSame( '0.6250', $basket[0]['discounts']['amount'] );
		$this->assertSame( $this->facts_together( array( $total ) ), $this->facts_together( array( $single[0], $basket[0], $listed ) ) );
	}

	/** Reopening keeps the sale in the first session until another session completes it. */
	public function test_unlisted_reopened_sale_is_corrected_and_taken_back_when_completed_elsewhere(): void {
		// Arrange.
		$session = $this->closure_session( null, 'open' );
		$order   = $this->reopen( $this->recorded_sales( $session )[0] );
		$id      = $order->get_id();

		// Act.
		$closure = $this->close_counting( $this->start_count( $session ), array() );

		// Assert.
		$this->assertCount( 1, $this->late_sales( $id ) );
		$this->assertSame( array( $this->tea_facts() ), $this->facts_on( $id, $closure['id'] ) );
		$this->complete_in( $order, $this->closure_session( null, 'open' ) );
		$this->assertSame( array( $this->tea_facts(), $this->tea_facts_times( -1, 0 ) ), $this->facts_on( $id, $closure['id'] ) );
	}

	/** A close with many sales must not keep every order in memory. */
	public function test_unlisted_sales_check_leaves_no_order_in_the_caches(): void {
		// Arrange.
		$session = $this->closure_session( null, 'open' );
		$orders  = $this->recorded_sales( $session, 3 );
		$closure = $this->close_counting( $this->start_count( $session ), array( $this->counted( $orders[0], 1 ) ) );
		foreach ( $orders as $order ) {
			Order_Meta_Store::forget( $order->get_id() );
		}

		// Act.
		Fiscal_Record_Writers::instance()->correct_unlisted_sales( $closure );

		// Assert.
		foreach ( $orders as $order ) {
			$id = $order->get_id();
			$this->assertFalse( wp_cache_get( \WC_Order::generate_meta_cache_key( $id, 'orders' ), 'orders' ), "Order {$id} still has cached order meta." );
			$this->assertFalse( wp_cache_get( $id, 'posts' ), "Order {$id} is still in the posts cache." );
			$this->assertFalse( wp_cache_get( $id, 'post_meta' ), "Order {$id} still has cached post meta." );
		}
		$this->assertCount( 0, $this->late_sales( $orders[0]->get_id() ) );
		$this->assertCount( 1, $this->late_sales( $orders[1]->get_id() ) );
		$this->assertCount( 1, $this->late_sales( $orders[2]->get_id() ) );
	}

	/**
	 * Complete the reopened order at another till or the same one with nothing left to pay.
	 *
	 * @param \WC_Order $order   Order to reopen.
	 * @param array     $session Session in which to complete the sale.
	 */
	private function complete_in( \WC_Order $order, array $session ): void {
		Register_Sale::complete(
			$this->reopen( $order ),
			array(
				'register_id' => $session['register_id'],
				'session_id'  => $session['id'],
			)
		);
	}

	/**
	 * Reopen the order and add a second tea at the same price and tax rate.
	 *
	 * @param \WC_Order $order Order with one tea.
	 */
	private function add_tea( \WC_Order $order ): \WC_Order {
		$order = $this->reopen( $order );
		$item  = new \WC_Order_Item_Product();
		$item->set_name( 'Tea' );
		$item->set_quantity( 1 );
		$item->set_subtotal( '0.99' );
		$item->set_total( '0.99' );
		$item->set_taxes(
			array(
				'total'    => array( 7 => '0.10' ),
				'subtotal' => array( 7 => '0.10' ),
			)
		);
		$order->add_item( $item );
		foreach ( $order->get_items( 'tax' ) as $tax ) {
			$tax->set_tax_total( '0.20' );
		}
		$order->set_cart_tax( '0.20' );
		$order->set_total( '2.18' );
		$order->save();
		return wc_get_order( $order->get_id() );
	}

	/**
	 * Refuse late sales while leaving the sale sequence available.
	 *
	 * @param callable $work Work to run while late sales are refused.
	 */
	private function with_late_sales_refused( callable $work ): void {
		$stuck = static fn( $value, $old ) => $old;
		add_filter( 'pre_update_option_wcpos_fiscal_sequence_late_sale', $stuck, 10, 2 );
		try {
			$work();
		} finally {
			remove_filter( 'pre_update_option_wcpos_fiscal_sequence_late_sale', $stuck, 10 );
		}
	}

	/**
	 * Tea quantities and amounts can change independently of the sale count.
	 *
	 * @param int $times        Signed number of teas.
	 * @param int $transactions Signed transaction count.
	 */
	private function tea_facts_times( int $times, int $transactions ): array {
		$amounts = array(
			-2 => array( '-2', '-1.9800', '-0.2000', '-2.1800' ),
			-1 => array( '-1', '-0.9900', '-0.1000', '-1.0900' ),
			0  => array( '0', '0.0000', '0.0000', '0.0000' ),
			1  => array( '1', '0.9900', '0.1000', '1.0900' ),
			2  => array( '2', '1.9800', '0.2000', '2.1800' ),
		);
		list( $items, $net, $tax, $gross ) = $amounts[ $times ];
		$facts = $this->tea_facts();
		$facts['transaction_count']     = $transactions;
		$facts['items_sold']            = $items;
		$facts['tax_rates'][7]['net']   = $net;
		$facts['tax_rates'][7]['tax']   = $tax;
		$facts['tax_rates'][7]['gross'] = $gross;
		return $facts;
	}

	/**
	 * The sale figures the till sees for the session.
	 *
	 * @param array $session Session to read.
	 */
	private function session_facts( array $session ): array {
		$figures = Session_Figures::for_session( $session );
		return array(
			'transaction_count' => $figures->sales_count(),
			'items_sold'        => $figures->items_sold(),
			'discounts'         => $figures->discounts(),
			'tax_rates'         => $figures->tax_rates(),
		);
	}

	/**
	 * Combine the sale figures from sessions and their corrections by tax rate.
	 *
	 * @param array $sets Sets of sale figures to combine.
	 */
	private function facts_together( array $sets ): array {
		$discounts = array_column( $sets, 'discounts' );
		$by_rate   = array();
		foreach ( $sets as $facts ) {
			foreach ( $facts['tax_rates'] as $id => $rate ) {
				$by_rate[ $id ][] = $rate;
			}
		}
		$rates = array();
		foreach ( $by_rate as $id => $rows ) {
			$rates[ $id ] = array(
				'net'   => Closure_Store::sum( array_column( $rows, 'net' ) ),
				'tax'   => Closure_Store::sum( array_column( $rows, 'tax' ) ),
				'gross' => Closure_Store::sum( array_column( $rows, 'gross' ) ),
			);
		}
		return array(
			'transaction_count' => array_sum( array_column( $sets, 'transaction_count' ) ),
			'items_sold'        => Closure_Store::sum( array_column( $sets, 'items_sold' ) ),
			'discounts'         => array(
				'count'  => array_sum( array_column( $discounts, 'count' ) ),
				'amount' => Closure_Store::sum( array_column( $discounts, 'amount' ) ),
			),
			'tax_rates'         => $rates,
		);
	}

	/**
	 * The order's sale figures added to this closure, oldest first.
	 *
	 * @param int    $order_id   Order ID.
	 * @param string $closure_id Closure ID.
	 */
	private function facts_on( int $order_id, string $closure_id ): array {
		$sets = array();
		foreach ( array_reverse( $this->late_sales( $order_id ) ) as $late ) {
			if ( $closure_id === $late['closure_id'] && array_key_exists( 'sale_facts', $late['payload'] ) ) {
				$sets[] = $late['payload']['sale_facts'];
			}
		}
		return $sets;
	}

	/** The shop sells two teas once and keeps each payment in its original drawer. */
	public function test_reopened_sale_with_an_added_item_leaves_the_closed_session(): void {
		// Arrange.
		global $wpdb;
		$a     = $this->closure_session();
		$order = $this->sale_for_facts( $a );
		$id    = $order->get_id();
		$this->cash_in( $order, $a, '1.09' );
		$held      = $this->session_facts( $a );
		$closure_a = $this->close_counting( $a, array( $this->counted( $order, 1 ) ) );
		$table     = ( new Register_Session_Store() )->table_name();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Owned table with a prepared id.
		$sql = $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %s", $a['id'] );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Owned table with a prepared id.
		$before = $wpdb->get_row( $sql, ARRAY_A );

		// Act.
		$order = $this->add_tea( $order );
		$c     = $this->closure_session( $a['register_id'] );
		$this->cash_in( $order, $c, '1.09' );

		// Assert.
		$this->assertSame( $this->tea_facts(), $held );
		$late = $this->late_sales( $id );
		$this->assertSame( 1, count( $late ) );
		$this->assertSame( $closure_a['id'], $late[0]['closure_id'] );
		$this->assertSame( $this->sales( $id )[1]['id'], $late[0]['corrects_record_id'] );
		$this->assertSame( $a['id'], $late[0]['session_id'] );
		$payload = $late[0]['payload'];
		$this->assertSame( array(), $payload['tender_rows'] );
		$this->assertSame( array( 'cash' => '0.0000' ), $payload['expected_delta'] );
		$this->assertSame( array( 'cash' => '0.0000' ), $payload['variance_delta'] );
		$this->assertSame( $this->tea_facts_times( -1, 0 ), $payload['sale_facts'] );
		$current = $this->session_facts( $c );
		$this->assertSame( $this->tea_facts_times( 2, 1 ), $current );
		$total = $this->facts_together( array( $held, $payload['sale_facts'], $current ) );
		$this->assertSame( 2, $total['transaction_count'] );
		$this->assertSame( '2.0000', $total['items_sold'] );
		$this->assertSame( '1.9800', $total['tax_rates'][7]['net'] );
		$this->assertSame( '0.2000', $total['tax_rates'][7]['tax'] );
		$this->assertSame( '2.1800', $total['tax_rates'][7]['gross'] );
		$payments = Ledger::instance()->read( wc_get_order( $id ) );
		$this->assertSame( '2.1800', Closure_Store::sum( array_column( $payments, 'amount' ) ) );
		$store   = new Closure_Store();
		$figures = $store->corrections_for( $closure_a['id'] )[0]['figures'];
		$this->assertSame( '0.0000', $figures['sales_delta'] );
		$this->assertSame( '0.0000', $figures['refunds_delta'] );

		$history = Completion_History::of( wc_get_order( $id ) )->entries();
		Fiscal_Record_Writers::instance()->record_sale( wc_get_order( $id ), $history[1] );
		Fiscal_Record_Writers::instance()->record_sale( wc_get_order( $id ), $history[0] );
		Fiscal_Record_Writers::instance()->retry( wc_get_order( $id ) );
		Fiscal_Record_Writers::instance()->retry( wc_get_order( $id ) );
		$this->assertSame( $late, $this->late_sales( $id ) );
		$this->assertSame( array(), $this->parked( $id ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Owned table with a prepared id.
		$after = $wpdb->get_row( $sql, ARRAY_A );
		$this->assertSame( $before, $after );
		$this->assertSame( $closure_a, $store->get( $closure_a['id'] ) );
		$corrections = $store->corrections_for( $closure_a['id'] );
		$this->assertSame( 1, count( $corrections ) );
		$this->assertSame( $this->tea_facts_times( -1, 0 ), $corrections[0]['figures']['sale_facts'] );
	}

	/**
	 * When the sale moves to another session, the first till takes back the teas it counted at close.
	 *
	 * @dataProvider provide_teas_taken_back_after_close
	 * @param int|null $counted    Teas reported at close, or null for an older till.
	 * @param int      $taken_back Signed number of teas to remove.
	 */
	public function test_reopened_sale_edited_before_the_close_takes_back_what_the_closure_counted( ?int $counted, int $taken_back ): void {
		// Arrange.
		$a     = $this->closure_session();
		$order = $this->sale_for_facts( $a );
		$id    = $order->get_id();
		$this->cash_in( $order, $a, '1.09' );
		$order     = $this->add_tea( $order );
		$held      = null === $counted ? null : $this->tea_facts_times( $counted, 1 );
		$closure_a = $this->close_counting( $a, array( $this->counted( $order, 1, $held ) ) );
		$c         = $this->closure_session( $a['register_id'] );

		// Act.
		$this->cash_in( $order, $c, '1.09' );

		// Assert.
		$late = $this->late_sales( $id );
		$this->assertSame( 1, count( $late ) );
		$this->assertSame( $closure_a['id'], $late[0]['closure_id'] );
		$correction = $late[0]['payload']['sale_facts'];
		$this->assertSame( $this->tea_facts_times( $taken_back, 0 ), $correction );
		if ( null !== $held ) {
			$total = $this->facts_together( array( $held, $correction, $this->session_facts( $c ) ) );
			$this->assertSame( 2, $total['transaction_count'] );
			$this->assertSame( '2.0000', $total['items_sold'] );
			$this->assertSame( '0.2000', $total['tax_rates'][7]['tax'] );
		}

		$history = Completion_History::of( wc_get_order( $id ) )->entries();
		Fiscal_Record_Writers::instance()->record_sale( wc_get_order( $id ), $history[1] );
		Fiscal_Record_Writers::instance()->retry( wc_get_order( $id ) );
		$this->assertSame( $late, $this->late_sales( $id ) );
	}

	/** An older till leaves the shop with only the original sale record to reverse. */
	public static function provide_teas_taken_back_after_close(): array {
		return array(
			'till sends what it counted' => array( 2, -2 ),
			'older till sends nothing'   => array( null, -1 ),
		);
	}

	/**
	 * The closed till adds the extra cash and only the teas missing from its report.
	 *
	 * @dataProvider provide_teas_added_after_close
	 * @param int|null $counted Teas reported at close, or null for an older till.
	 * @param int      $added   Teas to add to the report.
	 */
	public function test_reopened_sale_edited_before_the_close_and_completed_there_adds_only_the_difference( ?int $counted, int $added ): void {
		// Arrange.
		$a     = $this->closure_session();
		$order = $this->sale_for_facts( $a );
		$id    = $order->get_id();
		$this->cash_in( $order, $a, '1.09' );
		$order     = $this->add_tea( $order );
		$held      = null === $counted ? null : $this->tea_facts_times( $counted, 1 );
		$closure_a = $this->close_counting( $a, array( $this->counted( $order, 1, $held ) ) );

		// Act.
		$this->cash_in( $order, $a, '1.09' );

		// Assert.
		$late = $this->late_sales( $id );
		$this->assertSame( '1.0900', $late[0]['payload']['expected_delta']['cash'] );
		$this->assertSame( array( $this->tea_facts_times( $added, 1 ) ), $this->facts_on( $id, $closure_a['id'] ) );
	}

	/** Only an older till needs the extra tea added to its original sale. */
	public static function provide_teas_added_after_close(): array {
		return array(
			'till sends what it counted' => array( 2, 0 ),
			'older till sends nothing'   => array( null, 1 ),
		);
	}

	/** Moving the sale takes back both the tea counted at close and the tea added by the correction. */
	public function test_reopened_sale_held_by_a_later_correction_takes_back_that_completion(): void {
		// Arrange.
		$a     = $this->closure_session();
		$order = $this->sale_for_facts( $a );
		$id    = $order->get_id();
		$this->cash_in( $order, $a, '1.09' );
		$held      = $this->tea_facts_times( 1, 1 );
		$closure_a = $this->close_counting( $a, array( $this->counted( $order, 1, $held ) ) );
		$c         = $this->closure_session( $a['register_id'] );

		// Act.
		$order = $this->add_tea( $order );
		$this->cash_in( $order, $a, '1.09' );
		$this->complete_in( $order, $c );

		// Assert.
		$this->assertSame( array( $this->tea_facts_times( 1, 1 ), $this->tea_facts_times( -2, 0 ) ), $this->facts_on( $id, $closure_a['id'] ) );
	}

	/** The till takes back only the figures listed under the reopened sale's UUID. */
	public function test_reopened_sale_ignores_the_figures_counted_for_another_sale(): void {
		// Arrange.
		$a     = $this->closure_session();
		$first = $this->sale_for_facts( $a );
		$this->cash_in( $first, $a, '1.09' );
		$other = $this->sale_for_facts( $a );
		$this->cash_in( $other, $a, '1.09' );
		$first     = $this->add_tea( $first );
		$closure_a = $this->close_counting(
			$a,
			array(
				$this->counted( $other, 1, $this->tea_facts_times( 1, 1 ) ),
				$this->counted( $first, 1, $this->tea_facts_times( 2, 1 ) ),
				array(
					'order_uuid'    => wp_generate_uuid4(),
					'count'         => 1,
					'counted_facts' => $this->tea_facts_times( 1, 1 ),
				),
			)
		);
		$c = $this->closure_session( $a['register_id'] );

		// Act.
		$this->cash_in( $first, $c, '1.09' );

		// Assert.
		$this->assertSame( array( $this->tea_facts_times( -2, 0 ) ), $this->facts_on( $first->get_id(), $closure_a['id'] ) );
		$this->assertSame( array(), $this->late_sales( $other->get_id() ) );
	}

	/**
	 * The shop can still reverse the original sale when the till sends unusable figures.
	 *
	 * @dataProvider provide_unusable_counted_facts
	 * @param mixed $counted_facts Figures submitted by the till.
	 */
	public function test_reopened_sale_with_unusable_counted_facts_takes_back_the_sale_record( $counted_facts ): void {
		// Arrange.
		$a     = $this->closure_session();
		$order = $this->sale_for_facts( $a );
		$id    = $order->get_id();
		$this->cash_in( $order, $a, '1.09' );
		$order     = $this->add_tea( $order );
		$closure_a = $this->close_counting( $a, array( $this->counted( $order, 1, $counted_facts ) ) );
		$c         = $this->closure_session( $a['register_id'] );

		// Act.
		$this->cash_in( $order, $c, '1.09' );

		// Assert.
		$this->assertSame( array( $this->tea_facts_times( -1, 0 ) ), $this->facts_on( $id, $closure_a['id'] ) );
	}

	/** Values that tell the shop nothing about the items counted at close. */
	public static function provide_unusable_counted_facts(): array {
		$sets = array(
			'text'        => array( 'x' ),
			'number'      => array( 3 ),
			'empty array' => array( array() ),
			'list'        => array( array( 'x' ) ),
		);
		$usable = array(
			'transaction_count' => 1,
			'items_sold'        => '2',
			'discounts'         => array(
				'count'  => 0,
				'amount' => '0.0000',
			),
			'tax_rates'         => array(
				7 => array(
					'rate'  => 7,
					'name'  => 'VAT 10%',
					'net'   => '1.9800',
					'tax'   => '0.2000',
					'gross' => '2.1800',
				),
			),
		);
		foreach ( array( 'items_sold', 'discounts', 'tax_rates' ) as $field ) {
			$facts = $usable;
			unset( $facts[ $field ] );
			$sets[ "$field missing" ] = array( $facts );
			$facts[ $field ]          = 'x';
			$sets[ "$field is text" ] = array( $facts );
		}
		return $sets;
	}

	/** The till reverses the full discount and tax even when it sends amounts without trailing zeros. */
	public function test_reopened_sale_counted_facts_with_plain_numbers_are_taken_back_exactly(): void {
		// Arrange.
		$a     = $this->closure_session();
		$order = $this->sale_for_facts( $a );
		$id    = $order->get_id();
		$this->cash_in( $order, $a, '1.09' );
		$order              = $this->add_tea( $order );
		$held               = $this->tea_facts();
		$held['items_sold'] = 2;
		$held['discounts']  = array(
			'count'  => 1,
			'amount' => '0.5',
		);
		$held['tax_rates'][7]['net']   = '1.98';
		$held['tax_rates'][7]['tax']   = 0.2;
		$held['tax_rates'][7]['gross'] = '2.18';
		$closure_a = $this->close_counting( $a, array( $this->counted( $order, 1, $held ) ) );
		$c         = $this->closure_session( $a['register_id'] );

		// Act.
		$this->cash_in( $order, $c, '1.09' );

		// Assert.
		$expected              = $this->tea_facts_times( -2, 0 );
		$expected['discounts'] = array(
			'count'  => -1,
			'amount' => '-0.5000',
		);
		$this->assertSame( array( $expected ), $this->facts_on( $id, $closure_a['id'] ) );
	}

	/** The till reverses the readable tax amounts even when the rate name is unreadable. */
	public function test_reopened_sale_skips_unreadable_tax_rates_in_the_counted_facts(): void {
		// Arrange.
		$a     = $this->closure_session();
		$order = $this->sale_for_facts( $a );
		$id    = $order->get_id();
		$this->cash_in( $order, $a, '1.09' );
		$order                        = $this->add_tea( $order );
		$held                         = $this->tea_facts_times( 2, 1 );
		$held['tax_rates'][8]         = 'x';
		$held['tax_rates'][7]['name'] = array( 'x' );
		$closure_a = $this->close_counting( $a, array( $this->counted( $order, 1, $held ) ) );
		$c         = $this->closure_session( $a['register_id'] );

		// Act.
		$this->cash_in( $order, $c, '1.09' );

		// Assert.
		$expected                         = $this->tea_facts_times( -2, 0 );
		$expected['tax_rates'][7]['name'] = '';
		$this->assertSame( array( $expected ), $this->facts_on( $id, $closure_a['id'] ) );
	}

	/** The first till keeps both teas until the sale moves to the last session. */
	public function test_reopened_sale_completed_a_third_time_after_the_close_ends_at_the_last_completion(): void {
		// Arrange.
		$a     = $this->closure_session();
		$order = $this->sale_for_facts( $a );
		$id    = $order->get_id();
		$this->cash_in( $order, $a, '1.09' );
		$order     = $this->add_tea( $order );
		$held      = $this->tea_facts_times( 2, 1 );
		$closure_a = $this->close_counting( $a, array( $this->counted( $order, 1, $held ) ) );
		$c         = $this->closure_session( $a['register_id'] );

		// Act.
		$this->cash_in( $order, $a, '1.09' );
		$this->complete_in( $order, $c );

		// Assert.
		$this->assertSame( array( $this->tea_facts_times( 0, 1 ), $this->tea_facts_times( -2, 0 ) ), $this->facts_on( $id, $closure_a['id'] ) );
	}

	/** The till can take back both teas from its closing report even if the first sale record was lost. */
	public function test_reopened_sale_without_a_first_sales_record_takes_back_what_the_closure_counted(): void {
		// Arrange.
		$a     = $this->closure_session();
		$order = $this->sale_for_facts( $a );
		$id    = $order->get_id();
		$this->with_sale_inserts_failing( fn() => $this->cash_in( $order, $a, '1.09' ) );
		$order = wc_get_order( $id );
		$order->delete_meta_data( '_wcpos_fiscal_pending' );
		$order->save();
		$order     = $this->add_tea( $order );
		$held      = $this->tea_facts_times( 2, 1 );
		$closure_a = $this->close_counting( $a, array( $this->counted( $order, 1, $held ) ) );
		$c         = $this->closure_session( $a['register_id'] );

		// Act.
		$this->cash_in( $order, $c, '1.09' );

		// Assert.
		$this->assertSame( array( $this->tea_facts_times( -2, 0 ) ), $this->facts_on( $id, $closure_a['id'] ) );
	}

	/** Completing the same sale at another till leaves one tea in the shop's totals. */
	public function test_reopened_sale_completed_unchanged_leaves_the_closed_session(): void {
		// Arrange.
		$a     = $this->closure_session();
		$order = $this->sale_for_facts( $a );
		$id    = $order->get_id();
		$this->cash_in( $order, $a, '1.09' );
		$held      = $this->session_facts( $a );
		$closure_a = $this->close_counting( $a, array( $this->counted( $order, 1 ) ) );
		$c         = $this->closure_session();

		// Act.
		$this->complete_in( $order, $c );

		// Assert.
		$late = $this->late_sales( $id );
		$this->assertSame( 1, count( $late ) );
		$this->assertSame( $closure_a['id'], $late[0]['closure_id'] );
		$this->assertSame( $this->tea_facts_times( -1, 0 ), $late[0]['payload']['sale_facts'] );
		$current = $this->session_facts( $c );
		$this->assertSame( $this->tea_facts(), $current );
		$total = $this->facts_together( array( $held, $late[0]['payload']['sale_facts'], $current ) );
		$this->assertSame( 2, $total['transaction_count'] );
		$this->assertSame( '1.0000', $total['items_sold'] );
		$this->assertSame( '0.9900', $total['tax_rates'][7]['net'] );
		$this->assertSame( '0.1000', $total['tax_rates'][7]['tax'] );
		$this->assertSame( '1.0900', $total['tax_rates'][7]['gross'] );
	}

	/** A delayed correction removes only the tea sold before the cashier edited the order. */
	public function test_reopened_sale_refused_correction_is_swept_with_the_first_sales_figures(): void {
		// Arrange.
		$a     = $this->closure_session();
		$order = $this->sale_for_facts( $a );
		$id    = $order->get_id();
		$this->cash_in( $order, $a, '1.09' );
		$this->close_counting( $a, array( $this->counted( $order, 1 ) ) );
		$c = $this->closure_session();
		$this->with_late_sales_refused( fn() => $this->complete_in( $order, $c ) );
		$this->assertSame( array(), $this->late_sales( $id ) );
		$key = 'late_sale:' . $this->sales( $id )[1]['source_id'];
		$this->assertSame( true, array_key_exists( $key, $this->parked( $id ) ) );
		$this->add_tea( $order );

		// Act.
		Fiscal_Record_Writers::instance()->retry( wc_get_order( $id ) );

		// Assert.
		$late = $this->late_sales( $id );
		$this->assertSame( 1, count( $late ) );
		$this->assertSame( $this->tea_facts_times( -1, 0 ), $late[0]['payload']['sale_facts'] );
		$this->assertSame( array(), $this->parked( $id ) );
	}

	/** The items reported after closing leave that till's totals just once. */
	public function test_reopened_sale_whose_facts_came_late_is_taken_back_once(): void {
		// Arrange.
		$a         = $this->closure_session();
		$order     = $this->sale_for_facts( $a );
		$id        = $order->get_id();
		$closure_a = $this->close_counting( $a, array( $this->counted( $order, 0 ) ) );
		$this->cash_in( $order, $a, '1.09' );
		$c = $this->closure_session();

		// Act.
		$this->complete_in( $order, $c );

		// Assert.
		$expected = array( $this->tea_facts(), $this->tea_facts_times( -1, 0 ) );
		$this->assertSame( $expected, $this->facts_on( $id, $closure_a['id'] ) );
		Fiscal_Record_Writers::instance()->retry( wc_get_order( $id ) );
		$history = Completion_History::of( wc_get_order( $id ) )->entries();
		Fiscal_Record_Writers::instance()->record_sale( wc_get_order( $id ), $history[1] );
		$this->assertSame( $expected, $this->facts_on( $id, $closure_a['id'] ) );
	}

	/**
	 * A till keeps its totals when its closing report does not show that it counted this sale.
	 *
	 * @dataProvider provide_lists_that_do_not_cover_a_sale
	 * @param mixed $list Submitted value, or false to omit the key.
	 */
	public function test_reopened_sale_is_not_taken_back_without_a_list_that_covers_it( $list ): void {
		// Arrange.
		$a     = $this->closure_session();
		$order = $this->sale_for_facts( $a );
		$id    = $order->get_id();
		$this->cash_in( $order, $a, '1.09' );
		if ( false === $list ) {
			( new Closure_Store() )->create( $this->closure_fields( $a ) );
		} else {
			$this->close_counting( $a, $list );
		}
		$c = $this->closure_session();

		// Act.
		$this->complete_in( $order, $c );

		// Assert.
		$this->assertSame( array(), $this->late_sales( $id ) );
		$this->assertSame( array(), $this->parked( $id ) );
	}

	/** Closing reports without a usable list of counted sales. */
	public static function provide_lists_that_do_not_cover_a_sale(): array {
		return array(
			'absent'          => array( false ),
			'null'            => array( null ),
			'text'            => array( 'x' ),
			'object'          => array(
				array(
					'order_uuid' => 'x',
					'count' => 1,
				),
			),
		);
	}

	/**
	 * The close adds the omitted sale and the next till takes it back.
	 *
	 * @dataProvider provide_lists_without_the_sale
	 * @param array $list Counted sales.
	 */
	public function test_reopened_sale_a_usable_list_left_out_is_corrected_then_taken_back( array $list ): void {
		// Arrange.
		$a     = $this->closure_session();
		$order = $this->sale_for_facts( $a );
		$id    = $order->get_id();
		$this->cash_in( $order, $a, '1.09' );
		$closure = $this->close_counting( $a, $list );
		$this->assertSame( array( $this->tea_facts() ), $this->facts_on( $id, $closure['id'] ) );

		// Act.
		$this->complete_in( $order, $this->closure_session() );

		// Assert.
		$this->assertSame( array( $this->tea_facts(), $this->tea_facts_times( -1, 0 ) ), $this->facts_on( $id, $closure['id'] ) );
		$late = $this->late_sales( $id );
		$this->assertSame( 2, count( $late ) );
		$this->assertSame( '0.0000', $late[0]['payload']['expected_delta']['cash'] );
		$this->assertSame( '0.0000', $late[1]['payload']['expected_delta']['cash'] );
		$this->assertSame( array(), $this->parked( $id ) );
	}

	/** Usable lists that leave out this sale. */
	public static function provide_lists_without_the_sale(): array {
		return array(
			'empty'           => array( array() ),
			'other order'     => array(
				array(
					array(
						'order_uuid' => '11111111-1111-4111-8111-111111111111',
						'count' => 1,
					),
				),
			),
			'malformed entry' => array( array( 'x', array( 'count' => 1 ) ) ),
		);
	}

	/** Only the last of three tills keeps the items in its totals. */
	public function test_reopened_sale_over_three_sessions_is_taken_back_once_from_each(): void {
		// Arrange.
		$a     = $this->closure_session();
		$order = $this->sale_for_facts( $a );
		$id    = $order->get_id();
		$this->cash_in( $order, $a, '1.09' );
		$closure_a = $this->close_counting( $a, array( $this->counted( $order, 1 ) ) );
		$b         = $this->closure_session();
		$this->complete_in( $order, $b );
		$closure_b = $this->close_counting( $b, array( $this->counted( $order, 1 ) ) );
		$c         = $this->closure_session();

		// Act.
		$this->complete_in( $order, $c );

		// Assert.
		$facts_a = $this->facts_on( $id, $closure_a['id'] );
		$facts_b = $this->facts_on( $id, $closure_b['id'] );
		$this->assertSame( array( $this->tea_facts_times( -1, 0 ) ), $facts_a );
		$this->assertSame( array( $this->tea_facts_times( -1, 0 ) ), $facts_b );
		$late = $this->late_sales( $id );
		$this->assertSame( 2, count( $late ) );
		$by_closure = array_column( $late, 'corrects_record_id', 'closure_id' );
		$sales      = $this->sales( $id );
		$this->assertSame( $sales[1]['id'], $by_closure[ $closure_a['id'] ] );
		$this->assertSame( $sales[2]['id'], $by_closure[ $closure_b['id'] ] );
		$total = $this->facts_together( array( $this->tea_facts(), $facts_a[0], $this->tea_facts(), $facts_b[0], $this->session_facts( $c ) ) );
		$this->assertSame( 3, $total['transaction_count'] );
		$this->assertSame( '1.0000', $total['items_sold'] );
		$this->assertSame( '0.1000', $total['tax_rates'][7]['tax'] );
	}

	/** The shop counts one tea even when the first till gets its correction last. */
	public function test_reopened_sale_middle_correction_swept_after_the_third_completion_still_holds_the_items_once(): void {
		// Arrange.
		$a     = $this->closure_session();
		$order = $this->sale_for_facts( $a );
		$id    = $order->get_id();
		$this->cash_in( $order, $a, '1.09' );
		$closure_a = $this->close_counting( $a, array( $this->counted( $order, 1 ) ) );
		$b         = $this->closure_session();
		$this->with_late_sales_refused( fn() => $this->complete_in( $order, $b ) );
		$closure_b = $this->close_counting( $b, array( $this->counted( $order, 1 ) ) );
		$c         = $this->closure_session();
		$this->complete_in( $order, $c );
		$this->assertSame( array( $this->tea_facts_times( -1, 0 ) ), $this->facts_on( $id, $closure_b['id'] ) );

		// Act.
		Fiscal_Record_Writers::instance()->retry( wc_get_order( $id ) );

		// Assert.
		$this->assertSame( array( $this->tea_facts_times( -1, 0 ) ), $this->facts_on( $id, $closure_a['id'] ) );
		$this->assertSame( 2, count( $this->late_sales( $id ) ) );
		$this->assertSame( array(), $this->parked( $id ) );
	}

	/** A till that completed the order twice before closing removes just one tea. */
	public function test_reopened_sale_completed_twice_before_the_close_is_taken_back_once(): void {
		// Arrange.
		$a     = $this->closure_session();
		$order = $this->sale_for_facts( $a );
		$id    = $order->get_id();
		$this->cash_in( $order, $a, '1.09' );
		$this->complete_in( $order, $a );
		$held = $this->session_facts( $a );
		$this->assertSame( 2, $held['transaction_count'] );
		$this->assertSame( '1', $held['items_sold'] );
		$this->assertSame( $this->tea_facts()['tax_rates'], $held['tax_rates'] );
		$closure_a = $this->close_counting( $a, array( $this->counted( $order, 2 ) ) );
		$this->assertSame( array(), $this->late_sales( $id ) );
		$c = $this->closure_session();

		// Act.
		$this->complete_in( $order, $c );

		// Assert.
		$late = $this->late_sales( $id );
		$this->assertSame( 1, count( $late ) );
		$this->assertSame( $closure_a['id'], $late[0]['closure_id'] );
		$this->assertSame( $this->tea_facts_times( -1, 0 ), $late[0]['payload']['sale_facts'] );
	}

	/** The closed till gets one correction for the extra cash and the tea it no longer counts. */
	public function test_reopened_sale_with_a_payment_late_for_the_closed_session_writes_one_record(): void {
		// Arrange.
		$a     = $this->closure_session();
		$order = $this->sale_for_facts( $a );
		$id    = $order->get_id();
		$this->cash_in( $order, $a, '1.09' );
		$closure_a = $this->close_counting( $a, array( $this->counted( $order, 1 ) ) );
		$order     = $this->add_tea( $order );
		$leg       = $this->cash_in( $order, $a, '0.50' );
		$c         = $this->closure_session();

		// Act.
		$this->cash_in( $order, $c, '0.59' );

		// Assert.
		$late = $this->late_sales( $id );
		$this->assertSame( 1, count( $late ) );
		$this->assertSame( $closure_a['id'], $late[0]['closure_id'] );
		$this->assertSame( $this->sales( $id )[1]['id'], $late[0]['corrects_record_id'] );
		$payload = $late[0]['payload'];
		$this->assertSame( 1, count( $payload['tender_rows'] ) );
		$this->assertSame( $leg['id'], $payload['tender_rows'][0]['id'] );
		$this->assertSame( '0.50', $payload['tender_rows'][0]['amount'] );
		$this->assertSame( '0.5000', $payload['expected_delta']['cash'] );
		$this->assertSame( $this->tea_facts_times( -1, 0 ), $payload['sale_facts'] );
	}

	/** The first till removes the full discount and both taxes, including tax on fees and shipping. */
	public function test_reopened_sale_with_coupon_fee_shipping_and_two_rates_cancels_exactly(): void {
		// Arrange.
		$a     = $this->closure_session();
		$order = $this->order();
		$order->update_meta_data( Pos_Uuid::META_KEY, wp_generate_uuid4() );
		$order->update_meta_data( '_wcpos_session', $a['id'] );
		$order->update_meta_data( '_wcpos_register', $a['register_id'] );
		$item = new \WC_Order_Item_Product();
		$item->set_name( 'Tea' );
		$item->set_quantity( 3 );
		$item->set_subtotal( '12.00' );
		$item->set_total( '10.00' );
		$item->set_taxes(
			array(
				'total'    => array(
					1 => '2.00',
					2 => '0.50',
				),
				'subtotal' => array(
					1 => '2.40',
					2 => '0.60',
				),
			)
		);
		$order->add_item( $item );
		$second = new \WC_Order_Item_Product();
		$second->set_name( 'Coffee' );
		$second->set_quantity( 2 );
		$second->set_subtotal( '4.00' );
		$second->set_total( '4.00' );
		$second->set_taxes(
			array(
				'total'    => array( 2 => '0.20' ),
				'subtotal' => array( 2 => '0.20' ),
			)
		);
		$order->add_item( $second );
		$shipping = new \WC_Order_Item_Shipping();
		$shipping->set_total( '5.00' );
		$shipping->set_taxes( array( 'total' => array( 1 => '1.00' ) ) );
		$order->add_item( $shipping );
		$fee = new \WC_Order_Item_Fee();
		$fee->set_total( '2.00' );
		$fee->set_taxes( array( 'total' => array( 1 => '0.40' ) ) );
		$order->add_item( $fee );
		$coupon = new \WC_Order_Item_Coupon();
		$coupon->set_code( 'tenner' );
		$coupon->set_discount( '2.00' );
		$coupon->set_discount_tax( '0.50' );
		$order->add_item( $coupon );
		foreach ( array( array( 1, '20', '2.40', '1.00' ), array( 2, '5', '0.70', '0' ) ) as list( $rate, $percent, $tax, $shipping_tax ) ) {
			$line = new \WC_Order_Item_Tax();
			$line->set_rate_id( $rate );
			$line->set_label( 'VAT ' . $percent . '%' );
			$line->set_rate_percent( $percent );
			$line->set_tax_total( $tax );
			$line->set_shipping_tax_total( $shipping_tax );
			$order->add_item( $line );
		}
		$order->set_discount_total( '2.00' );
		$order->set_discount_tax( '0.50' );
		$order->set_cart_tax( '3.10' );
		$order->set_shipping_tax( '1.00' );
		$order->set_shipping_total( '5.00' );
		$order->set_total( '25.10' );
		$order->save();
		$id = $order->get_id();
		$this->cash_in( $order, $a, '25.10' );
		$held = $this->session_facts( $a );
		$this->close_counting( $a, array( $this->counted( $order, 1 ) ) );
		$c = $this->closure_session();

		// Act.
		$this->complete_in( $order, $c );

		// Assert.
		$late = $this->late_sales( $id );
		$this->assertSame( 1, count( $late ) );
		$facts = $late[0]['payload']['sale_facts'];
		$total = $this->facts_together( array( $held, $facts ) );
		$this->assertSame( 1, $total['transaction_count'] );
		$this->assertSame( '0.0000', $total['items_sold'] );
		$this->assertSame(
			array(
				'count' => 0,
				'amount' => '0.0000',
			),
			$total['discounts']
		);
		$zero = array(
			'net' => '0.0000',
			'tax' => '0.0000',
			'gross' => '0.0000',
		);
		$this->assertSame( $zero, $total['tax_rates'][1] );
		$this->assertSame( $zero, $total['tax_rates'][2] );
		$this->assertSame( 0, $facts['transaction_count'] );
		$this->assertSame( '-5', $facts['items_sold'] );
		$this->assertSame(
			array(
				'count' => -1,
				'amount' => '-2.5000',
			),
			$facts['discounts']
		);
		$this->assertSame( '-17.0000', $facts['tax_rates'][1]['net'] );
		$this->assertSame( '-3.4000', $facts['tax_rates'][1]['tax'] );
		$this->assertSame( '-20.4000', $facts['tax_rates'][1]['gross'] );
		$this->assertSame( '-14.0000', $facts['tax_rates'][2]['net'] );
		$this->assertSame( '-0.7000', $facts['tax_rates'][2]['tax'] );
		$this->assertSame( '-14.7000', $facts['tax_rates'][2]['gross'] );
		$this->assertSame( $held, $this->session_facts( $c ) );
	}

	/** The first till needs no correction while it is still open. */
	public function test_reopened_sale_while_the_first_session_is_open_writes_no_correction(): void {
		// Arrange.
		$a     = $this->closure_session( null, 'open' );
		$order = $this->sale_for_facts( $a );
		$id    = $order->get_id();
		$this->cash_in( $order, $a, '1.09' );
		$c = $this->closure_session();

		// Act.
		$this->complete_in( $order, $c );

		// Assert.
		$this->assertSame( array(), $this->late_sales( $id ) );
		$this->assertSame( array(), $this->parked( $id ) );
	}

	/** A delayed first sale never adds the items back to a till that closed without them. */
	public function test_reopened_sale_first_record_arriving_late_adds_no_facts(): void {
		// Arrange.
		$a     = $this->closure_session();
		$c     = $this->closure_session();
		$order = $this->sale_for_facts( $a );
		$id    = $order->get_id();
		$this->with_sale_inserts_failing(
			function () use ( $order, $id, $a, $c ) {
				$this->cash_in( $order, $a, '1.09' );
				$this->assertSame( array(), $this->sales( $id ) );
				$this->complete_in( $order, $c );
			}
		);
		$this->close_counting( $a, array() );

		// Act.
		Fiscal_Record_Writers::instance()->retry( wc_get_order( $id ) );

		// Assert.
		$this->assertSame( 2, count( $this->sales( $id ) ) );
		$this->assertSame( array(), $this->late_sales( $id ) );
		$this->assertSame( array(), $this->parked( $id ) );
	}

	/**
	 * The till adds the extra payment and only the figures missing from its closing report.
	 *
	 * @dataProvider provide_counts_of_two_completions
	 * @param int        $count    Completions counted at close.
	 * @param array|null $expected Teas and transactions to add, or null for money only.
	 */
	public function test_reopened_sale_twice_in_a_closed_session_holds_the_items_once( int $count, ?array $expected ): void {
		// Arrange.
		$a     = $this->closure_session();
		$order = $this->sale_for_facts( $a );
		$id    = $order->get_id();
		$this->cash_in( $order, $a, '1.09' );
		$closure_a = $this->close_counting( $a, array( $this->counted( $order, $count ) ) );
		$order     = $this->add_tea( $order );

		// Act.
		$this->cash_in( $order, $a, '1.09' );

		// Assert.
		$late           = $this->late_sales( $id );
		$expected_count = 0 === $count ? 2 : 1;
		$this->assertSame( $expected_count, count( $late ) );
		$this->assertSame( '1.0900', $late[0]['payload']['expected_delta']['cash'] );
		$this->assertSame( $this->sales( $id )[1]['id'], $late[0]['corrects_record_id'] );
		if ( 0 === $count ) {
			$sets = $this->facts_on( $id, $closure_a['id'] );
			$this->assertSame( array( $this->tea_facts(), $this->tea_facts_times( 1, 1 ) ), $sets );
			// The close and the later completion each add one sale.
			$this->assertSame( $this->facts_together( array( $this->tea_facts_times( 2, 2 ) ) ), $this->facts_together( $sets ) );
		} else {
			$facts = null === $expected ? array() : array( $this->tea_facts_times( ...$expected ) );
			$this->assertSame( $facts, $this->facts_on( $id, $closure_a['id'] ) );
		}
		$history = Completion_History::of( wc_get_order( $id ) )->entries();
		Fiscal_Record_Writers::instance()->record_sale( wc_get_order( $id ), $history[1] );
		Fiscal_Record_Writers::instance()->retry( wc_get_order( $id ) );
		$this->assertSame( $expected_count, count( $this->late_sales( $id ) ) );
	}

	/** The till may have counted neither, one or both completions. */
	public static function provide_counts_of_two_completions(): array {
		return array(
			'count 0' => array( 0, array( 2, 1 ) ),
			'count 1' => array( 1, array( 1, 1 ) ),
			'count 2' => array( 2, null ),
		);
	}

	/** The till still counts one tea when the earlier correction arrives last. */
	public function test_reopened_sale_twice_in_a_closed_session_holds_the_items_once_when_swept_out_of_order(): void {
		// Arrange.
		$a     = $this->closure_session();
		$order = $this->sale_for_facts( $a );
		$id    = $order->get_id();
		$this->cash_in( $order, $a, '1.09' );
		$closure_a = $this->close_counting( $a, array( $this->counted( $order, 1 ) ) );
		$this->with_late_sales_refused( fn() => $this->complete_in( $order, $a ) );
		$this->complete_in( $order, $a );
		$this->assertSame( array( $this->tea_facts() ), $this->facts_on( $id, $closure_a['id'] ) );

		// Act.
		Fiscal_Record_Writers::instance()->retry( wc_get_order( $id ) );

		// Assert.
		$this->assertSame( array( $this->tea_facts(), $this->tea_facts_times( -1, 0 ) ), $this->facts_on( $id, $closure_a['id'] ) );
		$this->assertSame( array(), $this->parked( $id ) );
	}

	/** When both corrections were refused, only the last completion adds the tea back. */
	public function test_reopened_sale_two_refused_corrections_swept_together_hold_the_items_once(): void {
		// Arrange.
		$a     = $this->closure_session();
		$order = $this->sale_for_facts( $a );
		$id    = $order->get_id();
		$this->cash_in( $order, $a, '1.09' );
		$closure_a = $this->close_counting( $a, array( $this->counted( $order, 1 ) ) );
		$this->with_late_sales_refused(
			function () use ( $order, $a ) {
				$this->complete_in( $order, $a );
				$this->complete_in( $order, $a );
			}
		);
		$this->assertSame( array(), $this->late_sales( $id ) );

		// Act.
		Fiscal_Record_Writers::instance()->retry( wc_get_order( $id ) );

		// Assert.
		$this->assertSame( array( $this->tea_facts_times( -1, 0 ), $this->tea_facts_times( 1, 1 ) ), $this->facts_on( $id, $closure_a['id'] ) );
		$this->assertSame( array(), $this->parked( $id ) );
	}

	/** Replaying an earlier sale leaves the till's later count intact. */
	public function test_reopened_sale_repeated_completion_ignores_a_closure_that_counts_a_later_one(): void {
		// Arrange.
		$a     = $this->closure_session();
		$b     = $this->closure_session();
		$order = $this->sale_for_facts( $a );
		$id    = $order->get_id();
		$this->cash_in( $order, $a, '1.09' );
		$this->complete_in( $order, $b );
		$this->complete_in( $order, $a );
		$this->close_counting( $a, array( $this->counted( $order, 2 ) ) );
		$history = Completion_History::of( wc_get_order( $id ) )->entries();

		// Act.
		Fiscal_Record_Writers::instance()->record_sale( wc_get_order( $id ), $history[1] );
		Fiscal_Record_Writers::instance()->retry( wc_get_order( $id ) );

		// Assert.
		$this->assertSame( array(), $this->late_sales( $id ) );
	}

	/** The items leave the first till only when another till claims the sale. */
	public function test_reopened_sale_skips_a_completion_without_a_session(): void {
		// Arrange.
		$a     = $this->closure_session();
		$order = $this->sale_for_facts( $a );
		$id    = $order->get_id();
		$this->cash_in( $order, $a, '1.09' );
		$closure_a = $this->close_counting( $a, array( $this->counted( $order, 1 ) ) );
		$b         = $this->closure_session();
		$this->with_late_sales_refused( fn() => $this->complete_in( $order, $b ) );
		$order   = wc_get_order( $id );
		$history = json_decode( (string) $order->get_meta( Completion_Stamp::META_KEY ), true );
		$history[1]['session'] = null;
		$order->update_meta_data( Completion_Stamp::META_KEY, wp_json_encode( $history ) );
		$order->save();
		Fiscal_Record_Writers::instance()->retry( wc_get_order( $id ) );
		$this->assertSame( array(), $this->late_sales( $id ) );
		$this->assertSame( array(), $this->parked( $id ) );
		$c = $this->closure_session();

		// Act.
		$this->complete_in( $order, $c );

		// Assert.
		$this->assertSame( array( $this->tea_facts_times( -1, 0 ) ), $this->facts_on( $id, $closure_a['id'] ) );
		$this->assertSame( $this->sales( $id )[2]['id'], $this->late_sales( $id )[0]['corrects_record_id'] );
	}

	/** The first till gets its correction as soon as the original sale figures are available. */
	public function test_reopened_sale_waits_for_the_first_sales_record(): void {
		// Arrange.
		$a     = $this->closure_session();
		$c     = $this->closure_session();
		$order = $this->sale_for_facts( $a );
		$id    = $order->get_id();
		$this->with_sale_inserts_failing(
			function () use ( $order, $a, $c ) {
				$this->cash_in( $order, $a, '1.09' );
				$this->close_counting( $a, array( $this->counted( $order, 1 ) ) );
				$this->complete_in( $order, $c );
			}
		);
		$this->assertSame( array(), $this->sales( $id ) );
		$history = Completion_History::of( wc_get_order( $id ) )->entries();
		$calls   = 0;
		$refuse  = static function ( $value, $old ) use ( &$calls ) {
			return 1 === ++$calls ? $old : $value;
		};

		// Act.
		add_filter( 'pre_update_option_wcpos_fiscal_sequence_sale', $refuse, 10, 2 );
		try {
			Fiscal_Record_Writers::instance()->retry( wc_get_order( $id ) );
		} finally {
			remove_filter( 'pre_update_option_wcpos_fiscal_sequence_sale', $refuse, 10 );
		}

		// Assert.
		$sales = $this->sales( $id );
		$this->assertSame( 1, count( $sales ) );
		$this->assertSame( $history[1]['id'], $sales[0]['source_id'] );
		$this->assertSame( array(), $this->late_sales( $id ) );
		$expected = array( $history[0]['id'], 'late_sale:' . $history[1]['id'] );
		$keys     = array_keys( $this->parked( $id ) );
		sort( $expected );
		sort( $keys );
		$this->assertSame( $expected, $keys );

		Fiscal_Record_Writers::instance()->retry( wc_get_order( $id ) );
		$this->assertSame( 2, count( $this->sales( $id ) ) );
		$late = $this->late_sales( $id );
		$this->assertSame( 1, count( $late ) );
		$this->assertSame( $this->tea_facts_times( -1, 0 ), $late[0]['payload']['sale_facts'] );
		$this->assertSame( $sales[0]['id'], $late[0]['corrects_record_id'] );
		$this->assertSame( array(), $this->parked( $id ) );
	}

	/** The closed till still gets the extra cash when the original sale figures are lost. */
	public function test_reopened_sale_without_a_first_sales_record_still_corrects_the_money(): void {
		// Arrange.
		$a     = $this->closure_session();
		$order = $this->sale_for_facts( $a );
		$id    = $order->get_id();
		$this->with_sale_inserts_failing( fn() => $this->cash_in( $order, $a, '1.09' ) );
		$order = wc_get_order( $id );
		$order->delete_meta_data( '_wcpos_fiscal_pending' );
		$order->save();
		$this->close_counting( $a, array( $this->counted( $order, 1 ) ) );
		$order = $this->add_tea( $order );
		$this->cash_in( $order, $a, '0.50' );
		$c = $this->closure_session();

		// Act.
		$this->cash_in( $order, $c, '0.59' );

		// Assert.
		$late = $this->late_sales( $id );
		$this->assertSame( 1, count( $late ) );
		$this->assertSame( '0.5000', $late[0]['payload']['expected_delta']['cash'] );
		$this->assertSame( false, array_key_exists( 'sale_facts', $late[0]['payload'] ) );
		$this->assertSame( array(), $this->parked( $id ) );
	}

	/** The first till removes one tea even when a refused correction arrives after the sale moves elsewhere. */
	public function test_reopened_sale_refused_middle_correction_is_not_taken_back_twice(): void {
		// Arrange.
		$a         = $this->closure_session();
		$order     = $this->sale_for_facts( $a );
		$id        = $order->get_id();
		$closure_a = $this->close_counting( $a, array( $this->counted( $order, 0 ) ) );
		$this->cash_in( $order, $a, '1.09' );
		$this->with_late_sales_refused( fn() => $this->complete_in( $order, $a ) );
		$c = $this->closure_session();
		$this->complete_in( $order, $c );
		$this->assertSame( array( $this->tea_facts() ), $this->facts_on( $id, $closure_a['id'] ) );

		// Act.
		Fiscal_Record_Writers::instance()->retry( wc_get_order( $id ) );

		// Assert.
		$expected = array( $this->tea_facts(), $this->tea_facts_times( -1, 0 ) );
		$this->assertSame( $expected, $this->facts_on( $id, $closure_a['id'] ) );
		$history = Completion_History::of( wc_get_order( $id ) )->entries();
		Fiscal_Record_Writers::instance()->record_sale( wc_get_order( $id ), $history[2] );
		Fiscal_Record_Writers::instance()->retry( wc_get_order( $id ) );
		$this->assertSame( $expected, $this->facts_on( $id, $closure_a['id'] ) );
		$this->assertSame( array(), $this->parked( $id ) );
	}

	/** The closed till keeps one tea until another till completes the sale a third time. */
	public function test_reopened_sale_twice_in_a_closed_session_leaves_it_for_a_third(): void {
		// Arrange.
		$a     = $this->closure_session();
		$order = $this->sale_for_facts( $a );
		$id    = $order->get_id();
		$this->cash_in( $order, $a, '1.09' );
		$closure_a = $this->close_counting( $a, array( $this->counted( $order, 1 ) ) );
		$c         = $this->closure_session();

		// Act.
		$this->complete_in( $order, $a );
		$this->complete_in( $order, $c );

		// Assert.
		$this->assertSame( array( $this->tea_facts_times( 0, 1 ), $this->tea_facts_times( -1, 0 ) ), $this->facts_on( $id, $closure_a['id'] ) );
	}

	/** The closed till gets only the extra cash when the first sale record is lost. */
	public function test_reopened_sale_with_a_lost_first_record_never_gets_facts(): void {
		// Arrange.
		$a     = $this->closure_session();
		$order = $this->sale_for_facts( $a );
		$id    = $order->get_id();
		$this->with_sale_inserts_failing( fn() => $this->cash_in( $order, $a, '1.09' ) );
		$order = wc_get_order( $id );
		$order->delete_meta_data( '_wcpos_fiscal_pending' );
		$order->save();
		$this->close_counting( $a, array( $this->counted( $order, 1 ) ) );
		$order = $this->add_tea( $order );

		// Act.
		$this->cash_in( $order, $a, '1.09' );

		// Assert.
		$late = $this->late_sales( $id );
		$this->assertSame( 1, count( $late ) );
		$this->assertSame( '1.0900', $late[0]['payload']['expected_delta']['cash'] );
		$this->assertSame( false, array_key_exists( 'sale_facts', $late[0]['payload'] ) );
		$c = $this->closure_session();
		$this->complete_in( $order, $c );
		$this->assertSame( 1, count( $this->late_sales( $id ) ) );
		$this->assertSame( array(), $this->parked( $id ) );
	}

	/** A till that listed the sale twice removes the items only once when it moves elsewhere. */
	public function test_reopened_sale_listed_more_often_than_known_is_taken_back_once(): void {
		// Arrange.
		$a     = $this->closure_session();
		$order = $this->sale_for_facts( $a );
		$id    = $order->get_id();
		$this->cash_in( $order, $a, '1.09' );
		$closure_a = $this->close_counting( $a, array( $this->counted( $order, 2 ) ) );
		$c         = $this->closure_session();

		// Act.
		$this->complete_in( $order, $c );

		// Assert.
		$this->assertSame( array( $this->tea_facts_times( -1, 0 ) ), $this->facts_on( $id, $closure_a['id'] ) );
	}

	/** Only the initial refusal notes the order and signals a failure. */
	public function test_a_late_sale_the_sweep_fails_to_write_stays_parked_without_a_note(): void {
		$a       = $this->closure_session();
		$closure = ( new Closure_Store() )->create( $this->closure_fields( $a ) );
		$order   = $this->order();
		$id      = $order->get_id();
		$calls   = 0;
		$stuck   = static function ( $value, $old ) use ( &$calls ) {
			++$calls;
			return $old;
		};
		$signals = did_action( 'wcpos_fiscal_record_failed' );
		$notes   = static fn() => wp_list_pluck( wc_get_order_notes( array( 'order_id' => $id ) ), 'content' );

		add_filter( 'pre_update_option_wcpos_fiscal_sequence_late_sale', $stuck, 10, 2 );
		try {
			$leg    = $this->cash_in( $order, $a, '100.00' );
			$sale   = $this->sales( $id )[0];
			$key    = 'late_sale:' . $sale['source_id'];
			$before = $notes();
			$this->assertArrayHasKey( $key, $this->parked( $id ) );
			$this->assertArrayNotHasKey( 'attempted_at', $this->parked( $id )[ $key ] );
			$this->assertCount( 1, array_filter( $before, static fn( $note ) => false !== strpos( $note, 'could not be written' ) ) );
			$this->assertSame( $signals + 1, did_action( 'wcpos_fiscal_record_failed' ) );

			for ( $i = 0; $i < 2; ++$i ) {
				Fiscal_Record_Writers::instance()->retry( wc_get_order( $id ) );
				$this->assertSame( $i + 2, $calls );
				$this->assertArrayHasKey( 'attempted_at', $this->parked( $id )[ $key ] );
				$this->assertSame( array(), $this->late_sales( $id ) );
				$this->assertSame( $before, $notes() );
				$this->assertSame( $signals + 1, did_action( 'wcpos_fiscal_record_failed' ) );
			}
		} finally {
			remove_filter( 'pre_update_option_wcpos_fiscal_sequence_late_sale', $stuck );
		}

		Fiscal_Record_Writers::instance()->retry( wc_get_order( $id ) );

		$late = $this->late_sales( $id );
		$this->assertCount( 1, $late );
		$this->assertSame( $closure['id'], $late[0]['closure_id'] );
		$this->assertSame( $sale['id'], $late[0]['corrects_record_id'] );
		$this->assertSame( '100.0000', $late[0]['payload']['expected_delta']['cash'] );
		$this->assertSame( array( $leg['id'] ), array_column( $late[0]['payload']['tender_rows'], 'id' ) );
		$this->assertSame( array(), $this->parked( $id ) );
	}

	/** Unparking the second document must preserve the first completion's new late_sale entry. */
	public function test_a_late_sale_refused_during_recovery_stays_parked_when_another_document_recovers(): void {
		$a       = $this->closure_session();
		$closure = ( new Closure_Store() )->create( $this->closure_fields( $a ) );
		$order   = $this->order();
		$id      = $order->get_id();
		$stuck   = static fn( $value, $old ) => $old;
		$b       = $this->closure_session( null, 'open' );
		$leg     = null;
		$this->with_sale_inserts_failing(
			function () use ( $order, $a, $b, &$leg ): void {
				$leg      = $this->cash_in( $order, $a, '100.00' );
				$reopened = $this->reopen( $order );
				$reopened->set_total( '120.00' );
				$reopened->save();
				$this->cash_in( $reopened, $b, '20.00' );
			}
		);
		$this->assertCount( 2, $this->parked( $id ) );
		$this->assertSame( array(), $this->sales( $id ) );

		// Both completions counted the payment in A. Refuse it throughout the drain.
		add_filter( 'pre_update_option_wcpos_fiscal_sequence_late_sale', $stuck, 10, 2 );
		try {
			Fiscal_Record_Writers::instance()->recover( wc_get_order( $id ) );
		} finally {
			remove_filter( 'pre_update_option_wcpos_fiscal_sequence_late_sale', $stuck );
		}
		$sales = $this->sales( $id );
		$this->assertCount( 2, $sales );
		$sale = $sales[0];
		$this->assertArrayHasKey( 'late_sale:' . $sale['source_id'], $this->parked( $id ) );
		$this->assertSame( array(), $this->late_sales( $id ) );

		Fiscal_Record_Writers::instance()->retry( wc_get_order( $id ) );

		$late = $this->late_sales( $id );
		$this->assertCount( 1, $late );
		$this->assertSame( $closure['id'], $late[0]['closure_id'] );
		$this->assertSame( $sale['id'], $late[0]['corrects_record_id'] );
		$this->assertSame( '100.0000', $late[0]['payload']['expected_delta']['cash'] );
		$this->assertSame( array( $leg['id'] ), array_column( $late[0]['payload']['tender_rows'], 'id' ) );
		$this->assertSame( array(), $this->parked( $id ) );
	}

	/** A later completion can already have corrected the closure for the parked payment. */
	public function test_a_payment_a_later_late_sale_carries_is_not_written_again_by_the_sweep(): void {
		$a       = $this->closure_session();
		$closure = ( new Closure_Store() )->create( $this->closure_fields( $a ) );
		$order   = $this->order();
		$id      = $order->get_id();
		$stuck   = static fn( $value, $old ) => $old;

		add_filter( 'pre_update_option_wcpos_fiscal_sequence_late_sale', $stuck, 10, 2 );
		try {
			$leg = $this->cash_in( $order, $a, '100.00' );
		} finally {
			remove_filter( 'pre_update_option_wcpos_fiscal_sequence_late_sale', $stuck );
		}
		$sale = $this->sales( $id )[0];
		$this->assertSame( array(), $this->late_sales( $id ) );
		$this->assertArrayHasKey( 'late_sale:' . $sale['source_id'], $this->parked( $id ) );

		$reopened = $this->reopen( $order );
		$reopened->set_total( '120.00' );
		$reopened->save();
		$second = $this->cash_in( $reopened, $a, '20.00' );
		$late   = $this->late_sales( $id );
		$this->assertCount( 1, $late );
		$this->assertSame( $closure['id'], $late[0]['closure_id'] );
		$this->assertSame( $this->sales( $id )[1]['id'], $late[0]['corrects_record_id'] );
		$this->assertSame( '120.0000', $late[0]['payload']['expected_delta']['cash'] );
		$this->assertSame( array( $leg['id'], $second['id'] ), array_column( $late[0]['payload']['tender_rows'], 'id' ) );
		$this->assertArrayHasKey( 'late_sale:' . $sale['source_id'], $this->parked( $id ) );

		Fiscal_Record_Writers::instance()->retry( wc_get_order( $id ) );

		$this->assertSame( $late, $this->late_sales( $id ) );
		$this->assertSame( array(), $this->parked( $id ) );
	}

	/** A held register delays the late sale without adding another order note. */
	public function test_a_late_sale_whose_register_is_held_is_stamped_and_retried_later(): void {
		$session = $this->closure_session();
		$closure = ( new Closure_Store() )->create( $this->closure_fields( $session ) );
		$order   = $this->order();
		$id      = $order->get_id();
		$stuck   = static fn( $value, $old ) => $old;

		add_filter( 'pre_update_option_wcpos_fiscal_sequence_late_sale', $stuck, 10, 2 );
		try {
			$this->cash_in( $order, $session, '100.00' );
		} finally {
			remove_filter( 'pre_update_option_wcpos_fiscal_sequence_late_sale', $stuck );
		}
		$key    = 'late_sale:' . $this->sales( $id )[0]['source_id'];
		$notes  = static fn() => wp_list_pluck( wc_get_order_notes( array( 'order_id' => $id ) ), 'content' );
		$before = $notes();
		$this->assertArrayHasKey( $key, $this->parked( $id ) );
		$this->assertArrayNotHasKey( 'attempted_at', $this->parked( $id )[ $key ] );

		$this->with_register_held(
			$session,
			static function () use ( $id ): void {
				Fiscal_Record_Writers::instance()->retry( wc_get_order( $id ) );
			}
		);
		$this->assertSame( array(), $this->late_sales( $id ) );
		$this->assertArrayHasKey( $key, $this->parked( $id ) );
		$this->assertArrayHasKey( 'attempted_at', $this->parked( $id )[ $key ] );
		$this->assertSame( $before, $notes() );

		Fiscal_Record_Writers::instance()->retry( wc_get_order( $id ) );

		$late = $this->late_sales( $id );
		$this->assertCount( 1, $late );
		$this->assertSame( $closure['id'], $late[0]['closure_id'] );
		$this->assertSame( '100.0000', $late[0]['payload']['expected_delta']['cash'] );
		$this->assertSame( array(), $this->parked( $id ) );
	}

	/** The sweep drops a missing completion's late sale and leaves the sale records intact. */
	public function test_a_parked_late_sale_whose_completion_is_gone_is_dropped(): void {
		$session = $this->closure_session();
		( new Closure_Store() )->create( $this->closure_fields( $session ) );
		$order = $this->order();
		$id    = $order->get_id();
		$stuck = static fn( $value, $old ) => $old;

		add_filter( 'pre_update_option_wcpos_fiscal_sequence_late_sale', $stuck, 10, 2 );
		try {
			$this->cash_in( $order, $session, '100.00' );
		} finally {
			remove_filter( 'pre_update_option_wcpos_fiscal_sequence_late_sale', $stuck );
		}
		$sales         = $this->sales( $id );
		$completion_id = $sales[0]['source_id'];
		$key           = 'late_sale:' . $completion_id;
		$this->assertArrayHasKey( $key, $this->parked( $id ) );
		$this->assertArrayNotHasKey( 'attempted_at', $this->parked( $id )[ $key ] );

		$order = wc_get_order( $id );
		$order->delete_meta_data( Completion_Stamp::META_KEY );
		$order->save_meta_data();
		$this->assertNull( Completion_History::of( wc_get_order( $id ) )->by_id( $completion_id ) );

		Fiscal_Record_Writers::instance()->retry( wc_get_order( $id ) );

		$this->assertSame( array(), $this->parked( $id ) );
		$this->assertSame( array(), $this->late_sales( $id ) );
		$this->assertSame( $sales, $this->sales( $id ) );
	}

	/** The completing session gets the first record number even when its payment came last. */
	public function test_the_completing_sessions_late_sale_is_written_before_the_other_sessions(): void {
		$a         = $this->closure_session();
		$b         = $this->closure_session();
		$closure_a = ( new Closure_Store() )->create( $this->closure_fields( $a ) );
		$closure_b = ( new Closure_Store() )->create( $this->closure_fields( $b ) );
		$order     = $this->order();
		$id        = $order->get_id();
		$leg_b     = $this->cash_in( $order, $b, '40.00' );
		$leg_a     = $this->cash_in( $order, $a, '60.00' );
		$sale      = $this->sales( $id )[0];

		$late = $this->late_sales( $id );
		$this->assertCount( 2, $late );
		$by_closure = array_column( $late, null, 'closure_id' );
		$late_a     = $by_closure[ $closure_a['id'] ];
		$late_b     = $by_closure[ $closure_b['id'] ];
		$this->assertSame( '60.0000', $late_a['payload']['expected_delta']['cash'] );
		$this->assertSame( '40.0000', $late_b['payload']['expected_delta']['cash'] );
		$this->assertSame( array( $leg_a['id'] ), array_column( $late_a['payload']['tender_rows'], 'id' ) );
		$this->assertSame( array( $leg_b['id'] ), array_column( $late_b['payload']['tender_rows'], 'id' ) );
		$this->assertSame( $sale['id'], $late_a['corrects_record_id'] );
		$this->assertSame( $sale['id'], $late_b['corrects_record_id'] );
		$this->assertSame( array(), $this->parked( $id ) );
		$this->assertLessThan( $late_b['number'], $late_a['number'] );

		Fiscal_Record_Writers::instance()->retry( wc_get_order( $id ) );
		$this->assertSame( $late, $this->late_sales( $id ) );
	}

	/** A payment counted when B closed needs no correction when A finishes the sale. */
	public function test_a_leg_its_closure_counted_gets_no_correction_from_another_session(): void {
		// Arrange.
		$a = $this->closure_session( null, 'open' );
		$b = $this->closure_session( null, 'open' );
		$order = $this->order();
		$order->update_meta_data( '_wcpos_session', $a['id'] );
		$order->update_meta_data( '_wcpos_register', $a['register_id'] );
		$order->save();
		$at_a = array(
			'session_id' => $a['id'],
			'register_id' => $a['register_id'],
		);
		$at_b = array(
			'session_id' => $b['id'],
			'register_id' => $b['register_id'],
		);
		$cash = array( 'method_id' => 'pos_cash' );
		Register_Sale::cash( $order, $at_b + $cash + array( 'amount' => '40.00' ), $at_b );
		$b = ( new \WCPOS\WooCommercePOS\Services\Register_Session_Store() )->transition(
			$b,
			array(
				'status' => 'counting',
				'counting_started_at_gmt' => '2026-09-11 11:00:00',
			)
		);
		$closure = ( new Closure_Store() )->create( $this->closure_fields( $b ) );
		$fresh = wc_get_order( $order->get_id() );
		$fresh->read_meta_data( true );
		$this->assertSame( $closure['id'], Ledger::instance()->read( $fresh )[0]['closure_id'] );

		// Act.
		Register_Sale::cash( $order, $at_a + $cash + array( 'amount' => '60.00' ), $at_a );

		// Assert.
		$this->assertCount( 1, $this->sales( $order->get_id() ) );
		$this->assertSame( array(), $this->late_sales( $order->get_id() ) );
	}

	/** A refund names the standing completion's record; while that record is missing it names none, never n−1's. */
	public function test_a_refund_anchors_to_the_standing_completions_record(): void {
		// Arrange: completion 1 has a record; completion 2's insert fails.
		$order = $this->order();
		$this->pay( $order );
		$reopened = $this->reopen( $order );
		$reopened->set_total( '80.00' );
		$reopened->save();
		$enrich = static function () {
			throw new \Error( 'boom' );
		};
		add_filter( 'wcpos_fiscal_snapshot_enrich', $enrich );
		try {
			$this->pay( wc_get_order( $order->get_id() ) );
			$history = Completion_History::of( wc_get_order( $order->get_id() ) )->entries();
			$this->assertCount( 1, $this->sales( $order->get_id() ) );

			// Act: a refund while completion 2's record is missing (the refund's drain runs and fails here).
			$first = wc_create_refund(
				array(
					'order_id' => $order->get_id(),
					'amount' => 5,
					'refund_payment' => false,
				)
			);
		} finally {
			remove_filter( 'wcpos_fiscal_snapshot_enrich', $enrich );
		}

		// Assert: it names no sale, not completion 1's.
		$store = new Fiscal_Record_Store();
		$one   = $store->find_refund( $order->get_id(), $first->get_id() );
		$this->assertNull( $one['corrects_record_id'] );
		$this->assertNull( $one['payload']['fiscal']['corrects'] );
	}

	/** Once the standing completion's record is recovered (before any refund), a refund names it. */
	public function test_a_refund_after_recovery_names_the_recovered_record(): void {
		// Arrange: completion 2's insert fails, then a money command recovers it.
		$order = $this->order();
		$this->pay( $order );
		$reopened = $this->reopen( $order );
		$reopened->set_total( '80.00' );
		$reopened->save();
		$enrich = static function () {
			throw new \Error( 'boom' );
		};
		add_filter( 'wcpos_fiscal_snapshot_enrich', $enrich );
		try {
			$this->pay( wc_get_order( $order->get_id() ) );
		} finally {
			remove_filter( 'wcpos_fiscal_snapshot_enrich', $enrich );
		}
		Fiscal_Record_Writers::instance()->recover( wc_get_order( $order->get_id() ) );
		$history = Completion_History::of( wc_get_order( $order->get_id() ) )->entries();

		// Act.
		$refund = wc_create_refund(
			array(
				'order_id' => $order->get_id(),
				'amount' => 5,
				'refund_payment' => false,
			)
		);

		// Assert.
		$store = new Fiscal_Record_Store();
		$two   = $store->find_sale( $order->get_id(), $history[1]['id'] );
		$this->assertIsArray( $two );
		$record = $store->find_refund( $order->get_id(), $refund->get_id() );
		$this->assertSame( $two['id'], $record['corrects_record_id'] );
		$this->assertSame( $two['payload']['fiscal']['immutable_id'], $record['payload']['fiscal']['corrects'] );
	}

	/**
	 * Take cash on the order in a session, as the till's money command does.
	 *
	 * @param \WC_Order $order   Order.
	 * @param array     $session Session row.
	 * @param string    $amount  Amount.
	 * @return array|\WP_Error The row.
	 */
	private function cash_in( \WC_Order $order, array $session, string $amount ) {
		return Register_Sale::cash(
			wc_get_order( $order->get_id() ),
			array(
				'id' => wp_generate_uuid4(),
				'method_id' => 'pos_cash',
				'amount' => $amount,
				'session_id' => $session['id'],
			),
			array(
				'register_id' => $session['register_id'],
				'session_id' => $session['id'],
			)
		);
	}

	/** The late correction waits for its completion's own sale row, and lands when recovery writes it. */
	public function test_a_late_sale_waits_for_its_completions_sale_row(): void {
		// Arrange: completion 1 in open session A; session B is already closed.
		$session_a = $this->closure_session( null, 'open' );
		$session_b = $this->closure_session();
		( new \WCPOS\WooCommercePOS\Services\Closure_Store() )->create( $this->closure_fields( $session_b ) );
		$order = $this->order();
		$order->update_meta_data( '_wcpos_session', $session_a['id'] );
		$order->save();
		$this->cash_in( $order, $session_a, '100.00' );
		$reopened = $this->reopen( $order );
		$reopened->set_total( '120.00' );
		$reopened->save();
		// The sale sequence cannot advance, so record() answers null without throwing.
		$stuck = static fn( $value, $old ) => $old;

		// Act: completion 2 in B, whose sale insert fails.
		add_filter( 'pre_update_option_wcpos_fiscal_sequence_sale', $stuck, 10, 2 );
		try {
			$leg = $this->cash_in( $order, $session_b, '20.00' );
		} finally {
			remove_filter( 'pre_update_option_wcpos_fiscal_sequence_sale', $stuck, 10 );
		}
		$store  = new Fiscal_Record_Store();
		$before = $store->list(
			array(
				'type' => 'late_sale',
				'order_id' => $order->get_id(),
			)
		);
		// The next money command on the order recovers the sale row.
		$this->server->dispatch( $this->wp_rest_get_request( '/wcpos/v2/orders/' . $order->get_id() . '/payments/' . $leg['id'] . '/status' ) );

		// Assert.
		$this->assertSame( array(), $before );
		$history = Completion_History::of( wc_get_order( $order->get_id() ) )->entries();
		$two     = $store->find_sale( $order->get_id(), $history[1]['id'] );
		$this->assertIsArray( $two );
		$late = $store->list(
			array(
				'type' => 'late_sale',
				'order_id' => $order->get_id(),
			)
		);
		$this->assertCount( 1, $late );
		$this->assertSame( $two['id'], $late[0]['corrects_record_id'] );
	}

	/** A completion whose sale row is missing is recovered by the refund from its completion-time document, never rebuilt. */
	public function test_a_missing_sale_is_recovered_after_a_refund_with_its_completion_time_document(): void {
		// Arrange: completion 1's sale insert fails.
		$order  = $this->order();
		$enrich = static function () {
			throw new \Error( 'boom' );
		};
		add_filter( 'wcpos_fiscal_snapshot_enrich', $enrich );
		try {
			$request = $this->wp_rest_post_request( '/wcpos/v2/orders/' . $order->get_id() . '/payments' );
			$request->set_body_params(
				$this->envelope(
					$order,
					array(
						'payment' => array(
							'id' => wp_generate_uuid4(),
							'method_id' => 'pos_cash',
							'amount' => '100.00',
						),
					)
				)
			);
			$this->server->dispatch( $request );
		} finally {
			remove_filter( 'wcpos_fiscal_snapshot_enrich', $enrich );
		}
		$this->assertSame( array(), $this->sales( $order->get_id() ) );

		// Act: a refund, with no money command after it.
		$refund = wc_create_refund(
			array(
				'order_id' => $order->get_id(),
				'amount' => 5,
				'refund_payment' => false,
			)
		);

		// Assert: the refund drained the parked completion-time document (no refund in it) and names it.
		$sales = $this->sales( $order->get_id() );
		$this->assertCount( 1, $sales );
		$this->assertSame( array(), $sales[0]['payload']['refunds'] );
		$this->assertEquals( 100, $sales[0]['payload']['totals']['total_incl'] );
		$this->assertSame( $sales[0]['id'], ( new Fiscal_Record_Store() )->find_refund( $order->get_id(), $refund->get_id() )['corrects_record_id'] );
	}

	/** A wp-admin refund after a failed sale insert recovers the sale first and names it, with no second completion event. */
	public function test_a_wp_admin_refund_after_a_failed_sale_insert_names_the_recovered_sale(): void {
		// Arrange: completion 1's sale insert fails.
		$order     = $this->order();
		$announced = array();
		$listener  = static function ( $completed, $n ) use ( &$announced ): void {
			$announced[] = $n;
		};
		$enrich    = static function () {
			throw new \Error( 'boom' );
		};
		add_action( 'wcpos_sale_completed', $listener, 5, 2 );
		add_filter( 'wcpos_fiscal_snapshot_enrich', $enrich );
		try {
			$this->pay( $order );
		} finally {
			remove_filter( 'wcpos_fiscal_snapshot_enrich', $enrich );
		}
		$this->assertSame( array(), $this->sales( $order->get_id() ) );

		// Act: a wp-admin refund, no money command in between.
		$refund = wc_create_refund(
			array(
				'order_id' => $order->get_id(),
				'amount' => 5,
				'refund_payment' => false,
			)
		);
		remove_action( 'wcpos_sale_completed', $listener, 5 );

		// Assert.
		$sales = $this->sales( $order->get_id() );
		$this->assertCount( 1, $sales );
		$this->assertSame( $sales[0]['id'], ( new Fiscal_Record_Store() )->find_refund( $order->get_id(), $refund->get_id() )['corrects_record_id'] );
		$this->assertSame( array(), $this->parked( $order->get_id() ) );
		$this->assertSame( array( 1 ), $announced );
	}

	/** A refund drains only under the order lock: held elsewhere, the drain is skipped and the next writer recovers. */
	public function test_a_refund_skips_the_drain_while_the_order_lock_is_held_elsewhere(): void {
		// Arrange: completion 1's sale insert fails; another request holds the order lock.
		$order  = $this->order();
		$enrich = static function () {
			throw new \Error( 'boom' );
		};
		add_filter( 'wcpos_fiscal_snapshot_enrich', $enrich );
		try {
			$this->pay( $order );
		} finally {
			remove_filter( 'wcpos_fiscal_snapshot_enrich', $enrich );
		}
		$elsewhere = new Order_Lock();
		$this->assertTrue( $elsewhere->acquire( $order->get_id() ) );

		// Act: a wp-admin refund while the lock is held.
		try {
			$refund = wc_create_refund(
				array(
					'order_id' => $order->get_id(),
					'amount' => 5,
					'refund_payment' => false,
				)
			);
		} finally {
			$elsewhere->release( $order->get_id() );
		}

		// Assert: no drain, the refund names no sale, the document is still parked.
		$store = new Fiscal_Record_Store();
		$this->assertSame( array(), $this->sales( $order->get_id() ) );
		$this->assertNull( $store->find_refund( $order->get_id(), $refund->get_id() )['corrects_record_id'] );
		$this->assertCount( 1, $this->parked( $order->get_id() ) );

		// Act: the refund writer again, with the lock free.
		Fiscal_Record_Writers::instance()->handle_refund( $order->get_id(), $refund->get_id() );

		// Assert: the sale is recovered and no longer parked.
		$this->assertCount( 1, $this->sales( $order->get_id() ) );
		$this->assertSame( array(), $this->parked( $order->get_id() ) );
	}

	/** Recovery reads the parked map fresh, so a document parked after the caller loaded the order survives. */
	public function test_recover_reads_the_parked_map_fresh_so_a_document_parked_after_the_caller_loaded_the_order_survives(): void {
		// Arrange: completion 1's sale insert fails; the caller loads the order; completion 2's insert fails too.
		$order  = $this->order();
		$enrich = static function () {
			throw new \Error( 'boom' );
		};
		add_filter( 'wcpos_fiscal_snapshot_enrich', $enrich );
		try {
			$this->pay( $order );
			$stale = wc_get_order( $order->get_id() );
			$this->pay( $this->reopen( $order ) );
		} finally {
			remove_filter( 'wcpos_fiscal_snapshot_enrich', $enrich );
		}
		$this->assertCount( 2, $this->parked( $order->get_id() ) );

		// Act: recovery from the copy loaded before completion 2 was parked.
		Fiscal_Record_Writers::instance()->recover( $stale );

		// Assert: both completions' documents are inserted and nothing stays parked.
		$history = Completion_History::of( wc_get_order( $order->get_id() ) )->entries();
		$this->assertSame( array( $history[0]['id'], $history[1]['id'] ), array_column( $this->sales( $order->get_id() ), 'source_id' ) );
		$this->assertSame( array(), $this->parked( $order->get_id() ) );
	}

	/** Recovery reads the history fresh too, so a completion parked after the caller loaded the order keeps its late correction. */
	public function test_recover_writes_the_late_sale_of_a_completion_parked_after_the_caller_loaded_the_order(): void {
		// Arrange: completion 1 in open session A and completion 2 in closed session B, both inserts
		// failing; the caller loaded the order between them.
		$session_a = $this->closure_session( null, 'open' );
		$session_b = $this->closure_session();
		$closure_b = ( new \WCPOS\WooCommercePOS\Services\Closure_Store() )->create( $this->closure_fields( $session_b ) );
		$order     = $this->order();
		$order->update_meta_data( '_wcpos_session', $session_a['id'] );
		$order->save();
		$stale = null;
		$this->with_sale_inserts_failing(
			function () use ( $order, $session_a, $session_b, &$stale ): void {
				$this->cash_in( $order, $session_a, '100.00' );
				$stale    = wc_get_order( $order->get_id() );
				$reopened = $this->reopen( $order );
				$reopened->set_total( '120.00' );
				$reopened->save();
				$this->cash_in( $order, $session_b, '20.00' );
			}
		);
		$this->assertCount( 2, $this->parked( $order->get_id() ) );

		// Act: recovery from the copy loaded before completion 2.
		Fiscal_Record_Writers::instance()->recover( $stale );

		// Assert: both sales land, and completion 2's late correction names its own row and B's closure.
		$store   = new Fiscal_Record_Store();
		$history = Completion_History::of( wc_get_order( $order->get_id() ) )->entries();
		$two     = $store->find_sale( $order->get_id(), $history[1]['id'] );
		$this->assertCount( 2, $this->sales( $order->get_id() ) );
		$this->assertSame( array(), $this->parked( $order->get_id() ) );
		$late = $store->list(
			array(
				'type' => 'late_sale',
				'order_id' => $order->get_id(),
			)
		);
		$this->assertCount( 1, $late );
		$this->assertSame( $two['id'], $late[0]['corrects_record_id'] );
		$this->assertSame( $closure_b['id'], $late[0]['closure_id'] );
	}

	/** Recovery links each payment in closed B to the sale that counted it in open A. */
	public function test_recover_names_each_completions_own_sale_for_its_payment_in_another_closed_session(): void {
		// Arrange.
		$a = $this->closure_session( null, 'open' );
		$b = $this->closure_session();
		$closure = ( new Closure_Store() )->create( $this->closure_fields( $b ) );
		$order = $this->order();
		$order->update_meta_data( '_wcpos_session', $a['id'] );
		$order->update_meta_data( '_wcpos_register', $a['register_id'] );
		$order->save();
		$at_a = array(
			'session_id' => $a['id'],
			'register_id' => $a['register_id'],
		);
		$cash = array(
			'method_id' => 'pos_cash',
			'session_id' => $b['id'],
			'register_id' => $b['register_id'],
		);
		$this->with_sale_inserts_failing(
			function () use ( $order, $cash, $at_a ): void {
				Register_Sale::cash( $order, $cash + array( 'amount' => '100.00' ), $at_a );
				$reopened = $this->reopen( $order );
				$reopened->set_total( '120.00' );
				$reopened->save();
				Register_Sale::cash( $reopened, $cash + array( 'amount' => '20.00' ), $at_a );
			}
		);
		$history = Completion_History::of( wc_get_order( $order->get_id() ) )->entries();
		$this->assertSame( array( $a['id'], $a['id'] ), array_column( $history, 'session' ) );
		$this->assertCount( 2, $this->parked( $order->get_id() ) );

		// Act.
		Fiscal_Record_Writers::instance()->recover( wc_get_order( $order->get_id() ) );

		// Assert.
		$this->assertCount( 2, $this->sales( $order->get_id() ) );
		$this->assertSame( array(), $this->parked( $order->get_id() ) );
		$late = $this->late_sales( $order->get_id() );
		$this->assertCount( 2, $late );
		$by_amount = array();
		foreach ( $late as $record ) {
			$this->assertSame( $closure['id'], $record['closure_id'] );
			$this->assertCount( 1, $record['payload']['tender_rows'] );
			$by_amount[ $record['payload']['tender_rows'][0]['amount'] ] = $record['corrects_record_id'];
		}
		$store = new Fiscal_Record_Store();
		$one   = $store->find_sale( $order->get_id(), $history[0]['id'] );
		$two   = $store->find_sale( $order->get_id(), $history[1]['id'] );
		$this->assertSame( $one['id'], $by_amount['100.00'] );
		$this->assertSame( $two['id'], $by_amount['20.00'] );
	}

	/** A sale lookup that throws is contained by the refund writer, like any other fiscal failure. */
	public function test_a_refund_whose_sale_lookup_throws_fails_quietly(): void {
		// Arrange: a completed sale and its refund; then every fiscal-record query throws.
		$order = $this->order();
		$this->pay( $order );
		$refund  = wc_create_refund(
			array(
				'order_id' => $order->get_id(),
				'amount' => 5,
				'refund_payment' => false,
			)
		);
		$table   = ( new Fiscal_Record_Store() )->table_name();
		$throw   = static function ( string $sql ) use ( $table ): string {
			if ( false !== strpos( $sql, $table ) ) {
				throw new \RuntimeException( 'read failed' );
			}
			return $sql;
		};
		$failed  = array();
		$observe = static function ( $type ) use ( &$failed ): void {
			$failed[] = $type;
		};
		add_filter( 'query', $throw );
		add_action( 'wcpos_fiscal_record_failed', $observe );

		// Act.
		try {
			Fiscal_Record_Writers::instance()->handle_refund( $order->get_id(), $refund->get_id() );
		} finally {
			remove_filter( 'query', $throw );
			remove_action( 'wcpos_fiscal_record_failed', $observe );
		}

		// Assert: the throw reached fail_quietly(), not the refund request.
		$this->assertSame( array( 'refund' ), $failed );
	}

	/**
	 * Run $work while the sale sequence cannot advance, so record() answers null without throwing.
	 *
	 * @param callable $work Work.
	 */
	private function with_sale_inserts_failing( callable $work ): void {
		$stuck = static fn( $value, $old ) => $old;
		add_filter( 'pre_update_option_wcpos_fiscal_sequence_sale', $stuck, 10, 2 );
		try {
			$work();
		} finally {
			remove_filter( 'pre_update_option_wcpos_fiscal_sequence_sale', $stuck, 10 );
		}
	}

	/**
	 * The parked sale documents on the order, read from storage.
	 *
	 * @param int $order_id Order ID.
	 */
	private function parked( int $order_id ): array {
		$order = wc_get_order( $order_id );
		foreach ( $order->get_data_store()->read_meta( $order ) as $meta ) {
			if ( '_wcpos_fiscal_pending' === $meta->meta_key ) {
				return (array) json_decode( (string) maybe_unserialize( $meta->meta_value ), true );
			}
		}
		return array();
	}

	/** A failed insert parks the completion-time document; recovery inserts it, whatever the order says now. */
	public function test_a_failed_sale_insert_is_parked_and_recovered_with_its_completion_time_document(): void {
		// Arrange: completed, but the sale record cannot be inserted.
		$order = $this->order();
		$order->set_billing_address_1( 'Old Street 1' );
		$order->save();
		$row = null;
		$this->with_sale_inserts_failing(
			function () use ( $order, &$row ): void {
				$request = $this->wp_rest_post_request( '/wcpos/v2/orders/' . $order->get_id() . '/payments' );
				$request->set_body_params(
					$this->envelope(
						$order,
						array(
							'payment' => array(
								'id' => wp_generate_uuid4(),
								'method_id' => 'pos_cash',
								'amount' => '100.00',
							),
						)
					)
				);
				$row = $this->server->dispatch( $request )->get_data()['payment'];
			}
		);
		$history = Completion_History::of( wc_get_order( $order->get_id() ) )->entries();
		$this->assertSame( array( $history[0]['id'] ), array_keys( $this->parked( $order->get_id() ) ) );
		// The paid order's address changes afterwards (the push's frozen-address path writes it).
		$edited = wc_get_order( $order->get_id() );
		$edited->set_billing_address_1( 'New Street 2' );
		$edited->save();

		// Act: the next money command.
		$this->server->dispatch( $this->wp_rest_get_request( '/wcpos/v2/orders/' . $order->get_id() . '/payments/' . $row['id'] . '/status' ) );

		// Assert.
		$sales = $this->sales( $order->get_id() );
		$this->assertCount( 1, $sales );
		$this->assertSame( $history[0]['id'], $sales[0]['source_id'] );
		$this->assertSame( 'Old Street 1', $sales[0]['payload']['customer']['billing_address']['address_1'] );
		$this->assertSame( (string) $sales[0]['number'], $sales[0]['payload']['fiscal']['receipt_number'] );
		$this->assertSame( array(), $this->parked( $order->get_id() ) );
	}

	/** A parked document survives a reopen and an edit, and is inserted unchanged. */
	public function test_a_parked_document_survives_a_reopen_and_is_inserted_unchanged(): void {
		// Arrange: completion 1's insert fails; the sale is reopened and its total edited.
		$order = $this->order();
		$this->with_sale_inserts_failing(
			function () use ( $order ): void {
				$this->pay( $order );
			}
		);
		$history  = Completion_History::of( wc_get_order( $order->get_id() ) )->entries();
		$reopened = $this->reopen( $order );
		$reopened->set_total( '80.00' );
		$reopened->save();

		// Act.
		Fiscal_Record_Writers::instance()->recover( wc_get_order( $order->get_id() ) );

		// Assert.
		$sales = $this->sales( $order->get_id() );
		$this->assertCount( 1, $sales );
		$this->assertSame( $history[0]['id'], $sales[0]['source_id'] );
		$this->assertEquals( 100, $sales[0]['payload']['totals']['total_incl'] );
		$this->assertSame( 1, $sales[0]['payload']['fiscal']['completion'] );
		$this->assertSame( array(), $this->parked( $order->get_id() ) );
	}

	/** A late correction names the completion's session and register, not the order's write-once ones. */
	public function test_a_late_sale_carries_the_completions_provenance(): void {
		// Arrange: the order's write-once session is A (open); B is already closed.
		$session_a = $this->closure_session( null, 'open' );
		$session_b = $this->closure_session();
		( new \WCPOS\WooCommercePOS\Services\Closure_Store() )->create( $this->closure_fields( $session_b ) );
		$order = $this->order();
		$order->update_meta_data( '_wcpos_session', $session_a['id'] );
		$order->update_meta_data( '_wcpos_register', $session_a['register_id'] );
		$order->save();

		// Act: the sale completes in session B.
		$this->cash_in( $order, $session_b, '100.00' );

		// Assert.
		$late = ( new Fiscal_Record_Store() )->list(
			array(
				'type' => 'late_sale',
				'order_id' => $order->get_id(),
			)
		);
		$this->assertCount( 1, $late );
		$this->assertSame( $session_b['id'], $late[0]['session_id'] );
		$this->assertSame( $session_b['register_id'], $late[0]['register_id'] );
	}

	/** A completion that no longer stands is never built from the live order: parked or nothing. */
	public function test_record_sale_of_a_reopened_completion_with_nothing_parked_writes_nothing(): void {
		// Arrange: completed while the sale writer was not listening (no row, nothing parked), then reopened.
		$writers = Fiscal_Record_Writers::instance();
		$order   = $this->order();
		remove_action( 'wcpos_sale_completed', array( $writers, 'handle_sale_completed' ), 10 );
		try {
			$this->pay( $order );
		} finally {
			add_action( 'wcpos_sale_completed', array( $writers, 'handle_sale_completed' ), 10, 2 );
		}
		$reopened = $this->reopen( $order );
		$reopened->set_total( '80.00' );
		$reopened->save();
		$history = Completion_History::of( wc_get_order( $order->get_id() ) )->entries();
		$this->assertSame( array(), $this->parked( $order->get_id() ) );

		// Act.
		$writers->record_sale( wc_get_order( $order->get_id() ), $history[0] );

		// Assert.
		$this->assertSame( array(), $this->sales( $order->get_id() ) );
	}

	/** Replaying completion n returns row n and writes nothing. */
	public function test_replaying_completion_n_returns_row_n(): void {
		// Arrange.
		$order = $this->order();
		$this->pay( $order );
		$this->pay( $this->reopen( $order ) );
		$order   = wc_get_order( $order->get_id() );
		$history = Completion_History::of( $order )->entries();
		$before  = $this->sales( $order->get_id() );

		// Act.
		do_action( 'wcpos_sale_completed', $order, 1 ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Replays the completion event.
		Fiscal_Record_Writers::instance()->record_sale( $order, $history[0] );
		$replayed = ( new Fiscal_Record_Store() )->record(
			array(
				'type' => 'sale',
				'order_id' => $order->get_id(),
				'source_id' => $history[0]['id'],
				'payload' => array( 'changed' => true ),
			)
		);

		// Assert.
		$this->assertSame( $before, $this->sales( $order->get_id() ) );
		$this->assertSame( $before[0], $replayed );
	}

	/** A failed sale insert is written by the next money command, with no second completion event. */
	public function test_a_failed_sale_insert_is_recovered_by_the_next_money_command_without_a_second_completion_event(): void {
		// Arrange: the completion's sale insert fails.
		$order     = $this->order();
		$announced = array();
		$listener  = static function ( $completed, $n ) use ( &$announced ): void {
			$announced[] = $n;
		};
		$enrich    = static function () {
			throw new \Error( 'boom' );
		};
		add_action( 'wcpos_sale_completed', $listener, 5, 2 );
		add_filter( 'wcpos_fiscal_snapshot_enrich', $enrich );
		try {
			$request = $this->wp_rest_post_request( '/wcpos/v2/orders/' . $order->get_id() . '/payments' );
			$request->set_body_params(
				$this->envelope(
					$order,
					array(
						'payment' => array(
							'id' => wp_generate_uuid4(),
							'method_id' => 'pos_cash',
							'amount' => '100.00',
						),
					)
				)
			);
			$recorded = $this->server->dispatch( $request );
		} finally {
			remove_filter( 'wcpos_fiscal_snapshot_enrich', $enrich );
		}
		$this->assertSame( 200, $recorded->get_status() );
		$this->assertSame( array(), $this->sales( $order->get_id() ) );

		// Act: the next money command on the order.
		$status = $this->server->dispatch( $this->wp_rest_get_request( '/wcpos/v2/orders/' . $order->get_id() . '/payments/' . $recorded->get_data()['payment']['id'] . '/status' ) );
		remove_action( 'wcpos_sale_completed', $listener, 5 );

		// Assert.
		$this->assertSame( 200, $status->get_status() );
		$sales = $this->sales( $order->get_id() );
		$this->assertCount( 1, $sales );
		$this->assertSame( Completion_History::of( wc_get_order( $order->get_id() ) )->entries()[0]['id'], $sales[0]['source_id'] );
		$this->assertSame( array( 1 ), $announced );
	}

	/** An entry reopened before its row landed is not rebuilt from the edited order. */
	public function test_recovery_inserts_the_parked_document_of_an_entry_reopened_before_its_row_landed(): void {
		// Arrange.
		$order  = $this->order();
		$enrich = static function () {
			throw new \Error( 'boom' );
		};
		add_filter( 'wcpos_fiscal_snapshot_enrich', $enrich );
		try {
			$this->pay( $order );
		} finally {
			remove_filter( 'wcpos_fiscal_snapshot_enrich', $enrich );
		}
		$order = $this->reopen( $order );

		// Act.
		Fiscal_Record_Writers::instance()->recover( $order );

		// Assert.
		$sales = $this->sales( $order->get_id() );
		$this->assertCount( 1, $sales );
		$this->assertSame( Completion_History::of( $order )->entries()[0]['id'], $sales[0]['source_id'] );
	}

	/** A reopened completion whose record never landed is never rebuilt; completion 2 still names it. */
	public function test_a_reopened_completion_is_inserted_from_its_parked_document_and_completion_2_still_names_it(): void {
		// Arrange: completion 1's sale fails; reopened and edited to 80.00; completion 2's lands.
		$order  = $this->order();
		$enrich = static function () {
			throw new \Error( 'boom' );
		};
		add_filter( 'wcpos_fiscal_snapshot_enrich', $enrich );
		try {
			$this->pay( $order );
		} finally {
			remove_filter( 'wcpos_fiscal_snapshot_enrich', $enrich );
		}
		$reopened = $this->reopen( $order );
		$reopened->set_total( '80.00' );
		$reopened->save();
		$this->pay( wc_get_order( $order->get_id() ) );
		$order   = wc_get_order( $order->get_id() );
		$history = Completion_History::of( $order )->entries();

		// Act: any caller asks for completion 1's record.
		Fiscal_Record_Writers::instance()->record_sale( $order, $history[0] );

		// Assert: completion 1's parked document (100.00, as completed) lands after completion 2's record,
		// which named completion 1 without a record.
		$sales = $this->sales( $order->get_id() );
		$this->assertCount( 2, $sales );
		$this->assertSame( $history[1]['id'], $sales[0]['source_id'] );
		$this->assertNull( $sales[0]['corrects_record_id'] );
		$this->assertSame( $history[0]['id'], $sales[0]['payload']['fiscal']['supersedes']['completion_id'] );
		$this->assertNull( $sales[0]['payload']['fiscal']['supersedes']['record_id'] );
		$this->assertSame( '-20.00', $sales[0]['payload']['fiscal']['adjustment'] );
		$this->assertSame( $history[0]['id'], $sales[1]['source_id'] );
		$this->assertEquals( 100, $sales[1]['payload']['totals']['total_incl'] );
		$this->assertSame( 1, $sales[1]['payload']['fiscal']['completion'] );
	}

	/** Each completion's cancellation is its own record (complete, cancel, reopen, complete, cancel). */
	public function test_cancel_after_each_completion_writes_its_own_cancellation(): void {
		// Arrange + Act.
		$order = $this->order();
		$this->pay( $order );
		wc_get_order( $order->get_id() )->update_status( 'cancelled' );
		$this->pay( $this->reopen( $order ) );
		wc_get_order( $order->get_id() )->update_status( 'cancelled' );

		// Assert.
		$history       = Completion_History::of( wc_get_order( $order->get_id() ) )->entries();
		$sales         = $this->sales( $order->get_id() );
		$cancellations = array_reverse(
			( new Fiscal_Record_Store() )->list(
				array(
					'order_id' => $order->get_id(),
					'type' => 'cancellation',
				)
			)
		);
		$this->assertCount( 2, $history );
		$this->assertCount( 2, $cancellations );
		$this->assertSame( $history[0]['id'], $cancellations[0]['source_id'] );
		$this->assertSame( $sales[0]['id'], $cancellations[0]['corrects_record_id'] );
		$this->assertSame( $history[1]['id'], $cancellations[1]['source_id'] );
		$this->assertSame( $sales[1]['id'], $cancellations[1]['corrects_record_id'] );
	}

	/** An online order finished at the counter is a sale at that register. */
	public function test_an_online_order_completed_at_a_register_writes_a_sale(): void {
		// Arrange.
		$order = $this->order( false );

		// Act.
		Ledger::instance()->record(
			$order,
			array(
				'id' => wp_generate_uuid4(),
				'method_id' => 'pos_cash',
				'amount' => '100.00',
			)
		);

		// Assert.
		$this->assertFalse( wcpos_is_pos_order( wc_get_order( $order->get_id() ) ) );
		$this->assertCount( 1, $this->sales( $order->get_id() ) );
	}

	/** A gateway that lands a paid status without payment_complete() still writes the sale. */
	public function test_a_status_only_gateway_completion_writes_a_sale(): void {
		// Arrange: the money is on the order as a captured row.
		$order = $this->order();
		Ledger_Seed::rows(
			$order,
			array(
				array(
					'id' => wp_generate_uuid4(),
					'method_id' => 'pos_cash',
					'amount' => '100.00',
					'status' => 'captured',
				),
			),
			false
		);

		// Act.
		wc_get_order( $order->get_id() )->update_status( 'processing' );
		Ledger::flush_all(); // The request ends: the completion the status hook deferred runs at shutdown.

		// Assert.
		$this->assertCount( 1, $this->sales( $order->get_id() ) );
	}

	/** Payment completion freezes one numbered document without order-meta copies. */
	public function test_payment_complete_writes_sale_once_without_meta_or_i18n(): void {
		$order = $this->order();
		$this->pay( $order );
		$order = wc_get_order( $order->get_id() );
		$store = new Fiscal_Record_Store();
		$sale = $store->find_sale( $order->get_id() );
		$this->assertIsArray( $sale );
		$this->assertSame( (int) get_option( 'wcpos_fiscal_sequence_sale' ), $sale['number'] );
		$this->assertSame( $order->get_id() . ':' . $sale['number'], $sale['payload']['fiscal']['immutable_id'] );
		$this->assertSame( (string) $sale['number'], $sale['payload']['fiscal']['receipt_number'] );
		$this->assertArrayNotHasKey( 'i18n', $sale['payload'] );
		foreach ( array( 'snapshot', 'sequence', 'snapshot_checksum', 'snapshot_created_at_gmt', 'submission_status', 'submission_status_updated_at' ) as $key ) {
			$this->assertSame( '', $order->get_meta( '_wcpos_receipt_' . $key, true ) );
		}
		$this->assertSame( $order->get_meta( '_wcpos_register' ), $sale['register_id'] );
		$this->assertSame( 12, $sale['store_id'] );
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Exercise WooCommerce lifecycle hooks.
		do_action( 'woocommerce_payment_complete', $order->get_id() );
		do_action( 'wcpos_sale_completed', $order, 1 ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Replays the completion event.
		$this->assertSame( array( $sale ), $store->list( array( 'order_id' => $order->get_id() ) ) );
	}

	/** Building must succeed before a number is taken, without undoing payment. */
	public function test_failed_sale_build_consumes_no_number(): void {
		$order = $this->order();
		$before = get_option( 'wcpos_fiscal_sequence_sale' );
		$filter = static function () {
			throw new \RuntimeException( 'boom' );
		};
		add_filter( 'wcpos_receipt_data', $filter );
		try {
			$this->pay( $order );
		} finally {
			remove_filter( 'wcpos_receipt_data', $filter );
		}

		$this->assertNull( ( new Fiscal_Record_Store() )->find_sale( $order->get_id() ) );
		$this->assertSame( $before, get_option( 'wcpos_fiscal_sequence_sale' ) );
		$this->assertTrue( wc_get_order( $order->get_id() )->is_paid() );
	}

	/** Extension errors are contained and leave a visible recovery signal. */
	public function test_enrich_filter_throwing_error_is_contained(): void {
		$order = $this->order();
		$failed = array();
		$enrich = static function () {
			throw new \Error( 'boom' );
		};
		$observe = static function ( $type ) use ( &$failed ) {
			$failed[] = $type;
		};
		add_filter( 'wcpos_fiscal_snapshot_enrich', $enrich );
		add_action( 'wcpos_fiscal_record_failed', $observe );
		try {
			$this->pay( $order );
		} finally {
			remove_filter( 'wcpos_fiscal_snapshot_enrich', $enrich );
			remove_action( 'wcpos_fiscal_record_failed', $observe );
		}

		$this->assertNull( ( new Fiscal_Record_Store() )->find_sale( $order->get_id() ) );
		$notes = wc_get_order_notes( array( 'order_id' => $order->get_id() ) );
		$this->assertStringContainsString( 'could not be written', implode( '\n', wp_list_pluck( $notes, 'content' ) ) );
		$this->assertSame( array( 'sale' ), $failed );
	}

	/** Enrichers receive the minted identity and the label-free document. */
	public function test_enrich_filter_sees_minted_number_and_no_i18n(): void {
		$order = $this->order();
		$seen = null;
		$enrich = static function ( array $snapshot, int $id ) use ( &$seen ) {
			$seen = array( $snapshot, $id );
			$snapshot['fiscal']['qr_payload'] = 'ENRICHED';
			return $snapshot;
		};
		add_filter( 'wcpos_fiscal_snapshot_enrich', $enrich, 10, 2 );
		try {
			$this->pay( $order );
		} finally {
			remove_filter( 'wcpos_fiscal_snapshot_enrich', $enrich );
		}
		$sale = ( new Fiscal_Record_Store() )->find_sale( $order->get_id() );
		$this->assertSame( $sale['number'], $seen[0]['fiscal']['sequence'] );
		$this->assertSame( $order->get_id(), $seen[1] );
		$this->assertArrayNotHasKey( 'i18n', $seen[0] );
		$this->assertSame( 'ENRICHED', $sale['payload']['fiscal']['qr_payload'] );
	}

	/** Invalid extension returns cannot discard the sale. */
	public function test_enrich_filter_returning_non_array_is_ignored(): void {
		$order = $this->order();
		$enrich = static function () {
			return 'oops';
		};
		add_filter( 'wcpos_fiscal_snapshot_enrich', $enrich );
		try {
			$this->pay( $order );
		} finally {
			remove_filter( 'wcpos_fiscal_snapshot_enrich', $enrich );
		}
		$sale = ( new Fiscal_Record_Store() )->find_sale( $order->get_id() );
		$this->assertIsArray( $sale );
		$this->assertSame( '', $sale['payload']['fiscal']['qr_payload'] );
		$this->assertSame( $order->get_id() . ':' . $sale['number'], $sale['payload']['fiscal']['immutable_id'] );
	}

	/** A storefront webhook arms the writer before completing a POS payment. */
	public function test_payment_complete_from_storefront_lane_writes_sale(): void {
		$writers = Fiscal_Record_Writers::instance();
		remove_action( 'wcpos_sale_completed', array( $writers, 'handle_sale_completed' ), 10 );
		$instance = new \ReflectionProperty( Fiscal_Record_Writers::class, 'instance' );
		wcpos_tests_reflection_access( $instance );
		$instance->setValue( null, null );
		Service_Groups::reset();
		Service_Groups::arm_order_group();
		try {
			// The webhook request has no money command in flight: the captured row is the register origin.
			$order = $this->order();
			Ledger_Seed::rows(
				$order,
				array(
					array(
						'id' => wp_generate_uuid4(),
						'method_id' => 'pos_cash',
						'amount' => '100.00',
						'status' => 'captured',
					),
				),
				false
			);
			wc_get_order( $order->get_id() )->payment_complete();
			Ledger::flush_all(); // The webhook request ends: the completion its hooks deferred runs at shutdown.
			$this->assertIsArray( ( new Fiscal_Record_Store() )->find_sale( $order->get_id() ) );
		} finally {
			$instance->setValue( null, $writers );
			Service_Groups::reset();
		}
	}

	/** A storefront completion (no register origin) writes no sale, and its refund no record. */
	public function test_a_storefront_completion_writes_no_sale(): void {
		$order = $this->order( false );
		$order->payment_complete();
		$this->assertFalse( get_option( 'wcpos_fiscal_sequence_sale' ) );
		$fresh = wc_get_order( $order->get_id() );
		foreach ( array( 'snapshot', 'sequence', 'snapshot_checksum', 'snapshot_created_at_gmt', 'submission_status', 'submission_status_updated_at' ) as $key ) {
			$this->assertSame( '', $fresh->get_meta( '_wcpos_receipt_' . $key, true ) );
		}
		$refund = wc_create_refund(
			array(
				'order_id' => $order->get_id(),
				'amount' => 10,
				'reason' => 'Return',
				'refund_payment' => false,
			)
		);
		$this->assertInstanceOf( \WC_Order_Refund::class, $refund );
		$this->assertSame( array(), ( new Fiscal_Record_Store() )->list( array( 'order_id' => $order->get_id() ) ) );
	}

	/** The refund hash covers the stored dataset, with only its hash blanked. */
	public function test_refund_document_hash_covers_stored_bytes_without_i18n(): void {
		$order = $this->order();
		$this->pay( $order );
		$refund = wc_create_refund(
			array(
				'order_id' => $order->get_id(),
				'amount' => 10,
				'refund_payment' => false,
			)
		);
		$this->assertInstanceOf( \WC_Order_Refund::class, $refund );
		$store = new Fiscal_Record_Store();
		$row = $store->find_refund( $order->get_id(), $refund->get_id() );
		$this->assertIsArray( $row );
		$stored = $row['payload'];
		$this->assertArrayNotHasKey( 'i18n', $stored );
		$copy = $stored;
		$copy['fiscal']['hash'] = '';
		$this->assertSame( Fiscal_Record_Store::checksum( wp_json_encode( $copy ) ), $stored['fiscal']['hash'] );
		$this->assertSame( Fiscal_Record_Store::checksum( wp_json_encode( $stored ) ), $row['checksum'] );
	}

	/** Captured manual void records before and after rows. */
	public function test_captured_manual_void_records_before_and_after_rows(): void {
		$order = $this->order();
		$store = new Fiscal_Record_Store();
		// A sale anchor on an in-progress order (a reopened sale): Ledger refuses voids on completed orders.
		$this->seed_completion( $order );
		Fiscal_Record_Writers::instance()->record_sale( $order );
		Completion_Fixture::reopen( $order );
		$sale = $store->find_sale( $order->get_id() );
		$row = Ledger::instance()->record(
			$order,
			array(
				'id' => wp_generate_uuid4(),
				'method_id' => 'pos_cash',
				'amount' => '20.00',
			)
		);
		$this->assertIsArray( $row );
		$applied = Ledger::instance()->void( $order, $row['id'], 'Changed mind' );
		$this->assertSame( 'voided', $applied['status'] );
		$records = $store->list(
			array(
				'order_id' => $order->get_id(),
				'type' => 'void',
			)
		);
		$this->assertCount( 1, $records );
		$this->assertSame( $sale['id'], $records[0]['corrects_record_id'] );
		unset( $row['commands'], $applied['commands'] ); // The command maps never enter a fiscal payload.
		$this->assertSame( $row, $records[0]['payload']['row'] );
		$this->assertSame( $applied, $records[0]['payload']['voided_row'] );
		$this->assertSame( 'Changed mind', $records[0]['payload']['reason'] );
		$this->assertSame( get_current_user_id(), $records[0]['payload']['actor_id'] );
		$this->assertNull( $records[0]['device_time'] );
		$this->assertNull( $records[0]['device_tz'] );
	}

	/** Pin 35: a void record's payload carries the rows without their command maps. */
	public function test_a_void_payload_carries_no_command_entries(): void {
		// Arrange: a cash row recorded and voided under commands, on a reopened sale.
		$order = $this->order();
		$this->seed_completion( $order );
		Fiscal_Record_Writers::instance()->record_sale( $order );
		Completion_Fixture::reopen( $order );
		$id  = wp_generate_uuid4();
		$row = Ledger::instance()->record(
			$order,
			array(
				'id' => $id,
				'method_id' => 'pos_cash',
				'amount' => '20.00',
			),
			array(),
			new Money_Command( $id, 'sha256:record', 'record' )
		);
		$this->assertArrayHasKey( $id, $row['commands'] );

		// Act.
		Ledger::instance()->void( $order, $id, 'Changed mind', new Money_Command( wp_generate_uuid4(), 'sha256:void', 'void' ) );

		// Assert.
		$records = ( new Fiscal_Record_Store() )->list(
			array(
				'order_id' => $order->get_id(),
				'type' => 'void',
			)
		);
		$this->assertCount( 1, $records );
		$this->assertArrayNotHasKey( 'commands', $records[0]['payload']['row'] );
		$this->assertArrayNotHasKey( 'commands', $records[0]['payload']['voided_row'] );
	}

	/** Pin 35: sale and late-sale payloads built from rows with command entries carry none. */
	public function test_sale_and_late_sale_payloads_carry_no_command_entries(): void {
		// Arrange: the closure fixture's rows each carry a command entry.
		$session = $this->closure_session();
		$fields  = $this->closure_fields( $session );
		$fields['counted'] = array(
			'cash' => '101',
			'card' => '30',
		);
		$closure = ( new \WCPOS\WooCommercePOS\Services\Closure_Store() )->create( $fields );
		$order   = $this->closure_ledger( $session );
		$rows    = array_map(
			static function ( array $row ): array {
				$row['commands'] = array(
					wp_generate_uuid4() => array(
						'fp' => 'sha256:x',
						'kind' => 'capture',
						'ref' => null,
						'at_gmt' => gmdate( 'c' ),
					),
				);
				return $row;
			},
			Ledger::instance()->read( $order )
		);
		Ledger_Seed::rows( $order, $rows, false );
		global $wpdb;
		$this->seed_completion( $order );

		// Act.
		Fiscal_Record_Writers::instance()->record_sale( $order );
		$store = new Fiscal_Record_Store();
		$sale  = $store->find_sale( $order->get_id() );
		$wpdb->update( $store->table_name(), array( 'received_at_gmt' => $closure['received_at_gmt'] ), array( 'id' => $sale['id'] ) );
		Fiscal_Record_Writers::instance()->record_sale( $order );

		// Assert.
		$late = $store->list(
			array(
				'type' => 'late_sale',
				'order_id' => $order->get_id(),
			)
		);
		$this->assertCount( 1, $late );
		$this->assertNotEmpty( $late[0]['payload']['tender_rows'] );
		foreach ( $late[0]['payload']['tender_rows'] as $tender ) {
			$this->assertArrayNotHasKey( 'commands', $tender );
		}
		$this->assertStringNotContainsString( '"commands"', (string) wp_json_encode( $store->find_sale( $order->get_id() )['payload'] ) );
	}

	/** Pending and authorized voids fire action but write no records. */
	public function test_pending_and_authorized_voids_fire_action_but_write_no_records(): void {
		foreach ( array( 'pending', 'authorized' ) as $status ) {
			$order = $this->order();
			$row = array(
				'id' => wp_generate_uuid4(),
				'method_id' => 'pos_cash',
				'amount' => '20.00',
				'status' => $status,
				'kind' => 'cash',
				'capture_mode' => 'manual',
			);
			Ledger_Seed::rows( $order, array( $row ) );
			$before = did_action( 'wcpos_payment_voided' );
			$applied = Ledger::instance()->void( $order, $row['id'], 'Cancelled' );
			$this->assertSame( 'voided', $applied['status'] );
			$this->assertSame( $before + 1, did_action( 'wcpos_payment_voided' ) );
			$this->assertSame(
				array(),
				( new Fiscal_Record_Store() )->list(
					array(
						'order_id' => $order->get_id(),
						'type' => 'void',
					)
				)
			);
		}
	}

	/** Cancellation requires pos sale and is write once. */
	public function test_cancellation_requires_pos_sale_and_is_write_once(): void {
		$store = new Fiscal_Record_Store();
		$order = $this->order();
		$this->pay( $order );
		$sale = $store->find_sale( $order->get_id() );
		$order->update_status( 'cancelled' );
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Exercise WooCommerce lifecycle hooks.
		do_action( 'woocommerce_order_status_cancelled', $order->get_id(), $order );
		$records = $store->list(
			array(
				'order_id' => $order->get_id(),
				'type' => 'cancellation',
			)
		);
		$this->assertCount( 1, $records );
		$this->assertSame( $sale['id'], $records[0]['corrects_record_id'] );
		$this->assertSame(
			array(
				'record_id' => $sale['id'],
				'number' => $sale['number'],
				'immutable_id' => $sale['payload']['fiscal']['immutable_id'],
				'checksum' => $sale['checksum'],
			),
			$records[0]['payload']['sale']
		);
		$cart = $this->order();
		$cart->update_status( 'cancelled' );
		$this->assertSame( array(), $store->list( array( 'order_id' => $cart->get_id() ) ) );
		$online = $this->order( false );
		$online->payment_complete();
		$online->update_status( 'cancelled' );
		$this->assertSame( array(), $store->list( array( 'order_id' => $online->get_id() ) ) );
	}

	/** Admin refunds get independent numbers and sale link. */
	public function test_admin_refunds_get_independent_numbers_and_sale_link(): void {
		$order = $this->order();
		Completion_Fixture::sale( $order ); // A completed sale with no ledger rows: the admin refund allocates nothing.
		$store = new Fiscal_Record_Store();
		$sale = $store->find_sale( $order->get_id() );
		foreach ( array( 1, 2 ) as $number ) {
			$refund = wc_create_refund(
				array(
					'order_id' => $order->get_id(),
					'amount' => 10,
					'reason' => 'Return',
					'refund_payment' => false,
				)
			);
			$this->assertInstanceOf( \WC_Order_Refund::class, $refund );
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Exercise WooCommerce lifecycle hooks.
			do_action( 'woocommerce_order_refunded', $order->get_id(), $refund->get_id() );
			$records = $store->list(
				array(
					'order_id' => $order->get_id(),
					'type' => 'refund',
				)
			);
			$this->assertCount( $number, $records );
			$this->assertSame( $number, $records[0]['number'] );
			$this->assertSame( $refund->get_id(), $records[0]['refund_id'] );
			$this->assertSame( $sale['id'], $records[0]['corrects_record_id'] );
			$this->assertSame( 'refund', $records[0]['payload']['fiscal']['document_type'] );
			$this->assertEquals( 10, $records[0]['payload']['totals']['total_incl'] );
			$this->assertSame( 'unallocated', $records[0]['payload']['fiscal']['extra_fields']['allocation'] );
			$this->assertSame( array(), $records[0]['payload']['fiscal']['extra_fields']['allocations'] );
			$this->assertNull( $records[0]['session_id'] );
			$this->assertNull( $records[0]['register_id'] );
			$this->assertNull( $records[0]['device_time'] );
			$this->assertNull( $records[0]['device_tz'] );
		}
	}

	/** Refund seam preserves allocations. */
	public function test_refund_seam_preserves_allocations(): void {
		$order = $this->order();
		$refund = new \WC_Order_Refund();
		$refund->set_parent_id( $order->get_id() );
		$refund->set_amount( 5 );
		$allocations = array(
			array(
				'payment_id' => wp_generate_uuid4(),
				'method_id' => 'pos_cash',
				'amount' => '5.00',
			),
		);
		$refund->update_meta_data( '_wcpos_refund_allocations', $allocations );
		$refund->save();
		Fiscal_Record_Writers::instance()->handle_refund( $order->get_id(), $refund->get_id() );
		$payload = ( new Fiscal_Record_Store() )->list(
			array(
				'order_id' => $order->get_id(),
				'type' => 'refund',
			)
		)[0]['payload'];
		$this->assertSame( $allocations, $payload['fiscal']['extra_fields']['allocations'] );
		$this->assertSame( 'allocated', $payload['fiscal']['extra_fields']['allocation'] );
	}
	/** Admin refund freezes positive lines and single cash allocation. */
	public function test_admin_refund_freezes_positive_lines_and_single_cash_allocation(): void {
		$order = $this->order();
		$item = new \WC_Order_Item_Product();
		$item->set_name( 'Returned item' );
		$item->set_quantity( 2 );
		$item->set_subtotal( 100 );
		$item->set_total( 100 );
		$order->add_item( $item );
		$order->save();
		$row = Ledger::instance()->record(
			$order,
			array(
				'id' => wp_generate_uuid4(),
				'method_id' => 'pos_cash',
				'amount' => '100.00',
			)
		);
		$this->assertIsArray( $row );
		$store = new Fiscal_Record_Store();
		$sale = $store->find_sale( $order->get_id() );
		$refund = wc_create_refund(
			array(
				'order_id' => $order->get_id(),
				'amount' => 25,
				'refund_payment' => false,
				'line_items' => array(
					$item->get_id() => array(
						'qty' => 1,
						'refund_total' => 25,
					),
				),
			)
		);
		$this->assertInstanceOf( \WC_Order_Refund::class, $refund );
		$record = $store->list(
			array(
				'order_id' => $order->get_id(),
				'type' => 'refund',
			)
		)[0];
		$data = $record['payload'];
		$this->assertSame( 'refund', $data['fiscal']['document_type'] );
		$this->assertSame( '1', $data['fiscal']['receipt_number'] );
		$this->assertSame( $sale['payload']['fiscal']['immutable_id'], $data['fiscal']['corrects'] );
		$this->assertEquals( 25, $data['lines'][0]['line_total_excl'] );
		$this->assertEquals( 1, $data['lines'][0]['qty'] );
		$this->assertSame( 'allocated', $data['fiscal']['extra_fields']['allocation'] );
		$this->assertSame(
			array(
				array(
					'payment_id' => $row['id'],
					'method_id' => 'pos_cash',
					'amount' => '25.00',
				),
			),
			$data['fiscal']['extra_fields']['allocations']
		);
		$this->assertSame( $row['id'], $data['payments'][0]['payment_id'] );
		$this->assertEquals( 25, $data['payments'][0]['amount'] );
		$order->set_billing_first_name( 'Edited later' );
		$item->set_total( 80 );
		$item->save();
		$order->save();
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Exercise WooCommerce lifecycle hooks.
		do_action( 'woocommerce_order_refunded', $order->get_id(), $refund->get_id() );
		$this->assertSame( $data, $store->get( $record['id'] )['payload'] );
	}

	/** Refund with two counting rows without meta is unallocated. */
	public function test_refund_with_two_counting_rows_without_meta_is_unallocated(): void {
		$order = $this->order();
		$rows = array();
		// Two captured rows: an authorization no longer counts (ADR 0040 D6).
		foreach ( array( 'captured', 'captured' ) as $status ) {
			$rows[] = array(
				'id' => wp_generate_uuid4(),
				'method_id' => 'pos_cash',
				'amount' => '50.00',
				'status' => $status,
			);
		}
		Ledger_Seed::rows( $order, $rows );
		$refund = wc_create_refund(
			array(
				'order_id' => $order->get_id(),
				'amount' => 10,
				'refund_payment' => false,
			)
		);
		$this->assertInstanceOf( \WC_Order_Refund::class, $refund );
		$data = ( new Fiscal_Record_Store() )->list(
			array(
				'order_id' => $order->get_id(),
				'type' => 'refund',
			)
		)[0]['payload'];
		$this->assertSame( 'unallocated', $data['fiscal']['extra_fields']['allocation'] );
		$this->assertSame( array(), $data['fiscal']['extra_fields']['allocations'] );
		$this->assertSame( array(), $data['payments'] );
	}
	/** The audit payload freezes all tenders and variance for the counted tenders. */
	public function test_late_sale_freezes_expected_delta_for_every_tender(): void {
		$session = $this->closure_session();
		$fields = $this->closure_fields( $session );
		$fields['counted'] = array(
			'cash' => '101',
			'card' => '30',
		);
		$closure = ( new \WCPOS\WooCommercePOS\Services\Closure_Store() )->create( $fields );
		$order = $this->closure_ledger( $session );
		// Equal-second ordering: the sale row arrives in the closure's own second.
		global $wpdb;
		$this->seed_completion( $order );
		Fiscal_Record_Writers::instance()->record_sale( $order );
		$store = new Fiscal_Record_Store();
		$sale = $store->find_sale( $order->get_id() );
		$wpdb->update( $store->table_name(), array( 'received_at_gmt' => $closure['received_at_gmt'] ), array( 'id' => $sale['id'] ) );
		Fiscal_Record_Writers::instance()->record_sale( $order );
		$records = ( new Fiscal_Record_Store() )->list(
			array(
				'type' => 'late_sale',
				'order_id' => $order->get_id(),
			)
		);
		$this->assertCount( 1, $records );
		$this->assertSame(
			array(
				'cash' => '50.0000',
				'card' => '30.0000',
			),
			$records[0]['payload']['expected_delta']
		);
		$this->assertSame(
			array(
				'cash' => '-50.0000',
				'card' => '-30.0000',
			),
			$records[0]['payload']['variance_delta']
		);
	}

	/** Late sales have one correction, while replay of an included sale has none. */
	public function test_late_sale_is_replay_safe_and_does_not_mutate_closure(): void {
		$session = $this->closure_session();
		$store = new \WCPOS\WooCommercePOS\Services\Closure_Store();
		$closure = $store->create( $this->closure_fields( $session ) );
		$order = $this->closure_ledger( $session );
		$rows = Ledger::instance()->read( $order );
		$rows[0]['method_id'] = 'extension_cash_drawer';
		Ledger_Seed::replace( $order, $rows, false );
		$writers = Fiscal_Record_Writers::instance();
		$this->seed_completion( $order );
		$writers->record_sale( $order );
		$writers->record_sale( $order );
		$records = ( new Fiscal_Record_Store() )->list(
			array(
				'type' => 'late_sale',
				'order_id' => $order->get_id(),
			)
		);
		$this->assertCount( 1, $records );
		$this->assertSame( $closure['id'], $records[0]['closure_id'] );
		$this->assertSame( '50.0000', $records[0]['payload']['expected_delta']['cash'] );
		$this->assertSame( '-50.0000', $records[0]['payload']['variance_delta']['cash'] );
		// The fixture binds two captured rows to the session: cash 50 (refunded 10) and card 30.
		$this->assertCount( 2, $records[0]['payload']['tender_rows'] );
		$this->assertSame( $closure, $store->get( $closure['id'] ) );
		$open = $this->closure_session( null, 'open' );
		$early = $this->closure_ledger( $open );
		$this->seed_completion( $early );
		$writers->record_sale( $early );
		$this->assertSame(
			array(),
			( new Fiscal_Record_Store() )->list(
				array(
					'type' => 'late_sale',
					'order_id' => $early->get_id(),
				)
			)
		);
		$sessions = new \WCPOS\WooCommercePOS\Services\Register_Session_Store();
		$counting = $sessions->transition(
			$open,
			array(
				'status' => 'counting',
				'counting_started_at_gmt' => '2026-09-11 11:00:00',
			)
		);
		$store->create( $this->closure_fields( $counting ) );
		$writers->record_sale( $early );
		$this->assertSame(
			array(),
			( new Fiscal_Record_Store() )->list(
				array(
					'type' => 'late_sale',
					'order_id' => $early->get_id(),
				)
			)
		);
		$order->delete( true );
		$early->delete( true );
	}

	/** Replaying a sale captured before close does not duplicate its frozen ledger. */
	public function test_repaired_preclosure_sale_is_not_a_late_sale(): void {
		$session = $this->closure_session();
		$order = $this->closure_ledger( $session );
		global $wpdb;
		$this->seed_completion( $order );
		Fiscal_Record_Writers::instance()->record_sale( $order );
		$store = new Fiscal_Record_Store();
		$sale = $store->find_sale( $order->get_id() );
		$wpdb->update( $store->table_name(), array( 'received_at_gmt' => '2000-01-01 00:00:00' ), array( 'id' => $sale['id'] ) );
		$closure = ( new \WCPOS\WooCommercePOS\Services\Closure_Store() )->create( $this->closure_fields( $session ) );

		Fiscal_Record_Writers::instance()->record_sale( $order );

		$records = ( new Fiscal_Record_Store() )->list( array( 'order_id' => $order->get_id() ) );
		$this->assertCount( 1, $records );
		$this->assertSame( 'sale', $records[0]['type'] );
		$this->assertSame( $closure, ( new \WCPOS\WooCommercePOS\Services\Closure_Store() )->get( $closure['id'] ) );
		$order->delete( true );
	}
	/** Only the newly arrived leg belongs in the correction. */
	public function test_late_sale_freezes_only_the_legs_the_closure_did_not_count(): void {
		$session = $this->closure_session( null, 'open' );
		$order = $this->closure_ledger( $session );
		$ledger = Ledger::instance();
		$rows = array( $ledger->read( $order )[0] );
		Ledger_Seed::replace( $order, $rows, false );
		$order->set_status( 'pos-partial' );
		$order->save();
		$session = ( new \WCPOS\WooCommercePOS\Services\Register_Session_Store() )->transition(
			$session,
			array(
				'status' => 'counting',
				'counting_started_at_gmt' => '2026-09-11 11:00:00',
			)
		);
		$closure = ( new \WCPOS\WooCommercePOS\Services\Closure_Store() )->create( $this->closure_fields( $session ) );
		$leg_b = wp_generate_uuid4();
		$rows[] = array_merge(
			$rows[0],
			array(
				'id' => $leg_b,
				'amount' => '20',
			)
		);
		Ledger_Seed::rows( $order, array( $rows[1] ), false ); // The counted leg keeps its closure stamp.
		$this->seed_completion( $order );
		Fiscal_Record_Writers::instance()->record_sale( $order );
		$records = ( new Fiscal_Record_Store() )->list(
			array(
				'type' => 'late_sale',
				'order_id' => $order->get_id(),
			)
		);
		$this->assertCount( 1, $records );
		$this->assertSame( array( $leg_b ), array_column( $records[0]['payload']['tender_rows'], 'id' ) );
		$this->assertSame( '20.0000', $records[0]['payload']['expected_delta']['cash'] );
	}

	/** Arrival clocks cannot turn counted legs into late sales. */
	public function test_sale_counted_by_the_closure_is_not_late_whatever_its_snapshot_clock(): void {
		$session = $this->closure_session();
		$order = $this->closure_ledger( $session );
		global $wpdb;
		$this->seed_completion( $order );
		Fiscal_Record_Writers::instance()->record_sale( $order );
		$store = new Fiscal_Record_Store();
		$sale = $store->find_sale( $order->get_id() );
		$closure = ( new \WCPOS\WooCommercePOS\Services\Closure_Store() )->create( $this->closure_fields( $session ) );
		// The sale record's arrival time is the clock the old rule compared; push it past the close.
		$wpdb->update( $store->table_name(), array( 'received_at_gmt' => gmdate( 'Y-m-d H:i:s', strtotime( $closure['received_at_gmt'] . ' UTC' ) + HOUR_IN_SECONDS ) ), array( 'id' => $sale['id'] ) );
		Fiscal_Record_Writers::instance()->record_sale( $order );
		$this->assertSame(
			array(),
			( new Fiscal_Record_Store() )->list(
				array(
					'type' => 'late_sale',
					'order_id' => $order->get_id(),
				)
			)
		);
	}

	/**
	 * A 10.00 card sale completed in a session, and its card row.
	 *
	 * @param array $session Session row.
	 * @return array{0: \WC_Order, 1: array}
	 */
	private function card_sale_in( array $session ): array {
		$order = $this->order();
		$order->set_total( '10.00' );
		$order->save();
		$row = Register_Sale::cash(
			$order,
			array(
				'method_id'   => 'pos_card',
				'amount'      => '10.00',
				'register_id' => $session['register_id'],
				'session_id'  => $session['id'],
			),
			array(
				'register_id' => $session['register_id'],
				'session_id'  => $session['id'],
			)
		);
		$this->assertIsArray( $row );
		$this->assertSame( 'completed', wc_get_order( $order->get_id() )->get_status() );
		return array( wc_get_order( $order->get_id() ), $row );
	}

	/**
	 * Correct a row to cash and answer the original, R- and R+ as stored.
	 *
	 * @param \WC_Order $order Order.
	 * @param string    $id    Row id.
	 * @return array{0: array, 1: array, 2: array}
	 */
	private function correct_to_cash( \WC_Order $order, string $id ): array {
		$plus = Ledger::instance()->correct( wc_get_order( $order->get_id() ), $id, 'pos_cash' );
		$this->assertIsArray( $plus );
		$rows  = Ledger::instance()->read( wc_get_order( $order->get_id() ) );
		$minus = current( array_filter( $rows, static fn( $row ) => $id === ( $row['reverses'] ?? null ) ) );
		$this->assertIsArray( $minus );
		return array( (array) Ledger::instance()->find( wc_get_order( $order->get_id() ), $id ), $minus, $plus );
	}

	/**
	 * The order's late_sale records.
	 *
	 * @param int $order_id Order ID.
	 */
	private function late_sales( int $order_id ): array {
		return ( new Fiscal_Record_Store() )->list(
			array(
				'type'     => 'late_sale',
				'order_id' => $order_id,
			)
		);
	}

	/** A correction after its session's closure writes one late_sale that moves the money between tenders. */
	public function test_correction_in_closed_session_writes_one_tender_correction_late_sale(): void {
		// Arrange.
		$session             = $this->closure_session();
		list( $order, $card ) = $this->card_sale_in( $session );
		$closure             = ( new Closure_Store() )->create( $this->closure_fields( $session ) );
		$sales               = $this->sales( $order->get_id() );
		$this->assertSame( array(), $this->late_sales( $order->get_id() ) );

		// Act.
		list( , $minus, $plus ) = $this->correct_to_cash( $order, $card['id'] );

		// Assert.
		$late = $this->late_sales( $order->get_id() );
		$this->assertCount( 1, $late );
		$this->assertSame( 'tender_correction', $late[0]['payload']['kind'] ?? null );
		$this->assertSame( array( $minus['id'], $plus['id'] ), array_column( $late[0]['payload']['tender_rows'], 'id' ) );
		$this->assertSame( '-10.0000', $late[0]['payload']['expected_delta']['card'] );
		$this->assertSame( '10.0000', $late[0]['payload']['expected_delta']['cash'] );
		$this->assertSame( $closure['id'], $late[0]['closure_id'] );
		$this->assertSame( $sales[0]['id'], $late[0]['corrects_record_id'] );
		$this->assertSame( Fiscal_Record_Store::digest_source_id( 'tender_correction:' . $plus['id'] ), $late[0]['source_id'] );
		$this->assertSame( $sales, $this->sales( $order->get_id() ) );
	}

	/** Running the correction writer again writes nothing twice. */
	public function test_correction_handled_twice_writes_one_late_sale(): void {
		// Arrange.
		$session             = $this->closure_session();
		list( $order, $card ) = $this->card_sale_in( $session );
		( new Closure_Store() )->create( $this->closure_fields( $session ) );
		list( $original, $minus, $plus ) = $this->correct_to_cash( $order, $card['id'] );
		$this->assertCount( 1, $this->late_sales( $order->get_id() ) );

		// Act.
		Fiscal_Record_Writers::instance()->handle_correction( wc_get_order( $order->get_id() ), $original, $minus, $plus );

		// Assert.
		$this->assertCount( 1, $this->late_sales( $order->get_id() ) );
	}

	/** A correction in a session still open is left to the close. */
	public function test_correction_in_open_session_writes_no_late_sale(): void {
		// Arrange.
		$session             = $this->closure_session( null, 'open' );
		list( $order, $card ) = $this->card_sale_in( $session );

		// Act.
		$this->correct_to_cash( $order, $card['id'] );

		// Assert.
		$this->assertSame( array(), $this->late_sales( $order->get_id() ) );
	}

	/** The closure reads a correction's late_sale as a tender move: no sales, no refunds. */
	public function test_correction_late_sale_corrections_for_closure_nets_sales_and_refunds_to_zero(): void {
		// Arrange.
		$session             = $this->closure_session();
		list( $order, $card ) = $this->card_sale_in( $session );
		$closure             = ( new Closure_Store() )->create( $this->closure_fields( $session ) );
		$this->correct_to_cash( $order, $card['id'] );

		// Act.
		$corrections = array_values( array_filter( ( new Closure_Store() )->corrections_for( $closure['id'] ), static fn( $row ) => 'late_sale' === $row['type'] ) );

		// Assert.
		$this->assertCount( 1, $corrections );
		$figures = $corrections[0]['figures'];
		$this->assertSame( '-10.0000', $figures['expected_delta']['card'] );
		$this->assertSame( '10.0000', $figures['expected_delta']['cash'] );
		$this->assertSame( '0.0000', $figures['sales_delta'] );
		$this->assertSame( '0.0000', $figures['refunds_delta'] );
	}

	/** A correction a close's register lock turns away is retried, and the retry writes the record. */
	public function test_correction_while_register_is_held_schedules_retry_that_writes_the_late_sale(): void {
		// Arrange.
		$session             = $this->closure_session();
		list( $order, $card ) = $this->card_sale_in( $session );
		( new Closure_Store() )->create( $this->closure_fields( $session ) );
		$name      = 'wcpos_register_' . strtolower( $session['register_id'] );
		$rewrite   = static fn( $sql ) => str_replace( "GET_LOCK( '" . $name . "', 10 )", "GET_LOCK( '" . $name . "', 0 )", $sql );
		$contender = new \wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		$plus      = null;

		// Act: another connection holds the register; the writer's wait becomes none.
		try {
			$this->assertSame( '1', (string) $contender->get_var( $contender->prepare( 'SELECT GET_LOCK(%s, 0)', $name ) ) );
			add_filter( 'query', $rewrite );
			try {
				list( , , $plus ) = $this->correct_to_cash( $order, $card['id'] );
			} finally {
				remove_filter( 'query', $rewrite );
			}
		} finally {
			$contender->get_var( $contender->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) );
			$contender->close();
		}

		// Assert: nothing written, the retry scheduled.
		$retry = array( $order->get_id(), $plus['id'], 2 );
		$this->assertSame( array(), $this->late_sales( $order->get_id() ) );
		$this->assertNotFalse( wp_next_scheduled( 'wcpos_fiscal_correction_retry', $retry ) );

		// Act: the retry runs once the register is free.
		Fiscal_Record_Writers::instance()->retry_correction( ...$retry );

		// Assert.
		$late = $this->late_sales( $order->get_id() );
		$this->assertCount( 1, $late );
		$this->assertSame( 'tender_correction', $late[0]['payload']['kind'] ?? null );
		wp_clear_scheduled_hook( 'wcpos_fiscal_correction_retry', $retry );
	}

	/**
	 * Run $work while another connection holds the session's register; the writer's wait becomes none.
	 *
	 * @param array    $session Session row.
	 * @param callable $work    Work.
	 */
	private function with_register_held( array $session, callable $work ): void {
		$name      = 'wcpos_register_' . strtolower( $session['register_id'] );
		$rewrite   = static fn( $sql ) => str_replace( "GET_LOCK( '" . $name . "', 10 )", "GET_LOCK( '" . $name . "', 0 )", $sql );
		$contender = new \wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		try {
			$this->assertSame( '1', (string) $contender->get_var( $contender->prepare( 'SELECT GET_LOCK(%s, 0)', $name ) ) );
			add_filter( 'query', $rewrite );
			$work();
		} finally {
			remove_filter( 'query', $rewrite );
			$contender->get_var( $contender->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) );
			$contender->close();
		}
	}

	/**
	 * A card sale in a closed session, corrected to cash while its register is held; its first cron retry cleared.
	 *
	 * @param bool $sale_insert_fails Whether the sale's own record insert fails too, so its document is parked.
	 * @return array{0: \WC_Order, 1: array, 2: array} The order, R+ and the session.
	 */
	private function correction_turned_away( bool $sale_insert_fails = false ): array {
		$session = $this->closure_session();
		$order   = null;
		$card    = null;
		$sale    = function () use ( $session, &$order, &$card ): void {
			list( $order, $card ) = $this->card_sale_in( $session );
		};
		$sale_insert_fails ? $this->with_sale_inserts_failing( $sale ) : $sale();
		( new Closure_Store() )->create( $this->closure_fields( $session ) );
		$plus = null;
		$this->with_register_held(
			$session,
			function () use ( $order, $card, &$plus ): void {
				list( , , $plus ) = $this->correct_to_cash( $order, $card['id'] );
			}
		);
		wp_clear_scheduled_hook( 'wcpos_fiscal_correction_retry', array( $order->get_id(), $plus['id'], 2 ) );
		return array( wc_get_order( $order->get_id() ), $plus, $session );
	}

	/**
	 * The tender correction's parked entry on the order, or null.
	 *
	 * @param int   $order_id Order ID.
	 * @param array $plus     R+.
	 */
	private function parked_correction( int $order_id, array $plus ): ?array {
		return $this->parked( $order_id )[ 'tender_correction:' . strtolower( $plus['id'] ) ] ?? null;
	}

	/**
	 * The order's late_sale records for one tender correction.
	 *
	 * @param int   $order_id Order ID.
	 * @param array $plus     R+.
	 */
	private function correction_late_sales( int $order_id, array $plus ): array {
		$source = Fiscal_Record_Store::digest_source_id( 'tender_correction:' . $plus['id'] );
		return array_values( array_filter( $this->late_sales( $order_id ), static fn( $record ) => $source === $record['source_id'] ) );
	}

	/** A correction the register lock turns away parks its entry for the sweep (#2686 Q4). */
	public function test_correction_turned_away_by_a_held_register_parks_its_entry(): void {
		// Arrange and act: the correction lands while a close holds the register.
		list( $order, $plus, $session ) = $this->correction_turned_away();

		// Assert.
		$expected = array(
			'kind'       => 'tender_correction',
			'plus_id'    => $plus['id'],
			'session_id' => strtolower( $session['id'] ),
		);
		$this->assertSame( $expected, $this->parked_correction( $order->get_id(), $plus ) );
		$this->assertSame( array(), $this->late_sales( $order->get_id() ) );
	}

	/** The last retry of a turned-away correction leaves a stamped entry, one note and one failure signal. */
	public function test_correction_final_retry_with_the_register_held_leaves_a_findable_marker(): void {
		// Arrange.
		list( $order, $plus, $session ) = $this->correction_turned_away();
		$max     = ( new \ReflectionClassConstant( Fiscal_Record_Writers::class, 'LATE_RETRY_MAX_ATTEMPTS' ) )->getValue();
		$failed  = array();
		$observe = static function ( $type, $failed_order, $context ) use ( &$failed ): void {
			$failed[] = array( $type, $failed_order->get_id(), $context );
		};
		add_action( 'wcpos_fiscal_record_failed', $observe, 10, 3 );

		// Act.
		try {
			$this->with_register_held(
				$session,
				static function () use ( $order, $plus, $max ): void {
					Fiscal_Record_Writers::instance()->retry_correction( $order->get_id(), $plus['id'], $max );
				}
			);
		} finally {
			remove_action( 'wcpos_fiscal_record_failed', $observe, 10 );
		}

		// Assert.
		$this->assertArrayHasKey( 'attempted_at', (array) $this->parked_correction( $order->get_id(), $plus ) );
		$notes = wp_list_pluck( wc_get_order_notes( array( 'order_id' => $order->get_id() ) ), 'content' );
		$this->assertCount( 1, array_filter( $notes, static fn( $note ) => false !== strpos( $note, 'tender correction record could not be written' ) ) );
		$source = Fiscal_Record_Store::digest_source_id( 'tender_correction:' . $plus['id'] );
		$this->assertSame( array( array( 'late_sale', $order->get_id(), array( 'source_id' => $source ) ) ), $failed );
		$this->assertFalse( wp_next_scheduled( 'wcpos_fiscal_correction_retry', array( $order->get_id(), $plus['id'], $max + 1 ) ) );
		$this->assertSame( array(), $this->late_sales( $order->get_id() ) );
	}

	/** The last retry's refused insert leaves a stamped entry and only write()'s own note and failure signal. */
	public function test_correction_final_retry_with_the_insert_refused_notes_once_and_stays_parked(): void {
		// Arrange.
		list( $order, $plus ) = $this->correction_turned_away();
		$max                  = ( new \ReflectionClassConstant( Fiscal_Record_Writers::class, 'LATE_RETRY_MAX_ATTEMPTS' ) )->getValue();
		$stuck                = static fn( $value, $old ) => $old;
		$failed               = array();
		$observe              = static function ( $type, $failed_order, $fields ) use ( &$failed ): void {
			$failed[] = array( $type, $failed_order->get_id(), $fields['source_id'] ?? null, $fields['payload']['kind'] ?? null );
		};
		add_filter( 'pre_update_option_wcpos_fiscal_sequence_late_sale', $stuck, 10, 2 );
		add_action( 'wcpos_fiscal_record_failed', $observe, 10, 3 );

		// Act.
		try {
			Fiscal_Record_Writers::instance()->retry_correction( $order->get_id(), $plus['id'], $max );
		} finally {
			remove_filter( 'pre_update_option_wcpos_fiscal_sequence_late_sale', $stuck, 10 );
			remove_action( 'wcpos_fiscal_record_failed', $observe, 10 );
		}

		// Assert.
		$notes  = wp_list_pluck( wc_get_order_notes( array( 'order_id' => $order->get_id() ) ), 'content' );
		$source = Fiscal_Record_Store::digest_source_id( 'tender_correction:' . $plus['id'] );
		$this->assertCount( 1, array_filter( $notes, static fn( $note ) => false !== strpos( $note, 'could not be written' ) ) );
		$this->assertSame( array( array( 'late_sale', $order->get_id(), $source, 'tender_correction' ) ), $failed );
		$this->assertArrayHasKey( 'attempted_at', (array) $this->parked_correction( $order->get_id(), $plus ) );
		$this->assertFalse( wp_next_scheduled( 'wcpos_fiscal_correction_retry', array( $order->get_id(), $plus['id'], $max + 1 ) ) );
	}

	/** A last retry after the sweep already wrote the correction's late_sale adds no note and signals no failure. */
	public function test_correction_final_retry_after_the_sweep_wrote_it_adds_no_note_and_no_signal(): void {
		// Arrange: the sweep writes the turned-away correction.
		list( $order, $plus, $session ) = $this->correction_turned_away();
		Fiscal_Record_Writers::instance()->retry( wc_get_order( $order->get_id() ) );
		$this->assertCount( 1, $this->correction_late_sales( $order->get_id(), $plus ) );
		$max     = ( new \ReflectionClassConstant( Fiscal_Record_Writers::class, 'LATE_RETRY_MAX_ATTEMPTS' ) )->getValue();
		$signals = 0;
		$observe = static function () use ( &$signals ): void {
			++$signals;
		};
		add_action( 'wcpos_fiscal_record_failed', $observe );

		// Act: the last cron retry runs while a close holds the register.
		try {
			$this->with_register_held(
				$session,
				static function () use ( $order, $plus, $max ): void {
					Fiscal_Record_Writers::instance()->retry_correction( $order->get_id(), $plus['id'], $max );
				}
			);
		} finally {
			remove_action( 'wcpos_fiscal_record_failed', $observe );
		}

		// Assert.
		$notes = wp_list_pluck( wc_get_order_notes( array( 'order_id' => $order->get_id() ) ), 'content' );
		$this->assertSame( array(), array_values( array_filter( $notes, static fn( $note ) => false !== strpos( $note, 'could not be written' ) ) ) );
		$this->assertSame( 0, $signals );
		$this->assertCount( 1, $this->correction_late_sales( $order->get_id(), $plus ) );
	}

	/** The sweep writes a parked correction's late_sale once and drops the entry. */
	public function test_correction_sweep_writes_a_parked_correction_once_and_unparks_it(): void {
		// Arrange.
		list( $order, $plus ) = $this->correction_turned_away();

		// Act: the sweep's candidates, then its retry of the order.
		$owed = Fiscal_Record_Writers::orders_owed_a_sale( 100, 0 );
		Fiscal_Record_Writers::instance()->retry( wc_get_order( $order->get_id() ) );

		// Assert.
		$this->assertContains( $order->get_id(), $owed );
		$this->assertCount( 1, $this->correction_late_sales( $order->get_id(), $plus ) );
		$fresh = wc_get_order( $order->get_id() );
		$this->assertNotContains( Fiscal_Record_Writers::PENDING_META_KEY, wp_list_pluck( $fresh->get_data_store()->read_meta( $fresh ), 'meta_key' ) );
	}

	/** A closed-session correction whose late_sale never ran, with nothing parked, is written once by the sweep. */
	public function test_correction_sweep_without_a_park_writes_the_missing_late_sale_once(): void {
		// Arrange: the writer is not listening. The sweep is called directly here; a correction that was never
		// parked is reached only when the sweep visits the order for another reason.
		$session              = $this->closure_session();
		list( $order, $card ) = $this->card_sale_in( $session );
		( new Closure_Store() )->create( $this->closure_fields( $session ) );
		$writers = Fiscal_Record_Writers::instance();
		remove_action( 'wcpos_payment_corrected', array( $writers, 'handle_correction' ), 10 );
		try {
			list( , , $plus ) = $this->correct_to_cash( $order, $card['id'] );
		} finally {
			add_action( 'wcpos_payment_corrected', array( $writers, 'handle_correction' ), 10, 4 );
		}
		$this->assertSame( array(), $this->late_sales( $order->get_id() ) );

		// Act: two sweeps.
		$writers->retry( wc_get_order( $order->get_id() ) );
		$first = count( $this->correction_late_sales( $order->get_id(), $plus ) );
		$writers->retry( wc_get_order( $order->get_id() ) );

		// Assert.
		$this->assertSame( 1, $first );
		$this->assertCount( 1, $this->late_sales( $order->get_id() ) );
		$this->assertSame( array(), $this->parked( $order->get_id() ) );
	}

	/** The sweep writes nothing for a correction in a session still open, and parks nothing. */
	public function test_correction_sweep_in_an_open_session_writes_nothing_and_parks_nothing(): void {
		// Arrange.
		$session              = $this->closure_session( null, 'open' );
		list( $order, $card ) = $this->card_sale_in( $session );
		$this->correct_to_cash( $order, $card['id'] );

		// Act.
		Fiscal_Record_Writers::instance()->retry( wc_get_order( $order->get_id() ) );

		// Assert.
		$this->assertSame( array(), $this->late_sales( $order->get_id() ) );
		$this->assertSame( array(), $this->parked( $order->get_id() ) );
	}

	/** A parked sale document beside a parked correction: the sweep inserts the sale, carries each leg once and empties the map. */
	public function test_correction_sweep_beside_a_parked_sale_document_inserts_the_sale_carries_each_leg_once_and_empties_the_map(): void {
		// Arrange.
		list( $order, $plus ) = $this->correction_turned_away( true );
		$this->assertCount( 2, $this->parked( $order->get_id() ) );
		$this->assertSame( array(), $this->sales( $order->get_id() ) );
		$minus = current( array_filter( Ledger::instance()->read( $order ), static fn( $row ) => $plus['corrects'] === ( $row['reverses'] ?? null ) ) );

		// Act.
		Fiscal_Record_Writers::instance()->retry( wc_get_order( $order->get_id() ) );

		// Assert: across every late_sale on the order, R- and R+ are each carried exactly once.
		$legs = array();
		foreach ( $this->late_sales( $order->get_id() ) as $record ) {
			$legs = array_merge( $legs, array_column( (array) ( $record['payload']['tender_rows'] ?? array() ), 'id' ) );
		}
		$carried = array_count_values( $legs );
		$this->assertCount( 1, $this->sales( $order->get_id() ) );
		$this->assertSame( 1, $carried[ $minus['id'] ] ?? 0 );
		$this->assertSame( 1, $carried[ $plus['id'] ] ?? 0 );
		$this->assertSame( array(), $this->parked( $order->get_id() ) );
	}

	/** A sweep whose late_sale insert fails keeps the correction parked, quietly; the next sweep writes it once. */
	public function test_correction_sweep_when_the_late_sale_insert_fails_keeps_the_entry_parked(): void {
		// Arrange.
		list( $order, $plus ) = $this->correction_turned_away();
		$writers              = Fiscal_Record_Writers::instance();
		$stuck                = static fn( $value, $old ) => $old;
		$failed_notes         = fn() => count( array_filter( wp_list_pluck( wc_get_order_notes( array( 'order_id' => $order->get_id() ) ), 'content' ), static fn( $note ) => false !== strpos( $note, 'could not be written' ) ) );
		$notes_before         = $failed_notes();
		$signals              = 0;
		$observe              = static function () use ( &$signals ): void {
			++$signals;
		};

		// Act: two sweeps while the late_sale sequence cannot advance.
		add_filter( 'pre_update_option_wcpos_fiscal_sequence_late_sale', $stuck, 10, 2 );
		add_action( 'wcpos_fiscal_record_failed', $observe );
		try {
			$writers->retry( wc_get_order( $order->get_id() ) );
			$writers->retry( wc_get_order( $order->get_id() ) );
		} finally {
			remove_filter( 'pre_update_option_wcpos_fiscal_sequence_late_sale', $stuck, 10 );
			remove_action( 'wcpos_fiscal_record_failed', $observe );
		}
		$notes_after = $failed_notes();
		$parked = $this->parked_correction( $order->get_id(), $plus );
		$failed = $this->late_sales( $order->get_id() );
		$writers->retry( wc_get_order( $order->get_id() ) );

		// Assert: the failing sweeps neither noted the order nor signalled a failure.
		$this->assertSame( $notes_before, $notes_after );
		$this->assertSame( 0, $signals );
		$this->assertArrayHasKey( 'attempted_at', (array) $parked );
		$this->assertSame( array(), $failed );
		$this->assertCount( 1, $this->correction_late_sales( $order->get_id(), $plus ) );
		$this->assertSame( array(), $this->parked( $order->get_id() ) );
	}

	/** A correction whose sweep write throws stays parked and does not starve the order's next correction. */
	public function test_correction_sweep_when_one_correction_throws_still_writes_the_next(): void {
		// Arrange: two corrections on one order, both turned away by a held register.
		list( $order, $first, $session ) = $this->correction_turned_away();
		$second                          = null;
		$this->with_register_held(
			$session,
			function () use ( $order, $first, &$second ): void {
				$second = Ledger::instance()->correct( wc_get_order( $order->get_id() ), $first['id'], 'pos_card' );
			}
		);
		$this->assertIsArray( $second );
		wp_clear_scheduled_hook( 'wcpos_fiscal_correction_retry', array( $order->get_id(), $second['id'], 2 ) );
		$this->assertNotNull( $this->parked_correction( $order->get_id(), $second ) );
		$writers = Fiscal_Record_Writers::instance();
		$thrown  = false;
		$once    = static function ( $value ) use ( &$thrown ) {
			if ( ! $thrown ) {
				$thrown = true;
				throw new \LogicException( 'The first late_sale insert throws.' );
			}
			return $value;
		};

		// Act: one sweep whose first late_sale insert throws, then a clean one.
		add_filter( 'pre_update_option_wcpos_fiscal_sequence_late_sale', $once );
		try {
			$writers->retry( wc_get_order( $order->get_id() ) );
		} finally {
			remove_filter( 'pre_update_option_wcpos_fiscal_sequence_late_sale', $once );
		}
		$written = array( count( $this->correction_late_sales( $order->get_id(), $first ) ), count( $this->correction_late_sales( $order->get_id(), $second ) ) );
		$stamped = $this->parked_correction( $order->get_id(), $written[0] ? $second : $first );
		$writers->retry( wc_get_order( $order->get_id() ) );

		// Assert: the first sweep wrote one and kept the other parked; the second wrote the rest.
		$this->assertTrue( $thrown );
		$this->assertSame( 1, array_sum( $written ) );
		$this->assertArrayHasKey( 'attempted_at', (array) $stamped );
		$this->assertCount( 1, $this->correction_late_sales( $order->get_id(), $first ) );
		$this->assertCount( 1, $this->correction_late_sales( $order->get_id(), $second ) );
		$this->assertSame( array(), $this->parked( $order->get_id() ) );
	}

	/** The sweep drops a parked entry whose correction is no longer in the ledger, and writes nothing. */
	public function test_correction_sweep_unparks_an_entry_whose_correction_is_gone(): void {
		// Arrange: an entry in park_correction()'s shape for an R+ the ledger never held.
		$order   = $this->order();
		$plus_id = wp_generate_uuid4();
		$entry   = array(
			'kind'       => 'tender_correction',
			'plus_id'    => $plus_id,
			'session_id' => strtolower( (string) $order->get_meta( '_wcpos_session', true ) ),
		);
		$order->update_meta_data( Fiscal_Record_Writers::PENDING_META_KEY, wp_json_encode( array( 'tender_correction:' . $plus_id => $entry ) ) );
		$order->save();
		$this->assertCount( 1, $this->parked( $order->get_id() ) );

		// Act.
		Fiscal_Record_Writers::instance()->retry( wc_get_order( $order->get_id() ) );

		// Assert.
		$this->assertSame( array(), $this->parked( $order->get_id() ) );
		$this->assertSame( array(), $this->late_sales( $order->get_id() ) );
	}

	/** A deferred correction whose legs a later completion's late_sale carried writes nothing on its retry. */
	public function test_correction_legs_carried_by_a_later_completion_late_sale_are_not_written_again(): void {
		// Arrange: the correction's late check is deferred by a held register.
		$session             = $this->closure_session();
		list( $order, $card ) = $this->card_sale_in( $session );
		( new Closure_Store() )->create( $this->closure_fields( $session ) );
		$name      = 'wcpos_register_' . strtolower( $session['register_id'] );
		$rewrite   = static fn( $sql ) => str_replace( "GET_LOCK( '" . $name . "', 10 )", "GET_LOCK( '" . $name . "', 0 )", $sql );
		$contender = new \wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		$minus     = null;
		$plus      = null;
		try {
			$this->assertSame( '1', (string) $contender->get_var( $contender->prepare( 'SELECT GET_LOCK(%s, 0)', $name ) ) );
			add_filter( 'query', $rewrite );
			try {
				list( , $minus, $plus ) = $this->correct_to_cash( $order, $card['id'] );
			} finally {
				remove_filter( 'query', $rewrite );
			}
		} finally {
			$contender->get_var( $contender->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) );
			$contender->close();
		}
		$retry = array( $order->get_id(), $plus['id'], 2 );
		$this->assertSame( array(), $this->late_sales( $order->get_id() ) );
		$this->assertNotFalse( wp_next_scheduled( 'wcpos_fiscal_correction_retry', $retry ) );

		// The order is reopened and completed again in the same, closed session: its late_sale carries both legs.
		Register_Sale::complete(
			$this->reopen( $order ),
			array(
				'register_id' => $session['register_id'],
				'session_id'  => $session['id'],
			)
		);
		$late = $this->late_sales( $order->get_id() );
		$this->assertCount( 1, $late );
		$this->assertNotSame( 'tender_correction', $late[0]['payload']['kind'] ?? null );
		$this->assertEqualsCanonicalizing( array( $minus['id'], $plus['id'] ), array_column( $late[0]['payload']['tender_rows'], 'id' ) );

		// Act.
		Fiscal_Record_Writers::instance()->retry_correction( ...$retry );

		// Assert: no tender_correction late_sale, and the move is counted once.
		$late = $this->late_sales( $order->get_id() );
		$this->assertSame( array(), array_filter( $late, static fn( $record ) => 'tender_correction' === ( $record['payload']['kind'] ?? null ) ) );
		$totals = array(
			'card' => 0.0,
			'cash' => 0.0,
		);
		foreach ( $late as $record ) {
			foreach ( array_keys( $totals ) as $key ) {
				$totals[ $key ] += (float) ( $record['payload']['expected_delta'][ $key ] ?? 0 );
			}
		}
		$this->assertSame( '-10.0000', sprintf( '%.4f', $totals['card'] ) );
		$this->assertSame( '10.0000', sprintf( '%.4f', $totals['cash'] ) );
		wp_clear_scheduled_hook( 'wcpos_fiscal_correction_retry', $retry );
	}

	/** A correction whose late_sale insert fails is retried, and the retry writes the record. */
	public function test_correction_insert_failure_schedules_retry_that_writes_the_late_sale(): void {
		// Arrange.
		$session             = $this->closure_session();
		list( $order, $card ) = $this->card_sale_in( $session );
		( new Closure_Store() )->create( $this->closure_fields( $session ) );
		$stuck = static fn( $value, $old ) => $old;
		$plus  = null;

		// Act: the late_sale sequence cannot advance, so the insert fails.
		add_filter( 'pre_update_option_wcpos_fiscal_sequence_late_sale', $stuck, 10, 2 );
		try {
			list( , , $plus ) = $this->correct_to_cash( $order, $card['id'] );
		} finally {
			remove_filter( 'pre_update_option_wcpos_fiscal_sequence_late_sale', $stuck, 10 );
		}

		// Assert: nothing written, the retry scheduled.
		$retry = array( $order->get_id(), $plus['id'], 2 );
		$this->assertSame( array(), $this->late_sales( $order->get_id() ) );
		$this->assertNotFalse( wp_next_scheduled( 'wcpos_fiscal_correction_retry', $retry ) );

		// Act: the retry runs once inserts work again.
		Fiscal_Record_Writers::instance()->retry_correction( ...$retry );

		// Assert.
		$late = $this->late_sales( $order->get_id() );
		$this->assertCount( 1, $late );
		$this->assertSame( 'tender_correction', $late[0]['payload']['kind'] ?? null );
		wp_clear_scheduled_hook( 'wcpos_fiscal_correction_retry', $retry );
	}

	/** A returned line in a net-positive sale keeps its signed quantity and unit price in the sale snapshot. */
	public function test_sale_record_snapshot_keeps_returned_line_signed_quantity(): void {
		// Arrange: 2 sold at 10.00 and 1 returned at 10.00, order total 10.00.
		$order = $this->order();
		$sold = new \WC_Order_Item_Product();
		$sold->set_name( 'Sold item' );
		$sold->set_quantity( 2 );
		$sold->set_subtotal( 20 );
		$sold->set_total( 20 );
		$order->add_item( $sold );
		$returned = new \WC_Order_Item_Product();
		$returned->set_name( 'Returned item' );
		$returned->set_quantity( -1 );
		$returned->set_subtotal( -10 );
		$returned->set_total( -10 );
		$order->add_item( $returned );
		$order->calculate_totals( false );
		$order->save();

		// Act.
		$this->pay( $order );

		// Assert.
		$lines = $this->sales( $order->get_id() )[0]['payload']['lines'];
		$this->assertEqualsWithDelta( 2.0, $lines[0]['qty'], 0.001 );
		$this->assertEqualsWithDelta( -1.0, $lines[1]['qty'], 0.001 );
		$this->assertEqualsWithDelta( 10.0, $lines[1]['unit_price_incl'], 0.001 );
	}
}
