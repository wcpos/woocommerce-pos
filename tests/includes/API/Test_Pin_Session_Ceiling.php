<?php
/**
 * PIN session capability ceiling (#2998).
 *
 * @package WCPOS\WooCommercePOS\Tests\API
 */

namespace WCPOS\WooCommercePOS\Tests\API;

use ReflectionMethod;
use ReflectionProperty;
use RuntimeException;
use WCPOS\Vendor\Firebase\JWT\JWT;
use WCPOS\WooCommercePOS\Admin\Consent;
use WCPOS\WooCommercePOS\Services\Auth as AuthService;
use WCPOS\WooCommercePOS\Services\Cashier_Pin;
use WCPOS\WooCommercePOS\Services\Pin_Session_Ceiling;
use WCPOS\WooCommercePOS\Services\Session_Registry;
use WCPOS\WooCommercePOS\Templates\Frontend;
use WP_Application_Passwords;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_User;

/**
 * A PIN sign-in proves "may run a till as this person", not "may administer".
 *
 * @covers \WCPOS\WooCommercePOS\Services\Pin_Session_Ceiling
 */
class Test_Pin_Session_Ceiling extends WCPOS_REST_Unit_Test_Case {
	/** Every target's PIN. */
	private const PIN = '2468';

	/** The connecting peer. */
	private const PEER = '203.0.113.40';

	/** Twelve hours, the PIN refresh cap. */
	private const TWELVE_HOURS = 12 * HOUR_IN_SECONDS;

	/**
	 * Original request globals.
	 *
	 * @var array
	 */
	private $globals;

	/**
	 * The administrator a PIN session is minted for.
	 *
	 * @var WP_User
	 */
	private $admin;

	/**
	 * A second administrator.
	 *
	 * @var WP_User
	 */
	private $other_admin;

	/**
	 * The cashier signed in on the till who types the PIN.
	 *
	 * @var WP_User
	 */
	private $caller;

	/**
	 * Cashier role capabilities before the test.
	 *
	 * @var array
	 */
	private $cashier_caps;

	/** An administrator with a PIN, a till cashier, Cashier PINs on. */
	public function setUp(): void {
		Cashier_Pin::set_released_for_tests( true );
		$this->globals = $_SERVER;
		if ( false !== strpos( $this->getName( false ), 'consent' ) ) {
			// The consent route registers only on a WCPOS request.
			$_SERVER['HTTP_X_WCPOS'] = '1';
		}
		parent::setUp();
		$this->reset_ceiling_memo();
		$_SERVER['REMOTE_ADDR'] = self::PEER;
		$this->clear_lockout_rows();
		$this->cashier_caps = get_role( 'cashier' )->capabilities;
		$this->admin        = get_user_by( 'id', $this->user );
		$this->other_admin  = self::factory()->user->create_and_get( array( 'role' => 'administrator' ) );
		$this->caller       = self::factory()->user->create_and_get( array( 'role' => 'cashier' ) );
		update_option( 'woocommerce_pos_settings_checkout', array( 'till_cashier_pins' => true ) );
		$this->assertTrue( Cashier_Pin::set( $this->admin->ID, self::PIN, $this->admin->ID ) );
		add_filter( 'pre_http_request', array( $this, 'block_http' ) );
	}

	/** Drop the token, the counters and any role change. */
	public function tearDown(): void {
		Cashier_Pin::set_released_for_tests( null );
		unset( $_SERVER['HTTP_AUTHORIZATION'], $_COOKIE['wcpos_web_session_jti'] );
		AuthService::instance()->authenticate_request();
		$role = get_role( 'cashier' );
		foreach ( array_keys( $role->capabilities ) as $cap ) {
			$role->remove_cap( $cap );
		}
		foreach ( $this->cashier_caps as $cap => $grant ) {
			$role->add_cap( $cap, $grant );
		}
		$_SERVER = $this->globals;
		$this->reset_ceiling_memo();
		parent::tearDown();
		// After the rollback: its COMMIT would keep this test's settings writes.
		$this->clear_lockout_rows();
	}

	/** Forget the ceiling's memoized capabilities so each test reads the registry afresh. */
	private function reset_ceiling_memo(): void {
		$memo = new ReflectionProperty( Pin_Session_Ceiling::class, 'capabilities' );
		wcpos_tests_reflection_access( $memo );
		$memo->setValue( null, null );
	}

	/** Register the consent route too on a WCPOS request. */
	public function rest_api_init(): void {
		parent::rest_api_init();
		if ( ! empty( $_SERVER['HTTP_X_WCPOS'] ) ) {
			( new Consent() )->register_routes();
		}
	}

	/**
	 * No outbound HTTP from a test.
	 *
	 * @return WP_Error
	 */
	public function block_http() {
		return new WP_Error( 'http_blocked', 'No outbound HTTP in tests.' );
	}

	/** M1: general settings. */
	public function test_pin_ceiling_settings_general_write_refused_for_pin_allowed_for_password(): void {
		$before = wcpos_get_settings( 'general' )['decimal_qty'];

		$this->pin_session( $this->admin );
		$this->assert_refused( $this->post_json( '/wcpos/v2/settings/general', array( 'decimal_qty' => ! $before ) ) );
		$this->assertSame( $before, wcpos_get_settings( 'general' )['decimal_qty'] );

		$this->password_session( $this->admin );
		$this->assertSame( 200, $this->post_json( '/wcpos/v2/settings/general', array( 'decimal_qty' => ! $before ) )->get_status() );
		$this->assertSame( ! $before, wcpos_get_settings( 'general' )['decimal_qty'] );
	}

