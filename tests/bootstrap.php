<?php

namespace WCPOS\WooCommercePOS\Tests;

use Automattic\WooCommerce\Proxies\LegacyProxy;
use Automattic\WooCommerce\Testing\Tools\CodeHacking\CodeHacker;
use Automattic\WooCommerce\Testing\Tools\CodeHacking\Hacks\BypassFinalsHack;
use Automattic\WooCommerce\Testing\Tools\CodeHacking\Hacks\FunctionsMockerHack;
use Automattic\WooCommerce\Testing\Tools\CodeHacking\Hacks\StaticMockerHack;
use Automattic\WooCommerce\Testing\Tools\DependencyManagement\MockableLegacyProxy;
use WCPOS\WooCommercePOS\Sync\Integrity_Digest;
use WCPOS\WooCommercePOS\Sync\Sync_Journal;
use WCPOS\WooCommercePOS\Sync\Visibility_Observer;

error_reporting( E_ALL );
ini_set( 'display_errors', 1 );

class Bootstrap {
	public $tests_dir;
	public $plugin_dir;
	protected static $instance = null;

	public function __construct() {
		ini_set( 'display_errors', 'on' );
		error_reporting( E_ALL );
		$this->tests_dir  = $this->get_test_dir();
		$this->plugin_dir = \dirname( __DIR__, 1 );

		// Require composer dependencies.
		require_once $this->plugin_dir . '/vendor/autoload.php';
		$this->initialize_code_hacker();

		// Bootstrap WP_Mock to initialize built-in features
		// NOTE: CodeHacker and WP_Mock are not compatible :(
		// WP_Mock::bootstrap();

		// Give access to tests_add_filter() function.
		require_once $this->tests_dir . '/includes/functions.php';

		// Do not try to load JavaScript files from an external URL - this takes a
		// while.
		\define( 'GUTENBERG_LOAD_VENDOR_SCRIPTS', false );

		// The WordPress 7.1 test library's tests_add_filter() calls spl_object_hash(), deprecated in PHP 8.6; drop this mask when the WordPress pin reaches 7.2.
		$error_level = error_reporting();
		error_reporting( $error_level & ~E_DEPRECATED );
		tests_add_filter( 'muplugins_loaded', array( $this, 'block_outbound_http' ) );
		tests_add_filter( 'muplugins_loaded', array( $this, 'manually_load_plugin' ) );
		tests_add_filter( 'muplugins_loaded', array( $this, 'install_woocommerce' ) );
		tests_add_filter( 'muplugins_loaded', array( $this, 'seed_woocommerce_options' ), 20 );
		tests_add_filter( 'muplugins_loaded', array( $this, 'install_font_packs' ), 30 );
		tests_add_filter( 'muplugins_loaded', array( $this, 'install_register_table' ), 30 );
		tests_add_filter( 'muplugins_loaded', array( $this, 'install_fiscal_record_table' ), 30 );
		tests_add_filter( 'wp_loaded', array( $this, 'rebuild_roles_after_installs' ) );

		// Start up the WP testing environment.
		tests_add_filter( 'wp_die_handler', array( $this, 'fail_if_died' ) ); // handle bootstrap errors
		error_reporting( $error_level );
		require $this->tests_dir . '/includes/bootstrap.php';

		// WordPress has just replaced the E_ALL set above: wp-env writes WP_DEBUG false into
		// the tests config, so wp_debug_mode() drops E_NOTICE, E_USER_NOTICE, E_DEPRECATED,
		// E_USER_DEPRECATED, E_STRICT and E_COMPILE_WARNING. Ask for E_ALL again; the
		// Php_Settings_Restore extension captures this level and restores it around every test.
		error_reporting( E_ALL );
		$this->detach_bootstrap_sync_observers();
		$this->includes();

		// re-initialize dependency injection, this needs to be the last operation after everything else is in place.
		// $this->initialize_dependency_injection();

		// Use existing behavior for wp_die during actual test execution.
		remove_filter( 'wp_die_handler', array( $this, 'fail_if_died' ) );
	}

	/**
	 * Determine the tests directory (from a WP dev checkout).
	 */
	public function get_test_dir(): string {
		// Try the WP_TESTS_DIR environment variable first.
		$_tests_dir = getenv( 'WP_TESTS_DIR' );

		// Next, try the WP_PHPUNIT composer package.
		if ( ! $_tests_dir ) {
			$_tests_dir = getenv( 'WP_PHPUNIT__DIR' );
		}

		// See if we're installed inside an existing WP dev instance.
		if ( ! $_tests_dir ) {
			$_try_tests_dir = __DIR__ . '/../../../../../tests/phpunit';
			if ( file_exists( $_try_tests_dir . '/includes/functions.php' ) ) {
				$_tests_dir = $_try_tests_dir;
			}
		}
		// Fallback.
		if ( ! $_tests_dir ) {
			$_tests_dir = '/tmp/wordpress-tests-lib';
		}

		return $_tests_dir;
	}

