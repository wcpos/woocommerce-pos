<?php

namespace WCPOS\WooCommercePOS\Tests\API;

use Automattic\WooCommerce\RestApi\UnitTests\Helpers\CouponHelper;
use Automattic\WooCommerce\RestApi\UnitTests\Helpers\CustomerHelper;
use Automattic\WooCommerce\RestApi\UnitTests\Helpers\OrderHelper;
use Automattic\WooCommerce\RestApi\UnitTests\Helpers\ProductHelper;
use Ramsey\Uuid\Uuid;
use WC_Order;
use WC_Order_Item_Fee;
use WC_Order_Item_Product;
use WCPOS\WooCommercePOS\API\V1\Orders_Controller;
use WCPOS\WooCommercePOS\Tests\API\Traits\Order_Address_Scrub_Helpers;
use WCPOS\WooCommercePOS\Tests\Helpers\POSLineItemHelper;
use const WCPOS\WooCommercePOS\VERSION;
use WCPOS\WooCommercePOS\Tests\Helpers\Ledger_Seed;

/**
 * @internal
 *
 * @coversNothing
 */
class Test_Orders_Controller extends WCPOS_REST_Unit_Test_Case {
	use Order_Address_Scrub_Helpers;

	public function setup(): void {
		parent::setUp();
		$this->endpoint = new Orders_Controller();
	}

	public function tearDown(): void {
		// The test framework only resets permalinks for core tests, so undo
		// set_permalink_structure() here or it leaks into later test classes.
		$this->set_permalink_structure( '' );

		parent::tearDown();
	}

	public function test_namespace_property(): void {
		$namespace = $this->get_reflected_property_value( 'namespace' );

		$this->assertEquals( 'wcpos/v1', $namespace );
	}

	public function test_rest_base(): void {
		$rest_base = $this->get_reflected_property_value( 'rest_base' );

		$this->assertEquals( 'orders', $rest_base );
	}

	/**
	 * Test route registration.
	 */
	public function test_register_routes(): void {
		$routes = $this->server->get_routes();
		$this->assertArrayHasKey( '/wcpos/v1/orders', $routes );
		$this->assertArrayHasKey( '/wcpos/v1/orders/(?P<id>[\d]+)', $routes );
		$this->assertArrayHasKey( '/wcpos/v1/orders/batch', $routes );

		// added by WCPOS
		$this->assertArrayHasKey( '/wcpos/v1/orders/(?P<order_id>[\d]+)/email', $routes );
		$this->assertArrayHasKey( '/wcpos/v1/orders/statuses', $routes );
	}

	/**
	 * Get all expected fields.
	 */
	/**
	 * Get all expected fields.
	 */
	public function get_expected_response_fields() {
		return array(
			'id',
			'parent_id',
			'number',
			'order_key',
			'created_via',
			'version',
			'status',
			'currency',
			'date_created',
			'date_created_gmt',
			'date_modified',
			'date_modified_gmt',
			'discount_total',
			'discount_tax',
			'shipping_total',
			'shipping_tax',
			'cart_tax',
			'total',
			'total_tax',
			'prices_include_tax',
			'customer_id',
			'customer_ip_address',
			'customer_user_agent',
			'customer_note',
			'billing',
			'shipping',
			'payment_method',
			'payment_method_title',
			'transaction_id',
			'date_paid',
			'date_paid_gmt',
			'date_completed',
			'date_completed_gmt',
			'cart_hash',
			'meta_data',
			'line_items',
			'tax_lines',
			'shipping_lines',
			'fee_lines',
			'coupon_lines',
			'currency_symbol',
			'refunds',
			'payment_url',
			'is_editable',
			'needs_payment',
			'needs_processing',
			'tax_ids',
		);
	}

	public function test_order_api_get_all_fields(): void {
		$expected_response_fields = $this->get_expected_response_fields();

		$order       = OrderHelper::create_order();
		$request     = $this->wp_rest_get_request( '/wcpos/v1/orders/' . $order->get_id() );
		$response    = $this->server->dispatch( $request );

		$this->assertEquals( 200, $response->get_status() );

		$response_fields = array_keys( $response->get_data() );

		$this->assertEmpty( array_diff( $expected_response_fields, $response_fields ), 'These fields were expected but not present in WCPOS API response: ' . print_r( array_diff( $expected_response_fields, $response_fields ), true ) );

		$this->assertEmpty( array_diff( $response_fields, $expected_response_fields ), 'These fields were not expected in the WCPOS API response: ' . print_r( array_diff( $response_fields, $expected_response_fields ), true ) );
	}

	public function test_order_api_get_all_ids(): void {
		$order1    = OrderHelper::create_order();
		$order2    = OrderHelper::create_order();
		$request   = $this->wp_rest_get_request( '/wcpos/v1/orders' );
		$request->set_param( 'posts_per_page', -1 );
		$request->set_param( 'fields', array( 'id' ) );

		$response = $this->server->dispatch( $request );
		$this->assertEquals( 200, $response->get_status() );

		$data    = $response->get_data();
		$ids     = wp_list_pluck( $data, 'id' );

		$this->assertEqualsCanonicalizing( array( $order1->get_id(), $order2->get_id() ), $ids );
	}

