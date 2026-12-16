<?php
/**
 * Permissions stamp response and change-detection tests.
 *
 * @package WCPOS\WooCommercePOS\Tests\Services
 */

namespace WCPOS\WooCommercePOS\Tests\Services;

use WCPOS\WooCommercePOS\Activator;
use WCPOS\WooCommercePOS\Rest_Cors;
use WCPOS\WooCommercePOS\Services\Cashier;
use WCPOS\WooCommercePOS\Services\Cashier_Pin;
use WCPOS\WooCommercePOS\Services\Permissions_Stamp;
use WCPOS\WooCommercePOS\Services\Settings\Access_Section;
use WCPOS\WooCommercePOS\Tests\API\WCPOS_REST_Unit_Test_Case;
use WP_User;

/** Permissions stamp contracts. */
class Test_Permissions_Stamp extends WCPOS_REST_Unit_Test_Case {
	/**
	 * Original store currency.
	 *
	 * @var string
	 */
	private $currency;

	/** Start with the default cashier grants. */
	public function setUp(): void {
		parent::setUp();
		$this->currency = get_option( 'woocommerce_currency' );
		( new Activator() )->single_activate( false );
	}

	/** Restore the store setting and in-memory role state. */
	public function tearDown(): void {
		Cashier_Pin::set_released_for_tests( null );
		update_option( 'woocommerce_currency', $this->currency );
		delete_option( 'woocommerce_pos_settings_checkout' );
		remove_role( 'wcpos_test_deny_role' );
		wp_set_current_user( 0 );
		unset( $GLOBALS['wp_user_roles'] );
		global $wp_roles;
		$wp_roles = new \WP_Roles(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restore role state after capability tests.
		parent::tearDown();
	}

	/** Signed-in successful responses expose the current user's stamp. */
	public function test_wcpos_v2_response_for_signed_in_user_carries_the_stamp(): void {
		$response = $this->server->dispatch( $this->wp_rest_get_request( '/wcpos/v2/status' ) );
		$headers  = $response->get_headers();

		$this->assertSame( 200, $response->get_status() );
		$this->assertMatchesRegularExpression( '/^[0-9a-f]{16}$/', $headers[ Permissions_Stamp::HEADER ] );
		$this->assertSame( Permissions_Stamp::for_user( wp_get_current_user() ), $headers[ Permissions_Stamp::HEADER ] );
		$this->assertContains( 'X-WCPOS-Permissions', Rest_Cors::EXPOSE_HEADERS );
	}

	/** Opted-in response bodies mirror the same stamp. */
	public function test_enveloped_response_mirrors_the_stamp(): void {
		$request = $this->wp_rest_get_request( '/wcpos/v2/status' );
		$request->set_param( '_wcpos_envelope', '1' );

		$response = $this->server->dispatch( $request );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( $response->get_headers()[ Permissions_Stamp::HEADER ], $response->get_data()['_wcpos']['permissions'] );
	}

	/** Identical inputs produce the same stamp. */
	public function test_stamp_is_stable_when_nothing_changes(): void {
		$user = new WP_User( self::factory()->user->create( array( 'role' => 'cashier' ) ) );

		$this->assertSame( Permissions_Stamp::for_user( $user ), Permissions_Stamp::for_user( $user ) );
	}

	/** Removing a role grant changes the stamp after reloading the user. */
	public function test_stamp_changes_when_a_role_capability_is_removed(): void {
		$user   = new WP_User( self::factory()->user->create( array( 'role' => 'cashier' ) ) );
		$before = Permissions_Stamp::for_user( $user );

		get_role( 'cashier' )->remove_cap( 'edit_products' );
		$user = new WP_User( $user->ID );

		$this->assertNotSame( $before, Permissions_Stamp::for_user( $user ) );
	}

	/** The effective permissions include a second role's explicit denial. */
	public function test_stamp_changes_when_a_second_role_denies_a_capability(): void {
		$user   = new WP_User( self::factory()->user->create( array( 'role' => 'cashier' ) ) );
		$before = Permissions_Stamp::for_user( $user );

		add_role( 'wcpos_test_deny_role', 'Test deny role', array( 'edit_products' => false ) );
		$user->add_role( 'wcpos_test_deny_role' );

		$this->assertNotSame( $before, Permissions_Stamp::for_user( $user ) );
	}

	/** A fresh accessible store reflects changed WooCommerce settings. */
	public function test_stamp_changes_when_a_store_setting_changes(): void {
		$user   = new WP_User( self::factory()->user->create( array( 'role' => 'cashier' ) ) );
		$before = Permissions_Stamp::for_user( $user );

		update_option( 'woocommerce_currency', 'USD' === $this->currency ? 'EUR' : 'USD' );

		$this->assertNotSame( $before, Permissions_Stamp::for_user( $user ) );
	}

	/** A fresh accessible store reflects a changed till lock. */
	public function test_stamp_changes_when_a_till_lock_changes(): void {
		$user   = new WP_User( self::factory()->user->create( array( 'role' => 'cashier' ) ) );
		$before = Permissions_Stamp::for_user( $user );

		update_option( 'woocommerce_pos_settings_checkout', array( 'till_locks' => array( 'tax_display' => true ) ) );

		$this->assertNotSame( $before, Permissions_Stamp::for_user( $user ) );
	}

	/** A fresh accessible store reflects changed quick discounts. */
	public function test_stamp_changes_when_the_quick_discounts_change(): void {
		$user   = new WP_User( self::factory()->user->create( array( 'role' => 'cashier' ) ) );
		$before = Permissions_Stamp::for_user( $user );

		update_option( 'woocommerce_pos_settings_checkout', array( 'till_quick_discounts' => array( 25 ) ) );

		$this->assertNotSame( $before, Permissions_Stamp::for_user( $user ) );
	}

	/** Setting, changing and clearing the signed-in user's PIN each move their stamp. */
	public function test_stamp_changes_when_the_users_pin_is_set_changed_or_cleared(): void {
		$user  = new WP_User( self::factory()->user->create( array( 'role' => 'cashier' ) ) );
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $user->ID );
		$stamps = array( Permissions_Stamp::for_user( $user ) );

		Cashier_Pin::set( $user->ID, '4821', $admin );
		$stamps[] = Permissions_Stamp::for_user( $user );
		Cashier_Pin::set( $user->ID, '4821', $admin );
		$stamps[] = Permissions_Stamp::for_user( $user );
		Cashier_Pin::clear( $user->ID, $admin );
		$stamps[] = Permissions_Stamp::for_user( $user );

		$this->assertNotSame( $stamps[0], $stamps[1], 'Setting a PIN moves the stamp.' );
		$this->assertNotSame( $stamps[1], $stamps[2], 'Changing the PIN moves the stamp.' );
		$this->assertNotSame( $stamps[2], $stamps[3], 'Clearing the PIN moves the stamp.' );
		$this->assertSame( $stamps[0], $stamps[3], 'A cleared PIN is the same state as never having one.' );
	}

