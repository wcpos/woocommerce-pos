<?php
/**
 * Tests settings inline script data.
 *
 * @package WCPOS\WooCommercePOS\Tests\Admin
 */

namespace WCPOS\WooCommercePOS\Tests\Admin;

use Automattic\WooCommerce\RestApi\UnitTests\Helpers\OrderHelper;
use Automattic\WooCommerce\Utilities\OrderUtil;

/**
 * Test case for settings inline script data.
 */
class Test_Settings_InlineScript extends \WP_UnitTestCase {
	/** The boot script exposes the permission table to the Access screen. */
	public function test_inline_script_carries_the_access_screen_table(): void {
		$settings = new \WCPOS\WooCommercePOS\Admin\Settings();
		$method   = new \ReflectionMethod( \WCPOS\WooCommercePOS\Admin\Settings::class, 'inline_script' );
		wcpos_tests_reflection_access( $method );

		$script = str_replace( ' ', '', $method->invoke( $settings ) );

		$this->assertStringContainsString( 'access:', $script );
		$this->assertStringContainsString( '"id":"view_costs"', $script );
		$this->assertStringContainsString( '"administrator_locked":true', $script );
	}

	/**
	 * Test the environment reports a request without CF-Ray as not proxied.
	 */
	public function test_inline_script_without_cf_ray_contains_unproxied_environment(): void {
		// Arrange.
		$server   = $_SERVER;
		$settings = new \WCPOS\WooCommercePOS\Admin\Settings();
		$method   = new \ReflectionMethod( \WCPOS\WooCommercePOS\Admin\Settings::class, 'inline_script' );
		wcpos_tests_reflection_access( $method );
		unset( $_SERVER['HTTP_CF_RAY'] );
		try {
			// Act.
			$script = str_replace( ' ', '', $method->invoke( $settings ) );
			// Assert.
			$this->assertStringContainsString( 'environment:', $script );
			$this->assertStringContainsString( '"proxied":false', $script );
		} finally {
			$_SERVER = $server;
		}
	}

	/**
	 * Test inline script includes cloud print store options.
	 */
	public function test_inline_script_includes_cloud_print_store_options(): void {
		add_filter(
			'wcpos_cloud_print_store_options',
			static function () {
				return array(
					array(
						'id'   => 7,
						'name' => 'Store A',
					),
				);
			}
		);

		$settings = new \WCPOS\WooCommercePOS\Admin\Settings();
		$method   = new \ReflectionMethod( \WCPOS\WooCommercePOS\Admin\Settings::class, 'inline_script' );
		wcpos_tests_reflection_access( $method );
		$script = $method->invoke( $settings );

		$this->assertStringContainsString( 'cloudPrintStoreOptions', $script );
		$this->assertStringContainsString( '"id":7', str_replace( ' ', '', $script ) );
	}

	/**
	 * Test inline script carries anon_id (uuid4) and the site_uuid passthrough
	 * so licence activation can join purchases back to landing exposure
	 * (see wcpos-com#143).
	 */
	public function test_inline_script_carries_anon_id_and_site_uuid(): void {
		update_option( 'woocommerce_pos_uuid', 'site-uuid-1234' );

		$settings = new \WCPOS\WooCommercePOS\Admin\Settings();
		$method   = new \ReflectionMethod( \WCPOS\WooCommercePOS\Admin\Settings::class, 'inline_script' );
		wcpos_tests_reflection_access( $method );
		$script = str_replace( ' ', '', $method->invoke( $settings ) );

		// site_uuid is passed through verbatim from the option. The inline
		// script uses bare object keys, so the key is not JSON-quoted.
		$this->assertStringContainsString( 'site_uuid:"site-uuid-1234"', $script );

		// anon_id is present and is a v4 UUID.
		$this->assertSame(
			1,
			preg_match(
				'/anon_id:"([0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12})"/',
				$script
			),
			'inline script should carry a v4 UUID anon_id'
		);
	}