	/**
	 * The request lane the suite runs on (see manually_load_plugin()).
	 *
	 * A named callback so tests about lane detection can remove exactly this
	 * filter and put it back.
	 */
	public static function default_request_lane(): string {
		return \WCPOS\WooCommercePOS\Services\Request_Lane::REST;
	}

	/**
	 * Refuse every outbound HTTP request the suite does not stub.
	 *
	 * Receipt rendering switches locale, the translation loader then downloads
	 * the real language file from the CDN, and the file lands in WP_LANG_DIR —
	 * outside the per-test transaction, so it outlives the test and changes what
	 * later classes see (Test_I18n_Storefront failed only when a print-job class
	 * ran before it). Priority 1, so a test's own pre_http_request stub at the
	 * default priority still wins by returning its response.
	 */
	public function block_outbound_http(): void {
		add_filter( 'pre_http_request', array( __CLASS__, 'refuse_unstubbed_request' ), 1, 3 );
	}

	/**
	 * @param false|array|\WP_Error $pre  A response another filter already supplied.
	 * @param array                 $args Request arguments (unused).
	 * @param string                $url  Request URL, named in the error.
	 * @return array|\WP_Error
	 */
	public static function refuse_unstubbed_request( $pre, $args, $url ) {
		if ( false !== $pre ) {
			return $pre;
		}
		return new \WP_Error( 'wcpos_tests_http_blocked', 'Outbound HTTP is blocked in the test suite; stub it with pre_http_request: ' . $url );
	}

	/**
	 * Manually load the plugin being tested.
	 */
	public function manually_load_plugin(): void {
		require $this->plugin_dir . '/woocommerce-pos.php';
		require_once $this->plugin_dir . '/includes/wcpos-functions.php';

		// PHPUnit has no REQUEST_URI and no admin screen, which Request_Lane
		// reads as a storefront page — where Init constructs only the always-on
		// services. The suite exercises the full object graph the POS and its
		// REST clients see, so pin the REST lane; tests about lane detection
		// remove this filter and restore it.
		add_filter( 'wcpos_request_lane', array( __CLASS__, 'default_request_lane' ) );

		// StaticMockerHack rewrites short class names and falls back through the
		// global name. Alias the namespaced identity brain so unmocked methods keep
		// calling the real implementation while focused tests spy on ensure_uuid().
		if ( ! class_exists( 'Pos_Uuid', false ) ) {
			class_alias( \WCPOS\WooCommercePOS\Sync\Pos_Uuid::class, 'Pos_Uuid' );
		}
	}

	/**
	 * Install WooCommerce.
	 */
	public function install_woocommerce(): void {
		require $this->plugin_dir . '/../woocommerce/woocommerce.php';
		// Clean existing install first.
		// define( 'WP_UNINSTALL_PLUGIN', true );
		// define( 'WC_REMOVE_ALL_DATA', true );
		// require dirname( dirname( __FILE__ ) ) . '/../woocommerce/uninstall.php';
		// WC_Install::install();
		// echo esc_html( 'Installing WooCommerce...' . PHP_EOL );
	}

	/**
	 * Seed the WooCommerce options that must already exist when post types register.
	 *
	 * WC_Install::check_version() — which creates WooCommerce's options — and
	 * WC_Post_Types::register_post_types() are BOTH on init:5, and the post types
	 * win that race on the suite's only boot. So `woocommerce_enable_coupons` is
	 * still unset when WooCommerce decides whether to register `shop_coupon`
	 * (class-wc-post-types.php: `if ( 'yes' === get_option( 'woocommerce_enable_coupons' ) )`),
	 * and the coupon post type is missing for the entire run — something that never
	 * happens on a real site, where the next page load registers it.
	 *
	 * That silently invalidates every coupon capability test: wc_rest_check_post_permissions()
	 * returns false for an unregistered post type no matter what the user holds, so
	 * "coupon writes are denied" assertions pass vacuously. Seed the option here, before
	 * init, so the suite sees the post type a real site has.
	 */
	public function seed_woocommerce_options(): void {
		add_option( 'woocommerce_enable_coupons', 'yes' );
	}

