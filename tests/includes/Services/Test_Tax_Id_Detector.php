<?php
/**
 * Tests for Tax_Id_Detector.
 *
 * @package WCPOS\WooCommercePOS\Tests\Services
 */

namespace WCPOS\WooCommercePOS\Tests\Services;

use WCPOS\WooCommercePOS\Logger;
use WCPOS\WooCommercePOS\Services\Order_Meta_Store;
use WCPOS\WooCommercePOS\Services\Tax_Id_Detector;
use WCPOS\WooCommercePOS\Services\Tax_Id_Settings;
use WCPOS\WooCommercePOS\Services\Tax_Id_Types;
use WP_UnitTestCase;

/** Storage-dependent coverage shared by posts and HPOS. */
abstract class Tax_Id_Detector_Storage_Test_Case extends WP_UnitTestCase {
	/**
	 * All queries during detection, checked for the active order meta table.
	 *
	 * @var string[]
	 */
	private $queries = array();

	/**
	 * Record queries on both storage backends.
	 *
	 * @param string $sql Query to execute.
	 */
	public function record_query( string $sql ): string {
		$this->queries[] = $sql;
		return $sql;
	}

	/**
	 * Reset detector state and settings after each test.
	 */
	public function tearDown(): void {
		remove_filter( 'query', array( $this, 'record_query' ) );
		Tax_Id_Detector::reset_request_state();
		delete_transient( 'wcpos_tax_id_order_scan' );
		delete_option( 'woocommerce_pos_settings_general' );
		parent::tearDown();
	}

