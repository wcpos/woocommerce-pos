<?php
/**
 * Tests for the Checkout Settings Section.
 *
 * @package WCPOS\WooCommercePOS\Tests\Services\Settings
 */

namespace WCPOS\WooCommercePOS\Tests\Services\Settings;

use WCPOS\WooCommercePOS\Services\Cashier_Pin;
use WCPOS\WooCommercePOS\Services\Settings;
use WCPOS\WooCommercePOS\Services\Settings\Checkout_Section;
use WP_UnitTestCase;

/**
 * Test_Checkout_Section class.
 *
 * @internal
 *
 * @coversNothing
 */
class Test_Checkout_Section extends WP_UnitTestCase {
	/**
	 * Clean options between tests.
	 */
	public function tearDown(): void {
		Cashier_Pin::set_released_for_tests( null );
		delete_option( 'woocommerce_pos_settings_checkout' );
		delete_option( 'woocommerce_pos_settings_payment_gateways' );
		parent::tearDown();
	}

	/**
	 * Legacy boolean email settings migrate to the array format, preserving
	 * the boolean as the enabled flag — in memory only.
	 */
	public function test_legacy_boolean_emails_migrate_in_memory(): void {
		update_option(
			'woocommerce_pos_settings_checkout',
			array(
				'admin_emails'    => false,
				'customer_emails' => true,
			)
		);

		$section  = new Checkout_Section();
		$settings = $section->read();

		$this->assertIsArray( $settings['admin_emails'] );
		$this->assertFalse( $settings['admin_emails']['enabled'] );
		$this->assertTrue( $settings['admin_emails']['new_order'] );
		$this->assertIsArray( $settings['customer_emails'] );
		$this->assertTrue( $settings['customer_emails']['enabled'] );

		// Pure read: stored value still the legacy booleans.
		$stored = get_option( 'woocommerce_pos_settings_checkout' );
		$this->assertFalse( $stored['admin_emails'] );
	}

	/**
	 * The legacy global order_status key is stripped on save once the seed
	 * is reflected in the payment_gateways option (write-path convergence;
	 * reads stay pure).
	 */
	public function test_save_strips_legacy_order_status_when_seed_reflected(): void {
		update_option(
			'woocommerce_pos_settings_payment_gateways',
			array( 'gateways' => array( 'pos_cash' => array( 'order_status' => 'wc-processing' ) ) )
		);

		$section = new Checkout_Section();
		$section->write(
			array(
				'order_status' => 'wc-processing',
				'receipt_default_mode' => 'live',
			)
		);

		$stored = get_option( 'woocommerce_pos_settings_checkout' );
		$this->assertArrayNotHasKey( 'order_status', $stored );
		$this->assertEquals( 'live', $stored['receipt_default_mode'] );
	}

	/**
	 * The legacy seed is preserved while the payment_gateways option has no
	 * per-gateway statuses yet — stripping it then would revert gateway
	 * statuses to defaults on pre-1.9 sites once gateway reads are pure.
	 */
	public function test_save_preserves_order_status_until_seed_reflected(): void {
		delete_option( 'woocommerce_pos_settings_payment_gateways' );

		$section = new Checkout_Section();
		$section->write(
			array(
				'order_status' => 'wc-processing',
				'receipt_default_mode' => 'live',
			)
		);

		$stored = get_option( 'woocommerce_pos_settings_checkout' );
		$this->assertEquals( 'wc-processing', $stored['order_status'] );
	}

	/**
	 * Defaults fill missing keys.
	 */
	public function test_defaults_fill_missing_keys(): void {
		$section  = new Checkout_Section();
		$settings = $section->read();

		$this->assertEquals( 'fiscal', $settings['receipt_default_mode'] );
		$this->assertContains( 'admin-bar', $settings['dequeue_script_handles'] );
		$this->assertFalse( $settings['prevent_overselling'] );
		$this->assertFalse( $settings['disable_wp_head'] );
	}

	/**
	 * Boolean checkout settings are normalized before persistence.
	 */
	public function test_prevent_overselling_is_sanitized_as_boolean(): void {
		$section = new Checkout_Section();
		$section->write( array( 'prevent_overselling' => 'false' ) );

		$stored = get_option( 'woocommerce_pos_settings_checkout' );
		$this->assertFalse( $stored['prevent_overselling'] );
	}

	/**
	 * The REST argument accepts booleans only.
	 */
	public function test_prevent_overselling_rest_validation_requires_boolean(): void {
		$args     = ( new Checkout_Section() )->endpoint_args();
		$validate = $args['prevent_overselling']['validate_callback'];

		$this->assertTrue( $validate( true, null, 'prevent_overselling' ) );
		$this->assertTrue( $validate( false, null, 'prevent_overselling' ) );
		$this->assertFalse( $validate( 'false', null, 'prevent_overselling' ) );
	}