	/** A PIN turned off by wrong attempts, and turned back on, each move the stamp (#2998). */
	public function test_stamp_changes_when_the_pin_is_disabled_and_reset(): void {
		$user  = new WP_User( self::factory()->user->create( array( 'role' => 'cashier' ) ) );
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		Cashier_Pin::set( $user->ID, '4821', $admin );
		$stamps = array( Permissions_Stamp::for_user( $user ) );

		for ( $i = 0; $i < Cashier_Pin::MAX_CONSECUTIVE_FAILURES; $i++ ) {
			Cashier_Pin::record_failure( $user->ID );
		}
		$stamps[] = Permissions_Stamp::for_user( $user );
		Cashier_Pin::reset_failures( $user->ID );
		$stamps[] = Permissions_Stamp::for_user( $user );

		$this->assertNotSame( $stamps[0], $stamps[1], 'Turning the PIN off moves the stamp.' );
		$this->assertNotSame( $stamps[1], $stamps[2], 'Turning it back on moves the stamp.' );
	}

	/** Another user's PIN change leaves the signed-in user's stamp alone. */
	public function test_stamp_unchanged_when_another_users_pin_changes(): void {
		$user   = new WP_User( self::factory()->user->create( array( 'role' => 'cashier' ) ) );
		$other  = self::factory()->user->create( array( 'role' => 'cashier' ) );
		$admin  = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$before = Permissions_Stamp::for_user( $user );

		Cashier_Pin::set( $other, '4821', $admin );
		Cashier_Pin::clear( $other, $admin );
		Cashier_Pin::set( $other, '1357', $admin );

		$this->assertSame( $before, Permissions_Stamp::for_user( $user ) );
	}

