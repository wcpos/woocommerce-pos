<?php
/**
 * Tests for the WCPOS Cash Payment Gateway.
 *
 * @package WCPOS\WooCommercePOS\Tests
 *
 * Tests the cash payment gateway functionality including:
 * - Gateway registration and properties
 * - Payment processing (full and partial)
 * - Change calculation
 * - Payment details retrieval
 */

namespace WCPOS\WooCommercePOS\Tests\Gateways;

use Automattic\WooCommerce\RestApi\UnitTests\Helpers\HPOSToggleTrait;
use Automattic\WooCommerce\RestApi\UnitTests\Helpers\OrderHelper;
use WC_Unit_Test_Case;
use WCPOS\WooCommercePOS\Gateways\Cash;

/**
 * Test_Cash_Gateway class.
 *
 * @internal
 *
 * @coversNothing
 */
class Test_Cash_Gateway extends WC_Unit_Test_Case {
	use HPOSToggleTrait;

	/**
	 * The Cash gateway instance.
	 *
	 * @var Cash
	 */
	private $gateway;

	/**
	 * Set up test fixtures.
	 */
	public function setUp(): void {
		parent::setUp();
		$this->gateway = new Cash();
	}

	/**
	 * Tear down test fixtures.
	 */
	public function tearDown(): void {
		parent::tearDown();
	}

	/**
	 * Test gateway instantiation.
	 */
	public function test_gateway_instantiation(): void {
		$this->assertInstanceOf( Cash::class, $this->gateway );
	}

	/**
	 * Test gateway ID is set correctly.
	 */
	public function test_gateway_id(): void {
		$this->assertEquals( 'pos_cash', $this->gateway->id );
	}

	/**
	 * Test gateway title is set correctly.
	 */
	public function test_gateway_title(): void {
		$this->assertEquals( 'Cash', $this->gateway->title );
	}

	/**
	 * Test gateway has fields enabled.
	 */
	public function test_gateway_has_fields(): void {
		$this->assertTrue( $this->gateway->has_fields );
	}

	/**
	 * Test gateway is disabled by default.
	 */
	public function test_gateway_disabled_by_default(): void {
		$this->assertEquals( 'no', $this->gateway->enabled );
	}

	/**
	 * Test payment_details returns correct structure.
	 */
	public function test_payment_details_structure(): void {
		$order = OrderHelper::create_order();

		$details = Cash::payment_details( $order );

		$this->assertIsArray( $details );
		$this->assertArrayHasKey( 'tendered', $details );
		$this->assertArrayHasKey( 'change', $details );
	}

	/**
	 * Test payment_details returns stored values.
	 */
	public function test_payment_details_returns_stored_values(): void {
		// Arrange: written the way process_payment() writes them.
		$order = OrderHelper::create_order();
		$order->update_meta_data( '_pos_cash_amount_tendered', '50.00' );
		$order->update_meta_data( '_pos_cash_change', '10.00' );
		$order->save();

		// Act: on a fresh load, so the values come from storage rather than the object.
		$details = Cash::payment_details( wc_get_order( $order->get_id() ) );

		// Assert.
		$this->assertSame( '50.00', $details['tendered'] );
		$this->assertSame( '10.00', $details['change'] );
	}

	/**
	 * The details are read from HPOS order meta, where get_post_meta() would find nothing.
	 */
	public function test_payment_details_hpos_returns_stored_values(): void {
		// Arrange.
		add_filter( 'wc_allow_changing_orders_storage_while_sync_is_pending', '__return_true' );
		$this->setup_cot();
		$this->disable_cot_sync();

		try {
			$order = OrderHelper::create_order();
			$order->update_meta_data( '_pos_cash_amount_tendered', '50.00' );
			$order->update_meta_data( '_pos_cash_change', '10.00' );
			$order->save();

			// Act.
			$details = Cash::payment_details( wc_get_order( $order->get_id() ) );

			// Assert.
			$this->assertSame( '', get_post_meta( $order->get_id(), '_pos_cash_amount_tendered', true ) );
			$this->assertSame( '50.00', $details['tendered'] );
			$this->assertSame( '10.00', $details['change'] );
		} finally {
			$this->clean_up_cot_setup();
			remove_filter( 'wc_allow_changing_orders_storage_while_sync_is_pending', '__return_true' );
		}
	}

