<?php
/**
 * WP Admin profile PIN field tests.
 *
 * @package WCPOS\WooCommercePOS\Tests\Admin
 */

namespace WCPOS\WooCommercePOS\Tests\Admin;

use WCPOS\WooCommercePOS\Activator;
use WCPOS\WooCommercePOS\Admin;
use WCPOS\WooCommercePOS\Admin\User_Profile_Pin;
use WCPOS\WooCommercePOS\Services\Cashier_Pin;
use WP_Error;
use WP_Screen;
use WP_UnitTestCase;
use WP_User;

/**
 * Drives the profile field through the WordPress hooks it is registered on.
 *
 * @covers \WCPOS\WooCommercePOS\Admin\User_Profile_Pin
 */
class Test_User_Profile_Pin extends WP_UnitTestCase {
	/**
	 * Administrator.
	 *
	 * @var int
	 */
	private $admin;

	/**
	 * Cashier whose PIN is set.
	 *
	 * @var int
	 */
	private $cashier;

	/** Create the users and register the field. */
	public function setUp(): void {
		parent::setUp();
		Cashier_Pin::set_released_for_tests( true );
		( new Activator() )->single_activate( false );
		$this->admin   = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$this->cashier = self::factory()->user->create( array( 'role' => 'cashier' ) );
		new User_Profile_Pin();
	}