	public function test_order_api_get_all_ids_with_register_returns_only_matching_cpt_order(): void {
		$register = '550e8400-e29b-41d4-a716-446655440000';
		OrderHelper::create_order();
		$matching_order = OrderHelper::create_order();
		$matching_order->add_meta_data( '_wcpos_register', $register, true );
		$matching_order->save();

		$request = $this->wp_rest_get_request( '/wcpos/v2/orders' );
		$request->set_param( 'pos_register', $register );
		$response = $this->server->dispatch( $request );
		$this->assertSame( array( $matching_order->get_id() ), wp_list_pluck( $response->get_data(), 'id' ) );

		$request = $this->wp_rest_get_request( '/wcpos/v1/orders' );
		$request->set_param( 'posts_per_page', -1 );
		$request->set_param( 'fields', array( 'id' ) );
		$request->set_param( 'pos_register', $register );

		$response = $this->server->dispatch( $request );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array( $matching_order->get_id() ), wp_list_pluck( $response->get_data(), 'id' ) );
	}

	public function test_order_api_get_all_ids_with_date_modified_gmt(): void {
		$order1    = OrderHelper::create_order();
		$order2    = OrderHelper::create_order();
		$request   = $this->wp_rest_get_request( '/wcpos/v1/orders' );
		$request->set_param( 'posts_per_page', -1 );
		$request->set_param( 'fields', array( 'id', 'date_modified_gmt' ) );

		$response = $this->server->dispatch( $request );
		$this->assertEquals( 200, $response->get_status() );

		$data    = $response->get_data();
		$ids     = wp_list_pluck( $data, 'id' );

		$this->assertEqualsCanonicalizing( array( $order1->get_id(), $order2->get_id() ), $ids );

		// Verify that date_modified_gmt is present for all products and correctly formatted.
		foreach ( $data as $d ) {
			$this->assertArrayHasKey( 'date_modified_gmt', $d, "The 'date_modified_gmt' field is missing for product ID {$d['id']}." );
			$this->assertMatchesRegularExpression( '/\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(Z|(\+\d{2}:\d{2}))?/', $d['date_modified_gmt'], "The 'date_modified_gmt' field for product ID {$d['id']} is not correctly formatted." );
		}
	}

	public function test_order_api_get_all_ids_with_include_filter(): void {
		$order1  = OrderHelper::create_order();
		$order2  = OrderHelper::create_order();
		$request = $this->wp_rest_get_request( '/wcpos/v1/orders' );
		$request->set_param( 'posts_per_page', -1 );
		$request->set_param( 'fields', array( 'id' ) );
		$request->set_param( 'include', array( $order1->get_id() ) );

		$response = $this->server->dispatch( $request );
		$this->assertEquals( 200, $response->get_status() );

		$ids = wp_list_pluck( $response->get_data(), 'id' );

		$this->assertEquals( array( $order1->get_id() ), $ids );
		$this->assertNotContains( $order2->get_id(), $ids );
	}

	public function test_order_api_get_all_ids_with_exclude_filter(): void {
		$order1  = OrderHelper::create_order();
		$order2  = OrderHelper::create_order();
		$request = $this->wp_rest_get_request( '/wcpos/v1/orders' );
		$request->set_param( 'posts_per_page', -1 );
		$request->set_param( 'fields', array( 'id' ) );
		$request->set_param( 'exclude', array( $order1->get_id() ) );

		$response = $this->server->dispatch( $request );
		$this->assertEquals( 200, $response->get_status() );

		$ids = wp_list_pluck( $response->get_data(), 'id' );

		$this->assertNotContains( $order1->get_id(), $ids );
		$this->assertContains( $order2->get_id(), $ids );
	}

	/**
	 * Each order needs a UUID.
	 */
	public function test_order_response_contains_uuid_meta_data(): void {
		$order     = OrderHelper::create_order();
		$request   = $this->wp_rest_get_request( '/wcpos/v1/orders/' . $order->get_id() );
		$response  = $this->server->dispatch( $request );

		$data = $response->get_data();

		$this->assertEquals( 200, $response->get_status() );

		$found      = false;
		$uuid_value = '';
		$count      = 0;

		// Look for the _woocommerce_pos_uuid key in meta_data
		foreach ( $data['meta_data'] as $meta ) {
			if ( '_woocommerce_pos_uuid' === $meta['key'] ) {
				$count++;
				$uuid_value = $meta['value'];
			}
		}

		$this->assertEquals( 1, $count, 'There should only be one _woocommerce_pos_uuid.' );
		$this->assertTrue( Uuid::isValid( $uuid_value ), 'The UUID value is not valid.' );
	}

	/**
	 * This works on the app, but not in the test??
	 */
	public function test_orderby_status(): void {
		$order1    = OrderHelper::create_order( array( 'status' => 'pending' ) );
		$order2    = OrderHelper::create_order( array( 'status' => 'completed' ) );
		$order3    = OrderHelper::create_order( array( 'status' => 'on-hold' ) );
		$order4    = OrderHelper::create_order( array( 'status' => 'processing' ) );
		$request   = $this->wp_rest_get_request( '/wcpos/v1/orders' );
		$request->set_query_params(
			array(
				'orderby' => 'status',
				'order'   => 'asc',
			)
		);
		$response = $this->server->dispatch( $request );
		$data     = $response->get_data();
		$statuses = wp_list_pluck( $data, 'status' );

		$this->assertEquals( array( 'completed', 'on-hold', 'pending', 'processing' ), $statuses );

		// reverse order
		$request->set_query_params(
			array(
				'orderby' => 'status',
				'order'   => 'desc',
			)
		);
		$response = $this->server->dispatch( $request );
		$data     = $response->get_data();
		$statuses = wp_list_pluck( $data, 'status' );

		$this->assertEquals( array( 'processing', 'pending', 'on-hold', 'completed' ), $statuses );
	}

	public function test_orderby_customer(): void {
		$customer1 = CustomerHelper::create_customer();
		$customer2 = CustomerHelper::create_customer();
		OrderHelper::create_order( array( 'customer_id' => $customer1->get_id() ) );
		OrderHelper::create_order( array( 'customer_id' => $customer2->get_id() ) );
		$request = $this->wp_rest_get_request( '/wcpos/v1/orders' );
		$request->set_query_params(
			array(
				'orderby' => 'customer_id',
				'order'   => 'asc',
			)
		);
		$response     = $this->server->dispatch( $request );
		$data         = $response->get_data();
		$customer_ids = wp_list_pluck( $data, 'customer_id' );

		// Customer IDs should be sorted in ascending order
		$expected_asc = array( $customer1->get_id(), $customer2->get_id() );
		sort( $expected_asc );
		$this->assertEquals( $expected_asc, $customer_ids );

		// reverse order
		$request->set_query_params(
			array(
				'orderby' => 'customer_id',
				'order'   => 'desc',
			)
		);
		$response     = $this->server->dispatch( $request );
		$data         = $response->get_data();
		$customer_ids = wp_list_pluck( $data, 'customer_id' );

		$expected_desc = array( $customer1->get_id(), $customer2->get_id() );
		rsort( $expected_desc );
		$this->assertEquals( $expected_desc, $customer_ids );
	}

	public function test_orderby_payment_method(): void {
		$order1    = OrderHelper::create_order( array( 'payment_method' => 'pos_cash' ) );
		$order2    = OrderHelper::create_order( array( 'payment_method' => 'pos_card' ) );
		$request   = $this->wp_rest_get_request( '/wcpos/v1/orders' );
		$request->set_query_params(
			array(
				'orderby' => 'payment_method',
				'order'   => 'asc',
			)
		);
		$response        = $this->server->dispatch( $request );
		$data            = $response->get_data();
		$payment_methods = wp_list_pluck( $data, 'payment_method_title' );

		$this->assertEquals( $payment_methods, array( 'Card', 'Cash' ) );

		// reverse order
		$request->set_query_params(
			array(
				'orderby' => 'payment_method',
				'order'   => 'desc',
			)
		);
		$response        = $this->server->dispatch( $request );
		$data            = $response->get_data();
		$payment_methods = wp_list_pluck( $data, 'payment_method_title' );

		$this->assertEquals( $payment_methods, array( 'Cash', 'Card' ) );
	}

	public function test_orderby_total(): void {
		$order1    = OrderHelper::create_order( array( 'total' => 9.99 ) );
		$order2    = OrderHelper::create_order( array( 'total' => 100.00 ) );
		$order3    = OrderHelper::create_order( array( 'total' => 1000.00 ) );
		$request   = $this->wp_rest_get_request( '/wcpos/v1/orders' );
		$request->set_query_params(
			array(
				'orderby' => 'total',
				'order'   => 'asc',
			)
		);
		$response = $this->server->dispatch( $request );
		$data     = $response->get_data();
		$totals   = wp_list_pluck( $data, 'total' );

		$this->assertEquals( $totals, array( 9.99, 100.00, 1000.00 ) );

		// reverse order
		$request->set_query_params(
			array(
				'orderby' => 'total',
				'order'   => 'desc',
			)
		);
		$response = $this->server->dispatch( $request );
		$data     = $response->get_data();
		$totals   = wp_list_pluck( $data, 'total' );

		$this->assertEquals( $totals, array( 1000.00, 100.00, 9.99 ) );
	}

	/**
	 * Line items.
	 */
	public function test_line_items_contains_uuid_meta_data(): void {
		$order     = OrderHelper::create_order();
		$request   = $this->wp_rest_get_request( '/wcpos/v1/orders/' . $order->get_id() );
		$response  = $this->server->dispatch( $request );

		$data = $response->get_data();

		$this->assertEquals( 200, $response->get_status() );
		$this->assertEquals( 1, \count( $data['line_items'] ) );

		$found      = false;
		$uuid_value = '';
		$count      = 0;

		// Look for the _woocommerce_pos_uuid key in meta_data
		foreach ( $data['line_items'][0]['meta_data'] as $meta ) {
			if ( '_woocommerce_pos_uuid' === $meta['key'] ) {
				$count++;
				$uuid_value = $meta['value'];
			}
		}

		$this->assertEquals( 1, $count, 'There should only be one _woocommerce_pos_uuid.' );
		$this->assertTrue( Uuid::isValid( $uuid_value ), 'The UUID value is not valid.' );
	}

	/**
	 * Shipping lines.
	 */
	public function test_shipping_lines_contains_uuid_meta_data(): void {
		$order     = OrderHelper::create_order();
		$request   = $this->wp_rest_get_request( '/wcpos/v1/orders/' . $order->get_id() );
		$response  = $this->server->dispatch( $request );

		$data = $response->get_data();

		$this->assertEquals( 200, $response->get_status() );
		$this->assertEquals( 1, \count( $data['shipping_lines'] ) );

		$found      = false;
		$uuid_value = '';
		$count      = 0;

		// Look for the _woocommerce_pos_uuid key in meta_data
		foreach ( $data['shipping_lines'][0]['meta_data'] as $meta ) {
			if ( '_woocommerce_pos_uuid' === $meta['key'] ) {
				$count++;
				$uuid_value = $meta['value'];
			}
		}

		$this->assertEquals( 1, $count, 'There should only be one _woocommerce_pos_uuid.' );
		$this->assertTrue( Uuid::isValid( $uuid_value ), 'The UUID value is not valid.' );
	}

	/**
	 * Fee lines.
	 */
	public function test_fee_lines_contains_uuid_meta_data(): void {
		$order         = OrderHelper::create_order();
		$fee           = new WC_Order_Item_Fee();
		$order->add_item( $fee );
		$order->save();
		$request       = $this->wp_rest_get_request( '/wcpos/v1/orders/' . $order->get_id() );
		$response      = $this->server->dispatch( $request );

		$data = $response->get_data();

		$this->assertEquals( 200, $response->get_status() );
		$this->assertEquals( 1, \count( $data['fee_lines'] ) );

		$found      = false;
		$uuid_value = '';
		$count      = 0;

		// Look for the _woocommerce_pos_uuid key in meta_data
		foreach ( $data['fee_lines'][0]['meta_data'] as $meta ) {
			if ( '_woocommerce_pos_uuid' === $meta['key'] ) {
				$count++;
				$uuid_value = $meta['value'];
			}
		}

		$this->assertEquals( 1, $count, 'There should only be one _woocommerce_pos_uuid.' );
		$this->assertTrue( Uuid::isValid( $uuid_value ), 'The UUID value is not valid.' );
	}

	/**
	 * Create a new order.
	 */
	public function test_create_guest_order(): void {
		$request = $this->wp_rest_post_request( '/wcpos/v1/orders' );
		$request->set_body_params(
			array(
				'payment_method' => 'pos_cash',
				'line_items'     => array(
					array(
						'product_id' => 1,
						'quantity'   => 1,
					),
				),
				'billing' => array(
					'email'      => '',
					'first_name' => '',
					'last_name'  => '',
					'address_1'  => '',
					'address_2'  => '',
					'city'       => '',
					'state'      => '',
					'postcode'   => '',
					'country'    => '',
					'phone'      => '',
				),
			)
		);

		$response = $this->server->dispatch( $request );
		$data     = $response->get_data();
		$this->assertEquals( 201, $response->get_status() );

		$this->assertEquals( 'pending', $data['status'] );
		$this->assertEquals( 'woocommerce-pos', $data['created_via'] );
		$this->assertEquals( 0, $data['customer_id'] );
	}

	/**
	 * Creating a paid order reserves stock before payment completion.
	 *
	 * @dataProvider order_create_route_provider
	 */
	public function test_create_paid_order_blocks_before_reducing_insufficient_stock( bool $current_lane ): void {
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

		try {
			$order_count = count( wc_get_orders( array( 'limit' => -1, 'return' => 'ids' ) ) );
			$request     = $current_lane
				? $this->wp_rest_post_request( '/wc/v3/orders' )
				: $this->wp_rest_post_request( '/wcpos/v1/orders' );
			$request->set_body_params(
				array(
					'set_paid'      => true,
					'payment_method' => 'pos_cash',
					'line_items'     => array(
						array(
							'product_id' => $product->get_id(),
							'quantity'   => 2,
						),
					),
				)
			);

			$response = $this->server->dispatch( $request );
			$data     = $response->get_data();

			$this->assertEquals( 400, $response->get_status(), wp_json_encode( $data ) );
			$this->assertEquals( 'wcpos_insufficient_stock', $data['code'] );
			$this->assertEquals( 1.0, (float) wc_get_product( $product->get_id() )->get_stock_quantity() );
			$this->assertCount( $order_count, wc_get_orders( array( 'limit' => -1, 'return' => 'ids' ) ) );
		} finally {
			unset( $_SERVER['HTTP_X_WCPOS'] );
			if ( false === $original_settings ) {
				delete_option( 'woocommerce_pos_settings_checkout' );
			} else {
				update_option( 'woocommerce_pos_settings_checkout', $original_settings );
			}
		}
	}

	/**
	 * A paid create behaves identically on the POS route and on core's.
	 *
	 * The overselling sequence persists the order as `pending` and re-applies the
	 * requested status itself, so it could easily drift from WooCommerce for the
	 * same payload. It must not. Measured on this tree,
	 * `woocommerce_payment_complete` does NOT fire for status=completed +
	 * set_paid=true on EITHER lane — payment_complete() only transitions an order
	 * still on-hold/pending/failed/cancelled, and the status was already applied.
	 * So this pins PARITY with core rather than either absolute value, and keeps
	 * holding if WooCommerce ever changes that rule.
	 */
	public function test_create_completed_paid_order_matches_core_behaviour(): void {
		$legacy  = $this->create_completed_paid_order( '/wcpos/v1/orders' );
		$current = $this->create_completed_paid_order( '/wc/v3/orders' );

		$this->assertSame( 201, $legacy['status'], wp_json_encode( $legacy ) );
		$this->assertSame( 201, $current['status'], wp_json_encode( $current ) );
		$this->assertSame( $current['order_status'], $legacy['order_status'], 'order status parity' );
		$this->assertSame( $current['hook_fired'], $legacy['hook_fired'], 'payment_complete hook parity' );
		$this->assertSame( $current['has_date_paid'], $legacy['has_date_paid'], 'date_paid parity' );
		$this->assertSame( $current['transaction_id'], $legacy['transaction_id'], 'transaction_id parity' );
		$this->assertSame( $current['stock_after'], $legacy['stock_after'], 'stock movement parity' );
	}

	/**
	 * Create one completed+paid order through $route and report what happened.
	 *
	 * @param string $route REST route to create through.
	 * @return array<string,mixed>
	 */
	private function create_completed_paid_order( string $route ): array {
		$original_settings = get_option( 'woocommerce_pos_settings_checkout' );
		update_option( 'woocommerce_pos_settings_checkout', array( 'prevent_overselling' => true ) );
		$_SERVER['HTTP_X_WCPOS'] = '1';
		$product = ProductHelper::create_simple_product(
			array(
				'manage_stock'   => true,
				'stock_quantity' => 5,
				'regular_price'  => '10.00',
				'backorders'     => 'no',
			)
		);

		$hook_fired = false;
		$recorder   = static function () use ( &$hook_fired ): void {
			$hook_fired = true;
		};
		add_action( 'woocommerce_payment_complete', $recorder );

		try {
			$request = $this->wp_rest_post_request( $route );
			$request->set_body_params(
				array(
					'set_paid'       => true,
					'status'         => 'completed',
					'transaction_id' => 'TXN-PARITY',
					'payment_method' => 'pos_cash',
					'line_items'     => array(
						array(
							'product_id' => $product->get_id(),
							'quantity'   => 1,
						),
					),
				)
			);

			$response = $this->server->dispatch( $request );
			$data     = $response->get_data();
			$order    = isset( $data['id'] ) ? wc_get_order( $data['id'] ) : null;

			return array(
				'status'         => $response->get_status(),
				'order_status'   => $order ? $order->get_status() : null,
				'hook_fired'     => $hook_fired,
				'has_date_paid'  => $order ? ( null !== $order->get_date_paid() ) : null,
				'transaction_id' => $order ? $order->get_transaction_id() : null,
				'stock_after'    => (float) wc_get_product( $product->get_id() )->get_stock_quantity(),
			);
		} finally {
			remove_action( 'woocommerce_payment_complete', $recorder );
			unset( $_SERVER['HTTP_X_WCPOS'] );
			if ( false === $original_settings ) {
				delete_option( 'woocommerce_pos_settings_checkout' );
			} else {
				update_option( 'woocommerce_pos_settings_checkout', $original_settings );
			}
		}
	}

	/** @return array<string,array<bool>> */
	public function order_create_route_provider(): array {
		return array(
			'legacy wcpos/v1' => array( false ),
			'current wc/v3'   => array( true ),
		);
	}

	/**
	 * Newly created POS orders record the accepting WCPOS plugin version.
	 */
	public function test_create_order_records_wcpos_version_meta(): void {
		$request = $this->wp_rest_post_request( '/wcpos/v1/orders' );
		$request->set_body_params(
			array(
				'line_items' => array(
					array(
						'product_id' => 1,
						'quantity'   => 1,
					),
				),
			)
		);

		$response = $this->server->dispatch( $request );
		$data     = $response->get_data();
		$order    = wc_get_order( $data['id'] );

		$this->assertEquals( 201, $response->get_status() );
		$this->assertSame( VERSION, $order->get_meta( '_woocommerce_pos_version' ) );
	}

	/**
	 * Updating an existing order after a create must not backfill the WCPOS version.
	 */
	public function test_update_after_create_does_not_record_wcpos_version_meta(): void {
		$existing_order = OrderHelper::create_order();
		$create_request = $this->wp_rest_post_request( '/wcpos/v1/orders' );
		$create_request->set_body_params(
			array(
				'line_items' => array(
					array(
						'product_id' => 1,
						'quantity'   => 1,
					),
				),
			)
		);

		$create_response = $this->server->dispatch( $create_request );
		$update_request  = $this->wp_rest_patch_request( '/wcpos/v1/orders/' . $existing_order->get_id() );
		$update_request->set_body_params( array( 'customer_note' => 'Updated after create' ) );
		$update_response = $this->server->dispatch( $update_request );
		$updated_order   = wc_get_order( $existing_order->get_id() );

		$this->assertEquals( 201, $create_response->get_status() );
		$this->assertEquals( 200, $update_response->get_status() );
		$this->assertSame( '', $updated_order->get_meta( '_woocommerce_pos_version' ) );
	}

	/**
	 * GOTCHA: if there is billing info, we need to allow no email for guest orders.
	 */
	public function test_create_guest_order_honors_client_date_created_gmt(): void {
		foreach ( array( '2026-05-07T12:30:45', '2026-05-07T12:30:45Z' ) as $client_date_gmt ) {
			$request = $this->wp_rest_post_request( '/wcpos/v1/orders' );
			$request->set_header( 'Content-Type', 'application/json' );
			$request->set_body(
				wp_json_encode(
					array(
						'payment_method'   => 'pos_cash',
						'date_created_gmt' => $client_date_gmt,
						'line_items'       => array(
							array(
								'product_id' => 1,
								'quantity'   => 1,
							),
						),
					)
				)
			);

			$response = $this->server->dispatch( $request );
			$data     = $response->get_data();

			$this->assertEquals( 201, $response->get_status(), 'Response: ' . wp_json_encode( $data ) );
			$this->assertArrayHasKey( 'id', $data );
			$order = wc_get_order( $data['id'] );
			$this->assertNotFalse( $order );
			$this->assertEquals( '2026-05-07T12:30:45', $data['date_created_gmt'] );
			$this->assertEquals(
				strtotime( '2026-05-07T12:30:45Z' ),
				$order->get_date_created()->getTimestamp()
			);
		}
	}

	public function test_create_guest_order_rejects_invalid_client_date_created_gmt(): void {
		$request = $this->wp_rest_post_request( '/wcpos/v1/orders' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body(
			wp_json_encode(
				array(
					'payment_method'   => 'pos_cash',
					'date_created_gmt' => 'not-a-date',
					'line_items'       => array(
						array(
							'product_id' => 1,
							'quantity'   => 1,
						),
					),
				)
			)
		);

		$response = $this->server->dispatch( $request );
		$data     = $response->get_data();

		$this->assertEquals( 400, $response->get_status() );
		$this->assertEquals( 'woocommerce_pos_rest_invalid_date_created_gmt', $data['code'] );
	}

	public function test_create_guest_order_rejects_non_utc_client_date_created_gmt(): void {
		$request = $this->wp_rest_post_request( '/wcpos/v1/orders' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body(
			wp_json_encode(
				array(
					'payment_method'   => 'pos_cash',
					'date_created_gmt' => '2026-05-07T12:30:45-05:00',
					'line_items'       => array(
						array(
							'product_id' => 1,
							'quantity'   => 1,
						),
					),
				)
			)
		);

		$response = $this->server->dispatch( $request );
		$data     = $response->get_data();

		$this->assertEquals( 400, $response->get_status() );
		$this->assertEquals( 'woocommerce_pos_rest_invalid_date_created_gmt', $data['code'] );
	}

	public function test_create_guest_order_rejects_client_date_created_gmt_more_than_24_hours_in_future(): void {
		$request = $this->wp_rest_post_request( '/wcpos/v1/orders' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body(
			wp_json_encode(
				array(
					'payment_method'   => 'pos_cash',
					'date_created_gmt' => gmdate( 'Y-m-d\TH:i:s\Z', time() + ( 2 * DAY_IN_SECONDS ) ),
					'line_items'       => array(
						array(
							'product_id' => 1,
							'quantity'   => 1,
						),
					),
				)
			)
		);

		$response = $this->server->dispatch( $request );
		$data     = $response->get_data();

		$this->assertEquals( 400, $response->get_status() );
		$this->assertEquals( 'woocommerce_pos_rest_future_date_created_gmt', $data['code'] );
	}

	public function test_create_guest_order_with_billing_info(): void {
		$request = $this->wp_rest_post_request( '/wcpos/v1/orders' );
		$request->set_body_params(
			array(
				'payment_method' => 'pos_cash',
				'line_items'     => array(
					array(
						'product_id' => 1,
						'quantity'   => 1,
					),
				),
			)
		);

		$response = $this->server->dispatch( $request );
		$data     = $response->get_data();

		$cashier    = null;
		$count      = 0;

		// Look for the _pos_user key in meta_data
		foreach ( $data['meta_data'] as $meta ) {
			if ( '_pos_user' === $meta['key'] ) {
				$count++;
				$cashier = $meta['value'];
			}
		}

		$this->assertEquals( 201, $response->get_status() );
		$this->assertEquals( 'pending', $data['status'] );
		$this->assertEquals( 'woocommerce-pos', $data['created_via'] );
		$this->assertEquals( 'pos_cash', $data['payment_method'] );
		$this->assertEquals( 0, $data['customer_id'] );
		$this->assertEquals( 1, \count( $data['line_items'] ) );
		$this->assertEquals( 1, $count, 'There should only be one _pos_user.' );
		$this->assertEquals( $this->user, $cashier, 'The cashier ID is not correct.' );
	}

	/**
	 * Send receipt to customer.
	 */
	public function test_send_receipt(): void {
		$email         = 'sendtest@example.com';
		$email_sent    = false;
		$note_added    = false;
		$expected_note = \sprintf( 'Order details manually sent to %s from WCPOS.', $email );

		$email_sent_callback = function () use ( &$email_sent ): void {
			$email_sent = true;
		};

		$order_note_filter_check = function ( $commentdata, $data ) use ( &$note_added, $expected_note ) {
			if ( $commentdata['comment_content'] === $expected_note ) {
				$note_added = true;
			}

			return $commentdata;
		};

		add_action( 'woocommerce_before_resend_order_emails', $email_sent_callback );
		add_filter( 'woocommerce_new_order_note_data', $order_note_filter_check, 10, 2 );

		$order     = OrderHelper::create_order();
		$request   = $this->wp_rest_post_request( '/wcpos/v1/orders/' . $order->get_id() . '/email' );
		$request->set_body_params(
			array(
				'email' => $email,
			)
		);
		$response  = $this->server->dispatch( $request );

		$data = $response->get_data();

		$this->assertEquals( 200, $response->get_status() );
		$this->assertEquals( 1, $data['success'] );
		$this->assertTrue( $email_sent, 'Order receipt email was not sent.' );
		$this->assertTrue( $note_added, 'Specific order note was not added.' );

		// Remove the action hook after the test to clean up
		remove_action( 'woocommerce_before_resend_order_emails', $email_sent_callback );
		remove_filter( 'woocommerce_new_order_note_data', $order_note_filter_check );
	}

	/**
	 * Test that manual email endpoint works even when automated POS emails are disabled.
	 *
	 * The manual email endpoint (/orders/{id}/email) is separate from automated emails
	 * and should work regardless of the checkout email settings.
	 */
	public function test_manual_email_works_when_automated_emails_disabled(): void {
		// Disable automated POS emails
		$settings                    = get_option( 'woocommerce_pos_settings_checkout', array() );
		$settings['admin_emails']    = false;
		$settings['customer_emails'] = false;
		update_option( 'woocommerce_pos_settings_checkout', $settings );

		$email      = 'manual-test@example.com';
		$email_sent = false;

		$email_sent_callback = function () use ( &$email_sent ): void {
			$email_sent = true;
		};

		add_action( 'woocommerce_before_resend_order_emails', $email_sent_callback );

		$order   = OrderHelper::create_order();
		$request = $this->wp_rest_post_request( '/wcpos/v1/orders/' . $order->get_id() . '/email' );
		$request->set_body_params(
			array(
				'email' => $email,
			)
		);
		$response = $this->server->dispatch( $request );

		$this->assertEquals( 200, $response->get_status() );
		$this->assertTrue( $email_sent, 'Manual email should be sent even when automated emails are disabled' );

		remove_action( 'woocommerce_before_resend_order_emails', $email_sent_callback );
	}

	/**
	 * Test that manual email endpoint requires an email address.
	 */
	public function test_manual_email_requires_email_param(): void {
		$order   = OrderHelper::create_order();
		$request = $this->wp_rest_post_request( '/wcpos/v1/orders/' . $order->get_id() . '/email' );
		// Don't set email param
		$response = $this->server->dispatch( $request );

		// Should return an error when email is missing
		$this->assertNotEquals( 200, $response->get_status(), 'Request without email should fail' );
	}

	/**
	 * Test that manual email endpoint returns 404 for non-existent order.
	 */
	public function test_manual_email_returns_404_for_missing_order(): void {
		$request = $this->wp_rest_post_request( '/wcpos/v1/orders/999999/email' );
		$request->set_body_params(
			array(
				'email' => 'test@example.com',
			)
		);
		$response = $this->server->dispatch( $request );

		$this->assertEquals( 404, $response->get_status(), 'Non-existent order should return 404' );
	}

	/**
	 * Test that manual email endpoint requires authentication.
	 */
	public function test_manual_email_requires_authentication(): void {
		$order = OrderHelper::create_order();

		// Set no current user (unauthenticated)
		wp_set_current_user( 0 );

		$request = $this->wp_rest_post_request( '/wcpos/v1/orders/' . $order->get_id() . '/email' );
		$request->set_body_params(
			array(
				'email' => 'test@example.com',
			)
		);
		$response = $this->server->dispatch( $request );

		// Should return 401 or 403 for unauthenticated requests
		$this->assertContains( $response->get_status(), array( 401, 403 ), 'Unauthenticated request should be rejected' );
	}

	/**
	 * Saving variation attributes.
	 *
	 * GOTCHA: saving a variation attributes will cause duplication, eg:
	 * retrieve order from REST API, send back, now you have duplicate attributes.
	 */
	public function test_order_save_line_item_attributes(): void {
		$product        = ProductHelper::create_variation_product();
		$variation_ids  = $product->get_children();
		$variation      = wc_get_product( $variation_ids[0] );
		$order          = OrderHelper::create_order( array( 'product' => $variation ) );

		// just retrieve order, no changes
		$request       = $this->wp_rest_get_request( '/wcpos/v1/orders/' . $order->get_id() );
		$response      = $this->server->dispatch( $request );
		$data          = $response->get_data();

		$this->assertEquals( 200, $response->get_status() );
		$this->assertEquals( 1, \count( $data['line_items'] ), 'There should be one line item.' );

		$attr       = '';
		$count      = 0;

		// Look for the pa_size key in meta_data
		foreach ( $data['line_items'][0]['meta_data'] as $meta ) {
			if ( 'pa_size' === $meta['key'] ) {
				$count++;
				$attr = $meta['value'];
			}
		}

		$this->assertEquals( 1, $count, 'There should only be one pa_size.' );
		$this->assertEquals( 'small', $attr, 'The pa_size value is not valid.' );

		// now, save the order back to the API
		$update_request = $this->wp_rest_post_request( '/wcpos/v1/orders/' . $order->get_id() );
		$update_request->set_body_params( $data );
		$update_response = $this->server->dispatch( $update_request );
		$update_data     = $update_response->get_data();

		$this->assertEquals( 200, $update_response->get_status() );
		$this->assertEquals( 1, \count( $update_data['line_items'] ), 'There should be one line item after update.' );

		// Reset counter and look for the pa_size key in meta_data after update
		$attr  = '';
		$count = 0;

		foreach ( $update_data['line_items'][0]['meta_data'] as $meta ) {
			if ( 'pa_size' === $meta['key'] ) {
				$count++;
				$attr = $meta['value'];
			}
		}

		$this->assertEquals( 1, $count, 'There should only be one pa_size after update.' );
		$this->assertEquals( 'small', $attr, 'The pa_size value is not valid after update.' );
	}

	/**
	 * Saving line item with parent_name = null.
	 *
	 * GOTCHA: WC REST API can return a line item with parent_name = null,
	 * but it won't pass validation when saving.
	 */
	public function test_order_save_line_item_with_null_parent_name(): void {
		$request = $this->wp_rest_post_request( '/wcpos/v1/orders' );
		$request->set_body_params(
			array(
				'line_items'     => array(
					array(
						'product_id'  => 1,
						'quantity'    => 1,
						'parent_name' => null,
					),
				),
			)
		);

		$response = $this->server->dispatch( $request );
		$data     = $response->get_data();

		$this->assertEquals( 201, $response->get_status() );
		$this->assertEquals( 'woocommerce-pos', $data['created_via'] );
	}

	/**
	 * Retrieve all order statuses.
	 */
	public function test_get_order_statuses(): void {
		$request  = $this->wp_rest_get_request( '/wcpos/v1/orders/statuses' );
		$response = $this->server->dispatch( $request );
		$data     = $response->get_data();

		$this->assertEquals( 200, $response->get_status() );
		$this->assertNotEmpty( $data );

		// Ensure that the response is an array
		$this->assertIsArray( $data );

		// Check if each element in the array has the required structure
		foreach ( $data as $status ) {
			$this->assertIsArray( $status );
			$this->assertArrayHasKey( 'id', $status );
			$this->assertArrayHasKey( 'name', $status );

			// Check if the 'id' and 'name' fields are strings
			$this->assertIsString( $status['id'] );
			$this->assertIsString( $status['name'] );
		}
	}

	public function test_order_search_by_id(): void {
		$order1 = OrderHelper::create_order();
		$order2 = $this->scrub_numeric_address_fields( OrderHelper::create_order() );

		$request  = $this->wp_rest_get_request( '/wcpos/v1/orders' );
		$request->set_param( 'search', (string) $order1->get_id() );

		$response = $this->server->dispatch( $request );
		$data     = $response->get_data();
		$this->assertEquals( 200, $response->get_status() );
		$this->assertEquals( 1, \count( $data ) );

		$ids      = wp_list_pluck( $data, 'id' );
		$this->assertEquals( array( $order1->get_id() ), $ids );
	}

	public function test_order_search_by_billing_first_name(): void {
		$order1 = OrderHelper::create_order();
		$order2 = OrderHelper::create_order();
		$order2->set_billing_first_name( 'John' );
		$order2->save();

		$request  = $this->wp_rest_get_request( '/wcpos/v1/orders' );
		$request->set_param( 'search', 'John' );

		$response = $this->server->dispatch( $request );
		$data     = $response->get_data();
		$this->assertEquals( 200, $response->get_status() );
		$this->assertEquals( 1, \count( $data ) );

		$ids      = wp_list_pluck( $data, 'id' );
		$this->assertEquals( array( $order2->get_id() ), $ids );
	}

	public function test_order_search_by_billing_last_name(): void {
		$order1 = OrderHelper::create_order();
		$order2 = OrderHelper::create_order();
		$order1->set_billing_last_name( 'Doe' );
		$order1->save();

		$request  = $this->wp_rest_get_request( '/wcpos/v1/orders' );
		$request->set_param( 'search', 'Doe' );

		$response = $this->server->dispatch( $request );
		$data     = $response->get_data();
		$this->assertEquals( 200, $response->get_status() );
		$this->assertEquals( 1, \count( $data ) );

		$ids      = wp_list_pluck( $data, 'id' );
		$this->assertEquals( array( $order1->get_id() ), $ids );
	}

	public function test_order_search_by_billing_email(): void {
		$order1 = OrderHelper::create_order();
		$order2 = OrderHelper::create_order();
		$order1->set_billing_email( 'posuser@example.com' );
		$order1->save();

		$request  = $this->wp_rest_get_request( '/wcpos/v1/orders' );
		$request->set_param( 'search', 'posuser' );

		$response = $this->server->dispatch( $request );
		$data     = $response->get_data();
		$this->assertEquals( 200, $response->get_status() );
		$this->assertEquals( 1, \count( $data ) );

		$ids      = wp_list_pluck( $data, 'id' );
		$this->assertEquals( array( $order1->get_id() ), $ids );
	}

	public function test_order_search_by_id_with_includes(): void {
		$order1 = OrderHelper::create_order();
		$order2 = $this->scrub_numeric_address_fields( OrderHelper::create_order() );

		$request  = $this->wp_rest_get_request( '/wcpos/v1/orders' );
		$request->set_param( 'search', (string) $order1->get_id() );
		$request->set_param( 'include', array( $order2->get_id() ) );

		$response = $this->server->dispatch( $request );
		$data     = $response->get_data();
		$this->assertEquals( 200, $response->get_status() );
		$this->assertEquals( 0, \count( $data ) );
	}

	public function test_order_search_by_id_with_excludes(): void {
		$order1 = OrderHelper::create_order();
		$order2 = $this->scrub_numeric_address_fields( OrderHelper::create_order() );

		$request  = $this->wp_rest_get_request( '/wcpos/v1/orders' );
		$request->set_param( 'search', (string) $order1->get_id() );
		$request->set_param( 'exclude', array( $order1->get_id() ) );

		$response = $this->server->dispatch( $request );
		$data     = $response->get_data();
		$this->assertEquals( 200, $response->get_status() );
		$this->assertEquals( 0, \count( $data ) );
	}

	public function test_order_search_by_billing_first_name_with_includes(): void {
		$order1 = OrderHelper::create_order();
		$order1->set_billing_first_name( 'John' );
		$order1->save();
		$order2 = OrderHelper::create_order();
		$order2->set_billing_first_name( 'John' );
		$order2->save();

		$request  = $this->wp_rest_get_request( '/wcpos/v1/orders' );
		$request->set_param( 'search', 'John' );
		$request->set_param( 'include', array( $order2->get_id() ) );

		$response = $this->server->dispatch( $request );
		$data     = $response->get_data();
		$this->assertEquals( 200, $response->get_status() );
		$this->assertEquals( 1, \count( $data ) );

		$ids      = wp_list_pluck( $data, 'id' );
		$this->assertEquals( array( $order2->get_id() ), $ids );
	}

	public function test_order_search_by_billing_first_name_with_excludes(): void {
		$order1 = OrderHelper::create_order();
		$order1->set_billing_first_name( 'John' );
		$order1->save();
		$order2 = OrderHelper::create_order();
		$order2->set_billing_first_name( 'John' );
		$order2->save();

		$request  = $this->wp_rest_get_request( '/wcpos/v1/orders' );
		$request->set_param( 'search', 'John' );
		$request->set_param( 'exclude', array( $order1->get_id() ) );

		$response = $this->server->dispatch( $request );
		$data     = $response->get_data();
		$this->assertEquals( 200, $response->get_status() );
		$this->assertEquals( 1, \count( $data ) );

		$ids      = wp_list_pluck( $data, 'id' );
		$this->assertEquals( array( $order2->get_id() ), $ids );
	}

	public function test_filter_order_by_cashier(): void {
		// Create a test cashier user
		$cashier_id = $this->factory->user->create( array( 'role' => 'administrator' ) );

		// Create an order without cashier (should be excluded from results)
		OrderHelper::create_order();
		// Create an order with cashier (should be included in results)
		$order_with_cashier = OrderHelper::create_order();
		$order_with_cashier->add_meta_data( '_pos_user', $cashier_id, true );
		$order_with_cashier->save();

		$request = $this->wp_rest_get_request( '/wcpos/v1/orders' );
		$request->set_param( 'pos_cashier', $cashier_id );

		$response = $this->server->dispatch( $request );
		$data     = $response->get_data();
		$this->assertEquals( 200, $response->get_status() );
		$this->assertEquals( 1, \count( $data ) );

		$ids = wp_list_pluck( $data, 'id' );
		$this->assertEquals( array( $order_with_cashier->get_id() ), $ids );
	}

	public function test_filter_order_by_register_returns_only_that_registers_orders(): void {
		$register = '550e8400-e29b-41d4-a716-446655440000';

		// An order without a register (excluded) and one with (included).
		OrderHelper::create_order();
		$order_with_register = OrderHelper::create_order();
		$order_with_register->add_meta_data( '_wcpos_register', $register, true );
		$order_with_register->save();

		$request = $this->wp_rest_get_request( '/wcpos/v1/orders' );
		$request->set_param( 'pos_register', $register );

		$response = $this->server->dispatch( $request );
		$data     = $response->get_data();
		$this->assertSame( 200, $response->get_status() );
		$this->assertCount( 1, $data );
		$this->assertSame( array( $order_with_register->get_id() ), wp_list_pluck( $data, 'id' ) );

		// Current-lane coverage alongside the legacy pin: the same filter on wcpos/v2.
		$request = $this->wp_rest_get_request( '/wcpos/v2/orders' );
		$request->set_param( 'pos_register', $register );
		$response = $this->server->dispatch( $request );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array( $order_with_register->get_id() ), wp_list_pluck( $response->get_data(), 'id' ) );
	}

	public function test_filter_order_by_register_on_v2_returns_only_that_registers_orders(): void {
		$register = '550e8400-e29b-41d4-a716-446655440000';

		// An order without a register (excluded) and one with (included).
		OrderHelper::create_order();
		$order_with_register = OrderHelper::create_order();
		$order_with_register->add_meta_data( '_wcpos_register', $register, true );
		$order_with_register->save();

		$request = $this->wp_rest_get_request( '/wcpos/v2/orders' );
		$request->set_param( 'pos_register', $register );

		$response = $this->server->dispatch( $request );
		$data     = $response->get_data();

		$this->assertCount( 1, $data );
		$this->assertSame( array( $order_with_register->get_id() ), wp_list_pluck( $data, 'id' ) );
	}

	public function test_filter_order_by_store(): void {
		// Use a unique store ID for testing (doesn't need to be a real store post)
		$test_store_id = 12345;

		// Create an order without store (should be excluded from results)
		OrderHelper::create_order();
		// Create an order with store (should be included in results)
		$order_with_store = OrderHelper::create_order();
		$order_with_store->add_meta_data( '_pos_store', $test_store_id, true );
		$order_with_store->save();

		$request = $this->wp_rest_get_request( '/wcpos/v1/orders' );
		$request->set_param( 'pos_store', $test_store_id );

		$response = $this->server->dispatch( $request );
		$data     = $response->get_data();
		$this->assertEquals( 200, $response->get_status() );
		$this->assertEquals( 1, \count( $data ) );

		$ids = wp_list_pluck( $data, 'id' );
		$this->assertEquals( array( $order_with_store->get_id() ), $ids );
	}

	/**
	 * BUG: miscellanous products are not saving the SKU
	 * https://github.com/wcpos/woocommerce-pos/issues/398.
	 */
	public function test_order_with_miscellaneous_product_with_sku(): void {
		$request = $this->wp_rest_post_request( '/wcpos/v1/orders' );
		$request->set_body_params(
			array(
				'payment_method' => 'pos_cash',
				'line_items'     => array(
					POSLineItemHelper::misc_line_item(
						array(
							'price' => '100',
							'sku'   => 'SKU-123',
						)
					),
				),
			)
		);

		$response = $this->server->dispatch( $request );
		$data     = $response->get_data();
		$this->assertEquals( 201, $response->get_status() );

		// Check if the SKU is saved
		$this->assertEquals( 'SKU-123', $data['line_items'][0]['sku'] );
	}

	/**
	 * BUG: misc product with SKU matching a draft product crashes with WC_Data_Exception.
	 *
	 * @see https://github.com/wcpos/woocommerce-pos/issues/572
	 */
	public function test_misc_product_with_duplicate_sku_does_not_crash(): void {
		ProductHelper::create_simple_product(
			array(
				'sku'    => 'DUPLICATE-SKU',
				'status' => 'draft',
			)
		);

		$request = $this->wp_rest_post_request( '/wcpos/v1/orders' );
		$request->set_body_params(
			array(
				'payment_method' => 'pos_cash',
				'line_items'     => array(
					POSLineItemHelper::misc_line_item(
						array(
							'price' => '25.00',
							'sku'   => 'DUPLICATE-SKU',
						)
					),
				),
			)
		);

		$response = $this->server->dispatch( $request );
		$data     = $response->get_data();
		$this->assertEquals( 201, $response->get_status() );
		$this->assertEquals( 'DUPLICATE-SKU', $data['line_items'][0]['sku'] );
	}

	/** A misc line typed with a real product's sku moves no stock; a real line on the same paid create does. */
	public function test_misc_line_with_a_real_products_sku_stays_a_misc_line_and_moves_no_stock_v1(): void {
		// Arrange.
		$product = ProductHelper::create_simple_product(
			array(
				'regular_price'  => '10.00',
				'manage_stock'   => true,
				'stock_quantity' => 10,
			)
		);
		$product->set_sku( 'REAL-STOCK-1' );
		$product->save();

		// Act.
		$misc    = $this->create_paid_order_v1( $this->misc_line_with_total_v1( '25.00', 'REAL-STOCK-1' ) );
		$stock   = (float) wc_get_product( $product->get_id() )->get_stock_quantity();
		$control = $this->create_paid_order_v1(
			array(
				'product_id' => $product->get_id(),
				'quantity'   => 1,
			)
		);

		// Assert.
		$this->assertSame( 201, $misc->get_status(), wp_json_encode( $misc->get_data() ) );
		$items = array_values( wc_get_order( $misc->get_data()['id'] )->get_items() );
		$this->assertCount( 1, $items );
		$this->assertSame( 0, $items[0]->get_product_id() );
		$this->assertSame( 'REAL-STOCK-1', $items[0]->get_meta( '_sku', true ) );
		$this->assertSame( 10.0, $stock );
		$this->assertSame( 201, $control->get_status(), wp_json_encode( $control->get_data() ) );
		$this->assertSame( 9.0, (float) wc_get_product( $product->get_id() )->get_stock_quantity() );
	}

	/** A v1 update that adds a new misc line (no id) to an existing order saves it. */
	public function test_misc_line_added_to_an_existing_order_saves_v1(): void {
		// Arrange.
		$product = ProductHelper::create_simple_product( array( 'regular_price' => '10.00' ) );
		$create  = $this->wp_rest_post_request( '/wcpos/v1/orders' );
		$create->set_body_params(
			array(
				'payment_method' => 'pos_cash',
				'line_items'     => array(
					array(
						'product_id' => $product->get_id(),
						'quantity'   => 1,
					),
				),
			)
		);
		$created = $this->server->dispatch( $create );
		$this->assertSame( 201, $created->get_status(), wp_json_encode( $created->get_data() ) );
		$order_id = (int) $created->get_data()['id'];
		$line_id  = (int) $created->get_data()['line_items'][0]['id'];

		// Act.
		$update = $this->wp_rest_patch_request( '/wcpos/v1/orders/' . $order_id );
		$update->set_body_params(
			array(
				'line_items' => array(
					array(
						'id'       => $line_id,
						'quantity' => 1,
					),
					$this->misc_line_with_total_v1( '5.00', 'ADD-1' ),
				),
			)
		);
		$updated = $this->server->dispatch( $update );

		// Assert.
		$this->assertSame( 200, $updated->get_status(), wp_json_encode( $updated->get_data() ) );
		$items = array_values( wc_get_order( $order_id )->get_items() );
		$this->assertCount( 2, $items );
		$this->assertSame( array( $product->get_id(), 0 ), array( $items[0]->get_product_id(), $items[1]->get_product_id() ) );
		$this->assertSame( 'ADD-1', $items[1]->get_meta( '_sku', true ) );
	}

	/** A POS misc line that also posts its total, as the app does. */
	private function misc_line_with_total_v1( string $price, string $sku ): array {
		return POSLineItemHelper::misc_line_item( compact( 'price', 'sku' ) ) + array(
			'subtotal' => $price,
			'total'    => $price,
		);
	}

	/** Create a paid, processing order with one line through /wcpos/v1/orders. */
	private function create_paid_order_v1( array $line ): \WP_REST_Response {
		$request = $this->wp_rest_post_request( '/wcpos/v1/orders' );
		$request->set_body_params(
			array(
				'set_paid'       => true,
				'status'         => 'processing',
				'payment_method' => 'pos_cash',
				'line_items'     => array( $line ),
			)
		);

		return $this->server->dispatch( $request );
	}

	/**
	 * BUG: loading an order with a misc product whose SKU now conflicts crashes persistently.
	 *
	 * @see https://github.com/wcpos/woocommerce-pos/issues/572
	 */
	public function test_order_list_with_conflicting_misc_sku_does_not_crash(): void {
		// Build an order directly with a misc line item that has _sku meta.
		$order = new WC_Order();
		$order->set_status( 'pos-open' );
		$item = new WC_Order_Item_Product();
		$item->set_product_id( 0 );
		$item->set_name( 'Miscellaneous' );
		$item->set_quantity( 1 );
		$item->set_total( '25.00' );
		$item->add_meta_data( '_sku', 'CONFLICT-SKU', true );
		POSLineItemHelper::add_pos_data_to_item( $item, array( 'price' => '25.00' ) );
		$order->add_item( $item );
		$order->save();

		// Now create a product with the same SKU — simulates the conflict.
		ProductHelper::create_simple_product(
			array(
				'sku'    => 'CONFLICT-SKU',
				'status' => 'draft',
			)
		);

		// Listing orders should not crash.
		$request  = $this->wp_rest_get_request( '/wcpos/v1/orders/' . $order->get_id() );
		$response = $this->server->dispatch( $request );
		$data     = $response->get_data();
		$this->assertEquals( 200, $response->get_status() );
		$this->assertEquals( 'CONFLICT-SKU', $data['line_items'][0]['sku'] );
	}

	/**
	 * Updating an order with unchanged coupon_lines should preserve coupon line IDs.
	 *
	 * WooCommerce V3 treats coupon_lines differently from other line types — it
	 * rejects IDs and does a full remove-and-reapply. Since the POS sends back
	 * the full order object, we override calculate_coupons to skip recalculation
	 * when coupon codes haven't changed, preserving stable line item IDs.
	 */
	public function test_update_order_with_unchanged_coupon_lines_preserves_ids(): void {
		CouponHelper::create_coupon( 'testcoupon' );

		// Create an order with a coupon.
		$request = $this->wp_rest_post_request( '/wcpos/v1/orders' );
		$request->set_body_params(
			array(
				'line_items'   => array(
					array(
						'product_id' => 0,
						'name'       => 'Test Product',
						'quantity'   => 1,
						'total'      => '10',
						'subtotal'   => '10',
					),
				),
				'coupon_lines' => array(
					array(
						'code' => 'testcoupon',
					),
				),
			)
		);

		$response = $this->server->dispatch( $request );
		$data     = $response->get_data();

		$this->assertEquals( 201, $response->get_status() );
		$this->assertNotEmpty( $data['coupon_lines'] );
		$this->assertNotEmpty( $data['coupon_lines'][0]['id'], 'Coupon line should have an ID in the response.' );

		$original_coupon_id = $data['coupon_lines'][0]['id'];

		// Update the order, sending back the same coupon_lines (with IDs from the response).
		$update_request = $this->wp_rest_patch_request( '/wcpos/v1/orders/' . $data['id'] );
		$update_request->set_body_params(
			array(
				'coupon_lines' => $data['coupon_lines'],
			)
		);

		$update_response = $this->server->dispatch( $update_request );
		$update_data     = $update_response->get_data();

		$this->assertEquals( 200, $update_response->get_status(), 'Update should succeed despite coupon_lines containing IDs.' );
		$this->assertEquals( $original_coupon_id, $update_data['coupon_lines'][0]['id'], 'Coupon line ID should be preserved when coupons are unchanged.' );
	}

	/**
	 * Create a $50 sale with a 10% coupon through v1, then send back the full lines with a second
	 * $50 line added and the coupon lines as returned.
	 *
	 * @param string $status       Status the sale is created in.
	 * @param bool   $add_a_line   Whether the update adds the second line.
	 * @param float  $later_amount Coupon amount the store sets between the two requests.
	 *
	 * @return array [coupon line id before, update response data].
	 */
	private function update_a_couponed_sale( string $status, bool $add_a_line, float $later_amount = 10 ): array {
		$coupon_id = CouponHelper::create_coupon(
			'tenpercent',
			'publish',
			array(
				'discount_type' => 'percent',
				'coupon_amount' => 10,
			)
		)->get_id();
		$first     = ProductHelper::create_simple_product(
			array(
				'regular_price' => 50,
				'price' => 50,
			)
		);
		$second    = ProductHelper::create_simple_product(
			array(
				'regular_price' => 50,
				'price' => 50,
			)
		);
		$request   = $this->wp_rest_post_request( '/wcpos/v1/orders' );
		$request->set_body_params(
			array(
				'status'       => $status,
				'line_items'   => array(
					array(
						'product_id' => $first->get_id(),
						'quantity'   => 1,
					),
				),
				'coupon_lines' => array( array( 'code' => 'tenpercent' ) ),
			)
		);
		$data = $this->server->dispatch( $request )->get_data();
		$this->assertSame( 5.0, (float) $data['coupon_lines'][0]['discount'] );
		$coupon = new \WC_Coupon( $coupon_id );
		$coupon->set_amount( $later_amount );
		$coupon->save();

		$lines = array(
			array(
				'id'         => $data['line_items'][0]['id'],
				'product_id' => $first->get_id(),
				'quantity'   => 1,
				'subtotal'   => '50.00',
				'total'      => '45.00',
			),
		);
		if ( $add_a_line ) {
			$lines[] = array(
				'product_id' => $second->get_id(),
				'quantity'   => 1,
				'subtotal'   => '50.00',
				'total'      => '45.00',
			);
		}
		$update = $this->wp_rest_patch_request( '/wcpos/v1/orders/' . $data['id'] );
		$update->set_body_params(
			array(
				'line_items'   => $lines,
				'coupon_lines' => $data['coupon_lines'],
			)
		);
		$response = $this->server->dispatch( $update );
		$this->assertSame( 200, $response->get_status() );

		return array( (int) $data['coupon_lines'][0]['id'], $response->get_data() );
	}

	public function test_update_order_adding_a_line_under_a_saved_coupon_rescales_the_coupon_line(): void {
		list( $coupon_line_id, $data ) = $this->update_a_couponed_sale( 'pending', true );

		$this->assertSame( $coupon_line_id, (int) $data['coupon_lines'][0]['id'] );
		$this->assertSame( 10.0, (float) $data['coupon_lines'][0]['discount'] );
		$this->assertSame( 90.0, (float) $data['total'] );
	}

	public function test_update_paid_order_with_unchanged_coupon_keeps_its_discount(): void {
		// The store raised the coupon to 20% after the sale was paid: posting its lines again must not re-price it.
		list( , $data ) = $this->update_a_couponed_sale( 'completed', false, 20 );

		$this->assertSame( 5.0, (float) $data['coupon_lines'][0]['discount'] );
		$this->assertSame( 45.0, (float) $data['total'] );
	}

	/**
	 * Adding a new coupon to an order that already has one should work.
	 *
	 * When the coupon codes change, calculate_coupons should do the full
	 * remove-and-reapply to recalculate discounts.
	 */
	public function test_update_order_adding_new_coupon(): void {
		CouponHelper::create_coupon( 'coupon1' );
		CouponHelper::create_coupon( 'coupon2' );

		// Create an order with the first coupon.
		$request = $this->wp_rest_post_request( '/wcpos/v1/orders' );
		$request->set_body_params(
			array(
				'line_items'   => array(
					array(
						'product_id' => 0,
						'name'       => 'Test Product',
						'quantity'   => 1,
						'total'      => '10',
						'subtotal'   => '10',
					),
				),
				'coupon_lines' => array(
					array(
						'code' => 'coupon1',
					),
				),
			)
		);

		$response = $this->server->dispatch( $request );
		$data     = $response->get_data();

		$this->assertEquals( 201, $response->get_status() );
		$this->assertCount( 1, $data['coupon_lines'] );

		// Update the order: keep existing coupon (with ID) + add a new one (no ID).
		$update_request = $this->wp_rest_patch_request( '/wcpos/v1/orders/' . $data['id'] );
		$update_request->set_body_params(
			array(
				'coupon_lines' => array(
					$data['coupon_lines'][0],
					array( 'code' => 'coupon2' ),
				),
			)
		);

		$update_response = $this->server->dispatch( $update_request );
		$update_data     = $update_response->get_data();

		$this->assertEquals( 200, $update_response->get_status(), 'Update should succeed when adding a new coupon.' );
		$this->assertCount( 2, $update_data['coupon_lines'], 'Order should have two coupons after update.' );

		$coupon_codes = array_column( $update_data['coupon_lines'], 'code' );
		$this->assertContains( 'coupon1', $coupon_codes, 'First coupon should be present.' );
		$this->assertContains( 'coupon2', $coupon_codes, 'Second coupon should be present.' );
	}

	/**
	 * Test that a cashier can update an order.
	 *
	 * Verifies the HPOS permission fix: cashiers with edit_shop_orders should be
	 * able to update orders even when HPOS placeholder posts cause map_meta_cap
	 * to check the generic edit_post capability instead of edit_shop_order.
	 */
	public function test_cashier_can_update_order(): void {
		// Create a cashier user with POS capabilities but NOT generic edit_posts.
		$cashier_id = $this->factory->user->create( array( 'role' => 'cashier' ) );
		$cashier    = get_user_by( 'id', $cashier_id );
		$cashier->add_cap( 'access_woocommerce_pos' );

		// Confirm the cashier does NOT have generic edit_posts.
		$this->assertFalse(
			user_can( $cashier_id, 'edit_posts' ),
			'Cashier should not have generic edit_posts capability.'
		);
		$this->assertTrue(
			user_can( $cashier_id, 'edit_shop_orders' ),
			'Cashier should have edit_shop_orders capability.'
		);

		// Create an order as admin.
		$order = OrderHelper::create_order();

		// Switch to cashier.
		wp_set_current_user( $cashier_id );

		// Update the order.
		$request = $this->wp_rest_patch_request( '/wcpos/v1/orders/' . $order->get_id() );
		$request->set_body_params(
			array(
				'status' => 'processing',
			)
		);

		$response = $this->server->dispatch( $request );

		$this->assertEquals(
			200,
			$response->get_status(),
			'Cashier should be able to update an order. Response: ' . wp_json_encode( $response->get_data() )
		);
	}

	/**
	 * Line item image IDs should be returned as integers, not strings.
	 *
	 * WooCommerce core's get_image_id() returns a string, so we need to cast it.
	 */
	public function test_line_item_image_id_is_integer(): void {
		// Create a fake attachment to use as the product image.
		$attachment_id = wp_insert_attachment(
			array(
				'post_title'     => 'Test image',
				'post_mime_type' => 'image/jpeg',
				'post_status'    => 'inherit',
			)
		);

		// Create a product with that image.
		$product = ProductHelper::create_simple_product();
		$product->set_image_id( $attachment_id );
		$product->save();

		// Create an order with the product.
		$request = $this->wp_rest_post_request( '/wcpos/v1/orders' );
		$request->set_body_params(
			array(
				'line_items' => array(
					array(
						'product_id' => $product->get_id(),
						'quantity'   => 1,
					),
				),
			)
		);

		$response = $this->server->dispatch( $request );
		$data     = $response->get_data();

		$this->assertEquals( 201, $response->get_status(), 'Response: ' . wp_json_encode( $data ) );
		$this->assertIsInt( $data['line_items'][0]['image']['id'], 'Line item image ID should be an integer, got: ' . gettype( $data['line_items'][0]['image']['id'] ) );
		$this->assertEquals( $attachment_id, $data['line_items'][0]['image']['id'] );
	}

	/**
	 * Payment and receipt links should use https when the force_ssl setting is
	 * enabled (the default), even when the site home URL is http. Sites behind
	 * SSL-terminating proxies often have an http home URL while the POS is
	 * served over https — an http link is blocked as mixed content.
	 */
	public function test_order_links_force_ssl_enabled_returns_https(): void {
		// Arrange: force_ssl defaults to true; test site home URL is http.
		$this->assertStringStartsWith( 'http://', get_home_url() );
		$order = OrderHelper::create_order();

		// Act.
		$request  = $this->wp_rest_get_request( '/wcpos/v1/orders/' . $order->get_id() );
		$response = $this->server->dispatch( $request );

		// Assert.
		$this->assertEquals( 200, $response->get_status() );
		$links = $response->get_links();
		$this->assertArrayHasKey( 'payment', $links );
		$this->assertArrayHasKey( 'receipt', $links );
		$this->assertStringStartsWith( 'https://', $links['payment'][0]['href'] );
		$this->assertStringStartsWith( 'https://', $links['receipt'][0]['href'] );
	}

	/**
	 * Payment and receipt links should preserve the home URL scheme when the
	 * force_ssl setting is disabled.
	 */
	public function test_order_links_force_ssl_disabled_preserves_home_scheme(): void {
		// Arrange.
		add_filter(
			'wcpos_general_settings',
			function ( $settings ) {
				$settings['force_ssl'] = false;

				return $settings;
			}
		);
		$order = OrderHelper::create_order();

		// Act.
		$request  = $this->wp_rest_get_request( '/wcpos/v1/orders/' . $order->get_id() );
		$response = $this->server->dispatch( $request );

		// Assert.
		$this->assertEquals( 200, $response->get_status() );
		$links = $response->get_links();
		$this->assertStringStartsWith( 'http://', $links['payment'][0]['href'] );
		$this->assertStringStartsWith( 'http://', $links['receipt'][0]['href'] );
	}

	/**
	 * Payment and receipt links should carry a trailing slash before the query
	 * string when the permalink structure uses trailing slashes, so they don't
	 * trip origin rewrite rules that force a trailing slash (see
	 * wcpos_checkout_url()).
	 */
	public function test_order_links_trailing_slash_permalinks_slash_before_query_string(): void {
		// Arrange.
		$this->set_permalink_structure( '/%postname%/' );
		$order = OrderHelper::create_order();

		// Act.
		$request  = $this->wp_rest_get_request( '/wcpos/v1/orders/' . $order->get_id() );
		$response = $this->server->dispatch( $request );

		// Assert.
		$this->assertEquals( 200, $response->get_status() );
		$links = $response->get_links();
		$this->assertStringContainsString( '/wcpos-checkout/order-pay/' . $order->get_id() . '/?', $links['payment'][0]['href'] );
		$this->assertStringContainsString( '/wcpos-checkout/wcpos-receipt/' . $order->get_id() . '/?key=', $links['receipt'][0]['href'] );
	}

	/**
	 * The audit trail records who rang up the sale, so `_pos_user` is server-derived:
	 * a client-supplied value must never win over the authenticated user.
	 */
	public function test_create_order_forged_pos_user_records_authenticated_cashier(): void {
		// Arrange.
		$request = $this->wp_rest_post_request( '/wcpos/v1/orders' );
		$request->set_body_params(
			array(
				'line_items' => array(
					array(
						'product_id' => 1,
						'quantity'   => 1,
					),
				),
				'meta_data'  => array(
					array(
						'key'   => '_pos_user',
						'value' => '999999',
					),
				),
			)
		);

		// Act.
		$response = $this->server->dispatch( $request );
		$data     = $response->get_data();
		$order    = wc_get_order( $data['id'] );

		// Assert.
		$this->assertEquals( 201, $response->get_status() );
		$this->assertSame( (string) $this->user, $order->get_meta( '_pos_user' ) );
	}

	/**
	 * The real POS client sends a JSON body (not form params) — the strip must
	 * cover the JSON parameter source too.
	 */
	public function test_create_order_forged_pos_user_in_json_body_records_authenticated_cashier(): void {
		// Arrange.
		$request = $this->wp_rest_post_request( '/wcpos/v1/orders' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body(
			wp_json_encode(
				array(
					'line_items' => array(
						array(
							'product_id' => 1,
							'quantity'   => 1,
						),
					),
					'meta_data'  => array(
						array(
							'key'   => '_pos_user',
							'value' => '999999',
						),
					),
				)
			)
		);

		// Act.
		$response = $this->server->dispatch( $request );
		$data     = $response->get_data();
		$order    = wc_get_order( $data['id'] );

		// Assert.
		$this->assertEquals( 201, $response->get_status() );
		$this->assertSame( (string) $this->user, $order->get_meta( '_pos_user' ) );
	}

	/**
	 * `_pos_user` is write-once at the sale: an update must not let a client
	 * reassign the recorded cashier.
	 */
	public function test_update_order_forged_pos_user_preserves_original_cashier(): void {
		// Arrange.
		$original_cashier = $this->factory->user->create( array( 'role' => 'administrator' ) );
		$order            = OrderHelper::create_order();
		$order->update_meta_data( '_pos_user', (string) $original_cashier );
		$order->save();

		$request = $this->wp_rest_patch_request( '/wcpos/v1/orders/' . $order->get_id() );
		$request->set_body_params(
			array(
				'meta_data' => array(
					array(
						'key'   => '_pos_user',
						'value' => '999999',
					),
				),
			)
		);

		// Act.
		$response = $this->server->dispatch( $request );

		// Assert.
		$this->assertEquals( 200, $response->get_status() );
		$this->assertSame( (string) $original_cashier, wc_get_order( $order->get_id() )->get_meta( '_pos_user' ) );
	}

	/**
	 * The cash audit values feed Pro analytics aggregations, so a malformed
	 * (non-numeric) amount must be dropped rather than persisted.
	 */
	public function test_create_order_non_numeric_pos_cash_meta_is_dropped(): void {
		// Arrange.
		$request = $this->wp_rest_post_request( '/wcpos/v1/orders' );
		$request->set_body_params(
			array(
				'line_items' => array(
					array(
						'product_id' => 1,
						'quantity'   => 1,
					),
				),
				'meta_data'  => array(
					array(
						'key'   => '_pos_cash_amount_tendered',
						'value' => 'not-a-number',
					),
					array(
						'key'   => '_pos_cash_change',
						'value' => '10.00;DROP TABLE',
					),
				),
			)
		);

		// Act.
		$response = $this->server->dispatch( $request );
		$data     = $response->get_data();
		$order    = wc_get_order( $data['id'] );

		// Assert.
		$this->assertEquals( 201, $response->get_status() );
		$this->assertSame( '', $order->get_meta( '_pos_cash_amount_tendered' ) );
		$this->assertSame( '', $order->get_meta( '_pos_cash_change' ) );
	}

	/**
	 * Offline-synced orders legitimately carry the till values in the create
	 * payload — valid store/cash meta must still persist.
	 */
	public function test_create_order_valid_till_meta_persists(): void {
		// Arrange.
		$request = $this->wp_rest_post_request( '/wcpos/v1/orders' );
		$request->set_body_params(
			array(
				'line_items' => array(
					array(
						'product_id' => 1,
						'quantity'   => 1,
					),
				),
				'meta_data'  => array(
					array(
						'key'   => '_pos_store',
						'value' => 'store-7',
					),
					array(
						'key'   => '_pos_cash_amount_tendered',
						'value' => '20.00',
					),
					array(
						'key'   => '_pos_cash_change',
						'value' => '5.00',
					),
				),
			)
		);

		// Act.
		$response = $this->server->dispatch( $request );
		$data     = $response->get_data();
		$order    = wc_get_order( $data['id'] );

		// Assert.
		$this->assertEquals( 201, $response->get_status() );
		$this->assertSame( 'store-7', $order->get_meta( '_pos_store' ) );
		$this->assertSame( '20.00', $order->get_meta( '_pos_cash_amount_tendered' ) );
		$this->assertSame( '5.00', $order->get_meta( '_pos_cash_change' ) );
	}

	/**
	 * An extension saving an unrelated order while a POS create is in flight
	 * must not have that order's recorded cashier overwritten by the create
	 * stamp.
	 */
	public function test_create_order_does_not_restamp_other_order_saved_mid_create(): void {
		// Arrange.
		$other_cashier = $this->factory->user->create( array( 'role' => 'administrator' ) );
		$other_order   = OrderHelper::create_order();
		$other_order->update_meta_data( '_pos_user', (string) $other_cashier );
		$other_order->save();

		$other_id = $other_order->get_id();
		$hook     = static function () use ( $other_id ): void {
			$order = wc_get_order( $other_id );
			$order->set_customer_note( 'touched mid-create' );
			$order->save();
		};
		add_action( 'woocommerce_new_order', $hook );

		$request = $this->wp_rest_post_request( '/wcpos/v1/orders' );
		$request->set_body_params(
			array(
				'line_items' => array(
					array(
						'product_id' => 1,
						'quantity'   => 1,
					),
				),
			)
		);

		// Act.
		try {
			$response = $this->server->dispatch( $request );
		} finally {
			remove_action( 'woocommerce_new_order', $hook );
		}

		// Assert.
		$this->assertEquals( 201, $response->get_status() );
		$this->assertSame( (string) $other_cashier, wc_get_order( $other_id )->get_meta( '_pos_user' ) );
	}

	/**
	 * A nested order is still id 0 in its before-save callback, so the create
	 * stamp must distinguish it from the request order by object identity.
	 */
	public function test_create_order_does_not_restamp_new_order_saved_mid_create(): void {
		// Arrange.
		$other_cashier = $this->factory->user->create( array( 'role' => 'administrator' ) );
		$other_order   = null;
		$order_created = false;
		$hook          = static function () use ( &$other_order, &$order_created, $other_cashier ): void {
			if ( $order_created ) {
				return;
			}
			$order_created = true;
			$other_order   = new WC_Order();
			$other_order->update_meta_data( '_pos_user', (string) $other_cashier );
			$other_order->save();
		};
		add_action( 'woocommerce_new_order', $hook );

		$request = $this->wp_rest_post_request( '/wcpos/v1/orders' );
		$request->set_body_params(
			array(
				'line_items' => array(
					array(
						'product_id' => 1,
						'quantity'   => 1,
					),
				),
			)
		);

		// Act.
		try {
			$response = $this->server->dispatch( $request );
		} finally {
			remove_action( 'woocommerce_new_order', $hook );
		}

		// Assert.
		$this->assertEquals( 201, $response->get_status() );
		$this->assertInstanceOf( WC_Order::class, $other_order );
		$this->assertSame( (string) $other_cashier, wc_get_order( $other_order->get_id() )->get_meta( '_pos_user' ) );
	}

	/**
	 * WooCommerce resolves a meta_data entry by its `id` BEFORE its `key` and
	 * overwrites both — so an entry carrying an audit row's id under a harmless
	 * key would rename the audit row away (and the fill-if-missing stamp would
	 * then record the attacker). Id-addressed entries targeting audit rows must
	 * be dropped.
	 */
	public function test_update_order_meta_id_targeting_cannot_rename_audit_rows(): void {
		// Arrange.
		$original_cashier = $this->factory->user->create( array( 'role' => 'administrator' ) );
		$order            = OrderHelper::create_order();
		$order->update_meta_data( '_pos_user', (string) $original_cashier );
		$order->update_meta_data( '_pos_cash_amount_tendered', '10.00' );
		$order->save();

		$user_meta_id = 0;
		$cash_meta_id = 0;
		foreach ( $order->get_meta_data() as $meta ) {
			$data = $meta->get_data();
			if ( '_pos_user' === $data['key'] ) {
				$user_meta_id = (int) $data['id'];
			}
			if ( '_pos_cash_amount_tendered' === $data['key'] ) {
				$cash_meta_id = (int) $data['id'];
			}
		}
		$this->assertGreaterThan( 0, $user_meta_id );
		$this->assertGreaterThan( 0, $cash_meta_id );

		$request = $this->wp_rest_patch_request( '/wcpos/v1/orders/' . $order->get_id() );
		$request->set_body_params(
			array(
				'meta_data' => array(
					array(
						'id'    => $user_meta_id,
						'key'   => '_x',
						'value' => '1',
					),
					array(
						'id'    => $cash_meta_id,
						'key'   => '_y',
						'value' => '2',
					),
				),
			)
		);

		// Act.
		$response = $this->server->dispatch( $request );

		// Assert.
		$this->assertEquals( 200, $response->get_status() );
		$updated = wc_get_order( $order->get_id() );
		$this->assertSame( (string) $original_cashier, $updated->get_meta( '_pos_user' ) );
		$this->assertSame( '10.00', $updated->get_meta( '_pos_cash_amount_tendered' ) );
		$this->assertSame( '', $updated->get_meta( '_x' ) );
		$this->assertSame( '', $updated->get_meta( '_y' ) );
	}

	/**
	 * `_woocommerce_pos_version` records the accepting server's version at create;
	 * an update must not let a client write or alter it.
	 */
	public function test_update_order_forged_wcpos_version_is_not_persisted(): void {
		// Arrange.
		$order   = OrderHelper::create_order();
		$request = $this->wp_rest_patch_request( '/wcpos/v1/orders/' . $order->get_id() );
		$request->set_body_params(
			array(
				'meta_data' => array(
					array(
						'key'   => '_woocommerce_pos_version',
						'value' => '9.9.9',
					),
				),
			)
		);

		// Act.
		$response = $this->server->dispatch( $request );

		// Assert.
		$this->assertEquals( 200, $response->get_status() );
		$this->assertSame( '', wc_get_order( $order->get_id() )->get_meta( '_woocommerce_pos_version' ) );
	}

	/**
	 * The till values are write-once at the sale (captured by the gateway or the
	 * offline-synced create): an update must not rewrite the cash amounts or store.
	 */
	public function test_update_order_forged_pos_till_meta_preserves_original_values(): void {
		// Arrange.
		$order = OrderHelper::create_order();
		$order->update_meta_data( '_pos_store', 'store-1' );
		$order->update_meta_data( '_pos_cash_amount_tendered', '10.00' );
		$order->update_meta_data( '_pos_cash_change', '0' );
		$order->save();

		$request = $this->wp_rest_patch_request( '/wcpos/v1/orders/' . $order->get_id() );
		$request->set_body_params(
			array(
				'meta_data' => array(
					array(
						'key'   => '_pos_store',
						'value' => 'other-store',
					),
					array(
						'key'   => '_pos_cash_amount_tendered',
						'value' => '9999.00',
					),
					array(
						'key'   => '_pos_cash_change',
						'value' => '500.00',
					),
				),
			)
		);

		// Act.
		$response = $this->server->dispatch( $request );

		// Assert.
		$this->assertEquals( 200, $response->get_status() );
		$updated = wc_get_order( $order->get_id() );
		$this->assertSame( 'store-1', $updated->get_meta( '_pos_store' ) );
		$this->assertSame( '10.00', $updated->get_meta( '_pos_cash_amount_tendered' ) );
		$this->assertSame( '0', $updated->get_meta( '_pos_cash_change' ) );
	}

	/**
	 * WC's batch_items() calls create_item() directly, bypassing per-item schema
	 * validation, so malformed meta_data entries reach the UUID pre-scan raw.
	 * A string entry must be skipped, not fataled on (PHP 8 throws
	 * "Cannot access offset of type string on string" -> 500 mid-batch).
	 *
	 * LEGACY v1 PIN (lane audit 2026-08-10): this tolerance is v1-batch-only and is
	 * deliberately NOT ported to the v2 push lane, which forwards one mutation per
	 * request and lets wc/v3 reject a malformed payload. See
	 * WCPOS_REST_API::wcpos_sanitize_meta_data_param() for the ruling.
	 */
	public function test_batch_create_order_with_string_meta_data_entry_creates_order(): void {
		// Arrange.
		$request = $this->wp_rest_post_request( '/wcpos/v1/orders/batch' );
		$request->set_body_params(
			array(
				'create' => array(
					array(
						'payment_method' => 'pos_cash',
						'meta_data'      => array( 'not-an-object' ),
						'line_items'     => array(
							array(
								'product_id' => 1,
								'quantity'   => 1,
							),
						),
					),
				),
			)
		);

		// Act.
		$response = $this->server->dispatch( $request );
		$data     = $response->get_data();

		// Assert.
		$this->assertEquals( 200, $response->get_status() );
		$this->assertArrayHasKey( 'create', $data );
		$this->assertArrayNotHasKey( 'error', $data['create'][0] );
		$this->assertGreaterThan( 0, $data['create'][0]['id'] );
		$this->assertInstanceOf( WC_Order::class, wc_get_order( $data['create'][0]['id'] ) );
	}

	/**
	 * A present-but-malformed uuid must reject the item with a 400, not be
	 * dropped: dropping the dedupe key would mint a fresh server uuid on every
	 * client retry, creating a duplicate order per retry.
	 */
	public function test_batch_create_order_with_non_scalar_uuid_value_returns_error(): void {
		// Arrange.
		$order_count_before = \count(
			wc_get_orders(
				array(
					'limit'  => -1,
					'return' => 'ids',
				)
			)
		);
		$request            = $this->wp_rest_post_request( '/wcpos/v1/orders/batch' );
		$request->set_body_params(
			array(
				'create' => array(
					array(
						'payment_method' => 'pos_cash',
						'meta_data'      => array(
							array(
								'key'   => '_woocommerce_pos_uuid',
								'value' => array( 'nested' ),
							),
						),
						'line_items'     => array(
							array(
								'product_id' => 1,
								'quantity'   => 1,
							),
						),
					),
				),
			)
		);

		// Act.
		$response = $this->server->dispatch( $request );
		$data     = $response->get_data();

		// Assert: per-item 400 error, no 500, and no order created.
		$this->assertEquals( 200, $response->get_status() );
		$this->assertArrayHasKey( 'error', $data['create'][0] );
		$this->assertEquals( 'woocommerce_pos_rest_invalid_uuid', $data['create'][0]['error']['code'] );
		$order_count_after = \count(
			wc_get_orders(
				array(
					'limit'  => -1,
					'return' => 'ids',
				)
			)
		);
		$this->assertEquals( $order_count_before, $order_count_after, 'No order should be created for a malformed uuid.' );
	}

	/**
	 * A non-UUID string must also reject the item instead of being replaced with
	 * a generated UUID, which would create another order on every retry.
	 */
	public function test_batch_create_order_with_non_uuid_string_value_returns_error(): void {
		// Arrange.
		$order_count_before = \count(
			wc_get_orders(
				array(
					'limit'  => -1,
					'return' => 'ids',
				)
			)
		);
		$request            = $this->wp_rest_post_request( '/wcpos/v1/orders/batch' );
		$request->set_body_params(
			array(
				'create' => array(
					array(
						'payment_method' => 'pos_cash',
						'meta_data'      => array(
							array(
								'key'   => '_woocommerce_pos_uuid',
								'value' => 'not-a-uuid',
							),
						),
						'line_items'     => array(
							array(
								'product_id' => 1,
								'quantity'   => 1,
							),
						),
					),
				),
			)
		);

		// Act.
		$response = $this->server->dispatch( $request );
		$data     = $response->get_data();

		// Assert.
		$this->assertEquals( 200, $response->get_status() );
		$this->assertArrayHasKey( 'error', $data['create'][0] );
		$this->assertEquals( 'woocommerce_pos_rest_invalid_uuid', $data['create'][0]['error']['code'] );
		$order_count_after = \count(
			wc_get_orders(
				array(
					'limit'  => -1,
					'return' => 'ids',
				)
			)
		);
		$this->assertEquals( $order_count_before, $order_count_after, 'No order should be created for a malformed uuid.' );
	}

	/**
	 * Same bypass on the update path.
	 *
	 * LEGACY v1 PIN (lane audit 2026-08-10): this tolerance is v1-batch-only and is
	 * deliberately NOT ported to the v2 push lane, which forwards one mutation per
	 * request and lets wc/v3 reject a malformed payload. See
	 * WCPOS_REST_API::wcpos_sanitize_meta_data_param() for the ruling.
	 */
	public function test_batch_update_order_with_string_meta_data_entry_updates_order(): void {
		// Arrange.
		$order   = OrderHelper::create_order();
		$request = $this->wp_rest_post_request( '/wcpos/v1/orders/batch' );
		$request->set_body_params(
			array(
				'update' => array(
					array(
						'id'        => $order->get_id(),
						'status'    => 'completed',
						'meta_data' => array( 'not-an-object' ),
					),
				),
			)
		);

		// Act.
		$response = $this->server->dispatch( $request );
		$data     = $response->get_data();

		// Assert.
		$this->assertEquals( 200, $response->get_status() );
		$this->assertArrayNotHasKey( 'error', $data['update'][0] );
		$this->assertEquals( 'completed', wc_get_order( $order->get_id() )->get_status() );
	}

	/**
	 * Skipping malformed entries must not break the dedupe itself: a valid uuid
	 * entry after junk entries still returns the existing order instead of
	 * creating a duplicate.
	 *
	 * LEGACY v1 PIN (lane audit 2026-08-10): this tolerance is v1-batch-only and is
	 * deliberately NOT ported to the v2 push lane, which forwards one mutation per
	 * request and lets wc/v3 reject a malformed payload. See
	 * WCPOS_REST_API::wcpos_sanitize_meta_data_param() for the ruling.
	 */
	public function test_batch_create_order_with_malformed_entries_still_dedupes_uuid(): void {
		// Arrange.
		$order = OrderHelper::create_order();
		$uuid  = Uuid::uuid4()->toString();
		$order->update_meta_data( '_woocommerce_pos_uuid', $uuid );
		$order->save();
		$order_count_before = \count(
			wc_get_orders(
				array(
					'limit' => -1,
					'return' => 'ids',
				)
			)
		);

		$request = $this->wp_rest_post_request( '/wcpos/v1/orders/batch' );
		$request->set_body_params(
			array(
				'create' => array(
					array(
						'payment_method' => 'pos_cash',
						'meta_data'      => array(
							'not-an-object',
							array( 'value' => 'entry-without-key' ),
							array(
								'key'   => '_woocommerce_pos_uuid',
								'value' => $uuid,
							),
						),
						'line_items'     => array(
							array(
								'product_id' => 1,
								'quantity'   => 1,
							),
						),
					),
				),
			)
		);

		// Act.
		$response = $this->server->dispatch( $request );
		$data     = $response->get_data();

		// Assert.
		$this->assertEquals( 200, $response->get_status() );
		$this->assertEquals( $order->get_id(), $data['create'][0]['id'], 'Existing order should be returned for a duplicate UUID.' );
		$order_count_after = \count(
			wc_get_orders(
				array(
					'limit' => -1,
					'return' => 'ids',
				)
			)
		);
		$this->assertEquals( $order_count_before, $order_count_after, 'No duplicate order should be created.' );
	}

	/**
	 * A corrupt stored uuid (written outside WCPOS, e.g. via wc/v3 or an
	 * import) must be regenerated on read, not fatal uuid validation.
	 */
	public function test_order_response_with_corrupt_stored_uuid_regenerates_uuid(): void {
		// Arrange.
		$order = OrderHelper::create_order();
		$order->update_meta_data( '_woocommerce_pos_uuid', array( 'corrupt' ) );
		$order->save();

		// Act.
		$request  = $this->wp_rest_get_request( '/wcpos/v1/orders/' . $order->get_id() );
		$response = $this->server->dispatch( $request );
		$data     = $response->get_data();

		// Assert.
		$this->assertEquals( 200, $response->get_status() );
		$uuids = array();
		foreach ( $data['meta_data'] as $meta ) {
			if ( '_woocommerce_pos_uuid' === $meta['key'] ) {
				$uuids[] = $meta['value'];
			}
		}
		$this->assertCount( 1, $uuids, 'There should be exactly one uuid after regeneration.' );
		$this->assertTrue( Uuid::isValid( $uuids[0] ), 'The regenerated uuid should be valid.' );
	}

	/**
	 * The v2 register filter returns only matching orders and none for an unknown UUID.
	 */
	public function test_v2_pos_register_filter_returns_only_matching_orders(): void {
		// Arrange.
		$register_a = '550e8400-e29b-41d4-a716-446655440000';
		$register_b = '550e8400-e29b-41d4-a716-446655440001';
		$order1     = OrderHelper::create_order();
		$order2     = OrderHelper::create_order();
		$order3     = OrderHelper::create_order();
		$order1->add_meta_data( '_wcpos_register', $register_a, true );
		$order1->save();
		$order2->add_meta_data( '_wcpos_register', $register_a, true );
		$order2->save();
		$order3->add_meta_data( '_wcpos_register', $register_b, true );
		$order3->save();

		// Act.
		$request = $this->wp_rest_get_request( '/wcpos/v2/orders' );
		$request->set_param( 'pos_register', $register_a );
		$response = $this->server->dispatch( $request );

		// Assert exact membership, independent of default order.
		$this->assertSame( 200, $response->get_status() );
		$ids      = wp_list_pluck( $response->get_data(), 'id' );
		$expected = array( $order1->get_id(), $order2->get_id() );
		sort( $ids );
		sort( $expected );
		$this->assertSame( $expected, $ids );

		$request = $this->wp_rest_get_request( '/wcpos/v2/orders' );
		$request->set_param( 'pos_register', '550e8400-e29b-41d4-a716-446655440002' );
		$response = $this->server->dispatch( $request );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array(), $response->get_data() );
	}

	/**
	 * A split ledger saved by the server indexes every tender for the v2 read filter. Under
	 * ADR 0040 the ledger is written only by the server (the push lane strips it), so the
	 * ledger save is the one writer of the index.
	 */
	public function test_ledger_save_builds_the_split_payment_method_filter_index(): void {
		// Arrange.
		$order = OrderHelper::create_order();
		$order->set_payment_method( 'pos_cash' );
		$order->save();
		$rows = array(
			array( 'id' => wp_generate_uuid4(), 'method_id' => 'pos_cash', 'amount' => '5.00', 'status' => 'captured' ),
			array( 'id' => wp_generate_uuid4(), 'method_id' => 'stripe', 'amount' => '5.00', 'status' => 'captured' ),
		);

		// Act.
		Ledger_Seed::rows( wc_get_order( $order->get_id() ), $rows, false );
		$request = $this->wp_rest_get_request( '/wcpos/v2/orders' );
		$request->set_param( 'payment_method', 'stripe' );
		$response = $this->server->dispatch( $request );

		// Assert.
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array( $order->get_id() ), wp_list_pluck( $response->get_data(), 'id' ) );
		$stored = wc_get_order( $order->get_id() );
		$index = array_values( wp_list_pluck( $stored->get_meta( '_wcpos_payment_method', false ), 'value' ) );
		sort( $index );
		$this->assertSame( array( 'pos_cash', 'stripe' ), $index );
	}

	/** Both scalar-only orders and every tender of a split match on the v2 read route. */
	public function test_v2_payment_method_filter_matches_scalar_and_split_orders(): void {
		// Arrange.
		$order_a = OrderHelper::create_order();
		$order_b = OrderHelper::create_order();
		$order_c = OrderHelper::create_order();
		$order_a->set_payment_method( 'pos_cash' );
		$order_b->set_payment_method( 'stripe' );
		$order_c->set_payment_method( 'pos_cash' );
		// A split: the index rows are derived from the ledger by the save hook, never hand-written.
		$order_c->update_meta_data(
			'_wcpos_payments',
			array(
				'schema'   => 1,
				'payments' => array(
					array( 'id' => wp_generate_uuid4(), 'method_id' => 'pos_cash', 'amount' => '5.00', 'status' => 'captured' ),
					array( 'id' => wp_generate_uuid4(), 'method_id' => 'stripe', 'amount' => '5.00', 'status' => 'captured' ),
				),
			)
		);
		$order_a->save();
		$order_b->save();
		$order_c->save();

		$cases = array(
			'stripe'     => array( $order_b->get_id(), $order_c->get_id() ),
			'pos_cash'   => array( $order_a->get_id(), $order_c->get_id() ),
			'cod'        => array(),
			'pos%3Acash' => array(),
			''           => array(),
		);
		foreach ( $cases as $gateway => $expected ) {
			// Act: REST receives the decoded query parameter, as with ?payment_method=pos%3Acash.
			$request = $this->wp_rest_get_request( '/wcpos/v2/orders' );
			$request->set_param( 'payment_method', rawurldecode( $gateway ) );
			$response = $this->server->dispatch( $request );

			// Assert exact membership, independent of the default ordering.
			$this->assertSame( 200, $response->get_status() );
			$ids = wp_list_pluck( $response->get_data(), 'id' );
			sort( $ids );
			sort( $expected );
			$this->assertSame( $expected, $ids, 'Gateway: ' . $gateway );
		}
	}
}
