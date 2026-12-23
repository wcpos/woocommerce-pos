<?php
/**
 * PIN session capability ceiling for a network super admin (#2998).
 *
 * @package WCPOS\WooCommercePOS\Tests\API
 */

namespace WCPOS\WooCommercePOS\Tests\API;

use WCPOS\WooCommercePOS\Services\Auth as AuthService;
use WCPOS\WooCommercePOS\Services\Cashier_Pin;
use WP_REST_Request;
use WP_REST_Response;
use WP_User;

/**
 * WP_User::has_cap() grants a super admin everything before user_has_cap runs; the
 * map_meta_cap half of the ceiling must still hold.
 *
 * @group multisite
 * @covers \WCPOS\WooCommercePOS\Services\Pin_Session_Ceiling
 */
class Test_Pin_Session_Ceiling_Multisite extends WCPOS_REST_Unit_Test_Case {
	/** The super admin's PIN. */
	private const PIN = '2468';

	/**
	 * Original request globals.
	 *
	 * @var array
	 */
	private $globals;

	/**
	 * The super admin a PIN session is minted for.
	 *
	 * @var WP_User
	 */
	private $super_admin;

	/**
	 * The cashier signed in on the till who types the PIN.
	 *
	 * @var WP_User
	 */
	private $caller;

	/** A super admin with a PIN, a till cashier, Cashier PINs on. */
	public function setUp(): void {
		Cashier_Pin::set_released_for_tests( true );
		$this->globals = $_SERVER;
		parent::setUp();
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Needs a network: run with .phpunit.multisite.xml.dist.' );
		}
		$_SERVER['REMOTE_ADDR'] = '203.0.113.41';
		$this->clear_lockout_rows();
		grant_super_admin( $this->user );
		$this->super_admin = get_user_by( 'id', $this->user );
		$this->caller      = self::factory()->user->create_and_get( array( 'role' => 'cashier' ) );
		update_option( 'woocommerce_pos_settings_checkout', array( 'till_cashier_pins' => true ) );
		$this->assertTrue( Cashier_Pin::set( $this->super_admin->ID, self::PIN, $this->super_admin->ID ) );
	}

	/** Drop the token and the counters. */
	public function tearDown(): void {
		Cashier_Pin::set_released_for_tests( null );
		unset( $_SERVER['HTTP_AUTHORIZATION'] );
		AuthService::instance()->authenticate_request();
		if ( is_multisite() ) {
			revoke_super_admin( $this->user );
		}
		$_SERVER = $this->globals;
		parent::tearDown();
		if ( is_multisite() ) {
			// After the rollback: its COMMIT would keep this test's settings writes.
			$this->clear_lockout_rows();
		}
	}

	/** X1: network options, WCPOS settings and user creation are refused. */
	public function test_pin_ceiling_super_admin_network_admin_refused(): void {
		$before = wcpos_get_settings( 'general' )['decimal_qty'];

		$this->pin_session();
		$this->assertFalse( current_user_can( 'manage_network_options' ) );
		$this->assert_refused( $this->post_json( '/wcpos/v2/settings/general', array( 'decimal_qty' => ! $before ) ) );
		$this->assertSame( $before, wcpos_get_settings( 'general' )['decimal_qty'] );
		$this->assert_refused( $this->create_user( 'pinnetwork' ) );
		$this->assertFalse( get_user_by( 'login', 'pinnetwork' ) );

		$this->password_session();
		$this->assertTrue( current_user_can( 'manage_network_options' ) );
		$this->assertSame( 201, $this->create_user( 'pwnetwork' )->get_status() );
	}

	/** P4: the cashier record reports the capped grants. */
	public function test_pin_ceiling_super_admin_cashier_record_capped(): void {
		$this->pin_session();
		$response = $this->server->dispatch( $this->wp_rest_get_request( '/wcpos/v2/cashier/' . $this->super_admin->ID ) );
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$capabilities = $response->get_data()['capabilities'];

		$this->assertNotContains( 'delete_product', $capabilities );
		$this->assertNotContains( 'manage_woocommerce_pos', $capabilities );
		$this->assertContains( 'access_woocommerce_pos', $capabilities );
	}

	/** Type the super admin's PIN on the caller's till and authenticate as the result. */
	private function pin_session(): void {
		$token = AuthService::instance()->generate_access_token( $this->caller );
		$this->assertIsString( $token );
		$this->become( $token, $this->caller->ID );
		$request = $this->wp_rest_post_request( '/wcpos/v2/auth/pin' );
		$request->set_body_params(
			array(
				'user_id' => $this->super_admin->ID,
				'pin'     => self::PIN,
			)
		);
		$response = $this->server->dispatch( $request );
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$this->become( $response->get_data()['access_token'], $this->super_admin->ID );
		$this->assertTrue( AuthService::instance()->token_is_pin() );
	}

	/** Authenticate as a password-minted access token. */
	private function password_session(): void {
		$pair = AuthService::instance()->generate_token_pair( $this->super_admin );
		$this->assertIsArray( $pair );
		$this->become( $pair['access_token'], $this->super_admin->ID );
		$this->assertFalse( AuthService::instance()->token_is_pin() );
	}

	/**
	 * Run token authentication again as a new request with this bearer token.
	 *
	 * @param string $access_token Access token.
	 * @param int    $user_id      Expected user.
	 */
	private function become( string $access_token, int $user_id ): void {
		global $current_user;
		$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $access_token; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		$current_user                  = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Re-run token auth for this request.
		wp_get_current_user();
		$this->assertSame( $user_id, get_current_user_id() );
	}

	/**
	 * Refusal is 401 or 403.
	 *
	 * @param WP_REST_Response $response Response.
	 */
	private function assert_refused( WP_REST_Response $response ): void {
		$this->assertContains( $response->get_status(), array( 401, 403 ), (string) wp_json_encode( $response->get_data() ) );
	}

	/**
	 * POST a JSON body with the WCPOS headers.
	 *
	 * @param string $path Route.
	 * @param array  $body Body.
	 */
	private function post_json( string $path, array $body ): WP_REST_Response {
		$request = $this->wp_rest_post_request( $path );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( (string) wp_json_encode( (object) $body ) );

		return $this->server->dispatch( $request );
	}

	/**
	 * Create a user through wp/v2.
	 *
	 * @param string $login Login.
	 */
	private function create_user( string $login ): WP_REST_Response {
		$request = new WP_REST_Request( 'POST', '/wp/v2/users' );
		$request->set_body_params(
			array(
				'username' => $login,
				'email'    => $login . '@example.test',
				'password' => 'chosen-Password-1!',
			)
		);

		return $this->server->dispatch( $request );
	}

	/** Remove lockout rows, committed so no other test inherits a count. */
	private function clear_lockout_rows(): void {
		global $wpdb;
		$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '%wcpos\_auth\_%'" );
		$wpdb->query( 'COMMIT' );
	}
}
