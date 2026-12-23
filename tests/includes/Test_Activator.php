<?php
/**
 * Tests for the Activator class.
 *
 * @package WCPOS\WooCommercePOS\Tests
 */

namespace WCPOS\WooCommercePOS\Tests;

use ReflectionClass;
use WP_UnitTestCase;
use WCPOS\WooCommercePOS\Activator;
use WCPOS\WooCommercePOS\Admin\Consent;
use WCPOS\WooCommercePOS\Services\Font_Pack_Loader;
use WCPOS\WooCommercePOS\Services\Permission_Registry;

/**
 * Tests for Activator behavior.
 *
 * @internal
 *
 * @coversDefaultClass \WCPOS\WooCommercePOS\Activator
 */
class Test_Activator extends WP_UnitTestCase {
	/**
	 * DB version option key.
	 */
	private const DB_VERSION_OPTION = 'woocommerce_pos_db_version';

	/**
	 * DB upgrade lock option key (WP_Upgrader appends ".lock").
	 */
	private const DB_UPGRADE_LOCK_OPTION = 'woocommerce_pos_db_upgrade_lock.lock';

	/**
	 * Role capabilities fingerprint option key.
	 */
	private const ROLE_CAPS_FINGERPRINT_OPTION = 'woocommerce_pos_role_caps_fingerprint';

	/**
	 * Last synced role capability names.
	 */
	private const ROLE_CAPS_SYNCED_OPTION = 'woocommerce_pos_role_caps_synced';

	/**
	 * Latch of the update plan the plan tests register, as Pro registers its own.
	 */
	private const PLAN_LATCH_OPTION = 'wcpos_test_plan_db_version';

	/**
	 * Update files written by the plan tests, removed in tearDown.
	 *
	 * @var string[]
	 */
	private $plan_files = array();

	/**
	 * Reset options and hooks before each test.
	 */
	public function setUp(): void {
		parent::setUp();
		delete_option( self::DB_VERSION_OPTION );
		delete_option( self::DB_UPGRADE_LOCK_OPTION );
		// Steady state: fingerprint current and a snapshot present. A missing
		// snapshot is itself a reason to sync, so tests that want that delete it.
		update_option(
			self::ROLE_CAPS_SYNCED_OPTION,
			array(
				'cashier'       => array(),
				'administrator' => array(),
				'shop_manager'  => array(),
			),
			false
		);
		update_option( self::ROLE_CAPS_FINGERPRINT_OPTION, $this->role_caps_fingerprint(), false );
		// These tests pin the PLUGIN-version upgrade mechanics. Latch the sync
		// schema so an unlatched sync store does not co-trigger version_check —
		// the sync-triggered path has its own coverage in Sync\Test_Sync_Install.
		update_option( \WCPOS\WooCommercePOS\Sync\Api::SCHEMA_OPTION, \WCPOS\WooCommercePOS\Sync\Api::SCHEMA_VERSION, false );
		remove_all_actions( 'woocommerce_init' );
		remove_all_actions( 'shutdown' );
	}

