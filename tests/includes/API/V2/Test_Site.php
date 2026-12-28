<?php
/**
 * Site discovery endpoint tests.
 *
 * @package WCPOS\WooCommercePOS\Tests\API\V2
 */

namespace WCPOS\WooCommercePOS\Tests\API\V2;

use WCPOS\WooCommercePOS\API;
use WCPOS\WooCommercePOS\Services\Order_Meta_Store;
use WCPOS\WooCommercePOS\Services\Tax_Id_Detector;
use WCPOS\WooCommercePOS\Tests\API\WCPOS_REST_Unit_Test_Case;
use WP_REST_Request;
use WP_REST_Response;
use const WCPOS\WooCommercePOS\VERSION;

/**
 * Tests the public site discovery endpoint.
 *
 * @covers \WCPOS\WooCommercePOS\API\V2\Site
 */
class Test_Site extends WCPOS_REST_Unit_Test_Case {
	private const DEFAULT_TAX_ID_KEYS = array(
		'_billing_vat_number',
		'_billing_cpf',
		'_billing_cnpj',
		'_billing_gstin',
		'_billing_cf',
		'_billing_piva',
		'_billing_nif',
		'_billing_cuit',
	);

	/** Public discovery publishes the unique default keys in map order. */
	public function test_tax_id_meta_keys_anonymous_site_returns_defaults(): void {
		Tax_Id_Detector::reset_request_state();
		delete_transient( 'wcpos_tax_id_order_scan' );

		// Arrange.
		wp_set_current_user( 0 );

		// Act.
		$response = $this->server->dispatch( $this->wp_rest_get_request( '/wcpos/v2/site' ) );

		// Assert.
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( self::DEFAULT_TAX_ID_KEYS, $response->get_data()['tax_id_meta_keys'] );
	}

