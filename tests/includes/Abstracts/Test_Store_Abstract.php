<?php

namespace WCPOS\WooCommercePOS\Tests\Abstracts;

use WCPOS\WooCommercePOS\Abstracts\Store;
use WCPOS\WooCommercePOS\Services\Cashier_Pin;
use WCPOS\WooCommercePOS\Services\Settings;
use WP_UnitTestCase;
use const WCPOS\WooCommercePOS\TRANSLATION_VERSION;

/**
 * Test double that mirrors Pro's ability to seed Store properties directly.
 */
class Store_With_Test_Tax_Ids extends Store {
	/**
	 * Seed the store locale.
	 *
	 * @param string $locale Locale to seed.
	 */
	public function set_test_locale( string $locale ): void {
		$this->set_prop( 'locale', $locale );
	}

	/**
	 * Seed structured tax IDs using the Store data property.
	 *
	 * @param array<int,array<string,string>> $tax_ids Tax IDs to seed.
	 */
	public function set_test_tax_ids( array $tax_ids ): void {
		$this->set_prop( 'tax_ids', $tax_ids );
	}
}

/**
 * @internal
 *
 * @coversNothing
 */
class Test_Store_Abstract extends WP_UnitTestCase {
	private $store;
	private $original_default_country;
	/**
	 * Original WooCommerce tax location setting.
	 *
	 * @var mixed
	 */
	private $original_tax_based_on;
	private $original_general_settings;
	private $original_pos_store_name;
	private $original_pos_store_phone;
	private $original_pos_store_email;
	private $original_pos_refund_returns_policy;

	/** The Free till receives General's policy, using strings for disabled limits. */
	public function test_register_policy_reaches_store_record(): void {
		foreach ( array( array( true, '5.00', '17:30' ), array( false, null, null ), array( true, '', '' ) ) as $values ) {
			update_option( 'woocommerce_pos_settings_general', array_combine( array( 'register_sessions', 'variance_threshold', 'expected_close_time' ), $values ) );
			$record = ( new Store() )->get_data();
			$this->assertSame( $values[0], $record['register_sessions'] );
			$this->assertSame( $values[1] ?? '', $record['variance_threshold'] );
			$this->assertSame( $values[2] ?? '', $record['expected_close_time'] );
		}
	}

	public function setUp(): void {
		parent::setUp();
		$this->original_tax_based_on = get_option( 'woocommerce_tax_based_on', null );
		delete_option( 'woocommerce_tax_based_on' );
		$this->original_default_country         = get_option( 'woocommerce_default_country', null );
		$this->original_general_settings        = get_option( 'woocommerce_pos_settings_general', null );
		$this->original_pos_store_name          = get_option( 'woocommerce_pos_store_name', null );
		$this->original_pos_store_phone         = get_option( 'woocommerce_pos_store_phone', null );
		$this->original_pos_store_email         = get_option( 'woocommerce_pos_store_email', null );
		$this->original_pos_refund_returns_policy = get_option( 'woocommerce_pos_refund_returns_policy', null );
		delete_option( 'woocommerce_pos_settings_general' );
		delete_option( 'woocommerce_pos_store_name' );
		delete_option( 'woocommerce_pos_store_phone' );
		delete_option( 'woocommerce_pos_store_email' );
		delete_option( 'woocommerce_pos_refund_returns_policy' );
		$this->store = new Store();
	}

