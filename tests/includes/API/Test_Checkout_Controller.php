<?php
/**
 * Tests for the POS checkout controller.
 *
 * @package WCPOS\WooCommercePOS\Tests\API
 */

namespace WCPOS\WooCommercePOS\Tests\API;

use Automattic\WooCommerce\RestApi\UnitTests\Helpers\OrderHelper;
use Automattic\WooCommerce\RestApi\UnitTests\Helpers\ProductHelper;

/**
 * Checkout controller tests.
 *
 * @internal
 *
 * @coversNothing
 */
class Test_Checkout_Controller extends WCPOS_REST_Unit_Test_Case {
	/** Direct gateway checkout validates stock before dispatch. */
	public function test_checkout_validates_stock_before_dispatching_gateway(): void {
		global $wpdb;

		$original_settings = get_option( 'woocommerce_pos_settings_checkout' );
		update_option( 'woocommerce_pos_settings_checkout', array( 'prevent_overselling' => true ) );
		// wcpos_request() reads getallheaders()/$_SERVER, not the WP_REST_Request
		// object, so the base class's X-WCPOS request header is not enough here.
		$_SERVER['HTTP_X_WCPOS'] = '1';
		$product = ProductHelper::create_simple_product(
			array(
				'manage_stock'  => true,
				'stock_quantity' => 1,
				'backorders'    => 'no',
			)
		);
		$order = wc_create_order();
		$order->set_status( 'pos-open' );
		$order->set_payment_method( 'pos_cash' );
		$item_id = $order->add_product( $product, 1 );
		$order->calculate_totals();
		$order->save();
		wc_reserve_stock_for_order( $order );
		$item = $order->get_item( $item_id );
		$item->set_quantity( 2 );
		$item->save();

		try {
			$request = $this->wp_rest_post_request( '/wcpos/v2/orders/' . $order->get_id() . '/checkout' );
			$request->set_header( 'X-WCPOS-Idempotency-Key', wp_generate_uuid4() );
			$request->set_body_params(
				array(
					'gateway_id'   => 'pos_cash',
					'action'       => 'start',
					'payment_data' => array( 'amount_tendered' => $order->get_total() ),
				)
			);

			$response = $this->server->dispatch( $request );
			$data     = $response->get_data();

			$this->assertSame( 400, $response->get_status(), wp_json_encode( $data ) );
			$this->assertSame( 'wcpos_insufficient_stock', $data['code'] );
			$this->assertSame( 'pos-open', wc_get_order( $order->get_id() )->get_status() );
			$this->assertSame(
				0,
				(int) $wpdb->get_var(
					$wpdb->prepare(
						"SELECT COUNT(*) FROM {$wpdb->wc_reserved_stock} WHERE order_id = %d",
						$order->get_id()
					)
				),
				'a rejected checkout must release its restored reservation'
			);
		} finally {
			wc_release_stock_for_order( $order );
			unset( $_SERVER['HTTP_X_WCPOS'] );
			if ( false === $original_settings ) {
				delete_option( 'woocommerce_pos_settings_checkout' );
			} else {
				update_option( 'woocommerce_pos_settings_checkout', $original_settings );
			}
		}
	}

	/**
	 * It releases the idempotency claim after a successful checkout.
	 */
	public function test_checkout_releases_idempotency_claim_after_success(): void {
		$key   = wp_generate_uuid4();
		$order = OrderHelper::create_order(
			array(
				'payment_method' => 'pos_cash',
				'total'          => '50.00',
			)
		);

		$request = $this->wp_rest_post_request( '/wcpos/v1/orders/' . $order->get_id() . '/checkout' );
		$request->set_header( 'X-WCPOS-Idempotency-Key', $key );
		$request->set_body_params(
			array(
				'gateway_id'   => 'pos_cash',
				'action'       => 'start',
				'payment_data' => array(
					'amount_tendered' => '50.00',
				),
			)
		);

		$response = $this->server->dispatch( $request );

		$this->assertSame( 200, $response->get_status() );
		$this->assertFalse( get_option( $this->get_claim_option_key( $order->get_id(), $key ) ) );
	}

