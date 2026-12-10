<?php
/**
 * Refunds returned across legs: Ledger::refund_legs() and Order_Lock::with_fresh_order().
 *
 * @package WCPOS\WooCommercePOS\Tests\Payments\Contract
 */

namespace WCPOS\WooCommercePOS\Tests\Payments\Contract;

use WCPOS\WooCommercePOS\Payments\Contract\Capture_Mode_Registry;
use WCPOS\WooCommercePOS\Payments\Contract\Ledger;
use WCPOS\WooCommercePOS\Payments\Contract\Manual_Handler;
use WCPOS\WooCommercePOS\Payments\Contract\Order_Lock;
use WCPOS\WooCommercePOS\Tests\Helpers\Ledger_Seed;

/** Refunds returned across legs. */
class Test_Ledger_Refund_Legs extends \WP_UnitTestCase {
	/** Register the pending provider fixture. */
	public function setUp(): void {
		parent::setUp();
		Capture_Mode_Registry::instance()->register( 'refund_legs_pending', Refund_Legs_Pending_Handler::class );
		Refund_Legs_Pending_Handler::$recorded = null;
	}

	/** Another request holds the order lock: nothing is returned and the caller is told to retry. */
	public function test_refund_legs_another_request_holds_the_order_lock_answers_locked_and_returns_nothing(): void {
		// Arrange: the shared instance re-enters its own lock, so hold it from a second one.
		list( $order, $rows ) = $this->order_with_rows( 1 );
		$refund = $this->refund_of( $order, '5.00' );
		$other  = new Order_Lock();
		$this->assertTrue( $other->acquire( $order->get_id() ) );
		try {
			// Act.
			$result = Ledger::instance()->refund_legs( $order, $refund->get_id(), array( $this->leg( $rows[0], '5.00' ) ) );
		} finally {
			$other->release( $order->get_id() );
		}

		// Assert.
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'wcpos_payment_locked', $result->get_error_code() );
		$this->assertSame( 409, $result->get_error_data()['status'] );
		$this->assertSame( array(), $this->stored_refunds( $order, $rows[0] ) );
	}

	/** The caller's order object predates the rows: the legs run against the ledger as stored now. */
	public function test_refund_legs_order_object_predates_the_rows_returns_against_a_fresh_read(): void {
		// Arrange: the caller's order object was loaded before another writer stored the rows.
		$order = $this->create_pos_order();
		$stale = wc_get_order( $order->get_id() );
		list( , $rows ) = $this->order_with_rows( 1, $order );
		$refund = $this->refund_of( $order, '5.00' );

		// Act.
		$result = Ledger::instance()->refund_legs( $stale, $refund->get_id(), array( $this->leg( $rows[0], '5.00' ) ) );

		// Assert.
		$this->assertIsArray( $result );
		$this->assertCount( 1, $result['returned'] );
		$this->assertSame( '5.00', Ledger::instance()->find( wc_get_order( $order->get_id() ), $rows[0]['id'] )['refunded_amount'] );
	}

	/** The first leg is refused: nothing moved, so its error is the answer and no later leg is tried. */
	public function test_refund_legs_first_leg_refused_answers_its_error_and_attempts_no_other_leg(): void {
		// Arrange: the first leg asks more than its row holds.
		list( $order, $rows ) = $this->order_with_rows( 2 );
		$refund = $this->refund_of( $order, '30.00' );

		// Act.
		$result = Ledger::instance()->refund_legs( $order, $refund->get_id(), array( $this->leg( $rows[0], '25.00' ), $this->leg( $rows[1], '5.00' ) ) );

		// Assert.
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'wcpos_refund_not_allocatable', $result->get_error_code() );
		$this->assertSame( array(), $this->stored_refunds( $order, $rows[0] ) );
		$this->assertSame( array(), $this->stored_refunds( $order, $rows[1] ) );
	}

	/** A later leg is refused: the returned leg stands, the refused leg fails and every later leg is skipped. */
	public function test_refund_legs_middle_leg_refused_keeps_the_returned_leg_and_lists_failed_and_skipped(): void {
		// Arrange: the middle leg asks more than its row holds.
		list( $order, $rows ) = $this->order_with_rows( 3 );
		$refund = $this->refund_of( $order, '40.00' );
		$first  = $this->leg( $rows[0], '10.00' );
		$middle = $this->leg( $rows[1], '25.00' );
		$last   = $this->leg( $rows[2], '5.00' );

		// Act.
		$result = Ledger::instance()->refund_legs( $order, $refund->get_id(), array( $first, $middle, $last ) );

		// Assert.
		$this->assertSame(
			array(
				'returned' => array(
					$first + array(
						'status'          => 'succeeded',
						'provider_ref'    => null,
						'recorded_amount' => '10.00',
					),
				),
				'failed'   => $middle + array( 'error' => 'Refund amount cannot be allocated to this payment.' ),
				'skipped'  => array( $last ),
			),
			$result
		);
		$this->assertSame( '10.00', Ledger::instance()->find( wc_get_order( $order->get_id() ), $rows[0]['id'] )['refunded_amount'] );
		$this->assertSame( array(), $this->stored_refunds( $order, $rows[1] ) );
		$this->assertSame( array(), $this->stored_refunds( $order, $rows[2] ) );
	}

	/** A leg's extra keys reach its outcome, beside the stored allocation's status and reference. */
	public function test_refund_legs_extra_leg_keys_pass_through_with_the_allocations_status_and_reference(): void {
		// Arrange: a provider that answers pending with its own reference.
		list( $order, $rows ) = $this->order_with_rows( 1, null, 'refund_legs_pending' );
		$refund = $this->refund_of( $order, '5.00' );
		$leg    = $this->leg( $rows[0], '5.00' ) + array(
			'method_id' => 'pos_cash',
			'via'       => 'provider',
		);

		// Act.
		$result = Ledger::instance()->refund_legs( $order, $refund->get_id(), array( 'keyed' => $leg ) );

		// Assert.
		$this->assertSame(
			array(
				'returned' => array(
					$leg + array(
						'status'          => 'pending',
						'provider_ref'    => 're_legs_1',
						'recorded_amount' => '5.00',
					),
				),
				'failed'   => null,
				'skipped'  => array(),
			),
			$result
		);
	}

	/** A handler that records less than was asked: the leg keeps the asked `amount` and reports what was recorded. */
	public function test_refund_legs_handler_records_a_different_amount_reports_it_beside_the_requested_one(): void {
		// Arrange: the provider returns 4.00 of the 5.00 asked.
		list( $order, $rows ) = $this->order_with_rows( 1, null, 'refund_legs_pending' );
		$refund = $this->refund_of( $order, '5.00' );
		Refund_Legs_Pending_Handler::$recorded = '4.00';

		// Act.
		$result = Ledger::instance()->refund_legs( $order, $refund->get_id(), array( $this->leg( $rows[0], '5.00' ) ) );

		// Assert.
		$this->assertSame( '5.00', $result['returned'][0]['amount'] );
		$this->assertSame( '4.00', $result['returned'][0]['recorded_amount'] );
	}

	/** Called inside the caller's own with_fresh_order(), the lock re-enters and is released after. */
	public function test_refund_legs_nested_in_the_callers_fresh_order_reenters_and_releases_the_lock(): void {
		// Arrange: a caller that selects legs under the lock, then returns them (Pro's order-pay refund).
		list( $order, $rows ) = $this->order_with_rows( 1 );
		$refund = $this->refund_of( $order, '5.00' );
		$lock   = Order_Lock::instance();

		// Act.
		$result = $lock->with_fresh_order(
			$order,
			function ( \WC_Order $fresh ) use ( $rows, $refund ) {
				return Ledger::instance()->refund_legs( $fresh, $refund->get_id(), array( $this->leg( $rows[0], '5.00' ) ) );
			}
		);

		// Assert.
		$this->assertIsArray( $result );
		$this->assertCount( 1, $result['returned'] );
		$other = new Order_Lock();
		$this->assertTrue( $other->acquire( $order->get_id() ) );
		$other->release( $order->get_id() );
	}

	/**
	 * An open POS order holding captured 20.00 rows, staged without projecting the sale.
	 *
	 * @param int            $count        Rows.
	 * @param \WC_Order|null $order        Order to seed; a new one when null.
	 * @param string         $capture_mode Capture mode of each row.
	 * @return array{0: \WC_Order, 1: array}
	 */
	private function order_with_rows( int $count, ?\WC_Order $order = null, string $capture_mode = 'manual' ): array {
		$order = $order ?? $this->create_pos_order();
		$rows  = array();
		for ( $i = 0; $i < $count; ++$i ) {
			$rows[] = array(
				'id'           => wp_generate_uuid4(),
				'method_id'    => 'pos_cash',
				'amount'       => '20.00',
				'status'       => 'captured',
				'kind'         => 'cash',
				'capture_mode' => $capture_mode,
			);
		}
		Ledger_Seed::rows( $order->get_id(), $rows, false );
		return array( wc_get_order( $order->get_id() ), $rows );
	}

	/** An open POS order of 60.00. */
	private function create_pos_order(): \WC_Order {
		$order = wc_create_order();
		$order->set_created_via( 'woocommerce-pos' );
		$order->set_status( 'pos-open' );
		$order->set_total( '60.00' );
		$order->save();
		return $order;
	}

	/**
	 * A saved WooCommerce refund on the order, with no gateway call.
	 *
	 * @param \WC_Order $order  Parent order.
	 * @param string    $amount Refund amount.
	 */
	private function refund_of( \WC_Order $order, string $amount ): \WC_Order_Refund {
		$refund = new \WC_Order_Refund();
		$refund->set_parent_id( $order->get_id() );
		$refund->set_amount( $amount );
		$refund->save();
		return $refund;
	}

	/**
	 * A leg returning $amount from the row.
	 *
	 * @param array  $row    Payment row.
	 * @param string $amount Amount.
	 */
	private function leg( array $row, string $amount ): array {
		return array(
			'payment_id' => $row['id'],
			'amount'     => $amount,
		);
	}

	/**
	 * The row's refund allocations, read from storage.
	 *
	 * @param \WC_Order $order Order.
	 * @param array     $row   Payment row.
	 */
	private function stored_refunds( \WC_Order $order, array $row ): array {
		return Ledger::instance()->find( wc_get_order( $order->get_id() ), $row['id'] )['refunds'];
	}
}

// phpcs:disable Generic.Files.OneObjectStructurePerFile.MultipleFound -- The fixture stays with its tests.
/** A provider that accepts every refund as pending, with its own reference. */
class Refund_Legs_Pending_Handler extends Manual_Handler {
	/**
	 * The amount recorded instead of the one asked; null records the asked amount.
	 *
	 * @var string|null
	 */
	public static $recorded = null;

	/**
	 * Answer pending.
	 *
	 * @param array  $row       Payment row.
	 * @param int    $refund_id Refund id.
	 * @param string $amount    Amount.
	 */
	public function refund( array $row, int $refund_id, string $amount ) {
		$row['refunds'][] = array(
			'id'           => $refund_id,
			'amount'       => self::$recorded ?? $amount,
			'status'       => 'pending',
			'provider_ref' => 're_legs_1',
		);
		return $row;
	}
}
// phpcs:enable Generic.Files.OneObjectStructurePerFile.MultipleFound
