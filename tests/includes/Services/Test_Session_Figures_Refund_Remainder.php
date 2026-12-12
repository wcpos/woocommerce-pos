<?php
/**
 * Where a session refund's unallocated remainder is booked.
 *
 * @package WCPOS\WooCommercePOS\Tests\Services
 */

namespace WCPOS\WooCommercePOS\Tests\Services;

use WCPOS\WooCommercePOS\Payments\Contract\Ledger;
use WCPOS\WooCommercePOS\Payments\Contract\Money;
use WCPOS\WooCommercePOS\Services\Order_Meta_Store;
use WCPOS\WooCommercePOS\Services\Session_Figures;
use WCPOS\WooCommercePOS\Tests\API\WCPOS_REST_Unit_Test_Case;
use WCPOS\WooCommercePOS\Tests\Helpers\Ledger_Seed;

/** The remainder follows the refund's destination and the order's payment method, and cash otherwise. */
class Test_Session_Figures_Refund_Remainder extends WCPOS_REST_Unit_Test_Case {
	use Closure_Test_Fixture;

	/** Each ledger method's kind. */
	private const KINDS = array(
		'pos_cash' => 'cash',
		'pos_card' => 'card',
	);

	/**
	 * The drawer and per-method refunds of one refund, by its destination, order method and allocations.
	 *
	 * @dataProvider remainder_cells
	 *
	 * @param string      $method      The order's payment method.
	 * @param array       $ledger      Captured ledger rows, method => amount, in ledger order.
	 * @param string|null $destination The refund's destination meta, null when it has none.
	 * @param string      $refund      Refund amount.
	 * @param array       $allocations Allocations, method => amount, or method => array( amount, status ).
	 * @param string      $drawer      Cash the drawer is short of its float of 100.
	 * @param array       $per_method  Non-zero refunds by payment_methods() key.
	 */
	public function test_refund_remainder_follows_destination_and_order_method( string $method, array $ledger, ?string $destination, string $refund, array $allocations, string $drawer, array $per_method ): void {
		// Arrange.
		$session = $this->closure_session( null, 'open' );
		$order   = new \WC_Order();
		$order->set_created_via( 'woocommerce-pos' );
		$order->set_payment_method( $method );
		$order->set_total( '50' );
		$order->save();
		$rows = array();
		// The sale belongs to another session, so only the refund counts in this one.
		$sale_session = wp_generate_uuid4();
		foreach ( $ledger as $row_method => $amount ) {
			$rows[ $row_method ] = array(
				'id'         => wp_generate_uuid4(),
				'method_id'  => $row_method,
				'kind'       => self::KINDS[ $row_method ],
				'amount'     => $amount,
				'status'     => 'captured',
				'session_id' => $sale_session,
			);
		}
		if ( $rows ) {
			Ledger_Seed::rows( $order, array_values( $rows ), false );
		}

		$wc_refund = new \WC_Order_Refund();
		$wc_refund->set_parent_id( $order->get_id() );
		$wc_refund->set_amount( $refund );
		$wc_refund->update_meta_data( '_wcpos_session', $session['id'] );
		if ( null !== $destination ) {
			$wc_refund->update_meta_data( '_pos_refund_destination', $destination );
		}
		$wc_refund->save();
		foreach ( $allocations as $row_method => $allocation ) {
			list( $amount, $status ) = (array) $allocation + array( 1 => 'succeeded' );
			$rows[ $row_method ]['refunds'] = array(
				array(
					'id'     => $wc_refund->get_id(),
					'status' => $status,
					'amount' => $amount,
				),
			);
		}
		if ( $allocations ) {
			$order = wc_get_order( $order->get_id() );
			$order->update_meta_data(
				Ledger::META_KEY,
				wp_json_encode(
					array(
						'schema'   => Ledger::SCHEMA,
						'payments' => array_map( array( Ledger::class, 'to_wire' ), array_values( $rows ) ),
					)
				)
			);
			$order->save_meta_data();
		}
		$this->assertSame( $method, wc_get_order( $order->get_id() )->get_payment_method() );
		Order_Meta_Store::forget( $order->get_id() );
		Order_Meta_Store::forget( $wc_refund->get_id() );

		// Act.
		$figures = Session_Figures::for_session( $session );
		$cash    = $figures->expected()['cash'];
		$refunds = array();
		foreach ( $figures->payment_methods() as $key => $figure ) {
			if ( 0 !== Money::minor( $figure['refunds'] ) ) {
				$refunds[ $key ] = Money::minor( $figure['refunds'] );
			}
		}
		ksort( $refunds );

		// Assert.
		$this->assertSame( Money::minor( '100' ) - Money::minor( $drawer ), Money::minor( $cash ) );
		$expected = array_map( array( Money::class, 'minor' ), $per_method );
		ksort( $expected );
		$this->assertSame( $expected, $refunds );
	}