	/**
	 * It releases the idempotency claim when checkout processing throws.
	 */
	public function test_checkout_releases_idempotency_claim_when_gateway_throws(): void {
		global $wpdb;

		$original_settings = get_option( 'woocommerce_pos_settings_checkout' );
		update_option( 'woocommerce_pos_settings_checkout', array( 'prevent_overselling' => true ) );
		$_SERVER['HTTP_X_WCPOS'] = '1';
		$product = ProductHelper::create_simple_product(
			array(
				'manage_stock'   => true,
				'stock_quantity' => 5,
				'backorders'     => 'no',
			)
		);
		$key     = wp_generate_uuid4();
		$order   = OrderHelper::create_order(
			array(
				'payment_method' => 'pos_cash',
				'total'          => '50.00',
			)
		);
		$order->add_product( $product, 1 );
		$order->save();

		$request = $this->wp_rest_post_request( '/wcpos/v2/orders/' . $order->get_id() . '/checkout' );
		$request->set_header( 'X-WCPOS-Idempotency-Key', $key );
		$request->set_body_params(
			array(
				'gateway_id'   => 'pos_cash',
				'action'       => 'start',
				'payment_data' => array(
					'amount_tendered' => '50.00',
				),
			)
		);

		$callback = static function () {
			throw new \RuntimeException( 'boom' );
		};

		add_filter( 'wcpos_process_checkout_action_pos_cash', $callback, 1 );

		try {
			$this->server->dispatch( $request );
			$this->fail( 'Expected checkout processing to throw.' );
		} catch ( \RuntimeException $exception ) {
			$this->assertSame( 'boom', $exception->getMessage() );
			$this->assertFalse( get_option( $this->get_claim_option_key( $order->get_id(), $key ) ) );
			$this->assertSame(
				0,
				(int) $wpdb->get_var(
					$wpdb->prepare(
						"SELECT COUNT(*) FROM {$wpdb->wc_reserved_stock} WHERE order_id = %d",
						$order->get_id()
					)
				),
				'a gateway exception must release checkout stock'
			);
		} finally {
			remove_filter( 'wcpos_process_checkout_action_pos_cash', $callback, 1 );
			unset( $_SERVER['HTTP_X_WCPOS'] );
			if ( false === $original_settings ) {
				delete_option( 'woocommerce_pos_settings_checkout' );
			} else {
				update_option( 'woocommerce_pos_settings_checkout', $original_settings );
			}
		}
	}

	/**
	 * While another payment operation holds the order lock, checkout answers the money routes' locked
	 * refusal without dispatching the gateway, and releases its claim so the same key can retry.
	 */
	public function test_checkout_while_order_is_locked_returns_409_without_dispatch_and_releases_claim(): void {
		// Arrange: a v2 money command elsewhere holds the order (a second lock object, as another request would).
		$key   = wp_generate_uuid4();
		$order = OrderHelper::create_order(
			array(
				'payment_method' => 'pos_cash',
				'total'          => '50.00',
			)
		);
		$calls = 0;
		$spy   = static function ( $state ) use ( &$calls ) {
			++$calls;
			return $state;
		};
		add_filter( 'wcpos_process_checkout_action_pos_cash', $spy, 1 );
		$other = new \WCPOS\WooCommercePOS\Payments\Contract\Order_Lock();
		$this->assertTrue( $other->acquire( $order->get_id() ) );
		$request = $this->wp_rest_post_request( '/wcpos/v2/orders/' . $order->get_id() . '/checkout' );
		$request->set_header( 'X-WCPOS-Idempotency-Key', $key );
		$request->set_body_params(
			array(
				'gateway_id'   => 'pos_cash',
				'action'       => 'start',
				'payment_data' => array( 'amount_tendered' => '50.00' ),
			)
		);

		try {
			// Act.
			$locked = $this->server->dispatch( $request );
		} finally {
			$other->release( $order->get_id() );
		}
		$retry = $this->server->dispatch( $request );
		remove_filter( 'wcpos_process_checkout_action_pos_cash', $spy, 1 );

		// Assert.
		$this->assertSame( 409, $locked->get_status() );
		$this->assertSame( 'wcpos_payment_locked', $locked->get_data()['code'] );
		$this->assertSame( 1, $locked->get_data()['data']['retry_after'] );
		$this->assertSame( 200, $retry->get_status() );
		$this->assertSame( 'completed', $retry->get_data()['status'] );
		$this->assertSame( 1, $calls, 'only the retry reaches the gateway' );
		$this->assertFalse( get_option( $this->get_claim_option_key( $order->get_id(), $key ) ) );
	}