	/** M2: role permissions. */
	public function test_pin_ceiling_settings_access_write_refused_for_pin_allowed_for_password(): void {
		$body = array( 'cashier' => array( 'capabilities' => array( 'wc' => array( 'delete_products' => true ) ) ) );

		$this->pin_session( $this->admin );
		$this->assert_refused( $this->post_json( '/wcpos/v2/settings/access', $body ) );
		$this->assertFalse( get_role( 'cashier' )->has_cap( 'delete_products' ) );

		$this->password_session( $this->admin );
		$this->assertSame( 200, $this->post_json( '/wcpos/v2/settings/access', $body )->get_status() );
		$this->assertTrue( get_role( 'cashier' )->has_cap( 'delete_products' ) );
	}

	/** M3: the Cashier PIN switch itself. */
	public function test_pin_ceiling_settings_checkout_write_refused_for_pin_allowed_for_password(): void {
		$this->pin_session( $this->admin );
		$this->assert_refused( $this->post_json( '/wcpos/v2/settings/checkout', array( 'till_cashier_pins' => false ) ) );
		$this->assertTrue( wcpos_get_settings( 'checkout' )['till_cashier_pins'] );

		$this->password_session( $this->admin );
		$this->assertSame( 200, $this->post_json( '/wcpos/v2/settings/checkout', array( 'till_cashier_pins' => false ) )->get_status() );
		$this->assertFalse( wcpos_get_settings( 'checkout' )['till_cashier_pins'] );
	}

	/** M4: another user's session. */
	public function test_pin_ceiling_delete_other_users_session_refused_for_pin_allowed_for_password(): void {
		$auth = AuthService::instance();
		$pair = $auth->generate_token_pair( $this->caller );
		$jti  = $auth->validate_token( $pair['refresh_token'], 'refresh' )->jti;
		$path = '/wcpos/v2/auth/sessions/' . $jti;

		$this->pin_session( $this->admin );
		$this->assert_refused( $this->delete_session( $path, $this->caller->ID ) );
		$this->assertTrue( $auth->sessions()->is_live( $this->caller->ID, $jti ) );

		$this->password_session( $this->admin );
		$this->assertSame( 200, $this->delete_session( $path, $this->caller->ID )->get_status() );
		$this->assertFalse( $auth->sessions()->is_live( $this->caller->ID, $jti ) );
	}

	/** M5: register create. Free refuses any create after the permission check, so the password session must reach that refusal. */
	public function test_pin_ceiling_register_create_refused_for_pin_passes_permission_for_password(): void {
		$this->pin_session( $this->admin );
		$response = $this->post_json( '/wcpos/v2/registers', array( 'name' => 'Back' ) );
		$this->assert_refused( $response );
		$this->assertSame( 'rest_forbidden', $response->get_data()['code'] );

		$this->password_session( $this->admin );
		$this->assertSame( 'wcpos_registers_pro', $this->post_json( '/wcpos/v2/registers', array( 'name' => 'Back' ) )->get_data()['code'] );
	}

	/** M6: a template write. */
	public function test_pin_ceiling_template_update_refused_for_pin_allowed_for_password(): void {
		$template = self::factory()->post->create(
			array(
				'post_type'   => 'wcpos_template',
				'post_status' => 'draft',
				'post_title'  => 'Draft receipt',
			)
		);
		wp_set_object_terms( $template, 'receipt', 'wcpos_template_type' );

		$this->pin_session( $this->admin );
		$this->assert_refused( $this->post_json( '/wcpos/v2/templates/' . $template, array( 'status' => 'publish' ) ) );
		$this->assertSame( 'draft', get_post_status( $template ) );

		$this->password_session( $this->admin );
		$this->assertSame( 200, $this->post_json( '/wcpos/v2/templates/' . $template, array( 'status' => 'publish' ) )->get_status() );
		$this->assertSame( 'publish', get_post_status( $template ) );
	}

	/** M7: print relay registration (its HTTP call is blocked, so the password session stops past the permission check). */
	public function test_pin_ceiling_print_relay_register_refused_for_pin_passes_permission_for_password(): void {
		$this->pin_session( $this->admin );
		$this->assert_refused( $this->post_json( '/wcpos/v1/print-jobs/relay/register', array() ) );

		$this->password_session( $this->admin );
		$this->assertNotContains( $this->post_json( '/wcpos/v1/print-jobs/relay/register', array() )->get_status(), array( 401, 403 ) );
	}

	/** M8: tracking consent. */
	public function test_pin_ceiling_consent_write_refused_for_pin_allowed_for_password(): void {
		$before = wcpos_get_settings( 'general' )['tracking_consent'];

		$this->pin_session( $this->admin );
		$this->assert_refused( $this->post_json( '/wcpos/v1/consent', array( 'consent' => 'denied' ) ) );
		$this->assertSame( $before, wcpos_get_settings( 'general' )['tracking_consent'] );

		$this->password_session( $this->admin );
		$this->assertSame( 200, $this->post_json( '/wcpos/v1/consent', array( 'consent' => 'denied' ) )->get_status() );
		$this->assertSame( 'denied', wcpos_get_settings( 'general' )['tracking_consent'] );
	}

	/** M9: creating a user. */
	public function test_pin_ceiling_create_user_refused_for_pin_allowed_for_password(): void {
		$this->pin_session( $this->admin );
		$this->assert_refused( $this->create_user( 'pinmade' ) );
		$this->assertFalse( get_user_by( 'login', 'pinmade' ) );

		$this->password_session( $this->admin );
		$this->assertSame( 201, $this->create_user( 'pwmade' )->get_status() );
	}

