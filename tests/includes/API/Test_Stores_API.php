<?php

namespace WCPOS\WooCommercePOS\Tests\API;

use WCPOS\WooCommercePOS\API\V1\Stores;
use WCPOS\WooCommercePOS\Services\Cashier_Pin;

/**
 * @internal
 *
 * @coversNothing
 */
class Test_Stores_API extends WCPOS_REST_Unit_Test_Case {
	public function setup(): void {
		parent::setUp();
		$this->endpoint = new Stores();
	}

	public function tearDown(): void {
		Cashier_Pin::set_released_for_tests( null );
		delete_option( 'woocommerce_pos_settings_checkout' );
		parent::tearDown();
	}

	/**
	 * The two store values are served on the store object by the stores route
	 * and read back by the settings route: off and `never` until saved.
	 */
	public function test_store_serves_cashier_pins_and_lock_after(): void {
		Cashier_Pin::set_released_for_tests( true );
		$store = $this->server->dispatch( $this->wp_rest_get_request( '/wcpos/v1/stores' ) )->get_data()[0];
		$this->assertFalse( $store['cashier_pins'] );
		$this->assertSame( 'never', $store['lock_after'] );

		$request = $this->wp_rest_post_request( '/wcpos/v2/settings/checkout' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body(
			wp_json_encode(
				array(
					'till_cashier_pins' => true,
					'till_lock_after'   => 'after_sale',
				)
			)
		);
		$this->assertSame( 200, $this->server->dispatch( $request )->get_status() );

		$settings = $this->server->dispatch( $this->wp_rest_get_request( '/wcpos/v2/settings/checkout' ) )->get_data();
		$this->assertTrue( $settings['till_cashier_pins'] );
		$this->assertSame( 'after_sale', $settings['till_lock_after'] );

		$store = $this->server->dispatch( $this->wp_rest_get_request( '/wcpos/v1/stores' ) )->get_data()[0];
		$this->assertTrue( $store['cashier_pins'] );
		$this->assertSame( 'after_sale', $store['lock_after'] );
	}

	public function test_namespace_property(): void {
		$namespace = $this->get_reflected_property_value( 'namespace' );

		$this->assertEquals( 'wcpos/v1', $namespace );
	}

	public function test_rest_base(): void {
		$rest_base = $this->get_reflected_property_value( 'rest_base' );

		$this->assertEquals( 'stores', $rest_base );
	}

	/**
	 * Test route registration.
	 */
	public function test_register_routes(): void {
		$routes = $this->server->get_routes();
		$this->assertArrayHasKey( '/wcpos/v1/stores', $routes );
	}

	/**
	 * Get all expected fields.
	 */
	public function get_expected_response_fields() {
		return array(
			'id',
			'name',
			'locale',
			'timezone',
			'default_customer',
			'default_customer_is_cashier',
			'register_sessions',
			'variance_threshold',
			'expected_close_time',
			'auto_show_receipt',
			'auto_print_receipt',
			'quick_discounts',
			'till_locks',
			'cashier_pins',
			'lock_after',
			'tracking_consent',
			'store_address',
			'store_address_2',
			'store_city',
			'store_state',
			'store_country',
			'tax_address',
			'store_postcode',
			'default_customer_address',
			'calc_taxes',
			'enable_coupons',
			'calc_discounts_sequentially',
			'currency',
			'currency_pos',
			'price_thousand_sep',
			'price_decimal_sep',
			'price_num_decimals',
			'prevent_overselling',
			'decimal_qty',
			'prices_include_tax',
			'tax_based_on',
			'shipping_tax_class',
			'tax_round_at_subtotal',
			'tax_display_shop',
			'tax_display_cart',
			'price_display_suffix',
			'tax_total_display',
			'meta_data',
			// Pro plugin fields (also present in free with default values)
			'url',
			'phone',
			'email',
			'opening_hours',
			'opening_hours_notes',
			'personal_notes',
			'policies_and_conditions',
			'footer_imprint',
			'tax_ids',
			'receipt_i18n',
			'_links',
		);
	}

	public function test_stores_api_get_all_fields(): void {
		$expected_response_fields = $this->get_expected_response_fields();

		$request  = $this->wp_rest_get_request( '/wcpos/v1/stores' );
		$response = $this->server->dispatch( $request );

		$this->assertEquals( 200, $response->get_status() );
		$stores = $response->get_data();
		$this->assertIsArray( $stores );
		$this->assertEquals( 1, \count( $stores ) );
		$data = $stores[0];

		$response_fields = array_keys( $data );
		$this->assertEmpty( array_diff( $expected_response_fields, $response_fields ), 'These fields were expected but not present in WCPOS API response: ' . print_r( array_diff( $expected_response_fields, $response_fields ), true ) );
		$this->assertEmpty( array_diff( $response_fields, $expected_response_fields ), 'These fields were not expected in the WCPOS API response: ' . print_r( array_diff( $response_fields, $expected_response_fields ), true ) );
		$this->assertArrayHasKey( 'tax_ids', $data );
		$this->assertIsArray( $data['tax_ids'] );
		$this->assertArrayNotHasKey( 'order_barcode_type', $data, 'Store API response must not include the vestigial order_barcode_type field rejected by app schemas.' );

		foreach ( $data['tax_ids'] as $tax_id ) {
			$this->assertIsArray( $tax_id );
			$this->assertArrayHasKey( 'type', $tax_id );
			$this->assertArrayHasKey( 'value', $tax_id );
		}
	}

	/**
	 * The app's store payload mirrors WooCommerce's billing tax setting.
	 */
	public function test_stores_api_tax_based_on_billing_returns_billing(): void {
		$original = get_option( 'woocommerce_tax_based_on', null );
		update_option( 'woocommerce_tax_based_on', 'billing' );

		try {
			// The lane the app reads (wcpos/v2); a v1 dispatch does not count as coverage.
			$request  = $this->wp_rest_get_request( '/wcpos/v2/stores' );
			$response = $this->server->dispatch( $request );

			$this->assertSame( 200, $response->get_status() );
			$stores = $response->get_data();
			$this->assertCount( 1, $stores );
			$this->assertSame( 'billing', $stores[0]['tax_based_on'] );
		} finally {
			if ( null === $original ) {
				delete_option( 'woocommerce_tax_based_on' );
			} else {
				update_option( 'woocommerce_tax_based_on', $original );
			}
		}
	}
}