	/** It releases checkout stock when the gateway returns an error. */
	public function test_checkout_releases_stock_when_gateway_returns_error(): void {
		global $wpdb;

		$original_settings = get_option( 'woocommerce_pos_settings_checkout' );
		update_option( 'woocommerce_pos_settings_checkout', array( 'prevent_overselling' => true ) );
		$_SERVER['HTTP_X_WCPOS'] = '1';
		$product = ProductHelper::create_simple_product(
			array(
				'manage_stock'   => true,
				'stock_quantity' => 5,
				'backorders'     => 'no',
			)
		);
		$order = OrderHelper::create_order(
			array(
				'payment_method' => 'pos_cash',
				'total'          => '50.00',
			)
		);
		$order->add_product( $product, 1 );
		$order->save();
		$callback = static function () {
			return new \WP_Error( 'gateway_failed', 'Gateway failed.', array( 'status' => 502 ) );
		};
		add_filter( 'wcpos_process_checkout_action_pos_cash', $callback, 1 );

		try {
			$request = $this->wp_rest_post_request( '/wcpos/v2/orders/' . $order->get_id() . '/checkout' );
			$request->set_header( 'X-WCPOS-Idempotency-Key', wp_generate_uuid4() );
			$request->set_body_params(
				array(
					'gateway_id'   => 'pos_cash',
					'action'       => 'start',
					'payment_data' => array( 'amount_tendered' => '50.00' ),
				)
			);

			$response = $this->server->dispatch( $request );

			$this->assertSame( 502, $response->get_status() );
			$this->assertSame( 'gateway_failed', $response->get_data()['code'] );
			$this->assertSame(
				0,
				(int) $wpdb->get_var(
					$wpdb->prepare(
						"SELECT COUNT(*) FROM {$wpdb->wc_reserved_stock} WHERE order_id = %d",
						$order->get_id()
					)
				),
				'a gateway error must release checkout stock'
			);
		} finally {
			remove_filter( 'wcpos_process_checkout_action_pos_cash', $callback, 1 );
			unset( $_SERVER['HTTP_X_WCPOS'] );
			if ( false === $original_settings ) {
				delete_option( 'woocommerce_pos_settings_checkout' );
			} else {
				update_option( 'woocommerce_pos_settings_checkout', $original_settings );
			}
		}
	}

