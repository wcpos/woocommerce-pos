<?php
/**
 * Session figure contracts.
 *
 * @package WCPOS\WooCommercePOS\Tests\Services
 */

namespace WCPOS\WooCommercePOS\Tests\Services;

use Automattic\WooCommerce\Caches\OrderCache;
use Automattic\WooCommerce\Internal\DataStores\Orders\CustomOrdersTableController;
use Automattic\WooCommerce\RestApi\UnitTests\Helpers\ProductHelper;
use Automattic\WooCommerce\Utilities\OrderUtil;
use WCPOS\WooCommercePOS\Payments\Contract\Completion_History;
use WCPOS\WooCommercePOS\Payments\Contract\Completion_Stamp;
use WCPOS\WooCommercePOS\Payments\Contract\Ledger;
use WCPOS\WooCommercePOS\Payments\Contract\Money;
use WCPOS\WooCommercePOS\Services\Closure_Store;
use WCPOS\WooCommercePOS\Services\Fiscal_Record_Store;
use WCPOS\WooCommercePOS\Services\Fiscal_Record_Writers;
use WCPOS\WooCommercePOS\Services\Order_Meta_Store;
use WCPOS\WooCommercePOS\Services\Session_Figures;
use WCPOS\WooCommercePOS\Tests\API\WCPOS_REST_Unit_Test_Case;
use WCPOS\WooCommercePOS\Tests\Helpers\Ledger_Seed;
use WCPOS\WooCommercePOS\Tests\Helpers\Register_Sale;

/** Shared tender rules and instance-local source reads. */
class Test_Session_Figures extends WCPOS_REST_Unit_Test_Case {
	use Closure_Test_Fixture;

	/** Computing every sale breakdown must not keep the loaded orders alive. */
	public function test_figures_after_all_breakdowns_retain_no_sale_order_objects(): void {
		// Arrange: a legacy ledger order and a completed register sale.
		$session = $this->closure_session( null, 'open' );
		$this->closure_ledger( $session );
		$sale = $this->completed_in( $session );
		// A line item, so the items pass has something to load and to forget.
		$sale->add_product( ProductHelper::create_simple_product(), 2 );
		$sale->save();
		$figures = Session_Figures::for_session( $session );

		// Act.
		$figures->expected();
		$figures->tax_rates();
		$figures->discounts();
		$figures->items_sold();
		$this->assertSame( 2, $figures->sales_count() );
		$figures->payment_methods();
		$figures->period_amounts();
		$this->assertCount( 2, $figures->legs() );

		// Assert: no sale object may hide inside any memoised array.
		$memo = new \ReflectionProperty( Session_Figures::class, 'memo' );
		wcpos_tests_reflection_access( $memo );
		$assert_no_orders = function ( $value ) use ( &$assert_no_orders ): void {
			$this->assertNotInstanceOf( \WC_Abstract_Order::class, $value );
			if ( is_array( $value ) ) {
				foreach ( $value as $entry ) {
					$assert_no_orders( $entry );
				}
			}
		};
		$assert_no_orders( $memo->getValue( $figures ) );

		// Assert: WooCommerce's in-request caches hold neither order nor its items after both passes.
		$this->assertContains( $sale->get_id(), $figures->order_ids() );
		foreach ( $figures->order_ids() as $id ) {
			$this->assertFalse( wp_cache_get( 'order-items-' . $id, 'orders' ), "items of order $id are cached" );
			$this->assertFalse( wp_cache_get( \WC_Order::generate_meta_cache_key( $id, 'orders' ), 'orders' ), "meta of order $id is cached" );
			if ( class_exists( \Automattic\WooCommerce\Caches\OrderCache::class ) ) {
				$this->assertNull( wc_get_container()->get( \Automattic\WooCommerce\Caches\OrderCache::class )->get( $id ), "order $id is cached" );
			}
		}
	}

	/** As before slim rows, a corrupt null allocation in the parent's ledger is skipped and the succeeded allocation is still attributed. */
	public function test_refund_figures_skip_a_malformed_allocation_in_the_parent_ledger(): void {
		// Arrange.
		$session = $this->closure_session( null, 'open' );
		$order   = new \WC_Order();
		$order->set_created_via( 'woocommerce-pos' );
		$order->set_total( '20' );
		$order->save();
		$row = array(
			'id'         => wp_generate_uuid4(),
			'method_id'  => 'pos_card',
			'kind'       => 'card',
			'amount'     => '20',
			'status'     => 'captured',
			'session_id' => $session['id'],
		);
		Ledger_Seed::rows( $order, array( $row ), false );

		$refund = new \WC_Order_Refund();
		$refund->set_parent_id( $order->get_id() );
		$refund->set_amount( '2' );
		$refund->update_meta_data( '_wcpos_session', $session['id'] );
		$refund->save();
		$row['refunds'] = array(
			null,
			array(
				'id'     => $refund->get_id(),
				'status' => 'succeeded',
				'amount' => '2',
			),
		);
		$order = wc_get_order( $order->get_id() );
		$order->update_meta_data(
			Ledger::META_KEY,
			wp_json_encode(
				array(
					'schema'   => Ledger::SCHEMA,
					'payments' => array_map( array( Ledger::class, 'to_wire' ), array( $row ) ),
				)
			)
		);
		$order->save_meta_data();
		Order_Meta_Store::forget( $order->get_id() );
		Order_Meta_Store::forget( $refund->get_id() );

		// Act.
		$warnings = array();
		set_error_handler(
			static function ( $errno, $errstr ) use ( &$warnings ) {
				$warnings[] = $errstr;
				return true;
			},
			E_WARNING | E_NOTICE | E_USER_WARNING | E_USER_NOTICE | E_DEPRECATED
		);
		try {
			$figures  = Session_Figures::for_session( $session );
			$refunds  = $figures->refunds();
			$versions = $figures->refund_versions();
			$figures->expected();
		} finally {
			restore_error_handler();
		}

		// Assert.
		$this->assertSame(
			array(
				array(
					'method_id' => 'pos_card',
					'kind'      => 'card',
					'amount'    => Money::format( -200 ),
					'refund_id' => $refund->get_id(),
				),
			),
			$refunds[ $refund->get_id() ]['rows']
		);
		$this->assertSame( 1, count( $versions ) );
		$this->assertSame( 'string', gettype( $versions[0]['allocation_version'] ) );
	}

	/** Tender rows reconcile with expected balances, including both refund sources. */
	public function test_payment_methods_sales_and_refunds_reconcile_with_expected(): void {
		$session = $this->closure_session();
		$order = $this->closure_ledger( $session );
		$rows = Ledger::instance()->read( $order );
		$rows[] = array_merge(
			$rows[0],
			array(
				'id' => wp_generate_uuid4(),
				'amount' => '-5',
			)
		);
		$rows[] = array_merge(
			$rows[1],
			array(
				'id' => wp_generate_uuid4(),
				'amount' => '-2',
				'kind' => 'refund',
			)
		);
		Ledger_Seed::rows( $order, $rows, false );
		$refund = new \WC_Order_Refund();
		$refund->set_parent_id( $order->get_id() );
		$refund->set_amount( '3' );
		$refund->update_meta_data( '_wcpos_session', $session['id'] );
		$refund->save();
		$figures = Session_Figures::for_session( $session );

		$methods = $figures->payment_methods();

		$this->assertSame( '50.0000', $methods['cash']['sales'] );
		$this->assertSame( '8.0000', $methods['cash']['refunds'] );
		$this->assertSame( '30.0000', $methods['card']['sales'] );
		$this->assertSame( '2.0000', $methods['card']['refunds'] );
		foreach ( $methods as $key => $method ) {
			$this->assertSame( $key, $method['method'] );
			$this->assertSame( $figures->expected()[ $key ], \WCPOS\WooCommercePOS\Services\Closure_Store::sum( array( 'cash' === $key ? '100' : '0', $method['sales'], '-' . $method['refunds'] ) ) );
		}
		$this->assertSame( $methods, $figures->payment_methods() );
	}

	/** Tax lines, coupon lines and quantities are counted once per sale order. */
	public function test_order_breakdowns_sum_two_orders_and_memoise_the_snapshot(): void {
		$session = $this->closure_session();
		$rows = array(
			array(
				'session_id' => $session['id'],
				'amount' => '50',
			),
			array(
				'session_id' => $session['id'],
				'amount' => '30',
				'method_id' => 'pos_card',
				'kind' => 'card',
			),
		);
		$orders = array( $this->order_with_legs( $rows ), $this->order_with_legs( $rows ) );
		foreach ( $orders as $order ) {
			$item = new \WC_Order_Item_Product();
			$item->set_name( 'Test item' );
			$item->set_quantity( 3 );
			$item->set_total( '10' );
			// A product line keeps its rate ids only when both halves are given (WC_Order_Item_Product::set_taxes).
			$item->set_taxes(
				array(
					'total' => array(
						1 => '2',
						2 => '0.50',
					),
					'subtotal' => array(
						1 => '2',
						2 => '0.50',
					),
				)
			);
			$order->add_item( $item );
			$shipping = new \WC_Order_Item_Shipping();
			$shipping->set_total( '5' );
			$shipping->set_taxes( array( 'total' => array( 1 => '1' ) ) );
			$order->add_item( $shipping );
			$fee = new \WC_Order_Item_Fee();
			$fee->set_total( '2' );
			$fee->set_taxes( array( 'total' => array( 1 => '0.40' ) ) );
			$order->add_item( $fee );
			foreach ( array( 'first', 'second' ) as $code ) {
				$coupon = new \WC_Order_Item_Coupon();
				$coupon->set_code( $code );
				$order->add_item( $coupon );
			}
			foreach ( array( array( 1, '20', '2.40', '1' ), array( 2, '5', '0.50', '0' ), array( 3, '0', '0', '0' ) ) as list( $id, $percent, $tax, $shipping ) ) {
				$item = new \WC_Order_Item_Tax();
				$item->set_rate_id( $id );
				$item->set_label( 'VAT ' . $percent . '%' );
				$item->set_rate_percent( $percent );
				$item->set_tax_total( $tax );
				$item->set_shipping_tax_total( $shipping );
				$order->add_item( $item );
			}
			$order->set_discount_total( '5.25' );
			$order->set_discount_tax( '1.05' );
			$order->save();
		}
		$figures = Session_Figures::for_session( $session );

		$this->assertSame( 2, $figures->sales_count() );
		$this->assertSame(
			array(
				'count' => 4,
				'amount' => '12.6000',
			),
			$figures->discounts()
		);
		$this->assertSame( '6', $figures->items_sold() );
		$this->assertSame( '80.0000', $figures->average_sale() );
		$rates = $figures->tax_rates();
		$this->assertSame( '34.0000', $rates[1]['net'] );
		$this->assertSame( '6.8000', $rates[1]['tax'] );
		$this->assertSame( '40.8000', $rates[1]['gross'] );
		$this->assertSame( '20.0000', $rates[2]['net'] );
		$this->assertSame( '1.0000', $rates[2]['tax'] );
		$this->assertSame( '0.0000', $rates[3]['net'] );
		$orders[0]->set_discount_total( '99' );
		$orders[0]->save();
		$this->assertSame( '12.6000', $figures->discounts()['amount'] );
		$this->assertSame( $rates, $figures->tax_rates() );

		$document = ( new \WCPOS\WooCommercePOS\Services\Receipt_Data_Builder() )->build_closure_document( $session, true )['closure'];
		$this->assertCount( 2, $document['breakdowns']['payment_methods'] );
		$this->assertCount( 3, $document['breakdowns']['tax_rates'] );
		$this->assertSame( '160.0000', $document['period_sales_total'] );
		$this->assertSame( '80.0000', $document['breakdowns']['average_sale'] );
		$this->assertSame( '6', $document['breakdowns']['items_sold'] );
		$this->assertSame( 0, $document['breakdowns']['drawer_openings'] );
		$this->assertNotEmpty( $document['breakdowns']['discounts']['amount_display'] );
		$this->assertNotEmpty( $document['breakdowns']['average_sale_display'] );
		$this->assertArrayNotHasKey( 'variance_note', $document['breakdowns'] );
		$this->assertEmpty( $document['breakdowns']['denominations'] ?? array() );
	}