	/** The combination table: order total 50, refund 20; split orders cash 30 + card 20, refund 25. */
	public function remainder_cells(): array {
		$card  = array( 'pos_card' => '50' );
		$cash  = array( 'pos_cash' => '50' );
		$split = array(
			'pos_cash' => '30',
			'pos_card' => '20',
		);
		$split_alloc = array(
			'pos_card' => '20',
			'pos_cash' => '5',
		);
		$split_refunds = array(
			'card' => '20',
			'cash' => '5',
		);
		return array(
			'cell 1'  => array( 'pos_card', $card, 'cash', '20', array(), '20', array( 'cash' => '20' ) ),
			'cell 2'  => array( 'pos_card', $card, 'manual', '20', array( 'pos_card' => '20' ), '0', array( 'card' => '20' ) ),
			'cell 3'  => array( 'pos_card', $card, 'original_method', '20', array( 'pos_card' => '20' ), '0', array( 'card' => '20' ) ),
			'cell 4'  => array( 'pos_card', $card, null, '20', array( 'pos_card' => '20' ), '0', array( 'card' => '20' ) ),
			'cell 5'  => array( 'pos_card', array(), 'cash', '20', array(), '20', array( 'cash' => '20' ) ),
			'cell 6'  => array( 'pos_card', array(), 'manual', '20', array(), '0', array( 'card' => '20' ) ),
			'cell 7'  => array( 'pos_card', array(), 'original_method', '20', array(), '0', array( 'card' => '20' ) ),
			'cell 8'  => array( 'pos_card', array(), null, '20', array(), '20', array( 'cash' => '20' ) ),
			'cell 9'  => array( 'pos_cash', $cash, 'cash', '20', array( 'pos_cash' => '20' ), '20', array( 'cash' => '20' ) ),
			'cell 10' => array( 'pos_cash', $cash, 'manual', '20', array( 'pos_cash' => '20' ), '20', array( 'cash' => '20' ) ),
			'cell 11' => array( 'pos_cash', $cash, 'original_method', '20', array( 'pos_cash' => '20' ), '20', array( 'cash' => '20' ) ),
			'cell 12' => array( 'pos_cash', $cash, null, '20', array( 'pos_cash' => '20' ), '20', array( 'cash' => '20' ) ),
			'cell 13' => array( 'pos_cash', array(), 'cash', '20', array(), '20', array( 'cash' => '20' ) ),
			'cell 14' => array( 'pos_cash', array(), 'manual', '20', array(), '20', array( 'cash' => '20' ) ),
			'cell 15' => array( 'pos_cash', array(), 'original_method', '20', array(), '20', array( 'cash' => '20' ) ),
			'cell 16' => array( 'pos_cash', array(), null, '20', array(), '20', array( 'cash' => '20' ) ),
			'cell 17' => array( 'pos_card', $split, 'cash', '25', array( 'pos_cash' => '25' ), '25', array( 'cash' => '25' ) ),
			'cell 18' => array( 'pos_card', $split, 'manual', '25', $split_alloc, '5', $split_refunds ),
			'cell 19' => array( 'pos_card', $split, 'original_method', '25', $split_alloc, '5', $split_refunds ),
			'cell 20' => array( 'pos_card', $split, null, '25', $split_alloc, '5', $split_refunds ),
			'cell 25' => array( 'bacs', array(), 'manual', '20', array(), '0', array( 'bacs' => '20' ) ),
			'cell 26' => array( 'cod', array(), 'manual', '20', array(), '20', array( 'cash' => '20' ) ),
			'cell 27' => array( 'stripe_terminal', array(), 'original_method', '20', array(), '0', array( 'stripe_terminal' => '20' ) ),
			'cell 28' => array( 'pos_card', $card, 'manual', '20', array( 'pos_card' => array( '20', 'pending' ) ), '0', array( 'card' => '20' ) ),
			'cell 30' => array( 'pos_card', array(), 'store_credit', '20', array(), '20', array( 'cash' => '20' ) ),
			'cell 31' => array( '', array(), 'manual', '20', array(), '20', array( 'cash' => '20' ) ),
		);
	}

	/** A refund without a destination keeps today's cash remainder row. */
	public function test_remainder_tender_for_missing_destination_is_todays_cash_row(): void {
		$this->assertSame(
			array(
				'method_id' => 'pos_cash',
				'kind'      => 'cash',
			),
			Session_Figures::remainder_tender( '', 'pos_card' )
		);
	}

	/** A manual refund of an order paid by a cash-kind method keeps today's cash remainder row. */
	public function test_remainder_tender_for_cash_kind_method_is_todays_cash_row(): void {
		$this->assertSame(
			array(
				'method_id' => 'pos_cash',
				'kind'      => 'cash',
			),
			Session_Figures::remainder_tender( 'manual', 'cod' )
		);
	}
}