	public function tearDown(): void {
		Cashier_Pin::set_released_for_tests( null );
		if ( null === $this->original_tax_based_on ) {
			delete_option( 'woocommerce_tax_based_on' );
		} else {
			update_option( 'woocommerce_tax_based_on', $this->original_tax_based_on );
		}
		update_option( 'woocommerce_default_country', $this->original_default_country );
		if ( null === $this->original_general_settings ) {
			delete_option( 'woocommerce_pos_settings_general' );
		} else {
			update_option( 'woocommerce_pos_settings_general', $this->original_general_settings );
		}
		if ( null === $this->original_pos_store_name ) {
			delete_option( 'woocommerce_pos_store_name' );
		} else {
			update_option( 'woocommerce_pos_store_name', $this->original_pos_store_name );
		}
		if ( null === $this->original_pos_store_phone ) {
			delete_option( 'woocommerce_pos_store_phone' );
		} else {
			update_option( 'woocommerce_pos_store_phone', $this->original_pos_store_phone );
		}
		if ( null === $this->original_pos_store_email ) {
			delete_option( 'woocommerce_pos_store_email' );
		} else {
			update_option( 'woocommerce_pos_store_email', $this->original_pos_store_email );
		}
		if ( null === $this->original_pos_refund_returns_policy ) {
			delete_option( 'woocommerce_pos_refund_returns_policy' );
		} else {
			update_option( 'woocommerce_pos_refund_returns_policy', $this->original_pos_refund_returns_policy );
		}
		unset( $this->store );
		parent::tearDown();
	}