	/**
	 * Fractional quantities retain their sum rather than becoming integer counts.
	 *
	 * @param array  $quantities Sold quantities.
	 * @param string $expected Trimmed decimal sum.
	 * @testWith [[0.5], "0.5"]
	 *           [[0.5, 1.5], "2"]
	 *           [[46, 1.5], "47.5"]
	 *           [[0.1, 0.2], "0.3"]
	 */
	public function test_items_sold_fractional_quantities_return_decimal_string( array $quantities, string $expected ): void {
		$priority = has_filter( 'woocommerce_stock_amount', 'intval' );
		remove_filter( 'woocommerce_stock_amount', 'intval', $priority );
		try {
			$session = $this->closure_session();
			$order = $this->order_with_legs( array( array( 'session_id' => $session['id'] ) ) );
			foreach ( $quantities as $quantity ) {
				$item = new \WC_Order_Item_Product();
				$item->set_quantity( $quantity );
				$order->add_item( $item );
			}
			$order->save();

			$figures = Session_Figures::for_session( $session );

			$this->assertSame( $expected, $figures->items_sold() );
		} finally {
			if ( false !== $priority ) {
				add_filter( 'woocommerce_stock_amount', 'intval', $priority );
			}
		}
	}

	/** Repeated tax rates keep their first label and missing amounts count as zero. */
	public function test_recorded_sale_facts_adds_repeated_rates_and_reads_missing_values_as_zero(): void {
		// Arrange.
		$payload = array(
			'lines'       => array(
				array( 'qty' => 1.5 ),
				array( 'qty' => 8.5 ),
				array(),
			),
			'discounts'   => array(
				array( 'code' => 'a' ),
				array( 'code' => 'b' ),
			),
			'totals'      => array(
				'discount_total_incl' => 2.5,
				'discount_total_excl' => 2.0,
			),
			'tax_summary' => array(
				array(
					'code'                => '3',
					'label'               => 'VAT',
					'taxable_amount_excl' => 10.0,
					'tax_amount'          => 1.0,
				),
				array(
					'code'                => '3',
					'label'               => 'Other',
					'taxable_amount_excl' => null,
					'tax_amount'          => 0.5,
				),
				array( 'code' => '4' ),
			),
		);

		// Act.
		$facts = Session_Figures::recorded_sale_facts( $payload );

		// Assert.
		$this->assertSame(
			array(
				'transaction_count' => 1,
				'items_sold'        => '10',
				'discounts'         => array(
					'count'  => 2,
					'amount' => '2.5000',
				),
				'tax_rates'         => array(
					3 => array(
						'rate'  => 3,
						'name'  => 'VAT',
						'net'   => '10.0000',
						'tax'   => '1.5000',
						'gross' => '11.5000',
					),
					4 => array(
						'rate'  => 4,
						'name'  => '',
						'net'   => '0.0000',
						'tax'   => '0.0000',
						'gross' => '0.0000',
					),
				),
			),
			$facts
		);
		$this->assertSame(
			array(
				'transaction_count' => 1,
				'items_sold'        => '0',
				'discounts'         => array(
					'count'  => 0,
					'amount' => '0.0000',
				),
				'tax_rates'         => array(),
			),
			Session_Figures::recorded_sale_facts( array() )
		);
	}

	/** The till shows changes in discounts and every tax rate, including rates removed from the sale. */
	public function test_sale_facts_less_covers_the_rates_and_discounts_of_both_sales(): void {
		// Arrange.
		$new = array(
			'transaction_count' => 1,
			'items_sold'        => '2.5',
			'discounts'         => array(
				'count'  => 3,
				'amount' => '4.0000',
			),
			'tax_rates'         => array(
				1 => array(
					'rate'  => 1,
					'name'  => 'A',
					'net'   => '10.0000',
					'tax'   => '1.0000',
					'gross' => '11.0000',
				),
				2 => array(
					'rate'  => 2,
					'name'  => 'B',
					'net'   => '20.0000',
					'tax'   => '4.0000',
					'gross' => '24.0000',
				),
			),
		);
		$earlier = array(
			'transaction_count' => 1,
			'items_sold'        => '0.5',
			'discounts'         => array(
				'count'  => 1,
				'amount' => '1.5000',
			),
			'tax_rates'         => array(
				2 => array(
					'rate'  => 2,
					'name'  => 'Old',
					'net'   => '5.0000',
					'tax'   => '1.0000',
					'gross' => '6.0000',
				),
				5 => array(
					'rate'  => 5,
					'name'  => 'C',
					'net'   => '7.0000',
					'tax'   => '0.0000',
					'gross' => '7.0000',
				),
			),
		);

		// Act.
		$difference = Session_Figures::sale_facts_less( $new, $earlier );
		$reversal   = Session_Figures::sale_facts_less( null, $earlier );

		// Assert.
		$this->assertSame(
			array(
				'transaction_count' => 0,
				'items_sold'        => '2',
				'discounts'         => array(
					'count'  => 2,
					'amount' => '2.5000',
				),
				'tax_rates'         => array(
					1 => array(
						'rate'  => 1,
						'name'  => 'A',
						'net'   => '10.0000',
						'tax'   => '1.0000',
						'gross' => '11.0000',
					),
					2 => array(
						'rate'  => 2,
						'name'  => 'B',
						'net'   => '15.0000',
						'tax'   => '3.0000',
						'gross' => '18.0000',
					),
					5 => array(
						'rate'  => 5,
						'name'  => 'C',
						'net'   => '-7.0000',
						'tax'   => '0.0000',
						'gross' => '-7.0000',
					),
				),
			),
			$difference
		);
		$this->assertSame(
			array(
				'transaction_count' => -1,
				'items_sold'        => '-0.5',
				'discounts'         => array(
					'count'  => -1,
					'amount' => '-1.5000',
				),
				'tax_rates'         => array(
					2 => array(
						'rate'  => 2,
						'name'  => 'Old',
						'net'   => '-5.0000',
						'tax'   => '-1.0000',
						'gross' => '-6.0000',
					),
					5 => array(
						'rate'  => 5,
						'name'  => 'C',
						'net'   => '-7.0000',
						'tax'   => '0.0000',
						'gross' => '-7.0000',
					),
				),
			),
			$reversal
		);
	}

	/** A zero-rated line retains its sales base alongside a taxed line. */
	public function test_tax_rates_zero_rated_line_keeps_net_and_gross(): void {
		$zero = \WCPOS\WooCommercePOS\Tests\Helpers\TaxHelper::create_tax_rate(
			array(
				'rate' => '0.0000',
				'name' => 'Zero VAT',
				'class' => 'zero-rate',
			)
		);
		$standard = \WCPOS\WooCommercePOS\Tests\Helpers\TaxHelper::create_tax_rate(
			array(
				'rate' => '20.0000',
				'name' => 'VAT',
			)
		);
		try {
			$session = $this->closure_session();
			$order = $this->order_with_legs( array( array( 'session_id' => $session['id'] ) ) );
			foreach ( array( array( $zero, '10', '' ), array( $standard, '20', '4' ) ) as list( $id, $net, $tax ) ) {
				$item = new \WC_Order_Item_Product();
				$item->set_total( $net );
				$item->set_subtotal( $net );
				$item->set_taxes(
					array(
						'total' => array( $id => $tax ),
						'subtotal' => array( $id => $tax ),
					)
				);
				$order->add_item( $item );
			}
			$order->update_taxes();
			$order->save();

			$rates = Session_Figures::for_session( $session )->tax_rates();

			$this->assertSame( '10.0000', $rates[ $zero ]['net'] );
			$this->assertSame( '0.0000', $rates[ $zero ]['tax'] );
			$this->assertSame( '10.0000', $rates[ $zero ]['gross'] );
			$this->assertSame( '20.0000', $rates[ $standard ]['net'] );
			$this->assertSame( '4.0000', $rates[ $standard ]['tax'] );
			$this->assertSame( '24.0000', $rates[ $standard ]['gross'] );
		} finally {
			\WC_Tax::_delete_tax_rate( $zero );
			\WC_Tax::_delete_tax_rate( $standard );
		}
	}

	/**
	 * Session refunds reduce the tax table even when the sale belongs to another session.
	 *
	 * @param bool  $same_session Whether the sale and full refund share a session.
	 * @param array $expected Expected net, tax and gross amounts.
	 * @testWith [true, ["0.0000", "0.0000", "0.0000"]]
	 *           [false, ["-50.0000", "-10.0000", "-60.0000"]]
	 */
	public function test_tax_rates_session_refunds_reduce_net_tax_and_gross( bool $same_session, array $expected ): void {
		$sale_session = $this->closure_session();
		$session = $same_session ? $sale_session : $this->closure_session();
		$order = $this->order_with_legs(
			array(
				array(
					'session_id' => $sale_session['id'],
					'amount' => '120',
				),
			)
		);
		$order->set_total( '120' );
		$refund = new \WC_Order_Refund();
		$refund->set_parent_id( $order->get_id() );
		$refund->set_amount( $same_session ? '120' : '60' );
		$refund->set_total( $same_session ? '-120' : '-60' );
		$refund->update_meta_data( '_wcpos_session', $session['id'] );
		foreach ( array(
			array( $order, '100', '20' ),
			array( $refund, $same_session ? '-100' : '-50', $same_session ? '-20' : '-10' ),
		) as list( $document, $net, $tax ) ) {
			$item = new \WC_Order_Item_Product();
			$item->set_total( $net );
			$item->set_subtotal( $net );
			$item->set_taxes(
				array(
					'total' => array( 1 => $tax ),
					'subtotal' => array( 1 => $tax ),
				)
			);
			$document->add_item( $item );
			$line = new \WC_Order_Item_Tax();
			$line->set_rate_id( 1 );
			$line->set_label( 'VAT 20%' );
			$line->set_rate_percent( '20' );
			$line->set_tax_total( $tax );
			$document->add_item( $line );
			$document->save();
		}

		$rates = Session_Figures::for_session( $session )->tax_rates();

		$this->assertCount( 1, $rates );
		$this->assertSame( 'VAT 20%', $rates[1]['name'] );
		$this->assertSame( $expected[0], $rates[1]['net'] );
		$this->assertSame( $expected[1], $rates[1]['tax'] );
		$this->assertSame( $expected[2], $rates[1]['gross'] );
	}

	/** Tax-rate figures cost a fixed number of decimal sums per rate, however many sales carry it. */
	public function test_tax_rates_sum_queries_do_not_grow_with_the_sale_count(): void {
		$expected = array(
			2 => array( '20.0000', '5.0000', '25.0000' ),
			5 => array( '50.0000', '12.5000', '62.5000' ),
		);
		$casts = array();
		foreach ( $expected as $sales => list( $net, $tax, $gross ) ) {
			$session = $this->closure_session();
			for ( $i = 0; $i < $sales; ++$i ) {
				$order = $this->order_with_legs( array( array( 'session_id' => $session['id'] ) ) );
				$item = new \WC_Order_Item_Product();
				$item->set_total( '10' );
				$item->set_subtotal( '10' );
				$item->set_taxes(
					array(
						'total' => array( 1 => '2' ),
						'subtotal' => array( 1 => '2' ),
					)
				);
				$order->add_item( $item );
				$line = new \WC_Order_Item_Tax();
				$line->set_rate_id( 1 );
				$line->set_label( 'VAT 20%' );
				$line->set_tax_total( '2' );
				$line->set_shipping_tax_total( '0.50' );
				$order->add_item( $line );
				$order->save();
			}
			$figures = Session_Figures::for_session( $session );
			$this->assertSame( $sales, $figures->sales_count() );
			$casts[ $sales ] = 0;
			$observe = static function ( $sql ) use ( &$casts, $sales ) {
				$casts[ $sales ] += 0 === strpos( $sql, 'SELECT CAST(' ) ? 1 : 0;
				return $sql;
			};
			add_filter( 'query', $observe );
			try {
				$rates = $figures->tax_rates();
			} finally {
				remove_filter( 'query', $observe );
			}

			$this->assertSame(
				array(
					1 => array(
						'rate' => 1,
						'name' => 'VAT 20%',
						'net' => $net,
						'tax' => $tax,
						'gross' => $gross,
					),
				),
				$rates
			);
		}
		$this->assertSame( $casts[2], $casts[5] );
	}