	/** Clear posted fields and in-memory role state. */
	public function tearDown(): void {
		unset( $_POST['wcpos_pin'], $_POST['wcpos_pin_remove'], $_POST['email'] );
		wp_set_current_user( 0 );
		unset( $GLOBALS['wp_user_roles'] );
		global $wp_roles;
		$wp_roles = new \WP_Roles(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restore role state after activation.
		Cashier_Pin::set_released_for_tests( null );
		parent::tearDown();
	}

	/** The field is wired only on the profile and user-edit screens. */
	public function test_profile_pin_is_registered_on_the_profile_screens_only(): void {
		remove_all_actions( 'show_user_profile' );
		remove_all_actions( 'edit_user_profile' );

		( new Admin() )->current_screen( WP_Screen::get( 'edit-post' ) );
		$this->assertFalse( has_action( 'show_user_profile' ) );

		( new Admin() )->current_screen( WP_Screen::get( 'profile' ) );
		$this->assertTrue( has_action( 'show_user_profile' ) );

		remove_all_actions( 'edit_user_profile' );
		( new Admin() )->current_screen( WP_Screen::get( 'user-edit' ) );
		$this->assertTrue( has_action( 'edit_user_profile' ) );
	}

	/** An administrator sets a cashier's PIN through the save handler. */
	public function test_profile_pin_admin_sets_cashier_pin(): void {
		$errors = $this->save_as( $this->admin, $this->cashier, array( 'wcpos_pin' => '4821' ) );

		$this->assertFalse( $errors->has_errors() );
		$this->assertTrue( Cashier_Pin::verify( $this->cashier, '4821' ) );
	}

	/** A shop manager, and a cashier holding edit_users, cannot set a PIN (desk condition 1). */
	public function test_profile_pin_shop_manager_and_cashier_are_refused(): void {
		$manager     = self::factory()->user->create( array( 'role' => 'shop_manager' ) );
		$other       = self::factory()->user->create( array( 'role' => 'cashier' ) );
		$this->assertTrue( user_can( $this->cashier, 'edit_users' ), 'The cashier role holds edit_users.' );

		$this->save_as( $manager, $this->cashier, array( 'wcpos_pin' => '1111' ) );
		$this->save_as( $other, $this->cashier, array( 'wcpos_pin' => '2222' ) );
		$this->save_as( $this->cashier, $this->cashier, array( 'wcpos_pin' => '3333' ) );

		$this->assertFalse( metadata_exists( 'user', $this->cashier, Cashier_Pin::META_KEY ) );
	}

	/** Refused viewers cannot clear an existing PIN either. */
	public function test_profile_pin_refused_viewer_cannot_clear(): void {
		Cashier_Pin::set( $this->cashier, '4821', $this->admin );

		$this->save_as( $this->cashier, $this->cashier, array( 'wcpos_pin_remove' => '1' ) );

		$this->assertTrue( Cashier_Pin::verify( $this->cashier, '4821' ) );
	}

	/** Blank input leaves the PIN unchanged. */
	public function test_profile_pin_blank_input_leaves_pin_unchanged(): void {
		Cashier_Pin::set( $this->cashier, '4821', $this->admin );
		$token = Cashier_Pin::state_token( $this->cashier );

		$errors = $this->save_as( $this->admin, $this->cashier, array( 'wcpos_pin' => '' ) );

		$this->assertFalse( $errors->has_errors() );
		$this->assertSame( $token, Cashier_Pin::state_token( $this->cashier ) );
		$this->assertTrue( Cashier_Pin::verify( $this->cashier, '4821' ) );
	}

	/** Ticking "Remove PIN" clears it. */
	public function test_profile_pin_remove_checkbox_clears_pin(): void {
		Cashier_Pin::set( $this->cashier, '4821', $this->admin );

		$this->save_as(
			$this->admin,
			$this->cashier,
			array(
				'wcpos_pin'        => '',
				'wcpos_pin_remove' => '1',
			)
		);

		$this->assertFalse( Cashier_Pin::has_pin( $this->cashier ) );
	}

	/** An invalid value adds the error and writes nothing. */
	public function test_profile_pin_invalid_value_errors_and_writes_nothing(): void {
		Cashier_Pin::set( $this->cashier, '4821', $this->admin );
		$token = Cashier_Pin::state_token( $this->cashier );

		foreach ( array( '12a4', '123', '1234567', ' 1234' ) as $bad ) {
			$errors = $this->save_as( $this->admin, $this->cashier, array( 'wcpos_pin' => $bad ) );

			$this->assertSame( array( 'The PIN must be 4 to 6 digits.' ), $errors->get_error_messages(), $bad );
		}
		$this->assertSame( $token, Cashier_Pin::state_token( $this->cashier ) );
		$this->assertTrue( Cashier_Pin::verify( $this->cashier, '4821' ) );
	}

	/** The field renders for a POS user and never for a target without POS access. */
	public function test_profile_pin_field_renders_only_for_pos_targets(): void {
		$customer = self::factory()->user->create( array( 'role' => 'customer' ) );
		Cashier_Pin::set( $this->cashier, '4821', $this->admin );
		wp_set_current_user( $this->admin );

		$cashier_html  = $this->render( 'edit_user_profile', $this->cashier );
		$customer_html = $this->render( 'edit_user_profile', $customer );

		$this->assertSame( '', $customer_html );
		$this->assertStringContainsString( 'WCPOS cashier PIN', $cashier_html );
		$this->assertStringContainsString( 'type="password"', $cashier_html );
		$this->assertStringContainsString( 'autocomplete="new-password"', $cashier_html );
		$this->assertStringContainsString( 'A PIN is set (since', $cashier_html );
		$this->assertStringContainsString( 'name="wcpos_pin_remove"', $cashier_html );
		$this->assertStringNotContainsString( '4821', $cashier_html );
		$this->assertStringNotContainsString( Cashier_Pin::verifier( $this->cashier )['salt'], $cashier_html );
	}

	/** Even an administrator sees no PIN field while Cashier PINs are unreleased. */
	public function test_profile_pin_field_hidden_while_pins_unreleased(): void {
		Cashier_Pin::set_released_for_tests( false );
		wp_set_current_user( $this->admin );

		$cashier_html = $this->render( 'edit_user_profile', $this->cashier );

		$this->assertSame( '', $cashier_html );
	}

	/** A viewer who fails the gate sees no field. */
	public function test_profile_pin_field_hidden_from_refused_viewer(): void {
		wp_set_current_user( $this->cashier );

		$this->assertSame( '', $this->render( 'show_user_profile', $this->cashier ) );
	}

	/**
	 * Run the profile save as WordPress does: the update hook, then edit_user()'s error hook.
	 *
	 * @param int   $actor  Signed-in user.
	 * @param int   $target User being saved.
	 * @param array $post   Posted fields.
	 */
	private function save_as( int $actor, int $target, array $post ): WP_Error {
		unset( $_POST['wcpos_pin'], $_POST['wcpos_pin_remove'], $_POST['email'] );
		foreach ( $post as $key => $value ) {
			$_POST[ $key ] = $value;
		}
		wp_set_current_user( $actor );
		if ( $actor === $target ) {
			// The profile form always posts the email; core's personal_options_update callback reads it.
			$_POST['email'] = get_userdata( $actor )->user_email;
		}

		do_action( $actor === $target ? 'personal_options_update' : 'edit_user_profile_update', $target ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Exercise WordPress's hooks.
		$errors = new WP_Error();
		$user   = (object) array( 'ID' => $target );
		do_action_ref_array( 'user_profile_update_errors', array( &$errors, true, &$user ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Exercise WordPress's hooks.

		return $errors;
	}

	/**
	 * Capture the profile section output.
	 *
	 * @param string $hook   show_user_profile or edit_user_profile.
	 * @param int    $target User being viewed.
	 */
	private function render( string $hook, int $target ): string {
		ob_start();
		do_action( $hook, new WP_User( $target ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Exercise WordPress's hooks.
		return (string) ob_get_clean();
	}
}