	/** M10: another administrator's password. */
	public function test_pin_ceiling_other_admin_password_change_refused_hash_unchanged(): void {
		$hash = get_userdata( $this->other_admin->ID )->user_pass;

		$this->pin_session( $this->admin );
		$response = $this->post_params( '/wp/v2/users/' . $this->other_admin->ID, array( 'password' => 'attacker-chosen-1!' ) );

		$this->assert_refused( $response );
		$this->assertSame( $hash, $this->fresh_user( $this->other_admin->ID )->user_pass );
	}

	/** M11: a WooCommerce store setting. */
	public function test_pin_ceiling_wc_setting_write_refused_for_pin_allowed_for_password(): void {
		update_option( 'woocommerce_store_city', 'Before' );
		$path = '/wc/v3/settings/general/woocommerce_store_city';

		$this->pin_session( $this->admin );
		$this->assert_refused( $this->put_params( $path, array( 'value' => 'Pinned' ) ) );
		$this->assertSame( 'Before', get_option( 'woocommerce_store_city' ) );

		$this->password_session( $this->admin );
		$this->assertSame( 200, $this->put_params( $path, array( 'value' => 'Changed' ) )->get_status() );
		$this->assertSame( 'Changed', get_option( 'woocommerce_store_city' ) );
	}

	/** M12: mini-apps keep reading the catalogue at cashier level. */
	public function test_pin_ceiling_wc_products_read_allowed_for_both(): void {
		$this->pin_session( $this->admin );
		$this->assertSame( 200, $this->server->dispatch( new WP_REST_Request( 'GET', '/wc/v3/products' ) )->get_status() );

		$this->password_session( $this->admin );
		$this->assertSame( 200, $this->server->dispatch( new WP_REST_Request( 'GET', '/wc/v3/products' ) )->get_status() );
	}

	/** M13: the cashier record reports the capped grants. */
	public function test_pin_ceiling_cashier_record_capabilities_capped_for_pin_full_for_password(): void {
		$this->pin_session( $this->admin );
		$capped = $this->cashier_capabilities( $this->admin->ID );
		$this->assertNotContains( 'manage_woocommerce_pos', $capped );
		$this->assertNotContains( 'manage_options', $capped );
		$this->assertNotContains( 'manage_woocommerce', $capped );
		$this->assertNotContains( 'delete_product', $capped );
		$this->assertContains( 'access_woocommerce_pos', $capped );

		// The record never lists manage_options; manage_woocommerce is its reported admin grant.
		$this->password_session( $this->admin );
		$full = $this->cashier_capabilities( $this->admin->ID );
		$this->assertContains( 'manage_woocommerce_pos', $full );
		$this->assertContains( 'manage_woocommerce', $full );
	}

	/** R1: a refreshed access token is still ceilinged. */
	public function test_pin_ceiling_refreshed_access_token_still_refused(): void {
		$data = $this->pin_session( $this->admin );
		$this->sign_out();
		$request = $this->wp_rest_post_request( '/wcpos/v2/auth/refresh' );
		$request->set_body_params( array( 'refresh_token' => $data['refresh_token'] ) );
		$refreshed = $this->server->dispatch( $request );
		$this->assertSame( 200, $refreshed->get_status() );
		$this->assertNotSame( $data['access_token'], $refreshed->get_data()['access_token'] );

		$this->become( $refreshed->get_data()['access_token'], $this->admin->ID );

		$this->assertTrue( AuthService::instance()->token_is_pin() );
		$this->assert_refused( $this->create_user( 'afterrefresh' ) );
		$this->assertFalse( get_user_by( 'login', 'afterrefresh' ) );
	}

	/** R2: the refresh token and the registry entry both carry the mark. */
	public function test_pin_ceiling_refresh_token_and_registry_entry_marked(): void {
		$data = $this->pin_session( $this->admin );
		$auth = AuthService::instance();

		$refresh = $auth->validate_token( $data['refresh_token'], 'refresh' );

		$this->assertSame( 'pin', $refresh->amr );
		$this->assertSame( 'pin', $auth->sessions()->entry( $this->admin->ID, $refresh->jti )['auth'] );
	}

	/** F1: an access token re-signed without the claim is still ceilinged by the registry entry. */
	public function test_pin_ceiling_claim_stripped_still_ceilinged_from_registry(): void {
		$data   = $this->pin_session( $this->admin );
		$auth   = AuthService::instance();
		$access = $auth->validate_token( $data['access_token'], 'access' );
		unset( $access->amr );
		$forged = JWT::encode( json_decode( (string) wp_json_encode( $access ), true ), $auth->get_secret_key(), 'HS256' );
		$this->assertFalse( isset( $auth->validate_token( $forged, 'access' )->amr ) );

		$this->become( $forged, $this->admin->ID );

		$this->assertTrue( $auth->token_is_pin() );
		$this->assertFalse( current_user_can( 'manage_woocommerce_pos' ) );
		$this->assertFalse( current_user_can( 'create_users' ) );
	}

	/** F2: a registry entry without its mark is still ceilinged by the claim. */
	public function test_pin_ceiling_registry_mark_removed_still_ceilinged_from_claim(): void {
		$data = $this->pin_session( $this->admin );
		$auth = AuthService::instance();
		$jti  = $auth->validate_token( $data['refresh_token'], 'refresh' )->jti;
		$row  = get_user_meta( $this->admin->ID, Session_Registry::META_KEY, true );
		unset( $row[ $jti ]['auth'] );
		update_user_meta( $this->admin->ID, Session_Registry::META_KEY, $row );
		$this->assertArrayNotHasKey( 'auth', $auth->sessions()->entry( $this->admin->ID, $jti ) );

		$this->become( $data['access_token'], $this->admin->ID );

		$this->assertTrue( $auth->token_is_pin() );
		$this->assertFalse( current_user_can( 'manage_woocommerce_pos' ) );
		$this->assertFalse( current_user_can( 'create_users' ) );
	}

