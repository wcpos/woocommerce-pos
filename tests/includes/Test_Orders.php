<?php
/**
 * Tests for the WCPOS Orders class.
 *
 * Tests the order functionality including:
 * - Custom POS order statuses (pos-open, pos-partial)
 * - Payment status handling
 * - Tax location determination
 * - Order item product handling for misc products
 */

namespace WCPOS\WooCommercePOS\Tests;

require_once dirname( __DIR__ ) . '/Helpers/MyParcel_Caller_Stub.php';

use Automattic\WooCommerce\RestApi\UnitTests\Helpers\OrderHelper;
use Automattic\WooCommerce\RestApi\UnitTests\Helpers\ProductHelper;
use MyParcelNL\WooCommerce\Tests\MyParcel_Caller_Stub;
use WC_Order;
use WC_Order_Item_Product;
use WC_Payment_Gateway;
use WC_Payment_Gateways;
use WC_Product_Simple;
use WC_Unit_Test_Case;
use WCPOS\WooCommercePOS\Orders;
use WCPOS\WooCommercePOS\Payments\Contract\Ledger;
use WCPOS\WooCommercePOS\Payments\Contract\Webview_Passthrough;
use WCPOS\WooCommercePOS\Services\Auth;
use WCPOS\WooCommercePOS\Services\Settings\Payment_Gateways_Section;
use WCPOS\WooCommercePOS\Tests\Helpers\POSLineItemHelper;

/**
 * Test_Orders class.
 *
 * @internal
 *
 * @coversNothing
 */
class Test_Orders extends WC_Unit_Test_Case {
	/**
	 * The Orders instance.
	 *
	 * @var Orders
	 */
	private $orders;

	/**
	 * Original checkout settings.
	 *
	 * @var array|false
	 */
	private $original_checkout_settings;

	/**
	 * Original payment gateways settings.
	 *
	 * @var array|false
	 */
	private $original_payment_gateways_settings;

	/**
	 * Original default country.
	 *
	 * @var false|string
	 */
	private $original_default_country;

	/**
	 * Set up test fixtures.
	 */
	public function setUp(): void {
		parent::setUp();
		// These are till requests: a cashier is signed in.
		$this->login_as_administrator();
		remove_all_filters( 'option_woocommerce_pos_settings_payment_gateways' ); // Model a Pro site: the free-tier rule is lifted the way Pro lifts it.

		// Store original settings
		$this->original_checkout_settings          = get_option( 'woocommerce_pos_settings_checkout' );
		$this->original_default_country             = get_option( 'woocommerce_default_country' );
		$this->original_payment_gateways_settings = get_option( 'woocommerce_pos_settings_payment_gateways' );

		// Instantiate the Orders class
		$this->orders = new Orders();
	}

	/**
	 * Tear down test fixtures.
	 */
	public function tearDown(): void {
		// Restore original settings
		if ( false !== $this->original_checkout_settings ) {
			update_option( 'woocommerce_pos_settings_checkout', $this->original_checkout_settings );
		} else {
			delete_option( 'woocommerce_pos_settings_checkout' );
		}

		// Restore original default country
		if ( false !== $this->original_default_country ) {
			update_option( 'woocommerce_default_country', $this->original_default_country );
		} else {
			delete_option( 'woocommerce_default_country' );
		}

		// Restore payment gateways settings
		if ( false !== $this->original_payment_gateways_settings ) {
			update_option( 'woocommerce_pos_settings_payment_gateways', $this->original_payment_gateways_settings );
		} else {
			delete_option( 'woocommerce_pos_settings_payment_gateways' );
		}

		// Clean up any POS request state
		unset( $_REQUEST['pos'], $_SERVER['HTTP_X_WCPOS'] );

		Payment_Gateways_Section::register_free_tier_rule();
		parent::tearDown();
	}

	/**
	 * Test that POS order statuses are registered.
	 */
	public function test_pos_order_statuses_registered(): void {
		// Check that the statuses exist in WooCommerce
		$order_statuses = wc_get_order_statuses();

		$this->assertArrayHasKey( 'wc-pos-open', $order_statuses, 'pos-open status should be registered' );
		$this->assertArrayHasKey( 'wc-pos-partial', $order_statuses, 'pos-partial status should be registered' );
	}

	/**
	 * Test that POS status labels are correct.
	 */
	public function test_pos_status_labels(): void {
		$order_statuses = wc_get_order_statuses();

		$this->assertStringContainsString( 'POS', $order_statuses['wc-pos-open'], 'pos-open label should contain POS' );
		$this->assertStringContainsString( 'POS', $order_statuses['wc-pos-partial'], 'pos-partial label should contain POS' );
	}

	/**
	 * Both POS open statuses are editable on every request, not only in wp-admin (ADR 0040 rule 4):
	 * a layaway (`pos-partial`) takes a line edit without a status flip, and every paid,
	 * completed, cancelled, refunded or failed order keeps WooCommerce's answer.
	 *
	 * @dataProvider editable_statuses
	 *
	 * @param string $status   Order status.
	 * @param bool   $editable Expected is_editable() answer.
	 */
	public function test_order_is_editable_outside_admin_for_open_statuses_only( string $status, bool $editable ): void {
		// Arrange.
		$order_id = $this->create_pos_order( $status )->get_id();

		// Act.
		$actual = wc_get_order( $order_id )->is_editable();

		// Assert.
		$this->assertFalse( is_admin() );
		$this->assertSame( $editable, $actual );
	}

	/**
	 * Statuses and whether a line edit may land on them.
	 *
	 * @return array<string, array{string, bool}>
	 */
	public static function editable_statuses(): array {
		return array(
			'pos-open'    => array( 'pos-open', true ),
			'pos-partial' => array( 'pos-partial', true ),
			'pending'     => array( 'pending', true ),
			'on-hold'     => array( 'on-hold', true ),
			'processing'  => array( 'processing', false ),
			'completed'   => array( 'completed', false ),
			'cancelled'   => array( 'cancelled', false ),
			'refunded'    => array( 'refunded', false ),
			'failed'      => array( 'failed', false ),
		);
	}

	/**
	 * Test that pos-open status is valid for payment.
	 */
	public function test_pos_open_valid_for_payment(): void {
		$order = $this->create_pos_order( 'pos-open' );

		$valid_statuses = apply_filters( 'woocommerce_valid_order_statuses_for_payment', array( 'pending', 'failed' ), $order );

		$this->assertContains( 'pos-open', $valid_statuses, 'pos-open should be valid for payment' );
	}

	/**
	 * Test that pos-partial status is valid for payment.
	 */
	public function test_pos_partial_valid_for_payment(): void {
		$order = $this->create_pos_order( 'pos-partial' );

		$valid_statuses = apply_filters( 'woocommerce_valid_order_statuses_for_payment', array( 'pending', 'failed' ), $order );

		$this->assertContains( 'pos-partial', $valid_statuses, 'pos-partial should be valid for payment' );
	}

	/**
	 * Test that POS statuses count as pending for core's held-stock check.
	 */
	public function test_pos_statuses_are_pending_statuses(): void {
		$pending = apply_filters( 'woocommerce_order_is_pending_statuses', array( 'pending' ) );

		$this->assertContains( 'pos-open', $pending );
		$this->assertContains( 'pos-partial', $pending );
		$this->assertContains( 'pending', $pending, 'core statuses are preserved' );

		$inputs = array(
			array( 'pending', 'pos-open' ),
			array( 'pending', 'pos-partial' ),
			array( 'pending', 'pos-open', 'pos-partial' ),
		);

		foreach ( $inputs as $statuses ) {
			$pending = apply_filters( 'woocommerce_order_is_pending_statuses', $statuses );

			$this->assertContains( 'pending', $pending, 'core statuses are preserved' );
			$this->assertSame( 1, \count( array_keys( $pending, 'pos-open', true ) ) );
			$this->assertSame( 1, \count( array_keys( $pending, 'pos-partial', true ) ) );
		}
	}

	/**
	 * Test that Stripe may process asynchronous payments on POS orders.
	 */
	public function test_pos_statuses_allowed_for_stripe_payment_processing(): void {
		$allowed = apply_filters( 'wc_stripe_allowed_payment_processing_statuses', array( 'pending', 'failed' ) );

		$this->assertContains( 'pos-open', $allowed );
		$this->assertContains( 'pos-partial', $allowed );
		$this->assertCount( 4, $allowed, 'each status is added once' );

		$inputs = array(
			array( 'pending', 'failed', 'pos-open' ),
			array( 'pending', 'failed', 'pos-partial' ),
			array( 'pending', 'failed', 'pos-open', 'pos-partial' ),
		);

		foreach ( $inputs as $statuses ) {
			$allowed = apply_filters( 'wc_stripe_allowed_payment_processing_statuses', $statuses );

			$this->assertContains( 'pending', $allowed, 'core statuses are preserved' );
			$this->assertContains( 'failed', $allowed, 'core statuses are preserved' );
			$this->assertSame( 1, \count( array_keys( $allowed, 'pos-open', true ) ) );
			$this->assertSame( 1, \count( array_keys( $allowed, 'pos-partial', true ) ) );
		}
	}

	/**
	 * Test that POS statuses are excluded from WooCommerce Analytics.
	 */
	public function test_pos_statuses_excluded_from_analytics(): void {
		$excluded = apply_filters( 'woocommerce_analytics_excluded_order_statuses', array( 'pending', 'failed', 'cancelled' ) );

		$this->assertContains( 'pos-open', $excluded, 'an open cart must not count as a sale' );
		$this->assertContains( 'pos-partial', $excluded, 'a half-paid order must not count as a sale' );
		$this->assertContains( 'pending', $excluded, 'core exclusions are preserved' );
		$this->assertSame( 1, \count( array_keys( $excluded, 'pos-open', true ) ), 'pos-open is added exactly once' );
		$this->assertSame( 1, \count( array_keys( $excluded, 'pos-partial', true ) ), 'pos-partial is added exactly once' );
		// Feeding the result back in must not duplicate the POS statuses (other callbacks may add their own).
		$again = apply_filters( 'woocommerce_analytics_excluded_order_statuses', $excluded );
		$this->assertSame( 1, \count( array_keys( $again, 'pos-open', true ) ) );
		$this->assertSame( 1, \count( array_keys( $again, 'pos-partial', true ) ) );
	}

	/**
	 * Test that pos-open status is valid for payment complete.
	 */
	public function test_pos_open_valid_for_payment_complete(): void {
		$order = $this->create_pos_order( 'pos-open' );

		$valid_statuses = apply_filters( 'woocommerce_valid_order_statuses_for_payment_complete', array( 'on-hold', 'pending', 'failed' ), $order );

		$this->assertContains( 'pos-open', $valid_statuses, 'pos-open should be valid for payment complete' );
	}

	/**
	 * Test that pos-partial status is valid for payment complete.
	 */
	public function test_pos_partial_valid_for_payment_complete(): void {
		$order = $this->create_pos_order( 'pos-partial' );

		$valid_statuses = apply_filters( 'woocommerce_valid_order_statuses_for_payment_complete', array( 'on-hold', 'pending', 'failed' ), $order );

		$this->assertContains( 'pos-partial', $valid_statuses, 'pos-partial should be valid for payment complete' );
	}

	/**
	 * Test that zero total POS order needs payment (for gift cards, etc.).
	 */
	public function test_zero_total_pos_order_needs_payment(): void {
		$order = $this->create_pos_order( 'pos-open' );

		// Set total to zero
		$order->set_total( 0 );
		$order->save();

		$needs_payment = apply_filters( 'woocommerce_order_needs_payment', false, $order, array( 'pending', 'failed', 'pos-open', 'pos-partial' ) );

		$this->assertTrue( $needs_payment, 'Zero total POS order should still need payment (for gift cards)' );
	}

	/**
	 * Test that zero total pos-partial order needs payment.
	 */
	public function test_zero_total_pos_partial_order_needs_payment(): void {
		$order = $this->create_pos_order( 'pos-partial' );

		// Set total to zero
		$order->set_total( 0 );
		$order->save();

		$needs_payment = apply_filters( 'woocommerce_order_needs_payment', false, $order, array( 'pending', 'failed', 'pos-open', 'pos-partial' ) );

		$this->assertTrue( $needs_payment, 'Zero total pos-partial order should still need payment' );
	}

	/**
	 * Test that non-zero total order with regular status respects normal behavior.
	 */
	public function test_non_zero_order_normal_behavior(): void {
		$order = OrderHelper::create_order();
		$order->set_status( 'pending' );
		$order->save();

		// The filter should not change the behavior for non-POS orders
		$needs_payment = apply_filters( 'woocommerce_order_needs_payment', true, $order, array( 'pending' ) );

		$this->assertTrue( $needs_payment, 'Normal order behavior should be unchanged' );
	}

	/**
	 * Test payment_complete_order_status returns setting value during POS request.
	 */
	public function test_payment_complete_order_status_from_settings(): void {
		update_option(
			'woocommerce_pos_settings_payment_gateways',
			array(
				'default_gateway' => 'pos_cash',
				'gateways'        => array(
					'pos_cash' => array(
						'order'        => 0,
						'enabled'      => true,
						'order_status' => 'wc-completed',
					),
				),
			)
		);

		$order = $this->create_pos_order( 'pos-open' );
		$order->set_payment_method( 'pos_cash' );
		$order->save();

		$_REQUEST['pos']         = '1';
		$_SERVER['HTTP_X_WCPOS'] = '1';

		$status = apply_filters( 'woocommerce_payment_complete_order_status', 'processing', $order->get_id(), $order );

		unset( $_REQUEST['pos'], $_SERVER['HTTP_X_WCPOS'] );

		// This filter expects statuses without the 'wc-' prefix.
		$this->assertEquals( 'completed', $status, 'Status should be from per-gateway settings (without wc- prefix)' );
	}

	/**
	 * Data provider: offline gateway process payment status filters.
	 *
	 * @return array[]
	 */
	public function offline_gateway_process_payment_status_filters_provider(): array {
		return array(
			'bacs'   => array(
				'filter'         => 'woocommerce_bacs_process_payment_order_status',
				'default_status' => 'on-hold',
			),
			'cheque' => array(
				'filter'         => 'woocommerce_cheque_process_payment_order_status',
				'default_status' => 'on-hold',
			),
			'cod'    => array(
				'filter'         => 'woocommerce_cod_process_payment_order_status',
				'default_status' => 'processing',
			),
		);
	}

	/**
	 * Test offline gateways respect POS checkout order status in POS requests.
	 *
	 * @dataProvider offline_gateway_process_payment_status_filters_provider
	 *
	 * @param string $filter         Hook name.
	 * @param string $default_status Gateway default status.
	 */
	public function test_offline_gateway_process_payment_order_status_from_settings_during_pos_request( string $filter, string $default_status ): void {
		preg_match( '/woocommerce_(\w+)_process_payment/', $filter, $matches );
		$gateway_id = $matches[1];

		update_option(
			'woocommerce_pos_settings_payment_gateways',
			array(
				'default_gateway' => 'pos_cash',
				'gateways'        => array(
					$gateway_id => array(
						'order'        => 0,
						'enabled'      => true,
						'order_status' => 'wc-completed',
					),
				),
			)
		);

		$order = $this->create_pos_order( 'pos-open' );
		$order->set_payment_method( $gateway_id );
		$order->save();

		$_SERVER['HTTP_X_WCPOS'] = '1';

		$status = apply_filters( $filter, $default_status, $order );

		unset( $_SERVER['HTTP_X_WCPOS'] );

		$this->assertEquals( 'completed', $status );
	}

	/**
	 * Test offline gateways support unprefixed checkout status values.
	 *
	 * @dataProvider offline_gateway_process_payment_status_filters_provider
	 *
	 * @param string $filter         Hook name.
	 * @param string $default_status Gateway default status.
	 */
	public function test_offline_gateway_process_payment_order_status_from_unprefixed_setting( string $filter, string $default_status ): void {
		preg_match( '/woocommerce_(\w+)_process_payment/', $filter, $matches );
		$gateway_id = $matches[1];

		update_option(
			'woocommerce_pos_settings_payment_gateways',
			array(
				'default_gateway' => 'pos_cash',
				'gateways'        => array(
					$gateway_id => array(
						'order'        => 0,
						'enabled'      => true,
						'order_status' => 'completed',
					),
				),
			)
		);

		$order = $this->create_pos_order( 'pos-open' );
		$order->set_payment_method( $gateway_id );
		$order->save();

		$_SERVER['HTTP_X_WCPOS'] = '1';

		$status = apply_filters( $filter, $default_status, $order );

		unset( $_SERVER['HTTP_X_WCPOS'] );

		$this->assertEquals( 'completed', $status );
	}