	/** Re-completed sales with no legs in this session still contribute their quantities. */
	public function test_items_sold_includes_completion_history_only_orders(): void {
		$first = $this->closure_session( null, 'open' );
		$second = $this->closure_session( null, 'open' );
		$order = $this->completed_in( $first );
		$item = new \WC_Order_Item_Product();
		$item->set_name( 'Re-completed item' );
		$item->set_quantity( 2 );
		$order->add_item( $item );
		$order->save();
		$this->recomplete_in( $order, $second );
		$figures = Session_Figures::for_session( $second );
		$this->assertSame( array(), $figures->legs() );
		$this->assertSame( 1, $figures->sales_count() );
		$this->assertSame( '2', $figures->items_sold() );
	}

	/** Empty sessions and repeating decimal averages keep four-place strings. */
	public function test_average_sale_decimal_division_and_empty_breakdowns(): void {
		$session = $this->closure_session();
		$empty = Session_Figures::for_session( $session );
		$this->assertSame( '0.0000', $empty->average_sale() );
		$this->assertSame(
			array(
				'count' => 0,
				'amount' => '0.0000',
			),
			$empty->discounts()
		);
		$this->assertSame( '0', $empty->items_sold() );
		$this->assertSame( array(), $empty->tax_rates() );
		foreach ( array( '1', '0', '0' ) as $amount ) {
			$this->order_with_legs(
				array(
					array(
						'session_id' => $session['id'],
						'amount' => $amount,
					),
				)
			);
		}
		$this->assertSame( '0.3333', Session_Figures::for_session( $session )->average_sale() );
	}

	/** A voided no-sale is not a drawer opening in the report. */
	public function test_drawer_openings_ignores_voided_no_sales(): void {
		$session = $this->closure_session( null, 'open' );
		$store = new \WCPOS\WooCommercePOS\Services\Cash_Movement_Store();
		$fields = array(
			'session_id' => $session['id'],
			'type' => 'no_sale',
			'amount' => '0',
			'reason' => 'Check',
			'actor' => 1,
			'created_at_gmt' => '2026-09-11 10:00:00',
		);
		$target = $store->create( $fields + array( 'id' => wp_generate_uuid4() ) );
		$this->assertIsArray( $target );
		$this->assertIsArray( $store->create( $fields + array( 'id' => wp_generate_uuid4() ) ) );
		$this->assertIsArray(
			$store->create(
				array_merge(
					$fields,
					array(
						'id' => wp_generate_uuid4(),
						'type' => 'void',
						'voids' => $target['id'],
					)
				)
			)
		);
		$this->assertSame( 1, Session_Figures::for_session( $session )->drawer_openings() );
	}

	/**
	 * A snapshot digest must not be enumerable without this site's secret.
	 *
	 * @param string $method Snapshot reader.
	 * @param string $key Version key.
	 *
	 * @testWith ["ledger_rows", "version"]
	 *           ["refund_versions", "allocation_version"]
	 */
	public function test_snapshot_versions_differ_between_site_salts( string $method, string $key ): void {
		$session = $this->closure_session();
		$order = $this->closure_ledger( $session );
		$refund = new \WC_Order_Refund();
		$refund->set_parent_id( $order->get_id() );
		$refund->set_amount( '3' );
		$refund->update_meta_data( '_wcpos_session', $session['id'] );
		$refund->save();
		$salt = 'first-site-secret';
		$filter = static function () use ( &$salt ) {
			return $salt;
		};
		add_filter( 'salt', $filter );
		try {
			$before = Session_Figures::for_session( $session )->$method();
			$this->assertSame( $before, Session_Figures::for_session( $session )->$method() );
			$salt = 'second-site-secret';
			$after = Session_Figures::for_session( $session )->$method();
			$this->assertNotSame( $before[0][ $key ], $after[0][ $key ] );
			unset( $before[0][ $key ], $after[0][ $key ] );
			$this->assertSame( $before[0], $after[0] );
		} finally {
			remove_filter( 'salt', $filter );
		}
	}

	/**
	 * Same-second financial edits must change the opaque snapshot version.
	 *
	 * @param int    $index Ledger row index.
	 * @param string $field Changed field.
	 * @param string $value New value.
	 *
	 * @testWith [0, "amount", "55.0000"]
	 *           [1, "method", "voucher"]
	 *           [0, "refunded_amount", "15.0000"]
	 */
	public function test_ledger_rows_same_second_financial_change_changes_version( int $index, string $field, string $value ): void {
		// Arrange.
		$session = $this->closure_session();
		$order = $this->closure_ledger( $session );
		$before = Session_Figures::for_session( $session )->ledger_rows();
		$rows = Ledger::instance()->read( $order );

		// Act. Preserve the timestamp and status while changing a financial input.
		$rows[ $index ][ $field ] = $value;
		$order->update_meta_data(
			Ledger::META_KEY,
			wp_json_encode(
				array(
					'schema' => Ledger::SCHEMA,
					'payments' => $rows,
				)
			)
		);
		$order->save_meta_data();
		$after = Session_Figures::for_session( $session )->ledger_rows();

		// Assert.
		$this->assertSame( $before[ $index ]['updated_at_gmt'], $after[ $index ]['updated_at_gmt'] );
		$this->assertSame( 'captured', $after[ $index ]['status'] );
		$this->assertNotSame( $before[ $index ], $after[ $index ] );
		$this->assertArrayHasKey( 'version', $before[ $index ] );
		$this->assertNotSame( $before[ $index ]['version'], $after[ $index ]['version'] );
	}

	/** Legacy rows need not carry a timestamp; only captured rows enter the snapshot. */
	public function test_ledger_rows_missing_version_returns_null_without_warning(): void {
		// Arrange.
		$session = $this->closure_session();
		$order = $this->closure_ledger( $session );
		$rows = Ledger::instance()->read( $order );
		unset( $rows[0]['updated_at_gmt'], $rows[1]['status'] );
		$order->update_meta_data(
			Ledger::META_KEY,
			wp_json_encode(
				array(
					'schema' => Ledger::SCHEMA,
					'payments' => $rows,
				)
			)
		);
		$order->save_meta_data();

		// Act. PHPUnit converts warnings to exceptions.
		$versions = Session_Figures::for_session( $session )->ledger_rows();

		// Assert.
		$this->assertNotEmpty( $versions[0]['version'] );
		unset( $versions[0]['version'] );
		$this->assertSame(
			array(
				array(
					'id' => $rows[0]['id'],
					'updated_at_gmt' => null,
					'status' => 'captured',
				),
			),
			$versions
		);
	}

	/** All cash-kind gateways map to cash; method takes precedence over method_id. */
	public function test_tender_key_maps_every_cash_kind_to_the_drawer(): void {
		foreach ( array( 'pos_cash', 'cod', 'extension_cash' ) as $method ) {
			$this->assertSame(
				'cash',
				Session_Figures::tender_key(
					array(
						'method_id' => $method,
						'kind' => 'cash',
					)
				)
			);
		}
		$this->assertSame( 'card', Session_Figures::tender_key( array( 'method_id' => 'pos_card' ) ) );
		$this->assertSame( 'voucher', Session_Figures::tender_key( array( 'method_id' => 'voucher' ) ) );
		$this->assertSame(
			'voucher',
			Session_Figures::tender_key(
				array(
					'method' => 'voucher',
					'method_id' => 'pos_card',
				)
			)
		);
	}

	/** Raw legacy refund forms count by either kind or sign, not refunded_amount. */
	public function test_is_refund_tender_by_kind_or_sign(): void {
		$this->assertTrue( Session_Figures::is_refund_tender( array( 'amount' => '-5' ) ) );
		$this->assertTrue(
			Session_Figures::is_refund_tender(
				array(
					'amount' => '7',
					'kind' => 'refund',
				)
			)
		);
		$this->assertFalse(
			Session_Figures::is_refund_tender(
				array(
					'amount' => '5',
					'refunded_amount' => '5',
				)
			)
		);
	}

	/** Cash is seeded even when absent; remaining keys follow first appearance. */
	public function test_tender_totals_seeds_cash_first_and_keeps_appearance_order(): void {
		$this->assertSame( array( 'cash' => '0.0000' ), Session_Figures::tender_totals( array() ) );
		$rows = array();
		foreach ( array( array( 'voucher', '1.0001' ), array( 'pos_card', '2' ), array( 'voucher', '-0.0002' ) ) as list( $method, $amount ) ) {
			$rows[] = array(
				'method_id' => $method,
				'amount' => $amount,
			);
		}
		$this->assertSame(
			array(
				'cash' => '0.0000',
				'voucher' => '0.9999',
				'card' => '2.0000',
			),
			Session_Figures::tender_totals( $rows )
		);
	}

	/** Repeated figures use one lazy ledger read and one lazy movement read. */
	public function test_expected_reads_each_source_once_however_often_asked(): void {
		$session = $this->closure_session();
		$this->closure_ledger( $session );
		$reads = array(
			'orders' => 0,
			'movements' => 0,
		);
		$observe = static function ( $sql ) use ( &$reads ) {
			if ( false !== strpos( $sql, 'SELECT DISTINCT' ) && false !== strpos( $sql, Ledger::SESSION_META_KEY ) ) {
				++$reads['orders'];
			}
			if ( 0 === strpos( $sql, 'SELECT movements FROM ' . ( new \WCPOS\WooCommercePOS\Services\Register_Session_Store() )->table_name() ) ) {
				++$reads['movements'];
			}
			return $sql;
		};
		add_filter( 'query', $observe );
		try {
			$figures = Session_Figures::for_session( $session );
			$this->assertSame( 0, $reads['orders'] );
			$this->assertSame( 0, $reads['movements'] );
			for ( $i = 0; $i < 2; ++$i ) {
				$this->assertSame(
					array(
						'cash' => '150.0000',
						'card' => '30.0000',
					),
					$figures->expected()
				);
				$this->assertSame( 1, $figures->sales_count() );
				$this->assertSame( 0, $figures->refund_count() );
				$this->assertSame( array(), $figures->movements() );
			}
		} finally {
			remove_filter( 'query', $observe );
		}
		$this->assertSame(
			array(
				'orders' => 1,
				'movements' => 1,
			),
			$reads
		);
	}

	/**
	 * A POS order completed with cash recorded in the session, under that session's provenance.
	 *
	 * @param array $session Session row.
	 */
	private function completed_in( array $session ): \WC_Order {
		$order = wc_create_order();
		$order->set_created_via( 'woocommerce-pos' );
		$order->set_status( 'pos-open' );
		$order->set_total( '40.00' );
		$order->save();
		Register_Sale::cash(
			$order,
			array(
				'id' => wp_generate_uuid4(),
				'method_id' => 'pos_cash',
				'amount' => '40.00',
				'session_id' => $session['id'],
			),
			array(
				'register_id' => $session['register_id'],
				'session_id' => $session['id'],
			)
		);
		return wc_get_order( $order->get_id() );
	}