	/** S1: a shop manager's PIN session keeps the till rights and loses the admin ones. */
	public function test_pin_ceiling_shop_manager_keeps_till_rights_loses_admin(): void {
		$manager = self::factory()->user->create_and_get( array( 'role' => 'shop_manager' ) );
		$this->assertTrue( Cashier_Pin::set( $manager->ID, self::PIN, $this->admin->ID ) );

		$this->pin_session( $manager );

		$this->assertTrue( current_user_can( 'refund_woocommerce_pos_sales' ) );
		$this->assertTrue( current_user_can( 'view_others_woocommerce_pos_sales' ) );
		$this->assertTrue( current_user_can( 'manage_woocommerce_pos_closures' ) );
		$this->assertFalse( current_user_can( 'manage_woocommerce_pos' ) );
		$this->assertFalse( current_user_can( 'manage_woocommerce' ) );
	}

	/** S2: a store that widened the cashier role does not widen the ceiling. */
	public function test_pin_ceiling_widened_cashier_role_does_not_widen_ceiling(): void {
		get_role( 'cashier' )->add_cap( 'manage_woocommerce_pos' );
		$cashier = self::factory()->user->create_and_get( array( 'role' => 'cashier' ) );
		$this->assertTrue( Cashier_Pin::set( $cashier->ID, self::PIN, $this->admin->ID ) );

		$this->pin_session( $cashier );
		$this->assertFalse( current_user_can( 'manage_woocommerce_pos' ) );

		$this->password_session( $cashier );
		$this->assertTrue( current_user_can( 'manage_woocommerce_pos' ) );
	}

	/** S3: the PIN route reports the capped grants. */
	public function test_pin_ceiling_pin_route_capabilities_capped(): void {
		$data = $this->pin_session( $this->admin );

		$this->assertNotContains( 'manage_woocommerce_pos', $data['capabilities'] );
		$this->assertNotContains( 'manage_options', $data['capabilities'] );
		$this->assertContains( 'access_woocommerce_pos', $data['capabilities'] );
	}

	/** S4: a password session is not ceilinged. */
	public function test_pin_ceiling_password_session_inactive(): void {
		$this->password_session( $this->admin );

		$this->assertFalse( AuthService::instance()->token_is_pin() );
		$this->assertFalse( Pin_Session_Ceiling::active_for( $this->admin->ID ) );
		$this->assertTrue( current_user_can( 'manage_woocommerce_pos' ) );
	}

	/** S5: the next cookie request in the same process is not ceilinged. */
	public function test_pin_ceiling_flag_resets_for_next_cookie_request(): void {
		$this->pin_session( $this->admin );
		$this->assertFalse( current_user_can( 'manage_woocommerce_pos' ) );

		$this->sign_out();
		wp_set_current_user( $this->admin->ID );

		$this->assertFalse( AuthService::instance()->token_is_pin() );
		$this->assertTrue( current_user_can( 'manage_woocommerce_pos' ) );
		$this->assertTrue( current_user_can( 'manage_options' ) );
	}

	/** L1: a PIN refresh token lives at most 12 hours; a password one keeps 30 days. */
	public function test_pin_ceiling_refresh_lifetime_twelve_hours_password_thirty_days(): void {
		$auth = AuthService::instance();
		$pin  = $auth->validate_token( $this->pin_session( $this->admin )['refresh_token'], 'refresh' );
		$this->sign_out();
		$pair = $auth->generate_token_pair( $this->admin );
		$pwd  = $auth->validate_token( $pair['refresh_token'], 'refresh' );

		$this->assertLessThanOrEqual( self::TWELVE_HOURS, $pin->exp - $pin->iat );
		$this->assertGreaterThan( 0, $pin->exp - $pin->iat );
		$this->assertSame( 30 * DAY_IN_SECONDS, $pwd->exp - $pwd->iat );
	}

	/** L2: a store filter shorter than 12 hours shortens the PIN refresh too. */
	public function test_pin_ceiling_refresh_lifetime_follows_shorter_filter(): void {
		$hour = static function ( $expire, $issued_at ) {
			return $issued_at + HOUR_IN_SECONDS;
		};
		add_filter( 'wcpos_jwt_refresh_token_expire', $hour, 10, 2 );

		$refresh = AuthService::instance()->validate_token( $this->pin_session( $this->admin )['refresh_token'], 'refresh' );

		remove_filter( 'wcpos_jwt_refresh_token_expire', $hour, 10 );
		$this->assertSame( HOUR_IN_SECONDS, $refresh->exp - $refresh->iat );
	}