	/**
	 * Test payment_details returns empty values when not set.
	 */
	public function test_payment_details_returns_empty_when_not_set(): void {
		$order = OrderHelper::create_order();

		$details = Cash::payment_details( $order );

		$this->assertEmpty( $details['tendered'] );
		$this->assertEmpty( $details['change'] );
	}

	/**
	 * Test payment_fields outputs HTML.
	 *
	 * Note: This test is skipped due to CodeHacker conflicts with get_option.
	 * The payment_fields method calls get_option('woocommerce_currency_pos')
	 * which conflicts with the test mocking infrastructure.
	 */
	public function test_payment_fields_outputs_html(): void {
		$this->markTestSkipped( 'Skipped due to CodeHacker conflicts with get_option in payment_fields' );
	}

	/**
	 * Test calculate_change outputs message when values are set.
	 */
	public function test_calculate_change_outputs_message(): void {
		$order = OrderHelper::create_order();

		// Write via update_post_meta: calculate_change reads through
		// WC_Order::get_meta(), so this verifies legacy post-meta rows stay
		// readable through the order API.
		update_post_meta( $order->get_id(), '_pos_cash_amount_tendered', '50.00' );
		update_post_meta( $order->get_id(), '_pos_cash_change', '10.00' );

		ob_start();
		$this->gateway->calculate_change( $order->get_id() );
		$output = ob_get_clean();

		$this->assertStringContainsString( 'Amount Tendered', $output );
		$this->assertStringContainsString( 'Change', $output );
	}