	/**
	 * Get all expected fields.
	 */
	public function get_expected_data_props() {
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
			// 'default_country',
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
		);
	}

	public function test_store_api_get_all_fields(): void {
		$expected_data_props = $this->get_expected_data_props();
		$data                = $this->store->get_data();
		$props               = array_keys( $data );
		$this->assertEmpty( array_diff( $expected_data_props, $props ), 'These fields were expected but not present in Store: ' . print_r( array_diff( $expected_data_props, $props ), true ) );
		$this->assertEmpty( array_diff( $props, $expected_data_props ), 'These fields were not expected in Store: ' . print_r( array_diff( $props, $expected_data_props ), true ) );
	}

	/**
	 * Store payloads carry the receipt label dictionary resolved for the
	 * store locale, so the client can render offline/fallback receipts with
	 * the same translated labels as server-built payloads (mono#1252).
	 */
	public function test_store_payload_includes_receipt_i18n_labels(): void {
		global $wp_locale_switcher;

		$store = new Store_With_Test_Tax_Ids();
		$store->set_test_locale( 'nl_NL' );

		$available_languages = new \ReflectionProperty( $wp_locale_switcher, 'available_languages' );
		wcpos_tests_reflection_access( $available_languages );
		$original_languages = $available_languages->getValue( $wp_locale_switcher );
		$available_languages->setValue( $wp_locale_switcher, array_merge( $original_languages, array( 'nl_NL' ) ) );

		$translation_filter = static function ( $translation, $text, $domain ) {
			if ( 'woocommerce-pos' === $domain && 'Order' === $text && 'nl_NL' === get_locale() ) {
				return 'Bestelling';
			}

			return $translation;
		};
		add_filter( 'gettext', $translation_filter, 10, 3 );
		set_transient( 'wcpos_i18n_woocommerce-pos_missing_nl_NL', TRANSLATION_VERSION, DAY_IN_SECONDS );

		try {
			$data = $store->get_data();
		} finally {
			// WCPOS's i18n loader installs the text domain directly, so
			// restoring the locale does not unload it — without this, later
			// tests in the process read plugin strings in Dutch.
			unload_textdomain( 'woocommerce-pos' );
			delete_transient( 'wcpos_i18n_woocommerce-pos_missing_nl_NL' );
			remove_filter( 'gettext', $translation_filter, 10 );
			$available_languages->setValue( $wp_locale_switcher, $original_languages );
		}

		$this->assertEquals( 'nl_NL', $store->get_locale() );
		$this->assertArrayHasKey( 'receipt_i18n', $data );
		$this->assertIsArray( $data['receipt_i18n'] );
		$this->assertEquals( 'Bestelling', $data['receipt_i18n']['order'] );
		// Spot-check a key the stock gallery templates rely on.
		$this->assertArrayHasKey( 'total_refunded', $data['receipt_i18n'] );
	}

	/**
	 * Store payloads expose the checkout stock validation setting.
	 */
	public function test_store_payload_includes_prevent_overselling_setting(): void {
		$original = get_option( 'woocommerce_pos_settings_checkout', null );
		update_option( 'woocommerce_pos_settings_checkout', array( 'prevent_overselling' => true ) );

		try {
			$store = new Store();
			$this->assertTrue( $store->get_data()['prevent_overselling'] );
		} finally {
			if ( null === $original ) {
				delete_option( 'woocommerce_pos_settings_checkout' );
			} else {
				update_option( 'woocommerce_pos_settings_checkout', $original );
			}
		}
	}

	/**
	 * Store payloads carry the saved till settings, with every unsaved lock open.
	 */
	public function test_store_till_settings_saved_values_reach_store_record(): void {
		$original = get_option( 'woocommerce_pos_settings_checkout', null );
		Settings::instance()->save_settings(
			'checkout',
			array(
				'till_auto_show_receipt' => false,
				'till_auto_print_receipt' => true,
				'till_quick_discounts'   => array( 7.5 ),
				'till_locks'             => array( 'quick_discounts' => true ),
			)
		);

		try {
			$store = new Store();
			$this->assertFalse( $store->get_auto_show_receipt() );
			$this->assertTrue( $store->get_auto_print_receipt() );
			$this->assertSame( array( 7.5 ), $store->get_quick_discounts() );
			$this->assertSame(
				array(
					'auto_show_receipt'  => false,
					'auto_print_receipt' => false,
					'quick_discounts'    => true,
					'default_customer'   => false,
					'currency_format'    => false,
					'tax_display'        => false,
				),
				$store->get_till_locks()
			);
			$this->assertSame( $store->get_till_locks(), $store->get_data()['till_locks'] );
		} finally {
			if ( null === $original ) {
				delete_option( 'woocommerce_pos_settings_checkout' );
			} else {
				update_option( 'woocommerce_pos_settings_checkout', $original );
			}
		}
	}

	/**
	 * The store record reads Cashier PINs and Lock the till from the Checkout
	 * settings: off and `never` by default, the saved values once set.
	 */
	public function test_store_cashier_pins_and_lock_after_reach_store_record(): void {
		Cashier_Pin::set_released_for_tests( true );
		$original = get_option( 'woocommerce_pos_settings_checkout', null );
		delete_option( 'woocommerce_pos_settings_checkout' );

		try {
			$store = new Store();
			$this->assertFalse( $store->get_cashier_pins() );
			$this->assertSame( 'never', $store->get_lock_after() );

			Settings::instance()->save_settings(
				'checkout',
				array(
					'till_cashier_pins' => true,
					'till_lock_after'   => '15',
				)
			);
			$store = new Store();
			$this->assertTrue( $store->get_cashier_pins() );
			$this->assertSame( '15', $store->get_lock_after() );
			$this->assertTrue( $store->get_data()['cashier_pins'] );
			$this->assertSame( '15', $store->get_data()['lock_after'] );
		} finally {
			if ( null === $original ) {
				delete_option( 'woocommerce_pos_settings_checkout' );
			} else {
				update_option( 'woocommerce_pos_settings_checkout', $original );
			}
		}
	}

	/**
	 * Cashier PINs gates /auth/pin, so a stored value that is not a real `true`
	 * (WP-CLI writes the string "false", a DB edit an int) serves PINs off.
	 */
	public function test_store_cashier_pins_fails_closed_on_non_boolean_stored_values(): void {
		Cashier_Pin::set_released_for_tests( true );
		$original = get_option( 'woocommerce_pos_settings_checkout', null );
		$settings = \is_array( $original ) ? $original : array();

		try {
			foreach ( array( 'false', 'no', 'off', 1, '1', array( 1 ) ) as $stored ) {
				update_option( 'woocommerce_pos_settings_checkout', array_merge( $settings, array( 'till_cashier_pins' => $stored ) ) );
				$store = new Store();
				$this->assertFalse( $store->get_cashier_pins(), 'stored ' . wp_json_encode( $stored ) );
			}

			update_option( 'woocommerce_pos_settings_checkout', array_merge( $settings, array( 'till_cashier_pins' => true ) ) );
			$store = new Store();
			$this->assertTrue( $store->get_cashier_pins() );
		} finally {
			if ( null === $original ) {
				delete_option( 'woocommerce_pos_settings_checkout' );
			} else {
				update_option( 'woocommerce_pos_settings_checkout', $original );
			}
		}
	}

	/**
	 * A stored Lock the till value outside the whitelist serves `never`.
	 */
	public function test_store_lock_after_serves_never_for_off_whitelist_stored_values(): void {
		$original = get_option( 'woocommerce_pos_settings_checkout', null );
		$settings = \is_array( $original ) ? $original : array();

		try {
			foreach ( array( 'forever', 5, '10', 'NEVER' ) as $stored ) {
				update_option( 'woocommerce_pos_settings_checkout', array_merge( $settings, array( 'till_lock_after' => $stored ) ) );
				$store = new Store();
				$this->assertSame( 'never', $store->get_lock_after(), 'stored ' . wp_json_encode( $stored ) );
			}

			update_option( 'woocommerce_pos_settings_checkout', array_merge( $settings, array( 'till_lock_after' => '15' ) ) );
			$store = new Store();
			$this->assertSame( '15', $store->get_lock_after() );
		} finally {
			if ( null === $original ) {
				delete_option( 'woocommerce_pos_settings_checkout' );
			} else {
				update_option( 'woocommerce_pos_settings_checkout', $original );
			}
		}
	}

	/**
	 * Store payloads expose whether General settings allow decimal quantities.
	 */
	public function test_store_payload_includes_decimal_qty_setting(): void {
		update_option( 'woocommerce_pos_settings_general', array( 'decimal_qty' => true ) );
		$store = new Store();
		$this->assertTrue( $store->get_data()['decimal_qty'] );

		update_option( 'woocommerce_pos_settings_general', array( 'decimal_qty' => false ) );
		$store = new Store();
		$this->assertFalse( $store->get_data()['decimal_qty'] );
	}

	public function test_get_store_id(): void {
		$store_id = $this->store->get_id();
		$this->assertIsInt( $store_id );
		$this->assertEquals( 0, $store_id );

		// Test uses the real get_bloginfo function from WordPress test environment.
		$store_name = $this->store->get_name();
		$this->assertIsString( $store_name, 'get_store_name_falls_back_to_blog_name_when_unset' );
		$this->assertEquals( 'Test Blog', $store_name, 'get_store_name_falls_back_to_blog_name_when_unset' );

		$store_locale = $this->store->get_locale();
		$this->assertIsString( $store_locale, 'get_store_locale' );
		$this->assertEquals( 'en_US', $store_locale, 'get_store_locale' );

		$store_address = $this->store->get_store_address();
		$this->assertIsString( $store_address, 'get_store_address' );
		$this->assertEquals( '', $store_address, 'get_store_address' ); // Assuming default is empty string

		$store_address_2 = $this->store->get_store_address_2();
		$this->assertIsString( $store_address_2, 'get_store_address_2' );
		$this->assertEquals( '', $store_address_2, 'get_store_address_2' ); // Assuming default is empty string

		$store_city = $this->store->get_store_city();
		$this->assertIsString( $store_city, 'get_store_city' );
		$this->assertEquals( '', $store_city, 'get_store_city' ); // Assuming default is empty string

		$store_postcode = $this->store->get_store_postcode();
		$this->assertIsString( $store_postcode, 'get_store_postcode' );
		$this->assertEquals( '', $store_postcode, 'get_store_postcode' ); // Assuming default is empty string

		$store_customer_address = $this->store->get_default_customer_address();
		$this->assertIsString( $store_customer_address, 'get_default_customer_address' );
		$this->assertEquals( 'base', $store_customer_address, 'get_default_customer_address' ); // Assuming default is empty string

		$calc_taxes = $this->store->get_calc_taxes();
		$this->assertIsString( $calc_taxes, 'get_calc_taxes' );
		$this->assertEquals( 'no', $calc_taxes, 'get_calc_taxes' ); // Default value

		$enable_coupons = $this->store->get_enable_coupons();
		$this->assertIsString( $enable_coupons, 'get_enable_coupons' );
		$this->assertEquals( 'yes', $enable_coupons, 'get_enable_coupons' ); // Default value

		$calc_discounts_sequentially = $this->store->get_calc_discounts_sequentially();
		$this->assertIsString( $calc_discounts_sequentially, 'get_calc_discounts_sequentially' );
		$this->assertEquals( 'no', $calc_discounts_sequentially, 'get_calc_discounts_sequentially' ); // Default value

		$currency = $this->store->get_currency();
		$this->assertIsString( $currency, 'get_currency' );
		$this->assertEquals( 'USD', $currency, 'get_currency' ); // Default value

		$currency_pos = $this->store->get_currency_position();
		$this->assertIsString( $currency_pos, 'get_currency_position' );
		$this->assertEquals( 'left', $currency_pos, 'get_currency_position' ); // Default value

		$separator = $this->store->get_price_thousand_separator();
		$this->assertIsString( $separator, 'get_price_thousand_separator' );
		$this->assertEquals( ',', $separator, 'get_price_thousand_separator' ); // Default value

		$separator = $this->store->get_price_decimal_separator();
		$this->assertIsString( $separator, 'get_price_decimal_separator' );
		$this->assertEquals( '.', $separator, 'get_price_decimal_separator' ); // Default value

		$decimals = $this->store->get_price_number_of_decimals();
		$this->assertIsInt( $decimals, 'get_price_number_of_decimals' );
		$this->assertEquals( 2, $decimals, 'get_price_number_of_decimals' ); // Default value

		$include_tax = $this->store->get_prices_include_tax();
		$this->assertIsString( $include_tax, 'get_prices_include_tax' );
		$this->assertEquals( 'no', $include_tax, 'get_prices_include_tax' ); // Default value

		$tax_based_on = $this->store->get_tax_based_on();
		$this->assertIsString( $tax_based_on, 'get_tax_based_on' );
		$this->assertEquals( 'base', $tax_based_on, 'get_tax_based_on' ); // Default value

		$tax_class = $this->store->get_shipping_tax_class();
		$this->assertIsString( $tax_class, 'get_shipping_tax_class' );
		$this->assertEquals( 'inherit', $tax_class, 'get_shipping_tax_class' ); // Default value

		$round_at_subtotal = $this->store->get_tax_round_at_subtotal();
		$this->assertIsString( $round_at_subtotal, 'get_tax_round_at_subtotal' );
		$this->assertEquals( 'no', $round_at_subtotal, 'get_tax_round_at_subtotal' ); // Default value

		$tax_display_shop = $this->store->get_tax_display_shop();
		$this->assertIsString( $tax_display_shop, 'get_tax_display_shop' );
		$this->assertEquals( 'excl', $tax_display_shop, 'get_tax_display_shop' ); // Default value

		$tax_display_cart = $this->store->get_tax_display_cart();
		$this->assertIsString( $tax_display_cart, 'get_tax_display_cart' );
		$this->assertEquals( 'excl', $tax_display_cart, 'get_tax_display_cart' ); // Default value

		$display_suffix = $this->store->get_price_display_suffix();
		$this->assertIsString( $display_suffix, 'get_price_display_suffix' );
		$this->assertEquals( '', $display_suffix, 'get_price_display_suffix' ); // Default value

		$tax_total_display = $this->store->get_tax_total_display();
		$this->assertIsString( $tax_total_display, 'get_tax_total_display' );
		$this->assertEquals( 'itemized', $tax_total_display, 'get_tax_total_display' ); // Default value

		$customer = $this->store->get_default_customer();
		$this->assertIsInt( $customer, 'get_default_customer' );
		$this->assertEquals( 0, $customer, 'get_default_customer' ); // Default value

		$is_cashier = $this->store->get_default_customer_is_cashier();
		$this->assertIsBool( $is_cashier, 'get_default_customer_is_cashier' );
		$this->assertFalse( $is_cashier, 'get_default_customer_is_cashier' ); // Default value

		$this->assertSame( 'undecided', $this->store->get_tracking_consent(), 'get_tracking_consent_defaults_to_undecided' );
	}

	public function test_get_store_name_falls_back_to_wc_pos_option_when_setting_blank(): void {
		update_option( 'woocommerce_pos_store_name', 'WC POS Store' );
		$store = new Store();
		$this->assertEquals( 'WC POS Store', $store->get_name() );
	}

	public function test_get_store_name_uses_wcpos_setting_when_present(): void {
		update_option( 'woocommerce_pos_store_name', 'WC POS Store' );
		update_option(
			'woocommerce_pos_settings_general',
			array( 'store_name' => 'My WCPOS Store' )
		);
		$store = new Store();
		$this->assertEquals( 'My WCPOS Store', $store->get_name() );
	}

	public function test_get_phone_falls_back_to_wc_pos_option(): void {
		update_option( 'woocommerce_pos_store_phone', '+1 555 0100' );
		$store = new Store();
		$this->assertEquals( '+1 555 0100', $store->get_phone() );
	}

	public function test_get_phone_uses_wcpos_setting_when_present(): void {
		update_option( 'woocommerce_pos_store_phone', '+1 555 0100' );
		update_option(
			'woocommerce_pos_settings_general',
			array( 'store_phone' => '+44 20 7946 0958' )
		);
		$store = new Store();
		$this->assertEquals( '+44 20 7946 0958', $store->get_phone() );
	}

	public function test_get_email_falls_back_to_wc_pos_option(): void {
		update_option( 'woocommerce_pos_store_email', 'pos@example.com' );
		$store = new Store();
		$this->assertEquals( 'pos@example.com', $store->get_email() );
	}

	public function test_get_email_uses_wcpos_setting_when_present(): void {
		update_option( 'woocommerce_pos_store_email', 'pos@example.com' );
		update_option(
			'woocommerce_pos_settings_general',
			array( 'store_email' => 'shop@example.com' )
		);
		$store = new Store();
		$this->assertEquals( 'shop@example.com', $store->get_email() );
	}

	public function test_get_policies_and_conditions_falls_back_to_wc_pos_option(): void {
		update_option( 'woocommerce_pos_refund_returns_policy', 'No refunds.' );
		$store = new Store();
		$this->assertEquals( 'No refunds.', $store->get_policies_and_conditions() );
	}

	public function test_get_policies_and_conditions_uses_wcpos_setting_when_present(): void {
		update_option( 'woocommerce_pos_refund_returns_policy', 'No refunds.' );
		update_option(
			'woocommerce_pos_settings_general',
			array( 'policies_and_conditions' => 'Returns within 30 days.' )
		);
		$store = new Store();
		$this->assertEquals( 'Returns within 30 days.', $store->get_policies_and_conditions() );
	}

	/**
	 * WooCommerce's billing setting becomes the store default.
	 */
	public function test_get_tax_based_on_billing_returns_billing(): void {
		update_option( 'woocommerce_tax_based_on', 'billing' );
		$store = new Store();
		$this->assertSame( 'billing', $store->get_tax_based_on() );
	}

	/**
	 * WooCommerce's shipping setting becomes the store default.
	 */
	public function test_get_tax_based_on_shipping_returns_shipping(): void {
		update_option( 'woocommerce_tax_based_on', 'shipping' );
		$store = new Store();
		$this->assertSame( 'shipping', $store->get_tax_based_on() );
	}

	/**
	 * Unknown tax location settings fall back to the store base.
	 */
	public function test_get_tax_based_on_unknown_returns_base(): void {
		update_option( 'woocommerce_tax_based_on', 'nonsense' );
		$store = new Store();
		$this->assertSame( 'base', $store->get_tax_based_on() );
	}

	/**
	 * Empty tax location settings fall back to the store base.
	 */
	public function test_get_tax_based_on_empty_returns_base(): void {
		update_option( 'woocommerce_tax_based_on', '' );
		$store = new Store();
		$this->assertSame( 'base', $store->get_tax_based_on() );
	}


	public function test_get_tracking_consent_mirrors_general_setting(): void {
		$settings                     = (array) get_option( 'woocommerce_pos_settings_general', array() );
		$settings['tracking_consent'] = 'allowed';
		update_option( 'woocommerce_pos_settings_general', $settings );
		Settings::instance()->reset_sections_for_testing();

		try {
			$store = new Store();
			$this->assertSame( 'allowed', $store->get_tracking_consent() );
		} finally {
			delete_option( 'woocommerce_pos_settings_general' );
			Settings::instance()->reset_sections_for_testing();
		}
	}

	public function test_get_tax_ids_returns_empty_when_settings_blank(): void {
		delete_option( 'woocommerce_pos_settings_general' );
		$store = new Store();
		$this->assertSame( array(), $store->get_tax_ids() );
		$this->assertSame( '', $store->get_tax_id() );
	}

	public function test_get_tax_ids_uses_general_store_tax_ids(): void {
		update_option(
			'woocommerce_pos_settings_general',
			array(
				'store_tax_ids' => array(
					array(
						'type'    => 'eu_vat',
						'value'   => 'DE123456789',
						'country' => 'DE',
					),
					array(
						'type'    => 'de_steuernummer',
						'value'   => '12/345/67890',
						'country' => 'DE',
						'label'   => 'Steuernummer',
					),
					array(
						'type'  => 'de_hrb',
						'value' => 'HRB 12345',
					),
				),
			)
		);

		$store   = new Store();
		$tax_ids = $store->get_tax_ids();

		$this->assertSame(
			array(
				array(
					'type'    => 'eu_vat',
					'value'   => 'DE123456789',
					'country' => 'DE',
				),
				array(
					'type'    => 'de_steuernummer',
					'value'   => '12/345/67890',
					'country' => 'DE',
					'label'   => 'Steuernummer',
				),
				array(
					'type'  => 'de_hrb',
					'value' => 'HRB 12345',
				),
			),
			$tax_ids
		);
		$this->assertSame( 'DE123456789', $store->get_tax_id() );
	}

	public function test_get_tax_ids_drops_malformed_entries(): void {
		update_option(
			'woocommerce_pos_settings_general',
			array(
				'store_tax_ids' => array(
					array( 'type' => 'eu_vat' ), // missing value
					array( 'value' => 'orphan' ), // missing type
					array(
						'type'  => 'de_steuernummer',
						'value' => '12/345/67890',
					),
				),
			)
		);

		$store = new Store();
		$this->assertSame(
			array(
				array(
					'type'  => 'de_steuernummer',
					'value' => '12/345/67890',
				),
			),
			$store->get_tax_ids()
		);
	}

	public function test_get_tax_id_uses_first_entry_for_non_zero_keys(): void {
		$store = new Store_With_Test_Tax_Ids();
		$store->set_test_tax_ids(
			array(
				7 => array(
					'type'  => 'eu_vat',
					'value' => 'DE123456789',
				),
			)
		);

		$this->assertSame( 'DE123456789', $store->get_tax_id() );
	}
}