	/**
	 * Test offline gateways keep default status outside POS requests.
	 *
	 * @dataProvider offline_gateway_process_payment_status_filters_provider
	 *
	 * @param string $filter         Hook name.
	 * @param string $default_status Gateway default status.
	 */
	public function test_offline_gateway_process_payment_order_status_returns_default_outside_pos_request( string $filter, string $default_status ): void {
		preg_match( '/woocommerce_(\w+)_process_payment/', $filter, $matches );
		$gateway_id = $matches[1];

		update_option(
			'woocommerce_pos_settings_payment_gateways',
			array(
				'default_gateway' => 'pos_cash',
				'gateways'        => array(
					$gateway_id => array(
						'order'        => 0,
						'enabled'      => true,
						'order_status' => 'wc-completed',
					),
				),
			)
		);

		$order = $this->create_pos_order( 'pos-open' );
		$order->set_payment_method( $gateway_id );
		$order->save();

		$status = apply_filters( $filter, $default_status, $order );

		$this->assertEquals( $default_status, $status );
	}

	/**
	 * Test offline gateways keep default status for invalid checkout setting values.
	 *
	 * @dataProvider offline_gateway_process_payment_status_filters_provider
	 *
	 * @param string $filter         Hook name.
	 * @param string $default_status Gateway default status.
	 */
	public function test_offline_gateway_process_payment_order_status_returns_default_for_invalid_setting( string $filter, string $default_status ): void {
		preg_match( '/woocommerce_(\w+)_process_payment/', $filter, $matches );
		$gateway_id = $matches[1];

		update_option(
			'woocommerce_pos_settings_payment_gateways',
			array(
				'default_gateway' => 'pos_cash',
				'gateways'        => array(
					$gateway_id => array(
						'order'        => 0,
						'enabled'      => true,
						'order_status' => 'not-a-real-status',
					),
				),
			)
		);

		$order = $this->create_pos_order( 'pos-open' );
		$order->set_payment_method( $gateway_id );
		$order->save();

		$_SERVER['HTTP_X_WCPOS'] = '1';

		$status = apply_filters( $filter, $default_status, $order );

		unset( $_SERVER['HTTP_X_WCPOS'] );

		$this->assertEquals( $default_status, $status );
	}

	/**
	 * Test offline gateways keep default status for non-POS orders even if request looks like POS.
	 *
	 * @dataProvider offline_gateway_process_payment_status_filters_provider
	 *
	 * @param string $filter         Hook name.
	 * @param string $default_status Gateway default status.
	 */
	public function test_offline_gateway_process_payment_order_status_returns_default_for_non_pos_order( string $filter, string $default_status ): void {
		preg_match( '/woocommerce_(\w+)_process_payment/', $filter, $matches );
		$gateway_id = $matches[1];

		update_option(
			'woocommerce_pos_settings_payment_gateways',
			array(
				'default_gateway' => 'pos_cash',
				'gateways'        => array(
					$gateway_id => array(
						'order'        => 0,
						'enabled'      => true,
						'order_status' => 'wc-completed',
					),
				),
			)
		);

		$order = OrderHelper::create_order();
		$order->set_payment_method( $gateway_id );
		$order->save();

		$_SERVER['HTTP_X_WCPOS'] = '1';

		$status = apply_filters( $filter, $default_status, $order );

		unset( $_SERVER['HTTP_X_WCPOS'] );

		$this->assertEquals( $default_status, $status );
	}

	/**
	 * Test per-gateway order status is applied for POS payment complete.
	 */
	public function test_per_gateway_order_status_for_payment_complete(): void {
		update_option(
			'woocommerce_pos_settings_payment_gateways',
			array(
				'default_gateway' => 'pos_cash',
				'gateways'        => array(
					'pos_cash' => array(
						'order'        => 0,
						'enabled'      => true,
						'order_status' => 'wc-completed',
					),
				),
			)
		);

		$order = $this->create_pos_order( 'pos-open' );
		$order->set_payment_method( 'pos_cash' );
		$order->save();

		$_REQUEST['pos']         = '1';
		$_SERVER['HTTP_X_WCPOS'] = '1';

		$status = apply_filters( 'woocommerce_payment_complete_order_status', 'processing', $order->get_id(), $order );

		unset( $_REQUEST['pos'], $_SERVER['HTTP_X_WCPOS'] );

		// This filter expects statuses without the 'wc-' prefix.
		$this->assertEquals( 'completed', $status );
	}

	public function test_unpaid_cod_order_moved_to_its_configured_status_stamps_no_paid_date(): void {
		// Arrange.
		unset( $_REQUEST['pos'], $_SERVER['HTTP_X_WCPOS'] );
		$this->set_gateway_settings( 'cod', 'wc-processing' );
		$order = $this->create_pos_order( 'pos-open' );
		$order->set_payment_method( 'cod' );
		$order->save();
		// WooCommerce's COD status callback is registered when its gateways are built.
		WC()->payment_gateways()->init();

		// Act.
		$order->update_status( 'processing' );

		// Assert.
		$fresh = wc_get_order( $order->get_id() );
		$this->assertSame( 'processing', $fresh->get_status() );
		$this->assertNull( $fresh->get_date_paid( 'edit' ) );
	}

	public function test_unpaid_cod_order_completed_by_hand_still_stamps_the_paid_date(): void {
		// Arrange.
		unset( $_REQUEST['pos'], $_SERVER['HTTP_X_WCPOS'] );
		$this->set_gateway_settings( 'cod', 'wc-on-hold' );
		$order = $this->create_pos_order( 'pos-open' );
		$order->set_payment_method( 'cod' );
		$order->save();
		// WooCommerce's COD status callback is registered when its gateways are built.
		WC()->payment_gateways()->init();

		// Act.
		$order->update_status( 'completed' );

		// Assert.
		$fresh = wc_get_order( $order->get_id() );
		$this->assertSame( 'completed', $fresh->get_status() );
		$this->assertNotNull( $fresh->get_date_paid( 'edit' ) );
	}

	public function test_online_shop_cod_order_payment_complete_keeps_woocommerce_status(): void {
		// Arrange.
		unset( $_REQUEST['pos'], $_SERVER['HTTP_X_WCPOS'] );
		$this->set_gateway_settings( 'cod', 'wc-on-hold' );
		$order = OrderHelper::create_order();
		$order->set_payment_method( 'cod' );
		$order->save();
		// WooCommerce's COD status callback is registered when its gateways are built.
		WC()->payment_gateways()->init();

		// Act.
		$order->payment_complete();

		// Assert.
		$this->assertSame( 'completed', wc_get_order( $order->get_id() )->get_status() );
	}

	public function test_cod_status_callback_leaves_other_gateways_and_empty_answers_alone(): void {
		// Arrange.
		$this->set_gateway_settings( 'cod', 'wc-on-hold' );
		$order = $this->create_pos_order( 'pos-open' );
		$order->set_payment_method( 'pos_cash' );
		$order->set_date_paid( time() );
		$orders = new Orders();

		// Act and assert.
		$this->assertSame( 'processing', $orders->cod_payment_complete_order_status( 'processing', $order->get_id(), $order ) );
		$this->assertNull( $orders->cod_payment_complete_order_status( null, $order->get_id(), $order ) );
		$order->set_payment_method( 'cod' );
		$this->assertSame( 'on-hold', $orders->cod_payment_complete_order_status( null, $order->get_id(), $order ) );
	}

	/**
	 * Test per-gateway order status is applied to POS orders outside POS requests.
	 */
	public function test_per_gateway_order_status_for_payment_complete_pos_order_outside_pos_request_returns_configured_status(): void {
		// Arrange.
		update_option(
			'woocommerce_pos_settings_payment_gateways',
			array(
				'default_gateway' => 'pos_cash',
				'gateways'        => array(
					'pos_cash' => array(
						'order'        => 0,
						'enabled'      => true,
						'order_status' => 'wc-on-hold',
					),
				),
			)
		);

		$order = $this->create_pos_order( 'pos-open' );
		$order->set_payment_method( 'pos_cash' );
		$order->save();

		unset( $_REQUEST['pos'], $_SERVER['HTTP_X_WCPOS'] );

		// Act.
		$status = apply_filters( 'woocommerce_payment_complete_order_status', 'processing', $order->get_id(), $order );

		// Assert.
		$this->assertEquals( 'on-hold', $status );
	}

	/**
	 * Test per-gateway order status is not applied to non-POS orders outside POS requests.
	 */
	public function test_per_gateway_order_status_for_payment_complete_non_pos_order_outside_pos_request_returns_default_status(): void {
		// Arrange.
		update_option(
			'woocommerce_pos_settings_payment_gateways',
			array(
				'default_gateway' => 'pos_cash',
				'gateways'        => array(
					'pos_cash' => array(
						'order'        => 0,
						'enabled'      => true,
						'order_status' => 'wc-on-hold',
					),
				),
			)
		);

		$order = OrderHelper::create_order();
		$order->set_created_via( 'checkout' );
		$order->set_payment_method( 'pos_cash' );
		$order->save();

		unset( $_REQUEST['pos'], $_SERVER['HTTP_X_WCPOS'] );

		// Act.
		$status = apply_filters( 'woocommerce_payment_complete_order_status', 'processing', $order->get_id(), $order );

		// Assert.
		$this->assertEquals( 'processing', $status );
	}

	/**
	 * Test per-gateway order status returns different statuses for different gateways.
	 */
	public function test_per_gateway_order_status_differs_by_gateway(): void {
		update_option(
			'woocommerce_pos_settings_payment_gateways',
			array(
				'default_gateway' => 'pos_cash',
				'gateways'        => array(
					'pos_cash' => array(
						'order'        => 0,
						'enabled'      => true,
						'order_status' => 'wc-completed',
					),
					'bacs'     => array(
						'order'        => 1,
						'enabled'      => true,
						'order_status' => 'wc-on-hold',
					),
				),
			)
		);

		$_SERVER['HTTP_X_WCPOS'] = '1';

		$bacs_order = $this->create_pos_order( 'pos-open' );
		$bacs_order->set_payment_method( 'bacs' );
		$bacs_order->save();

		$bacs_status = apply_filters( 'woocommerce_bacs_process_payment_order_status', 'on-hold', $bacs_order );
		$this->assertEquals( 'on-hold', $bacs_status );

		$cash_order = $this->create_pos_order( 'pos-open' );
		$cash_order->set_payment_method( 'pos_cash' );
		$cash_order->save();

		$_REQUEST['pos'] = '1';
		$cash_status     = apply_filters( 'woocommerce_payment_complete_order_status', 'processing', $cash_order->get_id(), $cash_order );
		// This filter expects statuses without the 'wc-' prefix.
		$this->assertEquals( 'completed', $cash_status );

		unset( $_REQUEST['pos'], $_SERVER['HTTP_X_WCPOS'] );
	}

	/**
	 * Test per-gateway order status falls back to wc-completed when gateway has no setting.
	 */
	public function test_per_gateway_order_status_fallback_to_completed(): void {
		delete_option( 'woocommerce_pos_settings_payment_gateways' );

		$order = $this->create_pos_order( 'pos-open' );
		$order->set_payment_method( 'pos_cash' );
		$order->save();

		$_REQUEST['pos']         = '1';
		$_SERVER['HTTP_X_WCPOS'] = '1';

		$status = apply_filters( 'woocommerce_payment_complete_order_status', 'processing', $order->get_id(), $order );

		unset( $_REQUEST['pos'], $_SERVER['HTTP_X_WCPOS'] );

		// This filter expects statuses without the 'wc-' prefix.
		$this->assertEquals( 'completed', $status );
	}

	/**
	 * Test per-gateway order status with invalid status falls back to gateway default.
	 */
	public function test_per_gateway_order_status_invalid_falls_back(): void {
		update_option(
			'woocommerce_pos_settings_payment_gateways',
			array(
				'default_gateway' => 'pos_cash',
				'gateways'        => array(
					'bacs' => array(
						'order'        => 0,
						'enabled'      => true,
						'order_status' => 'wc-not-a-real-status',
					),
				),
			)
		);

		$order = $this->create_pos_order( 'pos-open' );
		$order->set_payment_method( 'bacs' );
		$order->save();

		$_SERVER['HTTP_X_WCPOS'] = '1';

		$status = apply_filters( 'woocommerce_bacs_process_payment_order_status', 'on-hold', $order );

		unset( $_SERVER['HTTP_X_WCPOS'] );

		$this->assertEquals( 'on-hold', $status );
	}

	/**
	 * Test non-POS orders are unaffected by per-gateway settings.
	 */
	public function test_per_gateway_order_status_non_pos_unaffected(): void {
		update_option(
			'woocommerce_pos_settings_payment_gateways',
			array(
				'default_gateway' => 'pos_cash',
				'gateways'        => array(
					'bacs' => array(
						'order'        => 0,
						'enabled'      => true,
						'order_status' => 'wc-completed',
					),
				),
			)
		);

		$order = OrderHelper::create_order();
		$order->set_payment_method( 'bacs' );
		$order->save();

		$_SERVER['HTTP_X_WCPOS'] = '1';

		$status = apply_filters( 'woocommerce_bacs_process_payment_order_status', 'on-hold', $order );

		unset( $_SERVER['HTTP_X_WCPOS'] );

		$this->assertEquals( 'on-hold', $status );
	}

	/**
	 * Test per-gateway status normalization (accepts both wc-completed and completed).
	 */
	public function test_per_gateway_order_status_normalization(): void {
		update_option(
			'woocommerce_pos_settings_payment_gateways',
			array(
				'default_gateway' => 'pos_cash',
				'gateways'        => array(
					'bacs' => array(
						'order'        => 0,
						'enabled'      => true,
						'order_status' => 'completed',
					),
				),
			)
		);

		$order = $this->create_pos_order( 'pos-open' );
		$order->set_payment_method( 'bacs' );
		$order->save();

		$_SERVER['HTTP_X_WCPOS'] = '1';

		$status = apply_filters( 'woocommerce_bacs_process_payment_order_status', 'on-hold', $order );

		unset( $_SERVER['HTTP_X_WCPOS'] );

		$this->assertEquals( 'completed', $status );
	}

	/**
	 * Test that UUID meta is hidden from order edit page.
	 */
	public function test_uuid_meta_is_hidden(): void {
		$hidden_meta = apply_filters( 'woocommerce_hidden_order_itemmeta', array() );

		$this->assertContains( '_woocommerce_pos_uuid', $hidden_meta, 'UUID meta should be hidden' );

		$this->assertContains( '_woocommerce_pos_tax_status', $hidden_meta, 'tax_status_meta_is_hidden: Tax status meta should be hidden' );

		$this->assertContains( '_woocommerce_pos_data', $hidden_meta, 'pos_data_meta_is_hidden: POS data meta should be hidden' );
	}

	/**
	 * Test tax location returns billing address when tax_based_on is billing.
	 */
	public function test_tax_location_based_on_billing(): void {
		$order = $this->create_pos_order();
		$order->update_meta_data( '_woocommerce_pos_tax_based_on', 'billing' );
		$order->set_billing_country( 'US' );
		$order->set_billing_state( 'CA' );
		$order->set_billing_postcode( '90210' );
		$order->set_billing_city( 'Beverly Hills' );
		$order->save();

		$args = array(
			'country'  => '',
			'state'    => '',
			'postcode' => '',
			'city'     => '',
		);

		$result = apply_filters( 'woocommerce_order_get_tax_location', $args, $order );

		$this->assertEquals( 'US', $result['country'], 'Country should be from billing' );
		$this->assertEquals( 'CA', $result['state'], 'State should be from billing' );
		$this->assertEquals( '90210', $result['postcode'], 'Postcode should be from billing' );
		$this->assertEquals( 'Beverly Hills', $result['city'], 'City should be from billing' );
	}