	/**
	 * Reopen the order and close it unchanged from a session.
	 *
	 * @param \WC_Order $order   Order.
	 * @param array     $session Session the re-completion happens in.
	 */
	private function recomplete_in( \WC_Order $order, array $session ): void {
		$order->set_status( 'pos-open' );
		$order->save();
		Register_Sale::complete(
			wc_get_order( $order->get_id() ),
			array(
				'register_id' => $session['register_id'],
				'session_id' => $session['id'],
			)
		);
	}

	/** The till counts one sale when the cashier reopens and completes it unchanged in the same session. */
	public function test_sales_count_counts_a_zero_adjustment_recompletion_in_the_same_session_once(): void {
		// Arrange.
		$session = $this->closure_session( null, 'open' );
		$order   = $this->completed_in( $session );

		// Act.
		$this->recomplete_in( $order, $session );
		$figures = Session_Figures::for_session( $session );

		// Assert.
		$this->assertCount( 2, Completion_History::of( wc_get_order( $order->get_id() ) )->entries() );
		$this->assertSame( 1, $figures->sales_count() );
		$this->assertSame( array( $order->get_id() ), $figures->sale_order_ids() );
	}

	/** A re-completion in a later session without a new tender counts there once. */
	public function test_a_recompletion_in_a_new_session_counts_once_there(): void {
		// Arrange.
		$first  = $this->closure_session( null, 'open' );
		$second = $this->closure_session( null, 'open' );
		$order  = $this->completed_in( $first );

		// Act.
		$this->recomplete_in( $order, $second );

		// Assert.
		$this->assertSame( 1, Session_Figures::for_session( $first )->sales_count() );
		$this->assertSame( 1, Session_Figures::for_session( $second )->sales_count() );
	}

	/** The till merges the count by order: every order the sales count counted is listed, legs or not. */
	public function test_sale_order_ids_lists_every_order_the_sales_count_counted(): void {
		// Arrange: a sale paid in the first session and completed again in the second, a sale paid
		// and completed in the second, and a pre-deploy sale with second-session legs and no history.
		$first        = $this->closure_session( null, 'open' );
		$second       = $this->closure_session( null, 'open' );
		$paid_earlier = $this->completed_in( $first );
		$this->recomplete_in( $paid_earlier, $second );
		$here   = $this->completed_in( $second );
		$legacy = $this->closure_ledger( $second );

		// Act.
		$figures = Session_Figures::for_session( $second );

		// Assert.
		$this->assertSame( 3, $figures->sales_count() );
		$this->assertEqualsCanonicalizing( array( $paid_earlier->get_id(), $here->get_id(), $legacy->get_id() ), $figures->sale_order_ids() );
		$this->assertEqualsCanonicalizing( array( $here->get_id(), $legacy->get_id() ), $figures->order_ids() );
		$this->assertSame( array( $paid_earlier->get_id() ), Session_Figures::for_session( $first )->sale_order_ids() );
	}

	/** An order completed before the history existed still counts once in its session. */
	public function test_a_pre_deploy_sale_without_history_still_counts_one(): void {
		// Arrange: captured session legs, no completion history.
		$session = $this->closure_session();
		$order   = $this->closure_ledger( $session );

		// Act.
		$count = Session_Figures::for_session( $session )->sales_count();

		// Assert.
		$this->assertSame( array(), Completion_History::of( wc_get_order( $order->get_id() ) )->entries() );
		$this->assertSame( 1, $count );
	}

	/** A legacy sale row without a session does not blank the session the till tuple carries when the history is synthesised. */
	public function test_a_reopened_legacy_sale_with_a_sessionless_record_still_counts_one(): void {
		global $wpdb;
		// Arrange: captured legs in session A, paid before the history existed, a sale row with no session.
		$session = $this->closure_session();
		$order   = $this->closure_ledger( $session );
		remove_action( 'woocommerce_order_status_changed', array( Completion_Stamp::class, 'on_status_changed' ), 5 );
		try {
			$paid = wc_get_order( $order->get_id() );
			$paid->set_date_paid( time() );
			$paid->set_status( 'completed' );
			$paid->save();
		} finally {
			add_action( 'woocommerce_order_status_changed', array( Completion_Stamp::class, 'on_status_changed' ), 5, 4 );
		}
		$store = new \WCPOS\WooCommercePOS\Services\Fiscal_Record_Store();
		$store->ensure_installed();
		$wpdb->insert(
			$store->table_name(),
			array(
				'type' => 'sale',
				'series' => '',
				'number' => 700,
				'order_id' => $order->get_id(),
				'payload' => '{}',
				'checksum' => str_repeat( 'a', 64 ),
				'received_at_gmt' => '2026-09-11 10:00:00',
			)
		);

		// Act: reopened, which synthesises the legacy entry.
		$reopened = wc_get_order( $order->get_id() );
		$reopened->set_status( 'pos-open' );
		$reopened->save();

		// Assert.
		$history = Completion_History::of( wc_get_order( $order->get_id() ) )->entries();
		$this->assertCount( 1, $history );
		$this->assertSame( $session['id'], $history[0]['session'] );
		$this->assertSame( 1, Session_Figures::for_session( $session )->sales_count() );
	}

	/** Period totals separate sale legs, both raw refund forms, and bound refunds. */
	public function test_period_amounts_split_legs_and_refund_rows(): void {
		$session = $this->closure_session();
		$order = $this->closure_ledger( $session );
		$ledger = Ledger::instance();
		$rows = $ledger->read( $order );
		foreach ( array( array( '-5', 'cash' ), array( '7', 'refund' ) ) as list( $amount, $kind ) ) {
			$rows[] = array_merge(
				$rows[0],
				array(
					'id' => wp_generate_uuid4(),
					'amount' => $amount,
					'kind' => $kind,
				)
			);
		}
		Ledger_Seed::rows( $order, $rows, false );
		$refund = new \WC_Order_Refund();
		$refund->set_parent_id( $order->get_id() );
		$refund->set_amount( '3' );
		$refund->update_meta_data( '_wcpos_session', $session['id'] );
		$refund->save();
		$figures = Session_Figures::for_session( $session );
		$this->assertSame(
			array(
				'sales' => array( '50.00', '30.00' ),
				'refunds' => array( '5.00', '7.00', '3.00' ),
			),
			$figures->period_amounts()
		);
		$this->assertSame( 3, $figures->refund_count() );
	}
	/** Only a nonempty string matching this closure is counted. */
	public function test_counted_requires_this_closures_id(): void {
		$closure = array( 'id' => wp_generate_uuid4() );
		foreach ( array( null, '', wp_generate_uuid4() ) as $stamp ) {
			$this->assertFalse( Session_Figures::counted( $stamp, $closure ) );
		}
		$this->assertTrue( Session_Figures::counted( $closure['id'], $closure ) );
	}

	/** Late legs are captured, session-bound and not stamped by this closure. */
	public function test_late_legs_are_captured_session_legs_without_this_closures_stamp(): void {
		$session = $this->closure_session();
		$order = $this->closure_ledger( $session );
		$ledger = Ledger::instance();
		$rows = $ledger->read( $order );
		$stale = clone $order;
		$closure = array(
			'id' => wp_generate_uuid4(),
			'session_id' => $session['id'],
		);
		$ledger->stamp_closure( $order, array( $rows[0]['id'] ), $closure['id'] );
		$this->assertSame( array( $rows[1]['id'] ), array_column( Session_Figures::late_legs( $stale, $closure ), 'id' ) );
		$ledger->stamp_closure( $order, array( $rows[1]['id'] ), wp_generate_uuid4() );
		$this->assertSame( array( $rows[1]['id'] ), array_column( Session_Figures::late_legs( $stale, $closure ), 'id' ) );
	}

