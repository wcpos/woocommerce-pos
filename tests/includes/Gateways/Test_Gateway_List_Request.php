<?php
/**
 * Payment methods available at checkout and on the order pay page.
 *
 * @package WCPOS\WooCommercePOS\Tests\Gateways
 */

namespace WCPOS\WooCommercePOS\Tests\Gateways;

use Automattic\WooCommerce\RestApi\UnitTests\Helpers\OrderHelper;
use Automattic\WooCommerce\RestApi\UnitTests\Helpers\ProductHelper;
use WC_Order;
use WC_Unit_Test_Case;
use WCPOS\WooCommercePOS\Form_Handler;
use WCPOS\WooCommercePOS\Gateways;
use WCPOS\WooCommercePOS\Payments\Contract\Ledger;
use WCPOS\WooCommercePOS\Services\Auth;
use WCPOS\WooCommercePOS\Services\Cashier;
use WCPOS\WooCommercePOS\Services\Settings\Payment_Gateways_Section;

/**
 * Exercise the shop and POS lists through WooCommerce's payment entry points.
 *
 * @internal
 *
 * @coversNothing
 */
class Test_Gateway_List_Request extends WC_Unit_Test_Case {
	/** @var array Request globals before the test. */
	private $request;

	/** @var array Original WordPress query variables. */
	private $query_vars;

	/** @var int Original current user. */
	private $user_id;

	/** @var array Original cart, customer and session, including notices. */
	private $checkout;

	/** @var array Original WooCommerce gateway objects. */
	private $original_gateways;

	/** @var Gateways The registered list filter. */
	private $gateways;

	/** @var \WC_Product Product to pay for. */
	private $product;

	/** @var int Payments completed before this test. */
	private $completed;

	/** Start a guest checkout with Cash and Card enabled at the till. */
	public function setUp(): void {
		parent::setUp();
		$this->completed  = did_action( 'woocommerce_payment_complete' );
		$this->request    = array( $_GET, $_POST, $_REQUEST, $_SERVER, $_COOKIE, $_FILES );
		$this->query_vars = array( $GLOBALS['wp']->query_vars, $GLOBALS['wp']->public_query_vars );
		$this->user_id    = get_current_user_id();
		$this->checkout   = array( WC()->cart, WC()->customer, WC()->session );

		wp_set_current_user( 0 );
		WC()->session = new \WC_Session_Handler();
		WC()->session->init();
		WC()->customer = new \WC_Customer( 0, true );
		WC()->cart     = new \WC_Cart();
		wc_clear_notices();

		update_option(
			'woocommerce_pos_settings_payment_gateways',
			array(
				'default_gateway' => 'pos_cash',
				'gateways'        => array(
					'pos_cash' => array(
						'enabled' => true,
						'order'   => 0,
					),
					'pos_card' => array(
						'enabled' => true,
						'order'   => 1,
					),
				),
			)
		);

		// The POS list changes the registered objects in place. Start each request with fresh objects.
		$this->gateways             = new Gateways();
		$registry                   = WC()->payment_gateways();
		$this->original_gateways    = $registry->payment_gateways;
		$registry->payment_gateways = array();
		$registry->init();
		$registered = Gateways::registered();
		$this->assertArrayHasKey( 'pos_cash', $registered );
		$this->assertArrayHasKey( 'pos_card', $registered );

		update_option( 'woocommerce_calc_taxes', 'no' );
		$this->product = ProductHelper::create_simple_product(
			array(
				'status'        => 'publish',
				'regular_price' => 50,
				'price'         => 50,
				'virtual'       => true,
			)
		);

		// WooCommerce catches this as a notice before its success path can exit.
		add_filter(
			'wp_redirect',
			static function () {
				throw new \RuntimeException( 'redirected' );
			}
		);
	}