	/** L3: a PIN access token lives at most 30 minutes, minted or refreshed, whatever the expiry filter says; a password one follows the filter. */
	public function test_pin_ceiling_access_lifetime_capped_at_thirty_minutes(): void {
		$month = static function ( $expire, $issued_at ) {
			return $issued_at + 30 * DAY_IN_SECONDS;
		};
		add_filter( 'wcpos_jwt_access_token_expire', $month, 10, 2 );
		$auth = AuthService::instance();

		$data      = $this->pin_session( $this->admin );
		$pin       = $auth->validate_token( $data['access_token'], 'access' );
		$refreshed = $auth->refresh_access_token( $data['refresh_token'] );
		$this->sign_out();
		$pwd = $auth->validate_token( $auth->generate_token_pair( $this->admin )['access_token'], 'access' );

		remove_filter( 'wcpos_jwt_access_token_expire', $month, 10 );
		$this->assertSame( 'pin', $pin->amr ?? null );
		$this->assertLessThanOrEqual( 30 * MINUTE_IN_SECONDS, $pin->exp - $pin->iat );
		$this->assertSame( $pin->exp, (int) $data['expires_at'] );
		$this->assertIsArray( $refreshed );
		$again = $auth->validate_token( $refreshed['access_token'], 'access' );
		$this->assertLessThanOrEqual( 30 * MINUTE_IN_SECONDS, $again->exp - $again->iat );
		$this->assertSame( 30 * DAY_IN_SECONDS, $pwd->exp - $pwd->iat );
	}

	/** L4: a before-sign filter can neither unlink a PIN access token from its 12-hour session nor stretch it. */
	public function test_pin_ceiling_before_sign_filter_cannot_drop_refresh_jti(): void {
		$unlink = static function ( $payload ) {
			$payload = (array) $payload;
			unset( $payload['refresh_jti'] );
			$payload['exp'] = $payload['iat'] + 30 * DAY_IN_SECONDS;

			return $payload;
		};
		add_filter( 'wcpos_jwt_access_token_before_sign', $unlink );

		$data = $this->pin_session( $this->admin );

		remove_filter( 'wcpos_jwt_access_token_before_sign', $unlink );
		$auth   = AuthService::instance();
		$access = $auth->validate_token( $data['access_token'], 'access' );
		$this->assertSame( $auth->validate_token( $data['refresh_token'], 'refresh' )->jti, $access->refresh_jti ?? null );
		$this->assertLessThanOrEqual( 30 * MINUTE_IN_SECONDS, $access->exp - $access->iat );
	}

	/** L5: once its registry entry has run out, the refresh route refuses a PIN refresh token whose JWT is still valid. */
	public function test_pin_ceiling_refresh_route_refuses_expired_registry_entry(): void {
		$data = $this->pin_session( $this->admin );
		$auth = AuthService::instance();
		$jti  = $auth->validate_token( $data['refresh_token'], 'refresh' )->jti;
		$row  = get_user_meta( $this->admin->ID, Session_Registry::META_KEY, true );
		$row[ $jti ]['expires'] = time() - 1;
		update_user_meta( $this->admin->ID, Session_Registry::META_KEY, $row );
		$this->sign_out();
		$this->assertNotWPError( $auth->validate_token( $data['refresh_token'], 'refresh' ) );

		$request = $this->wp_rest_post_request( '/wcpos/v2/auth/refresh' );
		$request->set_body_params( array( 'refresh_token' => $data['refresh_token'] ) );
		$response = $this->server->dispatch( $request );

		$this->assertSame( 403, $response->get_status() );
		$this->assertSame( 'Refresh token has been revoked', $response->get_data()['error_description'] );
	}

	/** A1b: `edit_users` on one's own id is a self edit, refused under a PIN; on a customer it stands. */
	public function test_pin_ceiling_edit_users_on_self_refused(): void {
		$customer = self::factory()->user->create( array( 'role' => 'customer' ) );

		$this->pin_session( $this->admin );

		$this->assertFalse( current_user_can( 'edit_users', $this->admin->ID ) );
		$this->assertTrue( current_user_can( 'edit_users', $customer ) );
	}

	/** A1: no application password from a PIN session. */
	public function test_pin_ceiling_application_password_refused_for_pin_allowed_for_password(): void {
		add_filter( 'wp_is_application_passwords_available', '__return_true' );
		add_filter( 'wp_is_application_passwords_available_for_user', '__return_true' );

		$this->pin_session( $this->admin );
		$this->assert_refused( $this->post_params( '/wp/v2/users/me/application-passwords', array( 'name' => 'pin' ) ) );
		$this->assertSame( array(), WP_Application_Passwords::get_user_application_passwords( $this->admin->ID ) );

		$this->password_session( $this->admin );
		$this->assertSame( 201, $this->post_params( '/wp/v2/users/me/application-passwords', array( 'name' => 'password' ) )->get_status() );
	}

	/** A2: no change to one's own password or email. */
	public function test_pin_ceiling_self_password_and_email_refused(): void {
		$hash  = $this->fresh_user( $this->admin->ID )->user_pass;
		$email = $this->fresh_user( $this->admin->ID )->user_email;

		$this->pin_session( $this->admin );
		$this->assert_refused( $this->post_params( '/wp/v2/users/me', array( 'password' => 'attacker-chosen-1!' ) ) );
		$this->assert_refused( $this->post_params( '/wp/v2/users/me', array( 'email' => 'attacker@example.test' ) ) );

		$this->assertSame( $hash, $this->fresh_user( $this->admin->ID )->user_pass );
		$this->assertSame( $email, $this->fresh_user( $this->admin->ID )->user_email );
	}

	/** A3: no change to one's own password through wc/v3 customers. */
	public function test_pin_ceiling_self_password_through_wc_customers_refused(): void {
		$hash = $this->fresh_user( $this->admin->ID )->user_pass;

		$this->pin_session( $this->admin );
		$this->assert_refused( $this->put_params( '/wc/v3/customers/' . $this->admin->ID, array( 'password' => 'attacker-chosen-1!' ) ) );

		$this->assertSame( $hash, $this->fresh_user( $this->admin->ID )->user_pass );
	}