	/**
	 * A site with no saved value reads the app's bundled till defaults with every lock open.
	 */
	public function test_till_settings_no_saved_value_reads_defaults(): void {
		$settings = ( new Checkout_Section() )->read();

		$this->assertTrue( $settings['till_auto_show_receipt'] );
		$this->assertFalse( $settings['till_auto_print_receipt'] );
		$this->assertSame( array( 5, 10, 15 ), $settings['till_quick_discounts'] );
		$this->assertSame(
			array(
				'auto_show_receipt'  => false,
				'auto_print_receipt' => false,
				'quick_discounts'    => false,
				'default_customer'   => false,
				'currency_format'    => false,
				'tax_display'        => false,
			),
			$settings['till_locks']
		);
	}

	/**
	 * A patch of the quick discounts replaces the stored list whole.
	 */
	public function test_till_quick_discounts_patch_replaces_list_whole(): void {
		$section = new Checkout_Section();

		$section->write( $section->merge( $section->read(), array( 'till_quick_discounts' => array( 20 ) ) ) );

		$stored = get_option( 'woocommerce_pos_settings_checkout' );
		$this->assertSame( array( 20 ), $stored['till_quick_discounts'] );
	}

	/**
	 * An empty patch list saves an empty list (no quick discount keys).
	 */
	public function test_till_quick_discounts_empty_patch_saves_empty_list(): void {
		$section = new Checkout_Section();

		$section->write( $section->merge( $section->read(), array( 'till_quick_discounts' => array() ) ) );

		$stored = get_option( 'woocommerce_pos_settings_checkout' );
		$this->assertSame( array(), $stored['till_quick_discounts'] );
	}

	/**
	 * Quick discounts are rounded to two decimals on save.
	 */
	public function test_till_quick_discounts_save_rounds_to_two_decimals(): void {
		$section = new Checkout_Section();

		$section->write( $section->merge( $section->read(), array( 'till_quick_discounts' => array( 12.345 ) ) ) );

		$stored = get_option( 'woocommerce_pos_settings_checkout' );
		$this->assertSame( array( 12.35 ), $stored['till_quick_discounts'] );
	}

	/** Rounded quick discount keys are stored once each in ascending order. */
	public function test_till_quick_discounts_sanitize_dedupes_and_sorts(): void {
		$section = new Checkout_Section();
		$section->write( array( 'till_quick_discounts' => array( 20, 5, 10, 5.0, 15 ) ) );

		$stored = get_option( 'woocommerce_pos_settings_checkout' );
		$this->assertSame( array( 5, 10, 15, 20 ), $stored['till_quick_discounts'] );

		$section->write( array( 'till_quick_discounts' => array( 12.35, 12.345 ) ) );
		$stored = get_option( 'woocommerce_pos_settings_checkout' );
		$this->assertSame( array( 12.35 ), $stored['till_quick_discounts'] );
	}

	/** A store can set all eight quick discount keys. */
	public function test_till_quick_discounts_keeps_eight_keys(): void {
		$section   = new Checkout_Section();
		$discounts = array( 5, 10, 15, 20, 25, 30, 40, 50 );
		$validate  = $section->endpoint_args()['till_quick_discounts']['validate_callback'];
		$this->assertTrue( $validate( $discounts, null, 'till_quick_discounts' ) );
		$section->write( array( 'till_quick_discounts' => $discounts ) );

		$stored = get_option( 'woocommerce_pos_settings_checkout' );
		$this->assertSame( $discounts, $stored['till_quick_discounts'] );
	}

	/** Merging null till settings preserves their stored values. */
	public function test_till_settings_null_patch_keeps_stored_values(): void {
		$section = new Checkout_Section();
		$fields  = array(
			'till_auto_show_receipt'  => false,
			'till_auto_print_receipt' => true,
			'till_quick_discounts'    => array( 20 ),
			'till_locks'              => array( 'quick_discounts' => true ),
		);
		$section->write( $fields );
		$merged = $section->merge( $section->read(), array_fill_keys( array_keys( $fields ), null ) );

		foreach ( $fields as $key => $value ) {
			$this->assertSame( $value, $merged[ $key ], $key );
		}
	}

	/**
	 * A patch of one lock leaves the other five as they were.
	 */
	public function test_till_locks_patch_of_one_lock_keeps_the_others(): void {
		$section = new Checkout_Section();
		$section->write( $section->merge( $section->read(), array( 'till_locks' => array( 'tax_display' => true ) ) ) );

		$section->write( $section->merge( $section->read(), array( 'till_locks' => array( 'quick_discounts' => true ) ) ) );

		$stored = get_option( 'woocommerce_pos_settings_checkout' );
		$this->assertSame(
			array(
				'auto_show_receipt'  => false,
				'auto_print_receipt' => false,
				'quick_discounts'    => true,
				'default_customer'   => false,
				'currency_format'    => false,
				'tax_display'        => true,
			),
			$stored['till_locks']
		);
	}