	/**
	 * Test site_uuid defaults to an empty string when the option is unset, and
	 * the inline script never lazily creates the site uuid.
	 */
	public function test_inline_script_site_uuid_defaults_to_empty_string(): void {
		delete_option( 'woocommerce_pos_uuid' );

		$settings = new \WCPOS\WooCommercePOS\Admin\Settings();
		$method   = new \ReflectionMethod( \WCPOS\WooCommercePOS\Admin\Settings::class, 'inline_script' );
		wcpos_tests_reflection_access( $method );
		$script = str_replace( ' ', '', $method->invoke( $settings ) );

		$this->assertStringContainsString( 'site_uuid:""', $script );
		$this->assertFalse(
			get_option( 'woocommerce_pos_uuid' ),
			'inline script must not lazily create the site uuid'
		);
	}

	/**
	 * Test a product meta key with markup characters reaches the script hex-escaped.
	 */
	public function test_settings_inline_script_meta_key_with_html_comment_is_hex_escaped(): void {
		// Arrange.
		$product_id = self::factory()->post->create( array( 'post_type' => 'product' ) );
		add_post_meta( $product_id, '<!--<script', '1' );
		$settings = new \WCPOS\WooCommercePOS\Admin\Settings();
		$method   = new \ReflectionMethod( \WCPOS\WooCommercePOS\Admin\Settings::class, 'inline_script' );
		wcpos_tests_reflection_access( $method );

		// Act.
		$script = $method->invoke( $settings );

		// Assert.
		$this->assertStringContainsString( '\u003C!--\u003Cscript', $script );
		$this->assertStringNotContainsString( '<!--', $script );
		$this->assertStringNotContainsString( '<script', $script );
	}

	/**
	 * Test the environment reports HPOS order storage and the WooCommerce settings URL.
	 */
	public function test_inline_script_order_storage_with_hpos_reports_hpos_true(): void {
		// Arrange.
		$original = OrderUtil::custom_orders_table_usage_is_enabled();
		OrderHelper::create_order_custom_table_if_not_exist();
		OrderHelper::toggle_cot_feature_and_usage( true );
		$settings = new \WCPOS\WooCommercePOS\Admin\Settings();
		$method   = new \ReflectionMethod( \WCPOS\WooCommercePOS\Admin\Settings::class, 'inline_script' );
		wcpos_tests_reflection_access( $method );
		try {
			// Act.
			$script = str_replace( ' ', '', $method->invoke( $settings ) );
			// Assert.
			$this->assertStringContainsString( '"order_storage":{"hpos":true,', $script );
			$this->assertStringContainsString(
				'"settings_url":' . wp_json_encode( admin_url( 'admin.php?page=wc-settings&tab=advanced&section=features' ), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT ),
				$script
			);
		} finally {
			OrderHelper::toggle_cot_feature_and_usage( $original );
		}
	}

	/**
	 * Test the environment reports legacy order storage as hpos false.
	 */
	public function test_inline_script_order_storage_with_legacy_reports_hpos_false(): void {
		// Arrange.
		$original = OrderUtil::custom_orders_table_usage_is_enabled();
		OrderHelper::toggle_cot_feature_and_usage( false );
		$settings = new \WCPOS\WooCommercePOS\Admin\Settings();
		$method   = new \ReflectionMethod( \WCPOS\WooCommercePOS\Admin\Settings::class, 'inline_script' );
		wcpos_tests_reflection_access( $method );
		try {
			// Act.
			$script = str_replace( ' ', '', $method->invoke( $settings ) );
			// Assert.
			$this->assertStringContainsString( '"order_storage":{"hpos":false,', $script );
			$this->assertStringContainsString( '"settings_url":', $script );
		} finally {
			OrderHelper::toggle_cot_feature_and_usage( $original );
		}
	}

	/**
	 * Test the settings page root carries the class the scoped wp-admin reset keys on.
	 */
	public function test_display_settings_page_root_carries_admin_app_class(): void {
		// Arrange.
		ob_start();

		// Act.
		\WCPOS\WooCommercePOS\Admin\Settings::display_settings_page();
		$html = ob_get_clean();

		// Assert.
		$this->assertStringContainsString( '<div id="woocommerce-pos-settings" class="wcpos-admin-app">', $html );
	}
}