	/** Other VAT types retain the default key when EU VAT moves. */
	public function test_published_meta_keys_cold_cashier_caches_scan_and_keeps_shared_key(): void {
		Tax_Id_Detector::reset_request_state();
		delete_transient( 'wcpos_tax_id_order_scan' );

		// Arrange.
		$order = wc_create_order();
		$order->update_meta_data( '_billing_eu_vat_number', 'DE123456789' );
		$order->save();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'cashier' ) ) );

		// Act.
		$keys = Tax_Id_Detector::published_meta_keys();

		// Assert.
		$this->assertSame(
			array( '_billing_eu_vat_number', '_billing_vat_number', '_billing_cpf', '_billing_cnpj', '_billing_gstin', '_billing_cf', '_billing_piva', '_billing_nif', '_billing_cuit' ),
			$keys
		);
		$this->assertSame( array( 'eu_vat' => '_billing_eu_vat_number' ), get_transient( 'wcpos_tax_id_order_scan' ) );
	}

	/** Anonymous discovery must leave the writer free to scan in the same request. */
	public function test_published_meta_keys_cold_anonymous_skips_scan_and_leaves_summary_fresh(): void {
		Tax_Id_Detector::reset_request_state();
		delete_transient( 'wcpos_tax_id_order_scan' );

		// Arrange.
		$order = wc_create_order();
		$order->update_meta_data( '_billing_eu_vat_number', 'DE123456789' );
		$order->save();
		wp_set_current_user( 0 );
		$meta = Order_Meta_Store::schema()['meta'];
		add_filter( 'query', array( $this, 'record_query' ) );

		// Act.
		$keys = Tax_Id_Detector::published_meta_keys();

		// Assert.
		$this->assertSame(
			array( '_billing_vat_number', '_billing_cpf', '_billing_cnpj', '_billing_gstin', '_billing_cf', '_billing_piva', '_billing_nif', '_billing_cuit' ),
			$keys
		);
		$this->assertFalse( get_transient( 'wcpos_tax_id_order_scan' ) );
		$this->assertStringNotContainsString( $meta, implode( "\n", $this->queries ) );

		$summary = ( new Tax_Id_Detector() )->summary();
		$this->assertSame( '_billing_eu_vat_number', $summary['write_map']['eu_vat'] );
		$this->assertStringContainsString( $meta, implode( "\n", $this->queries ) );
	}

	/** Anonymous discovery can reuse a previous scan. */
	public function test_published_meta_keys_warm_anonymous_returns_scanned_key_without_query(): void {
		Tax_Id_Detector::reset_request_state();
		delete_transient( 'wcpos_tax_id_order_scan' );

		// Arrange.
		$order = wc_create_order();
		$order->update_meta_data( '_billing_eu_vat_number', 'DE123456789' );
		$order->save();
		wp_set_current_user( 0 );
		set_transient( 'wcpos_tax_id_order_scan', array( 'eu_vat' => '_billing_eu_vat_number' ) );
		add_filter( 'query', array( $this, 'record_query' ) );

		// Act.
		$keys = Tax_Id_Detector::published_meta_keys();

		// Assert.
		$this->assertContains( '_billing_eu_vat_number', $keys );
		$this->assertStringNotContainsString( Order_Meta_Store::schema()['meta'], implode( "\n", $this->queries ) );
	}

	/** A logged-in customer cannot start an order scan. */
	public function test_cached_order_scan_logged_in_user_without_pos_access_does_not_scan(): void {
		Tax_Id_Detector::reset_request_state();
		delete_transient( 'wcpos_tax_id_order_scan' );

		// Arrange.
		$order = wc_create_order();
		$order->update_meta_data( '_billing_eu_vat_number', 'DE123456789' );
		$order->save();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'customer' ) ) );

		// Act.
		$scan = Tax_Id_Detector::cached_order_scan();

		// Assert.
		$this->assertSame( array(), $scan );
		$this->assertFalse( get_transient( 'wcpos_tax_id_order_scan' ) );
	}

	/** A cashier replaces a corrupt transient with a fresh scan. */
	public function test_cached_order_scan_corrupt_value_is_replaced_by_a_scan(): void {
		Tax_Id_Detector::reset_request_state();
		delete_transient( 'wcpos_tax_id_order_scan' );

		// Arrange.
		$order = wc_create_order();
		$order->update_meta_data( '_billing_eu_vat_number', 'DE123456789' );
		$order->save();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'cashier' ) ) );
		set_transient( 'wcpos_tax_id_order_scan', 'broken' );

		// Act.
		$scan = Tax_Id_Detector::cached_order_scan();

		// Assert.
		$this->assertSame( array( 'eu_vat' => '_billing_eu_vat_number' ), $scan );
		$this->assertSame( $scan, get_transient( 'wcpos_tax_id_order_scan' ) );
	}

	/** Even an empty scan is a hit for a cashier. */
	public function test_cached_order_scan_stored_empty_array_skips_query(): void {
		Tax_Id_Detector::reset_request_state();
		delete_transient( 'wcpos_tax_id_order_scan' );

		// Arrange.
		$order = wc_create_order();
		$order->update_meta_data( '_billing_eu_vat_number', 'DE123456789' );
		$order->save();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'cashier' ) ) );
		set_transient( 'wcpos_tax_id_order_scan', array() );
		add_filter( 'query', array( $this, 'record_query' ) );

		// Act.
		$scan = Tax_Id_Detector::cached_order_scan();

		// Assert.
		$this->assertSame( array(), $scan );
		$this->assertStringNotContainsString( Order_Meta_Store::schema()['meta'], implode( "\n", $this->queries ) );
	}

	/** The writer refreshes the published scan. */
	public function test_summary_stale_scan_replaces_transient_with_current_keys(): void {
		Tax_Id_Detector::reset_request_state();
		delete_transient( 'wcpos_tax_id_order_scan' );

		// Arrange.
		$order = wc_create_order();
		$order->update_meta_data( '_billing_eu_vat_number', 'DE123456789' );
		$order->save();
		set_transient( 'wcpos_tax_id_order_scan', array( 'eu_vat' => '_vat_number' ) );

		// Act.
		$summary = ( new Tax_Id_Detector() )->summary();

		// Assert.
		$this->assertSame( '_billing_eu_vat_number', $summary['write_map']['eu_vat'] );
		$this->assertSame( array( 'eu_vat' => '_billing_eu_vat_number' ), get_transient( 'wcpos_tax_id_order_scan' ) );
		$this->assertFalse( get_option( '_transient_timeout_wcpos_tax_id_order_scan' ) );
	}

	/** The stored scan has no expiry. */
	public function test_cached_order_scan_cashier_miss_stores_without_timeout(): void {
		Tax_Id_Detector::reset_request_state();
		delete_transient( 'wcpos_tax_id_order_scan' );

		// Arrange.
		$order = wc_create_order();
		$order->update_meta_data( '_billing_eu_vat_number', 'DE123456789' );
		$order->save();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'cashier' ) ) );

		// Act.
		Tax_Id_Detector::cached_order_scan();

		// Assert.
		$this->assertSame( array( 'eu_vat' => '_billing_eu_vat_number' ), get_transient( 'wcpos_tax_id_order_scan' ) );
		$this->assertFalse( get_option( '_transient_timeout_wcpos_tax_id_order_scan' ) );
	}

	/**
	 * A tax-ID meta key filled in on recent orders is inferred for its type.
	 *
	 * Runs on posts storage here and on HPOS storage in Test_Tax_Id_Detector_HPOS.
	 */
	public function test_infer_from_recent_orders_with_populated_key_returns_that_key(): void {
		// Arrange.
		$order = wc_create_order();
		$order->update_meta_data( '_billing_eu_vat_number', 'DE123456789' );
		$order->save();

		// Act.
		$inferred = Tax_Id_Detector::infer_from_recent_orders();

		// Assert.
		$this->assertSame( '_billing_eu_vat_number', $inferred[ Tax_Id_Types::TYPE_EU_VAT ] ?? null );
	}

	/**
	 * Inference reads meta rows, never order objects.
	 *
	 * Hydrating the 200 most recent orders with their full meta on every POS
	 * order write exhausted a 128 MB request on a legacy-storage store with
	 * 5,500 orders (the checkout 500 reported on 2026-10-08).
	 */
	public function test_infer_from_recent_orders_does_not_hydrate_order_objects(): void {
		// Arrange.
		foreach ( array( 'DE123456789', '', 'DE987654321' ) as $vat ) {
			$order = wc_create_order();
			if ( '' !== $vat ) {
				$order->update_meta_data( '_billing_eu_vat_number', $vat );
			}
			$order->save();
		}
		$hydrated = 0;
		$count    = static function ( $classname ) use ( &$hydrated ) {
			++$hydrated;
			return $classname;
		};
		add_filter( 'woocommerce_order_class', $count );

		// Act.
		try {
			$inferred = Tax_Id_Detector::infer_from_recent_orders();
		} finally {
			remove_filter( 'woocommerce_order_class', $count );
		}

		// Assert.
		$this->assertSame( 0, $hydrated, 'inference must not instantiate order objects' );
		$this->assertSame( '_billing_eu_vat_number', $inferred[ Tax_Id_Types::TYPE_EU_VAT ] ?? null );
	}

	/**
	 * A key a plugin initialises to an empty array (stored serialized as
	 * `a:0:{}`) is not populated, however many orders carry it. The object path
	 * decoded the value and skipped `array()`; the count must agree.
	 */
	public function test_infer_from_recent_orders_ignores_serialized_empty_values(): void {
		// Arrange: two orders with an empty-array placeholder, one with a real value on another key.
		foreach ( array( 1, 2 ) as $_ ) {
			$order = wc_create_order();
			$order->update_meta_data( '_billing_vat_number', array() );
			$order->save();
		}
		$order = wc_create_order();
		$order->update_meta_data( '_billing_eu_vat_number', 'DE123456789' );
		$order->save();

		// Act.
		$inferred = Tax_Id_Detector::infer_from_recent_orders();

		// Assert.
		$this->assertSame( '_billing_eu_vat_number', $inferred[ Tax_Id_Types::TYPE_EU_VAT ] ?? null );
	}

	/**
	 * Only the newest `$limit` orders are inspected.
	 */
	public function test_infer_from_recent_orders_honours_the_limit(): void {
		// Arrange: an older order carries the key, the newest does not.
		$older = wc_create_order();
		$older->set_date_created( time() - DAY_IN_SECONDS );
		$older->update_meta_data( '_billing_eu_vat_number', 'DE123456789' );
		$older->save();
		$newest = wc_create_order();
		$newest->save();

		// Act.
		$inferred = Tax_Id_Detector::infer_from_recent_orders( 1 );

		// Assert.
		$this->assertArrayNotHasKey( Tax_Id_Types::TYPE_EU_VAT, $inferred );
	}

	/**
	 * `summary()` integrates settings and inference; with no plugins active and
	 * no orders, falls back to defaults.
	 */
	public function test_summary_falls_back_to_defaults(): void {
		delete_option( 'woocommerce_pos_settings_general' );

		$detector = new Tax_Id_Detector();
		$summary  = $detector->summary();

		$this->assertArrayHasKey( 'plugins', $summary );
		$this->assertArrayHasKey( 'write_map', $summary );
		$this->assertSame( '_billing_vat_number', $summary['write_map'][ Tax_Id_Types::TYPE_EU_VAT ] );
	}
}