	/**
	 * Install the receipt font pack the way a real site has it after the
	 * background job ran. Nothing in the request path downloads fonts any more,
	 * so without this the raster support probe reads as unsupported for the
	 * whole run and every cloud-print media-type expectation loses `image/png`.
	 * The checkout ships the pack, so this is a local copy, not a download.
	 */
	public function install_register_table(): void {
		// Create the sessions table before the per-test transactions begin: dbDelta is
		// DDL, and a CREATE TABLE inside a test commits that test's transaction. The
		// register itself is the wcpos_register option, minted on first read.
		( new \WCPOS\WooCommercePOS\Services\Register_Session_Store() )->install();
	}

	/** Install fiscal history before per-test transactions; dbDelta is DDL. */
	public function install_fiscal_record_table(): void {
		( new \WCPOS\WooCommercePOS\Services\Fiscal_Record_Store() )->install();
	}

	/**
	 * Install the receipt font pack the way a real site has it after the
	 * background job ran.
	 */
	public function install_font_packs(): void {
		( new \WCPOS\WooCommercePOS\Services\Font_Pack_Loader() )->ensure_all();
	}

	/**
	 * Rebuild the roles global once every install in the boot has run.
	 *
	 * On a fresh test database WooCommerce installs itself at init:5 and grants
	 * its capabilities through WP_Roles::add_cap(), which updates WP_Roles::$roles
	 * and the wp_user_roles option but never the WP_Role objects that
	 * WP_User::get_role_caps() reads through get_role() (core trac #28374). The
	 * wordpress-develop test installer used to hand the pre-drop roles object to
	 * populate_roles(), which wrote wp-env's activated roles back and hid this;
	 * trunk now discards that object before populating, so every RC/beta lane
	 * (wp-env pairs those cores with the trunk library) ran with role objects
	 * that held no WooCommerce capability and answered every REST request 403.
	 *
	 * Dropping the global after wp_loaded rebuilds the objects from the option,
	 * which by then carries WooCommerce's caps and the plugin's own. It is the
	 * same idiom WooCommerce's test bootstrap uses after WC_Install::install().
	 */
	public function rebuild_roles_after_installs(): void {
		unset( $GLOBALS['wp_roles'] );
		wp_roles();
	}

	/**
	 * Load the WooCommerce test framework so we can reuse some of its functionality.
	 */
	public function includes(): void {
		require_once $this->plugin_dir . '/tests/framework/wp-http-testcase.php';
		require_once $this->plugin_dir . '/tests/framework/class-wc-unit-test-case.php';
		require_once $this->plugin_dir . '/tests/framework/class-wc-rest-unit-test-case.php';
		require_once $this->plugin_dir . '/tests/framework/class-wc-unit-test-factory.php';
		require_once $this->plugin_dir . '/tests/framework/class-wp-test-spy-rest-server.php';

		// Helpers
		require_once $this->plugin_dir . '/tests/Helpers/reflection-access.php';
		require_once $this->plugin_dir . '/tests/Helpers/ProductHelper.php';
		require_once $this->plugin_dir . '/tests/Helpers/OrderHelper.php';
		require_once $this->plugin_dir . '/tests/Helpers/CustomerHelper.php';
		require_once $this->plugin_dir . '/tests/Helpers/CouponHelper.php';
		require_once $this->plugin_dir . '/tests/Helpers/ShippingHelper.php';
		require_once $this->plugin_dir . '/tests/Helpers/HPOSToggleTrait.php';
		require_once $this->plugin_dir . '/tests/Helpers/EmailHelper.php';
		require_once $this->plugin_dir . '/tests/Helpers/FakeMutationStore.php';
		require_once $this->plugin_dir . '/tests/Helpers/Money_Route_Envelope.php';
		require_once $this->plugin_dir . '/tests/Helpers/Ledger_Seed.php';
		require_once $this->plugin_dir . '/tests/Helpers/Register_Sale.php';
		require_once $this->plugin_dir . '/tests/Helpers/Adopt_Refund_Test_Gateway.php';

		// Tripwire: plugin code touching ORDER meta via get/update/add/delete_post_meta()
		// fails the test with a LogicException naming the file and line. Order meta lives
		// in wc_orders_meta on HPOS, where the post-meta API silently reads nothing.
		require_once $this->plugin_dir . '/tests/Helpers/Order_Postmeta_Guard.php';
		\WCPOS\WooCommercePOS\Tests\Helpers\Order_Postmeta_Guard::install();

		// Tripwire: plugin code saving a post or a WooCommerce object from inside a
		// WordPress or WooCommerce save, status-transition, stock or checkout hook fails the
		// test naming the file, line and hook. #2371 double-reduced stock this way.
		require_once $this->plugin_dir . '/tests/Helpers/Save_Reentry_Guard.php';
		\WCPOS\WooCommercePOS\Tests\Helpers\Save_Reentry_Guard::install();
	}

