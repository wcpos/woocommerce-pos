<?php
/**
 * Route walk: the cashier PIN record never leaves the server and no request writes it.
 *
 * @package WCPOS\WooCommercePOS\Tests\API
 */

namespace WCPOS\WooCommercePOS\Tests\API;

use WCPOS\WooCommercePOS\Activator;
use WCPOS\WooCommercePOS\Services\Cashier;
use WCPOS\WooCommercePOS\Services\Cashier_Pin;
use WCPOS\WooCommercePOS\Services\Customer_Meta_Parity;
use WP_REST_Request;
use WP_User;

/**
 * Desk condition 2: the PIN record is absent from user, customer and wp/v2 responses.
 *
 * @coversNothing
 */
class Test_Pin_Exposure extends WCPOS_REST_Unit_Test_Case {
	/**
	 * Cashier with a PIN.
	 *
	 * @var int
	 */
	private $cashier;

	/**
	 * Values that must never appear in a response.
	 *
	 * @var string[]
	 */
	private $secrets;

	/** Give a cashier a PIN as the administrator. */
	public function setUp(): void {
		parent::setUp();
		( new Activator() )->single_activate( false );
		$this->cashier = self::factory()->user->create( array( 'role' => 'cashier' ) );
		Cashier_Pin::set( $this->cashier, '582913', $this->user );
		$record        = get_user_meta( $this->cashier, Cashier_Pin::META_KEY, true );
		$this->secrets = array( Cashier_Pin::META_KEY, $record['salt'], $record['hash'], $record['mac'], '582913' );
	}