	/** A4: no change to another administrator's email. */
	public function test_pin_ceiling_other_admin_email_refused(): void {
		$email = $this->fresh_user( $this->other_admin->ID )->user_email;

		$this->pin_session( $this->admin );
		$this->assert_refused( $this->post_params( '/wp/v2/users/' . $this->other_admin->ID, array( 'email' => 'attacker@example.test' ) ) );

		$this->assertSame( $email, $this->fresh_user( $this->other_admin->ID )->user_email );
	}

	/** A5: a cashier's PIN session still edits a customer. */
	public function test_pin_ceiling_cashier_edits_customer_allowed(): void {
		$cashier  = self::factory()->user->create_and_get( array( 'role' => 'cashier' ) );
		$customer = self::factory()->user->create( array( 'role' => 'customer' ) );
		$this->assertTrue( Cashier_Pin::set( $cashier->ID, self::PIN, $this->admin->ID ) );

		$this->pin_session( $cashier );
		$response = $this->put_params( '/wc/v3/customers/' . $customer, array( 'first_name' => 'Walk-in' ) );

		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$this->assertSame( 'Walk-in', $this->fresh_user( $customer )->first_name );
	}

	/** P1: the /pos page mint path keeps the mark and the 12-hour cap. */
	public function test_pin_ceiling_web_frontend_mint_keeps_mark(): void {
		$this->pin_session( $this->admin );
		$auth = AuthService::instance();

		$data    = $auth->get_user_data( $this->admin, true );
		$refresh = $auth->validate_token( $data['refresh_token'], 'refresh' );

		$this->assertSame( 'pin', $refresh->amr ?? null );
		$this->assertLessThanOrEqual( self::TWELVE_HOURS, $refresh->exp - $refresh->iat );
		$this->assertNotContains( 'manage_woocommerce_pos', $data['capabilities'] );
	}

	/** P1a: a PIN token on the /pos page reuses its own session and its stored expiry; nothing new is recorded. */
	public function test_pin_ceiling_web_frontend_reuses_parent_session(): void {
		$auth   = AuthService::instance();
		$parent = $auth->validate_token( $this->pin_session( $this->admin )['refresh_token'], 'refresh' )->jti;
		$auth->authenticate_request();
		$expires = (int) $auth->sessions()->entry( $this->admin->ID, $parent )['expires'];
		$count   = \count( $auth->sessions()->entries( $this->admin->ID ) );

		$data    = $auth->get_user_data( $this->admin, true );
		$refresh = $auth->validate_token( $data['refresh_token'], 'refresh' );

		$this->assertSame( $parent, $refresh->jti );
		$this->assertSame( $expires, $refresh->exp );
		$this->assertSame( 'pin', $refresh->amr ?? null );
		$this->assertCount( $count, $auth->sessions()->entries( $this->admin->ID ) );
	}

	/** P1b: a parent with less left than the reuse minimum is still reused, never replaced by a new 12 hours. */
	public function test_pin_ceiling_web_frontend_short_parent_keeps_its_expiry(): void {
		$auth   = AuthService::instance();
		$parent = $auth->validate_token( $this->pin_session( $this->admin )['refresh_token'], 'refresh' )->jti;
		$short  = time() + 60;
		$row    = get_user_meta( $this->admin->ID, Session_Registry::META_KEY, true );
		$row[ $parent ]['expires'] = $short;
		update_user_meta( $this->admin->ID, Session_Registry::META_KEY, $row );
		$auth->authenticate_request();

		$data    = $auth->get_user_data( $this->admin, true );
		$refresh = $auth->validate_token( $data['refresh_token'], 'refresh' );

		$this->assertSame( $parent, $refresh->jti );
		$this->assertSame( $short, $refresh->exp );
		$this->assertSame( 'pin', $refresh->amr ?? null );
	}

	/** P1c: once the parent is revoked, the PIN token mints nothing. */
	public function test_pin_ceiling_web_frontend_revoked_parent_mints_nothing(): void {
		$auth   = AuthService::instance();
		$parent = $auth->validate_token( $this->pin_session( $this->admin )['refresh_token'], 'refresh' )->jti;
		$auth->authenticate_request();
		$this->assertTrue( $auth->token_is_pin() );
		$auth->sessions()->revoke( $this->admin->ID, $parent );
		$count = \count( $auth->sessions()->entries( $this->admin->ID ) );

		$this->assertSame( array(), $auth->get_user_data( $this->admin, true ) );
		$this->assertCount( $count, $auth->sessions()->entries( $this->admin->ID ) );
	}

	/** P1d: a live PIN-marked web-session cookie of another session is not the one reused. */
	public function test_pin_ceiling_web_frontend_ignores_other_pin_cookie(): void {
		$auth   = AuthService::instance();
		$other  = $auth->validate_token( $this->pin_session( $this->admin )['refresh_token'], 'refresh' )->jti;
		$parent = $auth->validate_token( $this->pin_session( $this->admin )['refresh_token'], 'refresh' )->jti;
		$this->assertNotSame( $other, $parent );
		$this->assertTrue( $auth->sessions()->is_live( $this->admin->ID, $other ) );
		$this->assertSame( 'pin', $auth->sessions()->entry( $this->admin->ID, $other )['auth'] );
		$_COOKIE['wcpos_web_session_jti'] = $other;
		$auth->authenticate_request();

		$refresh = $auth->validate_token( $auth->get_user_data( $this->admin, true )['refresh_token'], 'refresh' );

		$this->assertSame( $parent, $refresh->jti );
	}