	/**
	 * It returns a completed state for POS cash checkout.
	 */
	public function test_post_checkout_start_returns_completed_state_for_pos_cash(): void {
		$order = OrderHelper::create_order(
			array(
				'payment_method' => 'pos_cash',
				'total'          => '50.00',
			)
		);

		$request = $this->wp_rest_post_request( '/wcpos/v1/orders/' . $order->get_id() . '/checkout' );
		$request->set_header( 'X-WCPOS-Idempotency-Key', wp_generate_uuid4() );
		$request->set_body_params(
			array(
				'gateway_id'   => 'pos_cash',
				'action'       => 'start',
				'payment_data' => array(
					'amount_tendered' => '50.00',
				),
			)
		);

		$response = $this->server->dispatch( $request );
		$data     = $response->get_data();

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'completed', $data['status'] );
		$this->assertSame( 'pos_cash', $data['gateway_id'] );
		$this->assertSame( $order->get_id(), $data['order_id'] );
		$this->assertArrayHasKey( 'checkout_id', $data );
		$this->assertArrayHasKey( 'provider_data', $data );
		$this->assertArrayHasKey( 'terminal', $data );
		$this->assertTrue( $data['terminal'] );
	}

	/**
	 * The till's checkout (the app calls it on wcpos/v2) records the payment its gateway completed before
	 * it answers: the webview mint the payment hook deferred lands inside the request, not at its shutdown.
	 */
	public function test_post_checkout_pos_cash_records_the_payment_before_it_answers(): void {
		// Arrange.
		$order = OrderHelper::create_order(
			array(
				'payment_method' => 'pos_cash',
				'total'          => '50.00',
			)
		);
		$order->set_created_via( 'woocommerce-pos' );
		$order->save();
		$request = $this->wp_rest_post_request( '/wcpos/v2/orders/' . $order->get_id() . '/checkout' );
		$request->set_header( 'X-WCPOS-Idempotency-Key', wp_generate_uuid4() );
		$request->set_body_params(
			array(
				'gateway_id'   => 'pos_cash',
				'action'       => 'start',
				'payment_data' => array(
					'amount_tendered' => '50.00',
				),
			)
		);

		// Act.
		$response = $this->server->dispatch( $request );

		// Assert: storage holds the row and its completion when the answer is built, with no shutdown in between.
		$this->assertSame( 'completed', $response->get_data()['status'] );
		$stored = wc_get_order( $order->get_id() );
		$rows   = \WCPOS\WooCommercePOS\Payments\Contract\Ledger::instance()->read( $stored );
		$this->assertSame( array( '50.00' ), array_column( $rows, 'amount' ) );
		$this->assertSame( array( 'captured' ), array_column( $rows, 'status' ) );
		$this->assertSame( array( $rows[0]['id'] ), \WCPOS\WooCommercePOS\Payments\Contract\Completion_History::of( $stored )->standing()['payment_ids'] );
	}

	/**
	 * It returns the previously stored checkout state.
	 */
	public function test_get_checkout_returns_last_known_state(): void {
		$order = OrderHelper::create_order(
			array(
				'payment_method' => 'pos_cash',
				'total'          => '50.00',
			)
		);

		$post_request = $this->wp_rest_post_request( '/wcpos/v1/orders/' . $order->get_id() . '/checkout' );
		$post_request->set_header( 'X-WCPOS-Idempotency-Key', wp_generate_uuid4() );
		$post_request->set_body_params(
			array(
				'gateway_id'   => 'pos_cash',
				'action'       => 'start',
				'payment_data' => array(
					'amount_tendered' => '50.00',
				),
			)
		);
		$this->server->dispatch( $post_request );

		$get_request = $this->wp_rest_get_request( '/wcpos/v1/orders/' . $order->get_id() . '/checkout' );
		$response    = $this->server->dispatch( $get_request );
		$data        = $response->get_data();

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'completed', $data['status'] );
		$this->assertSame( 'pos_cash', $data['gateway_id'] );
		$this->assertSame( $order->get_id(), $data['order_id'] );
		$this->assertArrayHasKey( 'checkout_id', $data );
		$this->assertArrayHasKey( 'provider_data', $data );
		$this->assertArrayHasKey( 'terminal', $data );
		$this->assertTrue( $data['terminal'] );
	}

	/** Checkout on another cashier's order needs edit_others_shop_orders. */
	public function test_checkout_non_owner_without_edit_others_returns_403(): void {
		// Arrange.
		$order = $this->create_order_owned_by( get_current_user_id() );
		wp_set_current_user( $this->create_staff_without_edit_others() );
		$request = $this->wp_rest_post_request( '/wcpos/v2/orders/' . $order->get_id() . '/checkout' );
		$request->set_header( 'X-WCPOS-Idempotency-Key', wp_generate_uuid4() );
		$request->set_body_params(
			array(
				'gateway_id'   => 'pos_cash',
				'action'       => 'start',
				'payment_data' => array(
					'amount_tendered' => '50.00',
				),
			)
		);

		// Act.
		$response = $this->server->dispatch( $request );

		// Assert.
		$this->assertSame( 403, $response->get_status() );
		$this->assertSame( 'wcpos_rest_cannot_edit_order', $response->get_data()['code'] );
		$this->assertFalse( wc_get_order( $order->get_id() )->is_paid() );
	}

	/** Reading another cashier's checkout state needs edit_others_shop_orders. */
	public function test_checkout_state_get_non_owner_returns_403(): void {
		// Arrange.
		$order = $this->create_order_owned_by( get_current_user_id() );
		wp_set_current_user( $this->create_staff_without_edit_others() );

		// Act.
		$response = $this->server->dispatch( $this->wp_rest_get_request( '/wcpos/v2/orders/' . $order->get_id() . '/checkout' ) );

		// Assert.
		$this->assertSame( 403, $response->get_status() );
		$this->assertSame( 'wcpos_rest_cannot_edit_order', $response->get_data()['code'] );
	}

	/**
	 * It scopes idempotent checkout replays to a single order.
	 */
	public function test_checkout_idempotency_key_is_scoped_per_order(): void {
		$key    = wp_generate_uuid4();
		$order1 = OrderHelper::create_order(
			array(
				'payment_method' => 'pos_cash',
				'total'          => '50.00',
			)
		);
		$order2 = OrderHelper::create_order(
			array(
				'payment_method' => 'pos_cash',
				'total'          => '30.00',
			)
		);

		$request1 = $this->wp_rest_post_request( '/wcpos/v1/orders/' . $order1->get_id() . '/checkout' );
		$request1->set_header( 'X-WCPOS-Idempotency-Key', $key );
		$request1->set_body_params(
			array(
				'gateway_id'   => 'pos_cash',
				'action'       => 'start',
				'payment_data' => array(
					'amount_tendered' => '50.00',
				),
			)
		);

		$request2 = $this->wp_rest_post_request( '/wcpos/v1/orders/' . $order2->get_id() . '/checkout' );
		$request2->set_header( 'X-WCPOS-Idempotency-Key', $key );
		$request2->set_body_params(
			array(
				'gateway_id'   => 'pos_cash',
				'action'       => 'start',
				'payment_data' => array(
					'amount_tendered' => '30.00',
				),
			)
		);

		$response1 = $this->server->dispatch( $request1 );
		$response2 = $this->server->dispatch( $request2 );

		$this->assertSame( 200, $response1->get_status() );
		$this->assertSame( 200, $response2->get_status() );
		$this->assertSame( $order1->get_id(), $response1->get_data()['order_id'] );
		$this->assertSame( $order2->get_id(), $response2->get_data()['order_id'] );
		$this->assertNotSame( $response1->get_data()['checkout_id'], $response2->get_data()['checkout_id'] );
	}

	/**
	 * It rejects gateways that are not available to POS checkout.
	 */
	public function test_checkout_rejects_gateway_not_available_for_pos(): void {
		$order = OrderHelper::create_order(
			array(
				'payment_method' => 'bacs',
				'total'          => '50.00',
			)
		);

		$request = $this->wp_rest_post_request( '/wcpos/v1/orders/' . $order->get_id() . '/checkout' );
		$request->set_header( 'X-WCPOS-Idempotency-Key', wp_generate_uuid4() );
		$request->set_body_params(
			array(
				'gateway_id' => 'bacs',
				'action'     => 'start',
			)
		);

		$response = $this->server->dispatch( $request );
		$data     = $response->get_data();

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'wcpos_payment_gateway_not_available', $data['code'] );
	}

	/**
	 * It rejects negative tendered cash amounts.
	 */
	public function test_checkout_rejects_negative_tendered_amount(): void {
		$order = OrderHelper::create_order(
			array(
				'payment_method' => 'pos_cash',
				'total'          => '50.00',
			)
		);

		$request = $this->wp_rest_post_request( '/wcpos/v1/orders/' . $order->get_id() . '/checkout' );
		$request->set_header( 'X-WCPOS-Idempotency-Key', wp_generate_uuid4() );
		$request->set_body_params(
			array(
				'gateway_id'   => 'pos_cash',
				'action'       => 'start',
				'payment_data' => array(
					'amount_tendered' => '-1.00',
				),
			)
		);

		$response = $this->server->dispatch( $request );
		$data     = $response->get_data();

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'wcpos_invalid_tendered_amount', $data['code'] );
	}

	/**
	 * It rejects negative cashback amounts.
	 */
	public function test_checkout_rejects_negative_cashback_amount(): void {
		$order = OrderHelper::create_order(
			array(
				'payment_method' => 'pos_card',
				'total'          => '50.00',
			)
		);

		$request = $this->wp_rest_post_request( '/wcpos/v1/orders/' . $order->get_id() . '/checkout' );
		$request->set_header( 'X-WCPOS-Idempotency-Key', wp_generate_uuid4() );
		$request->set_body_params(
			array(
				'gateway_id'   => 'pos_card',
				'action'       => 'start',
				'payment_data' => array(
					'cashback_amount' => '-1.00',
				),
			)
		);

		$response = $this->server->dispatch( $request );
		$data     = $response->get_data();

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'wcpos_invalid_cashback_amount', $data['code'] );
	}

	/**
	 * It accepts a non-WCPOS provider when the gateway contract supports checkout.
	 */
	public function test_checkout_accepts_non_wcpos_provider_when_gateway_contract_supports_checkout(): void {
		$order = OrderHelper::create_order(
			array(
				'payment_method' => 'bacs',
				'total'          => '50.00',
			)
		);

		add_filter(
			'wcpos_payment_gateways_settings',
			static function ( $settings ) {
				$settings['gateways']['bacs']['enabled'] = true;
				return $settings;
			}
		);

		add_filter(
			'wcpos_payment_gateway_supports_checkout',
			static function ( $supports, $gateway ) {
				return 'bacs' === $gateway->id ? true : $supports;
			},
			10,
			2
		);

		add_filter(
			'wcpos_process_checkout_action_bacs',
			static function () use ( $order ) {
				return array(
					'checkout_id'   => 'chk_test',
					'order_id'      => $order->get_id(),
					'gateway_id'    => 'bacs',
					'status'        => 'completed',
					'provider_data' => array(),
					'terminal'      => true,
				);
			},
			10,
			0
		);

		$request = $this->wp_rest_post_request( '/wcpos/v1/orders/' . $order->get_id() . '/checkout' );
		$request->set_header( 'X-WCPOS-Idempotency-Key', wp_generate_uuid4() );
		$request->set_body_params(
			array(
				'gateway_id' => 'bacs',
				'action'     => 'start',
			)
		);

		$response = $this->server->dispatch( $request );
		$data     = $response->get_data();
		$this->assertSame( 200, $response->get_status(), wp_json_encode( $data ) );
		$this->assertSame( 'bacs', $data['gateway_id'] );
	}


	/**
	 * It accepts a direct PHP interface gateway without a legacy checkout hook.
	 */
	public function test_checkout_accepts_interface_gateway_without_legacy_hook(): void {
		$this->ensure_interface_checkout_gateway_class();

		$class_name  = __NAMESPACE__ . '\Interface_Checkout_Test_Gateway';
		$add_gateway = static function ( $gateways ) use ( $class_name ) {
			$gateways[] = $class_name;

			return $gateways;
		};
		$enable_gateway = static function ( $settings ) {
			$settings['gateways']['wcpos_interface_checkout']['enabled'] = true;

			return $settings;
		};

		add_filter( 'woocommerce_payment_gateways', $add_gateway );
		add_filter( 'wcpos_payment_gateways_settings', $enable_gateway );
		$registry                   = \WC_Payment_Gateways::instance();
		$registry->payment_gateways = array();
		$registry->init();

		try {
			$this->assertFalse( has_action( 'wcpos_process_checkout_action_wcpos_interface_checkout' ) );

			$order = OrderHelper::create_order(
				array(
					'payment_method' => 'wcpos_interface_checkout',
					'total'          => '50.00',
				)
			);

			$request = $this->wp_rest_post_request( '/wcpos/v1/orders/' . $order->get_id() . '/checkout' );
			$request->set_header( 'X-WCPOS-Idempotency-Key', wp_generate_uuid4() );
			$request->set_body_params(
				array(
					'gateway_id'   => 'wcpos_interface_checkout',
					'action'       => 'start',
					'payment_data' => array(
						'reader_id' => 'rdr_checkout',
					),
				)
			);

			$response = $this->server->dispatch( $request );
			$data     = $response->get_data();

			$this->assertSame( 200, $response->get_status(), wp_json_encode( $data ) );
			$this->assertSame( 'completed', $data['status'] );
			$this->assertSame( 'wcpos_interface_checkout', $data['gateway_id'] );
			$this->assertSame( 'rdr_checkout', $data['provider_data']['reader_id'] );
		} finally {
			remove_filter( 'woocommerce_payment_gateways', $add_gateway );
			remove_filter( 'wcpos_payment_gateways_settings', $enable_gateway );
			$registry->payment_gateways = array();
			$registry->init();
		}
	}

	/**
	 * Ensure the interface-only checkout gateway exists after the production interface is loaded.
	 */
	private function ensure_interface_checkout_gateway_class(): void {
		if ( ! interface_exists( 'WCPOS\\WooCommercePOS\\Payments\\Gateway_Adapter_Interface' ) ) {
			$this->fail( 'Gateway_Adapter_Interface must exist for direct POS gateway adapters.' );
		}

		if ( class_exists( __NAMESPACE__ . '\\Interface_Checkout_Test_Gateway', false ) ) {
			return;
		}

		eval(
			'namespace ' . __NAMESPACE__ . ';' .
			'class Interface_Checkout_Test_Gateway extends \\WC_Payment_Gateway implements \\WCPOS\\WooCommercePOS\\Payments\\Gateway_Adapter_Interface {' .
			'public function __construct() { $this->id = "wcpos_interface_checkout"; $this->title = "Interface Checkout"; $this->description = ""; $this->enabled = "yes"; $this->supports = array( "products" ); }' .
			'public function get_pos_provider( ?\\WP_REST_Request $request = null ): string { return "interface_provider"; }' .
			'public function get_pos_type( ?\\WP_REST_Request $request = null ): string { return "terminal"; }' .
			'public function get_pos_provider_data( ?\\WP_REST_Request $request = null ): array { return array(); }' .
			'public function supports_pos_checkout( ?\\WP_REST_Request $request = null ): bool { return true; }' .
			'public function supports_pos_automatic_refunds( ?\\WP_REST_Request $request = null ): bool { return false; }' .
			'public function supports_pos_provider_refunds( ?\\WP_REST_Request $request = null ): bool { return false; }' .
			'public function get_pos_bootstrap_response( array $context, ?\\WP_REST_Request $request = null ): array { return array( "gateway_id" => $this->id, "status" => "ready", "expires_at" => null, "provider_data" => array() ); }' .
			'public function process_pos_checkout_action( array $state, string $action, array $payment_data, \\WC_Order $order, ?\\WP_REST_Request $request = null ) { $state["status"] = "completed"; $state["provider_data"] = array( "reader_id" => $payment_data["reader_id"] ?? "" ); return $state; }' .
			'}'
		);
	}

	/**
	 * Build the in-flight claim option key for an order-scoped checkout request.
	 *
	 * Keep this in sync with Checkout_Controller::get_idempotency_scope(), which
	 * currently returns 'checkout:' . $order_id before the hashed key suffix.
	 *
	 * @param int    $order_id Order ID.
	 * @param string $key      Idempotency key.
	 */
	private function get_claim_option_key( int $order_id, string $key ): string {
		return 'wcpos_idempotency_claim_' . md5( 'checkout:' . $order_id . '|' . $key );
	}

	/**
	 * Create a POS user who may edit only their own orders.
	 */
	private function create_staff_without_edit_others(): int {
		$user = $this->factory->user->create_and_get( array( 'role' => 'subscriber' ) );
		foreach ( array( 'access_woocommerce_pos', 'publish_shop_orders', 'edit_shop_orders' ) as $cap ) {
			$user->add_cap( $cap );
		}

		return $user->ID;
	}

	/**
	 * Create an unpaid POS cash order assigned to a cashier.
	 *
	 * @param int $cashier_id Cashier the order is assigned to.
	 */
	private function create_order_owned_by( int $cashier_id ): \WC_Order {
		$order = OrderHelper::create_order(
			array(
				'payment_method' => 'pos_cash',
				'total'          => '50.00',
			)
		);
		$order->set_created_via( 'woocommerce-pos' );
		$order->update_meta_data( '_pos_user', (string) $cashier_id );
		$order->save();

		return $order;
	}
}