	/** Restore in-memory role state. */
	public function tearDown(): void {
		$this->uninstall_sync_read_lane();
		unset( $GLOBALS['wp_user_roles'] );
		global $wp_roles;
		$wp_roles = new \WP_Roles(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restore role state after activation.
		parent::tearDown();
	}

	/** The WooCommerce customer route, as an administrator, hides the record. */
	public function test_pin_absent_from_wc_v3_customer(): void {
		$response = $this->server->dispatch( new WP_REST_Request( 'GET', '/wc/v3/customers/' . $this->cashier ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertArrayHasKey( 'meta_data', $response->get_data() );
		$this->assert_no_secret( $response->get_data() );
	}

	/** The WCPOS customer route, legacy v1 and the current v2 targeted pull, as an administrator, hides the record. */
	public function test_pin_absent_from_wcpos_customer(): void {
		$response = $this->server->dispatch( $this->wp_rest_get_request( '/wcpos/v1/customers/' . $this->cashier ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertArrayHasKey( 'meta_data', $response->get_data() );
		$this->assert_no_secret( $response->get_data() );

		$request = $this->wp_rest_get_request( '/wcpos/v2/customers' );
		$request->set_param( 'include', (string) $this->cashier );

		$response = $this->dispatch_current_lane( $request );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array( $this->cashier ), array_column( $response->get_data(), 'id' ) );
		$this->assertArrayHasKey( 'meta_data', $response->get_data()[0] );
		$this->assert_no_secret( $response->get_data() );
	}

	/** The core users route in edit context, as an administrator, hides the record. */
	public function test_pin_absent_from_wp_v2_user_edit_context(): void {
		$request = new WP_REST_Request( 'GET', '/wp/v2/users/' . $this->cashier );
		$request->set_param( 'context', 'edit' );

		$response = $this->server->dispatch( $request );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( $this->cashier, $response->get_data()['id'] );
		$this->assert_no_secret( $response->get_data() );
	}

	/** The WCPOS customers collection, legacy v1 and current v2, lists the cashier without the record. */
	public function test_pin_absent_from_wcpos_customers_collection(): void {
		$request = $this->wp_rest_get_request( '/wcpos/v1/customers' );
		$request->set_param( 'per_page', 100 );

		$response = $this->server->dispatch( $request );

		$this->assertSame( 200, $response->get_status() );
		$this->assertContains( $this->cashier, wp_list_pluck( $response->get_data(), 'id' ) );
		$this->assert_no_secret( $response->get_data() );

		$request = $this->wp_rest_get_request( '/wcpos/v2/customers' );
		$request->set_param( 'per_page', 100 );

		$response = $this->dispatch_current_lane( $request );

		$this->assertSame( 200, $response->get_status() );
		$this->assertContains( $this->cashier, wp_list_pluck( $response->get_data(), 'id' ) );
		$this->assert_no_secret( $response->get_data() );
	}

	/** The cashier payload served to the app carries no record. */
	public function test_pin_absent_from_cashier_data(): void {
		$this->assert_no_secret( Cashier::instance()->get_cashier_data( new WP_User( $this->cashier ) ) );
	}

	/** A customer update cannot write the record, in any letter case. */
	public function test_pin_customer_update_cannot_write_record(): void {
		$before = get_user_meta( $this->cashier, Cashier_Pin::META_KEY, true );
		$forged = $before;
		$salt   = random_bytes( 16 );
		$forged['salt'] = base64_encode( $salt ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Record format is base64.
		$forged['hash'] = base64_encode( hash_pbkdf2( 'sha256', '0000', $salt, Cashier_Pin::ITERATIONS, 32, true ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Record format is base64.

		$body    = array(
			'first_name' => 'Renamed',
			'meta_data'  => array(
				array(
					'key'   => '_wcpos_pin',
					'value' => $forged,
				),
				array(
					'key'   => '_WCPOS_PIN',
					'value' => $forged,
				),
			),
		);
		$request = $this->wp_rest_post_request( '/wcpos/v1/customers/' . $this->cashier );
		$request->set_body_params( $body );
		$response = $this->server->dispatch( $request );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'Renamed', get_user_meta( $this->cashier, 'first_name', true ) );
		wp_cache_delete( $this->cashier, 'user_meta' );
		$this->assertSame( $before, get_user_meta( $this->cashier, Cashier_Pin::META_KEY, true ) );
		$this->assertTrue( Cashier_Pin::verify( $this->cashier, '582913' ) );
		$this->assertFalse( Cashier_Pin::verify( $this->cashier, '0000' ) );

		// The current lane takes no customer update on this route: v2 customers is read-only.
		$request = $this->wp_rest_post_request( '/wcpos/v2/customers/' . $this->cashier );
		$request->set_body_params( $body );
		$response = $this->dispatch_current_lane( $request );

		$this->assertSame( 404, $response->get_status() );
		wp_cache_delete( $this->cashier, 'user_meta' );
		$this->assertSame( $before, get_user_meta( $this->cashier, Cashier_Pin::META_KEY, true ) );
		$this->assertTrue( Cashier_Pin::verify( $this->cashier, '582913' ) );
	}

	/**
	 * Dispatch as production wires the v2 lane: sync read lane, customer meta parity and
	 * the X-WCPOS server header the parity filter reads (see Test_Catalog_Proxy_Customers).
	 *
	 * @param WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	private function dispatch_current_lane( WP_REST_Request $request ): \WP_REST_Response {
		$parity = new Customer_Meta_Parity();
		$this->install_sync_read_lane();
		$_SERVER['HTTP_X_WCPOS'] = '1';
		$response = $this->server->dispatch( $request );
		unset( $_SERVER['HTTP_X_WCPOS'] );
		remove_filter( 'woocommerce_rest_prepare_customer', array( $parity, 'add_pos_customer_fields' ), 20 );

		return $response;
	}

	/**
	 * Assert none of the record's values appear anywhere in $data.
	 *
	 * @param mixed $data Response data.
	 */
	private function assert_no_secret( $data ): void {
		$json = (string) wp_json_encode( $data );
		foreach ( $this->secrets as $secret ) {
			$this->assertStringNotContainsStringIgnoringCase( $secret, $json );
			$this->assertStringNotContainsString( wp_json_encode( $secret ), $json );
		}
	}
}