	/** R3: a PIN bearer asking for another user's data gets that user's own fresh, unmarked session. */
	public function test_pin_ceiling_web_frontend_other_user_gets_own_unmarked_session(): void {
		// Arrange: A = $this->admin by PIN, B = $this->caller (the till cashier).
		$auth   = AuthService::instance();
		$parent = $auth->validate_token( $this->pin_session( $this->admin )['refresh_token'], 'refresh' )->jti;
		$auth->authenticate_request();
		unset( $_COOKIE['wcpos_web_session_jti'] );
		$entry = $auth->sessions()->entry( $this->admin->ID, $parent );

		// Act.
		$data = $auth->get_user_data( $this->caller, true );

		// Assert.
		$this->assertNotEmpty( $data );
		$refresh = $auth->validate_token( $data['refresh_token'], 'refresh' );
		$this->assertNotWPError( $refresh );
		$this->assertNotSame( $parent, $refresh->jti );
		$this->assertNotSame( 'pin', $refresh->amr ?? null );
		$this->assertNotSame( 'pin', $auth->sessions()->entry( $this->caller->ID, $refresh->jti )['auth'] ?? null );
		$this->assertTrue( $auth->sessions()->is_live( $this->admin->ID, $parent ) );
		$this->assertSame( $entry, $auth->sessions()->entry( $this->admin->ID, $parent ) );
	}

	/** P1c on the page: the /pos page of a PIN bearer whose parent is revoked renders no token. */
	public function test_pin_ceiling_pos_page_with_revoked_parent_renders_no_tokens(): void {
		// Arrange.
		$auth   = AuthService::instance();
		$parent = $auth->validate_token( $this->pin_session( $this->admin )['refresh_token'], 'refresh' )->jti;
		$auth->authenticate_request();
		$auth->sessions()->revoke( $this->admin->ID, $parent );
		$count = \count( $auth->sessions()->entries( $this->admin->ID ) );

		// Act.
		$output = $this->render_pos_page();

		// Assert.
		$this->assertStringContainsString( 'var initialProps = ', $output );
		$this->assertStringContainsString( '"wp_credentials":[]', $output );
		foreach ( array( 'access_token', 'refresh_token', 'eyJ' ) as $secret ) {
			$this->assertStringNotContainsString( $secret, $output );
		}
		$this->assertCount( $count, $auth->sessions()->entries( $this->admin->ID ) );
	}

	/** P2: the refresh reuse path keeps the mark and never extends the expiry. */
	public function test_pin_ceiling_refresh_reuse_keeps_mark_and_expiry(): void {
		$auth    = AuthService::instance();
		$jti     = $auth->validate_token( $this->pin_session( $this->admin )['refresh_token'], 'refresh' )->jti;
		$expires = (int) $auth->sessions()->entry( $this->admin->ID, $jti )['expires'];
		$issue   = new ReflectionMethod( AuthService::class, 'issue_refresh_token' );
		wcpos_tests_reflection_access( $issue );

		$token   = $issue->invoke( $auth, $this->admin, $jti, time() + 30 * DAY_IN_SECONDS );
		$reissue = $auth->validate_token( $token, 'refresh' );

		$this->assertSame( 'pin', $reissue->amr ?? null );
		$this->assertLessThanOrEqual( $expires, $reissue->exp );
	}

	/** P3: a before-sign filter cannot drop the mark. */
	public function test_pin_ceiling_before_sign_filter_cannot_drop_mark(): void {
		$strip = static function ( $payload ) {
			$payload = (array) $payload;
			unset( $payload['amr'] );

			return $payload;
		};
		add_filter( 'wcpos_jwt_refresh_token_before_sign', $strip );
		add_filter( 'wcpos_jwt_access_token_before_sign', $strip );

		$data = $this->pin_session( $this->admin );

		remove_filter( 'wcpos_jwt_refresh_token_before_sign', $strip );
		remove_filter( 'wcpos_jwt_access_token_before_sign', $strip );
		$auth = AuthService::instance();
		$this->assertSame( 'pin', $auth->validate_token( $data['refresh_token'], 'refresh' )->amr ?? null );
		$this->assertSame( 'pin', $auth->validate_token( $data['access_token'], 'access' )->amr ?? null );
	}

	/** U1: the uncapped check is for that one call only. */
	public function test_pin_ceiling_uncapped_check_applies_to_one_call_only(): void {
		$this->pin_session( $this->admin );

		$this->assertFalse( current_user_can( 'manage_woocommerce_pos' ) );
		$this->assertTrue( Pin_Session_Ceiling::current_user_can_uncapped( 'manage_woocommerce_pos' ) );
		$this->assertFalse( current_user_can( 'manage_woocommerce_pos' ) );
		$this->assert_refused( $this->post_json( '/wcpos/v2/settings/general', array( 'decimal_qty' => true ) ) );
	}

	/** U2: a check that throws still restores the ceiling. */
	public function test_pin_ceiling_uncapped_check_that_throws_restores_ceiling(): void {
		$this->pin_session( $this->admin );
		$throw = static function () {
			throw new RuntimeException( 'inner check failed' );
		};
		add_filter( 'user_has_cap', $throw, 5 );

		try {
			Pin_Session_Ceiling::current_user_can_uncapped( 'manage_woocommerce_pos' );
			$this->fail( 'The inner check should have thrown.' );
		} catch ( RuntimeException $e ) {
			$this->assertSame( 'inner check failed', $e->getMessage() );
		}
		remove_filter( 'user_has_cap', $throw, 5 );

		$this->assertTrue( Pin_Session_Ceiling::active_for( $this->admin->ID ) );
		$this->assertFalse( current_user_can( 'manage_woocommerce_pos' ) );
	}