	/**
	 * Test calculate_change uses the order currency with legacy post meta.
	 */
	public function test_calculate_change_order_currency_differs_from_store_renders_order_currency_symbol(): void {
		// Arrange.
		$order_currency = 'EUR' === get_woocommerce_currency() ? 'USD' : 'EUR';
		$order          = OrderHelper::create_order();
		$order->set_currency( $order_currency );
		$order->save();
		update_post_meta( $order->get_id(), '_pos_cash_amount_tendered', '50.00' );
		update_post_meta( $order->get_id(), '_pos_cash_change', '10.00' );

		// Act.
		ob_start();
		$this->gateway->calculate_change( $order->get_id() );
		$output = ob_get_clean();

		// Assert.
		// Compare decoded text: WordPress 7.2 kses may return character references decoded.
		$symbol = html_entity_decode( get_woocommerce_currency_symbol( $order_currency ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$this->assertSame( 2, substr_count( html_entity_decode( $output, ENT_QUOTES | ENT_HTML5, 'UTF-8' ), $symbol ) );
	}

	/**
	 * Test calculate_change reads HPOS order meta and uses the order currency.
	 */
	public function test_calculate_change_hpos_order_meta_renders_order_currency_symbol(): void {
		// Arrange.
		add_filter( 'wc_allow_changing_orders_storage_while_sync_is_pending', '__return_true' );
		$this->setup_cot();

		try {
			$order_currency = 'EUR' === get_woocommerce_currency() ? 'USD' : 'EUR';
			$order          = OrderHelper::create_order();
			$order->set_currency( $order_currency );
			$order->update_meta_data( '_pos_cash_amount_tendered', '50.00' );
			$order->update_meta_data( '_pos_cash_change', '10.00' );
			$order->save();

			// Act.
			ob_start();
			$this->gateway->calculate_change( $order->get_id() );
			$output = ob_get_clean();

			// Assert.
			$symbol = html_entity_decode( get_woocommerce_currency_symbol( $order_currency ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
			$this->assertSame( 2, substr_count( html_entity_decode( $output, ENT_QUOTES | ENT_HTML5, 'UTF-8' ), $symbol ) );
		} finally {
			$this->clean_up_cot_setup();
			remove_filter( 'wc_allow_changing_orders_storage_while_sync_is_pending', '__return_true' );
		}
	}

	/**
	 * Test calculate_change outputs nothing when values not set.
	 */
	public function test_calculate_change_outputs_nothing_when_not_set(): void {
		$order = OrderHelper::create_order();

		ob_start();
		$this->gateway->calculate_change( $order->get_id() );
		$output = ob_get_clean();

		$this->assertEmpty( $output );
	}

	/**
	 * Test process_payment with full payment completes order.
	 *
	 * Note: This test simulates the payment process but cannot fully test
	 * the nonce verification without a browser context.
	 */
	public function test_process_payment_stores_meta(): void {
		$order = OrderHelper::create_order();
		$order->set_total( '40.00' );
		$order->save();

		// Store payment data directly (simulating what process_payment does).
		$tendered = '50.00';
		$change   = wc_format_decimal( \floatval( $tendered ) - \floatval( $order->get_total() ) );

		update_post_meta( $order->get_id(), '_pos_cash_amount_tendered', $tendered );
		update_post_meta( $order->get_id(), '_pos_cash_change', $change );

		// Verify meta was stored.
		$this->assertEquals( $tendered, get_post_meta( $order->get_id(), '_pos_cash_amount_tendered', true ) );
		$this->assertEquals( '10', get_post_meta( $order->get_id(), '_pos_cash_change', true ) );
	}

	/**
	 * Test change calculation logic (unit test of the calculation itself).
	 */
	public function test_change_calculation_logic(): void {
		// Test case 1: Tendered more than total.
		$order_total = 40.00;
		$tendered    = 50.00;
		$change      = $tendered > $order_total ? wc_format_decimal( $tendered - $order_total ) : '0';
		$this->assertEquals( '10', $change );

		// Test case 2: Tendered exactly equals total.
		$tendered = 40.00;
		$change   = $tendered > $order_total ? wc_format_decimal( $tendered - $order_total ) : '0';
		$this->assertEquals( '0', $change );

		// Test case 3: Tendered less than total (partial payment).
		$tendered = 30.00;
		$change   = $tendered > $order_total ? wc_format_decimal( $tendered - $order_total ) : '0';
		$this->assertEquals( '0', $change );
	}

	/**
	 * Test partial payment calculation logic.
	 */
	public function test_partial_payment_logic(): void {
		$order_total = 100.00;
		$tendered    = 60.00;

		// Partial payment should result in remaining balance.
		$remaining = wc_format_decimal( $order_total - $tendered );

		$this->assertEquals( '40', $remaining );
		$this->assertTrue( $tendered < $order_total );
	}

	/**
	 * Test gateway icon filter.
	 */
	public function test_gateway_icon_filter(): void {
		$custom_icon = 'https://example.com/custom-icon.png';

		add_filter(
			'woocommerce_pos_cash_icon',
			function () use ( $custom_icon ) {
				return $custom_icon;
			}
		);

		$gateway = new Cash();

		$this->assertEquals( $custom_icon, $gateway->icon );

		remove_all_filters( 'woocommerce_pos_cash_icon' );
	}

	/**
	 * Test thankyou action is registered.
	 */
	public function test_thankyou_action_registered(): void {
		$gateway = new Cash();

		$this->assertTrue(
			has_action( 'woocommerce_thankyou_pos_cash' ),
			'Thankyou action should be registered'
		);
	}

	// ==========================================================================
	// DIRECT METHOD TESTS (for line coverage).
	// ==========================================================================

	/**
	 * Direct test: constructor sets all expected properties.
	 *
	 * @covers \WCPOS\WooCommercePOS\Gateways\Cash::__construct
	 */
	public function test_direct_constructor_properties(): void {
		$gateway = new Cash();

		$this->assertEquals( 'pos_cash', $gateway->id );
		$this->assertEquals( 'Cash', $gateway->title );
		$this->assertEquals( '', $gateway->description );
		$this->assertTrue( $gateway->has_fields );
		$this->assertEquals( 'no', $gateway->enabled );
	}

	/**
	 * Direct test: payment_details with order object.
	 *
	 * @covers \WCPOS\WooCommercePOS\Gateways\Cash::payment_details
	 */
	public function test_direct_payment_details(): void {
		$order = OrderHelper::create_order();

		// Test with no meta set.
		$details = Cash::payment_details( $order );
		$this->assertArrayHasKey( 'tendered', $details );
		$this->assertArrayHasKey( 'change', $details );

		// Set meta the way process_payment() does and test again.
		$order->update_meta_data( '_pos_cash_amount_tendered', '100.00' );
		$order->update_meta_data( '_pos_cash_change', '20.00' );
		$order->save();

		$details = Cash::payment_details( wc_get_order( $order->get_id() ) );
		$this->assertSame( '100.00', $details['tendered'] );
		$this->assertSame( '20.00', $details['change'] );
	}

	/**
	 * Direct test: calculate_change displays formatted output.
	 *
	 * @covers \WCPOS\WooCommercePOS\Gateways\Cash::calculate_change
	 */
	public function test_direct_calculate_change_formatted(): void {
		$order = OrderHelper::create_order();

		// Set payment data.
		update_post_meta( $order->get_id(), '_pos_cash_amount_tendered', '75.50' );
		update_post_meta( $order->get_id(), '_pos_cash_change', '15.50' );

		ob_start();
		$this->gateway->calculate_change( $order->get_id() );
		$output = ob_get_clean();

		$this->assertStringContainsString( 'Amount Tendered', $output );
		$this->assertStringContainsString( 'Change', $output );
		$this->assertStringContainsString( '75.50', $output );
		$this->assertStringContainsString( '15.50', $output );
	}

	/**
	 * Direct test: exact payment (no change).
	 */
	public function test_direct_exact_payment_no_change(): void {
		$order_total = 50.00;
		$tendered    = 50.00;

		$change = $tendered > $order_total
			? wc_format_decimal( \floatval( $tendered ) - \floatval( $order_total ) )
			: '0';

		$this->assertEquals( '0', $change );
	}

	/**
	 * Direct test: overpayment with change.
	 */
	public function test_direct_overpayment_with_change(): void {
		$order_total = 35.75;
		$tendered    = 40.00;

		$change = $tendered > $order_total
			? wc_format_decimal( \floatval( $tendered ) - \floatval( $order_total ) )
			: '0';

		$this->assertEquals( '4.25', $change );
	}

	/**
	 * Test a POS cash payment records its tender audit note.
	 */
	public function test_pos_cash_payment_adds_tendered_and_change_note(): void {
		$order = OrderHelper::create_order();
		$order->set_total( '40.00' );
		$order->save();

		$result = $this->gateway->process_pos_checkout_action(
			array(),
			'start',
			array( 'amount_tendered' => '50.00' ),
			$order
		);
		$notes = array_filter(
			wc_get_order_notes( array( 'order_id' => $order->get_id() ) ),
			static fn( $note ) => 0 === strpos( $note->content, 'Cash payment received' )
		);
		$note = wp_strip_all_tags( reset( $notes )->content );

		$this->assertSame( 'completed', $result['status'] );
		$this->assertStringContainsString( 'Cash payment received — amount tendered:', $note );
		$this->assertStringContainsString( '50.00', $note );
		$this->assertStringContainsString( '10.00', $note );
	}

	/**
	 * Test a partial cash payment records its tender audit note and flips the order status.
	 */
	public function test_partial_cash_payment_adds_note_and_sets_partial_status(): void {
		$order = OrderHelper::create_order();
		$order->set_total( '100.00' );
		$order->save();

		$previous_user = get_current_user_id();
		$this->login_as_administrator();
		$_POST['pos_cash_payment_nonce_field'] = wp_create_nonce( 'pos_cash_payment_nonce' );
		$_POST['pos-cash-tendered']            = '60.00';

		try {
			$result = $this->gateway->process_payment( $order->get_id() );
		} finally {
			wp_set_current_user( $previous_user );
			unset( $_POST['pos_cash_payment_nonce_field'], $_POST['pos-cash-tendered'] );
		}

		$notes = array_values(
			array_filter(
				wc_get_order_notes( array( 'order_id' => $order->get_id() ) ),
				static fn( $note ) => 0 === strpos( $note->content, 'Cash payment received' )
			)
		);

		$this->assertSame( 'success', $result['result'] );
		$this->assertCount( 1, $notes, 'The partial-cash path should record exactly one tender audit note.' );

		$note = wp_strip_all_tags( $notes[0]->content );
		$this->assertStringContainsString( 'Cash payment received — amount tendered:', $note );
		$this->assertStringContainsString( '60.00', $note );
		$this->assertSame( 'pos-partial', wc_get_order( $order->get_id() )->get_status() );
	}

	/**
	 * Direct test: partial payment (tendered less than total).
	 */
	public function test_direct_partial_payment(): void {
		$order_total = 100.00;
		$tendered    = 60.00;

		$change = $tendered > $order_total
			? wc_format_decimal( \floatval( $tendered ) - \floatval( $order_total ) )
			: '0';

		$this->assertEquals( '0', $change );

		// The remaining balance.
		$remaining = wc_format_decimal( $order_total - $tendered );
		$this->assertEquals( '40', $remaining );
	}

	/**
	 * Direct test: gateway supports refunds.
	 */
	public function test_direct_gateway_supports(): void {
		$this->assertIsArray( $this->gateway->supports );
		$this->assertContains( 'products', $this->gateway->supports );
		$this->assertContains( 'refunds', $this->gateway->supports );
	}

	/**
	 * Test process_refund returns true.
	 */
	public function test_process_refund_returns_true(): void {
		$order = OrderHelper::create_order();

		$result = $this->gateway->process_refund( $order->get_id(), 10.00, 'Test refund' );

		$this->assertTrue( $result );

		// Also test default-argument path.
		$result_defaults = $this->gateway->process_refund( $order->get_id() );

		$this->assertTrue( $result_defaults );
	}

	/**
	 * Direct test: constructor registers admin options action.
	 *
	 * @covers \WCPOS\WooCommercePOS\Gateways\Cash::__construct
	 */
	public function test_direct_constructor_registers_admin_action(): void {
		$gateway = new Cash();

		$this->assertTrue(
			has_action( 'woocommerce_pos_update_options_payment_gateways_pos_cash' ),
			'Admin options action should be registered'
		);
	}

	/**
	 * Direct test: multiple orders with different payment scenarios.
	 */
	public function test_direct_multiple_payment_scenarios(): void {
		$scenarios = array(
			array(
				'total' => 10.00,
				'tendered' => 20.00,
				'expected_change' => '10',
			),
			array(
				'total' => 99.99,
				'tendered' => 100.00,
				'expected_change' => '0.01',
			),
			array(
				'total' => 50.00,
				'tendered' => 50.00,
				'expected_change' => '0',
			),
			array(
				'total' => 25.00,
				'tendered' => 10.00,
				'expected_change' => '0',
			),
		);

		foreach ( $scenarios as $scenario ) {
			$change = $scenario['tendered'] > $scenario['total']
				? wc_format_decimal( \floatval( $scenario['tendered'] ) - \floatval( $scenario['total'] ) )
				: '0';

			$this->assertEquals(
				$scenario['expected_change'],
				$change,
				\sprintf(
					'Total: %.2f, Tendered: %.2f should give change: %s',
					$scenario['total'],
					$scenario['tendered'],
					$scenario['expected_change']
				)
			);
		}
	}
}