	/**
	 * Adds a wp_die handler for use during tests.
	 *
	 * If bootstrap.php triggers wp_die, it will not cause the script to fail. This
	 * means that tests will look like they passed even though they should have
	 * failed. So we throw an exception if WordPress dies during test setup. This
	 * way the failure is observable.
	 *
	 * @param string|WP_Error $message The error message.
	 *
	 * @throws Exception When a `wp_die()` occurs.
	 */
	public function fail_if_died( $message ): void {
		if ( is_wp_error( $message ) ) {
			$message = $message->get_error_message();
		}

		throw new \Exception( 'WordPress died: ' . $message );
	}

	/**
	 * Keep the one-process suite isolated from observers attached during bootstrap.
	 */
	private function detach_bootstrap_sync_observers(): void {
		global $wp_filter;

		foreach ( $wp_filter as $hook_name => $hook ) {
			foreach ( $hook->callbacks as $priority => $callbacks ) {
				foreach ( $callbacks as $callback ) {
					$function = $callback['function'];
					if ( ! \is_array( $function ) || ! isset( $function[0] ) || ( ! $function[0] instanceof Sync_Journal && ! $function[0] instanceof Integrity_Digest && ! $function[0] instanceof Visibility_Observer ) ) {
						continue;
					}

					remove_filter( $hook_name, $function, $priority );
				}
			}
		}
	}

	public static function instance() {
		if ( \is_null( self::$instance ) ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Initialize the code hacker.
	 *
	 * @throws Exception Error when initializing one of the hacks.
	 */
	private function initialize_code_hacker(): void {
		require_once $this->plugin_dir . '/tests/Tools/CodeHacking/Hacks/CodeHack.php';
		require_once $this->plugin_dir . '/tests/Tools/CodeHacking/Hacks/BypassFinalsHack.php';
		require_once $this->plugin_dir . '/tests/Tools/CodeHacking/Hacks/FunctionsMockerHack.php';
		require_once $this->plugin_dir . '/tests/Tools/CodeHacking/Hacks/StaticMockerHack.php';
		require_once $this->plugin_dir . '/tests/Tools/CodeHacking/CodeHacker.php';

		/*
		 * I can't get CodeHacker to work with my includes
		 * But it needs to be here otherwise I can't use the WC TEST Helpers
		 *
		 * Why is everything in WordPress such a fucking nightmare to work with?
		 */
		CodeHacker::initialize( array( __DIR__ . '/../includes/' ) );

		$replaceable_functions = include_once __DIR__ . '/mockable-functions.php';
		if ( ! empty( $replaceable_functions ) ) {
			FunctionsMockerHack::initialize( $replaceable_functions );
			CodeHacker::add_hack( FunctionsMockerHack::get_hack_instance() );
		}

		$mockable_static_classes = include_once __DIR__ . '/classes-with-mockable-static-methods.php';
		if ( ! empty( $mockable_static_classes ) ) {
			StaticMockerHack::initialize( $mockable_static_classes );
			CodeHacker::add_hack( StaticMockerHack::get_hack_instance() );
		}

		CodeHacker::add_hack( new BypassFinalsHack() );

		CodeHacker::enable();
	}

	/*
	 * Re-initialize the dependency injection engine.
	 *
	 * This adjusts the container for testing, enabling the use of mockable proxies and other test-specific overrides.
	 */
	// private function initialize_dependency_injection(): void {
	// Check if WooCommerce provides a testing container.
	// if ( ! class_exists( \Automattic\WooCommerce\Internal\DependencyManagement\TestingContainer::class ) ) {
	// throw new \Exception( 'TestingContainer class is not available in the current WooCommerce version.' );
	// }

	// Create a new TestingContainer instance.
	// $testing_container = new \Automattic\WooCommerce\Internal\DependencyManagement\TestingContainer();

	// Replace the legacy proxy with a mockable version for testing.
	// $testing_container->register(
	// LegacyProxy::class,
	// function () {
	// return new MockableLegacyProxy();
	// }
	// );

	// Replace the global WooCommerce container with the testing container.
	// \Automattic\WooCommerce\Container::set( $testing_container );

	// Store the container globally for test access if necessary.
	// $GLOBALS['wc_container'] = $testing_container;
	// }
}

Bootstrap::instance();