	/**
	 * An unknown lock key is dropped on save.
	 */
	public function test_till_locks_unknown_key_is_dropped(): void {
		$section = new Checkout_Section();

		$section->write( $section->merge( $section->read(), array( 'till_locks' => array( 'colour' => true ) ) ) );

		$stored = get_option( 'woocommerce_pos_settings_checkout' );
		$this->assertArrayNotHasKey( 'colour', $stored['till_locks'] );
		$this->assertSame( array_keys( Checkout_Section::till_lock_defaults() ), array_keys( $stored['till_locks'] ) );
	}

	/**
	 * Cashier PINs start off and the till never locks, so a store that has not
	 * opted in changes nothing (roadmap#634).
	 */
	public function test_checkout_section_cashier_pins_defaults_off_and_lock_after_never(): void {
		$settings = ( new Checkout_Section() )->read();
		$till     = Settings::instance()->till_settings();

		$this->assertFalse( $settings['till_cashier_pins'] );
		$this->assertSame( 'never', $settings['till_lock_after'] );
		$this->assertFalse( $till['till_cashier_pins'] );
		$this->assertSame( 'never', $till['till_lock_after'] );
		$this->assertArrayNotHasKey( 'cashier_pins', Checkout_Section::till_lock_defaults() );
		$this->assertArrayNotHasKey( 'lock_after', Checkout_Section::till_lock_defaults() );
	}

	/**
	 * An unknown lock-after value is refused by the REST argument and falls back
	 * to `never` on save; every listed value is kept.
	 */
	public function test_checkout_section_lock_after_rejects_unknown_value(): void {
		$section  = new Checkout_Section();
		$validate = $section->endpoint_args()['till_lock_after']['validate_callback'];

		foreach ( array( 'never', 'after_sale', '1', '5', '15', '30' ) as $value ) {
			$this->assertTrue( $validate( $value, null, 'till_lock_after' ), $value );
			$section->write( array( 'till_lock_after' => $value ) );
			$this->assertSame( $value, get_option( 'woocommerce_pos_settings_checkout' )['till_lock_after'], $value );
		}
		foreach ( array( 'forever', '10', '', 5, null, true ) as $value ) {
			$this->assertFalse( $validate( $value, null, 'till_lock_after' ), wp_json_encode( $value ) );
		}

		foreach ( array( 'forever', '10', 5 ) as $value ) {
			$section->write( array( 'till_lock_after' => $value ) );
			$this->assertSame( 'never', get_option( 'woocommerce_pos_settings_checkout' )['till_lock_after'], wp_json_encode( $value ) );
		}
	}

	/**
	 * Cashier PINs is saved as a boolean and only a boolean passes the REST argument.
	 */
	public function test_checkout_section_cashier_pins_is_saved_as_boolean(): void {
		Cashier_Pin::set_released_for_tests( true );
		$section  = new Checkout_Section();
		$validate = $section->endpoint_args()['till_cashier_pins']['validate_callback'];

		$this->assertTrue( $validate( true, null, 'till_cashier_pins' ) );
		$this->assertTrue( $validate( false, null, 'till_cashier_pins' ) );
		$this->assertFalse( $validate( '1', null, 'till_cashier_pins' ) );

		$section->write( array( 'till_cashier_pins' => 'false' ) );
		$this->assertFalse( get_option( 'woocommerce_pos_settings_checkout' )['till_cashier_pins'] );
		$section->write( array( 'till_cashier_pins' => 1 ) );
		$this->assertTrue( get_option( 'woocommerce_pos_settings_checkout' )['till_cashier_pins'] );
	}

	/** Direct section writes cannot enable PINs before release. */
	public function test_checkout_section_cashier_pins_write_saves_off_while_unreleased(): void {
		Cashier_Pin::set_released_for_tests( false );
		$section = new Checkout_Section();

		$section->write( array( 'till_cashier_pins' => true ) );

		$this->assertFalse( get_option( 'woocommerce_pos_settings_checkout' )['till_cashier_pins'] );
		$this->assertFalse( $section->read()['till_cashier_pins'] );
	}

	/** A null for either store value leaves the stored value unchanged. */
	public function test_checkout_section_cashier_pins_and_lock_after_null_patch_keeps_stored_values(): void {
		Cashier_Pin::set_released_for_tests( true );
		$section = new Checkout_Section();
		$section->write(
			array(
				'till_cashier_pins' => true,
				'till_lock_after'   => 'after_sale',
			)
		);

		$merged = $section->merge(
			$section->read(),
			array(
				'till_cashier_pins' => null,
				'till_lock_after'   => null,
			)
		);

		$this->assertTrue( $merged['till_cashier_pins'] );
		$this->assertSame( 'after_sale', $merged['till_lock_after'] );
	}
}