	/** Cashiers can see configured keys without managing settings. */
	public function test_tax_id_meta_keys_cashier_site_returns_override(): void {
		Tax_Id_Detector::reset_request_state();
		delete_transient( 'wcpos_tax_id_order_scan' );

		// Arrange.
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'cashier' ) ) );
		$this->assertTrue( current_user_can( 'access_woocommerce_pos' ) );
		$this->assertFalse( current_user_can( 'manage_woocommerce_pos' ) );
		try {
			update_option( 'woocommerce_pos_settings_tax_ids', array( 'write_map' => array( 'eu_vat' => '_my_vat_field' ) ) );

			// Act.
			$response = $this->server->dispatch( $this->wp_rest_get_request( '/wcpos/v2/site' ) );

			// Assert.
			$this->assertSame( 200, $response->get_status() );
			$this->assertContains( '_my_vat_field', $response->get_data()['tax_id_meta_keys'] );
		} finally {
			delete_option( 'woocommerce_pos_settings_tax_ids' );
			delete_transient( 'wcpos_tax_id_order_scan' );
		}
	}

	/** A cold anonymous index cannot start an order scan. */
	public function test_tax_id_meta_keys_anonymous_index_returns_defaults_without_query(): void {
		Tax_Id_Detector::reset_request_state();
		delete_transient( 'wcpos_tax_id_order_scan' );

		// Arrange.
		$order = wc_create_order();
		$order->update_meta_data( '_billing_eu_vat_number', 'DE123456789' );
		$order->save();
		wp_set_current_user( 0 );
		// Record every query and check for the active order meta table.
		$queries = array();
		$record  = static function ( $sql ) use ( &$queries ) {
			$queries[] = $sql;
			return $sql;
		};
		add_filter( 'query', $record );
		try {
			// Act.
			$data = ( new API() )->rest_index( new WP_REST_Response( array() ) )->get_data();
		} finally {
			remove_filter( 'query', $record );
		}

		// Assert.
		$this->assertSame( self::DEFAULT_TAX_ID_KEYS, $data['tax_id_meta_keys'] );
		$this->assertStringNotContainsString( Order_Meta_Store::schema()['meta'], implode( "\n", $queries ) );
	}

	/** An ordinary POS request refills the scan for the next anonymous index. */
	public function test_tax_id_meta_keys_cashier_request_refills_anonymous_index(): void {
		Tax_Id_Detector::reset_request_state();
		delete_transient( 'wcpos_tax_id_order_scan' );

		// Arrange.
		$order = wc_create_order();
		$order->update_meta_data( '_billing_eu_vat_number', 'DE123456789' );
		$order->save();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'cashier' ) ) );
		$this->assertFalse( get_transient( 'wcpos_tax_id_order_scan' ) );
		try {
			// Act.
			$request  = $this->wp_rest_get_request( '/wcpos/v2/status' );
			$response = $this->server->dispatch( $request );
			$this->assertFalse( get_transient( 'wcpos_tax_id_order_scan' ) );
			$server = $this->silent_server();
			$served = apply_filters( 'rest_pre_serve_request', false, $response, $request, $server ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core hook.
			$this->assertFalse( $served );
			wp_set_current_user( 0 );
			Tax_Id_Detector::reset_request_state();
			$data = ( new API() )->rest_index( new WP_REST_Response( array() ) )->get_data();

			// Assert.
			$this->assertSame( 200, $response->get_status() );
			$this->assertContains( '_billing_eu_vat_number', $data['tax_id_meta_keys'] );
		} finally {
			delete_transient( 'wcpos_tax_id_order_scan' );
		}
	}

	/** The API leaves the served flag unchanged on both POS and WordPress routes. */
	public function test_rest_pre_serve_request_returns_the_value_it_was_given(): void {
		global $wp_filter;

		// Arrange.
		$api = null;
		foreach ( $wp_filter['rest_pre_serve_request']->callbacks[10] as $callback ) {
			$function = $callback['function'];
			if ( \is_array( $function ) && $function[0] instanceof API ) {
				$api = $function[0];
				break;
			}
		}
		$this->assertInstanceOf( API::class, $api );
		$response = new WP_REST_Response();
		$requests = array(
			$this->wp_rest_get_request( '/wcpos/v2/status' ),
			new WP_REST_Request( 'GET', '/wp/v2/types' ),
		);
		try {
			// Act and assert.
			foreach ( $requests as $request ) {
				$this->assertSame( true, $api->rest_pre_serve_request( true, $response, $request ) );
				$this->assertSame( false, $api->rest_pre_serve_request( false, $response, $request ) );
			}
		} finally {
			delete_transient( 'wcpos_tax_id_order_scan' );
		}
	}

	/** Both v1 and v2 POS requests refill a missing scan. */
	public function test_tax_id_meta_keys_v1_and_v2_requests_refill_the_scan(): void {
		Tax_Id_Detector::reset_request_state();

		// Arrange.
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'cashier' ) ) );
		try {
			$this->assertTrue( current_user_can( 'access_woocommerce_pos' ) );
			foreach ( array( '/wcpos/v1/settings', '/wcpos/v2/status' ) as $route ) {
				delete_transient( 'wcpos_tax_id_order_scan' );
				$request = $this->wp_rest_get_request( $route );
				$this->assertFalse( get_transient( 'wcpos_tax_id_order_scan' ), $route );

				// Act.
				apply_filters( 'rest_pre_serve_request', false, new WP_REST_Response(), $request, $this->silent_server() ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core hook.

				// Assert.
				$this->assertIsArray( get_transient( 'wcpos_tax_id_order_scan' ), $route );
			}
		} finally {
			wp_set_current_user( 0 );
			delete_transient( 'wcpos_tax_id_order_scan' );
		}
	}

	/** A second POS request reuses an empty scan. */
	public function test_tax_id_meta_keys_empty_scan_is_stored_and_runs_once(): void {
		Tax_Id_Detector::reset_request_state();
		delete_transient( 'wcpos_tax_id_order_scan' );

		// Arrange.
		wc_create_order();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'cashier' ) ) );
		$request = $this->wp_rest_get_request( '/wcpos/v2/status' );
		$scans   = 0;
		$count   = static function ( $args ) use ( &$scans ) {
			++$scans;
			return $args;
		};
		add_filter( 'woocommerce_order_query_args', $count );
		try {
			// Act.
			apply_filters( 'rest_pre_serve_request', false, new WP_REST_Response(), $request, $this->silent_server() ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core hook.
			apply_filters( 'rest_pre_serve_request', false, new WP_REST_Response(), $request, $this->silent_server() ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core hook.

			// Assert.
			$this->assertSame( 1, $scans );
			$this->assertSame( array(), get_transient( 'wcpos_tax_id_order_scan' ) );
		} finally {
			remove_filter( 'woocommerce_order_query_args', $count );
			wp_set_current_user( 0 );
			delete_transient( 'wcpos_tax_id_order_scan' );
		}
	}

	/** Serving a WordPress route for a cashier does not start the scan. */
	public function test_tax_id_meta_keys_other_rest_route_does_not_scan(): void {
		Tax_Id_Detector::reset_request_state();
		delete_transient( 'wcpos_tax_id_order_scan' );

		// Arrange.
		$order = wc_create_order();
		$order->update_meta_data( '_billing_eu_vat_number', 'DE123456789' );
		$order->save();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'cashier' ) ) );
		$request  = new WP_REST_Request( 'GET', '/wp/v2/types' );
		$response = new WP_REST_Response();
		$server   = $this->silent_server();
		try {
			// Act.
			apply_filters( 'rest_pre_serve_request', false, $response, $request, $server ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core hook.

			// Assert.
			$this->assertFalse( get_transient( 'wcpos_tax_id_order_scan' ) );
		} finally {
			wp_set_current_user( 0 );
			delete_transient( 'wcpos_tax_id_order_scan' );
		}
	}

	/** Discard the headers Rest_Cors sends while serving a request. */
	private function silent_server(): \WP_REST_Server {
		return new class() extends \WP_REST_Server {
			/**
			 * Discard one header.
			 *
			 * @param string $key   Header name.
			 * @param string $value Header value.
			 */
			public function send_header( $key, $value ) {}
		};
	}

	/**
	 * Anonymous requests receive the discovery payload.
	 */
	public function test_anonymous_get_returns_site_discovery_payload(): void {
		wp_set_current_user( 0 );

		$response = $this->server->dispatch( new WP_REST_Request( 'GET', '/wcpos/v2/site' ) );
		$data     = $response->get_data();

		$this->assertEquals( 200, $response->get_status() );
		$this->assertEquals( wcpos_get_site_uuid(), $data['uuid'] );
		$this->assertEquals( get_bloginfo( 'name' ), $data['name'] );
		$this->assertEquals( get_option( 'siteurl' ), $data['url'] );
		$this->assertEquals( get_bloginfo( 'version' ), $data['wp_version'] );
		$this->assertEquals( VERSION, $data['wcpos_version'] );
		$this->assertContains( 'wcpos/v2', $data['namespaces'] );
		$this->assertNotEmpty( $data['authentication']['wcpos']['endpoints']['authorization'] );
	}

	/**
	 * WooCommerce discovery data is present when WooCommerce is active.
	 */
	public function test_woocommerce_version_and_namespace_are_present(): void {
		$response = $this->server->dispatch( new WP_REST_Request( 'GET', '/wcpos/v2/site' ) );
		$data     = $response->get_data();

		$this->assertEquals( WC()->version, $data['wc_version'] );
		$this->assertContains( 'wc/v3', $data['namespaces'] );
	}

	/**
	 * Extensions can add fields to the discovery payload.
	 */
	/** The payload lists only the meta keys a store ADDED to search, and only ones REST exposes. */
	public function test_search_meta_keys_lists_filter_additions_the_client_can_read(): void {
		wp_set_current_user( 0 );
		$response = $this->server->dispatch( new WP_REST_Request( 'GET', '/wcpos/v2/site' ) );
		$this->assertSame(
			array(
				'customers' => array(),
				'orders' => array(),
			),
			$response->get_data()['search_meta_keys']
		);

		$filter = static function ( $search, $collection ) {
			if ( 'customers' === $collection ) {
				$search['meta'][] = 'loyalty_number';
				$search['meta'][] = '_hidden_internal';
				$search['meta'][] = 'first_name'; // Already declared: not an addition.
				$search['meta'][] = array( 'not', 'a', 'key' ); // A broken callback must not 500 discovery.
				$search['meta'][] = new \stdClass();
			}
			if ( 'orders' === $collection ) {
				$search['posts']['meta'][] = 'delivery_slot';
			}
			return $search;
		};
		add_filter( 'wcpos_search_fields', $filter, 10, 2 );
		try {
			$response = $this->server->dispatch( new WP_REST_Request( 'GET', '/wcpos/v2/site' ) );
			$this->assertSame(
				array(
					'customers' => array( 'loyalty_number' ),
					'orders' => array( 'delivery_slot' ),
				),
				$response->get_data()['search_meta_keys']
			);
		} finally {
			remove_filter( 'wcpos_search_fields', $filter, 10 );
		}
	}

	/** The REST index — what a connected till refreshes from at launch — carries the same keys. */
	public function test_rest_index_carries_search_meta_keys(): void {
		$filter = static function ( $search, $collection ) {
			if ( 'customers' === $collection ) {
				$search['meta'][] = 'loyalty_number';
			}
			return $search;
		};
		add_filter( 'wcpos_search_fields', $filter, 10, 2 );
		try {
			// The index filter itself, not a dispatch to '/': the lane-coverage gate cannot
			// classify the root route, and the filter is the unit under test.
			$data = ( new API() )->rest_index( new WP_REST_Response( array() ) )->get_data();
			$this->assertSame(
				array(
					'customers' => array( 'loyalty_number' ),
					'orders' => array(),
				),
				$data['search_meta_keys']
			);
		} finally {
			remove_filter( 'wcpos_search_fields', $filter, 10 );
		}
	}

	/**
	 * Extensions can add fields to the discovery payload.
	 */
	public function test_site_info_filter_can_add_a_field(): void {
		$filter = static function ( array $data ): array {
			$data['extension_field'] = 'extension-value';

			return $data;
		};
		add_filter( 'wcpos_rest_site_info', $filter );

		$response = $this->server->dispatch( new WP_REST_Request( 'GET', '/wcpos/v2/site' ) );

		remove_filter( 'wcpos_rest_site_info', $filter );
		$this->assertEquals( 'extension-value', $response->get_data()['extension_field'] );
	}

	/**
	 * Discovery omits the retired server toggle even when stored as enabled.
	 */
	public function test_site_payload_omits_use_jwt_as_param(): void {
		// Arrange.
		update_option(
			'woocommerce_pos_settings_tools',
			array(
				'use_jwt_as_param' => true,
			)
		);
		wp_set_current_user( 0 );

		// Act.
		$response = $this->server->dispatch( new WP_REST_Request( 'GET', '/wcpos/v2/site' ) );
		$data     = $response->get_data();

		// Assert.
		$this->assertSame( 200, $response->get_status() );
		$this->assertArrayNotHasKey( 'use_jwt_as_param', $data );
	}
}