	/**
	 * Sign in by PIN through the real route as the till cashier, then authenticate as the
	 * returned access token.
	 *
	 * @param WP_User $target User whose PIN is typed.
	 *
	 * @return array The route's response data.
	 */
	private function pin_session( WP_User $target ): array {
		$token = AuthService::instance()->generate_access_token( $this->caller );
		$this->assertIsString( $token );
		$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $token;
		$this->reauthenticate();
		$request = $this->wp_rest_post_request( '/wcpos/v2/auth/pin' );
		$request->set_body_params(
			array(
				'user_id' => $target->ID,
				'pin'     => self::PIN,
			)
		);
		$response = $this->server->dispatch( $request );
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$data = $response->get_data();
		$this->become( $data['access_token'], $target->ID );
		$this->assertTrue( AuthService::instance()->token_is_pin() );

		return $data;
	}

	/**
	 * Sign in with a password-minted pair and authenticate as its access token.
	 *
	 * @param WP_User $user User.
	 *
	 * @return array The token pair.
	 */
	private function password_session( WP_User $user ): array {
		$this->sign_out();
		$pair = AuthService::instance()->generate_token_pair( $user );
		$this->assertIsArray( $pair );
		$this->become( $pair['access_token'], $user->ID );
		$this->assertFalse( AuthService::instance()->token_is_pin() );

		return $pair;
	}

	/**
	 * Authenticate the next checks as a bearer token.
	 *
	 * @param string $access_token Access token.
	 * @param int    $user_id      Expected user.
	 */
	private function become( string $access_token, int $user_id ): void {
		$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $access_token; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		$this->reauthenticate();
		$this->assertSame( $user_id, get_current_user_id() );
	}

	/**
	 * Render the real /pos page for the current user up to the end of its footer; the template
	 * ends in exit, so a footer callback after the inline props stops it.
	 *
	 * @return string The rendered output.
	 */
	private function render_pos_page(): string {
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Preserve the exact test environment for cleanup.
		$https            = $_SERVER['HTTPS'] ?? null;
		$_SERVER['HTTPS'] = 'on';
		$stop             = static function () {
			throw new RuntimeException( 'wcpos_footer reached' );
		};
		add_action( 'wcpos_footer', $stop, 99 );
		$level = ob_get_level();
		ob_start();

		try {
			( new Frontend() )->get_template();
		} catch ( RuntimeException $e ) {
			$this->assertSame( 'wcpos_footer reached', $e->getMessage() );
		} finally {
			while ( ob_get_level() > $level + 1 ) {
				ob_end_flush();
			}
			$output = (string) ob_get_clean();
			remove_action( 'wcpos_footer', $stop, 99 );
			wp_set_current_user( 0 );
			if ( null === $https ) {
				unset( $_SERVER['HTTPS'] );
			} else {
				$_SERVER['HTTPS'] = $https;
			}
		}

		return $output;
	}

	/** A new request with no credentials. */
	private function sign_out(): void {
		unset( $_SERVER['HTTP_AUTHORIZATION'] );
		$this->reauthenticate();
	}

	/** Run token authentication again, as a new request does. */
	private function reauthenticate(): void {
		global $current_user;
		$current_user = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Re-run token auth for this request.
		wp_get_current_user();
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
	 * POST body params.
	 *
	 * @param string $path   Route.
	 * @param array  $params Params.
	 */
	private function post_params( string $path, array $params ): WP_REST_Response {
		$request = new WP_REST_Request( 'POST', $path );
		$request->set_body_params( $params );

		return $this->server->dispatch( $request );
	}

	/**
	 * PUT body params.
	 *
	 * @param string $path   Route.
	 * @param array  $params Params.
	 */
	private function put_params( string $path, array $params ): WP_REST_Response {
		$request = new WP_REST_Request( 'PUT', $path );
		$request->set_body_params( $params );

		return $this->server->dispatch( $request );
	}

	/**
	 * DELETE a session.
	 *
	 * @param string $path    Route.
	 * @param int    $user_id Session owner.
	 */
	private function delete_session( string $path, int $user_id ): WP_REST_Response {
		$request = new WP_REST_Request( 'DELETE', $path );
		$request->set_header( 'X-WCPOS', '1' );
		$request->set_query_params( array( 'user_id' => $user_id ) );

		return $this->server->dispatch( $request );
	}

	/**
	 * Create a user through wp/v2.
	 *
	 * @param string $login Login.
	 */
	private function create_user( string $login ): WP_REST_Response {
		return $this->post_params(
			'/wp/v2/users',
			array(
				'username' => $login,
				'email'    => $login . '@example.test',
				'password' => 'chosen-Password-1!',
			)
		);
	}

	/**
	 * The cashier record's capabilities.
	 *
	 * @param int $user_id Cashier.
	 *
	 * @return string[]
	 */
	private function cashier_capabilities( int $user_id ): array {
		$response = $this->server->dispatch( $this->wp_rest_get_request( '/wcpos/v2/cashier/' . $user_id ) );
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );

		return $response->get_data()['capabilities'];
	}

	/**
	 * A user read past the object cache.
	 *
	 * @param int $user_id User.
	 */
	private function fresh_user( int $user_id ): WP_User {
		clean_user_cache( $user_id );

		return get_user_by( 'id', $user_id );
	}

	/** Remove lockout rows and locks, committed so no other test inherits a count. */
	private function clear_lockout_rows(): void {
		global $wpdb;
		$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '%wcpos\_auth\_%'" );
		$wpdb->query( 'COMMIT' );
	}
}
