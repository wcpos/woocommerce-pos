<?php
/**
 * Frozen capability contracts and registry integration tests.
 *
 * @package WCPOS\WooCommercePOS\Tests\Services
 */

namespace WCPOS\WooCommercePOS\Tests\Services;

use ReflectionMethod;
use WCPOS\WooCommercePOS\Activator;
use WCPOS\WooCommercePOS\Services\Cashier;
use WCPOS\WooCommercePOS\Services\Permission_Registry;
use WCPOS\WooCommercePOS\Services\Settings\Access_Section;
use WP_UnitTestCase;
use WP_User;

/**
 * Registry contracts.
 *
 * @internal
 * @coversNothing
 */
class Test_Permission_Registry extends WP_UnitTestCase {
	/** Reset the test seam and in-memory role state. */
	public function tearDown(): void {
		Permission_Registry::reset_test_entries();
		wp_set_current_user( 0 );
		unset( $GLOBALS['wp_user_roles'] );
		global $wp_roles;
		$wp_roles = new \WP_Roles(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restore role state after capability tests.
		parent::tearDown();
	}

	/** Freeze the original API groups and their order. */
	public function test_access_capability_groups_match_the_two_point_zero_lists(): void {
		// WC 9.9 replaced promote_users with create_customers for customer creation.
		$customer_create_cap = \defined( 'WC_VERSION' ) && version_compare( WC_VERSION, '9.9', '>=' ) // @phpstan-ignore-line
			? 'create_customers'
			: 'promote_users';

		$expected = array(
			'wcpos' => array(
				'access_woocommerce_pos',
				'manage_woocommerce_pos',
				'manage_woocommerce_pos_cash',
				'view_woocommerce_pos_reports',
				'manage_woocommerce_pos_closures',
				'reassign_woocommerce_pos_sales',
				'view_woocommerce_pos_costs',
				'view_woocommerce_pos_settings',
				'view_woocommerce_pos_health',
				'view_woocommerce_pos_orders_page',
				'view_woocommerce_pos_customers_page',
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
				'edit_woocommerce_pos_stock',
				'open_woocommerce_pos_drawer',
				'view_woocommerce_pos_expected_cash',
			),
			'wc' => array(
				$customer_create_cap,
				'read_private_products',
				'edit_product',
				'edit_products',
				'edit_others_products',
				'edit_private_products',
				'edit_published_products',
				'publish_products',
				'delete_product',
				'delete_products',
				'delete_others_products',
				'delete_private_products',
				'delete_published_products',
				'read_private_shop_orders',
				'publish_shop_orders',
				'edit_shop_orders',
				'edit_others_shop_orders',
				'edit_users',
				'list_users',
				'manage_product_terms',
				'edit_product_terms',
				'read_private_shop_coupons',
				'edit_shop_coupons',
				'edit_others_shop_coupons',
				'edit_private_shop_coupons',
				'edit_published_shop_coupons',
				'publish_shop_coupons',
				'delete_shop_coupons',
				'delete_others_shop_coupons',
				'delete_private_shop_coupons',
				'delete_published_shop_coupons',
			),
			'wp' => array(
				'read',
			),
		);
		$method = new ReflectionMethod( Access_Section::class, 'get_caps' );
		wcpos_tests_reflection_access( $method );

		$this->assertSame( $expected, $method->invoke( null ) );
	}

	/** Freeze the original default grants, allowing only their order to change. */
	public function test_role_capability_definition_matches_the_two_point_zero_definition(): void {
		// WC 9.9 replaced promote_users with create_customers for customer creation.
		$customer_create_cap = \defined( 'WC_VERSION' ) && version_compare( WC_VERSION, '9.9', '>=' ) // @phpstan-ignore-line
			? 'create_customers'
			: 'promote_users';

		// Cashier role.
		$cashier_capabilities = array(
			'manage_woocommerce_pos_cash'  => true,
			'view_woocommerce_pos_reports' => true,
			'read'                         => true,
			'read_private_products'        => true,
			'publish_products'             => true,
			'edit_product'                 => true,
			'edit_products'                => true,
			'edit_published_products'      => true,
			'edit_private_products'        => true,
			'edit_others_products'         => true,
			'read_private_shop_orders'     => true,
			'publish_shop_orders'          => true,
			'edit_shop_orders'             => true,
			'edit_others_shop_orders'      => true,
			'list_users'                   => true,
			$customer_create_cap           => true,
			'edit_users'                   => true,
			'read_private_shop_coupons'    => true,
			'publish_shop_coupons'         => true,
			'edit_shop_coupons'            => true,
			'edit_published_shop_coupons'  => true,
			'edit_private_shop_coupons'    => true,
			'edit_others_shop_coupons'     => true,
			'manage_product_terms'         => true,
			'edit_product_terms'           => true,
			'view_woocommerce_pos_costs'   => true,
			'view_woocommerce_pos_settings'       => true,
			'view_woocommerce_pos_health'         => true,
			'view_woocommerce_pos_orders_page'    => true,
			'view_woocommerce_pos_customers_page' => true,
			'apply_woocommerce_pos_discounts'       => true,
			'edit_woocommerce_pos_prices'           => true,
			'apply_woocommerce_pos_coupons'         => true,
			'add_woocommerce_pos_custom_lines'      => true,
			'edit_woocommerce_pos_taxes'            => true,
			'void_woocommerce_pos_sales'            => true,
			'refund_woocommerce_pos_sales'          => true,
			'reopen_woocommerce_pos_sales'          => true,
			'edit_woocommerce_pos_order_status'     => true,
			'view_others_woocommerce_pos_sales'     => true,
			'view_woocommerce_pos_customer_details' => true,
			'edit_woocommerce_pos_stock'            => true,
			'open_woocommerce_pos_drawer'           => true,
			'view_woocommerce_pos_expected_cash'    => true,
		);

		$expected = array(
			'cashier'       => $cashier_capabilities,
			'administrator' => array(
				'manage_woocommerce_pos',
				'manage_woocommerce_pos_cash',
				'view_woocommerce_pos_reports',
				'manage_woocommerce_pos_closures',
				'reassign_woocommerce_pos_sales',
				'access_woocommerce_pos',
				'edit_wcpos_store',
				'read_wcpos_store',
				'delete_wcpos_store',
				'edit_wcpos_stores',
				'edit_others_wcpos_stores',
				'publish_wcpos_stores',
				'read_private_wcpos_stores',
				'delete_wcpos_stores',
				'delete_private_wcpos_stores',
				'delete_published_wcpos_stores',
				'delete_others_wcpos_stores',
				'edit_private_wcpos_stores',
				'edit_published_wcpos_stores',
				'view_woocommerce_pos_costs',
				'view_woocommerce_pos_settings',
				'view_woocommerce_pos_health',
				'view_woocommerce_pos_orders_page',
				'view_woocommerce_pos_customers_page',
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
				'edit_woocommerce_pos_stock',
				'open_woocommerce_pos_drawer',
				'view_woocommerce_pos_expected_cash',
			),
			'shop_manager'  => array(
				'manage_woocommerce_pos',
				'access_woocommerce_pos',
				'manage_woocommerce_pos_cash',
				'view_woocommerce_pos_reports',
				'manage_woocommerce_pos_closures',
				'reassign_woocommerce_pos_sales',
				'view_woocommerce_pos_costs',
				'view_woocommerce_pos_settings',
				'view_woocommerce_pos_health',
				'view_woocommerce_pos_orders_page',
				'view_woocommerce_pos_customers_page',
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
				'edit_woocommerce_pos_stock',
				'open_woocommerce_pos_drawer',
				'view_woocommerce_pos_expected_cash',
			),
		);
		$actual = Activator::role_capability_definition();
		$this->assertEqualsCanonicalizing( array_keys( $expected['cashier'] ), array_keys( $actual['cashier'] ) );
		foreach ( $actual['cashier'] as $grant ) {
			$this->assertSame( true, $grant );
		}
		foreach ( array( 'administrator', 'shop_manager' ) as $role ) {
			$this->assertEqualsCanonicalizing( $expected[ $role ], $actual[ $role ] );
		}
	}

	/** Access vocabulary and activation defaults come from the registry. */
	public function test_registry_is_the_only_capability_source(): void {
		$this->assertSame( Permission_Registry::capability_names(), Access_Section::capability_names() );
		$definition = Activator::role_capability_definition();
		foreach ( Permission_Registry::defaults_for_role( 'cashier' ) as $capability ) {
			$this->assertContains( $capability, array_merge( array( 'access_woocommerce_pos' ), array_keys( $definition['cashier'] ) ) );
		}

		( new Activator() )->single_activate( false );

		foreach ( array( 'administrator', 'shop_manager', 'cashier' ) as $role ) {
			foreach ( Permission_Registry::defaults_for_role( $role ) as $capability ) {
				$this->assertTrue( get_role( $role )->has_cap( $capability ), $role . ': ' . $capability );
			}
		}
	}

	/** A fresh cashier is served exactly its registry defaults, in order. */
	public function test_effective_capabilities_of_a_default_cashier_are_its_registry_defaults(): void {
		remove_role( 'cashier' );
		( new Activator() )->single_activate( false );
		$user = new WP_User( self::factory()->user->create( array( 'role' => 'cashier' ) ) );

		$this->assertSame( Permission_Registry::defaults_for_role( 'cashier' ), Access_Section::effective_capabilities( $user ) );
	}

	/** Every owner-facing row has a translated label and a named group. */
	public function test_rows_name_every_owner_facing_row(): void {
		$entries  = Permission_Registry::entries();
		$expected = array_diff( array_unique( array_column( $entries, 'row' ) ), array( 'pos_prerequisites' ) );
		sort( $expected );

		$rows   = Permission_Registry::rows();
		$groups = Permission_Registry::groups();
		$actual = array_keys( $rows );
		sort( $actual );

		$this->assertSame( $expected, $actual );
		foreach ( $rows as $id => $row ) {
			$first = array_search( $id, array_column( $entries, 'row' ), true );
			$this->assertNotEmpty( $row['label'] );
			$this->assertArrayHasKey( $entries[ $first ]['group'], $groups );
		}
	}

	/** The table follows screen order rather than capability API order. */
	public function test_access_screen_lists_rows_and_groups_in_screen_order(): void {
		$expected = array(
			'use_pos', 'manage_settings',
			'discounts', 'edit_prices', 'apply_coupons', 'custom_lines', 'edit_taxes', 'void_sales',
			'refund_sales', 'reopen_sales', 'order_status', 'reassign_sales', 'view_others_sales',
			'add_customer', 'edit_customer', 'customer_details',
			'edit_products', 'edit_stock', 'delete_products', 'view_costs', 'manage_coupons', 'delete_coupons', 'manage_categories',
			'manage_cash', 'open_drawer', 'expected_cash', 'approve_variance',
			'reports', 'pos_settings', 'health', 'orders_page', 'customers_page',
		);

		$table = Permission_Registry::access_screen();

		$this->assertSame( $expected, array_column( $table['rows'], 'id' ) );
		$this->assertSame( array( 'pos', 'selling', 'after_sale', 'customers', 'products', 'cash', 'pages' ), array_column( $table['groups'], 'id' ) );
	}

	/** The 2.1.0 rows carry their contract metadata and owner-facing label. */
	public function test_two_point_one_rows_are_registered_with_their_kind_tier_and_split(): void {
		// Capability => row, group, kind, tier, split_from, label.
		$expected = array(
			'apply_woocommerce_pos_discounts'       => array( 'discounts', 'selling', 'action', 'store', null, 'Give a discount (cart or line)' ),
			'edit_woocommerce_pos_prices'           => array( 'edit_prices', 'selling', 'action', 'store', null, "Change a line's price" ),
			'apply_woocommerce_pos_coupons'         => array( 'apply_coupons', 'selling', 'action', 'store', null, 'Apply a coupon' ),
			'add_woocommerce_pos_custom_lines'      => array( 'custom_lines', 'selling', 'action', 'store', null, 'Add a custom item, fee or shipping' ),
			'edit_woocommerce_pos_taxes'            => array( 'edit_taxes', 'selling', 'action', 'store', null, 'Change tax or mark a sale tax exempt' ),
			'void_woocommerce_pos_sales'            => array( 'void_sales', 'selling', 'action', 'store', null, 'Void an open sale' ),
			'refund_woocommerce_pos_sales'          => array( 'refund_sales', 'after_sale', 'action', 'store', null, 'Refund' ),
			'reopen_woocommerce_pos_sales'          => array( 'reopen_sales', 'after_sale', 'action', 'store', null, 'Reopen or edit a completed sale' ),
			'edit_woocommerce_pos_order_status'     => array( 'order_status', 'after_sale', 'action', 'store', null, "Change an order's status" ),
			'view_others_woocommerce_pos_sales'     => array( 'view_others_sales', 'after_sale', 'scope', 'till', null, "See other cashiers' sales" ),
			'view_woocommerce_pos_customer_details' => array( 'customer_details', 'customers', 'data', 'store', null, 'See customer contact details' ),
			'edit_woocommerce_pos_stock'            => array( 'edit_stock', 'products', 'action', 'store', 'edit_products', 'Change stock levels' ),
			'open_woocommerce_pos_drawer'           => array( 'open_drawer', 'cash', 'action', 'store', 'manage_woocommerce_pos_cash', 'Open the drawer without a sale' ),
			'view_woocommerce_pos_expected_cash'    => array( 'expected_cash', 'cash', 'data', 'store', 'view_woocommerce_pos_reports', 'See expected cash' ),
		);

		$entries = array_column( Permission_Registry::entries(), null, 'capability' );
		$rows    = array_column( Permission_Registry::access_screen()['rows'], null, 'id' );

		foreach ( $expected as $capability => list( $row, $group, $kind, $tier, $split_from, $label ) ) {
			$this->assertArrayHasKey( $capability, $entries );
			$entry = $entries[ $capability ];
			$this->assertSame( $row, $entry['row'], $capability );
			$this->assertSame( $group, $entry['group'], $capability );
			$this->assertSame( $kind, $entry['kind'], $capability );
			$this->assertSame( $tier, $entry['tier'], $capability );
			$this->assertSame( array( 'administrator', 'shop_manager', 'cashier' ), $entry['defaults'], $capability );
			$this->assertSame( '2.1.0', $entry['introduced'], $capability );
			$this->assertSame( $split_from, $entry['split_from'], $capability );
			$this->assertSame( $label, $rows[ $row ]['label'], $capability );
			$this->assertSame( array( $capability ), $rows[ $row ]['capabilities'], $capability );
		}
	}

	/** Rows carry their ordered capabilities, registry metadata and administrator lock. */
	public function test_access_screen_row_carries_its_capabilities_kind_and_note(): void {
		$expected = array(
			'edit_product', 'edit_products', 'edit_others_products',
			'edit_private_products', 'edit_published_products', 'publish_products',
		);

		$rows = array_column( Permission_Registry::access_screen()['rows'], null, 'id' );

		$this->assertSame( $expected, $rows['edit_products']['capabilities'] );
		$this->assertSame( 'data', $rows['view_costs']['kind'] );
		$this->assertSame( 'store', $rows['view_costs']['tier'] );
		$this->assertSame( 'products', $rows['view_costs']['group'] );
		$this->assertSame( "When off: your store stops sending cost, profit and margin to this role's tills.", $rows['view_costs']['note'] );
		$this->assertSame( 'page', $rows['reports']['kind'] );
		$this->assertNull( $rows['reports']['note'] );
		$this->assertTrue( $rows['use_pos']['administrator_locked'] );
		$this->assertTrue( $rows['manage_settings']['administrator_locked'] );
		$this->assertFalse( $rows['reports']['administrator_locked'] );
	}

	/** The "Manage categories" row carries the category read and edit capabilities, in that order (#2989). */
	public function test_manage_categories_row_carries_category_read_and_edit(): void {
		// Act.
		$rows = array_column( Permission_Registry::access_screen()['rows'], null, 'id' );

		// Assert.
		$this->assertSame( array( 'manage_product_terms', 'edit_product_terms' ), $rows['manage_categories']['capabilities'] );
	}

	/** Product and coupon read capabilities are POS prerequisites, not an editable Access row. */
	public function test_read_capabilities_sit_with_the_pos_prerequisites_not_an_editable_row(): void {
		$entries = array_column( Permission_Registry::entries(), null, 'capability' );
		$rows    = Permission_Registry::access_screen()['rows'];

		foreach ( array( 'read_private_products', 'read_private_shop_coupons' ) as $capability ) {
			$this->assertSame( 'pos_prerequisites', $entries[ $capability ]['row'] );
			foreach ( $rows as $row ) {
				$this->assertSame( false, in_array( $capability, $row['capabilities'], true ) );
			}
		}
	}

	/** Registry entries without owner-facing names stay out of the table. */
	public function test_access_screen_leaves_out_rows_without_a_name(): void {
		Permission_Registry::add_test_entry( array( 'capability' => 'wcpos_test_unnamed' ) );
		try {
			$rows = Permission_Registry::access_screen()['rows'];

			$this->assertNotContains( 'pos_prerequisites', array_column( $rows, 'id' ) );
			$this->assertNotContains( 'wcpos_test_unnamed', array_column( $rows, 'id' ) );
			foreach ( $rows as $row ) {
				$this->assertNotContains( 'wcpos_test_unnamed', $row['capabilities'] );
			}
		} finally {
			Permission_Registry::reset_test_entries();
		}
	}

	/** Seeing cost is a data permission introduced in 2.1.0 under its own label. */
	public function test_view_costs_is_a_data_permission_introduced_in_two_point_two(): void {
		$entries = array_column( Permission_Registry::entries(), null, 'capability' );

		$this->assertArrayHasKey( 'view_woocommerce_pos_costs', $entries );
		$entry = $entries['view_woocommerce_pos_costs'];
		$this->assertSame( 'view_costs', $entry['row'] );
		$this->assertSame( 'products', $entry['group'] );
		$this->assertSame( 'data', $entry['kind'] );
		$this->assertSame( 'store', $entry['tier'] );
		$this->assertSame( array( 'administrator', 'shop_manager', 'cashier' ), $entry['defaults'] );
		$this->assertSame( '2.1.0', $entry['introduced'] );
		$this->assertNull( $entry['split_from'] );
		$this->assertSame( 'See cost, profit and margin', Permission_Registry::rows()['view_costs']['label'] );
	}

	/** Page permissions expose their enforcement tier and limitations on the Access screen. */
	public function test_page_permissions_are_page_rows_introduced_in_two_point_two(): void {
		$expected = array(
			'view_woocommerce_pos_settings'       => array( 'pos_settings', 'none', 'POS settings' ),
			'view_woocommerce_pos_health'         => array( 'health', 'store', 'Store health and logs' ),
			'view_woocommerce_pos_orders_page'    => array( 'orders_page', 'none', 'Orders' ),
			'view_woocommerce_pos_customers_page' => array( 'customers_page', 'none', 'Customers' ),
		);

		$entries = array_column( Permission_Registry::entries(), null, 'capability' );
		$rows    = array_column( Permission_Registry::access_screen()['rows'], null, 'id' );

		foreach ( $expected as $capability => list( $row, $tier, $label ) ) {
			$entry = $entries[ $capability ];
			$this->assertSame( $row, $entry['row'] );
			$this->assertSame( 'pages', $entry['group'] );
			$this->assertSame( 'page', $entry['kind'] );
			$this->assertSame( $tier, $entry['tier'] );
			$this->assertSame( array( 'administrator', 'shop_manager', 'cashier' ), $entry['defaults'] );
			$this->assertSame( '2.1.0', $entry['introduced'] );
			$this->assertSame( null, $entry['split_from'] );
			$this->assertSame( $label, $rows[ $row ]['label'] );
		}
		foreach ( array( 'pos_settings', 'orders_page', 'customers_page' ) as $row ) {
			$this->assertSame( 'Not enforced yet. Coming in a later update.', $rows[ $row ]['note'], $row );
		}
		$this->assertSame( null, $rows['health']['note'] );
		$this->assertSame( 'none', $rows['orders_page']['tier'] );
	}

	public function test_view_others_sales_row_is_hidden_at_the_till(): void {
		$rows = array_column( Permission_Registry::access_screen()['rows'], null, 'id' );
		$row  = $rows['view_others_sales'];

		$this->assertSame(
			array( 'till', null, array( 'view_others_woocommerce_pos_sales' ) ),
			array( $row['tier'], $row['note'], $row['capabilities'] )
		);
	}

	/** Unenforced page permissions stay granted by default and switchable on the Access screen. */
	public function test_unenforced_page_rows_keep_their_default_grants(): void {
		$entries = array_column( Permission_Registry::entries(), null, 'capability' );
		$rows    = array_column( Permission_Registry::access_screen()['rows'], null, 'id' );
		$pages   = array(
			'pos_settings'   => 'view_woocommerce_pos_settings',
			'orders_page'    => 'view_woocommerce_pos_orders_page',
			'customers_page' => 'view_woocommerce_pos_customers_page',
		);
		foreach ( $pages as $row => $capability ) {
			$this->assertSame( array( 'administrator', 'shop_manager', 'cashier' ), $entries[ $capability ]['defaults'] );
			$this->assertArrayHasKey( $row, $rows );
			$this->assertFalse( $rows[ $row ]['administrator_locked'] );
			$this->assertSame( array( $capability ), $rows[ $row ]['capabilities'] );
		}
	}

	/** A capability exposed by an extension is served when the cashier holds it. */
	public function test_filter_added_capability_reaches_the_cashier_record(): void {
		$filter = static function ( $settings ) {
			$settings['cashier']['capabilities']['wcpos']['wcpos_test_extra_cap'] = get_role( 'cashier' )->has_cap( 'wcpos_test_extra_cap' );
			return $settings;
		};
		add_filter( 'wcpos_access_settings', $filter );
		get_role( 'cashier' )->add_cap( 'wcpos_test_extra_cap' );
		try {
			$user = new WP_User( self::factory()->user->create( array( 'role' => 'cashier' ) ) );
			$data = Cashier::instance()->get_cashier_data( $user, false );

			$this->assertContains( 'wcpos_test_extra_cap', $data['capabilities'] );
		} finally {
			remove_filter( 'wcpos_access_settings', $filter );
			get_role( 'cashier' )->remove_cap( 'wcpos_test_extra_cap' );
		}
	}
}