	/** Restore the request and WooCommerce objects, including the previous session's notices. */
	public function tearDown(): void {
		WC()->payment_gateways()->payment_gateways = $this->original_gateways;
		list( WC()->cart, WC()->customer, WC()->session ) = $this->checkout;
		list( $_GET, $_POST, $_REQUEST, $_SERVER, $_COOKIE, $_FILES ) = $this->request;
		list( $GLOBALS['wp']->query_vars, $GLOBALS['wp']->public_query_vars ) = $this->query_vars;
		wp_set_current_user( $this->user_id );
		parent::tearDown();
	}

	/** Request query, form fields, headers and expected WCPOS recognition. */
	public static function markers(): array {
		return array(
			'no marker' => array( array(), array(), array(), false ),
			'query 1'   => array( array( 'wcpos' => '1' ), array(), array(), true ),
			'query 2'   => array( array( 'wcpos' => '2' ), array(), array(), true ),
			'header'    => array( array(), array(), array( 'HTTP_X_WCPOS' => '1' ), true ),
			'body'      => array( array(), array( 'wcpos' => '1' ), array(), true ),
		);
	}

	/** The two gateways with a form payment. */
	public static function gateways(): array {
		return array(
			'pos_cash' => array( 'pos_cash' ),
			'pos_card' => array( 'pos_card' ),
		);
	}

	/** Let WordPress populate the public query variables from the request. */
	private function send( array $get, array $post, array $server ): void {
		$_GET     = $get;
		$_POST    = $post;
		$_REQUEST = $_GET + $_POST;
		unset( $_SERVER['HTTP_X_WCPOS'] );
		$_SERVER                   = $server + $_SERVER;
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_SERVER['REQUEST_URI']    = '/checkout/' . ( $get ? '?' . http_build_query( $get ) : '' );
		$GLOBALS['wp']->parse_request();
	}

	/** Billing details shared by the checkout form and the Store API. */
	private function billing_address(): array {
		return array(
			'first_name' => 'Jane',
			'last_name'  => 'Smith',
			'company'    => '',
			'address_1'  => '123 Main Street',
			'address_2'  => '',
			'city'       => 'New York',
			'state'      => 'NY',
			'postcode'   => '10001',
			'country'    => 'US',
			'email'      => 'jane@example.org',
			'phone'      => '2125550100',
		);
	}

	/** No completion hook ran and no order reached either paid status. */
	private function assert_nothing_paid(): void {
		$this->assertSame( $this->completed, did_action( 'woocommerce_payment_complete' ) );
		$this->assertSame( array(), wc_get_orders( array( 'status' => array( 'processing', 'completed' ) ) ) );
	}

	/**
	 * Classic checkout checks the guest's choice against the shop list.
	 *
	 * @dataProvider markers
	 */
	public function test_classic_checkout_guest_gets_the_shop_list( array $get, array $post, array $server, bool $marked ): void {
		$this->assertNotFalse( WC()->cart->add_to_cart( $this->product->get_id() ) );
		foreach ( $this->billing_address() as $key => $value ) {
			$post[ 'billing_' . $key ] = $value;
		}
		$post['payment_method']                     = 'pos_cash';
		$post['woocommerce-process-checkout-nonce'] = wp_create_nonce( 'woocommerce-process_checkout' );
		$post['pos_cash_payment_nonce_field']       = wp_create_nonce( 'pos_cash_payment_nonce' );
		$this->send( $get, $post, $server );
		$this->assertSame( $marked, wcpos_request() );

		WC()->checkout()->process_checkout();

		$this->assert_nothing_paid();
		$this->assertContains( 'Invalid payment method.', array_column( wc_get_notices( 'error' ), 'notice' ) );
	}