	/** A fresh accessible store reflects Cashier PINs switched on, then off again. */
	public function test_permissions_stamp_moves_when_cashier_pins_toggled(): void {
		Cashier_Pin::set_released_for_tests( true );
		$user   = new WP_User( self::factory()->user->create( array( 'role' => 'cashier' ) ) );
		$before = Permissions_Stamp::for_user( $user );

		update_option( 'woocommerce_pos_settings_checkout', array( 'till_cashier_pins' => true ) );
		$on = Permissions_Stamp::for_user( $user );
		$this->assertNotSame( $before, $on );

		update_option( 'woocommerce_pos_settings_checkout', array( 'till_cashier_pins' => false ) );
		$this->assertSame( $before, Permissions_Stamp::for_user( $user ) );

		update_option( 'woocommerce_pos_settings_checkout', array( 'till_lock_after' => '5' ) );
		$this->assertNotSame( $before, Permissions_Stamp::for_user( $user ) );
	}

	/**
	 * With nothing saved, the store data the stamp hashes is the data hashed
	 * before roadmap#634 plus `cashier_pins` false and `lock_after` never, and
	 * nothing else new; the stamp is that data hashed the same way.
	 */
	public function test_permissions_stamp_flag_off_adds_only_the_two_default_props(): void {
		$user = new WP_User( self::factory()->user->create( array( 'role' => 'cashier' ) ) );
		// The store keys the stamp hashed at origin/next 7f185cf2, before this change.
		$keys_before = array( 'id', 'name', 'locale', 'timezone', 'store_address', 'store_address_2', 'store_city', 'store_postcode', 'store_state', 'store_country', 'default_customer_address', 'calc_taxes', 'enable_coupons', 'calc_discounts_sequentially', 'currency', 'currency_pos', 'price_thousand_sep', 'price_decimal_sep', 'price_num_decimals', 'prevent_overselling', 'decimal_qty', 'prices_include_tax', 'tax_based_on', 'tax_address', 'shipping_tax_class', 'tax_round_at_subtotal', 'tax_display_shop', 'tax_display_cart', 'price_display_suffix', 'tax_total_display', 'default_customer', 'default_customer_is_cashier', 'register_sessions', 'variance_threshold', 'expected_close_time', 'auto_show_receipt', 'auto_print_receipt', 'quick_discounts', 'till_locks', 'tracking_consent', 'url', 'phone', 'email', 'opening_hours', 'opening_hours_notes', 'personal_notes', 'policies_and_conditions', 'footer_imprint', 'tax_ids', 'meta_data' );

		$stores = array();
		foreach ( Cashier::instance()->get_accessible_stores( $user ) as $store ) {
			$data = $store->get_settings_fingerprint_data();
			$this->assertFalse( $data['cashier_pins'] );
			$this->assertSame( 'never', $data['lock_after'] );

			$before = $data;
			unset( $before['cashier_pins'], $before['lock_after'] );
			$this->assertSame( $keys_before, array_keys( $before ) );

			$stores[] = $data;
		}
		$this->assertNotEmpty( $stores );

		$parts = array(
			'capabilities' => Access_Section::effective_capabilities( $user ),
			'stores'       => $stores,
			'pin'          => Cashier_Pin::state_token( $user->ID ),
		);
		$this->assertSame( substr( hash( 'sha256', wp_json_encode( $parts ) ), 0, 16 ), Permissions_Stamp::for_user( $user ) );
	}

	/** Error responses carry no permissions stamp. */
	public function test_error_response_carries_no_stamp(): void {
		$response = $this->server->dispatch( $this->wp_rest_get_request( '/wcpos/v2/no-such-route' ) );

		$this->assertSame( 404, $response->get_status() );
		$this->assertArrayNotHasKey( Permissions_Stamp::HEADER, $response->get_headers() );
	}

	/** Signed-out requests carry no permissions stamp. */
	public function test_signed_out_response_carries_no_stamp(): void {
		wp_set_current_user( 0 );

		$response = $this->server->dispatch( $this->wp_rest_get_request( '/wcpos/v2/ping' ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertArrayNotHasKey( Permissions_Stamp::HEADER, $response->get_headers() );
	}
}