	/**
	 * Test tax location returns shipping address when tax_based_on is shipping.
	 */
	public function test_tax_location_based_on_shipping(): void {
		$order = $this->create_pos_order();
		$order->update_meta_data( '_woocommerce_pos_tax_based_on', 'shipping' );
		$order->set_shipping_country( 'US' );
		$order->set_shipping_state( 'NY' );
		$order->set_shipping_postcode( '10001' );
		$order->set_shipping_city( 'New York' );
		$order->save();

		$args = array(
			'country'  => '',
			'state'    => '',
			'postcode' => '',
			'city'     => '',
		);

		$result = apply_filters( 'woocommerce_order_get_tax_location', $args, $order );

		$this->assertEquals( 'US', $result['country'], 'Country should be from shipping' );
		$this->assertEquals( 'NY', $result['state'], 'State should be from shipping' );
		$this->assertEquals( '10001', $result['postcode'], 'Postcode should be from shipping' );
		$this->assertEquals( 'New York', $result['city'], 'City should be from shipping' );
	}

	/**
	 * Test tax location returns base location when tax_based_on is base/store.
	 */
	public function test_tax_location_based_on_store(): void {
		$order = $this->create_pos_order();
		$order->update_meta_data( '_woocommerce_pos_tax_based_on', 'base' );
		$order->save();

		// Set store base location
		update_option( 'woocommerce_default_country', 'GB:LND' );

		$args = array(
			'country'  => '',
			'state'    => '',
			'postcode' => '',
			'city'     => '',
		);

		$result = apply_filters( 'woocommerce_order_get_tax_location', $args, $order );

		$this->assertEquals( 'GB', $result['country'], 'Country should be from base location' );
	}

	/**
	 * Test tax location does not affect non-POS orders.
	 */
	public function test_tax_location_unaffected_for_non_pos_orders(): void {
		$order = OrderHelper::create_order();
		$order->set_billing_country( 'FR' );
		$order->set_billing_state( '' );
		$order->save();

		$original_args = array(
			'country'  => 'DE',
			'state'    => 'BE',
			'postcode' => '10115',
			'city'     => 'Berlin',
		);

		$result = apply_filters( 'woocommerce_order_get_tax_location', $original_args, $order );

		// Should return original args unchanged for non-POS orders
		$this->assertEquals( $original_args, $result, 'Non-POS orders should not have tax location modified' );
	}

	/**
	 * Typed round-trip regression: after a typed sync push lands through wc/v3,
	 * `_woocommerce_pos_data` is stored as a native PHP array, not a JSON string.
	 * The consumers must read it shape-tolerantly (a bare json_decode fatals on
	 * PHP 8 with an array argument).
	 */
	public function test_order_item_product_reads_array_valued_pos_data(): void {
		$order = $this->create_pos_order();

		$item = new WC_Order_Item_Product();
		$item->set_name( 'Typed Misc Item' );
		$item->set_quantity( 1 );
		$item->set_product_id( 0 );
		// Native array value — the post-typed-push storage form.
		$item->add_meta_data(
			'_woocommerce_pos_data',
			array(
				'price'         => '12.00',
				'regular_price' => '18.00',
				'tax_status'    => 'none',
			)
		);
		$item->save();
		$order->add_item( $item );
		$order->save();

		$product = apply_filters( 'woocommerce_order_item_product', false, $item );

		$this->assertInstanceOf( 'WC_Product_Simple', $product );
		$this->assertEquals( '12.00', $product->get_price() );
		$this->assertEquals( '18.00', $product->get_regular_price() );

		// The tax hook path must also survive the array form.
		$item->set_taxes( array( 'total' => array( 1 => '1.00' ) ) );
		do_action( 'woocommerce_order_item_after_calculate_taxes', $item, null );
		$this->assertSame( array(), array_filter( $item->get_taxes()['total'] ?? array() ) );
	}

	/**
	 * Test order_item_product creates a product for misc items.
	 */
	public function test_order_item_product_creates_misc_product(): void {
		$order = $this->create_pos_order();

		// Create a line item with product_id = 0 (misc product)
		$item = new WC_Order_Item_Product();
		$item->set_name( 'Misc Item' );
		$item->set_quantity( 1 );
		$item->set_product_id( 0 );
		$item->add_meta_data( '_sku', 'MISC-001' );
		POSLineItemHelper::add_pos_data_to_item(
			$item,
			array(
				'price'         => '10.00',
				'regular_price' => '15.00',
			)
		);
		$item->save();
		$order->add_item( $item );
		$order->save();

		// Get the product from the filter
		$product = apply_filters( 'woocommerce_order_item_product', false, $item );

		$this->assertInstanceOf( 'WC_Product_Simple', $product, 'Should create a WC_Product_Simple for misc items' );
		$this->assertEquals( 'Misc Item', $product->get_name(), 'Product name should match item name' );
		$this->assertEquals( 'MISC-001', $product->get_sku(), 'Product SKU should match item meta' );
		$this->assertEquals( '10.00', $product->get_price(), 'Product price should match POS data' );
		$this->assertEquals( '15.00', $product->get_regular_price(), 'Product regular price should match POS data' );
	}

	/**
	 * BUG: Miscellaneous product shows $0 price on order receipts and emails.
	 *
	 * When wc_get_product(0) returns a WC_Product object instead of false,
	 * the filter condition `! $product` fails and the price from
	 * _woocommerce_pos_data is never applied.
	 *
	 * @see https://github.com/wcpos/woocommerce-pos/issues/432
	 */
	public function test_order_item_product_overrides_truthy_product_for_misc_item(): void {
		$order = $this->create_pos_order();

		// Create a line item with product_id = 0 (misc product)
		$item = new WC_Order_Item_Product();
		$item->set_name( 'Misc Item' );
		$item->set_quantity( 1 );
		$item->set_product_id( 0 );
		POSLineItemHelper::add_pos_data_to_item(
			$item,
			array(
				'price'         => '4.99',
				'regular_price' => '8.00',
			)
		);
		$item->save();
		$order->add_item( $item );
		$order->save();

		// Simulate wc_get_product(0) returning a WC_Product_Simple with price 0
		// instead of false — this happens in some WC versions/configurations.
		$empty_product = new WC_Product_Simple();
		$product       = apply_filters( 'woocommerce_order_item_product', $empty_product, $item );

		$this->assertInstanceOf( 'WC_Product_Simple', $product );
		$this->assertEquals( '4.99', $product->get_price(), 'Misc product price should come from POS data, not the empty product' );
		$this->assertEquals( '8.00', $product->get_regular_price(), 'Misc product regular_price should come from POS data' );
	}

	/**
	 * Test order_item_product returns existing product unchanged.
	 */
	public function test_order_item_product_returns_existing_product(): void {
		$product = ProductHelper::create_simple_product();
		$order   = OrderHelper::create_order( array( 'product' => $product ) );

		$items = $order->get_items();
		$item  = reset( $items );

		// Get the product from the filter
		$result = apply_filters( 'woocommerce_order_item_product', $product, $item );

		$this->assertEquals( $product->get_id(), $result->get_id(), 'Existing product should be returned unchanged' );
	}

	/**
	 * Test that virtual misc products return needs_shipping = false.
	 */
	public function test_order_item_product_misc_virtual(): void {
		$order = $this->create_pos_order();

		$item = new WC_Order_Item_Product();
		$item->set_name( 'Virtual Misc Item' );
		$item->set_quantity( 1 );
		$item->set_product_id( 0 );
		POSLineItemHelper::add_pos_data_to_item(
			$item,
			array(
				'price'   => '10.00',
				'virtual' => true,
			)
		);
		$item->save();
		$order->add_item( $item );
		$order->save();

		$product = apply_filters( 'woocommerce_order_item_product', false, $item );

		$this->assertInstanceOf( 'WC_Product_Simple', $product );
		$this->assertTrue( $product->is_virtual(), 'Virtual misc product should be virtual' );
		$this->assertFalse( $product->needs_shipping(), 'Virtual misc product should not need shipping' );
	}

	/**
	 * Test that downloadable misc products return is_downloadable = true.
	 */
	public function test_order_item_product_misc_downloadable(): void {
		$order = $this->create_pos_order();

		$item = new WC_Order_Item_Product();
		$item->set_name( 'Downloadable Misc Item' );
		$item->set_quantity( 1 );
		$item->set_product_id( 0 );
		POSLineItemHelper::add_pos_data_to_item(
			$item,
			array(
				'price'        => '5.00',
				'downloadable' => true,
			)
		);
		$item->save();
		$order->add_item( $item );
		$order->save();

		$product = apply_filters( 'woocommerce_order_item_product', false, $item );

		$this->assertInstanceOf( 'WC_Product_Simple', $product );
		$this->assertTrue( $product->is_downloadable(), 'Downloadable misc product should be downloadable' );
	}

	/**
	 * Test that misc products with categories have correct category IDs.
	 */
	public function test_order_item_product_misc_categories(): void {
		$order = $this->create_pos_order();

		$item = new WC_Order_Item_Product();
		$item->set_name( 'Categorized Misc Item' );
		$item->set_quantity( 1 );
		$item->set_product_id( 0 );
		POSLineItemHelper::add_pos_data_to_item(
			$item,
			array(
				'price'      => '20.00',
				'categories' => array(
					array(
						'id'   => 42,
						'name' => 'Clothing',
					),
					array(
						'id'   => 99,
						'name' => 'Accessories',
					),
				),
			)
		);
		$item->save();
		$order->add_item( $item );
		$order->save();

		$product = apply_filters( 'woocommerce_order_item_product', false, $item );

		$this->assertInstanceOf( 'WC_Product_Simple', $product );
		$this->assertEquals( array( 42, 99 ), $product->get_category_ids(), 'Misc product should have category IDs from POS data' );
	}

	/**
	 * MyParcel gets plain WooCommerce's answer (false) for a misc line, not the
	 * ID-0 stand-in that breaks its product cache.
	 *
	 * @see https://github.com/wcpos/woocommerce-pos/issues/2468
	 */
	public function test_order_item_product_myparcel_caller_gets_false_for_misc_item(): void {
		$item = $this->create_misc_item_with_price( '12.00' );

		$product = MyParcel_Caller_Stub::product_for( $item );

		$this->assertFalse( $product );
	}

	/**
	 * MyParcel still gets the real product for a normal line.
	 */
	public function test_order_item_product_myparcel_caller_gets_real_product_for_normal_item(): void {
		$product = ProductHelper::create_simple_product();
		$order   = OrderHelper::create_order( array( 'product' => $product ) );
		$items   = $order->get_items();
		$item    = reset( $items );

		$result = MyParcel_Caller_Stub::product_for( $item );

		$this->assertInstanceOf( 'WC_Product', $result );
		$this->assertSame( $product->get_id(), $result->get_id() );
	}

	/**
	 * Every caller other than MyParcel keeps the misc stand-in and its price.
	 */
	public function test_order_item_product_other_caller_keeps_misc_stand_in(): void {
		$item = $this->create_misc_item_with_price( '12.00' );

		$product = $item->get_product();

		$this->assertInstanceOf( 'WC_Product_Simple', $product );
		$this->assertSame( '12.00', $product->get_price() );
	}

	/**
	 * A MyParcel frame far down the stack (an email sent during a status
	 * transition a MyParcel hook sits under) does not take the stand-in away.
	 */
	public function test_order_item_product_distant_myparcel_frame_keeps_misc_stand_in(): void {
		$item = $this->create_misc_item_with_price( '12.00' );

		$product = MyParcel_Caller_Stub::call(
			function () use ( $item ) {
				return $this->product_via_nested_calls( $item, 12 );
			}
		);

		$this->assertInstanceOf( 'WC_Product_Simple', $product );
		$this->assertSame( '12.00', $product->get_price() );
	}

	/**
	 * Test that orders can be set to pos-open status.
	 */
	public function test_order_can_be_set_to_pos_open(): void {
		$order = OrderHelper::create_order();
		$order->set_status( 'pos-open' );
		$order->save();

		$this->assertEquals( 'pos-open', $order->get_status(), 'Order status should be pos-open' );
	}

	/**
	 * Test that orders can be set to pos-partial status.
	 */
	public function test_order_can_be_set_to_pos_partial(): void {
		$order = OrderHelper::create_order();
		$order->set_status( 'pos-partial' );
		$order->save();

		$this->assertEquals( 'pos-partial', $order->get_status(), 'Order status should be pos-partial' );
	}

	/**
	 * Test order status transition from pos-open to completed.
	 */
	public function test_order_status_transition_pos_open_to_completed(): void {
		$order = $this->create_pos_order( 'pos-open' );

		$order->set_status( 'completed' );
		$order->save();

		$this->assertEquals( 'completed', $order->get_status(), 'Order should transition to completed' );
	}

	/**
	 * Test order status transition from pos-partial to processing.
	 */
	public function test_order_status_transition_pos_partial_to_processing(): void {
		$order = $this->create_pos_order( 'pos-partial' );

		$order->set_status( 'processing' );
		$order->save();

		$this->assertEquals( 'processing', $order->get_status(), 'Order should transition to processing' );
	}

	/**
	 * Test migration from global checkout order_status to per-gateway settings.
	 */
	public function test_migration_global_order_status_to_per_gateway(): void {
		// Set up old-style global checkout order_status.
		update_option( 'woocommerce_pos_settings_checkout', array(
			'order_status' => 'wc-processing',
		) );

		// No per-gateway order_status set.
		update_option( 'woocommerce_pos_settings_payment_gateways', array(
			'default_gateway' => 'pos_cash',
			'gateways'        => array(
				'pos_cash' => array(
					'order'   => 0,
					'enabled' => true,
				),
			),
		) );

		$settings_service = \WCPOS\WooCommercePOS\Services\Settings::instance();
		$gw_settings      = $settings_service->get_payment_gateways_settings();

		// The global value should have been applied to all gateways.
		$this->assertEquals( 'wc-processing', $gw_settings['gateways']['pos_cash']['order_status'] );

		// Approved behaviour change (settings-section-registry plan): reads are pure;
		// the legacy seed persists until a payment-gateways save reflects it.
		$checkout = get_option( 'woocommerce_pos_settings_checkout', array() );
		$this->assertArrayHasKey( 'order_status', $checkout );
	}

	// ==========================================================================
	// DIRECT METHOD CALL TESTS (for line coverage)
	// ==========================================================================

	/**
	 * Direct test: wc_order_statuses method.
	 *
	 * @covers \WCPOS\WooCommercePOS\Orders::wc_order_statuses
	 */
	public function test_direct_wc_order_statuses(): void {
		$orders = new Orders();

		$existing_statuses = array(
			'wc-pending'    => 'Pending payment',
			'wc-processing' => 'Processing',
			'wc-completed'  => 'Completed',
		);

		$result = $orders->wc_order_statuses( $existing_statuses );

		$this->assertArrayHasKey( 'wc-pos-open', $result );
		$this->assertArrayHasKey( 'wc-pos-partial', $result );
		$this->assertStringContainsString( 'POS', $result['wc-pos-open'] );
		$this->assertStringContainsString( 'POS', $result['wc-pos-partial'] );
	}

	/**
	 * Direct test: order_needs_payment for POS orders with zero total.
	 *
	 * @covers \WCPOS\WooCommercePOS\Orders::order_needs_payment
	 */
	public function test_direct_order_needs_payment_zero_total(): void {
		$orders = new Orders();
		$order  = $this->create_pos_order( 'pos-open' );
		$order->set_total( 0 );
		$order->save();

		$result = $orders->order_needs_payment( false, $order, array( 'pending', 'failed' ) );

		$this->assertTrue( $result, 'Zero total POS order should need payment' );
	}

	/**
	 * Direct test: order_needs_payment for POS partial orders.
	 *
	 * @covers \WCPOS\WooCommercePOS\Orders::order_needs_payment
	 */
	public function test_direct_order_needs_payment_pos_partial(): void {
		$orders = new Orders();
		$order  = $this->create_pos_order( 'pos-partial' );
		$order->set_total( 0 );
		$order->save();

		$result = $orders->order_needs_payment( false, $order, array( 'pending', 'failed' ) );

		$this->assertTrue( $result, 'Zero total pos-partial order should need payment' );
	}

	/**
	 * Direct test: order_needs_payment returns original for non-POS orders.
	 *
	 * @covers \WCPOS\WooCommercePOS\Orders::order_needs_payment
	 */
	public function test_direct_order_needs_payment_non_pos(): void {
		$orders = new Orders();
		$order  = OrderHelper::create_order();
		$order->set_status( 'pending' );
		$order->save();

		$result = $orders->order_needs_payment( true, $order, array( 'pending' ) );

		$this->assertTrue( $result );
	}