	/**
	 * The checkout block uses the same shop list.
	 *
	 * @dataProvider markers
	 */
	public function test_block_checkout_guest_gets_the_shop_list( array $get, array $post, array $server, bool $marked ): void {
		$this->assertNotFalse( WC()->cart->add_to_cart( $this->product->get_id() ) );
		$this->send( $get, $post, $server );
		$this->assertSame( $marked, wcpos_request() );
		add_filter( 'woocommerce_store_api_disable_nonce_check', '__return_true' );
		$request = new \WP_REST_Request( 'POST', '/wc/store/v1/checkout' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body(
			wp_json_encode(
				array(
					'billing_address' => $this->billing_address(),
					'payment_method'  => 'pos_cash',
					'payment_data'    => array(
						array(
							'key'   => 'pos_cash_payment_nonce_field',
							'value' => wp_create_nonce( 'pos_cash_payment_nonce' ),
						),
					),
				)
			)
		);

		$response = rest_do_request( $request );

		$this->assertSame( 400, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$this->assert_nothing_paid();
	}

	/** A pending web order with no cashier assigned. */
	private function guest_order(): WC_Order {
		$order = wc_create_order( array( 'customer_id' => 0 ) );
		$order->set_created_via( 'checkout' );
		$order->add_product( $this->product );
		$order->calculate_totals();

		return wc_get_order( $order->get_id() );
	}

	/** Enable the shop's COD gateway for the virtual product. */
	private function enable_shop_cod(): void {
		update_option(
			'woocommerce_cod_settings',
			array(
				'enabled'            => 'yes',
				'enable_for_virtual' => 'yes',
			)
		);
		$registry                   = WC()->payment_gateways();
		$registry->payment_gateways = array();
		$registry->init();
	}

	/** An open till order for a guest. */
	private function till_order(): WC_Order {
		$order = $this->guest_order();
		$order->set_created_via( 'woocommerce-pos' );
		$order->set_status( 'pos-open' );
		$order->save();

		return wc_get_order( $order->get_id() );
	}

	/** The shop processes COD without recording a payment at the till. */
	private function assert_shop_cod_order( WC_Order $order ): void {
		$fresh = wc_get_order( $order->get_id() );
		$this->assertSame( 'processing', $fresh->get_status() );
		$this->assertNull( $fresh->get_date_paid() );
		$this->assertSame( array(), Ledger::instance()->read( $fresh ) );
		$this->assertSame( 'cod', $fresh->get_payment_method() );
	}

	/** Prepare the pay form as the order's customer. WordPress parses the marker first. */
	private function send_pay_form( WC_Order $order, string $gateway, array $get, array $post, array $server ): void {
		$get['key']                                = $order->get_order_key();
		$post['woocommerce_pay']                   = '1';
		$post['woocommerce-pay-nonce']             = wp_create_nonce( 'woocommerce-pay' );
		$post['payment_method']                    = $gateway;
		$post[ $gateway . '_payment_nonce_field' ] = wp_create_nonce( $gateway . '_payment_nonce' );
		$this->send( $get, $post, $server );
		$GLOBALS['wp']->query_vars['order-pay'] = $order->get_id();
	}

	/** Run WooCommerce's form handler and close the output buffer it opens for the redirect. */
	private function pay(): void {
		$level = ob_get_level();
		try {
			\WC_Form_Handler::pay_action();
		} finally {
			while ( ob_get_level() > $level ) {
				ob_end_clean();
			}
		}
	}

	/** WooCommerce keeps the order pending when the chosen gateway isn't on the shop list. */
	private function assert_pay_page_refused( WC_Order $order ): void {
		$this->assert_nothing_paid();
		$this->assertSame( 'pending', wc_get_order( $order->get_id() )->get_status() );
		$this->assertContains( 'Invalid payment method.', array_column( wc_get_notices( 'error' ), 'notice' ) );
	}

	/**
	 * WooCommerce checks the list independently of the WCPOS form handler.
	 *
	 * @dataProvider markers
	 */
	public function test_pay_page_without_token_gets_the_shop_list( array $get, array $post, array $server, bool $marked ): void {
		$order = $this->guest_order();
		$this->send_pay_form( $order, 'pos_cash', $get, $post, $server );
		$this->assertSame( $marked, wcpos_request() );

		$this->pay();

		$this->assert_pay_page_refused( $order );
	}

	/**
	 * The pay form uses the shop's COD rules for a guest.
	 *
	 * @dataProvider markers
	 */
	public function test_pay_page_cod_without_a_cashier_is_the_shops_order( array $get, array $post, array $server, bool $marked ): void {
		$this->enable_shop_cod();
		$order = $this->till_order();
		$this->send_pay_form( $order, 'cod', $get, $post, $server );
		$this->assertSame( $marked, wcpos_request() );

		$this->pay();

		$this->assert_shop_cod_order( $order );
	}

	/**
	 * The Store API uses the shop's COD rules for a guest.
	 *
	 * @dataProvider markers
	 */
	public function test_block_pay_page_cod_without_a_cashier_is_the_shops_order( array $get, array $post, array $server, bool $marked ): void {
		$this->enable_shop_cod();
		$order = $this->till_order();
		$order->set_billing_email( 'jane@example.org' ); // The Store API compares it with the request.
		$order->save();
		$this->send( $get, $post, $server );
		$this->assertSame( $marked, wcpos_request() );
		add_filter( 'woocommerce_store_api_disable_nonce_check', '__return_true' );
		if ( ! has_action( 'woocommerce_rest_checkout_process_payment_with_context' ) ) {
			// WooCommerce hooks its gateway call once per process; the suite drops it between tests.
			( new \Automattic\WooCommerce\StoreApi\Legacy() )->init();
		}
		$request = new \WP_REST_Request( 'POST', '/wc/store/v1/checkout/' . $order->get_id() );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body(
			wp_json_encode(
				array(
					'key'             => $order->get_order_key(),
					'billing_email'   => 'jane@example.org',
					'billing_address' => $this->billing_address(),
					'payment_method'  => 'cod',
					'payment_data'    => array(),
				)
			)
		);

		$response = rest_do_request( $request );

		$this->assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$this->assert_shop_cod_order( $order );
	}

	/** The pay page keeps the cashier's token while the current user is the customer. */
	private function send_with_token( WC_Order $order, string $gateway, \WP_User $cashier ): void {
		$token = Auth::instance()->generate_access_token( $cashier );
		$this->assertIsString( $token );
		$get = array(
			'wcpos' => '1',
			'token' => $token,
		);
		$this->send_pay_form( $order, $gateway, $get, array(), array() );
		$this->assertTrue( wcpos_request() );
	}

	/**
	 * A cashier can pay for a guest on the pay page.
	 *
	 * @dataProvider gateways
	 */
	public function test_pay_page_with_cashier_token_completes( string $gateway ): void {
		$order   = $this->guest_order();
		$cashier = $this->factory->user->create_and_get( array( 'role' => 'administrator' ) );
		$this->send_with_token( $order, $gateway, $cashier );
		$this->assertSame( 0, get_current_user_id() );

		$this->pay();

		$fresh = wc_get_order( $order->get_id() );
		$this->assertSame( $this->completed + 1, did_action( 'woocommerce_payment_complete' ) );
		$this->assertNotNull( $fresh->get_date_paid() );
		$this->assertSame( $gateway, $fresh->get_payment_method() );
	}

	/** A cashier gets the till's COD status and one captured payment. */
	public function test_pay_page_cod_with_cashier_token_is_the_tills_order(): void {
		remove_all_filters( 'option_woocommerce_pos_settings_payment_gateways' );
		try {
			update_option(
				'woocommerce_pos_settings_payment_gateways',
				array(
					'default_gateway' => 'pos_cash',
					'gateways'        => array(
						'pos_cash' => array(
							'enabled' => true,
							'order'   => 0,
						),
						'cod'      => array(
							'enabled'      => true,
							'order'        => 1,
							'order_status' => 'wc-completed',
						),
					),
				)
			);
			$this->enable_shop_cod();
			$order   = $this->till_order();
			$cashier = $this->factory->user->create_and_get( array( 'role' => 'administrator' ) );
			$this->send_with_token( $order, 'cod', $cashier );
			$this->assertSame( 0, get_current_user_id() );

			$this->pay();

			$fresh = wc_get_order( $order->get_id() );
			$this->assertSame( 'completed', $fresh->get_status() );
			$this->assertNotNull( $fresh->get_date_paid() );
			$rows = Ledger::instance()->read( $fresh );
			$this->assertCount( 1, $rows );
			$this->assertSame( 'webview', $rows[0]['source'] );
			$this->assertSame( 'cod', $rows[0]['method_id'] );
			$this->assertSame( 'captured', $rows[0]['status'] );
		} finally {
			Payment_Gateways_Section::register_free_tier_rule();
		}
	}

	/** A cashier limited to their own orders gets the shop list for a web order. */
	public function test_pay_page_token_of_a_user_who_may_not_edit_is_refused(): void {
		$caps = array( 'read', 'access_woocommerce_pos', 'publish_shop_orders', 'edit_shop_orders' );
		add_role( 'wcpos_test_minimal_pos', 'Minimal POS', array_fill_keys( $caps, true ) );
		try {
			$cashier = $this->factory->user->create_and_get( array( 'role' => 'wcpos_test_minimal_pos' ) );
			$this->assertTrue( Cashier::instance()->can_open_pos( $cashier ) );
			$this->assertFalse( user_can( $cashier, 'edit_others_shop_orders' ) );
			$order = OrderHelper::create_order(
				array(
					'customer_id' => 0,
					'total'       => 50,
				)
			);
			$order->set_created_via( 'checkout' );
			$order->save();
			$this->send_with_token( $order, 'pos_cash', $cashier );
			$this->assertSame( 'mismatch', Form_Handler::cashier_token_status( $order ) );

			$this->pay();

			$this->assert_pay_page_refused( $order );
		} finally {
			remove_role( 'wcpos_test_minimal_pos' );
		}
	}

	/**
	 * The cashier must be able to edit the order the gateway receives.
	 *
	 * @dataProvider gateways
	 */
	public function test_process_payment_checks_the_order_that_is_paid( string $gateway ): void {
		$caps = array( 'read', 'access_woocommerce_pos', 'publish_shop_orders', 'edit_shop_orders' );
		add_role( 'wcpos_test_minimal_pos', 'Minimal POS', array_fill_keys( $caps, true ) );
		try {
			$cashier = $this->factory->user->create_and_get( array( 'role' => 'wcpos_test_minimal_pos' ) );
			$a       = $this->guest_order();
			$a->update_meta_data( '_pos_user', (string) $cashier->ID );
			$a->save();
			$b = $this->guest_order();
			$this->send_with_token( $a, $gateway, $cashier );
			$this->assertSame( 0, get_current_user_id() );
			$this->assertSame( '', Form_Handler::cashier_token_status( $a ) );
			$this->assertSame( 'mismatch', Form_Handler::cashier_token_status( $b ) );

			$result = Gateways::registered()[ $gateway ]->process_payment( $b->get_id() );

			$this->assertSame( 'failure', $result['result'] );
			$fresh = wc_get_order( $b->get_id() );
			$this->assertSame( 'pending', $fresh->get_status() );
			$this->assertNull( $fresh->get_date_paid() );
			$this->assert_nothing_paid();
		} finally {
			remove_role( 'wcpos_test_minimal_pos' );
		}
	}

	/** A signed-in cashier gets the configured POS list without an order. */
	public function test_list_for_a_pos_user_is_the_pos_list(): void {
		$this->login_as_administrator();
		$this->send( array(), array(), array( 'HTTP_X_WCPOS' => '1' ) );
		$this->assertTrue( wcpos_request() );

		$available = WC()->payment_gateways()->get_available_payment_gateways();

		$this->assertSame( array( 'pos_cash', 'pos_card' ), array_keys( $available ) );
	}

	/** A signed-in cashier gets the shop list on an unmarked request. */
	public function test_list_for_an_unmarked_pos_user_is_the_shop_list(): void {
		$this->login_as_administrator();
		$this->send( array(), array(), array() );
		$this->assertFalse( wcpos_request() );

		$available = WC()->payment_gateways()->get_available_payment_gateways();

		$this->assertArrayNotHasKey( 'pos_cash', $available );
		$this->assertArrayNotHasKey( 'pos_card', $available );
	}

	/**
	 * A signed-in customer gets the shop list.
	 *
	 * @dataProvider markers
	 */
	public function test_list_for_a_signed_in_customer_is_the_shop_list( array $get, array $post, array $server, bool $marked ): void {
		$user = $this->factory->user->create_and_get( array( 'role' => 'customer' ) );
		wp_set_current_user( $user->ID );
		$this->assertFalse( Cashier::instance()->can_open_pos( $user ) );
		$this->send( $get, $post, $server );
		$this->assertSame( $marked, wcpos_request() );

		$available = WC()->payment_gateways()->get_available_payment_gateways();

		$this->assertArrayNotHasKey( 'pos_cash', $available );
		$this->assertArrayNotHasKey( 'pos_card', $available );
	}

	/**
	 * A signed-in customer's own order stays unchanged.
	 *
	 * @dataProvider gateways
	 */
	public function test_process_payment_by_a_signed_in_customer_writes_nothing( string $gateway ): void {
		$user_id = $this->factory->user->create( array( 'role' => 'customer' ) );
		$this->assert_process_payment_writes_nothing( $gateway, $user_id );
	}

	/** The shop keeps its own gateway objects and presentation. */
	public function test_guest_list_is_returned_unchanged(): void {
		$this->send( array(), array(), array( 'HTTP_X_WCPOS' => '1' ) );
		$this->assertTrue( wcpos_request() );
		$gateway          = new \WC_Gateway_BACS();
		$gateway->enabled = 'no';
		$gateway->title   = 'Shop transfer';
		$shop             = array( $gateway->id => $gateway );
		$cash             = Gateways::registered()['pos_cash'];
		$this->assertSame( 'no', $cash->enabled );

		$available = $this->gateways->available_payment_gateways( $shop );

		$this->assertSame( $shop, $available );
		$this->assertSame( 'no', $gateway->enabled );
		$this->assertSame( 'Shop transfer', $gateway->title );
		$this->assertSame( 'no', $cash->enabled );
	}

	/**
	 * Only a cashier may record a form payment.
	 *
	 * @dataProvider gateways
	 */
	public function test_process_payment_without_cashier_writes_nothing( string $gateway ): void {
		$this->assert_process_payment_writes_nothing( $gateway, 0 );
	}

	private function assert_process_payment_writes_nothing( string $gateway, int $user_id ): void {
		wp_set_current_user( $user_id );
		$order = $this->guest_order();
		if ( $user_id ) {
			$order->set_customer_id( $user_id );
			$order->save();
		}

		$status = $order->get_status();
		$total  = $order->get_total();
		$method = $order->get_payment_method();
		$post   = array( $gateway . '_payment_nonce_field' => wp_create_nonce( $gateway . '_payment_nonce' ) );
		if ( 'pos_card' === $gateway ) {
			$post['pos-cashback'] = '20';
		}
		$this->send( array(), $post, array( 'HTTP_X_WCPOS' => '1' ) );
		$this->assertTrue( wcpos_request() );
		$errors = wc_notice_count( 'error' );

		$result = Gateways::registered()[ $gateway ]->process_payment( $order->get_id() );

		$this->assertSame( 'failure', $result['result'] );
		$fresh = wc_get_order( $order->get_id() );
		$this->assertSame( $status, $fresh->get_status() );
		$this->assertSame( $total, $fresh->get_total() );
		$this->assertSame( $method, $fresh->get_payment_method() );
		$this->assertFalse( $fresh->meta_exists( '_pos_cash_amount_tendered' ) );
		$this->assertFalse( $fresh->meta_exists( '_pos_card_cashback' ) );
		$this->assert_nothing_paid();
		$this->assertSame( $errors + 1, wc_notice_count( 'error' ) );
	}
}