/**
 * Test_Tax_Id_Detector class.
 *
 * @internal
 *
 * @coversNothing
 */
class Test_Tax_Id_Detector extends Tax_Id_Detector_Storage_Test_Case {
	/** A failed order scan leaves overrides and defaults available for an hour. */
	public function test_cached_order_scan_that_throws_falls_back_and_waits_an_hour(): void {
		Tax_Id_Detector::reset_request_state();
		delete_transient( 'wcpos_tax_id_order_scan' );

		// Arrange.
		$order = wc_create_order();
		$order->update_meta_data( '_billing_eu_vat_number', 'DE123456789' );
		$order->save();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'cashier' ) ) );
		update_option( 'woocommerce_pos_settings_tax_ids', array( 'write_map' => array( 'eu_vat' => '_my_vat_field' ) ) );
		$scans = 0;
		$fail  = static function () use ( &$scans ) {
			++$scans;
			throw new \Error( 'broken order filter' );
		};
		add_filter( 'woocommerce_order_query_args', $fail );
		try {
			// Act.
			$first  = Tax_Id_Detector::published_meta_keys();
			$second = Tax_Id_Detector::published_meta_keys();

			// Assert.
			$this->assertSame( $first, $second );
			$this->assertContains( '_my_vat_field', $first );
			$this->assertContains( '_billing_cpf', $first );
			$this->assertNotContains( '_billing_eu_vat_number', $first );
			$this->assertSame( 1, $scans );
			$this->assertSame( array(), get_transient( 'wcpos_tax_id_order_scan' ) );
			$timeout = (int) get_option( '_transient_timeout_wcpos_tax_id_order_scan' );
			$this->assertGreaterThan( time(), $timeout );
			$this->assertLessThanOrEqual( time() + HOUR_IN_SECONDS, $timeout );
		} finally {
			remove_filter( 'woocommerce_order_query_args', $fail );
			delete_option( 'woocommerce_pos_settings_tax_ids' );
		}
	}

	/** A broken logging filter must not cause another scan on the next request. */
	public function test_cached_order_scan_that_throws_is_stored_before_logging(): void {
		Tax_Id_Detector::reset_request_state();
		delete_transient( 'wcpos_tax_id_order_scan' );

		// Arrange.
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'cashier' ) ) );
		Logger::reset_dedup_state();
		$scans     = 0;
		$fail_scan = static function () use ( &$scans ) {
			++$scans;
			throw new \Error( 'broken order filter' );
		};
		$log_error = new \Error( 'broken logging filter' );
		$fail_log  = static function () use ( $log_error ) {
			throw $log_error;
		};
		add_filter( 'woocommerce_order_query_args', $fail_scan );
		add_filter( 'wcpos_logging', $fail_log );
		try {
			// Act.
			$caught = null;
			try {
				Tax_Id_Detector::cached_order_scan();
			} catch ( \Error $e ) {
				$caught = $e;
			}

			// Assert.
			$this->assertSame( $log_error, $caught );
			$this->assertSame( array(), get_transient( 'wcpos_tax_id_order_scan' ) );
			$timeout = (int) get_option( '_transient_timeout_wcpos_tax_id_order_scan' );
			$this->assertGreaterThan( time(), $timeout );
			$this->assertLessThanOrEqual( time() + HOUR_IN_SECONDS, $timeout );
			$this->assertSame( array(), Tax_Id_Detector::cached_order_scan() );
			$this->assertSame( 1, $scans );
		} finally {
			remove_filter( 'wcpos_logging', $fail_log );
			remove_filter( 'woocommerce_order_query_args', $fail_scan );
			Logger::reset_dedup_state();
			wp_set_current_user( 0 );
			delete_transient( 'wcpos_tax_id_order_scan' );
		}
	}

	/** Changing settings takes effect while the scan stays warm. */
	public function test_published_meta_keys_warm_scan_applies_settings_change_immediately(): void {
		Tax_Id_Detector::reset_request_state();
		delete_transient( 'wcpos_tax_id_order_scan' );

		// Arrange.
		set_transient( 'wcpos_tax_id_order_scan', array( 'eu_vat' => '_billing_eu_vat_number' ) );
		$this->assertContains( '_billing_eu_vat_number', Tax_Id_Detector::published_meta_keys() );
		try {
			// Act.
			update_option( 'woocommerce_pos_settings_tax_ids', array( 'write_map' => array( 'eu_vat' => '_my_vat_field' ) ) );
			$keys = Tax_Id_Detector::published_meta_keys();

			// Assert.
			$this->assertContains( '_my_vat_field', $keys );
			$this->assertNotContains( '_billing_eu_vat_number', $keys );
		} finally {
			delete_option( 'woocommerce_pos_settings_tax_ids' );
		}
	}

	/** A recognised plugin suppresses the scan even for types it does not claim. */
	public function test_published_meta_keys_active_plugin_ignores_stored_scan(): void {
		Tax_Id_Detector::reset_request_state();
		delete_transient( 'wcpos_tax_id_order_scan' );

		// Arrange.
		$plugins = get_option( 'active_plugins' );
		set_transient( 'wcpos_tax_id_order_scan', array( 'it_cf' => '_billing_codice_fiscale' ) );
		$this->assertContains( '_billing_codice_fiscale', Tax_Id_Detector::published_meta_keys() );
		try {
			// Act.
			update_option( 'active_plugins', array_merge( $plugins, array( 'woocommerce-eu-vat-number/woocommerce-eu-vat-number.php' ) ) );
			$keys = Tax_Id_Detector::published_meta_keys();

			// Assert.
			$this->assertContains( '_billing_cf', $keys );
			$this->assertNotContains( '_billing_codice_fiscale', $keys );
		} finally {
			update_option( 'active_plugins', $plugins );
		}
	}

	/** A recognised plugin leaves the stored scan intact when building the summary. */
	public function test_summary_active_plugin_leaves_stored_scan_alone(): void {
		Tax_Id_Detector::reset_request_state();
		delete_transient( 'wcpos_tax_id_order_scan' );

		// Arrange.
		$plugins = get_option( 'active_plugins' );
		$scan    = array( 'eu_vat' => '_billing_eu_vat_number' );
		set_transient( 'wcpos_tax_id_order_scan', $scan );
		try {
			update_option( 'active_plugins', array_merge( $plugins, array( 'woocommerce-eu-vat-number/woocommerce-eu-vat-number.php' ) ) );

			// Act.
			( new Tax_Id_Detector() )->summary();

			// Assert.
			$this->assertSame( $scan, get_transient( 'wcpos_tax_id_order_scan' ) );
		} finally {
			update_option( 'active_plugins', $plugins );
		}
	}

	/** Both plugin lifecycle hooks invalidate the stored scan. */
	public function test_cached_order_scan_plugin_changes_delete_transient(): void {
		Tax_Id_Detector::reset_request_state();
		delete_transient( 'wcpos_tax_id_order_scan' );

		foreach ( array( 'activated_plugin', 'deactivated_plugin' ) as $hook ) {
			// Arrange.
			set_transient( 'wcpos_tax_id_order_scan', array( 'eu_vat' => '_billing_eu_vat_number' ) );

			// Act.
			do_action( $hook, 'woocommerce-eu-vat-number/woocommerce-eu-vat-number.php', false );

			// Assert.
			$this->assertFalse( get_transient( 'wcpos_tax_id_order_scan' ), $hook );
		}
	}

	/**
	 * Defaults are returned when nothing is detected and no overrides exist.
	 */
	public function test_compose_with_only_defaults(): void {
		$defaults = Tax_Id_Settings::default_write_map();
		$map      = Tax_Id_Detector::compose_write_map( $defaults, array(), array(), array() );

		$this->assertSame( '_billing_vat_number', $map[ Tax_Id_Types::TYPE_EU_VAT ] );
		$this->assertSame( '_billing_cpf', $map[ Tax_Id_Types::TYPE_BR_CPF ] );
		$this->assertSame( '_billing_cnpj', $map[ Tax_Id_Types::TYPE_BR_CNPJ ] );
		$this->assertSame( '_billing_gstin', $map[ Tax_Id_Types::TYPE_IN_GST ] );
	}

	/**
	 * Inferred entries override defaults when present.
	 */
	public function test_compose_with_inferred_overrides(): void {
		$defaults = Tax_Id_Settings::default_write_map();
		$inferred = array( Tax_Id_Types::TYPE_EU_VAT => '_billing_eu_vat_number' );

		$map = Tax_Id_Detector::compose_write_map( $defaults, $inferred, array(), array() );

		$this->assertSame( '_billing_eu_vat_number', $map[ Tax_Id_Types::TYPE_EU_VAT ] );
		// Other types unaffected.
		$this->assertSame( '_billing_cpf', $map[ Tax_Id_Types::TYPE_BR_CPF ] );
	}

	/**
	 * Active plugin claims override inferred entries.
	 */
	public function test_compose_active_plugin_overrides_inferred(): void {
		$defaults = Tax_Id_Settings::default_write_map();
		$inferred = array( Tax_Id_Types::TYPE_EU_VAT => '_billing_eu_vat_number' );
		$active   = array( 'aelia_eu_vat' );

		$map = Tax_Id_Detector::compose_write_map( $defaults, $inferred, $active, array() );

		$this->assertSame( '_eu_vat_data', $map[ Tax_Id_Types::TYPE_EU_VAT ] );
		$this->assertSame( '_eu_vat_data', $map[ Tax_Id_Types::TYPE_GB_VAT ] );
	}

	/**
	 * Brazilian Market plugin claims set CPF and CNPJ keys.
	 */
	public function test_compose_brazilian_market_plugin(): void {
		$defaults = Tax_Id_Settings::default_write_map();
		$active   = array( 'br_market' );

		$map = Tax_Id_Detector::compose_write_map( $defaults, array(), $active, array() );

		$this->assertSame( '_billing_cpf', $map[ Tax_Id_Types::TYPE_BR_CPF ] );
		$this->assertSame( '_billing_cnpj', $map[ Tax_Id_Types::TYPE_BR_CNPJ ] );
	}

	/**
	 * User overrides take precedence over everything else.
	 */
	public function test_compose_user_overrides_win(): void {
		$defaults  = Tax_Id_Settings::default_write_map();
		$inferred  = array( Tax_Id_Types::TYPE_EU_VAT => '_billing_eu_vat_number' );
		$active    = array( 'aelia_eu_vat' );
		$overrides = array( Tax_Id_Types::TYPE_EU_VAT => '_my_custom_vat_key' );

		$map = Tax_Id_Detector::compose_write_map( $defaults, $inferred, $active, $overrides );

		$this->assertSame( '_my_custom_vat_key', $map[ Tax_Id_Types::TYPE_EU_VAT ] );
	}

	/**
	 * Invalid types in overrides are silently dropped.
	 */
	public function test_compose_drops_invalid_override_types(): void {
		$defaults  = Tax_Id_Settings::default_write_map();
		$overrides = array(
			'not_a_real_type'           => '_some_key',
			Tax_Id_Types::TYPE_BR_CPF   => '_my_cpf_key',
		);

		$map = Tax_Id_Detector::compose_write_map( $defaults, array(), array(), $overrides );

		$this->assertArrayNotHasKey( 'not_a_real_type', $map );
		$this->assertSame( '_my_cpf_key', $map[ Tax_Id_Types::TYPE_BR_CPF ] );
	}

	/**
	 * Empty-string override values are ignored (defaults preserved).
	 */
	public function test_compose_ignores_empty_override_values(): void {
		$defaults  = Tax_Id_Settings::default_write_map();
		$overrides = array( Tax_Id_Types::TYPE_BR_CPF => '' );

		$map = Tax_Id_Detector::compose_write_map( $defaults, array(), array(), $overrides );

		$this->assertSame( '_billing_cpf', $map[ Tax_Id_Types::TYPE_BR_CPF ] );
	}

}