	/**
	 * Direct test: valid_order_statuses_for_payment.
	 *
	 * @covers \WCPOS\WooCommercePOS\Orders::valid_order_statuses_for_payment
	 */
	public function test_direct_valid_order_statuses_for_payment(): void {
		$orders = new Orders();
		$order  = $this->create_pos_order();

		$result = $orders->valid_order_statuses_for_payment( array( 'pending', 'failed' ), $order );

		$this->assertContains( 'pos-open', $result );
		$this->assertContains( 'pos-partial', $result );
		$this->assertContains( 'pending', $result );
		$this->assertContains( 'failed', $result );
	}

	/**
	 * Direct test: valid_order_statuses_for_payment_complete.
	 *
	 * @covers \WCPOS\WooCommercePOS\Orders::valid_order_statuses_for_payment_complete
	 */
	public function test_direct_valid_order_statuses_for_payment_complete(): void {
		$orders = new Orders();
		$order  = $this->create_pos_order();

		$result = $orders->valid_order_statuses_for_payment_complete( array( 'on-hold', 'pending', 'failed' ), $order );

		$this->assertContains( 'pos-open', $result );
		$this->assertContains( 'pos-partial', $result );
	}

	/**
	 * Direct test: payment_complete_order_status during POS request.
	 *
	 * @covers \WCPOS\WooCommercePOS\Orders::payment_complete_order_status
	 */
	public function test_direct_payment_complete_order_status_pos_request(): void {
		update_option(
			'woocommerce_pos_settings_payment_gateways',
			array(
				'default_gateway' => 'pos_cash',
				'gateways'        => array(
					'pos_cash' => array(
						'order'        => 0,
						'enabled'      => true,
						'order_status' => 'wc-completed',
					),
				),
			)
		);

		$orders = new Orders();
		$order  = $this->create_pos_order();
		$order->set_payment_method( 'pos_cash' );
		$order->save();

		$_REQUEST['pos']         = '1';
		$_SERVER['HTTP_X_WCPOS'] = '1';

		$result = $orders->payment_complete_order_status( 'processing', $order->get_id(), $order );

		unset( $_REQUEST['pos'], $_SERVER['HTTP_X_WCPOS'] );

		$this->assertEquals( 'completed', $result );
	}

	/**
	 * Direct test: hidden_order_itemmeta.
	 *
	 * @covers \WCPOS\WooCommercePOS\Orders::hidden_order_itemmeta
	 */
	public function test_direct_hidden_order_itemmeta(): void {
		$orders        = new Orders();
		$existing_meta = array( '_product_id', '_variation_id' );

		$result = $orders->hidden_order_itemmeta( $existing_meta );

		$this->assertContains( '_woocommerce_pos_uuid', $result );
		$this->assertContains( '_woocommerce_pos_tax_status', $result );
		$this->assertContains( '_woocommerce_pos_data', $result );
		$this->assertContains( '_product_id', $result );
		$this->assertContains( '_variation_id', $result );
	}

	/**
	 * Direct test: order_item_product creates product for misc items.
	 *
	 * @covers \WCPOS\WooCommercePOS\Orders::order_item_product
	 */
	public function test_direct_order_item_product_misc_item(): void {
		$orders = new Orders();

		$item = new WC_Order_Item_Product();
		$item->set_name( 'Direct Test Item' );
		$item->set_quantity( 1 );
		$item->set_product_id( 0 );
		$item->add_meta_data( '_sku', 'DIRECT-001' );
		POSLineItemHelper::add_pos_data_to_item(
			$item,
			array(
				'price'         => '25.00',
				'regular_price' => '30.00',
			)
		);
		$item->save();

		$result = $orders->order_item_product( false, $item );

		$this->assertInstanceOf( 'WC_Product_Simple', $result );
		$this->assertEquals( 'Direct Test Item', $result->get_name() );
		$this->assertEquals( 'DIRECT-001', $result->get_sku() );
		$this->assertEquals( '25.00', $result->get_price() );
		$this->assertEquals( '30.00', $result->get_regular_price() );
	}

	/**
	 * Direct test: order_item_product returns existing product.
	 *
	 * @covers \WCPOS\WooCommercePOS\Orders::order_item_product
	 */
	public function test_direct_order_item_product_existing(): void {
		$orders  = new Orders();
		$product = ProductHelper::create_simple_product();
		$order   = OrderHelper::create_order( array( 'product' => $product ) );

		$items = $order->get_items();
		$item  = reset( $items );

		$result = $orders->order_item_product( $product, $item );

		$this->assertEquals( $product->get_id(), $result->get_id() );
	}

	/**
	 * Direct test: get_tax_location for billing.
	 *
	 * @covers \WCPOS\WooCommercePOS\Orders::get_tax_location
	 */
	public function test_direct_get_tax_location_billing(): void {
		$orders = new Orders();
		$order  = $this->create_pos_order();
		$order->update_meta_data( '_woocommerce_pos_tax_based_on', 'billing' );
		$order->set_billing_country( 'AU' );
		$order->set_billing_state( 'VIC' );
		$order->set_billing_postcode( '3000' );
		$order->set_billing_city( 'Melbourne' );
		$order->save();

		$args = array(
			'country'  => '',
			'state'    => '',
			'postcode' => '',
			'city'     => '',
		);

		$result = $orders->get_tax_location( $args, $order );

		$this->assertEquals( 'AU', $result['country'] );
		$this->assertEquals( 'VIC', $result['state'] );
		$this->assertEquals( '3000', $result['postcode'] );
		$this->assertEquals( 'Melbourne', $result['city'] );
	}

	/**
	 * Direct test: get_tax_location for shipping.
	 *
	 * @covers \WCPOS\WooCommercePOS\Orders::get_tax_location
	 */
	public function test_direct_get_tax_location_shipping(): void {
		$orders = new Orders();
		$order  = $this->create_pos_order();
		$order->update_meta_data( '_woocommerce_pos_tax_based_on', 'shipping' );
		$order->set_shipping_country( 'NZ' );
		$order->set_shipping_state( 'AUK' );
		$order->set_shipping_postcode( '1010' );
		$order->set_shipping_city( 'Auckland' );
		$order->save();

		$args = array(
			'country'  => '',
			'state'    => '',
			'postcode' => '',
			'city'     => '',
		);

		$result = $orders->get_tax_location( $args, $order );

		$this->assertEquals( 'NZ', $result['country'] );
		$this->assertEquals( 'AUK', $result['state'] );
		$this->assertEquals( '1010', $result['postcode'] );
		$this->assertEquals( 'Auckland', $result['city'] );
	}

	/**
	 * Direct test: get_tax_location for base location.
	 *
	 * @covers \WCPOS\WooCommercePOS\Orders::get_tax_location
	 */
	public function test_direct_get_tax_location_base(): void {
		// Set base country
		update_option( 'woocommerce_default_country', 'US:CA' );

		$orders = new Orders();
		$order  = $this->create_pos_order();
		$order->update_meta_data( '_woocommerce_pos_tax_based_on', 'base' );
		$order->save();

		$args = array(
			'country'  => '',
			'state'    => '',
			'postcode' => '',
			'city'     => '',
		);

		$result = $orders->get_tax_location( $args, $order );

		$this->assertEquals( 'US', $result['country'] );
	}

	/**
	 * Direct test: get_tax_location returns original for non-POS orders.
	 *
	 * @covers \WCPOS\WooCommercePOS\Orders::get_tax_location
	 */
	public function test_direct_get_tax_location_non_pos(): void {
		$orders = new Orders();
		$order  = OrderHelper::create_order();
		$order->set_status( 'pending' );
		$order->save();

		$args = array(
			'country'  => 'JP',
			'state'    => 'TK',
			'postcode' => '100-0001',
			'city'     => 'Tokyo',
		);

		$result = $orders->get_tax_location( $args, $order );

		$this->assertEquals( $args, $result, 'Non-POS order should return original args' );
	}