	/**
	 * With WooCommerce's HPOS data-store caching on, a correction retry that cached the order before the close
	 * stamped R- and R+ writes no late_sale: the close counted that money.
	 */
	public function test_correction_retry_writes_no_late_sale_for_legs_stamped_after_the_order_was_cached_with_hpos_datastore_caching(): void {
		if ( ! OrderUtil::custom_orders_table_usage_is_enabled() || ! defined( CustomOrdersTableController::class . '::HPOS_DATASTORE_CACHING_ENABLED_OPTION' ) ) {
			$this->markTestSkipped( 'HPOS data-store caching needs HPOS storage and a WooCommerce version that has it.' );
		}
		// A filter, not the option: the close COMMITs, which would keep a stored option past this test.
		$caching = static fn() => 'yes';
		add_filter( 'pre_option_' . CustomOrdersTableController::HPOS_DATASTORE_CACHING_ENABLED_OPTION, $caching );
		try {
			$this->assertTrue( OrderUtil::custom_orders_table_datastore_cache_enabled(), 'Precondition: data-store caching is on.' );

			// Arrange: a card sale corrected to cash in a counting session, then closed; the close stamps R- and R+.
			global $wpdb;
			$session             = $this->closure_session();
			list( $order, $card ) = $this->ten_in( $session, 'pos_card' );
			$plus                = Ledger::instance()->correct( $order, $card['id'], 'pos_cash' );
			$this->assertIsArray( $plus );
			$id      = $order->get_id();
			$closure = ( new Closure_Store() )->create( $this->closure_fields( $session ) );
			$s       = Order_Meta_Store::schema();
			$select  = $wpdb->prepare( "SELECT meta_value FROM {$s['meta']} WHERE {$s['owner']} = %d AND meta_key = %s", $id, Ledger::META_KEY ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Order_Meta_Store table and column names.
			$stamped = (string) $wpdb->get_var( $select ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared above.
			$ledger  = json_decode( $stamped, true );
			$is_correction = static fn( array $row ): bool => $plus['id'] === $row['id'] || ( isset( $row['reverses'] ) && $card['id'] === $row['reverses'] );
			$this->assertCount( 2, array_filter( $ledger['payments'], static fn( $row ) => $is_correction( $row ) && isset( $row['closure_id'] ) && $closure['id'] === $row['closure_id'] ), 'Precondition: the close stamped R- and R+.' );
			$update = static function ( string $value ) use ( $wpdb, $s, $id ): void {
				$wpdb->query( $wpdb->prepare( "UPDATE {$s['meta']} SET meta_value = %s WHERE {$s['owner']} = %d AND meta_key = %s", $value, $id, Ledger::META_KEY ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Order_Meta_Store table and column names.
			};
			// The retry request loaded the order before the close's stamp landed: cache R- and R+ unstamped, then store the stamps.
			foreach ( $ledger['payments'] as &$row ) {
				if ( $is_correction( $row ) ) {
					unset( $row['closure_id'] );
				}
			}
			unset( $row );
			$update( (string) wp_json_encode( $ledger ) );
			wc_get_container()->get( OrderCache::class )->remove( $id );
			Order_Meta_Store::forget_datastore_cache( $id );
			wp_cache_delete( \WC_Order::generate_meta_cache_key( $id, 'orders' ), 'orders' );
			$this->assertCount( 2, array_filter( Session_Figures::late_legs( wc_get_order( $id ), $closure ), $is_correction ), 'Precondition: this request cached R- and R+ unstamped.' );
			$update( $stamped );

			// Act.
			Fiscal_Record_Writers::instance()->retry_correction( $id, (string) $plus['id'], 2 );

			// Assert.
			$this->assertSame(
				array(),
				( new Fiscal_Record_Store() )->list(
					array(
						'type'     => 'late_sale',
						'order_id' => $id,
					)
				)
			);
		} finally {
			remove_filter( 'pre_option_' . CustomOrdersTableController::HPOS_DATASTORE_CACHING_ENABLED_OPTION, $caching );
		}
	}

	/**
	 * A POS order whose ledger holds these rows, saved through the Ledger.
	 * The order is paid but has no completion history.
	 *
	 * @param array $rows Payment rows; each gets a fresh id.
	 */
	private function order_with_legs( array $rows ): \WC_Order {
		$order = new \WC_Order();
		$order->set_created_via( 'woocommerce-pos' );
		$order->set_total( '100' );
		$order->set_date_paid( time() );
		$order->save();
		$base = array(
			'method_id' => 'pos_cash',
			'kind' => 'cash',
			'amount' => '10',
			'status' => 'captured',
		);
		Ledger_Seed::rows( $order, array_map( static fn( $fields ) => array_merge( $base, $fields, array( 'id' => wp_generate_uuid4() ) ), $rows ), false );
		return wc_get_order( $order->get_id() );
	}

	/**
	 * The session index values stored on an order.
	 *
	 * @param \WC_Order $order Order.
	 */
	private function indexed_sessions( \WC_Order $order ): array {
		$values = array_map( static fn( $meta ) => $meta->value, wc_get_order( $order->get_id() )->get_meta( Ledger::SESSION_META_KEY, false ) );
		sort( $values );
		return $values;
	}

	/** A captured leg indexes its session, and the session read finds it there. */
	public function test_legs_captured_leg_is_found_through_the_session_index(): void {
		// Arrange.
		$session = $this->closure_session();
		$order = $this->order_with_legs( array( array( 'session_id' => $session['id'] ) ) );

		// Act.
		$legs = Session_Figures::for_session( $session )->legs();

		// Assert.
		$this->assertSame( array( $session['id'] ), $this->indexed_sessions( $order ) );
		$this->assertSame( array( $order->get_id() ), array_keys( $legs ) );
		$this->assertSame( array_column( Ledger::instance()->read( $order ), 'id' ), array_column( $legs[ $order->get_id() ], 'id' ) );
	}

	/** A partly paid order, not completed and never stamped with the session, is still a session's leg. */
	public function test_legs_partly_paid_order_without_a_completion_stamp_is_found(): void {
		// Arrange.
		$session = $this->closure_session( null, 'open' );
		$order = wc_create_order();
		$order->set_created_via( 'woocommerce-pos' );
		$order->set_status( 'pos-open' );
		$order->set_total( '40.00' );
		$order->save();

		// Act.
		$recorded = Ledger::instance()->record(
			$order,
			array(
				'id' => wp_generate_uuid4(),
				'method_id' => 'pos_cash',
				'amount' => '15.00',
				'session_id' => $session['id'],
			)
		);
		$saved = wc_get_order( $order->get_id() );
		$legs = Session_Figures::for_session( $session )->legs();

		// Assert.
		$this->assertIsArray( $recorded, is_wp_error( $recorded ) ? $recorded->get_error_message() : '' );
		$this->assertSame( 'captured', $recorded['status'] );
		$this->assertFalse( $saved->is_paid() );
		$this->assertSame( '', $saved->get_meta( '_wcpos_session', true ) );
		$this->assertSame( array( $session['id'] ), $this->indexed_sessions( $saved ) );
		$this->assertCount( 1, $legs[ $order->get_id() ] ?? array() );
	}

	/** A split payment contributes one sale when the second session completes it. */
	public function test_part_paid_order_gives_its_session_the_payment_and_nothing_else(): void {
		// Arrange.
		$first = $this->closure_session( null, 'open' );
		$second = $this->closure_session( null, 'open' );
		$order = wc_create_order();
		$order->set_created_via( 'woocommerce-pos' );
		$order->set_status( 'pos-open' );
		$item = new \WC_Order_Item_Product();
		$item->set_name( 'Split payment item' );
		$item->set_quantity( 1 );
		$item->set_subtotal( '0.99' );
		$item->set_total( '0.99' );
		$item->set_taxes(
			array(
				'subtotal' => array( 1 => '0.10' ),
				'total' => array( 1 => '0.10' ),
			)
		);
		$order->add_item( $item );
		$tax = new \WC_Order_Item_Tax();
		$tax->set_rate_id( 1 );
		$tax->set_label( 'VAT 10%' );
		$tax->set_rate_percent( '10' );
		$tax->set_tax_total( '0.10' );
		$order->add_item( $tax );
		$order->set_cart_tax( '0.10' );
		$order->set_total( '1.09' );
		$order->save();

		// Act. Take the first payment while the order stays open.
		Ledger::instance()->record(
			$order,
			array(
				'id' => wp_generate_uuid4(),
				'method_id' => 'pos_cash',
				'amount' => '0.50',
				'session_id' => $first['id'],
			)
		);
		$before = Session_Figures::for_session( $first );

		// Assert. Each drawer starts with a float of 100.
		$this->assertSame( '0.5000', $before->payment_methods()['cash']['sales'] );
		$this->assertSame( '100.5000', $before->expected()['cash'] );
		$this->assertSame( array(), $before->tax_rates() );
		$this->assertSame( '0', $before->items_sold() );
		$this->assertSame( 0, $before->sales_count() );
		$this->assertSame( array(), $before->sale_order_ids() );

		// Act. Complete the order at the second register and read both sessions again.
		Register_Sale::cash(
			$order,
			array(
				'method_id' => 'pos_cash',
				'amount' => '0.59',
				'session_id' => $second['id'],
			),
			array(
				'register_id' => $second['register_id'],
				'session_id' => $second['id'],
			)
		);
		$a = Session_Figures::for_session( $first );
		$b = Session_Figures::for_session( $second );

		// Assert.
		$this->assertSame( '0.5000', $a->payment_methods()['cash']['sales'] );
		$this->assertSame( '100.5000', $a->expected()['cash'] );
		$this->assertSame( array(), $a->tax_rates() );
		$this->assertSame( '0', $a->items_sold() );
		$this->assertSame( 0, $a->sales_count() );
		$this->assertSame( array(), $a->sale_order_ids() );
		$this->assertSame( '0.5900', $b->payment_methods()['cash']['sales'] );
		$this->assertSame( '100.5900', $b->expected()['cash'] );
		$this->assertSame( array( '0.1000' ), array_column( $b->tax_rates(), 'tax' ) );
		$this->assertSame( '1', $b->items_sold() );
		$this->assertSame( 1, $b->sales_count() );
		$this->assertSame( array( $order->get_id() ), $b->sale_order_ids() );
	}

	/** Order status, paid date present, total, captured cash and expected sales. */
	public static function orders_without_history(): array {
		return array(
			'paid date on pending order' => array( 'pending', true, '1.09', '0.5000', 1 ),
			'processing' => array( 'processing', false, '1.09', '0.5000', 1 ),
			'completed' => array( 'completed', false, '1.09', '0.5000', 1 ),
			'on-hold covered' => array( 'on-hold', false, '1.09', '1.0900', 1 ),
			'custom covered' => array( 'figures-custom', false, '1.09', '1.0900', 1 ),
			'cancelled covered' => array( 'cancelled', false, '1.09', '1.0900', 1 ),
			'refunded covered' => array( 'refunded', false, '1.09', '1.0900', 1 ),
			'trash covered' => array( 'trash', false, '1.09', '1.0900', 1 ),
			'on-hold short' => array( 'on-hold', false, '1.09', '0.5000', 0 ),
			'custom short' => array( 'figures-custom', false, '1.09', '0.5000', 0 ),
			'cancelled short' => array( 'cancelled', false, '1.09', '0.5000', 0 ),
			'refunded short' => array( 'refunded', false, '1.09', '0.5000', 0 ),
			'trash short' => array( 'trash', false, '1.09', '0.5000', 0 ),
			'on-hold zero total' => array( 'on-hold', false, '0', '0.5000', 0 ),
			'custom zero total' => array( 'figures-custom', false, '0', '0.5000', 0 ),
			'cancelled zero total' => array( 'cancelled', false, '0', '0.5000', 0 ),
			'refunded zero total' => array( 'refunded', false, '0', '0.5000', 0 ),
			'trash zero total' => array( 'trash', false, '0', '0.5000', 0 ),
			'pos-open covered' => array( 'pos-open', false, '1.09', '1.0900', 0 ),
			'pos-partial covered' => array( 'pos-partial', false, '1.09', '1.0900', 0 ),
			'pending covered' => array( 'pending', false, '1.09', '1.0900', 0 ),
			'failed covered' => array( 'failed', false, '1.09', '1.0900', 0 ),
		);
	}

	/**
	 * A captured payment always belongs to its session, even before the order completes.
	 *
	 * @dataProvider orders_without_history
	 * @param string $status   Order status.
	 * @param bool   $paid     Whether a paid date is set.
	 * @param string $total    Order total.
	 * @param string $captured Captured cash.
	 * @param int    $expected Expected sales count.
	 */
	public function test_order_without_history_counts_as_a_sale_only_when_completed( string $status, bool $paid, string $total, string $captured, int $expected ): void {
		// Arrange.
		$session = $this->closure_session();
		$order = $this->order_with_legs(
			array(
				array(
					'session_id' => $session['id'],
					'amount' => $captured,
				),
			)
		);
		$item = new \WC_Order_Item_Product();
		$item->set_name( 'Order without history' );
		$item->set_quantity( 1 );
		$order->add_item( $item );
		$order->set_total( $total );
		if ( 'figures-custom' === $status ) {
			register_post_status( 'wc-figures-custom', array( 'label' => 'Custom' ) );
			$custom = static function ( $statuses ) {
				$statuses['wc-figures-custom'] = 'Custom';
				return $statuses;
			};
			add_filter( 'wc_order_statuses', $custom );
		}
		try {
			remove_action( 'woocommerce_order_status_changed', array( Completion_Stamp::class, 'on_status_changed' ), 5 );
			try {
				$order->set_status( $status );
				$order->set_date_paid( $paid ? time() : null );
				$order->save();
			} finally {
				add_action( 'woocommerce_order_status_changed', array( Completion_Stamp::class, 'on_status_changed' ), 5, 4 );
			}

			// Act.
			$figures = Session_Figures::for_session( $session );
			$saved = wc_get_order( $order->get_id() );

			// Assert.
			$this->assertSame( $status, $saved->get_status() );
			$this->assertSame( $paid, null !== $saved->get_date_paid( 'edit' ) );
			$this->assertTrue( Completion_History::of( $saved )->is_empty() );
			$this->assertSame( $expected, $figures->sales_count() );
			$this->assertSame( $expected ? array( $order->get_id() ) : array(), $figures->sale_order_ids() );
			$this->assertSame( (string) $expected, $figures->items_sold() );
			$this->assertSame( $captured, $figures->payment_methods()['cash']['sales'] );
		} finally {
			if ( 'figures-custom' === $status ) {
				remove_filter( 'wc_order_statuses', $custom );
				unset( $GLOBALS['wp_post_statuses']['wc-figures-custom'] );
			}
		}
	}

	/** Only the session that took the last payment counts the sale and its item. The other session has its payment and nothing else. */
	public function test_order_without_history_covered_by_two_sessions_gives_its_items_to_the_last_one(): void {
		// Arrange.
		$first = $this->closure_session();
		$second = $this->closure_session();
		$order = $this->order_with_legs(
			array(
				array(
					'session_id' => $first['id'],
					'amount' => '0.50',
					'created_at_gmt' => '2026-09-11T09:00:00Z',
				),
				array(
					'session_id' => $second['id'],
					'amount' => '0.59',
					'created_at_gmt' => '2026-09-11T10:00:00Z',
				),
			)
		);
		$item = new \WC_Order_Item_Product();
		$item->set_name( 'Order without history' );
		$item->set_quantity( 1 );
		$order->add_item( $item );
		$order->set_total( '1.09' );
		remove_action( 'woocommerce_order_status_changed', array( Completion_Stamp::class, 'on_status_changed' ), 5 );
		try {
			$order->set_status( 'on-hold' );
			$order->set_date_paid( null );
			$order->save();
		} finally {
			add_action( 'woocommerce_order_status_changed', array( Completion_Stamp::class, 'on_status_changed' ), 5, 4 );
		}

		// Act.
		$first_figures = Session_Figures::for_session( $first );
		$second_figures = Session_Figures::for_session( $second );
		$saved = wc_get_order( $order->get_id() );

		// Assert.
		$this->assertSame( 'on-hold', $saved->get_status() );
		$this->assertNull( $saved->get_date_paid( 'edit' ) );
		$this->assertTrue( Completion_History::of( $saved )->is_empty() );
		$this->assertSame( 0, $first_figures->sales_count() );
		$this->assertSame( array(), $first_figures->sale_order_ids() );
		$this->assertSame( '0', $first_figures->items_sold() );
		$this->assertSame( '0.5000', $first_figures->payment_methods()['cash']['sales'] );
		$this->assertSame( 1, $second_figures->sales_count() );
		$this->assertSame( array( $order->get_id() ), $second_figures->sale_order_ids() );
		$this->assertSame( '1', $second_figures->items_sold() );
		$this->assertSame( '0.5900', $second_figures->payment_methods()['cash']['sales'] );
	}

	/**
	 * Create a completed sale with one discounted, taxable item and no completion history.
	 *
	 * @param array $rows        Captured payments.
	 * @param array $corrections Each correction contains the index in $rows, the session row and the correction time in GMT.
	 */
	private function sale_without_history( array $rows, array $corrections = array() ): \WC_Order {
		$order = $this->order_with_legs( $rows );
		// A ledger write on a completed, fully covered order would record its completion.
		$stored = Ledger::instance()->read( $order );
		foreach ( $corrections as list( $index, $session, $at ) ) {
			$this->seed_correction( $order, $stored[ $index ], $session, $at );
		}
		$item = new \WC_Order_Item_Product();
		$item->set_name( 'Order without history' );
		$item->set_quantity( 1 );
		$item->set_subtotal( '1.09' );
		$item->set_total( '0.99' );
		$item->set_taxes(
			array(
				'subtotal' => array( 1 => '0.10' ),
				'total'    => array( 1 => '0.10' ),
			)
		);
		$order->add_item( $item );
		$tax = new \WC_Order_Item_Tax();
		$tax->set_rate_id( 1 );
		$tax->set_label( 'VAT 10%' );
		$tax->set_rate_percent( '10' );
		$tax->set_tax_total( '0.10' );
		$order->add_item( $tax );
		$coupon = new \WC_Order_Item_Coupon();
		$coupon->set_code( 'split-sale' );
		$order->add_item( $coupon );
		$order->set_discount_total( '0.10' );
		$order->set_cart_tax( '0.10' );
		$order->set_total( '1.09' );
		remove_action( 'woocommerce_order_status_changed', array( Completion_Stamp::class, 'on_status_changed' ), 5 );
		try {
			$order->set_status( 'completed' );
			$id = $order->save();
		} finally {
			add_action( 'woocommerce_order_status_changed', array( Completion_Stamp::class, 'on_status_changed' ), 5, 4 );
		}
		$saved = wc_get_order( $id );
		$this->assertTrue( Completion_History::of( $saved )->is_empty() );
		return $saved;
	}

	/**
	 * Correct a cash payment to card in the given session.
	 *
	 * @param \WC_Order $order   Sale order.
	 * @param array     $row     Original cash payment.
	 * @param array     $session Session making the correction.
	 * @param string    $at      Correction time in GMT.
	 */
	private function seed_correction( \WC_Order $order, array $row, array $session, string $at ): void {
		$leg = array(
			'entry'           => 'tender_correction',
			'status'          => 'captured',
			'capture_mode'    => 'manual',
			'source'          => 'app',
			'session_id'      => $session['id'],
			'register_id'     => $session['register_id'],
			'created_at_gmt'  => $at,
			'captured_at_gmt' => $at,
		);
		$minus = $leg + array(
			'id'        => wp_generate_uuid4(),
			'method_id' => 'pos_cash',
			'kind'      => 'cash',
			'amount'    => '-' . $row['amount'],
			'reverses'  => $row['id'],
		);
		$plus = $leg + array(
			'id'        => wp_generate_uuid4(),
			'method_id' => 'pos_card',
			'kind'      => 'card',
			'amount'    => $row['amount'],
			'corrects'  => $row['id'],
		);
		$row['corrected_by'] = $plus['id'];
		Ledger_Seed::rows( $order, array( $minus, $plus, $row ), false );
	}

	/**
	 * The session counts the sale, its item, discount and tax once.
	 *
	 * @param \WC_Order       $order   Sale order.
	 * @param Session_Figures $figures Session figures.
	 */
	private function assert_one_sale( \WC_Order $order, Session_Figures $figures ): void {
		$this->assertSame( 1, $figures->sales_count() );
		$this->assertSame( array( $order->get_id() ), $figures->sale_order_ids() );
		$this->assertSame( '1', $figures->items_sold() );
		$this->assertSame( 1, $figures->discounts()['count'] );
		$this->assertSame( '0.1000', $figures->discounts()['amount'] );
		$this->assertSame( array( '0.9900' ), array_column( $figures->tax_rates(), 'net' ) );
		$this->assertSame( array( '0.1000' ), array_column( $figures->tax_rates(), 'tax' ) );
		$this->assertSame( array( '1.0900' ), array_column( $figures->tax_rates(), 'gross' ) );
	}

	/**
	 * The session counts no sale, items, discounts or tax.
	 *
	 * @param Session_Figures $figures Session figures.
	 */
	private function assert_no_sale( Session_Figures $figures ): void {
		$this->assertSame( 0, $figures->sales_count() );
		$this->assertSame( array(), $figures->sale_order_ids() );
		$this->assertSame( '0', $figures->items_sold() );
		$this->assertSame( 0, $figures->discounts()['count'] );
		$this->assertSame( '0.0000', $figures->discounts()['amount'] );
		$this->assertSame( array(), $figures->tax_rates() );
	}

	/**
	 * When an admin marks a partly paid order as paid, only the last payment's session counts the sale.
	 *
	 * @param string $status Status set in wp-admin.
	 * @testWith ["completed"]
	 *           ["processing"]
	 */
	public function test_order_without_history_marked_paid_by_hand_counts_only_in_the_last_payment_session( string $status ): void {
		// Arrange.
		$first  = $this->closure_session( null, 'open' );
		$second = $this->closure_session( null, 'open' );
		$order  = wc_create_order();
		$order->set_created_via( 'woocommerce-pos' );
		$order->set_status( 'pos-open' );
		$item = new \WC_Order_Item_Product();
		$item->set_name( 'Split payment item' );
		$item->set_quantity( 1 );
		$item->set_subtotal( '0.99' );
		$item->set_total( '0.99' );
		$item->set_taxes(
			array(
				'subtotal' => array( 1 => '0.10' ),
				'total'    => array( 1 => '0.10' ),
			)
		);
		$order->add_item( $item );
		$tax = new \WC_Order_Item_Tax();
		$tax->set_rate_id( 1 );
		$tax->set_label( 'VAT 10%' );
		$tax->set_rate_percent( '10' );
		$tax->set_tax_total( '0.10' );
		$order->add_item( $tax );
		$order->set_cart_tax( '0.10' );
		$order->set_total( '1.09' );
		$id = $order->save();
		foreach ( array(
			'2026-09-11T09:00:00Z' => $first,
			'2026-09-11T10:00:00Z' => $second,
		) as $at => $session ) {
			$provenance = array(
				'register_id' => $session['register_id'],
				'session_id'  => $session['id'],
			);
			Register_Sale::cash(
				$order,
				$provenance + array(
					'method_id'      => 'pos_cash',
					'amount'         => '0.30',
					'created_at_gmt' => $at,
				),
				$provenance
			);
		}

		// Act.
		try {
			set_current_screen( 'edit-shop_order' );
			wc_get_order( $id )->update_status( $status, '', true );
			Ledger::flush_all();
		} finally {
			unset( $GLOBALS['current_screen'] );
		}
		$saved = wc_get_order( $id );
		$a     = Session_Figures::for_session( $first );
		$b     = Session_Figures::for_session( $second );

		// Assert.
		$this->assertSame( $status, $saved->get_status() );
		$this->assertTrue( Completion_History::of( $saved )->is_empty() );
		$this->assertSame( array(), ( new Fiscal_Record_Store() )->list( array( 'order_id' => $id ) ) );
		$this->assertSame( 0, $a->sales_count() );
		$this->assertSame( array(), $a->sale_order_ids() );
		$this->assertSame( '0', $a->items_sold() );
		$this->assertSame( array(), $a->tax_rates() );
		$this->assertSame( 1, $b->sales_count() );
		$this->assertSame( array( $id ), $b->sale_order_ids() );
		$this->assertSame( '1', $b->items_sold() );
		$this->assertSame( array( '0.9900' ), array_column( $b->tax_rates(), 'net' ) );
		$this->assertSame( array( '0.1000' ), array_column( $b->tax_rates(), 'tax' ) );
		$this->assertSame( array( '1.0900' ), array_column( $b->tax_rates(), 'gross' ) );
		foreach ( array( $a, $b ) as $figures ) {
			$this->assertSame( '0.3000', $figures->payment_methods()['cash']['sales'] );
			$this->assertSame( '100.3000', $figures->expected()['cash'] );
			$this->assertSame( '0.3000', Closure_Store::sum( $figures->period_amounts()['sales'] ) );
		}
	}

	/** The app's test holds the same table (wcpos/monorepo#4271). */
	public static function last_payment_cases(): array {
		return array(
			'same second, first later' => array(
				array(
					'S1' => array( '0.50', '2026-09-11T09:00:00.900Z' ),
					'S2' => array( '0.59', '2026-09-11T09:00:00.100Z' ),
				),
				'S1',
			),
			'equal milliseconds' => array(
				array(
					'S1' => array( '0.50', '2026-09-11T09:00:00.500Z' ),
					'S2' => array( '0.59', '2026-09-11T09:00:00.500Z' ),
				),
				'S2',
			),
			'second untimed' => array(
				array(
					'S1' => array( '0.50', '2026-09-11T09:00:00Z' ),
					'S2' => array( '0.59', null ),
				),
				'S2',
			),
			'both untimed' => array(
				array(
					'S1' => array( '0.50', null ),
					'S2' => array( '0.59', null ),
				),
				'S2',
			),
			'correction last' => array(
				array(
					'S1' => array( '0.50', '2026-09-11T09:00:00Z' ),
					'S2' => array( '0.59', '2026-09-11T10:00:00Z' ),
				),
				'S2',
				'2026-09-11T11:00:00Z',
			),
			'completed by hand, short paid' => array(
				array(
					'S1' => array( '0.30', '2026-09-11T09:00:00Z' ),
					'S2' => array( '0.30', '2026-09-11T10:00:00Z' ),
				),
				'S2',
			),
			'untimed in the middle' => array(
				array(
					'S1' => array( '0.30', '2026-09-11T09:00:05Z' ),
					'S2' => array( '0.30', null ),
					'S3' => array( '0.49', '2026-09-11T09:00:03Z' ),
				),
				'S3',
			),
		);
	}

	/**
	 * Only the last payment's session counts the sale.
	 *
	 * @dataProvider last_payment_cases
	 * @param array       $payments      Amount and time by session in ledger order.
	 * @param string      $expected      Session that counts the sale.
	 * @param string|null $correction_at Time of the correction to S1's payment in S1.
	 */
	public function test_order_without_history_last_payment_follows_the_shared_case_table( array $payments, string $expected, ?string $correction_at = null ): void {
		// Arrange.
		$sessions = array();
		$rows     = array();
		$times    = array();
		foreach ( $payments as $name => list( $amount, $time ) ) {
			$sessions[ $name ] = $this->closure_session( null, 'open' );
			$rows[]            = array(
				'session_id'     => $sessions[ $name ]['id'],
				'amount'         => $amount,
				'created_at_gmt' => $time,
			);
			$times[] = $time;
		}
		$corrections = array();
		if ( null !== $correction_at ) {
			$corrections[] = array( 0, $sessions['S1'], $correction_at );
			$times[]       = $correction_at;
			$times[]       = $correction_at;
		}
		$order = $this->sale_without_history( $rows, $corrections );
		// The ledger fills in missing times on write.
		$untimed = array_keys( $times, null, true );
		if ( $untimed ) {
			$raw    = $order->get_meta( Ledger::META_KEY );
			$ledger = is_array( $raw ) ? $raw : json_decode( $raw );
			foreach ( $untimed as $index ) {
				if ( is_array( $ledger ) ) {
					unset( $ledger['payments'][ $index ]['created_at_gmt'] );
				} else {
					unset( $ledger->payments[ $index ]->created_at_gmt );
				}
			}
			$order->update_meta_data( Ledger::META_KEY, is_array( $raw ) ? $ledger : wp_json_encode( $ledger ) );
			$order->save_meta_data();
		}
		$saved  = wc_get_order( $order->get_id() );
		$stored = Ledger::instance()->read( $saved );
		$this->assertCount( count( $times ), $stored );
		foreach ( $times as $index => $time ) {
			if ( null === $time ) {
				$this->assertArrayNotHasKey( 'created_at_gmt', $stored[ $index ] );
			} else {
				$this->assertSame( $time, $stored[ $index ]['created_at_gmt'] );
			}
		}
		$this->assertTrue( Completion_History::of( $saved )->is_empty() );

		// Act and assert.
		foreach ( $sessions as $name => $session ) {
			$figures = Session_Figures::for_session( $session );
			if ( $expected === $name ) {
				$this->assert_one_sale( $saved, $figures );
			} else {
				$this->assert_no_sale( $figures );
			}
		}
	}

	/** A later cash-to-card correction moves tender amounts and leaves the sale in the payment session. */
	public function test_order_without_history_corrected_in_a_later_session_keeps_the_sale_in_the_first(): void {
		// Arrange.
		$first  = $this->closure_session( null, 'open' );
		$second = $this->closure_session( null, 'open' );
		$order  = $this->sale_without_history(
			array(
				array(
					'session_id'     => $first['id'],
					'amount'         => '1.09',
					'created_at_gmt' => '2026-09-11T09:00:00Z',
				),
			),
			array( array( 0, $second, '2026-09-11T11:00:00Z' ) )
		);

		// Act.
		$a = Session_Figures::for_session( $first );
		$b = Session_Figures::for_session( $second );

		// Assert.
		$this->assert_one_sale( $order, $a );
		$this->assertSame( '101.0900', $a->expected()['cash'] );
		$this->assert_no_sale( $b );
		$methods = $b->payment_methods();
		$this->assertSame( '-1.0900', $methods['cash']['corrections'] );
		$this->assertSame( '1.0900', $methods['card']['corrections'] );
		$this->assertSame( '0.0000', $methods['cash']['sales'] );
		$this->assertSame(
			array(
				'cash' => '98.9100',
				'card' => '1.0900',
			),
			$b->expected()
		);
		$this->assertSame(
			array(
				'sales'   => array(),
				'refunds' => array(),
			),
			$b->period_amounts()
		);
	}

	/** Correcting the second payment in a third session leaves the sale in the second session. */
	public function test_order_without_history_corrected_in_a_third_session_counts_only_in_the_second(): void {
		// Arrange.
		$first  = $this->closure_session( null, 'open' );
		$second = $this->closure_session( null, 'open' );
		$third  = $this->closure_session( null, 'open' );
		$order  = $this->sale_without_history(
			array(
				array(
					'session_id'     => $first['id'],
					'amount'         => '0.50',
					'created_at_gmt' => '2026-09-11T09:00:00Z',
				),
				array(
					'session_id'     => $second['id'],
					'amount'         => '0.59',
					'created_at_gmt' => '2026-09-11T10:00:00Z',
				),
			),
			array( array( 1, $third, '2026-09-11T11:00:00Z' ) )
		);

		// Act.
		$a = Session_Figures::for_session( $first );
		$b = Session_Figures::for_session( $second );
		$c = Session_Figures::for_session( $third );

		// Assert.
		$this->assert_no_sale( $a );
		$this->assert_one_sale( $order, $b );
		$this->assert_no_sale( $c );
	}

	/**
	 * Correcting the first payment through the ledger leaves the sale in the last payment's session.
	 * The payments do not cover the manually completed order, so the ledger records no completion.
	 */
	public function test_order_without_history_first_payment_corrected_by_command_counts_only_in_the_second_session(): void {
		// Arrange.
		$first  = $this->closure_session( null, 'open' );
		$second = $this->closure_session( null, 'open' );
		$order  = $this->sale_without_history(
			array(
				array(
					'session_id'     => $first['id'],
					'register_id'    => $first['register_id'],
					'amount'         => '0.30',
					'capture_mode'   => 'manual',
					'source'         => 'app',
					'created_at_gmt' => '2026-09-11T09:00:00Z',
				),
				array(
					'session_id'     => $second['id'],
					'register_id'    => $second['register_id'],
					'amount'         => '0.30',
					'capture_mode'   => 'manual',
					'source'         => 'app',
					'created_at_gmt' => '2026-09-11T10:00:00Z',
				),
			)
		);
		$row = Ledger::instance()->read( $order )[0];

		// Act.
		$correction = Ledger::instance()->correct( $order, $row['id'], 'pos_card' );
		$a          = Session_Figures::for_session( $first );
		$b          = Session_Figures::for_session( $second );

		// Assert.
		$this->assertIsArray( $correction );
		$this->assertTrue( Completion_History::of( wc_get_order( $order->get_id() ) )->is_empty() );
		$this->assert_no_sale( $a );
		$this->assertSame( '-0.3000', $a->payment_methods()['cash']['corrections'] );
		$this->assertSame( '0.3000', $a->payment_methods()['card']['corrections'] );
		$this->assert_one_sale( $order, $b );
	}

	/** A correction in the payment session leaves that session with exactly one sale. */
	public function test_order_without_history_corrected_in_the_same_session_counts_once(): void {
		// Arrange.
		$first = $this->closure_session( null, 'open' );
		$order = $this->sale_without_history(
			array(
				array(
					'session_id'     => $first['id'],
					'amount'         => '1.09',
					'created_at_gmt' => '2026-09-11T09:00:00Z',
				),
			),
			array( array( 0, $first, '2026-09-11T11:00:00Z' ) )
		);

		// Act.
		$figures = Session_Figures::for_session( $first );

		// Assert.
		$this->assert_one_sale( $order, $figures );
	}

	/** A later tender correction leaves a sale with completion history in its completing session. */
	public function test_order_with_history_corrected_in_a_later_session_counts_only_in_the_completing_session(): void {
		// Arrange.
		$first               = $this->closure_session( null, 'open' );
		$second              = $this->closure_session( null, 'open' );
		list( $order, $row ) = $this->ten_in( $first, 'pos_cash' );

		// Act.
		$this->seed_correction( $order, $row, $second, gmdate( 'c', time() + HOUR_IN_SECONDS ) );
		$a = Session_Figures::for_session( $first );
		$b = Session_Figures::for_session( $second );

		// Assert.
		$this->assertCount( 1, Completion_History::of( wc_get_order( $order->get_id() ) )->entries() );
		$this->assertSame( 1, $a->sales_count() );
		$this->assertSame( array( $order->get_id() ), $a->sale_order_ids() );
		$this->assertSame( 0, $b->sales_count() );
		$this->assertSame( array(), $b->sale_order_ids() );
	}

	/** Payment rows and expected sales for an on-hold order of 1.09. */
	public static function rows_that_may_cover_an_order(): array {
		return array(
			'refunded row does not cover' => array(
				array(
					array( 'amount' => '0.01' ),
					array(
						'amount' => '1.09',
						'status' => 'refunded',
					),
				),
				0,
			),
			'negative row lowers the cover' => array(
				array(
					array( 'amount' => '1.09' ),
					array( 'amount' => '-0.10' ),
				),
				0,
			),
			'four decimals short' => array( array( array( 'amount' => '1.0899' ) ), 0 ),
			'four decimals exact' => array( array( array( 'amount' => '1.0900' ) ), 1 ),
			'row without an amount' => array(
				array(
					array(
						'amount' => '1.09',
						'created_at_gmt' => '2026-09-11T10:00:00Z',
					),
					array(
						'session_id' => 'other session',
						'created_at_gmt' => '2026-09-11T09:00:00Z',
					),
				),
				1,
			),
			'row without an amount adds nothing' => array(
				array(
					array(
						'amount' => '1.08',
						'created_at_gmt' => '2026-09-11T10:00:00Z',
					),
					array(
						'session_id' => 'other session',
						'created_at_gmt' => '2026-09-11T09:00:00Z',
					),
				),
				0,
			),
		);
	}

	/**
	 * Only captured amounts across sessions can cover an unpaid order without history.
	 *
	 * @dataProvider rows_that_may_cover_an_order
	 * @param array $rows     Payment rows.
	 * @param int   $expected Expected sales and items sold.
	 */
	public function test_order_without_history_is_covered_only_by_its_captured_amounts( array $rows, int $expected ): void {
		// Arrange.
		$session = $this->closure_session();
		foreach ( $rows as $index => $row ) {
			if ( 'other session' === ( $row['session_id'] ?? null ) ) {
				$other = $this->closure_session();
				$row['session_id'] = $other['id'];
			}
			$rows[ $index ] = $row + array(
				'id' => wp_generate_uuid4(),
				'method_id' => 'pos_cash',
				'kind' => 'cash',
				'status' => 'captured',
				'session_id' => $session['id'],
			);
		}
		$order = new \WC_Order();
		$order->set_created_via( 'woocommerce-pos' );
		$item = new \WC_Order_Item_Product();
		$item->set_name( 'Order without history' );
		$item->set_quantity( 1 );
		$order->add_item( $item );
		$order->set_total( '1.09' );
		remove_action( 'woocommerce_order_status_changed', array( Completion_Stamp::class, 'on_status_changed' ), 5 );
		try {
			$order->set_status( 'on-hold' );
			$order->set_date_paid( null );
			$order->save();
			// Seed the session index, then restore the exact rows because the writer normalizes amounts and statuses.
			Ledger_Seed::rows( $order, $rows, false );
			$order->update_meta_data(
				Ledger::META_KEY,
				wp_json_encode(
					array(
						'schema' => Ledger::SCHEMA,
						'payments' => array_map( array( Ledger::class, 'to_wire' ), $rows ),
					)
				)
			);
			$order->save_meta_data();
		} finally {
			add_action( 'woocommerce_order_status_changed', array( Completion_Stamp::class, 'on_status_changed' ), 5, 4 );
		}

		// Act.
		$figures = Session_Figures::for_session( $session );
		$saved = wc_get_order( $order->get_id() );

		// Assert.
		$this->assertSame( 'on-hold', $saved->get_status() );
		$this->assertNull( $saved->get_date_paid( 'edit' ) );
		$this->assertTrue( Completion_History::of( $saved )->is_empty() );
		if ( isset( $other ) ) {
			$payments = Ledger::instance()->read( $saved );
			$this->assertSame( $other['id'], $payments[1]['session_id'] );
			$this->assertSame( 'captured', $payments[1]['status'] );
			$this->assertArrayNotHasKey( 'amount', $payments[1] );
		}
		$this->assertSame( $expected, $figures->sales_count() );
		$this->assertSame( (string) $expected, $figures->items_sold() );
	}

	/** Reopening a completed order and clearing its paid date leaves the session's sale intact. */
	public function test_reopened_order_with_history_keeps_its_sale_without_a_paid_date(): void {
		// Arrange.
		$session = $this->closure_session( null, 'open' );
		$order = $this->completed_in( $session );
		$item = new \WC_Order_Item_Product();
		$item->set_name( 'Split payment item' );
		$item->set_quantity( 1 );
		$item->set_subtotal( '0.99' );
		$item->set_total( '0.99' );
		$item->set_taxes(
			array(
				'subtotal' => array( 1 => '0.10' ),
				'total' => array( 1 => '0.10' ),
			)
		);
		$order->add_item( $item );
		$tax = new \WC_Order_Item_Tax();
		$tax->set_rate_id( 1 );
		$tax->set_label( 'VAT 10%' );
		$tax->set_rate_percent( '10' );
		$tax->set_tax_total( '0.10' );
		$order->add_item( $tax );
		$order->set_cart_tax( '0.10' );
		$order->save();
		$before = Session_Figures::for_session( $session );
		$count = $before->sales_count();
		$ids = $before->sale_order_ids();
		$items = $before->items_sold();
		$rates = $before->tax_rates();

		// Act.
		$order->set_status( 'pos-open' );
		$order->set_date_paid( null );
		$order->save();
		$saved = wc_get_order( $order->get_id() );
		$after = Session_Figures::for_session( $session );

		// Assert.
		$this->assertSame( 'pos-open', $saved->get_status() );
		$this->assertNull( $saved->get_date_paid( 'edit' ) );
		$this->assertFalse( Completion_History::of( $saved )->is_empty() );
		$this->assertSame( 1, $after->sales_count() );
		$this->assertSame( $count, $after->sales_count() );
		$this->assertSame( $ids, $after->sale_order_ids() );
		$this->assertSame( '1', $after->items_sold() );
		$this->assertSame( $items, $after->items_sold() );
		$this->assertSame( array( '0.1000' ), array_column( $after->tax_rates(), 'tax' ) );
		$this->assertSame( $rates, $after->tax_rates() );
	}

	/** An order paid again in a second session carries both sessions and is a leg in each. */
	public function test_legs_order_with_captured_legs_in_two_sessions_appears_in_both(): void {
		// Arrange.
		$first = $this->closure_session();
		$second = $this->closure_session();
		$expected = array( $first['id'], $second['id'] );
		sort( $expected );

		// Act.
		$order = $this->order_with_legs( array( array( 'session_id' => $first['id'] ), array( 'session_id' => $second['id'] ) ) );

		// Assert.
		$this->assertSame( $expected, $this->indexed_sessions( $order ) );
		foreach ( array( $first, $second ) as $session ) {
			$legs = Session_Figures::for_session( $session )->legs();
			$this->assertSame( array( $session['id'] ), array_column( $legs[ $order->get_id() ] ?? array(), 'session_id' ) );
		}
	}

	/**
	 * Split payments move money in both sessions, but sale facts belong only to the completing session.
	 *
	 * @param string $attribution Completion history, latest timestamp, or legacy ledger order.
	 * @testWith ["completion"]
	 *           ["timestamp"]
	 *           ["ledger_order"]
	 */
	public function test_order_breakdowns_split_sessions_attribute_sale_only_to_second( string $attribution ): void {
		// Arrange: £60 in each session, with £100 net and £20 tax on the sale.
		$first = $this->closure_session( null, 'open' );
		$second = $this->closure_session( null, 'open' );
		$rows = array(
			array(
				'session_id' => $first['id'],
				'amount' => '60',
				'created_at_gmt' => '2026-09-11T09:00:00Z',
			),
			array(
				'session_id' => $second['id'],
				'amount' => '60',
				'created_at_gmt' => '2026-09-11T10:00:00Z',
			),
		);
		if ( 'completion' === $attribution ) {
			// Completion wins even when the other session has the newest captured leg.
			$rows[0]['created_at_gmt'] = '2026-09-11T11:00:00Z';
		} elseif ( 'timestamp' === $attribution ) {
			// Timestamp wins over ledger order.
			$rows = array_reverse( $rows );
		}
		$order = $this->order_with_legs( $rows );
		$item = new \WC_Order_Item_Product();
		$item->set_name( 'Split-session item' );
		$item->set_quantity( 3 );
		$item->set_subtotal( '110' );
		$item->set_total( '100' );
		$item->set_taxes(
			array(
				'subtotal' => array( 1 => '22' ),
				'total' => array( 1 => '20' ),
			)
		);
		$order->add_item( $item );
		$tax = new \WC_Order_Item_Tax();
		$tax->set_rate_id( 1 );
		$tax->set_label( 'VAT 20%' );
		$tax->set_rate_percent( '20' );
		$tax->set_tax_total( '20' );
		$order->add_item( $tax );
		$coupon = new \WC_Order_Item_Coupon();
		$coupon->set_code( 'split-sale' );
		$order->add_item( $coupon );
		$order->set_discount_total( '10' );
		$order->set_discount_tax( '2' );
		$order->set_total( '120' );
		$order->save();
		if ( 'completion' === $attribution ) {
			Register_Sale::complete(
				$order,
				array(
					'register_id' => $second['register_id'],
					'session_id' => $second['id'],
				)
			);
			$this->assertSame( $second['id'], Completion_History::of( wc_get_order( $order->get_id() ) )->latest()['session'] );
		} else {
			$this->assertTrue( Completion_History::of( $order )->is_empty() );
			if ( 'ledger_order' === $attribution ) {
				// Old stored rows predate timestamps; current writes always supply them.
				$legacy = Ledger::instance()->read( $order );
				foreach ( $legacy as &$row ) {
					unset( $row['created_at_gmt'] );
				}
				unset( $row );
				$order->update_meta_data(
					Ledger::META_KEY,
					wp_json_encode(
						array(
							'schema' => Ledger::SCHEMA,
							'payments' => $legacy,
						)
					)
				);
				$order->save_meta_data();
			}
		}

		// Act.
		$a = Session_Figures::for_session( $first );
		$b = Session_Figures::for_session( $second );

		// Assert: the three sale aggregates are not duplicated; money stays per leg.
		$this->assertSame( array(), $a->tax_rates() );
		$this->assertSame( '0', $a->items_sold() );
		$this->assertSame(
			array(
				'count' => 0,
				'amount' => '0.0000',
			),
			$a->discounts()
		);
		$this->assertSame( '3', $b->items_sold() );
		$this->assertSame(
			array(
				'count' => 1,
				'amount' => '12.0000',
			),
			$b->discounts()
		);
		$this->assertSame(
			array(
				1 => array(
					'rate' => 1,
					'name' => 'VAT 20%',
					'net' => '100.0000',
					'tax' => '20.0000',
					'gross' => '120.0000',
				),
			),
			$b->tax_rates()
		);
		foreach ( array( $a, $b ) as $figures ) {
			$this->assertSame(
				array(
					'sales' => array( '60.00' ),
					'refunds' => array(),
				),
				$figures->period_amounts()
			);
			$this->assertSame( '60.0000', $figures->payment_methods()['cash']['sales'] );
		}
	}

	/**
	 * Money in motion is not a session leg until it is captured.
	 *
	 * @param string $status The uncaptured status the row starts in.
	 *
	 * @testWith ["pending"]
	 *           ["authorized"]
	 */
	public function test_legs_uncaptured_row_is_not_indexed_until_captured( string $status ): void {
		// Arrange.
		$session = $this->closure_session();
		$order = $this->order_with_legs(
			array(
				array(
					'session_id' => $session['id'],
					'status' => $status,
				),
			)
		);
		$this->assertSame( array(), $this->indexed_sessions( $order ) );
		$this->assertSame( array(), Session_Figures::for_session( $session )->legs() );
		$rows = Ledger::instance()->read( $order );
		$rows[0]['status'] = 'captured';

		// Act.
		Ledger_Seed::rows( $order, $rows, false );

		// Assert.
		$this->assertSame( array( $session['id'] ), $this->indexed_sessions( $order ) );
		$this->assertSame( array( $rows[0]['id'] ), array_column( Session_Figures::for_session( $session )->legs()[ $order->get_id() ] ?? array(), 'id' ) );
	}

	/**
	 * A 10.00 sale completed in a session by one tender of the method, and its row.
	 *
	 * @param array  $session   Session row.
	 * @param string $method_id Tender method.
	 * @return array{0: \WC_Order, 1: array}
	 */
	private function ten_in( array $session, string $method_id ): array {
		$order = wc_create_order();
		$order->set_created_via( 'woocommerce-pos' );
		$order->set_status( 'pos-open' );
		$order->set_total( '10.00' );
		$order->save();
		$row = Register_Sale::cash(
			$order,
			array(
				'method_id'   => $method_id,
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
	 * The drawer equation's terms add up to expected cash.
	 *
	 * @param Session_Figures $figures Figures.
	 */
	private function assert_drawer_identity( Session_Figures $figures ): void {
		$terms   = $figures->terms();
		$amounts = array( $terms['float'], $terms['cash_sales']['amount'], $terms['cash_corrections'] ?? '0', '-' . $terms['paid_out']['amount'], '-' . $terms['cash_refunds']['amount'] );
		foreach ( $terms['paid_in'] as $paid_in ) {
			$amounts[] = $paid_in['amount'];
		}
		$this->assertSame( $figures->expected()['cash'], Closure_Store::sum( $amounts ) );
	}

	/** A card sale corrected to cash in an open session moves its money to the drawer as a correction, never a sale or a refund. */
	public function test_figures_card_corrected_to_cash_in_open_session_count_a_cash_correction(): void {
		// Arrange.
		$session             = $this->closure_session( null, 'open' );
		list( $order, $row ) = $this->ten_in( $session, 'pos_card' );

		// Act.
		$this->assertIsArray( Ledger::instance()->correct( $order, $row['id'], 'pos_cash' ) );
		$figures = Session_Figures::for_session( $session );

		// Assert.
		$terms    = $figures->terms();
		$expected = $figures->expected();
		$this->assertSame( '0.0000', $expected['card'] );
		$this->assertSame( Closure_Store::sum( array( $terms['float'], '10' ) ), $expected['cash'] );
		$this->assertSame(
			array(
				'amount' => '0.0000',
				'count'  => 0,
			),
			$terms['cash_sales']
		);
		$this->assertSame(
			array(
				'amount' => '0.0000',
				'count'  => 0,
			),
			$terms['cash_refunds']
		);
		$this->assertSame( '10.0000', $terms['cash_corrections'] ?? null );
		$this->assertSame( 0, $figures->refund_count() );
		$methods = $figures->payment_methods();
		$this->assertSame( '10.0000', $methods['card']['sales'] );
		$this->assertSame( '0.0000', $methods['card']['refunds'] );
		$this->assertSame( '-10.0000', $methods['card']['corrections'] ?? null );
		$this->assertSame( '0.0000', $methods['cash']['sales'] );
		$this->assertSame( '0.0000', $methods['cash']['refunds'] );
		$this->assertSame( '10.0000', $methods['cash']['corrections'] ?? null );
		$period = $figures->period_amounts();
		$this->assertSame( '10.0000', Closure_Store::sum( $period['sales'] ) );
		$this->assertSame( '0.0000', Closure_Store::sum( $period['refunds'] ) );
		$this->assert_drawer_identity( $figures );
	}

	/** A cash sale corrected to card leaves the drawer as a negative correction, never a refund. */
	public function test_figures_cash_corrected_to_card_count_a_negative_cash_correction(): void {
		// Arrange.
		$session             = $this->closure_session( null, 'open' );
		list( $order, $row ) = $this->ten_in( $session, 'pos_cash' );

		// Act.
		$this->assertIsArray( Ledger::instance()->correct( $order, $row['id'], 'pos_card' ) );
		$figures = Session_Figures::for_session( $session );

		// Assert.
		$terms = $figures->terms();
		$this->assertSame( '-10.0000', $terms['cash_corrections'] ?? null );
		$this->assertSame(
			array(
				'amount' => '0.0000',
				'count'  => 0,
			),
			$terms['cash_refunds']
		);
		$this->assertSame( 0, $figures->refund_count() );
		$this->assertSame(
			array(
				'amount' => '10.0000',
				'count'  => 1,
			),
			$terms['cash_sales']
		);
		$this->assert_drawer_identity( $figures );
	}
}