	/**
	 * Reset options and hooks after each test.
	 */
	public function tearDown(): void {
		Permission_Registry::reset_test_entries();
		remove_role( 'wcpos_test_pos_role' );
		remove_role( 'wcpos_test_other_role' );
		delete_option( self::DB_VERSION_OPTION );
		delete_option( self::DB_UPGRADE_LOCK_OPTION );
		delete_option( self::ROLE_CAPS_FINGERPRINT_OPTION );
		delete_option( self::ROLE_CAPS_SYNCED_OPTION );
		remove_all_actions( 'init' );
		remove_all_actions( 'woocommerce_init' );
		remove_all_actions( 'shutdown' );
		$plans = new \ReflectionProperty( Activator::class, 'update_plans' );
		wcpos_tests_reflection_access( $plans );
		$plans->setValue( null, array() );
		delete_option( self::PLAN_LATCH_OPTION );
		foreach ( $this->plan_files as $file ) {
			wp_delete_file( $file );
		}
		unset( $GLOBALS['wcpos_test_plan_runs'] );
		unset( $GLOBALS['wp_user_roles'] );
		global $wp_roles;
		$wp_roles = new \WP_Roles(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- restoring role state after capability tests.
		parent::tearDown();
	}

	/**
	 * Cashiers can create and edit catalog records by default, but cannot delete them.
	 *
	 * @covers ::create_pos_roles
	 */
	public function test_cashier_role_defaults_allow_catalog_create_and_edit_without_delete(): void {
		remove_role( 'cashier' );

		$activator       = new Activator();
		$reflection      = new ReflectionClass( $activator );
		$create_pos_roles = $reflection->getMethod( 'create_pos_roles' );
		wcpos_tests_reflection_access( $create_pos_roles );
		$create_pos_roles->invoke( $activator );

		$role = get_role( 'cashier' );
		$this->assertNotNull( $role );
		foreach (
			array(
				'manage_woocommerce_pos_cash',
				'view_woocommerce_pos_reports',
				'publish_products',
				'edit_product',
				'edit_products',
				'edit_published_products',
				'edit_private_products',
				'edit_others_products',
				'publish_shop_coupons',
				'edit_shop_coupons',
				'edit_published_shop_coupons',
				'edit_private_shop_coupons',
				'edit_others_shop_coupons',
			) as $capability
		) {
			$this->assertTrue( $role->has_cap( $capability ), $capability );
		}

		foreach ( array_keys( $role->capabilities ) as $capability ) {
			$this->assertFalse( 0 === strpos( $capability, 'delete_' ), $capability );
		}
	}

	/**
	 * Re-syncing the cashier role removes the obsolete customer-create capability.
	 *
	 * @covers ::create_pos_roles
	 */
	public function test_cashier_role_resync_removes_obsolete_customer_create_capability(): void {
		// Arrange.
		$active_capability   = version_compare( WC_VERSION, '9.9', '>=' ) ? 'create_customers' : 'promote_users';
		$obsolete_capability = 'create_customers' === $active_capability ? 'promote_users' : 'create_customers';
		$cashier             = get_role( 'cashier' );
		$this->assertNotNull( $cashier );
		$cashier->add_cap( $obsolete_capability );

		// Act.
		( new Activator() )->single_activate( false );

		// Assert.
		$cashier = get_role( 'cashier' );
		$this->assertNotNull( $cashier );
		$this->assertTrue( $cashier->has_cap( $active_capability ) );
		$this->assertFalse( $cashier->has_cap( $obsolete_capability ) );
	}

	/**
	 * A failed role-option write leaves the fingerprint stale so activation retries.
	 *
	 * @covers ::single_activate
	 */
	public function test_single_activate_when_role_write_fails_does_not_update_fingerprint(): void {
		// Arrange.
		$activator = new Activator();
		$activator->single_activate( false );
		$cashier = get_role( 'cashier' );
		$this->assertNotNull( $cashier );
		$cashier->remove_cap( 'manage_product_terms' );
		update_option( self::ROLE_CAPS_FINGERPRINT_OPTION, 'stale' );

		$reject_role_update = static function ( $value, $old_value ) {
			return $old_value;
		};
		$role_option        = wp_roles()->role_key;
		add_filter( "pre_update_option_{$role_option}", $reject_role_update, 10, 2 );

		// Act.
		$activator->single_activate( false );
		remove_filter( "pre_update_option_{$role_option}", $reject_role_update, 10 );

		// Assert.
		$this->assertEquals( 'stale', get_option( self::ROLE_CAPS_FINGERPRINT_OPTION ) );
	}

	/**
	 * A stale role-capabilities fingerprint re-syncs roles without a version bump.
	 *
	 * @covers ::role_caps_fingerprint
	 * @covers ::version_check
	 */
	public function test_role_caps_fingerprint_mismatch_with_current_version_resyncs_caps_and_updates_fingerprint(): void {
		// Arrange.
		remove_all_actions( 'init' );
		$activator = new Activator();
		$activator->single_activate( false );
		delete_option( self::ROLE_CAPS_SYNCED_OPTION );
		$cashier = get_role( 'cashier' );
		$this->assertNotNull( $cashier );
		$cashier->remove_cap( 'manage_product_terms' );
		update_option( self::DB_VERSION_OPTION, \WCPOS\WooCommercePOS\VERSION );
		update_option( self::ROLE_CAPS_FINGERPRINT_OPTION, 'stale' );

		$reflection    = new ReflectionClass( $activator );
		$version_check = $reflection->getMethod( 'version_check' );
		wcpos_tests_reflection_access( $version_check );

		// Act.
		$version_check->invoke( $activator );
		do_action( 'init' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress lifecycle hook under test.

		// Assert.
		$cashier = get_role( 'cashier' );
		$this->assertNotNull( $cashier );
		foreach ( array( 'administrator', 'shop_manager' ) as $slug ) {
			foreach ( array( 'manage_woocommerce_pos_cash', 'view_woocommerce_pos_reports', 'manage_woocommerce_pos_closures', 'reassign_woocommerce_pos_sales' ) as $capability ) {
				$this->assertTrue( get_role( $slug )->has_cap( $capability ), $capability );
			}
		}
		$definition = $reflection->getMethod( 'role_capability_definition' );
		wcpos_tests_reflection_access( $definition );
		foreach ( array_keys( $definition->invoke( null )['cashier'] ) as $capability ) {
			$this->assertTrue( $cashier->has_cap( $capability ), $capability );
		}
		$this->assertEquals(
			$this->role_caps_fingerprint(),
			get_option( self::ROLE_CAPS_FINGERPRINT_OPTION )
		);
	}

	/**
	 * Upgrades preserve capability removals made by the merchant.
	 *
	 * @covers ::version_check
	 */
	public function test_version_upgrade_does_not_regrant_capability_removed_from_cashier_role(): void {
		// Arrange.
		remove_all_actions( 'init' );
		$activator = new Activator();
		$activator->single_activate( false );
		get_role( 'cashier' )->remove_cap( 'edit_products' );
		update_option( self::DB_VERSION_OPTION, '1.10.0' );
		update_option( self::ROLE_CAPS_FINGERPRINT_OPTION, $this->role_caps_fingerprint() );
		$reflection    = new ReflectionClass( $activator );
		$version_check = $reflection->getMethod( 'version_check' );
		wcpos_tests_reflection_access( $version_check );
		$definition = $reflection->getMethod( 'role_capability_definition' );
		wcpos_tests_reflection_access( $definition );

		// Act.
		$version_check->invoke( $activator );
		do_action( 'init' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress lifecycle hook under test.

		// Assert.
		$this->assertFalse( get_role( 'cashier' )->has_cap( 'edit_products' ) );
		$this->assertSame( $this->role_caps_fingerprint(), get_option( self::ROLE_CAPS_FINGERPRINT_OPTION ) );
		$this->assertSame(
			array_merge( array( 'access_woocommerce_pos' ), array_keys( $definition->invoke( null )['cashier'] ) ),
			get_option( self::ROLE_CAPS_SYNCED_OPTION )['cashier']
		);
	}

	/**
	 * Upgrades grant new defaults without repairing merchant-removed defaults.
	 *
	 * @covers ::version_check
	 */
	public function test_version_upgrade_grants_capability_new_to_the_definition(): void {
		// Arrange.
		remove_all_actions( 'init' );
		$activator = new Activator();
		$activator->single_activate( false );
		$synced            = get_option( self::ROLE_CAPS_SYNCED_OPTION );
		$synced['cashier'] = array_values( array_diff( $synced['cashier'], array( 'manage_product_terms' ) ) );
		update_option( self::ROLE_CAPS_SYNCED_OPTION, $synced );
		get_role( 'cashier' )->remove_cap( 'manage_product_terms' );
		get_role( 'cashier' )->remove_cap( 'edit_products' );
		update_option( self::DB_VERSION_OPTION, '1.10.0' );
		update_option( self::ROLE_CAPS_FINGERPRINT_OPTION, $this->role_caps_fingerprint() );
		$reflection    = new ReflectionClass( $activator );
		$version_check = $reflection->getMethod( 'version_check' );
		wcpos_tests_reflection_access( $version_check );

		// Act.
		$version_check->invoke( $activator );
		do_action( 'init' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress lifecycle hook under test.

		// Assert.
		$this->assertTrue( get_role( 'cashier' )->has_cap( 'manage_product_terms' ) );
		$this->assertFalse( get_role( 'cashier' )->has_cap( 'edit_products' ) );
	}

	/** New permissions are introduced once to every role with POS access. */
	public function test_version_upgrade_grants_introduced_capability_once_to_every_role_with_pos_access(): void {
		remove_all_actions( 'init' );
		$activator = new Activator();
		$activator->single_activate( false );
		add_role(
			'wcpos_test_pos_role',
			'Test POS role',
			array(
				'read' => true,
				'access_woocommerce_pos' => true,
			)
		);
		add_role( 'wcpos_test_other_role', 'Test other role', array( 'read' => true ) );
		Permission_Registry::add_test_entry( array( 'capability' => 'wcpos_test_new_cap' ) );
		update_option( self::DB_VERSION_OPTION, '1.10.0' );
		$reflection    = new ReflectionClass( $activator );
		$version_check = $reflection->getMethod( 'version_check' );
		wcpos_tests_reflection_access( $version_check );

		$version_check->invoke( $activator );
		do_action( 'init' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress lifecycle hook under test.

		foreach ( array( 'administrator', 'shop_manager', 'cashier', 'wcpos_test_pos_role' ) as $role ) {
			$this->assertTrue( get_role( $role )->has_cap( 'wcpos_test_new_cap' ), $role );
		}
		$this->assertFalse( get_role( 'wcpos_test_other_role' )->has_cap( 'wcpos_test_new_cap' ) );
		$this->assertSame( '2.1.0', get_option( self::ROLE_CAPS_SYNCED_OPTION )['_introduced']['wcpos_test_new_cap'] );
	}

	/** A later upgrade preserves an owner's removal of an introduced permission. */
	public function test_version_upgrade_does_not_regrant_introduced_capability_the_owner_removed(): void {
		remove_all_actions( 'init' );
		$activator = new Activator();
		$activator->single_activate( false );
		add_role(
			'wcpos_test_pos_role',
			'Test POS role',
			array(
				'read' => true,
				'access_woocommerce_pos' => true,
			)
		);
		add_role( 'wcpos_test_other_role', 'Test other role', array( 'read' => true ) );
		Permission_Registry::add_test_entry( array( 'capability' => 'wcpos_test_new_cap' ) );
		update_option( self::DB_VERSION_OPTION, '1.10.0' );
		$reflection    = new ReflectionClass( $activator );
		$version_check = $reflection->getMethod( 'version_check' );
		wcpos_tests_reflection_access( $version_check );
		$version_check->invoke( $activator );
		do_action( 'init' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress lifecycle hook under test.
		$this->assertTrue( get_role( 'cashier' )->has_cap( 'wcpos_test_new_cap' ) );
		get_role( 'cashier' )->remove_cap( 'wcpos_test_new_cap' );
		remove_all_actions( 'init' );
		delete_option( self::DB_UPGRADE_LOCK_OPTION );
		update_option( self::DB_VERSION_OPTION, '1.10.0' );
		update_option( self::ROLE_CAPS_FINGERPRINT_OPTION, 'stale' );

		$version_check->invoke( $activator );
		do_action( 'init' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress lifecycle hook under test.

		$this->assertFalse( get_role( 'cashier' )->has_cap( 'wcpos_test_new_cap' ) );
	}

	/** Split permissions follow the source grant, even when listed as defaults. */
	public function test_version_upgrade_grants_split_capability_only_to_roles_holding_its_parent(): void {
		remove_all_actions( 'init' );
		$activator = new Activator();
		$activator->single_activate( false );
		get_role( 'cashier' )->remove_cap( 'manage_woocommerce_pos_cash' );
		Permission_Registry::add_test_entry(
			array(
				'capability' => 'wcpos_test_split_cap',
				'split_from' => 'manage_woocommerce_pos_cash',
				'defaults'   => array( 'administrator', 'shop_manager', 'cashier' ),
			)
		);
		update_option( self::DB_VERSION_OPTION, '1.10.0' );
		$reflection    = new ReflectionClass( $activator );
		$version_check = $reflection->getMethod( 'version_check' );
		wcpos_tests_reflection_access( $version_check );

		$version_check->invoke( $activator );
		do_action( 'init' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress lifecycle hook under test.

		$this->assertTrue( get_role( 'shop_manager' )->has_cap( 'wcpos_test_split_cap' ) );
		$this->assertFalse( get_role( 'cashier' )->has_cap( 'wcpos_test_split_cap' ) );
	}

	/** Seeding the legacy marker does not repair grants removed by the owner. */
	public function test_first_marker_run_records_legacy_capabilities_without_granting(): void {
		remove_all_actions( 'init' );
		$activator = new Activator();
		$activator->single_activate( false );
		$synced = get_option( self::ROLE_CAPS_SYNCED_OPTION );
		unset( $synced['_introduced'] );
		update_option( self::ROLE_CAPS_SYNCED_OPTION, $synced );
		get_role( 'cashier' )->remove_cap( 'edit_products' );
		update_option( self::DB_VERSION_OPTION, '1.10.0' );
		$reflection    = new ReflectionClass( $activator );
		$version_check = $reflection->getMethod( 'version_check' );
		wcpos_tests_reflection_access( $version_check );

		$version_check->invoke( $activator );
		do_action( 'init' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress lifecycle hook under test.

		$this->assertFalse( get_role( 'cashier' )->has_cap( 'edit_products' ) );
		foreach ( Permission_Registry::entries() as $entry ) {
			$this->assertSame( $entry['introduced'], get_option( self::ROLE_CAPS_SYNCED_OPTION )['_introduced'][ $entry['capability'] ] );
		}
		$this->assertSame( '2.0.0', get_option( self::ROLE_CAPS_SYNCED_OPTION )['_introduced']['edit_products'] );
	}

	/** An upgrade from a 2.1 marker grants view_woocommerce_pos_costs once, never after removal. */
	public function test_upgrade_from_two_point_one_marker_grants_costs_once_and_not_after_removal(): void {
		$activator = new Activator();
		$this->arrange_two_point_one_install( $activator );

		$activator->single_activate( false, false );

		foreach ( array( 'administrator', 'shop_manager', 'cashier' ) as $role ) {
			$this->assertTrue( get_role( $role )->has_cap( 'view_woocommerce_pos_costs' ), $role );
		}
		$this->assertSame( '2.1.0', get_option( self::ROLE_CAPS_SYNCED_OPTION )['_introduced']['view_woocommerce_pos_costs'] );
		get_role( 'cashier' )->remove_cap( 'view_woocommerce_pos_costs' );
		update_option( self::ROLE_CAPS_FINGERPRINT_OPTION, 'stale' );

		$activator->single_activate( false, false );

		$this->assertFalse( get_role( 'cashier' )->has_cap( 'view_woocommerce_pos_costs' ) );
		$this->assertTrue( get_role( 'shop_manager' )->has_cap( 'view_woocommerce_pos_costs' ) );
	}

	/** Upgrading a 2.1 site grants and records the four page permissions. */
	public function test_version_upgrade_grants_page_permissions_to_pos_roles(): void {
		$activator = new Activator();
		$this->arrange_two_point_one_install( $activator );
		$capabilities = array(
			'view_woocommerce_pos_settings',
			'view_woocommerce_pos_health',
			'view_woocommerce_pos_orders_page',
			'view_woocommerce_pos_customers_page',
		);

		$activator->single_activate( false, false );

		$marker = get_option( self::ROLE_CAPS_SYNCED_OPTION )['_introduced'];
		foreach ( $capabilities as $capability ) {
			foreach ( array( 'administrator', 'shop_manager', 'cashier' ) as $role ) {
				$this->assertSame( true, get_role( $role )->has_cap( $capability ), $role . ': ' . $capability );
			}
			$this->assertSame( '2.1.0', $marker[ $capability ] );
		}
	}

	/** Upgrading a 2.1 site grants and records the eleven 2.1.0 rows that are not splits. */
	public function test_version_upgrade_grants_new_action_rows_to_every_pos_role(): void {
		$activator = new Activator();
		$this->arrange_two_point_one_install( $activator );
		$capabilities = array(
			'apply_woocommerce_pos_discounts',
			'edit_woocommerce_pos_prices',
			'apply_woocommerce_pos_coupons',
			'add_woocommerce_pos_custom_lines',
			'edit_woocommerce_pos_taxes',
			'void_woocommerce_pos_sales',
			'refund_woocommerce_pos_sales',
			'reopen_woocommerce_pos_sales',
			'edit_woocommerce_pos_order_status',
			'view_others_woocommerce_pos_sales',
			'view_woocommerce_pos_customer_details',
		);

		$activator->single_activate( false, false );

		$marker = get_option( self::ROLE_CAPS_SYNCED_OPTION )['_introduced'];
		foreach ( $capabilities as $capability ) {
			foreach ( array( 'administrator', 'shop_manager', 'cashier' ) as $role ) {
				$this->assertSame( true, get_role( $role )->has_cap( $capability ), $role . ': ' . $capability );
			}
			$this->assertSame( '2.1.0', $marker[ $capability ] );
		}
	}

	/**
	 * A split reaches only the roles that held its parent when a 2.1 site upgrades.
	 *
	 * @dataProvider split_rows
	 *
	 * @param string $capability Split capability.
	 * @param string $parent     Capability it was split from.
	 * @param string $restricted Role the parent is removed from before the upgrade.
	 */
	public function test_version_upgrade_keeps_a_restricted_role_restricted_for_each_split( string $capability, string $parent, string $restricted ): void {
		$activator = new Activator();
		$this->arrange_two_point_one_install( $activator );
		get_role( $restricted )->remove_cap( $parent );

		$activator->single_activate( false, false );

		$this->assertSame( false, get_role( $restricted )->has_cap( $parent ), $restricted . ': ' . $parent );
		$this->assertSame( false, get_role( $restricted )->has_cap( $capability ), $restricted . ': ' . $capability );
		foreach ( array_diff( array( 'administrator', 'shop_manager', 'cashier' ), array( $restricted ) ) as $role ) {
			$this->assertSame( true, get_role( $role )->has_cap( $capability ), $role . ': ' . $capability );
		}
		$this->assertSame( '2.1.0', get_option( self::ROLE_CAPS_SYNCED_OPTION )['_introduced'][ $capability ] );
	}

	/**
	 * Each 2.1.0 split, its parent, and the role that loses the parent.
	 *
	 * @return array<string,array{string,string,string}>
	 */
	public function split_rows(): array {
		return array(
			'stock'         => array( 'edit_woocommerce_pos_stock', 'edit_products', 'cashier' ),
			'drawer'        => array( 'open_woocommerce_pos_drawer', 'manage_woocommerce_pos_cash', 'cashier' ),
			'expected cash' => array( 'view_woocommerce_pos_expected_cash', 'view_woocommerce_pos_reports', 'shop_manager' ),
			'category edit' => array( 'edit_product_terms', 'manage_product_terms', 'cashier' ),
		);
	}

	/** An upgrade gives category editing to a custom POS role that can read categories. */
	public function test_category_edit_grant_pos_role_with_manage_product_terms_gains_edit_product_terms(): void {
		$activator = new Activator();
		$this->arrange_two_point_one_install( $activator );
		add_role(
			'wcpos_test_pos_role',
			'Test POS role',
			array(
				'read'                   => true,
				'access_woocommerce_pos' => true,
				'manage_product_terms'   => true,
			)
		);

		$activator->single_activate( false, false );

		$this->assertTrue( get_role( 'wcpos_test_pos_role' )->has_cap( 'edit_product_terms' ) );
		$this->assertSame( '2.1.0', get_option( self::ROLE_CAPS_SYNCED_OPTION )['_introduced']['edit_product_terms'] );
	}

	/** An upgrade leaves a non-POS role's WooCommerce category setup alone. */
	public function test_category_edit_grant_non_pos_role_with_manage_product_terms_does_not_gain_edit_product_terms(): void {
		$activator = new Activator();
		$this->arrange_two_point_one_install( $activator );
		add_role(
			'wcpos_test_other_role',
			'Test other role',
			array(
				'read'                 => true,
				'manage_product_terms' => true,
			)
		);

		$activator->single_activate( false, false );

		$this->assertFalse( get_role( 'wcpos_test_other_role' )->has_cap( 'edit_product_terms' ) );
		$this->assertTrue( get_role( 'wcpos_test_other_role' )->has_cap( 'manage_product_terms' ) );
		$this->assertSame( '2.1.0', get_option( self::ROLE_CAPS_SYNCED_OPTION )['_introduced']['edit_product_terms'] );
	}

	/** A fresh install gives the default roles the same category capabilities as before the POS-only condition. */
	public function test_category_edit_grant_fresh_install_defaults_unchanged(): void {
		delete_option( self::ROLE_CAPS_SYNCED_OPTION );
		delete_option( self::ROLE_CAPS_FINGERPRINT_OPTION );
		remove_role( 'cashier' );

		( new Activator() )->single_activate( false );

		$actual = array();
		foreach ( array( 'administrator', 'shop_manager', 'cashier' ) as $role ) {
			foreach ( array( 'edit_product_terms', 'manage_product_terms' ) as $capability ) {
				$actual[ $role ][ $capability ] = get_role( $role )->has_cap( $capability );
			}
		}
		$expected = array(
			'administrator' => array(
				'edit_product_terms'   => true,
				'manage_product_terms' => true,
			),
			'shop_manager'  => array(
				'edit_product_terms'   => true,
				'manage_product_terms' => true,
			),
			'cashier'       => array(
				'edit_product_terms'   => true,
				'manage_product_terms' => true,
			),
		);
		$this->assertSame( $expected, $actual );
	}

	/** A grant whose marker could not be written is skipped, so a later removal sticks. */
	public function test_failed_marker_write_cannot_regrant_removed_capability(): void {
		$activator = new Activator();
		$this->arrange_two_point_one_install( $activator );
		$reject = static function ( $value, $old_value ) {
			return $old_value;
		};

		add_filter( 'pre_update_option_' . self::ROLE_CAPS_SYNCED_OPTION, $reject, 10, 2 );
		$activator->single_activate( false, false );
		remove_filter( 'pre_update_option_' . self::ROLE_CAPS_SYNCED_OPTION, $reject, 10 );

		$this->assertFalse( get_role( 'cashier' )->has_cap( 'view_woocommerce_pos_costs' ) );

		$activator->single_activate( false, false );
		$this->assertTrue( get_role( 'cashier' )->has_cap( 'view_woocommerce_pos_costs' ) );
		get_role( 'cashier' )->remove_cap( 'view_woocommerce_pos_costs' );

		add_filter( 'pre_update_option_' . self::ROLE_CAPS_SYNCED_OPTION, $reject, 10, 2 );
		$activator->single_activate( false, false );
		remove_filter( 'pre_update_option_' . self::ROLE_CAPS_SYNCED_OPTION, $reject, 10 );

		$this->assertFalse( get_role( 'cashier' )->has_cap( 'view_woocommerce_pos_costs' ) );
	}

	/** A marker write that fails during an upgrade leaves the role-caps sync pending, so the next check grants. */
	public function test_failed_marker_write_during_version_check_leaves_sync_pending_and_retries(): void {
		// Arrange.
		remove_all_actions( 'init' );
		$activator = new Activator();
		$this->arrange_two_point_one_install( $activator );
		update_option( self::DB_VERSION_OPTION, \WCPOS\WooCommercePOS\VERSION );
		$reflection    = new ReflectionClass( $activator );
		$version_check = $reflection->getMethod( 'version_check' );
		wcpos_tests_reflection_access( $version_check );
		$reject = static function ( $value, $old_value ) {
			return $old_value;
		};

		// Act 1: the marker write is rejected.
		add_filter( 'pre_update_option_' . self::ROLE_CAPS_SYNCED_OPTION, $reject, 10, 2 );
		$version_check->invoke( $activator );
		do_action( 'init' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress lifecycle hook under test.
		remove_filter( 'pre_update_option_' . self::ROLE_CAPS_SYNCED_OPTION, $reject, 10 );

		// Assert 1.
		$this->assertFalse( get_role( 'cashier' )->has_cap( 'view_woocommerce_pos_costs' ) );
		$this->assertNotSame( $this->role_caps_fingerprint(), get_option( self::ROLE_CAPS_FINGERPRINT_OPTION ) );

		// Act 2: the next check retries.
		remove_all_actions( 'init' );
		delete_option( self::DB_UPGRADE_LOCK_OPTION );
		$version_check->invoke( $activator );
		do_action( 'init' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress lifecycle hook under test.

		// Assert 2.
		$this->assertTrue( get_role( 'cashier' )->has_cap( 'view_woocommerce_pos_costs' ) );
		$this->assertSame( $this->role_caps_fingerprint(), get_option( self::ROLE_CAPS_FINGERPRINT_OPTION ) );
	}

	/** A fresh install grants view_woocommerce_pos_costs to the three default roles. */
	public function test_fresh_install_grants_costs_to_the_default_roles(): void {
		delete_option( self::ROLE_CAPS_SYNCED_OPTION );
		delete_option( self::ROLE_CAPS_FINGERPRINT_OPTION );
		remove_role( 'cashier' );
		foreach ( array( 'administrator', 'shop_manager' ) as $role ) {
			get_role( $role )->remove_cap( 'view_woocommerce_pos_costs' );
		}

		( new Activator() )->single_activate( false );

		foreach ( array( 'administrator', 'shop_manager', 'cashier' ) as $role ) {
			$this->assertTrue( get_role( $role )->has_cap( 'view_woocommerce_pos_costs' ), $role );
		}
		$this->assertSame( '2.1.0', get_option( self::ROLE_CAPS_SYNCED_OPTION )['_introduced']['view_woocommerce_pos_costs'] );
	}

	/** A user granted POS access directly, not through a role, gets the 2.1.0 action rows on their own capabilities. */
	public function test_direct_grant_upgrade_from_two_point_one_grants_new_action_rows_to_the_user(): void {
		// Arrange.
		$activator = new Activator();
		$this->arrange_two_point_one_install( $activator );
		$user = self::factory()->user->create_and_get( array( 'role' => 'subscriber' ) );
		$user->add_cap( 'access_woocommerce_pos' );
		$capabilities = array(
			'apply_woocommerce_pos_discounts',
			'edit_woocommerce_pos_prices',
			'apply_woocommerce_pos_coupons',
			'add_woocommerce_pos_custom_lines',
			'edit_woocommerce_pos_taxes',
			'void_woocommerce_pos_sales',
			'refund_woocommerce_pos_sales',
			'reopen_woocommerce_pos_sales',
			'edit_woocommerce_pos_order_status',
			'view_others_woocommerce_pos_sales',
			'view_woocommerce_pos_customer_details',
		);

		// Act.
		$activator->single_activate( false, false );

		// Assert.
		$own    = self::own_caps( $user->ID );
		$marker = get_option( self::ROLE_CAPS_SYNCED_OPTION )['_introduced'];
		foreach ( $capabilities as $capability ) {
			$this->assertSame( true, $own[ $capability ] ?? null, $capability );
			$this->assertSame( '2.1.0', $marker[ $capability ] );
		}
	}

	/** The init-hook upgrade grants a new capability to a directly granted user, and to no user without POS access. */
	public function test_direct_grant_version_check_grants_only_users_holding_pos_access_directly(): void {
		// Arrange.
		remove_all_actions( 'init' );
		$activator = new Activator();
		$activator->single_activate( false );
		$direct = self::factory()->user->create_and_get( array( 'role' => 'subscriber' ) );
		$direct->add_cap( 'access_woocommerce_pos' );
		$none   = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$denied = self::factory()->user->create_and_get( array( 'role' => 'subscriber' ) );
		$denied->add_cap( 'access_woocommerce_pos', false );
		Permission_Registry::add_test_entry( array( 'capability' => 'wcpos_test_direct_cap' ) );
		update_option( self::DB_VERSION_OPTION, '1.10.0' );

		// Act.
		$this->invoke_version_check( $activator );
		do_action( 'init' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress lifecycle hook under test.

		// Assert.
		$this->assertSame( true, self::own_caps( $direct->ID )['wcpos_test_direct_cap'] ?? null );
		$this->assertTrue( user_can( $direct->ID, 'wcpos_test_direct_cap' ) );
		$this->assertArrayNotHasKey( 'wcpos_test_direct_cap', self::own_caps( $none ) );
		$this->assertFalse( user_can( $none, 'wcpos_test_direct_cap' ) );
		$this->assertArrayNotHasKey( 'wcpos_test_direct_cap', self::own_caps( $denied->ID ) );
		$this->assertFalse( user_can( $denied->ID, 'wcpos_test_direct_cap' ) );
		$this->assertSame( '2.1.0', get_option( self::ROLE_CAPS_SYNCED_OPTION )['_introduced']['wcpos_test_direct_cap'] );
	}

	/** A capability an admin removes from a directly granted user stays removed on the next upgrade. */
	public function test_direct_grant_later_upgrade_does_not_regrant_a_capability_removed_from_the_user(): void {
		// Arrange.
		remove_all_actions( 'init' );
		$activator = new Activator();
		$activator->single_activate( false );
		$user = self::factory()->user->create_and_get( array( 'role' => 'subscriber' ) );
		$user->add_cap( 'access_woocommerce_pos' );
		Permission_Registry::add_test_entry( array( 'capability' => 'wcpos_test_removed_cap' ) );
		update_option( self::DB_VERSION_OPTION, '1.10.0' );
		$this->invoke_version_check( $activator );
		do_action( 'init' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress lifecycle hook under test.
		$this->assertTrue( user_can( $user->ID, 'wcpos_test_removed_cap' ) );
		( new \WP_User( $user->ID ) )->remove_cap( 'wcpos_test_removed_cap' );
		remove_all_actions( 'init' );
		delete_option( self::DB_UPGRADE_LOCK_OPTION );
		update_option( self::DB_VERSION_OPTION, '1.10.0' );
		update_option( self::ROLE_CAPS_FINGERPRINT_OPTION, 'stale' );

		// Act.
		$this->invoke_version_check( $activator );
		do_action( 'init' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress lifecycle hook under test.

		// Assert.
		$this->assertArrayNotHasKey( 'wcpos_test_removed_cap', self::own_caps( $user->ID ) );
		$this->assertFalse( user_can( $user->ID, 'wcpos_test_removed_cap' ) );
	}

	/**
	 * POS access held through a role is a role grant, never a direct one: a cashier gets no key of
	 * their own, and a user whose role holds access but fails the entry's requires is not granted.
	 */
	public function test_direct_grant_pos_access_held_through_a_role_writes_no_user_capability(): void {
		// Arrange.
		$activator = new Activator();
		$activator->single_activate( false );
		$roled   = $this->arrange_role_held_access_user();
		$cashier = self::factory()->user->create( array( 'role' => 'cashier' ) );
		Permission_Registry::add_test_entry( array( 'capability' => 'wcpos_test_roled_cap' ) );

		// Act.
		$activator->single_activate( false, false );

		// Assert.
		$this->assertArrayNotHasKey( 'wcpos_test_roled_cap', self::own_caps( $cashier ) );
		$this->assertTrue( user_can( $cashier, 'wcpos_test_roled_cap' ) );
		$this->assertArrayNotHasKey( 'wcpos_test_requires_cap', self::own_caps( $roled ) );
		$this->assertFalse( user_can( $roled, 'wcpos_test_requires_cap' ) );
		$this->assertFalse( get_role( 'wcpos_test_pos_role' )->has_cap( 'wcpos_test_requires_cap' ) );
	}

	/**
	 * A user whose POS access comes from a role that fails an entry's requires: the user holds the
	 * required capability directly, the role does not.
	 *
	 * @return int User ID.
	 */
	private function arrange_role_held_access_user(): int {
		add_role(
			'wcpos_test_pos_role',
			'Test POS role',
			array(
				'read'                   => true,
				'access_woocommerce_pos' => true,
			)
		);
		$user = self::factory()->user->create_and_get( array( 'role' => 'wcpos_test_pos_role' ) );
		$user->add_cap( 'wcpos_test_required_cap' );
		Permission_Registry::add_test_entry(
			array(
				'capability' => 'wcpos_test_requires_cap',
				'requires'   => array( 'wcpos_test_required_cap' ),
			)
		);
		return $user->ID;
	}

	/** A split reaches a directly granted user only when the user holds its parent directly. */
	public function test_direct_grant_split_capability_follows_the_parent_held_directly(): void {
		// Arrange.
		$activator = new Activator();
		$activator->single_activate( false );
		$parent = self::factory()->user->create_and_get( array( 'role' => 'subscriber' ) );
		$parent->add_cap( 'access_woocommerce_pos' );
		$parent->add_cap( 'wcpos_test_parent_cap' );
		$access_only = self::factory()->user->create_and_get( array( 'role' => 'subscriber' ) );
		$access_only->add_cap( 'access_woocommerce_pos' );
		Permission_Registry::add_test_entry(
			array(
				'capability' => 'wcpos_test_split_cap',
				'split_from' => 'wcpos_test_parent_cap',
			)
		);

		// Act.
		$activator->single_activate( false, false );

		// Assert.
		$this->assertSame( true, self::own_caps( $parent->ID )['wcpos_test_split_cap'] ?? null );
		$this->assertArrayNotHasKey( 'wcpos_test_split_cap', self::own_caps( $access_only->ID ) );
		$this->assertFalse( user_can( $access_only->ID, 'wcpos_test_split_cap' ) );
	}

	/** An explicit user-level denial of an introduced capability survives the upgrade. */
	public function test_direct_grant_explicit_user_denial_of_the_new_capability_stays_denied(): void {
		// Arrange.
		$activator = new Activator();
		$this->arrange_two_point_one_install( $activator );
		$user = self::factory()->user->create_and_get( array( 'role' => 'subscriber' ) );
		$user->add_cap( 'access_woocommerce_pos' );
		$user->add_cap( 'void_woocommerce_pos_sales', false );

		// Act.
		$activator->single_activate( false, false );

		// Assert.
		$own = self::own_caps( $user->ID );
		$this->assertSame( false, $own['void_woocommerce_pos_sales'] );
		$this->assertFalse( user_can( $user->ID, 'void_woocommerce_pos_sales' ) );
		$this->assertSame( true, $own['refund_woocommerce_pos_sales'] ?? null );
	}

	/** A grant whose marker write failed skips directly granted users as well as roles. */
	public function test_direct_grant_failed_marker_write_grants_the_user_nothing(): void {
		// Arrange.
		$activator = new Activator();
		$this->arrange_two_point_one_install( $activator );
		$user = self::factory()->user->create_and_get( array( 'role' => 'subscriber' ) );
		$user->add_cap( 'access_woocommerce_pos' );
		$reject = static function ( $value, $old_value ) {
			return $old_value;
		};

		// Act.
		add_filter( 'pre_update_option_' . self::ROLE_CAPS_SYNCED_OPTION, $reject, 10, 2 );
		$activator->single_activate( false, false );
		remove_filter( 'pre_update_option_' . self::ROLE_CAPS_SYNCED_OPTION, $reject, 10 );

		// Assert.
		$this->assertArrayNotHasKey( 'void_woocommerce_pos_sales', self::own_caps( $user->ID ) );
		$this->assertFalse( user_can( $user->ID, 'void_woocommerce_pos_sales' ) );
	}

	/** A request that loses the upgrade lock acts on the pending grant, in memory only. */
	public function test_upgrade_lock_loser_sees_pending_grant_and_writes_nothing(): void {
		// Arrange.
		remove_all_actions( 'init' );
		$activator = new Activator();
		$activator->single_activate( false );
		$cashier = self::factory()->user->create( array( 'role' => 'cashier' ) );
		$direct  = self::factory()->user->create_and_get( array( 'role' => 'subscriber' ) );
		$direct->add_cap( 'access_woocommerce_pos' );
		$none = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		Permission_Registry::add_test_entry( array( 'capability' => 'wcpos_test_loser_cap' ) );
		update_option( self::ROLE_CAPS_FINGERPRINT_OPTION, 'stale' );
		update_option( self::DB_VERSION_OPTION, '1.10.0' );
		update_option( self::DB_UPGRADE_LOCK_OPTION, time(), false );
		$before = $this->stored_grant_state( array( $cashier, $direct->ID, $none ) );

		// Act.
		$this->invoke_version_check( $activator );

		// Assert.
		$this->assertTrue( user_can( $cashier, 'wcpos_test_loser_cap' ) );
		$this->assertTrue( user_can( $direct->ID, 'wcpos_test_loser_cap' ) );
		$this->assertFalse( user_can( $none, 'wcpos_test_loser_cap' ) );
		$this->assertSame( $before, $this->stored_grant_state( array( $cashier, $direct->ID, $none ) ) );
		$this->assertFalse( has_action( 'init' ) );
	}

	/** A lock loser never resurrects a capability the marker records and the owner since removed. */
	public function test_upgrade_lock_loser_does_not_overlay_a_capability_already_in_the_marker(): void {
		// Arrange.
		$activator = new Activator();
		$activator->single_activate( false );
		$cashier = self::factory()->user->create( array( 'role' => 'cashier' ) );
		$direct  = self::factory()->user->create_and_get( array( 'role' => 'subscriber' ) );
		$direct->add_cap( 'access_woocommerce_pos' );
		Permission_Registry::add_test_entry( array( 'capability' => 'wcpos_test_marked_cap' ) );
		$activator->single_activate( false, false );
		get_role( 'cashier' )->remove_cap( 'wcpos_test_marked_cap' );
		( new \WP_User( $direct->ID ) )->remove_cap( 'wcpos_test_marked_cap' );
		update_option( self::ROLE_CAPS_FINGERPRINT_OPTION, 'stale' );
		update_option( self::DB_UPGRADE_LOCK_OPTION, time(), false );

		// Act.
		$this->invoke_version_check( $activator );

		// Assert.
		$this->assertFalse( user_can( $cashier, 'wcpos_test_marked_cap' ) );
		$this->assertFalse( user_can( $direct->ID, 'wcpos_test_marked_cap' ) );
	}

	/** A lock loser applies the direct rule to the user's own capabilities, not to access a role gives. */
	public function test_upgrade_lock_loser_does_not_overlay_a_role_held_source_as_a_direct_grant(): void {
		// Arrange.
		$activator = new Activator();
		$activator->single_activate( false );
		$roled = $this->arrange_role_held_access_user();
		update_option( self::ROLE_CAPS_FINGERPRINT_OPTION, 'stale' );
		update_option( self::DB_UPGRADE_LOCK_OPTION, time(), false );

		// Act.
		$this->invoke_version_check( $activator );

		// Assert.
		$this->assertFalse( user_can( $roled, 'wcpos_test_requires_cap' ) );
	}

	/** A lock loser leaves an explicit denial of a pending capability, on the user or on a role, in force. */
	public function test_upgrade_lock_loser_keeps_an_explicit_denial_of_the_pending_capability(): void {
		// Arrange.
		remove_all_actions( 'init' );
		$activator = new Activator();
		$activator->single_activate( false );
		$cashier = self::factory()->user->create( array( 'role' => 'cashier' ) );
		get_role( 'cashier' )->add_cap( 'wcpos_test_denied_cap', false );
		$direct = self::factory()->user->create_and_get( array( 'role' => 'subscriber' ) );
		$direct->add_cap( 'access_woocommerce_pos' );
		$direct->add_cap( 'wcpos_test_denied_cap', false );
		Permission_Registry::add_test_entry( array( 'capability' => 'wcpos_test_denied_cap' ) );
		update_option( self::ROLE_CAPS_FINGERPRINT_OPTION, 'stale' );
		update_option( self::DB_VERSION_OPTION, '1.10.0' );
		update_option( self::DB_UPGRADE_LOCK_OPTION, time(), false );

		// Act.
		$this->invoke_version_check( $activator );

		// Assert.
		$this->assertFalse( user_can( $cashier, 'wcpos_test_denied_cap' ) );
		$this->assertFalse( user_can( $direct->ID, 'wcpos_test_denied_cap' ) );
	}

	/**
	 * A user's role that names the new capability false denies it: holding POS access directly writes no key of their own.
	 *
	 * @return int User ID.
	 */
	private function arrange_role_denied_direct_holder(): int {
		add_role(
			'wcpos_test_denying_role',
			'Test denying role',
			array(
				'read'                       => true,
				'wcpos_test_role_denied_cap' => false,
			)
		);
		$user = self::factory()->user->create_and_get( array( 'role' => 'wcpos_test_denying_role' ) );
		$user->add_cap( 'access_woocommerce_pos' );
		Permission_Registry::add_test_entry( array( 'capability' => 'wcpos_test_role_denied_cap' ) );
		return $user->ID;
	}

	/** A role-level denial of the new capability beats the direct-user grant. */
	public function test_direct_grant_role_level_denial_of_the_new_capability_stays_denied(): void {
		// Arrange.
		$activator = new Activator();
		$activator->single_activate( false );
		$user_id = $this->arrange_role_denied_direct_holder();

		// Act.
		$activator->single_activate( false, false );

		// Assert.
		$this->assertArrayNotHasKey( 'wcpos_test_role_denied_cap', self::own_caps( $user_id ) );
		$this->assertFalse( user_can( $user_id, 'wcpos_test_role_denied_cap' ) );
	}

	/** The lock loser and the lock winner agree on a role-level denial of the new capability. */
	public function test_upgrade_lock_loser_and_winner_agree_on_a_role_level_denial(): void {
		// Arrange.
		remove_all_actions( 'init' );
		$activator = new Activator();
		$activator->single_activate( false );
		$user_id = $this->arrange_role_denied_direct_holder();
		update_option( self::ROLE_CAPS_FINGERPRINT_OPTION, 'stale' );
		update_option( self::DB_VERSION_OPTION, '1.10.0' );
		update_option( self::DB_UPGRADE_LOCK_OPTION, time(), false );

		// Act 1: the loser.
		$this->invoke_version_check( $activator );
		$loser = user_can( $user_id, 'wcpos_test_role_denied_cap' );

		// Act 2: the winner.
		delete_option( self::DB_UPGRADE_LOCK_OPTION );
		$this->invoke_version_check( $activator );
		do_action( 'init' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress lifecycle hook under test.

		// Assert.
		$this->assertFalse( $loser );
		$this->assertArrayNotHasKey( 'wcpos_test_role_denied_cap', self::own_caps( $user_id ) );
		$this->assertFalse( user_can( $user_id, 'wcpos_test_role_denied_cap' ) );
	}

	/** A source-holding role that names the new capability false keeps the denial through the role grant. */
	public function test_role_grant_keeps_a_role_level_denial_of_the_new_capability(): void {
		// Arrange.
		$activator = new Activator();
		$activator->single_activate( false );
		$cashier = self::factory()->user->create( array( 'role' => 'cashier' ) );
		get_role( 'cashier' )->add_cap( 'wcpos_test_cashier_denied_cap', false );
		Permission_Registry::add_test_entry( array( 'capability' => 'wcpos_test_cashier_denied_cap' ) );

		// Act.
		$activator->single_activate( false, false );

		// Assert.
		$this->assertSame( false, get_role( 'cashier' )->capabilities['wcpos_test_cashier_denied_cap'] ?? null );
		$this->assertFalse( user_can( $cashier, 'wcpos_test_cashier_denied_cap' ) );
	}

	/**
	 * A marker-less site (a real upgrade into the marker) that loses the lock shows only capabilities
	 * introduced at or after the baseline: an older one a user lacks, such as manage_woocommerce_pos, stays withheld.
	 */
	public function test_upgrade_lock_loser_on_a_marker_less_site_overlays_no_capability_older_than_the_baseline(): void {
		// Arrange.
		remove_all_actions( 'init' );
		$activator = new Activator();
		$new       = array_keys( $this->arrange_two_point_zero_install( $activator ) );
		$cashier   = self::factory()->user->create( array( 'role' => 'cashier' ) );
		$direct    = self::factory()->user->create_and_get( array( 'role' => 'subscriber' ) );
		$direct->add_cap( 'access_woocommerce_pos' );
		update_option( self::DB_UPGRADE_LOCK_OPTION, time(), false );
		$before = array(
			$cashier    => self::effective_caps( $cashier ),
			$direct->ID => self::effective_caps( $direct->ID ),
		);

		// Act.
		$this->invoke_version_check( $activator );

		// Assert: whatever the overlay adds is a pending capability, never an older one.
		foreach ( $before as $user_id => $held ) {
			$added = array_values( array_diff( self::effective_caps( $user_id ), $held ) );
			$this->assertSame( array(), array_values( array_diff( $added, $new ) ), (string) $user_id );
			$this->assertContains( 'void_woocommerce_pos_sales', $added, (string) $user_id );
			$this->assertFalse( user_can( $user_id, 'manage_woocommerce_pos' ), (string) $user_id );
		}
	}

	/**
	 * Capabilities a user holds after every user_has_cap filter, for any check.
	 *
	 * @param int $user_id User ID.
	 * @return string[]
	 */
	private static function effective_caps( int $user_id ): array {
		$user = new \WP_User( $user_id );
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core filter, read as WP_User::has_cap() does.
		return array_keys( array_filter( apply_filters( 'user_has_cap', $user->allcaps, array(), array(), $user ) ) );
	}

	/** A direct holder of an entry's source who lacks one of its required capabilities gets no grant. */
	public function test_direct_grant_holder_missing_a_required_capability_gets_nothing(): void {
		// Arrange: edit_product_terms splits from manage_product_terms and requires access_woocommerce_pos.
		$activator = new Activator();
		$this->arrange_two_point_one_install( $activator );
		$missing = self::factory()->user->create_and_get( array( 'role' => 'subscriber' ) );
		$missing->add_cap( 'manage_product_terms' );
		$holder = self::factory()->user->create_and_get( array( 'role' => 'subscriber' ) );
		$holder->add_cap( 'manage_product_terms' );
		$holder->add_cap( 'access_woocommerce_pos' );

		// Act.
		$activator->single_activate( false, false );

		// Assert.
		$this->assertArrayNotHasKey( 'edit_product_terms', self::own_caps( $missing->ID ) );
		$this->assertFalse( user_can( $missing->ID, 'edit_product_terms' ) );
		$this->assertSame( true, self::own_caps( $holder->ID )['edit_product_terms'] ?? null );
	}

	/** A direct holder whose role already gives the new capability gets no key of their own, so a role change still takes effect. */
	public function test_direct_grant_holder_whose_role_gives_the_capability_gets_no_own_key(): void {
		// Arrange.
		$activator = new Activator();
		$activator->single_activate( false );
		add_role(
			'wcpos_test_granting_role',
			'Test granting role',
			array(
				'read'                     => true,
				'wcpos_test_role_held_cap' => true,
			)
		);
		$user = self::factory()->user->create_and_get( array( 'role' => 'wcpos_test_granting_role' ) );
		$user->add_cap( 'access_woocommerce_pos' );
		Permission_Registry::add_test_entry( array( 'capability' => 'wcpos_test_role_held_cap' ) );

		// Act.
		$activator->single_activate( false, false );

		// Assert.
		$this->assertArrayNotHasKey( 'wcpos_test_role_held_cap', self::own_caps( $user->ID ) );
		$this->assertTrue( user_can( $user->ID, 'wcpos_test_role_held_cap' ) );
	}

	/** A split source held directly, with POS access only through a role, still gains the split on the user's own capabilities. */
	public function test_direct_grant_split_source_held_directly_with_access_through_a_role_gains_the_split(): void {
		// Arrange: edit_product_terms splits from manage_product_terms and requires access_woocommerce_pos.
		$activator = new Activator();
		$this->arrange_two_point_one_install( $activator );
		add_role(
			'wcpos_test_pos_role',
			'Test POS role',
			array(
				'read'                   => true,
				'access_woocommerce_pos' => true,
			)
		);
		$user = self::factory()->user->create_and_get( array( 'role' => 'wcpos_test_pos_role' ) );
		$user->add_cap( 'manage_product_terms' );

		// Act.
		$activator->single_activate( false, false );

		// Assert.
		$this->assertArrayNotHasKey( 'access_woocommerce_pos', self::own_caps( $user->ID ) );
		$this->assertSame( true, self::own_caps( $user->ID )['edit_product_terms'] ?? null );
		$this->assertTrue( user_can( $user->ID, 'edit_product_terms' ) );
	}

	/** A cashier who also holds POS access directly gets none of the pass's new capabilities as own keys: the role gives them. */
	public function test_direct_grant_upgrade_from_two_point_one_cashier_with_direct_access_gets_no_redundant_own_keys(): void {
		// Arrange.
		$activator = new Activator();
		$this->arrange_two_point_one_install( $activator );
		$known = array_keys( get_option( self::ROLE_CAPS_SYNCED_OPTION )['_introduced'] );
		$user  = self::factory()->user->create_and_get( array( 'role' => 'cashier' ) );
		$user->add_cap( 'access_woocommerce_pos' );

		// Act.
		$activator->single_activate( false, false );

		// Assert.
		$added = array_values( array_diff( array_keys( get_option( self::ROLE_CAPS_SYNCED_OPTION )['_introduced'] ), $known ) );
		$this->assertContains( 'void_woocommerce_pos_sales', $added );
		$this->assertSame( array(), array_values( array_intersect( $added, array_keys( self::own_caps( $user->ID ) ) ) ) );
		$this->assertTrue( user_can( $user->ID, 'void_woocommerce_pos_sales' ) );
	}

	/** The request that wins the lock grants for real and adds no overlay, so a removal in the same request holds. */
	public function test_upgrade_lock_winner_registers_no_overlay(): void {
		// Arrange.
		remove_all_actions( 'init' );
		$activator = new Activator();
		$activator->single_activate( false );
		$cashier = self::factory()->user->create( array( 'role' => 'cashier' ) );
		$direct  = self::factory()->user->create_and_get( array( 'role' => 'subscriber' ) );
		$direct->add_cap( 'access_woocommerce_pos' );
		Permission_Registry::add_test_entry( array( 'capability' => 'wcpos_test_winner_cap' ) );
		update_option( self::DB_VERSION_OPTION, '1.10.0' );

		// Act.
		$this->invoke_version_check( $activator );
		do_action( 'init' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress lifecycle hook under test.
		get_role( 'cashier' )->remove_cap( 'wcpos_test_winner_cap' );
		( new \WP_User( $direct->ID ) )->remove_cap( 'wcpos_test_winner_cap' );

		// Assert.
		$this->assertFalse( user_can( $cashier, 'wcpos_test_winner_cap' ) );
		$this->assertFalse( user_can( $direct->ID, 'wcpos_test_winner_cap' ) );
	}

	/**
	 * Run the private version check.
	 *
	 * @param Activator $activator Activator.
	 */
	private function invoke_version_check( Activator $activator ): void {
		$reflection    = new ReflectionClass( $activator );
		$version_check = $reflection->getMethod( 'version_check' );
		wcpos_tests_reflection_access( $version_check );
		$version_check->invoke( $activator );
	}

	/**
	 * A user's own capabilities on the current site, read fresh.
	 *
	 * @param int $user_id User ID.
	 * @return array<string,bool>
	 */
	private static function own_caps( int $user_id ): array {
		return ( new \WP_User( $user_id ) )->caps;
	}

	/**
	 * Raw stored rows a grant would write: roles, marker and the users' capabilities.
	 *
	 * @param int[] $user_ids Users to read.
	 * @return string[]
	 */
	private function stored_grant_state( array $user_ids ): array {
		global $wpdb;
		$state = array();
		foreach ( array( wp_roles()->role_key, self::ROLE_CAPS_SYNCED_OPTION ) as $option ) {
			$state[ $option ] = (string) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $option ) );
		}
		foreach ( $user_ids as $user_id ) {
			$state[ 'user_' . $user_id ] = (string) $wpdb->get_var( $wpdb->prepare( "SELECT meta_value FROM {$wpdb->usermeta} WHERE user_id = %d AND meta_key = %s", $user_id, $wpdb->get_blog_prefix() . 'capabilities' ) );
		}
		return $state;
	}

	/**
	 * A 2.0 site: roles synced, with no grants or markers yet for the 2.1.0 capabilities.
	 *
	 * @param Activator $activator Activator.
	 */
	private function arrange_two_point_one_install( Activator $activator ): void {
		$activator->single_activate( false );
		$synced = get_option( self::ROLE_CAPS_SYNCED_OPTION );
		$new_caps = array_keys( $synced['_introduced'], '2.1.0', true );
		foreach ( $new_caps as $capability ) {
			unset( $synced['_introduced'][ $capability ] );
		}
		foreach ( array( 'administrator', 'shop_manager', 'cashier' ) as $role ) {
			foreach ( $new_caps as $capability ) {
				get_role( $role )->remove_cap( $capability );
			}
			$synced[ $role ] = array_values( array_diff( $synced[ $role ], $new_caps ) );
		}
		update_option( self::ROLE_CAPS_SYNCED_OPTION, $synced );
		update_option( self::ROLE_CAPS_FINGERPRINT_OPTION, 'stale' );
		$this->assertFalse( get_role( 'cashier' )->has_cap( 'view_woocommerce_pos_costs' ) );
	}

	/**
	 * A 2.0.x site: role arrays synced with no _introduced marker, and no grants for capabilities new since then.
	 *
	 * @param Activator $activator Activator.
	 * @return array[] Registry entries introduced at or after the marker baseline, keyed by capability.
	 */
	private function arrange_two_point_zero_install( Activator $activator ): array {
		$activator->single_activate( false );
		$new = array();
		foreach ( Permission_Registry::entries() as $entry ) {
			if ( version_compare( $entry['introduced'], Permission_Registry::MARKER_BASELINE, '>=' ) ) {
				$new[ $entry['capability'] ] = $entry;
			}
		}
		$synced = get_option( self::ROLE_CAPS_SYNCED_OPTION );
		foreach ( array( 'administrator', 'shop_manager', 'cashier' ) as $role ) {
			foreach ( array_keys( $new ) as $capability ) {
				get_role( $role )->remove_cap( $capability );
			}
			$synced[ $role ] = array_values( array_diff( $synced[ $role ], array_keys( $new ) ) );
		}
		unset( $synced['_introduced'] );
		update_option( self::ROLE_CAPS_SYNCED_OPTION, $synced );
		update_option( self::ROLE_CAPS_FINGERPRINT_OPTION, 'stale' );
		update_option( self::DB_VERSION_OPTION, '2.0.0' );
		$this->assertGreaterThanOrEqual( 19, count( $new ) );
		$this->assertFalse( get_role( 'cashier' )->has_cap( 'view_woocommerce_pos_customer_details' ) );
		return $new;
	}

	/** Upgrading a real 2.0.x role snapshot grants every new capability once, and not after removal. */
	public function test_upgrade_from_two_point_zero_snapshot_grants_every_new_capability_once(): void {
		// Arrange.
		remove_all_actions( 'init' );
		$activator = new Activator();
		$new       = $this->arrange_two_point_zero_install( $activator );
		$expected  = array();
		foreach ( $new as $capability => $entry ) {
			foreach ( array( 'administrator', 'shop_manager', 'cashier' ) as $role ) {
				$sources = array_merge( array( $entry['split_from'] ?? 'access_woocommerce_pos' ), $entry['requires'] ?? array() );
				if ( array_filter( $sources, array( get_role( $role ), 'has_cap' ) ) === $sources ) {
					$expected[] = array( $role, $capability );
				}
			}
		}
		$this->assertContains( array( 'cashier', 'view_woocommerce_pos_customer_details' ), $expected );
		$this->assertContains( array( 'cashier', 'edit_product_terms' ), $expected );
		$reflection    = new ReflectionClass( $activator );
		$version_check = $reflection->getMethod( 'version_check' );
		wcpos_tests_reflection_access( $version_check );

		// Act.
		$version_check->invoke( $activator );
		do_action( 'init' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress lifecycle hook under test.

		// Assert.
		foreach ( $expected as list( $role, $capability ) ) {
			$this->assertTrue( get_role( $role )->has_cap( $capability ), $role . ': ' . $capability );
		}
		$marker = get_option( self::ROLE_CAPS_SYNCED_OPTION )['_introduced'];
		foreach ( $new as $capability => $entry ) {
			$this->assertSame( $entry['introduced'], $marker[ $capability ], $capability );
		}

		// Act: the owner removes one grant, then the roles resync.
		get_role( 'cashier' )->remove_cap( 'view_woocommerce_pos_customer_details' );
		update_option( self::ROLE_CAPS_FINGERPRINT_OPTION, 'stale' );
		$activator->single_activate( false, false );

		// Assert: no regrant.
		$this->assertFalse( get_role( 'cashier' )->has_cap( 'view_woocommerce_pos_customer_details' ) );
	}

	/**
	 * A matching legacy fingerprint seeds the snapshot without granting capabilities.
	 *
	 * @covers ::version_check
	 */
	public function test_version_upgrade_without_synced_option_and_matching_fingerprint_grants_nothing(): void {
		// Arrange.
		remove_all_actions( 'init' );
		$activator = new Activator();
		$activator->single_activate( false );
		delete_option( self::ROLE_CAPS_SYNCED_OPTION );
		get_role( 'cashier' )->remove_cap( 'edit_products' );
		update_option( self::DB_VERSION_OPTION, '1.10.0' );
		update_option( self::ROLE_CAPS_FINGERPRINT_OPTION, $this->role_caps_fingerprint() );
		$reflection    = new ReflectionClass( $activator );
		$version_check = $reflection->getMethod( 'version_check' );
		wcpos_tests_reflection_access( $version_check );

		// Act.
		$version_check->invoke( $activator );
		do_action( 'init' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress lifecycle hook under test.

		// Assert.
		$this->assertFalse( get_role( 'cashier' )->has_cap( 'edit_products' ) );
		$this->assertArrayHasKey( 'cashier', get_option( self::ROLE_CAPS_SYNCED_OPTION ) );
	}

	/**
	 * A cashier role deleted before an upgrade is recreated whole, access gate included.
	 *
	 * @covers ::create_pos_roles
	 */
	public function test_version_upgrade_recreates_missing_cashier_role_with_access_capability(): void {
		// Arrange.
		remove_all_actions( 'init' );
		$activator = new Activator();
		$activator->single_activate( false );
		remove_role( 'cashier' );
		$this->assertNull( get_role( 'cashier' ) );
		update_option( self::DB_VERSION_OPTION, '1.10.0' );
		update_option( self::ROLE_CAPS_FINGERPRINT_OPTION, $this->role_caps_fingerprint() );
		$reflection    = new ReflectionClass( $activator );
		$version_check = $reflection->getMethod( 'version_check' );
		wcpos_tests_reflection_access( $version_check );

		// Act.
		$version_check->invoke( $activator );
		do_action( 'init' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress lifecycle hook under test.

		// Assert.
		$cashier = get_role( 'cashier' );
		$this->assertNotNull( $cashier );
		$this->assertTrue( $cashier->has_cap( 'access_woocommerce_pos' ) );
		$this->assertTrue( $cashier->has_cap( 'edit_products' ) );
	}

	/**
	 * A missing snapshot schedules the sync on its own and is seeded without granting.
	 *
	 * @covers ::version_check
	 */
	public function test_version_check_with_missing_synced_option_schedules_sync_and_seeds_it(): void {
		// Arrange.
		remove_all_actions( 'init' );
		$activator = new Activator();
		$activator->single_activate( false );
		delete_option( self::ROLE_CAPS_SYNCED_OPTION );
		get_role( 'cashier' )->remove_cap( 'edit_products' );
		update_option( self::DB_VERSION_OPTION, \WCPOS\WooCommercePOS\VERSION );
		update_option( self::ROLE_CAPS_FINGERPRINT_OPTION, $this->role_caps_fingerprint() );
		$reflection    = new ReflectionClass( $activator );
		$version_check = $reflection->getMethod( 'version_check' );
		wcpos_tests_reflection_access( $version_check );

		// Act.
		$version_check->invoke( $activator );
		$scheduled = has_action( 'init' );
		do_action( 'init' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress lifecycle hook under test.

		// Assert.
		$this->assertNotFalse( $scheduled );
		$this->assertArrayHasKey( 'cashier', get_option( self::ROLE_CAPS_SYNCED_OPTION ) );
		$this->assertFalse( get_role( 'cashier' )->has_cap( 'edit_products' ) );
	}

	/**
	 * Explicit activation remains the full capability repair path.
	 *
	 * @covers ::single_activate
	 */
	public function test_activation_regrants_capability_removed_from_cashier_role(): void {
		// Arrange.
		$activator = new Activator();
		$activator->single_activate( false );
		get_role( 'cashier' )->remove_cap( 'edit_products' );

		// Act.
		$activator->single_activate( false );

		// Assert.
		$this->assertTrue( get_role( 'cashier' )->has_cap( 'edit_products' ) );
	}

	/**
	 * Current versions and role-capabilities fingerprint do not schedule a re-sync.
	 *
	 * @covers ::role_caps_fingerprint
	 * @covers ::version_check
	 */
	public function test_role_caps_fingerprint_match_with_current_version_does_not_schedule_resync(): void {
		// Arrange.
		remove_all_actions( 'init' );
		$activator = new Activator();
		update_option( self::ROLE_CAPS_FINGERPRINT_OPTION, 'stale' );
		$activator->single_activate( false );
		$cashier = get_role( 'cashier' );
		$this->assertNotNull( $cashier );
		$cashier->remove_cap( 'manage_product_terms' );
		update_option( self::DB_VERSION_OPTION, \WCPOS\WooCommercePOS\VERSION );

		$reflection    = new ReflectionClass( $activator );
		$version_check = $reflection->getMethod( 'version_check' );
		wcpos_tests_reflection_access( $version_check );

		// Act.
		$version_check->invoke( $activator );

		// Assert.
		$this->assertFalse( has_action( 'init' ) );
		$this->assertFalse( $cashier->has_cap( 'manage_product_terms' ) );
	}

	/**
	 * The role-capabilities fingerprint is stable and sensitive to definition and registry-only changes.
	 *
	 * @covers ::role_capability_definition
	 * @covers ::role_caps_fingerprint
	 */
	public function test_role_caps_fingerprint_when_definition_changes_returns_different_value(): void {
		// Arrange.
		$before = $this->role_caps_fingerprint();
		$this->assertSame( $before, $this->role_caps_fingerprint() );

		// Act.
		Permission_Registry::add_test_entry(
			array(
				'capability' => 'wcpos_fingerprint_test_cap',
				'defaults'   => array( 'cashier' ),
			)
		);

		// Assert.
		$this->assertNotSame( $before, $this->role_caps_fingerprint() );

		Permission_Registry::reset_test_entries();
		Permission_Registry::add_test_entry( array( 'capability' => 'wcpos_fingerprint_test_cap' ) );
		$this->assertNotSame( $before, $this->role_caps_fingerprint() );
		Permission_Registry::reset_test_entries();
	}

	/**
	 * Test that db_upgrade is deferred to woocommerce_init hook.
	 *
	 * This is critical because WooCommerce doesn't initialize WC()->order_factory
	 * until the 'init' hook. If we run migrations during 'plugins_loaded', any
	 * wp_delete_post() calls will trigger 'before_delete_post' hooks from plugins
	 * like WC Subscriptions, which assume WC is fully loaded.
	 *
	 * Timeline without this fix:
	 *   plugins_loaded -> WCPOS migration -> wp_delete_post() -> WC Subscriptions
	 *   tries WC()->order_factory->get_order() -> FATAL ERROR (order_factory is null)
	 *
	 * Timeline with this fix:
	 *   plugins_loaded -> queue migration for later
	 *   init -> WooCommerce creates order_factory
	 *   woocommerce_init -> WCPOS migration runs safely
	 *
	 * @see https://github.com/wcpos/woocommerce-pos/issues/440
	 *
	 * @covers ::version_check
	 */
	public function test_db_upgrade_is_deferred_to_woocommerce_init(): void {
		// Remove any existing woocommerce_init hooks from the activator.
		remove_all_actions( 'woocommerce_init' );

		// Create a fresh Activator instance.
		$activator = new Activator();

		// Use reflection to access the private version_check method.
		$reflection = new ReflectionClass( $activator );

		// Set an old version to trigger the upgrade path.
		update_option( self::DB_VERSION_OPTION, '1.0.0' );

		// Call version_check which should defer db_upgrade to woocommerce_init.
		$version_check = $reflection->getMethod( 'version_check' );
		wcpos_tests_reflection_access( $version_check );
		$version_check->invoke( $activator );

		// Verify that a callback was added to woocommerce_init.
		$this->assertTrue(
			has_action( 'woocommerce_init' ) !== false,
			'db_upgrade should be hooked to woocommerce_init when an upgrade is needed'
		);
	}

	/**
	 * Test that db_upgrade does NOT run immediately during version_check.
	 *
	 * This ensures the migration is deferred rather than executed inline,
	 * which would cause the WC Subscriptions conflict described in issue #440.
	 *
	 * @covers ::version_check
	 */
	public function test_db_upgrade_does_not_run_immediately(): void {
		// Create a test template post.
		$post_id = wp_insert_post(
			array(
				'post_type'   => 'wcpos_template',
				'post_status' => 'publish',
				'post_title'  => 'Test Template for Migration',
			)
		);
		add_post_meta( $post_id, '_template_plugin', '1' );

		// Set an old version to trigger the 1.8.7 migration.
		update_option( self::DB_VERSION_OPTION, '1.8.6' );

		// Remove existing hooks and create fresh activator.
		remove_all_actions( 'woocommerce_init' );
		$activator = new Activator();

		// Call version_check.
		$reflection    = new ReflectionClass( $activator );
		$version_check = $reflection->getMethod( 'version_check' );
		wcpos_tests_reflection_access( $version_check );
		$version_check->invoke( $activator );

		// The post should still exist because migration is deferred.
		$post = get_post( $post_id );
		$this->assertNotNull(
			$post,
			'Template post should still exist after version_check because db_upgrade is deferred to woocommerce_init'
		);

		// Now trigger woocommerce_init which should run the deferred migration.
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core WooCommerce hook.
		do_action( 'woocommerce_init' );

		// After woocommerce_init, the migration should have deleted the post.
		$post_after = get_post( $post_id );
		$this->assertNull(
			$post_after,
			'Template post should be deleted after woocommerce_init runs the deferred migration'
		);
	}

	/**
	 * Test that no migration is queued when versions match (no upgrade needed).
	 *
	 * @covers ::version_check
	 */
	public function test_no_migration_queued_when_version_matches(): void {
		// Set current version so no upgrade is needed.
		update_option( self::DB_VERSION_OPTION, \WCPOS\WooCommercePOS\VERSION );

		// Remove existing hooks and create fresh activator.
		remove_all_actions( 'woocommerce_init' );
		$activator = new Activator();

		// Call version_check.
		$reflection    = new ReflectionClass( $activator );
		$version_check = $reflection->getMethod( 'version_check' );
		wcpos_tests_reflection_access( $version_check );
		$version_check->invoke( $activator );

		// Verify no hooks were added to woocommerce_init.
		global $wp_filter;
		$hook_count = isset( $wp_filter['woocommerce_init'] ) ? count( $wp_filter['woocommerce_init']->callbacks ) : 0;

		$this->assertEquals(
			0,
			$hook_count,
			'No migration should be queued when db version matches current version'
		);
	}

	/**
	 * Test: no migration is queued if a fresh upgrade lock exists.
	 *
	 * @covers ::version_check
	 */
	public function test_no_migration_queued_when_fresh_upgrade_lock_exists(): void {
		update_option( self::DB_VERSION_OPTION, '1.8.6' );
		update_option( self::DB_UPGRADE_LOCK_OPTION, time(), false );

		$activator     = new Activator();
		$reflection    = new ReflectionClass( $activator );
		$version_check = $reflection->getMethod( 'version_check' );
		wcpos_tests_reflection_access( $version_check );
		$version_check->invoke( $activator );

		$this->assertFalse(
			has_action( 'woocommerce_init' ),
			'No migration should be queued while a fresh upgrade lock exists'
		);
	}

	/**
	 * Test: migration is queued when upgrade lock has expired.
	 *
	 * @covers ::version_check
	 */
	public function test_migration_queued_when_upgrade_lock_has_expired(): void {
		update_option( self::DB_VERSION_OPTION, '1.8.6' );
		update_option( self::DB_UPGRADE_LOCK_OPTION, time() - 601, false );

		$activator     = new Activator();
		$reflection    = new ReflectionClass( $activator );
		$version_check = $reflection->getMethod( 'version_check' );
		wcpos_tests_reflection_access( $version_check );
		$version_check->invoke( $activator );

		$this->assertTrue(
			has_action( 'woocommerce_init' ) !== false,
			'Migration should be queued when upgrade lock has expired'
		);
	}

	/**
	 * Test: an upgrade lock is set when migration is queued.
	 *
	 * @covers ::version_check
	 */
	public function test_upgrade_lock_is_set_when_migration_is_queued(): void {
		update_option( self::DB_VERSION_OPTION, '1.8.6' );

		$activator     = new Activator();
		$reflection    = new ReflectionClass( $activator );
		$version_check = $reflection->getMethod( 'version_check' );
		wcpos_tests_reflection_access( $version_check );
		$version_check->invoke( $activator );

		$this->assertGreaterThan(
			0,
			(int) get_option( self::DB_UPGRADE_LOCK_OPTION, 0 ),
			'Migration queueing should set an upgrade lock'
		);
	}

	/**
	 * Test: shutdown fallback releases upgrade lock when woocommerce_init does not fire.
	 *
	 * @covers ::version_check
	 */
	public function test_shutdown_fallback_releases_upgrade_lock_when_migration_does_not_run(): void {
		update_option( self::DB_VERSION_OPTION, '1.8.6' );

		$activator     = new Activator();
		$reflection    = new ReflectionClass( $activator );
		$version_check = $reflection->getMethod( 'version_check' );
		wcpos_tests_reflection_access( $version_check );
		$version_check->invoke( $activator );

		$this->assertGreaterThan(
			0,
			(int) get_option( self::DB_UPGRADE_LOCK_OPTION, 0 ),
			'Migration queueing should set an upgrade lock'
		);

		do_action( 'shutdown' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Exercise the WordPress lifecycle.

		$this->assertFalse(
			get_option( self::DB_UPGRADE_LOCK_OPTION, false ),
			'Shutdown fallback should release the upgrade lock if migration never runs'
		);
	}

	/**
	 * An \Error from a third-party hook inside the deferred upgrade is logged, not fatal: the
	 * plugin-version latch is put back so the next request retries, and the lock is released.
	 *
	 * @covers ::version_check
	 */
	public function test_deferred_upgrade_when_a_hook_throws_error_restores_latch_logs_and_releases_lock(): void {
		update_option( self::DB_VERSION_OPTION, '2.0.0' );

		$activator     = new Activator();
		$reflection    = new ReflectionClass( $activator );
		$version_check = $reflection->getMethod( 'version_check' );
		wcpos_tests_reflection_access( $version_check );
		$version_check->invoke( $activator );

		// Armed after version_check() read the schema latch, so the throw lands inside db_upgrade().
		$throw_error = static function () {
			throw new \Error( 'Simulated third-party fatal' );
		};
		$arm         = static function () use ( $throw_error ): void {
			add_filter( 'pre_option_' . \WCPOS\WooCommercePOS\Sync\Api::SCHEMA_OPTION, $throw_error );
		};
		add_action( 'woocommerce_init', $arm, 9 ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce lifecycle hook under test.

		$logged      = array();
		$capture_log = static function ( bool $enabled, string $message ) use ( &$logged ): bool {
			$logged[] = $message;
			return $enabled;
		};
		\WCPOS\WooCommercePOS\Logger::reset_dedup_state();
		add_filter( 'wcpos_logging', $capture_log, 10, 2 );

		try {
			do_action( 'woocommerce_init' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce lifecycle hook under test.
		} finally {
			remove_filter( 'pre_option_' . \WCPOS\WooCommercePOS\Sync\Api::SCHEMA_OPTION, $throw_error );
			remove_filter( 'wcpos_logging', $capture_log, 10 );
			\WCPOS\WooCommercePOS\Logger::reset_dedup_state();
		}

		$this->assertSame( '2.0.0', get_option( self::DB_VERSION_OPTION ) );
		$this->assertFalse( get_option( self::DB_UPGRADE_LOCK_OPTION, false ) );
		$failures = array_values( array_filter( $logged, static fn( string $m ): bool => 0 === strpos( $m, 'WCPOS database upgrade failed: Simulated third-party fatal' ) ) );
		$this->assertCount( 1, $failures );
		$this->assertStringContainsString( '"exception":"Error"', $failures[0] );
	}

	/**
	 * A pending update file of Free's own that is missing (an interrupted plugin update) is logged
	 * and puts the version latch back, so the upgrade stays due, instead of an include warning
	 * followed by a bumped latch that skips the migration for good. No later file runs, the lock is
	 * released, and a same-named file under the working directory does not stand in for it.
	 *
	 * @covers ::version_check
	 * @covers ::db_upgrade
	 */
	public function test_missing_update_file_restores_latch_logs_and_runs_no_later_file(): void {
		$decoy_dir = getcwd() . '/updates';
		$made_dir  = ! is_dir( $decoy_dir ) && mkdir( $decoy_dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- test fixture.
		file_put_contents( $decoy_dir . '/update-1.9.0.php', "<?php\n\$GLOBALS['wcpos_test_decoy_ran'] = true;\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- test fixture.
		try {
			$result = $this->upgrade_from_1_8_13( true );
		} finally {
			wp_delete_file( $decoy_dir . '/update-1.9.0.php' );
			if ( $made_dir ) {
				rmdir( $decoy_dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- test fixture cleanup.
			}
		}

		$this->assertArrayNotHasKey( 'wcpos_test_decoy_ran', $GLOBALS );
		$this->assertSame( '1.8.13', get_option( self::DB_VERSION_OPTION ) );
		$this->assertFalse( get_option( self::DB_UPGRADE_LOCK_OPTION, false ) );
		// update-1.10.0.php seeds this option; it must not run past the missing update-1.9.0.php.
		$this->assertFalse( get_option( \WCPOS\WooCommercePOS\Services\Lifecycle_Events::FIRST_OPEN_OPTION ) );
		$this->assertCount( 0, array_filter( $result['warnings'], static fn( string $w ): bool => 0 === strpos( $w, 'include' ) ) );
		$this->assertCount( 1, array_filter( $result['logged'], static fn( string $m ): bool => 0 === strpos( $m, 'WCPOS database upgrade failed: Update file not readable: update-1.9.0.php' ) ) );

		// Still due: the next request queues the upgrade again.
		remove_all_actions( 'woocommerce_init' );
		$this->run_version_check();
		$this->assertNotFalse( has_action( 'woocommerce_init' ) );
	}

	/**
	 * With every pending update file present, the same upgrade runs them all and stamps the latch.
	 *
	 * @covers ::version_check
	 * @covers ::db_upgrade
	 */
	public function test_present_update_files_run_and_stamp_the_latch(): void {
		$result = $this->upgrade_from_1_8_13( false );

		$this->assertSame( \WCPOS\WooCommercePOS\VERSION, get_option( self::DB_VERSION_OPTION ) );
		$this->assertFalse( get_option( self::DB_UPGRADE_LOCK_OPTION, false ) );
		$this->assertNotFalse( get_option( \WCPOS\WooCommercePOS\Services\Lifecycle_Events::FIRST_OPEN_OPTION ) );
		$this->assertCount( 0, array_filter( $result['warnings'], static fn( string $w ): bool => 0 === strpos( $w, 'include' ) ) );
		$this->assertCount( 0, array_filter( $result['logged'], static fn( string $m ): bool => 0 === strpos( $m, 'WCPOS database upgrade failed' ) ) );
	}

	/**
	 * Upgrade from 1.8.13 (update-1.9.0.php, update-1.10.0.php and update-2.0.0.php pending), with
	 * update-1.9.0.php renamed away or present. PHP warnings are recorded, not thrown, as in
	 * production: PHPUnit's conversion would hand them to the upgrade's catch and hide the defect.
	 *
	 * @param bool $hide_1_9_0 Rename update-1.9.0.php away for the run.
	 *
	 * @return array{logged: string[], warnings: string[]} Messages logged, and every PHP warning raised.
	 */
	private function upgrade_from_1_8_13( bool $hide_1_9_0 ): array {
		update_option( self::DB_VERSION_OPTION, '1.8.13' );
		delete_option( \WCPOS\WooCommercePOS\Services\Lifecycle_Events::FIRST_OPEN_OPTION );
		$file     = dirname( __DIR__, 2 ) . '/includes/updates/update-1.9.0.php';
		$hidden   = $file . '.hidden-by-test';
		$warnings = array();
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- record warnings as production would see them.
		set_error_handler(
			static function ( int $errno, string $errstr ) use ( &$warnings ): bool {
				$warnings[] = $errstr;
				return true;
			},
			E_WARNING
		);
		if ( $hide_1_9_0 ) {
			rename( $file, $hidden ); // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- simulate a file an interrupted update left out.
		}
		try {
			$this->run_version_check();
			$logged = $this->capture_log(
				static function (): void {
					do_action( 'woocommerce_init' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce lifecycle hook under test.
				}
			);
		} finally {
			if ( $hide_1_9_0 ) {
				rename( $hidden, $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- restore the file.
			}
			restore_error_handler();
		}

		return array(
			'logged'   => $logged,
			'warnings' => $warnings,
		);
	}

	/**
	 * With no update plan registered, an upgrade's observable sequence is the one Free has always
	 * had: latch stamped and lock taken at version_check, one woocommerce_init callback and one
	 * shutdown safety net, then the migration finishes before the lock is released and the safety
	 * net is removed.
	 *
	 * @covers ::version_check
	 */
	public function test_upgrade_with_no_update_plan_keeps_its_sequence(): void {
		update_option( self::DB_VERSION_OPTION, '2.0.0' );
		delete_option( \WCPOS\WooCommercePOS\Services\Receipt_Snapshot_Cleanup::OPTION );

		$activator     = new Activator();
		$reflection    = new ReflectionClass( $activator );
		$version_check = $reflection->getMethod( 'version_check' );
		wcpos_tests_reflection_access( $version_check );
		$version_check->invoke( $activator );

		global $wp_filter;
		$this->assertSame( \WCPOS\WooCommercePOS\VERSION, get_option( self::DB_VERSION_OPTION ) );
		$this->assertGreaterThan( 0, (int) get_option( self::DB_UPGRADE_LOCK_OPTION, 0 ) );
		$this->assertCount( 1, $wp_filter['woocommerce_init']->callbacks[10] );
		$this->assertCount( 1, $wp_filter['shutdown']->callbacks[10] );

		$events = array();
		$record = static function ( string $option ) use ( &$events ): void {
			if ( in_array( $option, array( \WCPOS\WooCommercePOS\Services\Receipt_Snapshot_Cleanup::OPTION, self::DB_UPGRADE_LOCK_OPTION, self::DB_VERSION_OPTION ), true ) ) {
				$events[] = current_action() . ':' . $option;
			}
		};
		add_action( 'added_option', $record );
		add_action( 'updated_option', $record );
		add_action( 'deleted_option', $record );
		try {
			do_action( 'woocommerce_init' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce lifecycle hook under test.
		} finally {
			remove_action( 'added_option', $record );
			remove_action( 'updated_option', $record );
			remove_action( 'deleted_option', $record );
		}

		$this->assertSame(
			array(
				'added_option:' . \WCPOS\WooCommercePOS\Services\Receipt_Snapshot_Cleanup::OPTION,
				'deleted_option:' . self::DB_UPGRADE_LOCK_OPTION,
			),
			$events
		);
		$this->assertSame( \WCPOS\WooCommercePOS\VERSION, get_option( self::DB_VERSION_OPTION ) );
		$this->assertFalse( has_action( 'shutdown' ) );
	}

	/**
	 * A registered plan runs at woocommerce_init after Free's own upgrade finished, inside Free's
	 * lock, only the files between its latch and its version, and its latch is stamped after.
	 *
	 * @covers ::register_update_plan
	 * @covers ::version_check
	 */
	public function test_registered_update_plan_runs_after_free_upgrade_inside_the_lock(): void {
		update_option( self::DB_VERSION_OPTION, '2.0.0' );
		delete_option( \WCPOS\WooCommercePOS\Services\Receipt_Snapshot_Cleanup::OPTION );
		update_option( self::PLAN_LATCH_OPTION, '1.0.0' );
		Activator::register_update_plan(
			self::PLAN_LATCH_OPTION,
			'2.0.0',
			array(
				'1.0.0' => $this->plan_file( '1.0.0' ),
				'1.5.0' => $this->plan_file( '1.5.0' ),
				'2.0.0' => $this->plan_file( '2.0.0' ),
				'2.1.0' => $this->plan_file( '2.1.0' ),
			)
		);

		$this->run_version_check();
		$this->assertArrayNotHasKey( 'wcpos_test_plan_runs', $GLOBALS );

		do_action( 'woocommerce_init' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce lifecycle hook under test.

		$this->assertSame(
			array(
				array( '1.5.0', 'pending', true ),
				array( '2.0.0', 'pending', true ),
			),
			$GLOBALS['wcpos_test_plan_runs']
		);
		$this->assertSame( '2.0.0', get_option( self::PLAN_LATCH_OPTION ) );
		$this->assertFalse( get_option( self::DB_UPGRADE_LOCK_OPTION, false ) );
	}

	/**
	 * Unlike Free's own latch, a plan's latch is not stamped before its files run: a request that
	 * never reaches woocommerce_init leaves it due for the next one.
	 *
	 * @covers ::register_update_plan
	 * @covers ::version_check
	 */
	public function test_update_plan_latch_is_stamped_only_after_its_files_ran(): void {
		update_option( self::DB_VERSION_OPTION, '2.0.0' );
		update_option( self::PLAN_LATCH_OPTION, '1.0.0' );
		Activator::register_update_plan( self::PLAN_LATCH_OPTION, '2.0.0', array( '2.0.0' => $this->plan_file( '2.0.0' ) ) );

		$this->run_version_check();
		$this->assertSame( \WCPOS\WooCommercePOS\VERSION, get_option( self::DB_VERSION_OPTION ) );
		$this->assertSame( '1.0.0', get_option( self::PLAN_LATCH_OPTION ) );

		do_action( 'shutdown' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Exercise the WordPress lifecycle.

		$this->assertArrayNotHasKey( 'wcpos_test_plan_runs', $GLOBALS );
		$this->assertSame( '1.0.0', get_option( self::PLAN_LATCH_OPTION ) );
		$this->assertFalse( get_option( self::DB_UPGRADE_LOCK_OPTION, false ) );
	}

	/**
	 * A plan file that throws leaves the plan's latch unstamped and is logged; Free's own latch,
	 * already upgraded, is not put back, and the lock is released.
	 *
	 * @covers ::register_update_plan
	 * @covers ::version_check
	 */
	public function test_throwing_update_plan_stays_unstamped_and_logs(): void {
		update_option( self::DB_VERSION_OPTION, '2.0.0' );
		update_option( self::PLAN_LATCH_OPTION, '1.0.0' );
		Activator::register_update_plan(
			self::PLAN_LATCH_OPTION,
			'2.0.0',
			array(
				'1.5.0' => $this->plan_file( '1.5.0' ),
				'2.0.0' => $this->plan_file( '2.0.0', "throw new \\Error( 'Simulated plan failure' );" ),
			)
		);
		$this->run_version_check();

		$logged = $this->capture_log(
			static function (): void {
				do_action( 'woocommerce_init' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce lifecycle hook under test.
			}
		);

		$this->assertSame( array( '1.5.0', '2.0.0' ), array_column( $GLOBALS['wcpos_test_plan_runs'], 0 ) );
		$this->assertSame( '1.0.0', get_option( self::PLAN_LATCH_OPTION ) );
		$this->assertSame( \WCPOS\WooCommercePOS\VERSION, get_option( self::DB_VERSION_OPTION ) );
		$this->assertFalse( get_option( self::DB_UPGRADE_LOCK_OPTION, false ) );
		$failures = array_values( array_filter( $logged, static fn( string $m ): bool => false !== strpos( $m, 'Simulated plan failure' ) ) );
		$this->assertCount( 1, $failures );
		$this->assertStringContainsString( self::PLAN_LATCH_OPTION, $failures[0] );
		$this->assertStringContainsString( '"exception":"Error"', $failures[0] );
		$this->assertCount( 0, array_filter( $logged, static fn( string $m ): bool => 0 === strpos( $m, 'WCPOS database upgrade failed' ) ) );
	}

	/**
	 * A registered file that is missing leaves the plan due and is logged, instead of an include
	 * warning followed by a stamp that would skip the migration for good.
	 *
	 * @covers ::register_update_plan
	 * @covers ::version_check
	 */
	public function test_update_plan_with_a_missing_file_stays_unstamped_and_logs(): void {
		update_option( self::DB_VERSION_OPTION, '2.0.0' );
		update_option( self::PLAN_LATCH_OPTION, '1.0.0' );
		Activator::register_update_plan(
			self::PLAN_LATCH_OPTION,
			'2.0.0',
			array(
				'1.5.0' => $this->plan_file( '1.5.0' ),
				'2.0.0' => get_temp_dir() . 'wcpos-test-plan-missing.php',
			)
		);
		$this->run_version_check();

		$logged = $this->capture_log(
			static function (): void {
				do_action( 'woocommerce_init' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce lifecycle hook under test.
			}
		);

		$this->assertSame( '1.0.0', get_option( self::PLAN_LATCH_OPTION ) );
		$this->assertFalse( get_option( self::DB_UPGRADE_LOCK_OPTION, false ) );
		$this->assertCount( 1, array_filter( $logged, static fn( string $m ): bool => false !== strpos( $m, 'Update file not readable: wcpos-test-plan-missing.php' ) ) );
	}

	/**
	 * When Free's own upgrade throws, no plan runs: a plan may need what Free's upgrade builds.
	 *
	 * @covers ::register_update_plan
	 * @covers ::version_check
	 */
	public function test_update_plan_is_skipped_when_free_upgrade_throws(): void {
		update_option( self::DB_VERSION_OPTION, '2.0.0' );
		update_option( self::PLAN_LATCH_OPTION, '1.0.0' );
		Activator::register_update_plan( self::PLAN_LATCH_OPTION, '2.0.0', array( '2.0.0' => $this->plan_file( '2.0.0' ) ) );
		$this->run_version_check();

		// Armed after version_check() read the schema latch, so the throw lands inside db_upgrade().
		$throw_error = static function () {
			throw new \Error( 'Simulated third-party fatal' );
		};
		$arm         = static function () use ( $throw_error ): void {
			add_filter( 'pre_option_' . \WCPOS\WooCommercePOS\Sync\Api::SCHEMA_OPTION, $throw_error );
		};
		add_action( 'woocommerce_init', $arm, 9 ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce lifecycle hook under test.
		try {
			$this->capture_log(
				static function (): void {
					do_action( 'woocommerce_init' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce lifecycle hook under test.
				}
			);
		} finally {
			remove_filter( 'pre_option_' . \WCPOS\WooCommercePOS\Sync\Api::SCHEMA_OPTION, $throw_error );
		}

		$this->assertArrayNotHasKey( 'wcpos_test_plan_runs', $GLOBALS );
		$this->assertSame( '1.0.0', get_option( self::PLAN_LATCH_OPTION ) );
		$this->assertSame( '2.0.0', get_option( self::DB_VERSION_OPTION ) );
		$this->assertFalse( get_option( self::DB_UPGRADE_LOCK_OPTION, false ) );
	}

	/**
	 * With Free's own latches current, a due plan alone still takes the lock and runs at
	 * woocommerce_init, without re-running Free's upgrade; once stamped, nothing is queued.
	 *
	 * @covers ::register_update_plan
	 * @covers ::version_check
	 */
	public function test_due_update_plan_alone_takes_the_lock_without_free_upgrade(): void {
		update_option( self::DB_VERSION_OPTION, \WCPOS\WooCommercePOS\VERSION );
		delete_option( \WCPOS\WooCommercePOS\Services\Receipt_Snapshot_Cleanup::OPTION );
		update_option( self::PLAN_LATCH_OPTION, '1.0.0' );
		Activator::register_update_plan( self::PLAN_LATCH_OPTION, '2.0.0', array( '2.0.0' => $this->plan_file( '2.0.0' ) ) );

		$this->run_version_check();
		$this->assertGreaterThan( 0, (int) get_option( self::DB_UPGRADE_LOCK_OPTION, 0 ) );

		do_action( 'woocommerce_init' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce lifecycle hook under test.

		$this->assertSame( array( array( '2.0.0', false, true ) ), $GLOBALS['wcpos_test_plan_runs'] );
		$this->assertSame( '2.0.0', get_option( self::PLAN_LATCH_OPTION ) );
		$this->assertSame( \WCPOS\WooCommercePOS\VERSION, get_option( self::DB_VERSION_OPTION ) );
		$this->assertFalse( get_option( self::DB_UPGRADE_LOCK_OPTION, false ) );

		remove_all_actions( 'woocommerce_init' );
		$this->run_version_check();
		$this->assertFalse( has_action( 'woocommerce_init' ) );
		$this->assertFalse( get_option( self::DB_UPGRADE_LOCK_OPTION, false ) );
	}

	/**
	 * When only a plan is due, none of Free's own upgrade steps has an effect: no version bump, no
	 * font pack refresh or role-caps sync queued on init, no hook left behind (sync observers
	 * included), and the only option writes are the plan's latch and the lock release.
	 *
	 * @covers ::version_check
	 */
	public function test_due_update_plan_alone_has_no_free_upgrade_side_effects(): void {
		update_option( self::DB_VERSION_OPTION, \WCPOS\WooCommercePOS\VERSION );
		// Free's db_upgrade() would seed this again, so a run of it shows as an option write.
		delete_option( \WCPOS\WooCommercePOS\Services\Receipt_Snapshot_Cleanup::OPTION );
		update_option( self::PLAN_LATCH_OPTION, '1.0.0' );
		Activator::register_update_plan( self::PLAN_LATCH_OPTION, '2.0.0', array( '2.0.0' => $this->plan_file( '2.0.0' ) ) );
		$role_caps = array( get_option( self::ROLE_CAPS_FINGERPRINT_OPTION ), get_option( self::ROLE_CAPS_SYNCED_OPTION ) );
		$hooks     = static function (): array {
			global $wp_filter;
			$counts = array();
			foreach ( $wp_filter as $hook => $callbacks ) {
				if ( 'woocommerce_init' !== $hook ) {
					$counts[ $hook ] = count( $callbacks->callbacks, COUNT_RECURSIVE );
				}
			}
			return array_filter( $counts );
		};
		// Constructed first: the constructor's own hooks are not what this test pins.
		$activator    = new Activator();
		$hooks_before = $hooks();

		$events = array();
		$record = static function ( string $option ) use ( &$events ): void {
			$events[] = current_action() . ':' . $option;
		};
		add_action( 'added_option', $record );
		add_action( 'updated_option', $record );
		add_action( 'deleted_option', $record );
		try {
			$this->run_version_check( $activator );
			do_action( 'woocommerce_init' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce lifecycle hook under test.
		} finally {
			remove_action( 'added_option', $record );
			remove_action( 'updated_option', $record );
			remove_action( 'deleted_option', $record );
		}

		$this->assertSame( array( 'updated_option:' . self::PLAN_LATCH_OPTION, 'deleted_option:' . self::DB_UPGRADE_LOCK_OPTION ), $events );
		$this->assertSame( $hooks_before, $hooks() );
		$this->assertSame( \WCPOS\WooCommercePOS\VERSION, get_option( self::DB_VERSION_OPTION ) );
		$this->assertSame( $role_caps, array( get_option( self::ROLE_CAPS_FINGERPRINT_OPTION ), get_option( self::ROLE_CAPS_SYNCED_OPTION ) ) );
	}

	/**
	 * Run Activator::version_check() on $activator, or on a fresh instance.
	 *
	 * @param Activator|null $activator Instance to run it on.
	 */
	private function run_version_check( ?Activator $activator = null ): void {
		$activator     = $activator ?? new Activator();
		$version_check = ( new ReflectionClass( $activator ) )->getMethod( 'version_check' );
		wcpos_tests_reflection_access( $version_check );
		$version_check->invoke( $activator );
	}

	/**
	 * Write an update file that records, when included, its name, whether Free's upgrade had
	 * finished (the last step of db_upgrade() seeds the receipt cleanup option) and whether
	 * Free's lock was held; then runs $extra.
	 *
	 * @param string $name  Name recorded in $GLOBALS['wcpos_test_plan_runs'].
	 * @param string $extra PHP appended after the record.
	 */
	private function plan_file( string $name, string $extra = '' ): string {
		$file = get_temp_dir() . 'wcpos-test-plan-' . wp_generate_password( 12, false ) . '.php';
		$code = "<?php\n\$GLOBALS['wcpos_test_plan_runs'][] = array( '" . $name . "', get_option( \\WCPOS\\WooCommercePOS\\Services\\Receipt_Snapshot_Cleanup::OPTION ), (int) get_option( '" . self::DB_UPGRADE_LOCK_OPTION . "', 0 ) > 0 );\n" . $extra . "\n";
		file_put_contents( $file, $code ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- test fixture in the temp dir.
		$this->plan_files[] = $file;

		return $file;
	}

	/**
	 * Run $callback and return every message logged meanwhile.
	 *
	 * @param callable $callback Code under test.
	 *
	 * @return string[]
	 */
	private function capture_log( callable $callback ): array {
		$logged      = array();
		$capture_log = static function ( bool $enabled, string $message ) use ( &$logged ): bool {
			$logged[] = $message;
			return $enabled;
		};
		\WCPOS\WooCommercePOS\Logger::reset_dedup_state();
		add_filter( 'wcpos_logging', $capture_log, 10, 2 );
		try {
			$callback();
		} finally {
			remove_filter( 'wcpos_logging', $capture_log, 10 );
			\WCPOS\WooCommercePOS\Logger::reset_dedup_state();
		}

		return $logged;
	}

	/**
	 * An upgrade queues the font pack refresh once Action Scheduler's store is ready.
	 *
	 * @covers ::version_check
	 */
	public function test_version_upgrade_schedules_font_pack_refresh_once_action_scheduler_is_ready(): void {
		remove_all_actions( 'init' );
		as_unschedule_all_actions( Font_Pack_Loader::ACTION );
		update_option( self::DB_VERSION_OPTION, '1.10.0' );

		$activator     = new Activator();
		$reflection    = new ReflectionClass( $activator );
		$version_check = $reflection->getMethod( 'version_check' );
		wcpos_tests_reflection_access( $version_check );
		$store_initialized = new \ReflectionProperty( \ActionScheduler::class, 'data_store_initialized' );
		wcpos_tests_reflection_access( $store_initialized );
		$was_initialized = $store_initialized->getValue();
		$store_initialized->setValue( null, false );
		try {
			$version_check->invoke( $activator );
			// Action Scheduler's store becomes ready on init priority 1 in a real request.
			add_action(
				'init',
				static function () use ( $store_initialized ): void {
					$store_initialized->setValue( null, true );
				},
				1
			);
			do_action( 'init' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress lifecycle hook under test.
		} finally {
			$store_initialized->setValue( null, $was_initialized );
		}

		$actions = as_get_scheduled_actions(
			array(
				'hook'   => Font_Pack_Loader::ACTION,
				'status' => \ActionScheduler_Store::STATUS_PENDING,
			),
			OBJECT
		);
		$this->assertSame( array( array( 'refresh' => true ) ), array_values( array_map( static fn( $a ) => $a->get_args(), $actions ) ) );
	}

	/** Upgrade the previous session table in place and leave both drawers intact. */
	public function test_upgrade_adds_the_joined_session_column_and_keeps_rows(): void {
		global $wpdb;
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$store = new \WCPOS\WooCommercePOS\Services\Register_Session_Store();
		$table = $store->table_name();
		$latch = \WCPOS\WooCommercePOS\Sync\Api::SCHEMA_OPTION;
		$alterations = 0;
		$observe = static function ( $sql ) use ( $table, &$alterations ) {
			if ( 0 === strpos( $sql, "ALTER TABLE {$table}" ) ) {
				++$alterations;
			}
			return $sql;
		};
		try {
			$wpdb->query( "DROP TABLE IF EXISTS {$table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Test-owned table.
			// The table as WCPOS 2.0.9 created it.
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Test-owned table.
			$created = $wpdb->query(
				"CREATE TABLE {$table} (
					id CHAR(36) NOT NULL,
					register_id CHAR(36) NOT NULL,
					store_id BIGINT NULL,
					status VARCHAR(16) NOT NULL,
					opened_at_gmt DATETIME NOT NULL,
					business_day CHAR(10) NULL,
					opened_by BIGINT NOT NULL,
					expected_float DECIMAL(19,4) NULL,
					counted_float DECIMAL(19,4) NOT NULL,
					opening_variance DECIMAL(19,4) NULL,
					counting_started_at_gmt DATETIME NULL,
					counting_by BIGINT NULL,
					float_source VARCHAR(16) NULL,
					carried_from_closure_id CHAR(36) NULL,
					closed_at_gmt DATETIME NULL,
					closed_by BIGINT NULL,
					approved_by BIGINT NULL,
					approved_counted LONGTEXT NULL,
					approved_expected LONGTEXT NULL,
					counted LONGTEXT NULL,
					closure_id CHAR(36) NULL,
					created_at_gmt DATETIME NOT NULL,
					number BIGINT NULL,
					printed_number BIGINT NULL,
					print_count INT NOT NULL DEFAULT 0,
					last_printed_at_gmt DATETIME NULL,
					closure LONGTEXT NULL,
					movements LONGTEXT NULL,
					PRIMARY KEY  (id),
					KEY register_status (register_id, status),
					KEY store_status (store_id, status),
					UNIQUE KEY register_number (register_id, number),
					UNIQUE KEY closure_id (closure_id),
					KEY store_closed (store_id, closed_at_gmt)
				) {$wpdb->get_charset_collate()}"
			);
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$this->assertTrue( $created );
			$base = array(
				'register_id' => wp_generate_uuid4(),
				'opened_at_gmt' => '2026-09-11 08:00:00',
				'created_at_gmt' => '2026-09-11 08:00:00',
				'opened_by' => 7,
				'counted_float' => '100',
			);
			$closed_id = wp_generate_uuid4();
			$closure_id = wp_generate_uuid4();
			$this->assertSame(
				1,
				$wpdb->insert(
					$table,
					$base + array(
						'id' => $closed_id,
						'status' => 'closed',
						'closed_at_gmt' => '2026-09-11 12:00:00',
						'closed_by' => 7,
						'number' => 1,
						'closure_id' => $closure_id,
						'closure' => wp_json_encode( array( 'expected' => array( 'cash' => '100.0000' ) ) ),
					)
				)
			);
			foreach ( array( 'open', 'counting' ) as $status ) {
				$row = array(
					'id' => wp_generate_uuid4(),
					'register_id' => wp_generate_uuid4(),
					'status' => $status,
				);
				$row['counting_started_at_gmt'] = 'counting' === $status ? '2026-09-11 11:00:00' : null;
				$this->assertSame( 1, $wpdb->insert( $table, $row + $base ) );
			}
			$before = $wpdb->get_results( "SELECT * FROM {$table} ORDER BY id", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Test-owned table.
			update_option( $latch, '14' );
			$activator = new Activator();
			$activator->install_sync_schema();

			$column = $wpdb->get_row( "SHOW COLUMNS FROM {$table} LIKE 'joined_session_id'", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Test-owned table.
			$this->assertSame( 'char(36)', $column['Type'] );
			$this->assertSame( 'YES', $column['Null'] );
			$key = $wpdb->get_row( "SHOW INDEX FROM {$table} WHERE Key_name = 'joined_session'", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Test-owned table.
			$this->assertSame( 'joined_session_id', $key['Column_name'] );
			$after = $wpdb->get_results( "SELECT * FROM {$table} ORDER BY id", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Test-owned table.
			$this->assertCount( 3, $after );
			foreach ( $after as $i => $row ) {
				$this->assertNull( $row['joined_session_id'] );
				unset( $row['joined_session_id'] );
				$this->assertSame( $before[ $i ], $row );
			}
			$this->assertSame( '15', get_option( $latch ) );
			add_filter( 'query', $observe );
			$activator->install_sync_schema();
			$this->assertSame( 0, $alterations );

			// An upgrade cut off after the ALTER leaves the old latch beside the new column.
			update_option( $latch, '14' );
			$activator->install_sync_schema();
			$this->assertSame( 0, $alterations );
			$this->assertSame( '15', get_option( $latch ) );
			$this->assertSame( $after, $wpdb->get_results( "SELECT * FROM {$table} ORDER BY id", ARRAY_A ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Test-owned table.

			$listed = array_column( $store->list( array() ), 'status', 'id' );
			$expected = array_column( $before, 'status', 'id' );
			ksort( $listed );
			$this->assertSame( $expected, $listed );
			$closure = ( new \WCPOS\WooCommercePOS\Services\Closure_Store() )->for_session( $closed_id );
			$this->assertSame( $closure_id, $closure['id'] );
			$this->assertSame( array( 'cash' => '100.0000' ), $closure['expected'] );
		} finally {
			remove_filter( 'query', $observe );
			$wpdb->query( "DROP TABLE IF EXISTS {$table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Test-owned table.
			$store->install();
			update_option( $latch, \WCPOS\WooCommercePOS\Sync\Api::SCHEMA_VERSION, false );
		}
	}

	/** A failed ALTER leaves the previous latch so the next call can finish the upgrade. */
	public function test_failed_joined_session_upgrade_keeps_the_old_latch(): void {
		global $wpdb;
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$store = new \WCPOS\WooCommercePOS\Services\Register_Session_Store();
		$table = $store->table_name();
		$latch = \WCPOS\WooCommercePOS\Sync\Api::SCHEMA_OPTION;
		$fail = static function ( $sql ) use ( $table ) {
			return 0 === strpos( $sql, "ALTER TABLE {$table}" ) ? '' : $sql;
		};
		try {
			$wpdb->query( "DROP TABLE IF EXISTS {$table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Test-owned table.
			$store->install();
			$wpdb->query( "ALTER TABLE {$table} DROP KEY joined_session, DROP COLUMN joined_session_id" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Test-owned table.
			update_option( $latch, '14' );
			$activator = new Activator();
			add_filter( 'query', $fail );
			try {
				$activator->install_sync_schema();
				$this->fail( 'Expected the session upgrade to fail.' );
			} catch ( \RuntimeException $error ) {
				$this->assertSame( 'Register session schema upgrade failed.', $error->getMessage() );
			}
			$this->assertSame( '14', get_option( $latch ) );
			remove_filter( 'query', $fail );
			$activator->install_sync_schema();
			$this->assertSame( '15', get_option( $latch ) );
			$this->assertSame( 'joined_session_id', $wpdb->get_var( "SHOW COLUMNS FROM {$table} LIKE 'joined_session_id'" ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Test-owned table.
		} finally {
			remove_filter( 'query', $fail );
			$wpdb->query( "DROP TABLE IF EXISTS {$table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Test-owned table.
			$store->install();
			update_option( $latch, \WCPOS\WooCommercePOS\Sync\Api::SCHEMA_VERSION, false );
		}
	}

	/** A fresh install creates the closure columns and indexes; installing the sync schema then issues no DDL. */
	public function test_fresh_session_schema_carries_closure_columns_and_indexes(): void {
		// Arrange.
		global $wpdb;
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$store = new \WCPOS\WooCommercePOS\Services\Register_Session_Store();
		$table = $store->table_name();
		$alterations = 0;
		$observe = static function ( $sql ) use ( $table, &$alterations ) {
			if ( 0 === strpos( $sql, "ALTER TABLE {$table}" ) ) {
				++$alterations;
			}
			return $sql;
		};
		try {
			$wpdb->query( "DROP TABLE IF EXISTS {$table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Test-owned table.

			// Act.
			$store->install();
			update_option( \WCPOS\WooCommercePOS\Sync\Api::SCHEMA_OPTION, '9' );
			add_filter( 'query', $observe );
			( new Activator() )->install_sync_schema();
			remove_filter( 'query', $observe );

			// Assert.
			$this->assertSame( 0, $alterations );
			foreach ( array(
				'counting_by' => array( 'bigint', 'YES' ),
				'float_source' => array( 'varchar', 'YES' ),
				'carried_from_closure_id' => array( 'char', 'YES' ),
				'number' => array( 'bigint', 'YES' ),
				'printed_number' => array( 'bigint', 'YES' ),
				'print_count' => array( 'int', 'NO' ),
				'last_printed_at_gmt' => array( 'datetime', 'YES' ),
				'closure' => array( 'longtext', 'YES' ),
			) as $column => $shape ) {
				$definition = $wpdb->get_row( "SHOW COLUMNS FROM {$table} LIKE '{$column}'", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Test-owned table, fixed columns.
				$this->assertNotNull( $definition, $column );
				$this->assertSame( $shape[0], preg_replace( '/\(\d+\)$/', '', $definition['Type'] ), $column );
				$this->assertSame( $shape[1], $definition['Null'], $column );
			}
			$indexes = array();
			foreach ( $wpdb->get_results( "SHOW INDEX FROM {$table}", ARRAY_A ) as $part ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Test-owned table.
				$indexes[ $part['Key_name'] ]['unique'] = '0' === (string) $part['Non_unique'];
				$indexes[ $part['Key_name'] ]['columns'][ (int) $part['Seq_in_index'] ] = $part['Column_name'];
			}
			$this->assertSame(
				array(
					'unique' => true,
					'columns' => array(
						1 => 'register_id',
						2 => 'number',
					),
				),
				$indexes['register_number']
			);
			$this->assertSame(
				array(
					'unique' => true,
					'columns' => array( 1 => 'closure_id' ),
				),
				$indexes['closure_id']
			);
			$this->assertSame(
				array(
					'unique' => false,
					'columns' => array(
						1 => 'store_id',
						2 => 'closed_at_gmt',
					),
				),
				$indexes['store_closed']
			);
		} finally {
			remove_filter( 'query', $observe );
			$store->install();
			update_option( \WCPOS\WooCommercePOS\Sync\Api::SCHEMA_OPTION, \WCPOS\WooCommercePOS\Sync\Api::SCHEMA_VERSION, false );
		}
	}

	/** A fresh install creates the movements column; installing the sync schema then issues no DDL. */
	public function test_fresh_session_schema_carries_movements_column(): void {
		// Arrange.
		global $wpdb;
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$store = new \WCPOS\WooCommercePOS\Services\Register_Session_Store();
		$table = $store->table_name();
		$alterations = 0;
		$observe = static function ( $sql ) use ( $table, &$alterations ) {
			if ( 0 === strpos( $sql, "ALTER TABLE {$table}" ) ) {
				++$alterations;
			}
			return $sql;
		};
		try {
			$wpdb->query( "DROP TABLE IF EXISTS {$table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Test-owned table.

			// Act.
			$store->install();
			update_option( \WCPOS\WooCommercePOS\Sync\Api::SCHEMA_OPTION, '10' );
			add_filter( 'query', $observe );
			( new Activator() )->install_sync_schema();
			remove_filter( 'query', $observe );

			// Assert.
			$this->assertSame( 0, $alterations );
			$definition = $wpdb->get_row( "SHOW COLUMNS FROM {$table} LIKE 'movements'", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Test-owned table, fixed column.
			$this->assertSame( array( 'longtext', 'YES' ), array( $definition['Type'], $definition['Null'] ) );
			$this->assertSame( \WCPOS\WooCommercePOS\Sync\Api::SCHEMA_VERSION, get_option( \WCPOS\WooCommercePOS\Sync\Api::SCHEMA_OPTION ) );
		} finally {
			remove_filter( 'query', $observe );
			$store->install();
			update_option( \WCPOS\WooCommercePOS\Sync\Api::SCHEMA_OPTION, \WCPOS\WooCommercePOS\Sync\Api::SCHEMA_VERSION, false );
		}
	}

	/**
	 * Get the current role-capabilities fingerprint without registering hooks.
	 */
	private function role_caps_fingerprint(): string {
		$reflection = new ReflectionClass( Activator::class );
		$method     = $reflection->getMethod( 'role_caps_fingerprint' );
		wcpos_tests_reflection_access( $method );

		return $method->invoke( $reflection->newInstanceWithoutConstructor() );
	}

	/**
	 * A prerelease stamp runs its release's updater: 1.11.x → 2.0.0-beta.1 must include
	 * update-2.0.0.php (PHP orders `2.0.0-beta.1` before `2.0.0`), and the later release stamp
	 * runs it again, which the idempotent updaters allow.
	 */
	public function test_pending_db_updates_treats_a_prerelease_as_its_release(): void {
		$table = array(
			'1.10.0' => 'updates/update-1.10.0.php',
			'2.0.0'  => 'updates/update-2.0.0.php',
		);

		$this->assertSame( array( 'updates/update-2.0.0.php' ), Activator::pending_db_updates( $table, '1.11.9', '2.0.0-beta.1' ) );
		$this->assertSame( array( 'updates/update-2.0.0.php' ), Activator::pending_db_updates( $table, '2.0.0-beta.1', '2.0.0-beta.2' ) );
		$this->assertSame( array( 'updates/update-2.0.0.php' ), Activator::pending_db_updates( $table, '2.0.0-beta.2', '2.0.0' ) );
		$this->assertSame( array(), Activator::pending_db_updates( $table, '2.0.0', '2.0.0' ) );
		$this->assertSame( array(), Activator::pending_db_updates( $table, '2.0.0', '2.0.1-beta.1' ) );
		// A stamped prerelease reached again by a sync-schema or role-caps repair: nothing to run.
		$this->assertSame( array(), Activator::pending_db_updates( $table, '2.0.0-beta.1', '2.0.0-beta.1' ) );
		$this->assertSame( array_values( $table ), Activator::pending_db_updates( $table, '1.9.5', '2.0.0-beta.1' ) );
	}

	/**
	 * Activation and upgrade open the 7-day consent reach window on an undecided site only.
	 *
	 * @covers ::single_activate
	 */
	public function test_single_activate_sets_reach_transient_only_on_undecided_site(): void {
		update_option( 'woocommerce_pos_settings_general', array( 'tracking_consent' => 'undecided' ) );
		( new Activator() )->single_activate( false, false );
		$this->assertEqualsWithDelta( time() + 7 * DAY_IN_SECONDS, (int) get_option( '_transient_timeout_' . Consent::REACH_TRANSIENT ), 5 );

		delete_transient( Consent::REACH_TRANSIENT );
		update_option( 'woocommerce_pos_settings_general', array( 'tracking_consent' => 'denied' ) );
		( new Activator() )->single_activate( false, false );
		$this->assertFalse( get_transient( Consent::REACH_TRANSIENT ) );
	}
}