	/**
	 * Saving an order-item product object must not mutate DB price meta or duplicate postmeta.
	 *
	 * This simulates stock update paths that call $item->get_product() and then
	 * save the returned product object.
	 */
	public function test_order_item_product_save_does_not_persist_sale_price(): void {
		global $wpdb;

		$product = ProductHelper::create_simple_product(
			array(
				'regular_price' => 25,
				'price'         => 25,
			)
		);
		$original_id = $product->get_id();
		add_post_meta( $original_id, '_wpcom_is_markdown', '1', true );

		// Verify no sale_price initially.
		$this->assertEquals( '', $product->get_sale_price(), 'Product should have no sale_price initially' );
		$meta_rows_before = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s",
				$original_id,
				'_wpcom_is_markdown'
			)
		);

		$order = wc_create_order();
		$order->update_meta_data( '_pos', '1' );
		$order->set_created_via( 'woocommerce-pos' );
		$order->set_status( 'pos-open' );

		$item = new WC_Order_Item_Product();
		$item->set_product( $product );
		$item->set_quantity( 1 );
		$item->set_subtotal( 25 );
		$item->set_total( 20 );
		POSLineItemHelper::add_pos_data_to_item(
			$item,
			array(
				'price'         => '20.00',
				'regular_price' => '25.00',
			)
		);
		$order->add_item( $item );
		$order->calculate_totals( false );
		$order->save();

		// Get the filtered product (simulates what wc_reduce_stock_levels does).
		$items           = $order->get_items();
		$first_item      = reset( $items );
		$filtered_product = $first_item->get_product();

		// Returned product should keep catalog sale state untouched.
		$this->assertEquals( '', $filtered_product->get_sale_price(), 'Returned product should not be mutated with POS sale_price' );

		// The product keeps its real ID (needed by WC stock functions).
		$this->assertEquals( $original_id, $filtered_product->get_id(), 'Filtered product should keep its original ID' );

		// Simulate what wc_update_product_stock() does: save the filtered product.
		$filtered_product->save();
		$meta_rows_after = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s",
				$original_id,
				'_wpcom_is_markdown'
			)
		);

		// Reload from DB and verify sale_price was NOT persisted.
		$db_product = wc_get_product( $original_id );
		$this->assertEquals( '', $db_product->get_sale_price(), 'DB sale_price must not be set after saving filtered product' );
		$this->assertEquals( '25', $db_product->get_price(), 'DB price must remain at original value' );
		$this->assertEquals( $meta_rows_before, $meta_rows_after, 'Saving returned product must not duplicate unrelated postmeta rows' );
	}

	/**
	 * Stock-reduction lifecycle must not duplicate unrelated product postmeta.
	 *
	 * Simulates WooCommerce stock handling paths that call get_product() on order
	 * items and then save product objects while reducing stock.
	 */
	public function test_stock_reduction_lifecycle_does_not_duplicate_postmeta(): void {
		global $wpdb;

		$product = ProductHelper::create_simple_product(
			array(
				'regular_price' => 25,
				'price'         => 25,
				'manage_stock'  => true,
				'stock_quantity' => 20,
			)
		);
		$product_id = $product->get_id();
		add_post_meta( $product_id, '_wpcom_is_markdown', '1', true );

		$meta_rows_before = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s",
				$product_id,
				'_wpcom_is_markdown'
			)
		);

		$order = wc_create_order();
		$order->update_meta_data( '_pos', '1' );
		$order->set_created_via( 'woocommerce-pos' );
		$order->set_status( 'pending' );

		$item = new WC_Order_Item_Product();
		$item->set_product( $product );
		$item->set_quantity( 1 );
		$item->set_subtotal( 25 );
		$item->set_total( 20 );
		POSLineItemHelper::add_pos_data_to_item(
			$item,
			array(
				'price'         => '20.00',
				'regular_price' => '25.00',
				'tax_status'    => 'none',
			)
		);
		$order->add_item( $item );
		$order->calculate_totals( false );
		$order->save();

		// Trigger stock reduction via normal status transition path.
		$order->set_status( 'processing' );
		$order->save();

		$meta_rows_after_processing = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s",
				$product_id,
				'_wpcom_is_markdown'
			)
		);
		$this->assertEquals( $meta_rows_before, $meta_rows_after_processing, 'Processing transition must not duplicate product meta.' );

		// A second transition should remain safe as well.
		$order->set_status( 'completed' );
		$order->save();

		$meta_rows_after_completed = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s",
				$product_id,
				'_wpcom_is_markdown'
			)
		);
		$this->assertEquals( $meta_rows_before, $meta_rows_after_completed, 'Completed transition must not duplicate product meta.' );
	}

	/**
	 * Direct test: order_item_product with invalid JSON data.
	 *
	 * @covers \WCPOS\WooCommercePOS\Orders::order_item_product
	 */
	public function test_direct_order_item_product_invalid_json(): void {
		$orders = new Orders();

		$item = new WC_Order_Item_Product();
		$item->set_name( 'Invalid JSON Item' );
		$item->set_quantity( 1 );
		$item->set_product_id( 0 );
		$item->add_meta_data( '_woocommerce_pos_data', 'invalid json {' );
		$item->save();

		$result = $orders->order_item_product( false, $item );

		// Should still create a product, just without the POS data
		$this->assertInstanceOf( 'WC_Product_Simple', $result );
		$this->assertEquals( 'Invalid JSON Item', $result->get_name() );
	}

	/**
	 * Direct test: constructor registers all filters.
	 *
	 * @covers \WCPOS\WooCommercePOS\Orders::__construct
	 */
	public function test_direct_constructor_registers_filters(): void {
		$orders = new Orders();

		$this->assertNotFalse( has_filter( 'wc_order_statuses', array( $orders, 'wc_order_statuses' ) ) );
		$this->assertNotFalse( has_filter( 'woocommerce_order_needs_payment', array( $orders, 'order_needs_payment' ) ) );
		$this->assertNotFalse( has_filter( 'woocommerce_valid_order_statuses_for_payment', array( $orders, 'valid_order_statuses_for_payment' ) ) );
		$this->assertNotFalse( has_filter( 'woocommerce_valid_order_statuses_for_payment_complete', array( $orders, 'valid_order_statuses_for_payment_complete' ) ) );
		$this->assertNotFalse( has_filter( 'woocommerce_payment_complete_order_status', array( $orders, 'payment_complete_order_status' ) ) );
		$this->assertSame( 11, has_filter( 'woocommerce_payment_complete_order_status', array( $orders, 'cod_payment_complete_order_status' ) ) );
		$this->assertNotFalse( has_filter( 'woocommerce_bacs_process_payment_order_status', array( $orders, 'offline_process_payment_order_status' ) ) );
		$this->assertNotFalse( has_filter( 'woocommerce_cheque_process_payment_order_status', array( $orders, 'offline_process_payment_order_status' ) ) );
		$this->assertNotFalse( has_filter( 'woocommerce_cod_process_payment_order_status', array( $orders, 'offline_process_payment_order_status' ) ) );
		$this->assertNotFalse( has_filter( 'woocommerce_hidden_order_itemmeta', array( $orders, 'hidden_order_itemmeta' ) ) );
		$this->assertNotFalse( has_filter( 'woocommerce_order_item_product', array( $orders, 'order_item_product' ) ) );
		$this->assertNotFalse( has_filter( 'woocommerce_order_get_tax_location', array( $orders, 'get_tax_location' ) ) );
		$this->assertNotFalse( has_filter( 'woocommerce_coupon_get_items_to_validate', array( $orders, 'coupon_get_items_to_validate' ) ) );
	}

	/**
	 * A gateway that settles without calling payment_complete() gets the status
	 * configured for it, so the till can finish the sale.
	 *
	 * This is the generic form of the bacs/cheque/cod handling: those three are
	 * hooked by name only because they happen to expose
	 * woocommerce_{id}_process_payment_order_status. Any other gateway of the same
	 * shape (quote, invoice, purchase order) previously stranded the order at
	 * pos-open.
	 *
	 * @covers \WCPOS\WooCommercePOS\Orders::apply_unpaid_gateway_order_status
	 */
	public function test_unpaid_gateway_success_applies_configured_order_status(): void {
		// Arrange.
		$this->set_gateway_settings( 'acme_quotes', 'wc-on-hold' );
		$order = $this->create_pos_order( 'pos-open' );
		$order->set_payment_method( 'acme_quotes' );
		$order->save();

		$_REQUEST['pos']         = '1';
		$_SERVER['HTTP_X_WCPOS'] = '1';

		// Act.
		$result = apply_filters(
			'woocommerce_payment_successful_result',
			$this->finished_result( $order ),
			$order->get_id()
		);

		// Assert.
		$fresh = wc_get_order( $order->get_id() );
		$this->assertSame( 'on-hold', $fresh->get_status() );
		$this->assertSame( $this->finished_result( $order ), $result, 'The filter must pass the result through untouched.' );
	}

	/**
	 * Only a cashier gets the configured till status for an unpaid order.
	 *
	 * @covers \WCPOS\WooCommercePOS\Orders::apply_unpaid_gateway_order_status
	 */
	public function test_unpaid_gateway_success_without_a_cashier_leaves_the_order_open(): void {
		// Arrange.
		$this->set_gateway_settings( 'acme_quotes', 'wc-on-hold' );
		$order = $this->create_pos_order( 'pos-open' );
		$order->set_payment_method( 'acme_quotes' );
		$order->save();

		$_REQUEST['pos']         = '1';
		$_SERVER['HTTP_X_WCPOS'] = '1';
		wp_set_current_user( 0 );

		// Act.
		$result = apply_filters(
			'woocommerce_payment_successful_result',
			$this->finished_result( $order ),
			$order->get_id()
		);

		// Assert.
		$fresh = wc_get_order( $order->get_id() );
		$this->assertSame( 'pos-open', $fresh->get_status() );
		$this->assertNull( $fresh->get_date_paid() );
		$this->assertSame( $this->finished_result( $order ), $result, 'The filter must pass the result through untouched.' );
	}

	/**
	 * A cashier token alone is enough to apply the configured status to an unpaid order.
	 *
	 * @covers \WCPOS\WooCommercePOS\Orders::apply_unpaid_gateway_order_status
	 */
	public function test_unpaid_gateway_success_with_a_cashier_token_applies_configured_order_status(): void {
		// Arrange.
		$this->set_gateway_settings( 'acme_quotes', 'wc-on-hold' );
		$order = $this->create_pos_order( 'pos-open' );
		$order->set_payment_method( 'acme_quotes' );
		$order->save();

		$_REQUEST['pos']         = '1';
		$_SERVER['HTTP_X_WCPOS'] = '1';

		$cashier = $this->factory->user->create_and_get( array( 'role' => 'administrator' ) );
		$token   = Auth::instance()->generate_access_token( $cashier );
		$this->assertIsString( $token );
		$_GET['token'] = $token;
		wp_set_current_user( 0 );

		try {
			$this->assertSame( 0, get_current_user_id() );

			// Act.
			$result = apply_filters(
				'woocommerce_payment_successful_result',
				$this->finished_result( $order ),
				$order->get_id()
			);
		} finally {
			unset( $_GET['token'] );
		}

		// Assert.
		$fresh = wc_get_order( $order->get_id() );
		$this->assertSame( 'on-hold', $fresh->get_status() );
		$this->assertNull( $fresh->get_date_paid() );
		$this->assertSame( $this->finished_result( $order ), $result, 'The filter must pass the result through untouched.' );
	}

	/**
	 * The order is not paid, so no date_paid may be stamped.
	 *
	 * WCPOS filters woocommerce_payment_complete_order_status to the configured
	 * status, which makes WooCommerce treat that status as "paid" — so
	 * WC_Order::set_status() would stamp date_paid and book an unpaid order as
	 * revenue.
	 *
	 * @covers \WCPOS\WooCommercePOS\Orders::apply_unpaid_gateway_order_status
	 */
	public function test_unpaid_gateway_success_does_not_stamp_date_paid(): void {
		// Arrange.
		$this->set_gateway_settings( 'acme_quotes', 'wc-on-hold' );
		$order = $this->create_pos_order( 'pos-open' );
		$order->set_payment_method( 'acme_quotes' );
		$order->save();

		$_REQUEST['pos']         = '1';
		$_SERVER['HTTP_X_WCPOS'] = '1';

		// Act.
		apply_filters( 'woocommerce_payment_successful_result', $this->finished_result( $order ), $order->get_id() );

		// Assert.
		$fresh = wc_get_order( $order->get_id() );
		$this->assertSame( 'on-hold', $fresh->get_status() );
		$this->assertNull( $fresh->get_date_paid(), 'An unpaid gateway must not stamp date_paid.' );
	}

	/**
	 * No payment was taken, so the ledger must not say it was.
	 *
	 * On the order-pay request the webview passthrough is armed for this order
	 * before the gateway runs, and a transition to a paid status while it is
	 * armed reads as an offline tender. The configured status is applied after
	 * the gateway answered, so it must not mint a captured row.
	 *
	 * @covers \WCPOS\WooCommercePOS\Orders::apply_unpaid_gateway_order_status
	 */
	public function test_unpaid_gateway_success_does_not_mint_webview_ledger_row(): void {
		// Arrange.
		Webview_Passthrough::register_hooks();
		$this->set_gateway_settings( 'acme_quotes', 'wc-completed' );
		$order = $this->create_pos_order( 'pos-open' );
		$order->set_payment_method( 'acme_quotes' );
		$order->set_total( '92.95' );
		$order->save();

		$_REQUEST['pos']         = '1';
		$_SERVER['HTTP_X_WCPOS'] = '1';

		// Act: the pay form arms the passthrough, then the gateway returns success to the received page.
		do_action( 'woocommerce_before_pay_action', $order );
		apply_filters( 'woocommerce_payment_successful_result', $this->finished_result( $order ), $order->get_id() );

		// Assert.
		$fresh = wc_get_order( $order->get_id() );
		$this->assertSame( 'completed', $fresh->get_status() );
		$this->assertNull( $fresh->get_date_paid(), 'An unpaid gateway must not stamp date_paid.' );
		$this->assertSame( array(), Ledger::instance()->read( $fresh ), 'An unpaid gateway must not mint a captured ledger row.' );
	}

	/**
	 * Data provider: offline gateways landing on a status WooCommerce does not call paid.
	 *
	 * @return array[]
	 */
	public function offline_gateway_unpaid_configured_status_provider(): array {
		return array(
			'bacs → pending (pay by invoice)' => array( 'bacs', 'on-hold', 'wc-pending', 'pending' ),
			'bacs → on-hold'                  => array( 'bacs', 'on-hold', 'wc-on-hold', 'on-hold' ),
			'cheque → on-hold'                => array( 'cheque', 'on-hold', 'wc-on-hold', 'on-hold' ),
		);
	}

	/**
	 * An offline gateway takes no money at the till. When its configured status is
	 * one WooCommerce does not call paid, applying it must not stamp date_paid.
	 *
	 * WCPOS's payment_complete_order_status() reports the configured status as the
	 * order's paid status, so WC_Order::set_status() — called by the gateway's own
	 * update_status() — would otherwise stamp date_paid on a pending or on-hold
	 * order and book it as revenue.
	 *
	 * @dataProvider offline_gateway_unpaid_configured_status_provider
	 *
	 * @covers \WCPOS\WooCommercePOS\Orders::offline_process_payment_order_status
	 *
	 * @param string $gateway_id     Gateway id.
	 * @param string $default_status The status the gateway would apply on its own.
	 * @param string $configured     The stored POS status, with prefix.
	 * @param string $expected       The status the order lands on.
	 */
	public function test_offline_gateway_landing_on_unpaid_configured_status_does_not_stamp_date_paid( string $gateway_id, string $default_status, string $configured, string $expected ): void {
		// Arrange.
		$this->set_gateway_settings( $gateway_id, $configured );
		$order = $this->create_pos_order( 'pos-open' );
		$order->set_payment_method( $gateway_id );
		$order->save();

		$_REQUEST['pos']         = '1';
		$_SERVER['HTTP_X_WCPOS'] = '1';

		// Act: what WC_Gateway_BACS::process_payment() does with the filtered status.
		$status = apply_filters( 'woocommerce_' . $gateway_id . '_process_payment_order_status', $default_status, $order );
		$order->update_status( $status, 'Awaiting payment' );

		// Assert.
		$fresh = wc_get_order( $order->get_id() );
		$this->assertSame( $expected, $fresh->get_status() );
		$this->assertNull( $fresh->get_date_paid(), 'No money was taken, so date_paid must stay unset.' );
	}

	/**
	 * A configured status WooCommerce itself calls paid keeps WooCommerce's own
	 * behaviour: core stamps date_paid for COD landing on processing, and so do we.
	 *
	 * @covers \WCPOS\WooCommercePOS\Orders::offline_process_payment_order_status
	 */
	public function test_offline_gateway_landing_on_paid_configured_status_still_stamps_date_paid(): void {
		// Arrange.
		$this->set_gateway_settings( 'cod', 'wc-completed' );
		$order = $this->create_pos_order( 'pos-open' );
		$order->set_payment_method( 'cod' );
		$order->save();

		$_REQUEST['pos']         = '1';
		$_SERVER['HTTP_X_WCPOS'] = '1';

		// Act.
		$status = apply_filters( 'woocommerce_cod_process_payment_order_status', 'processing', $order );
		$order->update_status( $status, 'Payment to be made upon delivery.' );

		// Assert.
		$fresh = wc_get_order( $order->get_id() );
		$this->assertSame( 'completed', $fresh->get_status() );
		$this->assertNotNull( $fresh->get_date_paid(), 'A paid status keeps WooCommerce\'s own date_paid stamp.' );
	}

	/**
	 * Data provider: stored statuses WooCommerce does not call paid, as a gateway
	 * with no dedicated suppression would land them.
	 *
	 * @return array[]
	 */
	public function stored_unpaid_status_provider(): array {
		return array(
			'pending'   => array( 'wc-pending', 'pending' ),
			'on-hold'   => array( 'wc-on-hold', 'on-hold' ),
			'failed'    => array( 'wc-failed', 'failed' ),
			'cancelled' => array( 'wc-cancelled', 'cancelled' ),
		);
	}

	/**
	 * Any gateway that lands a POS order on its stored unpaid status with its own
	 * update_status() must not stamp date_paid.
	 *
	 * Only bacs, cheque and cod have a dedicated suppression; a third-party
	 * gateway's update_status() on the order-pay page reaches
	 * WC_Order::maybe_set_date_paid() after the status prop has moved, where
	 * payment_complete_order_status() used to answer the stored status and
	 * WooCommerce stamped date_paid on a sale nobody paid.
	 *
	 * @dataProvider stored_unpaid_status_provider
	 *
	 * @covers \WCPOS\WooCommercePOS\Orders::payment_complete_order_status
	 *
	 * @param string $configured The stored POS status, with prefix.
	 * @param string $expected   The status the order lands on.
	 */
	public function test_gateway_landing_pos_order_on_stored_unpaid_status_does_not_stamp_date_paid( string $configured, string $expected ): void {
		$this->with_stub_gateway(
			'acme_invoice',
			array( 'products' ),
			function () use ( $configured, $expected ): void {
				// Arrange.
				$this->set_gateway_settings( 'acme_invoice', $configured );
				$order = $this->create_pos_order( 'pos-open' );
				$order->set_payment_method( 'acme_invoice' );
				$order->save();

				$_REQUEST['pos']         = '1';
				$_SERVER['HTTP_X_WCPOS'] = '1';

				// Act: what a third-party gateway's process_payment() does.
				$order->update_status( $expected, 'Awaiting payment' );

				// Assert.
				$fresh = wc_get_order( $order->get_id() );
				$this->assertSame( $expected, $fresh->get_status() );
				$this->assertNull( $fresh->get_date_paid( 'edit' ), 'No money was taken, so date_paid must stay unset.' );
			}
		);
	}

	/**
	 * The answer to payment_complete() is unchanged: it asks while the order still
	 * reads pos-open and has stamped date_paid itself, so a stored unpaid status
	 * still books a real payment and the order still lands on the stored status.
	 *
	 * @covers \WCPOS\WooCommercePOS\Orders::payment_complete_order_status
	 */
	public function test_payment_complete_with_stored_unpaid_status_still_stamps_date_paid(): void {
		$this->with_stub_gateway(
			'acme_invoice',
			array( 'products' ),
			function (): void {
				// Arrange.
				$this->set_gateway_settings( 'acme_invoice', 'wc-pending' );
				$order = $this->create_pos_order( 'pos-open' );
				$order->set_payment_method( 'acme_invoice' );
				$order->save();

				$_REQUEST['pos']         = '1';
				$_SERVER['HTTP_X_WCPOS'] = '1';

				// Act.
				$order->payment_complete( 'txn_123' );

				// Assert.
				$fresh = wc_get_order( $order->get_id() );
				$this->assertSame( 'pending', $fresh->get_status(), 'payment_complete() still lands on the stored status.' );
				$this->assertNotNull( $fresh->get_date_paid( 'edit' ), 'payment_complete() books the payment itself.' );
			}
		);
	}

	/**
	 * A payment_complete() on an order already sitting on its stored unpaid status
	 * (an async gateway's webhook confirming an on-hold order) keeps that status:
	 * date_paid is already stamped when the filter is asked, so the stored status
	 * is answered and set_status() is not handed '' to fall back to pending.
	 *
	 * @covers \WCPOS\WooCommercePOS\Orders::payment_complete_order_status
	 */
	public function test_payment_complete_on_order_already_on_stored_unpaid_status_keeps_that_status(): void {
		$this->with_stub_gateway(
			'acme_invoice',
			array( 'products' ),
			function (): void {
				// Arrange.
				$this->set_gateway_settings( 'acme_invoice', 'wc-on-hold' );
				$order = $this->create_pos_order( 'on-hold' );
				$order->set_payment_method( 'acme_invoice' );
				$order->save();
				$this->assertNull( wc_get_order( $order->get_id() )->get_date_paid( 'edit' ) );

				$_REQUEST['pos']         = '1';
				$_SERVER['HTTP_X_WCPOS'] = '1';

				// Act.
				$order->payment_complete( 'txn_456' );

				// Assert.
				$fresh = wc_get_order( $order->get_id() );
				$this->assertSame( 'on-hold', $fresh->get_status(), 'The order must not fall back to pending.' );
				$this->assertNotNull( $fresh->get_date_paid( 'edit' ) );
			}
		);
	}

	/**
	 * A stored status WooCommerce itself calls paid is unchanged: landing on it
	 * stamps date_paid, as core does.
	 *
	 * @covers \WCPOS\WooCommercePOS\Orders::payment_complete_order_status
	 */
	public function test_gateway_landing_pos_order_on_stored_paid_status_still_stamps_date_paid(): void {
		$this->with_stub_gateway(
			'acme_invoice',
			array( 'products' ),
			function (): void {
				// Arrange.
				$this->set_gateway_settings( 'acme_invoice', 'wc-completed' );
				$order = $this->create_pos_order( 'pos-open' );
				$order->set_payment_method( 'acme_invoice' );
				$order->save();

				$_REQUEST['pos']         = '1';
				$_SERVER['HTTP_X_WCPOS'] = '1';

				// Act.
				$order->update_status( 'completed' );

				// Assert.
				$fresh = wc_get_order( $order->get_id() );
				$this->assertSame( 'completed', $fresh->get_status() );
				$this->assertNotNull( $fresh->get_date_paid( 'edit' ), 'A paid status keeps WooCommerce\'s own date_paid stamp.' );
			}
		);
	}

	/**
	 * An armed suppression must let a real payment keep the configured status.
	 */
	public function test_offline_gateway_date_paid_suppression_lets_a_payment_complete_through_on_an_order_at_the_configured_status(): void {
		// Arrange.
		$this->set_gateway_settings( 'bacs', 'wc-on-hold' );
		$order = $this->create_pos_order( 'on-hold' );
		$order->set_payment_method( 'bacs' );
		$order->save();
		$this->assertNull( wc_get_order( $order->get_id() )->get_date_paid( 'edit' ) );

		$_REQUEST['pos']         = '1';
		$_SERVER['HTTP_X_WCPOS'] = '1';

		// Act.
		apply_filters( 'woocommerce_bacs_process_payment_order_status', 'on-hold', $order ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce core hook.
		$order->payment_complete( 'txn_789' );

		// Assert.
		$fresh = wc_get_order( $order->get_id() );
		$this->assertSame( 'on-hold', $fresh->get_status() );
		$this->assertNotNull( $fresh->get_date_paid( 'edit' ) );
	}

	/**
	 * The suppression lasts for the gateway's status write only; it must not sit on
	 * the filter afterwards, where it would reach a later payment on the same order.
	 *
	 * @covers \WCPOS\WooCommercePOS\Orders::offline_process_payment_order_status
	 */
	public function test_offline_gateway_date_paid_suppression_is_released_after_the_status_write(): void {
		global $wp_filter;

		// Arrange.
		$this->set_gateway_settings( 'bacs', 'wc-pending' );
		$order = $this->create_pos_order( 'pos-open' );
		$order->set_payment_method( 'bacs' );
		$order->save();

		$_REQUEST['pos']         = '1';
		$_SERVER['HTTP_X_WCPOS'] = '1';

		$callbacks_before = isset( $wp_filter['woocommerce_payment_complete_order_status'] )
			? \count( $wp_filter['woocommerce_payment_complete_order_status']->callbacks[ PHP_INT_MAX ] ?? array() )
			: 0;

		// Act.
		$status = apply_filters( 'woocommerce_bacs_process_payment_order_status', 'on-hold', $order );
		$this->assertGreaterThan(
			$callbacks_before,
			\count( $wp_filter['woocommerce_payment_complete_order_status']->callbacks[ PHP_INT_MAX ] ?? array() ),
			'The suppression is armed between the filter and the status write.'
		);
		$order->update_status( $status, 'Awaiting payment' );

		// Assert.
		$this->assertSame(
			$callbacks_before,
			\count( $wp_filter['woocommerce_payment_complete_order_status']->callbacks[ PHP_INT_MAX ] ?? array() ),
			'The suppression must come off once the order is saved.'
		);
		$this->assertNull( wc_get_order( $order->get_id() )->get_date_paid() );
	}

	/**
	 * A save with no status transition still releases the suppression: the
	 * after-save hook fires for every save, not only for a status change.
	 *
	 * @covers \WCPOS\WooCommercePOS\Orders::release_paid_date_suppression_after_save
	 */
	public function test_offline_gateway_date_paid_suppression_is_released_by_a_save_without_transition(): void {
		global $wp_filter;

		// Arrange: the order already sits on the configured status.
		$this->set_gateway_settings( 'bacs', 'wc-pending' );
		$order = $this->create_pos_order( 'pending' );
		$order->set_payment_method( 'bacs' );
		$order->save();

		$_REQUEST['pos']         = '1';
		$_SERVER['HTTP_X_WCPOS'] = '1';

		// Earlier cases in this class run the offline filter without ever saving, so
		// the plugin's Orders instance can carry their armed entries into this test
		// (the WP test case restores $wp_filter between tests, not object state) —
		// with their shutdown hook already wiped. Arm once to re-register that hook,
		// then release everything the way a request end would, so the hook count
		// below is about THIS order only.
		apply_filters( 'woocommerce_bacs_process_payment_order_status', 'on-hold', $order );
		$this->assertGreaterThan( 0, $this->run_wcpos_shutdown_releases() );

		$callbacks_before  = \count( $wp_filter['woocommerce_payment_complete_order_status']->callbacks[ PHP_INT_MAX ] ?? array() );
		$after_save_before = isset( $wp_filter['woocommerce_after_order_object_save'] )
			? \count( $wp_filter['woocommerce_after_order_object_save']->callbacks[10] ?? array() )
			: 0;

		// Act: the gateway's update_status() to the same status is a save with no transition.
		$status = apply_filters( 'woocommerce_bacs_process_payment_order_status', 'on-hold', $order );
		$order->update_status( $status, 'Awaiting payment' );

		// Assert.
		$this->assertSame( 'pending', $status );
		$this->assertSame(
			$callbacks_before,
			\count( $wp_filter['woocommerce_payment_complete_order_status']->callbacks[ PHP_INT_MAX ] ?? array() ),
			'A save without a transition must still release the suppression.'
		);
		$this->assertSame(
			$after_save_before,
			\count( $wp_filter['woocommerce_after_order_object_save']->callbacks[10] ?? array() ),
			'The after-save release hook must come off with the last suppression.'
		);
	}

	/**
	 * A save before the gateway's status write must not release the suppression.
	 *
	 * A later callback on the same process-payment filter may persist gateway
	 * metadata with $order->save() before the gateway calls update_status().
	 * Releasing on that save would let the status write stamp date_paid after all.
	 *
	 * @covers \WCPOS\WooCommercePOS\Orders::release_paid_date_suppression_after_save
	 */
	public function test_offline_gateway_date_paid_suppression_survives_a_save_before_the_status_write(): void {
		global $wp_filter;

		// Arrange.
		$this->set_gateway_settings( 'bacs', 'wc-pending' );
		$order = $this->create_pos_order( 'pos-open' );
		$order->set_payment_method( 'bacs' );
		$order->save();

		$_REQUEST['pos']         = '1';
		$_SERVER['HTTP_X_WCPOS'] = '1';

		// Normalise the hook counts to THIS order (see the save-without-transition case).
		apply_filters( 'woocommerce_bacs_process_payment_order_status', 'on-hold', $order );
		$this->assertGreaterThan( 0, $this->run_wcpos_shutdown_releases() );
		$callbacks_before = \count( $wp_filter['woocommerce_payment_complete_order_status']->callbacks[ PHP_INT_MAX ] ?? array() );

		$persist = static function ( $status, $filtered_order ) {
			$filtered_order->update_meta_data( '_acme_bacs_reference', 'ACME-1' );
			$filtered_order->save();

			return $status;
		};
		add_filter( 'woocommerce_bacs_process_payment_order_status', $persist, 20, 2 );

		try {
			// Act: what WC_Gateway_BACS::process_payment() does, with a third party saving in between.
			$status = apply_filters( 'woocommerce_bacs_process_payment_order_status', 'on-hold', $order );
			$this->assertGreaterThan(
				$callbacks_before,
				\count( $wp_filter['woocommerce_payment_complete_order_status']->callbacks[ PHP_INT_MAX ] ?? array() ),
				'A save before the status write must leave the suppression armed.'
			);
			$order->update_status( $status, 'Awaiting payment' );
		} finally {
			remove_filter( 'woocommerce_bacs_process_payment_order_status', $persist, 20 );
		}

		// Assert.
		$fresh = wc_get_order( $order->get_id() );
		$this->assertSame( 'pending', $fresh->get_status() );
		$this->assertSame( 'ACME-1', $fresh->get_meta( '_acme_bacs_reference' ) );
		$this->assertNull( $fresh->get_date_paid(), 'The status write after an intervening save must not stamp date_paid.' );
		$this->assertSame(
			$callbacks_before,
			\count( $wp_filter['woocommerce_payment_complete_order_status']->callbacks[ PHP_INT_MAX ] ?? array() ),
			'The suppression comes off with the status write.'
		);
	}

	/**
	 * A save that moves the order to an interim status before the gateway's
	 * write must not release the suppression either: only the configured
	 * status is the write it was armed for.
	 *
	 * @covers \WCPOS\WooCommercePOS\Orders::release_paid_date_suppression_after_save
	 */
	public function test_offline_gateway_date_paid_suppression_survives_an_interim_status_before_the_status_write(): void {
		global $wp_filter;

		// Arrange.
		$this->set_gateway_settings( 'bacs', 'wc-pending' );
		$order = $this->create_pos_order( 'pos-open' );
		$order->set_payment_method( 'bacs' );
		$order->save();

		$_REQUEST['pos']         = '1';
		$_SERVER['HTTP_X_WCPOS'] = '1';

		apply_filters( 'woocommerce_bacs_process_payment_order_status', 'on-hold', $order );
		$this->assertGreaterThan( 0, $this->run_wcpos_shutdown_releases() );
		$callbacks_before = \count( $wp_filter['woocommerce_payment_complete_order_status']->callbacks[ PHP_INT_MAX ] ?? array() );

		$interim = static function ( $status, $filtered_order ) {
			$filtered_order->update_status( 'on-hold', 'Interim' );

			return $status;
		};
		add_filter( 'woocommerce_bacs_process_payment_order_status', $interim, 20, 2 );

		try {
			// Act.
			$status = apply_filters( 'woocommerce_bacs_process_payment_order_status', 'on-hold', $order );
			$this->assertSame( 'on-hold', wc_get_order( $order->get_id() )->get_status(), 'The interim status was saved.' );
			$this->assertGreaterThan(
				$callbacks_before,
				\count( $wp_filter['woocommerce_payment_complete_order_status']->callbacks[ PHP_INT_MAX ] ?? array() ),
				'An interim status is not the configured-status write; the suppression stays armed.'
			);
			$order->update_status( $status, 'Awaiting payment' );
		} finally {
			remove_filter( 'woocommerce_bacs_process_payment_order_status', $interim, 20 );
		}

		// Assert.
		$fresh = wc_get_order( $order->get_id() );
		$this->assertSame( 'pending', $fresh->get_status() );
		$this->assertNull( $fresh->get_date_paid(), 'Neither the interim status nor the configured status may stamp date_paid.' );
		$this->assertSame(
			$callbacks_before,
			\count( $wp_filter['woocommerce_payment_complete_order_status']->callbacks[ PHP_INT_MAX ] ?? array() ),
			'The suppression comes off with the configured-status write.'
		);
	}

	/**
	 * A write that never happens must not leave the suppression armed: shutdown
	 * releases it, and a later payment on the same order is not affected.
	 *
	 * @covers \WCPOS\WooCommercePOS\Orders::release_all_paid_date_suppressions
	 */
	public function test_offline_gateway_date_paid_suppression_is_released_on_shutdown_without_a_save(): void {
		global $wp_filter;

		// Arrange.
		$this->set_gateway_settings( 'bacs', 'wc-pending' );
		$order = $this->create_pos_order( 'pos-open' );
		$order->set_payment_method( 'bacs' );
		$order->save();

		$_REQUEST['pos']         = '1';
		$_SERVER['HTTP_X_WCPOS'] = '1';

		$callbacks_before = \count( $wp_filter['woocommerce_payment_complete_order_status']->callbacks[ PHP_INT_MAX ] ?? array() );

		// Act: the filter runs, but the gateway never writes the status. Firing the
		// whole `shutdown` action would flush WordPress's output buffers under
		// PHPUnit, so run only the release callback WCPOS registered on it.
		apply_filters( 'woocommerce_bacs_process_payment_order_status', 'on-hold', $order );
		$this->assertGreaterThan( $callbacks_before, \count( $wp_filter['woocommerce_payment_complete_order_status']->callbacks[ PHP_INT_MAX ] ?? array() ) );
		$this->assertGreaterThan( 0, $this->run_wcpos_shutdown_releases(), 'Arming registers a shutdown release.' );

		// Assert: released, and a later paid status on the same order is not suppressed.
		$this->assertSame(
			$callbacks_before,
			\count( $wp_filter['woocommerce_payment_complete_order_status']->callbacks[ PHP_INT_MAX ] ?? array() ),
			'Shutdown must release a suppression whose write never came.'
		);
		$this->assertSame(
			'pending',
			apply_filters( 'woocommerce_payment_complete_order_status', 'completed', $order->get_id(), $order ),
			'After release the configured status is reported again, not the suppressed empty string.'
		);
	}

	/**
	 * A partial tender still owes money, so it must be left alone.
	 *
	 * @covers \WCPOS\WooCommercePOS\Orders::apply_unpaid_gateway_order_status
	 */
	public function test_unpaid_gateway_success_leaves_pos_partial_untouched(): void {
		// Arrange.
		$this->set_gateway_settings( 'acme_quotes', 'wc-completed' );
		$order = $this->create_pos_order( 'pos-partial' );
		$order->set_payment_method( 'acme_quotes' );
		$order->save();

		$_REQUEST['pos']         = '1';
		$_SERVER['HTTP_X_WCPOS'] = '1';

		// Act.
		apply_filters( 'woocommerce_payment_successful_result', $this->finished_result( $order ), $order->get_id() );

		// Assert.
		$this->assertSame( 'pos-partial', wc_get_order( $order->get_id() )->get_status() );
	}

	/**
	 * A gateway that already settled the order owns the status.
	 *
	 * @covers \WCPOS\WooCommercePOS\Orders::apply_unpaid_gateway_order_status
	 */
	public function test_unpaid_gateway_success_leaves_settled_order_untouched(): void {
		// Arrange.
		$this->set_gateway_settings( 'acme_quotes', 'wc-completed' );
		$order = $this->create_pos_order( 'processing' );
		$order->set_payment_method( 'acme_quotes' );
		$order->save();

		$_REQUEST['pos']         = '1';
		$_SERVER['HTTP_X_WCPOS'] = '1';

		// Act.
		apply_filters( 'woocommerce_payment_successful_result', $this->finished_result( $order ), $order->get_id() );

		// Assert.
		$this->assertSame( 'processing', wc_get_order( $order->get_id() )->get_status() );
	}

	/**
	 * A gateway with no explicitly stored status is left alone.
	 *
	 * The settings view synthesizes `wc-completed` for every installed gateway it
	 * has never seen, so acting on the computed value would mark an unconfigured
	 * third-party gateway Completed with no money taken — including one that
	 * deliberately leaves the order open awaiting an async confirmation. Only an
	 * explicit stored choice counts as merchant intent.
	 *
	 * @covers \WCPOS\WooCommercePOS\Orders::apply_unpaid_gateway_order_status
	 */
	public function test_unpaid_gateway_success_ignores_gateway_with_no_stored_status(): void {
		// Arrange: settings exist, but carry no entry for this gateway.
		$this->set_gateway_settings( 'some_other_gateway', 'wc-completed' );
		$order = $this->create_pos_order( 'pos-open' );
		$order->set_payment_method( 'acme_async_gateway' );
		$order->save();

		$_REQUEST['pos']         = '1';
		$_SERVER['HTTP_X_WCPOS'] = '1';

		// Act.
		apply_filters( 'woocommerce_payment_successful_result', $this->finished_result( $order ), $order->get_id() );

		// Assert.
		$this->assertSame( 'pos-open', wc_get_order( $order->get_id() )->get_status() );
	}

	/**
	 * A gateway disabled for the POS is left alone.
	 *
	 * @covers \WCPOS\WooCommercePOS\Orders::apply_unpaid_gateway_order_status
	 */
	public function test_unpaid_gateway_success_ignores_gateway_disabled_for_pos(): void {
		// Arrange.
		$this->set_gateway_settings( 'acme_quotes', 'wc-completed', false );
		$order = $this->create_pos_order( 'pos-open' );
		$order->set_payment_method( 'acme_quotes' );
		$order->save();

		$_REQUEST['pos']         = '1';
		$_SERVER['HTTP_X_WCPOS'] = '1';

		// Act.
		apply_filters( 'woocommerce_payment_successful_result', $this->finished_result( $order ), $order->get_id() );

		// Assert.
		$this->assertSame( 'pos-open', wc_get_order( $order->get_id() )->get_status() );
	}

	/**
	 * A non-POS order paid on the storefront must not get the till's status.
	 *
	 * @covers \WCPOS\WooCommercePOS\Orders::apply_unpaid_gateway_order_status
	 */
	public function test_unpaid_gateway_success_ignores_non_pos_order(): void {
		// Arrange.
		$this->set_gateway_settings( 'acme_quotes', 'wc-completed' );
		$order = OrderHelper::create_order();
		$order->set_payment_method( 'acme_quotes' );
		$order->set_status( 'pending' );
		$order->save();

		$_REQUEST['pos']         = '1';
		$_SERVER['HTTP_X_WCPOS'] = '1';

		// Act.
		apply_filters( 'woocommerce_payment_successful_result', $this->finished_result( $order ), $order->get_id() );

		// Assert.
		$this->assertSame( 'pending', wc_get_order( $order->get_id() )->get_status() );
	}

	/**
	 * Outside a POS request the filter must not act, so a customer paying a POS
	 * order from an emailed link does not trigger the till's status.
	 *
	 * @covers \WCPOS\WooCommercePOS\Orders::apply_unpaid_gateway_order_status
	 */
	public function test_unpaid_gateway_success_ignores_non_pos_request(): void {
		// Arrange.
		$this->set_gateway_settings( 'acme_quotes', 'wc-completed' );
		$order = $this->create_pos_order( 'pos-open' );
		$order->set_payment_method( 'acme_quotes' );
		$order->save();

		unset( $_REQUEST['pos'], $_SERVER['HTTP_X_WCPOS'] );

		// Act.
		apply_filters( 'woocommerce_payment_successful_result', $this->finished_result( $order ), $order->get_id() );

		// Assert.
		$this->assertSame( 'pos-open', wc_get_order( $order->get_id() )->get_status() );
	}

	/**
	 * An unregistered configured status must not be written.
	 *
	 * @covers \WCPOS\WooCommercePOS\Orders::apply_unpaid_gateway_order_status
	 */
	public function test_unpaid_gateway_success_ignores_unregistered_status(): void {
		// Arrange.
		$this->set_gateway_settings( 'acme_quotes', 'wc-not-a-real-status' );
		$order = $this->create_pos_order( 'pos-open' );
		$order->set_payment_method( 'acme_quotes' );
		$order->save();

		$_REQUEST['pos']         = '1';
		$_SERVER['HTTP_X_WCPOS'] = '1';

		// Act.
		apply_filters( 'woocommerce_payment_successful_result', $this->finished_result( $order ), $order->get_id() );

		// Assert.
		$this->assertSame( 'pos-open', wc_get_order( $order->get_id() )->get_status() );
	}

	/**
	 * The date_paid suppression filter must come off even when the status
	 * transition blows up.
	 *
	 * Left in place it would suppress the configured status — and date_paid — for
	 * every later payment in the same request, turning a paid sale into a silently
	 * unpaid one.
	 *
	 * Throws an \Error rather than an \Exception on purpose: WC_Order::update_status()
	 * catches Exception and returns false, so only an Error (a TypeError in a badly
	 * behaved status handler, say) actually unwinds through this method — which is
	 * exactly the case the finally block exists for.
	 *
	 * @covers \WCPOS\WooCommercePOS\Orders::apply_unpaid_gateway_order_status
	 */
	public function test_unpaid_gateway_success_removes_suppression_filter_when_transition_throws(): void {
		// Arrange.
		$this->set_gateway_settings( 'acme_quotes', 'wc-on-hold' );
		$order = $this->create_pos_order( 'pos-open' );
		$order->set_payment_method( 'acme_quotes' );
		$order->save();

		$_REQUEST['pos']         = '1';
		$_SERVER['HTTP_X_WCPOS'] = '1';

		$exploder = static function (): void {
			throw new \Error( 'status handler exploded' );
		};
		add_action( 'woocommerce_order_status_on-hold', $exploder );

		// Act.
		$caught = null;

		try {
			apply_filters( 'woocommerce_payment_successful_result', $this->finished_result( $order ), $order->get_id() );
		} catch ( \Error $e ) {
			$caught = $e->getMessage();
		} finally {
			remove_action( 'woocommerce_order_status_on-hold', $exploder );
		}

		$this->assertSame( 'status handler exploded', $caught, 'Expected the status handler to unwind through update_status().' );

		// Assert: the suppression filter is gone. It sits at PHP_INT_MAX and returns
		// '', so a leak is visible as an empty status on any later resolution —
		// here a plain storefront order, which WCPOS otherwise leaves untouched.
		unset( $_REQUEST['pos'], $_SERVER['HTTP_X_WCPOS'] );
		$storefront_order = OrderHelper::create_order();

		$this->assertSame(
			'processing',
			apply_filters( 'woocommerce_payment_complete_order_status', 'processing', $storefront_order->get_id(), $storefront_order ),
			'The suppression filter leaked past the failed transition.'
		);
	}

	/**
	 * A nested payment_complete() on a different order keeps its own status.
	 *
	 * The date_paid suppression is scoped to the order being transitioned. A
	 * status-transition handler can settle a *related* order while the filter is
	 * live — subscriptions, bundles and gift-card plugins all do — and an
	 * unsuppressed '' would reach that order too. set_status() rejects an unknown
	 * status and falls back to 'pending', so a just-paid order would be left
	 * sitting unpaid.
	 *
	 * @covers \WCPOS\WooCommercePOS\Orders::apply_unpaid_gateway_order_status
	 */
	public function test_unpaid_gateway_success_does_not_clobber_a_nested_payment_complete(): void {
		// Arrange.
		$this->set_gateway_settings( 'acme_quotes', 'wc-on-hold' );

		$quote_order = $this->create_pos_order( 'pos-open' );
		$quote_order->set_payment_method( 'acme_quotes' );
		$quote_order->save();

		// A second, unrelated order that a status handler settles mid-transition.
		$related_order = OrderHelper::create_order();
		$related_order->set_status( 'pending' );
		$related_order->save();

		$_REQUEST['pos']         = '1';
		$_SERVER['HTTP_X_WCPOS'] = '1';

		$settle_related = static function () use ( $related_order ): void {
			$related_order->payment_complete();
		};
		add_action( 'woocommerce_order_status_on-hold', $settle_related );

		// Act.
		try {
			apply_filters( 'woocommerce_payment_successful_result', $this->finished_result( $quote_order ), $quote_order->get_id() );
		} finally {
			remove_action( 'woocommerce_order_status_on-hold', $settle_related );
		}

		// Assert: the quote moved and stayed unpaid.
		$fresh_quote = wc_get_order( $quote_order->get_id() );
		$this->assertSame( 'on-hold', $fresh_quote->get_status() );
		$this->assertNull( $fresh_quote->get_date_paid() );

		// Assert: the nested order settled to its OWN intended status, not to the
		// 'pending' that an unscoped suppression produces. OrderHelper::create_order()
		// uses bacs, and the POS gateway settings view defaults bacs (and cheque) to
		// wc-on-hold, so on-hold is what payment_complete() should land on here.
		$fresh_related = wc_get_order( $related_order->get_id() );
		$this->assertSame( 'bacs', $fresh_related->get_payment_method(), 'Fixture changed: the expected status below is derived from the bacs default.' );
		$this->assertSame( 'on-hold', $fresh_related->get_status(), 'The suppression filter clobbered a nested payment_complete().' );
		$this->assertNotNull( $fresh_related->get_date_paid(), 'The nested order should have been marked paid.' );
	}

	/**
	 * A nested payment on the same order must retain its configured status.
	 *
	 * bacs, not a made-up gateway: payment_complete_order_status() reads the
	 * configured status through wcpos_get_settings(), which only knows
	 * registered gateways, so an unknown id would answer 'completed' there.
	 */
	public function test_unpaid_gateway_success_lets_a_nested_payment_complete_on_the_same_order_keep_its_status(): void {
		// Arrange.
		$this->set_gateway_settings( 'bacs', 'wc-on-hold' );
		$order = $this->create_pos_order( 'pos-open' );
		$order->set_payment_method( 'bacs' );
		$order->save();

		$_REQUEST['pos']         = '1';
		$_SERVER['HTTP_X_WCPOS'] = '1';

		$settled      = false;
		$settle_order = static function ( $id ) use ( $order, &$settled ): void {
			if ( $settled || (int) $id !== $order->get_id() ) {
				return;
			}

			$settled = true;
			wc_get_order( $id )->payment_complete( 'txn_nested' );
		};
		add_action( 'woocommerce_order_status_on-hold', $settle_order );

		// Act.
		try {
			apply_filters( 'woocommerce_payment_successful_result', $this->finished_result( $order ), $order->get_id() ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce core hook.
		} finally {
			remove_action( 'woocommerce_order_status_on-hold', $settle_order );
		}

		// Assert.
		$fresh = wc_get_order( $order->get_id() );
		$this->assertSame( 'on-hold', $fresh->get_status() );
		$this->assertNotNull( $fresh->get_date_paid( 'edit' ) );
	}

	/**
	 * On a site upgraded from before per-gateway statuses, the legacy global
	 * checkout status is still the merchant's configured choice.
	 *
	 * Payment_Gateways_Section::read() seeds it in memory for any gateway with no
	 * explicit status and leaves the key in place until the merchant saves, so an
	 * enabled gateway can carry its only configured status there.
	 *
	 * @covers \WCPOS\WooCommercePOS\Orders::apply_unpaid_gateway_order_status
	 */
	public function test_unpaid_gateway_success_honours_the_legacy_checkout_order_status(): void {
		// Arrange: gateway enabled, but with no per-gateway status of its own.
		update_option(
			'woocommerce_pos_settings_payment_gateways',
			array(
				'default_gateway' => 'pos_cash',
				'gateways'        => array(
					'acme_quotes' => array(
						'order'   => 0,
						'enabled' => true,
					),
				),
			)
		);
		update_option( 'woocommerce_pos_settings_checkout', array( 'order_status' => 'wc-on-hold' ) );

		$order = $this->create_pos_order( 'pos-open' );
		$order->set_payment_method( 'acme_quotes' );
		$order->save();

		$_REQUEST['pos']         = '1';
		$_SERVER['HTTP_X_WCPOS'] = '1';

		// Act.
		apply_filters( 'woocommerce_payment_successful_result', $this->finished_result( $order ), $order->get_id() );

		// Assert.
		$fresh = wc_get_order( $order->get_id() );
		$this->assertSame( 'on-hold', $fresh->get_status() );
		$this->assertNull( $fresh->get_date_paid() );
	}

	/**
	 * With neither a per-gateway status nor a legacy one, nothing is applied.
	 *
	 * @covers \WCPOS\WooCommercePOS\Orders::apply_unpaid_gateway_order_status
	 */
	public function test_unpaid_gateway_success_ignores_gateway_with_no_status_anywhere(): void {
		// Arrange.
		update_option(
			'woocommerce_pos_settings_payment_gateways',
			array(
				'default_gateway' => 'pos_cash',
				'gateways'        => array(
					'acme_quotes' => array(
						'order'   => 0,
						'enabled' => true,
					),
				),
			)
		);
		delete_option( 'woocommerce_pos_settings_checkout' );

		$order = $this->create_pos_order( 'pos-open' );
		$order->set_payment_method( 'acme_quotes' );
		$order->save();

		$_REQUEST['pos']         = '1';
		$_SERVER['HTTP_X_WCPOS'] = '1';

		// Act.
		apply_filters( 'woocommerce_payment_successful_result', $this->finished_result( $order ), $order->get_id() );

		// Assert.
		$this->assertSame( 'pos-open', wc_get_order( $order->get_id() )->get_status() );
	}

	/**
	 * A gateway that redirects off-site to collect the money is still open, so
	 * the configured status must not be applied.
	 *
	 * Dintero on the POS pay page: process_payment() returns success with the
	 * hosted checkout URL and settles the order later from its callback. Applying
	 * Completed here marked the order paid while the cashier was still looking at
	 * the hosted checkout; Dintero's capture handler then found no transaction and
	 * bounced the order to on-hold, and the till opened the receipt before a
	 * payment method was chosen (1.10.20–1.10.22).
	 *
	 * @covers \WCPOS\WooCommercePOS\Orders::apply_unpaid_gateway_order_status
	 */
	public function test_unpaid_gateway_success_leaves_order_open_when_gateway_redirects_off_site(): void {
		// Arrange.
		$this->set_gateway_settings( 'dintero_checkout', 'wc-completed' );
		$order = $this->create_pos_order( 'pos-open' );
		$order->set_payment_method( 'dintero_checkout' );
		$order->save();

		$_REQUEST['pos']         = '1';
		$_SERVER['HTTP_X_WCPOS'] = '1';

		$hosted = array(
			'result'   => 'success',
			'redirect' => 'https://checkout.dintero.com/?sid=P11114662.5GBfELoayn5AksQ3FfubXo',
		);

		// Act.
		$result = apply_filters( 'woocommerce_payment_successful_result', $hosted, $order->get_id() );

		// Assert.
		$fresh = wc_get_order( $order->get_id() );
		$this->assertSame( 'pos-open', $fresh->get_status() );
		$this->assertNull( $fresh->get_date_paid() );
		$this->assertSame( $hosted, $result, 'The filter must pass the result through untouched.' );
	}

	/**
	 * A gateway that redirects to the order's own pay page (the receipt page
	 * that posts a form to the provider) is still open too — same site, not the
	 * received page.
	 *
	 * @covers \WCPOS\WooCommercePOS\Orders::apply_unpaid_gateway_order_status
	 */
	public function test_unpaid_gateway_success_leaves_order_open_when_gateway_redirects_to_the_pay_page(): void {
		// Arrange.
		$this->set_gateway_settings( 'acme_form_post', 'wc-completed' );
		$order = $this->create_pos_order( 'pos-open' );
		$order->set_payment_method( 'acme_form_post' );
		$order->save();

		$_REQUEST['pos']         = '1';
		$_SERVER['HTTP_X_WCPOS'] = '1';

		// Act.
		apply_filters(
			'woocommerce_payment_successful_result',
			array(
				'result'   => 'success',
				'redirect' => $order->get_checkout_payment_url( true ),
			),
			$order->get_id()
		);

		// Assert.
		$this->assertSame( 'pos-open', wc_get_order( $order->get_id() )->get_status() );
	}

	/**
	 * A result with no redirect says nothing about where the gateway is going,
	 * so nothing is applied.
	 *
	 * @covers \WCPOS\WooCommercePOS\Orders::apply_unpaid_gateway_order_status
	 */
	public function test_unpaid_gateway_success_leaves_order_open_without_a_redirect(): void {
		// Arrange.
		$this->set_gateway_settings( 'acme_quotes', 'wc-completed' );
		$order = $this->create_pos_order( 'pos-open' );
		$order->set_payment_method( 'acme_quotes' );
		$order->save();

		$_REQUEST['pos']         = '1';
		$_SERVER['HTTP_X_WCPOS'] = '1';

		// Act.
		apply_filters( 'woocommerce_payment_successful_result', array( 'result' => 'success' ), $order->get_id() );

		// Assert.
		$this->assertSame( 'pos-open', wc_get_order( $order->get_id() )->get_status() );
	}

	/**
	 * The received page still matches when the gateway's copy of the URL differs
	 * only in scheme, trailing slash or query string.
	 *
	 * WC_Payment_Gateway::get_return_url() upgrades http to https on SSL stores,
	 * and a gateway may append its own arguments to the thank-you URL.
	 *
	 * @covers \WCPOS\WooCommercePOS\Orders::apply_unpaid_gateway_order_status
	 */
	public function test_unpaid_gateway_success_matches_the_received_page_regardless_of_scheme_slash_and_query(): void {
		// Arrange.
		$this->set_gateway_settings( 'acme_quotes', 'wc-on-hold' );
		$order = $this->create_pos_order( 'pos-open' );
		$order->set_payment_method( 'acme_quotes' );
		$order->save();

		$_REQUEST['pos']         = '1';
		$_SERVER['HTTP_X_WCPOS'] = '1';

		// Pretty permalinks, so the received page has a path to vary.
		$this->set_permalink_structure( '/%postname%/' );

		try {
			$received = $order->get_checkout_order_received_url();
			$parts    = wp_parse_url( $received );
			$this->assertStringContainsString( '/order-received/', (string) $parts['path'], 'Fixture: pretty permalinks put the endpoint in the path.' );

			// https, upper-case host, no trailing slash, the key dropped, an argument added.
			$port    = isset( $parts['port'] ) ? ':' . $parts['port'] : '';
			$variant = 'https://' . strtoupper( $parts['host'] ) . $port . untrailingslashit( $parts['path'] ) . '?utm_source=gateway';

			// Act.
			apply_filters(
				'woocommerce_payment_successful_result',
				array(
					'result'   => 'success',
					'redirect' => $variant,
				),
				$order->get_id()
			);
		} finally {
			$this->set_permalink_structure( '' );
		}

		// Assert.
		$this->assertSame( 'on-hold', wc_get_order( $order->get_id() )->get_status() );
	}

	/**
	 * A plugin that moves the thank-you page through woocommerce_get_return_url
	 * still gets the configured status, because a finished gateway redirects to
	 * get_return_url(), not to the raw received URL.
	 *
	 * @covers \WCPOS\WooCommercePOS\Orders::apply_unpaid_gateway_order_status
	 */
	public function test_unpaid_gateway_success_matches_a_moved_thank_you_page(): void {
		// Arrange.
		$this->set_gateway_settings( 'acme_quotes', 'wc-on-hold' );
		$order = $this->create_pos_order( 'pos-open' );
		$order->set_payment_method( 'acme_quotes' );
		$order->save();

		$_REQUEST['pos']         = '1';
		$_SERVER['HTTP_X_WCPOS'] = '1';

		$move_thank_you = static function ( string $url, $filtered_order ) use ( $order ): string {
			return $filtered_order && $filtered_order->get_id() === $order->get_id()
				? home_url( '/custom-thank-you/' . $order->get_id() . '/' )
				: $url;
		};
		add_filter( 'woocommerce_get_return_url', $move_thank_you, 10, 2 );

		// Act.
		try {
			apply_filters(
				'woocommerce_payment_successful_result',
				array(
					'result'   => 'success',
					'redirect' => home_url( '/custom-thank-you/' . $order->get_id() . '/' ),
				),
				$order->get_id()
			);
		} finally {
			remove_filter( 'woocommerce_get_return_url', $move_thank_you, 10 );
		}

		// Assert.
		$this->assertSame( 'on-hold', wc_get_order( $order->get_id() )->get_status() );
	}

	/**
	 * On plain permalinks the received page and the checkout page share a path,
	 * so the order-received query argument is what tells them apart.
	 *
	 * @covers \WCPOS\WooCommercePOS\Orders::apply_unpaid_gateway_order_status
	 */
	public function test_unpaid_gateway_success_distinguishes_received_from_checkout_on_plain_permalinks(): void {
		// Arrange.
		$this->set_permalink_structure( '' );
		$this->set_gateway_settings( 'acme_quotes', 'wc-on-hold' );

		$_REQUEST['pos']         = '1';
		$_SERVER['HTTP_X_WCPOS'] = '1';

		$hosted_order = $this->create_pos_order( 'pos-open' );
		$hosted_order->set_payment_method( 'acme_quotes' );
		$hosted_order->save();

		$finished_order = $this->create_pos_order( 'pos-open' );
		$finished_order->set_payment_method( 'acme_quotes' );
		$finished_order->save();

		$received = $finished_order->get_checkout_order_received_url();
		$this->assertStringContainsString( 'order-received=', $received, 'Fixture: plain permalinks put the endpoint in the query.' );

		// Act: same host and path as the received page, but it is the checkout page.
		apply_filters(
			'woocommerce_payment_successful_result',
			array(
				'result'   => 'success',
				'redirect' => wc_get_checkout_url(),
			),
			$hosted_order->get_id()
		);
		apply_filters(
			'woocommerce_payment_successful_result',
			array(
				'result'   => 'success',
				'redirect' => $received,
			),
			$finished_order->get_id()
		);

		// Assert.
		$this->assertSame( 'pos-open', wc_get_order( $hosted_order->get_id() )->get_status(), 'The checkout page is not the received page.' );
		$this->assertSame( 'on-hold', wc_get_order( $finished_order->get_id() )->get_status() );
	}

	/**
	 * A gateway that rewrites the redirect later on the same filter is read after
	 * it has done so.
	 *
	 * Stripe swaps get_return_url() for a `#confirm-pi…` hash at priority 99999
	 * when the intent needs 3DS. Read at priority 10 the result still says
	 * "received page" and the sale closes while the customer is confirming; read
	 * last, the fragment says the gateway is not finished.
	 *
	 * @covers \WCPOS\WooCommercePOS\Orders::apply_unpaid_gateway_order_status
	 */
	public function test_unpaid_gateway_success_reads_the_redirect_after_a_later_gateway_rewrite(): void {
		// Arrange.
		$this->set_gateway_settings( 'acme_quotes', 'wc-completed' );
		$order = $this->create_pos_order( 'pos-open' );
		$order->set_payment_method( 'acme_quotes' );
		$order->save();

		$_REQUEST['pos']         = '1';
		$_SERVER['HTTP_X_WCPOS'] = '1';

		$needs_confirmation = static function ( array $result ): array {
			$result['redirect'] .= '#confirm-pi-pi_123:' . rawurlencode( 'https://example.test/verify' );
			return $result;
		};
		add_filter( 'woocommerce_payment_successful_result', $needs_confirmation, 99999 );

		// Act.
		try {
			apply_filters( 'woocommerce_payment_successful_result', $this->finished_result( $order ), $order->get_id() );
		} finally {
			remove_filter( 'woocommerce_payment_successful_result', $needs_confirmation, 99999 );
		}

		// Assert.
		$this->assertSame( 'pos-open', wc_get_order( $order->get_id() )->get_status() );
	}

	/**
	 * On plain permalinks every page shares the path, so a moved thank-you page
	 * and a pay-page redirect must be told apart by their query arguments.
	 *
	 * @covers \WCPOS\WooCommercePOS\Orders::apply_unpaid_gateway_order_status
	 */
	public function test_unpaid_gateway_success_tells_a_moved_thank_you_page_from_the_pay_page_on_plain_permalinks(): void {
		// Arrange.
		$this->set_permalink_structure( '' );
		$this->set_gateway_settings( 'acme_quotes', 'wc-on-hold' );
		$order = $this->create_pos_order( 'pos-open' );
		$order->set_payment_method( 'acme_quotes' );
		$order->save();

		$_REQUEST['pos']         = '1';
		$_SERVER['HTTP_X_WCPOS'] = '1';

		$move_thank_you = static function (): string {
			return home_url( '/?page_id=42' );
		};
		add_filter( 'woocommerce_get_return_url', $move_thank_you );

		// Act: same host and path as the moved page, but it is the pay page.
		try {
			apply_filters(
				'woocommerce_payment_successful_result',
				array(
					'result'   => 'success',
					'redirect' => home_url( '/?page_id=7&order-pay=' . $order->get_id() . '&pay_for_order=true' ),
				),
				$order->get_id()
			);
			$this->assertSame( 'pos-open', wc_get_order( $order->get_id() )->get_status(), 'A different page_id is a different page.' );

			apply_filters(
				'woocommerce_payment_successful_result',
				array(
					'result'   => 'success',
					'redirect' => home_url( '/?page_id=42&utm_nooverride=1' ),
				),
				$order->get_id()
			);
		} finally {
			remove_filter( 'woocommerce_get_return_url', $move_thank_you );
		}

		// Assert.
		$this->assertSame( 'on-hold', wc_get_order( $order->get_id() )->get_status() );
	}

	/**
	 * A store that renamed the received endpoint is read from the URL, not from
	 * an assumed `order-received`.
	 *
	 * @covers \WCPOS\WooCommercePOS\Orders::apply_unpaid_gateway_order_status
	 */
	public function test_unpaid_gateway_success_honours_a_renamed_received_endpoint_on_plain_permalinks(): void {
		// Arrange.
		$this->set_permalink_structure( '' );
		update_option( 'woocommerce_checkout_order_received_endpoint', 'thank-you' );
		WC()->query->init_query_vars();

		$this->set_gateway_settings( 'acme_quotes', 'wc-on-hold' );

		$_REQUEST['pos']         = '1';
		$_SERVER['HTTP_X_WCPOS'] = '1';

		$hosted_order = $this->create_pos_order( 'pos-open' );
		$hosted_order->set_payment_method( 'acme_quotes' );
		$hosted_order->save();

		$finished_order = $this->create_pos_order( 'pos-open' );
		$finished_order->set_payment_method( 'acme_quotes' );
		$finished_order->save();

		try {
			$received = $finished_order->get_checkout_order_received_url();
			$this->assertStringContainsString( 'thank-you=', $received, 'Fixture: the renamed endpoint is the query key.' );
			$this->assertStringNotContainsString( 'order-received', $received );

			// Act.
			apply_filters(
				'woocommerce_payment_successful_result',
				array(
					'result'   => 'success',
					'redirect' => wc_get_checkout_url(),
				),
				$hosted_order->get_id()
			);
			apply_filters(
				'woocommerce_payment_successful_result',
				array(
					'result'   => 'success',
					'redirect' => $received,
				),
				$finished_order->get_id()
			);
		} finally {
			delete_option( 'woocommerce_checkout_order_received_endpoint' );
			WC()->query->init_query_vars();
		}

		// Assert.
		$this->assertSame( 'pos-open', wc_get_order( $hosted_order->get_id() )->get_status(), 'The checkout page is not the received page.' );
		$this->assertSame( 'on-hold', wc_get_order( $finished_order->get_id() )->get_status() );
	}

	/**
	 * Two services on one host are two pages; http and https forms of one origin
	 * are one.
	 *
	 * @covers \WCPOS\WooCommercePOS\Orders::apply_unpaid_gateway_order_status
	 */
	public function test_unpaid_gateway_success_compares_explicit_ports(): void {
		// Arrange: a thank-you page on a default port, pinned through the filter so
		// the test does not depend on the port the test site happens to run on.
		$this->set_gateway_settings( 'acme_quotes', 'wc-on-hold' );

		$_REQUEST['pos']         = '1';
		$_SERVER['HTTP_X_WCPOS'] = '1';

		$other_service_order = $this->create_pos_order( 'pos-open' );
		$other_service_order->set_payment_method( 'acme_quotes' );
		$other_service_order->save();

		$default_port_order = $this->create_pos_order( 'pos-open' );
		$default_port_order->set_payment_method( 'acme_quotes' );
		$default_port_order->save();

		$pin_thank_you = static function (): string {
			return 'https://shop.example/thanks/';
		};
		add_filter( 'woocommerce_get_return_url', $pin_thank_you );

		// Act.
		try {
			apply_filters(
				'woocommerce_payment_successful_result',
				array(
					'result'   => 'success',
					'redirect' => 'https://shop.example:9443/thanks/',
				),
				$other_service_order->get_id()
			);
			apply_filters(
				'woocommerce_payment_successful_result',
				array(
					'result'   => 'success',
					'redirect' => 'https://shop.example:443/thanks/',
				),
				$default_port_order->get_id()
			);
		} finally {
			remove_filter( 'woocommerce_get_return_url', $pin_thank_you );
		}

		// Assert.
		$this->assertSame( 'pos-open', wc_get_order( $other_service_order->get_id() )->get_status(), 'Port 9443 is another service.' );
		$this->assertSame( 'on-hold', wc_get_order( $default_port_order->get_id() )->get_status(), 'An explicit default port is the same origin.' );
	}

	/**
	 * A gateway that can refund moves money; if it hands the customer to the
	 * received page without having taken it, the payment is pending and its
	 * webhook owns the status.
	 *
	 * Mollie's Pay by Bank with its payment screen skipped, and an async "received"
	 * result from a hosted provider, both return get_return_url() with the order
	 * untouched. Without this guard they would be marked Completed before the
	 * bank transfer clears. A quote gateway declares no refunds, because nothing
	 * was ever paid.
	 *
	 * @covers \WCPOS\WooCommercePOS\Orders::apply_unpaid_gateway_order_status
	 */
	public function test_unpaid_gateway_success_leaves_order_open_when_a_refund_capable_gateway_returns_unpaid(): void {
		$this->with_stub_gateway(
			'wcpos_async_bank',
			array( 'products', 'refunds' ),
			function (): void {
				// Arrange.
				$this->set_gateway_settings( 'wcpos_async_bank', 'wc-completed' );
				$order = $this->create_pos_order( 'pos-open' );
				$order->set_payment_method( 'wcpos_async_bank' );
				$order->save();

				$_REQUEST['pos']         = '1';
				$_SERVER['HTTP_X_WCPOS'] = '1';

				// Act.
				apply_filters( 'woocommerce_payment_successful_result', $this->finished_result( $order ), $order->get_id() );

				// Assert.
				$this->assertSame( 'pos-open', wc_get_order( $order->get_id() )->get_status() );
			}
		);
	}

	/**
	 * A registered gateway without refunds is the quote shape, and still closes.
	 *
	 * @covers \WCPOS\WooCommercePOS\Orders::apply_unpaid_gateway_order_status
	 */
	public function test_unpaid_gateway_success_applies_status_for_a_registered_gateway_without_refunds(): void {
		$this->with_stub_gateway(
			'wcpos_quote_like',
			array( 'products' ),
			function (): void {
				// Arrange.
				$this->set_gateway_settings( 'wcpos_quote_like', 'wc-on-hold' );
				$order = $this->create_pos_order( 'pos-open' );
				$order->set_payment_method( 'wcpos_quote_like' );
				$order->save();

				$_REQUEST['pos']         = '1';
				$_SERVER['HTTP_X_WCPOS'] = '1';

				// Act.
				apply_filters( 'woocommerce_payment_successful_result', $this->finished_result( $order ), $order->get_id() );

				// Assert.
				$fresh = wc_get_order( $order->get_id() );
				$this->assertSame( 'on-hold', $fresh->get_status() );
				$this->assertNull( $fresh->get_date_paid() );
			}
		);
	}

	/**
	 * Register a stub gateway with the given id and `supports` for the duration
	 * of the callback, then restore the gateway registry.
	 *
	 * @param string   $id       Gateway id.
	 * @param string[] $supports The gateway's declared features.
	 * @param callable $callback Runs while the stub is registered.
	 */
	private function with_stub_gateway( string $id, array $supports, callable $callback ): void {
		$gateway = new class( $id, $supports ) extends WC_Payment_Gateway {
			/**
			 * Assign the id and features without building form fields.
			 *
			 * @param string   $id       Gateway id.
			 * @param string[] $supports Declared features.
			 */
			public function __construct( string $id, array $supports ) {
				$this->description = '';
				$this->id           = $id;
				$this->method_title = $id;
				$this->title        = $id;
				$this->supports     = $supports;
			}
		};

		$add_gateway = static function ( $gateways ) use ( $gateway ) {
			return array_merge( $gateways, array( $gateway ) );
		};

		add_filter( 'woocommerce_payment_gateways', $add_gateway );

		$registry                   = WC_Payment_Gateways::instance();
		$registry->payment_gateways = array();
		$registry->init();

		try {
			$callback();
		} finally {
			remove_filter( 'woocommerce_payment_gateways', $add_gateway );
			$registry->payment_gateways = array();
			$registry->init();
		}
	}

	/**
	 * The result a finished gateway returns: success, redirecting to the order's
	 * received page as WC_Payment_Gateway::get_return_url() does.
	 *
	 * @param WC_Order $order The order.
	 *
	 * @return array
	 */
	private function finished_result( WC_Order $order ): array {
		return array(
			'result'   => 'success',
			'redirect' => $order->get_checkout_order_received_url(),
		);
	}

	/**
	 * Run every date_paid release WCPOS registered on `shutdown`, without firing
	 * the whole action (which flushes WordPress's output buffers under PHPUnit).
	 *
	 * @return int How many release callbacks ran — one per Orders instance that armed.
	 */
	private function run_wcpos_shutdown_releases(): int {
		global $wp_filter;

		$releases = array_filter(
			isset( $wp_filter['shutdown'] ) ? ( $wp_filter['shutdown']->callbacks[10] ?? array() ) : array(),
			static function ( array $hook ): bool {
				return \is_array( $hook['function'] )
					&& $hook['function'][0] instanceof Orders
					&& 'release_all_paid_date_suppressions' === $hook['function'][1];
			}
		);

		foreach ( $releases as $hook ) {
			\call_user_func( $hook['function'] );
		}

		return \count( $releases );
	}

	/**
	 * Helper to store POS payment-gateway settings for one gateway.
	 *
	 * @param string $gateway_id   Gateway id.
	 * @param string $order_status Configured status, with or without the 'wc-' prefix.
	 * @param bool   $enabled      Optional. Whether the gateway is enabled for POS. Default true.
	 */
	private function set_gateway_settings( string $gateway_id, string $order_status, bool $enabled = true ): void {
		update_option(
			'woocommerce_pos_settings_payment_gateways',
			array(
				'default_gateway' => 'pos_cash',
				'gateways'        => array(
					$gateway_id => array(
						'order'        => 0,
						'enabled'      => $enabled,
						'order_status' => $order_status,
					),
				),
			)
		);
	}

	/**
	 * Helper to create a POS order.
	 *
	 * @param string $status Optional. Order status without 'wc-' prefix. Default 'pos-open'.
	 *
	 * @return WC_Order The created order.
	 */
	private function create_pos_order( string $status = 'pos-open' ): WC_Order {
		$order = OrderHelper::create_order();
		$order->update_meta_data( '_pos', '1' );
		$order->set_created_via( 'woocommerce-pos' );
		$order->set_status( $status );
		$order->save();

		return $order;
	}

	/**
	 * Helper to create a saved misc line (product_id 0) with POS price data.
	 *
	 * @param string $price The misc price stored in _woocommerce_pos_data.
	 *
	 * @return WC_Order_Item_Product The saved line item.
	 */
	private function create_misc_item_with_price( string $price ): WC_Order_Item_Product {
		$order = $this->create_pos_order();

		$item = new WC_Order_Item_Product();
		$item->set_name( 'Misc Item' );
		$item->set_quantity( 1 );
		$item->set_product_id( 0 );
		POSLineItemHelper::add_pos_data_to_item(
			$item,
			array(
				'price'         => $price,
				'regular_price' => $price,
			)
		);
		$item->save();
		$order->add_item( $item );
		$order->save();

		return $item;
	}

	/**
	 * Helper that nests $depth calls before asking the item for its product,
	 * so a caller frame ends up far down the stack.
	 *
	 * @param WC_Order_Item_Product $item  The order item.
	 * @param int                   $depth Remaining levels to nest.
	 *
	 * @return bool|\WC_Product
	 */
	private function product_via_nested_calls( WC_Order_Item_Product $item, int $depth ) {
		if ( $depth > 0 ) {
			return $this->product_via_nested_calls( $item, $depth - 1 );
		}

		return $item->get_product();
	}
}
