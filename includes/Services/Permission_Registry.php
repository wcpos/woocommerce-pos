<?php
/**
 * The POS capability vocabulary and default grants.
 *
 * @package WCPOS\WooCommercePOS\Services
 */

namespace WCPOS\WooCommercePOS\Services;

/** Declares each POS capability once, in API order. */
final class Permission_Registry {
	/**
	 * Capabilities introduced before this version predate the marker and are handled
	 * by the per-role snapshot; capabilities introduced at or after it are granted once by the marker.
	 */
	public const MARKER_BASELINE = '2.1.0';

	/** Rows an administrator always keeps: the Access write never removes their capabilities from that role. */
	public const ADMINISTRATOR_ROWS = array( 'use_pos', 'manage_settings' );

	/**
	 * Entries appended by tests.
	 *
	 * @var array[]
	 */
	private static $test_entries = array();

	/**
	 * Get entries without loading translations during activation.
	 *
	 * Tier is one of `store` (the store refuses the action), `till` (the till only hides it),
	 * or `none` (not enforced yet).
	 *
	 * @return array[] Capability, row, group, kind, tier, defaults, introduced, split_from, and an optional
	 *                 requires: capabilities a role must also hold to receive the marker grant.
	 */
	public static function entries(): array {
		$managers            = array( 'administrator', 'shop_manager' );
		$all                 = array( 'administrator', 'shop_manager', 'cashier' );
		$cashier             = array( 'cashier' );
		// WC 9.9 replaced promote_users with create_customers for customer creation.
		$customer_create_cap = \defined( 'WC_VERSION' ) && version_compare( WC_VERSION, '9.9', '>=' ) // @phpstan-ignore-line
			? 'create_customers'
			: 'promote_users';
		// Capability => row, group, default roles, in the existing API order.
		$rows = array(
			'access_woocommerce_pos'          => array( 'use_pos', 'pos', $all ),
			'manage_woocommerce_pos'          => array( 'manage_settings', 'pos', $managers ),
			'manage_woocommerce_pos_cash'     => array( 'manage_cash', 'cash', $all ),
			'view_woocommerce_pos_reports'    => array( 'reports', 'pages', $all ),
			'manage_woocommerce_pos_closures' => array( 'approve_variance', 'cash', $managers ),
			'reassign_woocommerce_pos_sales'  => array( 'reassign_sales', 'after_sale', $managers ),
			$customer_create_cap              => array( 'add_customer', 'customers', $cashier ),
			'read_private_products'           => array( 'pos_prerequisites', 'pos', $cashier ),
			'edit_product'                    => array( 'edit_products', 'products', $cashier ),
			'edit_products'                   => array( 'edit_products', 'products', $cashier ),
			'edit_others_products'            => array( 'edit_products', 'products', $cashier ),
			'edit_private_products'           => array( 'edit_products', 'products', $cashier ),
			'edit_published_products'         => array( 'edit_products', 'products', $cashier ),
			'publish_products'                => array( 'edit_products', 'products', $cashier ),
			'delete_product'                  => array( 'delete_products', 'products', array() ),
			'delete_products'                 => array( 'delete_products', 'products', array() ),
			'delete_others_products'          => array( 'delete_products', 'products', array() ),
			'delete_private_products'         => array( 'delete_products', 'products', array() ),
			'delete_published_products'       => array( 'delete_products', 'products', array() ),
			'read_private_shop_orders'        => array( 'pos_prerequisites', 'pos', $cashier ),
			'publish_shop_orders'             => array( 'pos_prerequisites', 'pos', $cashier ),
			'edit_shop_orders'                => array( 'pos_prerequisites', 'pos', $cashier ),
			'edit_others_shop_orders'         => array( 'pos_prerequisites', 'pos', $cashier ),
			'edit_users'                      => array( 'edit_customer', 'customers', $cashier ),
			'list_users'                      => array( 'pos_prerequisites', 'pos', $cashier ),
			'manage_product_terms'            => array( 'manage_categories', 'products', $cashier ),
			'read_private_shop_coupons'       => array( 'pos_prerequisites', 'pos', $cashier ),
			'edit_shop_coupons'               => array( 'manage_coupons', 'products', $cashier ),
			'edit_others_shop_coupons'        => array( 'manage_coupons', 'products', $cashier ),
			'edit_private_shop_coupons'       => array( 'manage_coupons', 'products', $cashier ),
			'edit_published_shop_coupons'     => array( 'manage_coupons', 'products', $cashier ),
			'publish_shop_coupons'            => array( 'manage_coupons', 'products', $cashier ),
			'delete_shop_coupons'             => array( 'delete_coupons', 'products', array() ),
			'delete_others_shop_coupons'      => array( 'delete_coupons', 'products', array() ),
			'delete_private_shop_coupons'     => array( 'delete_coupons', 'products', array() ),
			'delete_published_shop_coupons'   => array( 'delete_coupons', 'products', array() ),
			'read'                            => array( 'pos_prerequisites', 'pos', $cashier ),
		);
		$entries = array();
		foreach ( $rows as $capability => list( $row, $group, $defaults ) ) {
			$entries[] = array(
				'capability' => $capability,
				'row'        => $row,
				'group'      => $group,
				'kind'       => 'reports' === $row ? 'page' : 'action',
				'tier'       => 'store',
				'defaults'   => $defaults,
				'introduced' => '2.0.0',
				'split_from' => null,
			);
		}
		// Data permissions close the wcpos API group, so registry order stays API order.
		$after_wcpos = 1 + (int) array_search( 'reassign_woocommerce_pos_sales', array_column( $entries, 'capability' ), true );
		$data        = array(
			array(
				'capability' => 'view_woocommerce_pos_costs',
				'row'        => 'view_costs',
				'group'      => 'products',
				'kind'       => 'data',
				'tier'       => 'store',
				'defaults'   => $all,
				'introduced' => '2.1.0',
				'split_from' => null,
			),
			array(
				'capability' => 'view_woocommerce_pos_settings',
				'row'        => 'pos_settings',
				'group'      => 'pages',
				'kind'       => 'page',
				'tier'       => 'none',
				'defaults'   => $all,
				'introduced' => '2.1.0',
				'split_from' => null,
			),
			array(
				'capability' => 'view_woocommerce_pos_health',
				'row'        => 'health',
				'group'      => 'pages',
				'kind'       => 'page',
				'tier'       => 'store',
				'defaults'   => $all,
				'introduced' => '2.1.0',
				'split_from' => null,
			),
			array(
				'capability' => 'view_woocommerce_pos_orders_page',
				'row'        => 'orders_page',
				'group'      => 'pages',
				'kind'       => 'page',
				'tier'       => 'none',
				'defaults'   => $all,
				'introduced' => '2.1.0',
				'split_from' => null,
			),
			array(
				'capability' => 'view_woocommerce_pos_customers_page',
				'row'        => 'customers_page',
				'group'      => 'pages',
				'kind'       => 'page',
				'tier'       => 'none',
				'defaults'   => $all,
				'introduced' => '2.1.0',
				'split_from' => null,
			),
			array(
				'capability' => 'apply_woocommerce_pos_discounts',
				'row'        => 'discounts',
				'group'      => 'selling',
				'kind'       => 'action',
				'tier'       => 'store',
				'defaults'   => $all,
				'introduced' => '2.1.0',
				'split_from' => null,
			),
			array(
				'capability' => 'edit_woocommerce_pos_prices',
				'row'        => 'edit_prices',
				'group'      => 'selling',
				'kind'       => 'action',
				'tier'       => 'store',
				'defaults'   => $all,
				'introduced' => '2.1.0',
				'split_from' => null,
			),
			array(
				'capability' => 'apply_woocommerce_pos_coupons',
				'row'        => 'apply_coupons',
				'group'      => 'selling',
				'kind'       => 'action',
				'tier'       => 'store',
				'defaults'   => $all,
				'introduced' => '2.1.0',
				'split_from' => null,
			),
			array(
				'capability' => 'add_woocommerce_pos_custom_lines',
				'row'        => 'custom_lines',
				'group'      => 'selling',
				'kind'       => 'action',
				'tier'       => 'store',
				'defaults'   => $all,
				'introduced' => '2.1.0',
				'split_from' => null,
			),
			array(
				'capability' => 'edit_woocommerce_pos_taxes',
				'row'        => 'edit_taxes',
				'group'      => 'selling',
				'kind'       => 'action',
				'tier'       => 'store',
				'defaults'   => $all,
				'introduced' => '2.1.0',
				'split_from' => null,
			),
			array(
				'capability' => 'void_woocommerce_pos_sales',
				'row'        => 'void_sales',
				'group'      => 'selling',
				'kind'       => 'action',
				'tier'       => 'store',
				'defaults'   => $all,
				'introduced' => '2.1.0',
				'split_from' => null,
			),
			array(
				'capability' => 'refund_woocommerce_pos_sales',
				'row'        => 'refund_sales',
				'group'      => 'after_sale',
				'kind'       => 'action',
				'tier'       => 'store',
				'defaults'   => $all,
				'introduced' => '2.1.0',
				'split_from' => null,
			),
			array(
				'capability' => 'reopen_woocommerce_pos_sales',
				'row'        => 'reopen_sales',
				'group'      => 'after_sale',
				'kind'       => 'action',
				'tier'       => 'store',
				'defaults'   => $all,
				'introduced' => '2.1.0',
				'split_from' => null,
			),
			array(
				'capability' => 'edit_woocommerce_pos_order_status',
				'row'        => 'order_status',
				'group'      => 'after_sale',
				'kind'       => 'action',
				'tier'       => 'store',
				'defaults'   => $all,
				'introduced' => '2.1.0',
				'split_from' => null,
			),
			array(
				'capability' => 'view_others_woocommerce_pos_sales',
				'row'        => 'view_others_sales',
				'group'      => 'after_sale',
				'kind'       => 'scope',
				'tier'       => 'store',
				'defaults'   => $all,
				'introduced' => '2.1.0',
				'split_from' => null,
			),
			array(
				'capability' => 'view_woocommerce_pos_customer_details',
				'row'        => 'customer_details',
				'group'      => 'customers',
				'kind'       => 'data',
				'tier'       => 'store',
				'defaults'   => $all,
				'introduced' => '2.1.0',
				'split_from' => null,
			),
			array(
				'capability' => 'edit_woocommerce_pos_stock',
				'row'        => 'edit_stock',
				'group'      => 'products',
				'kind'       => 'action',
				'tier'       => 'store',
				'defaults'   => $all,
				'introduced' => '2.1.0',
				'split_from' => 'edit_products',
			),
			array(
				'capability' => 'open_woocommerce_pos_drawer',
				'row'        => 'open_drawer',
				'group'      => 'cash',
				'kind'       => 'action',
				'tier'       => 'store',
				'defaults'   => $all,
				'introduced' => '2.1.0',
				'split_from' => 'manage_woocommerce_pos_cash',
			),
			array(
				'capability' => 'view_woocommerce_pos_expected_cash',
				'row'        => 'expected_cash',
				'group'      => 'cash',
				'kind'       => 'data',
				'tier'       => 'store',
				'defaults'   => $all,
				'introduced' => '2.1.0',
				'split_from' => 'view_woocommerce_pos_reports',
			),
		);
		array_splice( $entries, $after_wcpos, 0, $data );
		// WooCommerce checks edit_product_terms for a category create or edit, so the row's split follows its read cap.
		$after_terms = 1 + (int) array_search( 'manage_product_terms', array_column( $entries, 'capability' ), true );
		$terms_edit  = array(
			'capability' => 'edit_product_terms',
			'row'        => 'manage_categories',
			'group'      => 'products',
			'kind'       => 'action',
			'tier'       => 'store',
			'defaults'   => $cashier,
			'introduced' => '2.1.0',
			'split_from' => 'manage_product_terms',
			// A WooCommerce capability: a non-POS role keeps its own category setup.
			'requires'   => array( 'access_woocommerce_pos' ),
		);
		array_splice( $entries, $after_terms, 0, array( $terms_edit ) );
		return array_merge( $entries, self::$test_entries );
	}

	/** Get capability names in registry order. */
	public static function capability_names(): array {
		return array_column( self::entries(), 'capability' );
	}

	/**
	 * Get the legacy API group for a capability.
	 *
	 * @param string $capability Capability name.
	 */
	public static function api_group( string $capability ): string {
		if ( 'read' === $capability ) {
			return 'wp';
		}
		return false !== strpos( $capability, 'woocommerce_pos' ) ? 'wcpos' : 'wc';
	}

	/**
	 * Get a role's default grants in registry order.
	 *
	 * @param string $role Role slug.
	 */
	public static function defaults_for_role( string $role ): array {
		$defaults = array();
		foreach ( self::entries() as $entry ) {
			if ( in_array( $role, $entry['defaults'], true ) ) {
				$defaults[] = $entry['capability'];
			}
		}
		return $defaults;
	}

	/**
	 * Owner-facing group names, in screen order.
	 *
	 * @return array<string,string> Group id => name.
	 */
	public static function groups(): array {
		return array(
			'pos'        => __( 'Using the POS', 'woocommerce-pos' ),
			'selling'    => __( 'Selling', 'woocommerce-pos' ),
			'after_sale' => __( 'After the sale', 'woocommerce-pos' ),
			'customers'  => __( 'Customers', 'woocommerce-pos' ),
			'products'   => __( 'Products', 'woocommerce-pos' ),
			'cash'       => __( 'Cash', 'woocommerce-pos' ),
			'pages'      => __( 'Pages', 'woocommerce-pos' ),
		);
	}

	/**
	 * Owner-facing rows in screen order: the name, and the one line a row that works differently carries.
	 *
	 * @return array<string,array{label:string,note:?string}> Row id => label and note.
	 */
	public static function rows(): array {
		$labels = array(
			'use_pos'           => __( 'Use the POS', 'woocommerce-pos' ),
			'manage_settings'   => __( 'Manage POS settings in WP Admin', 'woocommerce-pos' ),
			'discounts'         => __( 'Give a discount (cart or line)', 'woocommerce-pos' ),
			'edit_prices'       => __( "Change a line's price", 'woocommerce-pos' ),
			'apply_coupons'     => __( 'Apply a coupon', 'woocommerce-pos' ),
			'custom_lines'      => __( 'Add a custom item, fee or shipping', 'woocommerce-pos' ),
			'edit_taxes'        => __( 'Change tax or mark a sale tax exempt', 'woocommerce-pos' ),
			'void_sales'        => __( 'Void an open sale', 'woocommerce-pos' ),
			'refund_sales'      => __( 'Refund', 'woocommerce-pos' ),
			'reopen_sales'      => __( 'Reopen or edit a completed sale', 'woocommerce-pos' ),
			'order_status'      => __( "Change an order's status", 'woocommerce-pos' ),
			'reassign_sales'    => __( "Reassign a sale's cashier", 'woocommerce-pos' ),
			'view_others_sales' => __( "See other cashiers' sales", 'woocommerce-pos' ),
			'add_customer'      => __( 'Add a customer', 'woocommerce-pos' ),
			'edit_customer'     => __( 'Edit a customer', 'woocommerce-pos' ),
			'customer_details'  => __( 'See customer contact details', 'woocommerce-pos' ),
			'edit_products'     => __( 'Edit products', 'woocommerce-pos' ),
			'edit_stock'        => __( 'Change stock levels', 'woocommerce-pos' ),
			'delete_products'   => __( 'Delete products', 'woocommerce-pos' ),
			'view_costs'        => __( 'See cost, profit and margin', 'woocommerce-pos' ),
			'manage_coupons'    => __( 'Manage coupons', 'woocommerce-pos' ),
			'delete_coupons'    => __( 'Delete coupons', 'woocommerce-pos' ),
			'manage_categories' => __( 'Manage categories', 'woocommerce-pos' ),
			'manage_cash'       => __( 'Open and close the register, cash in and out', 'woocommerce-pos' ),
			'open_drawer'       => __( 'Open the drawer without a sale', 'woocommerce-pos' ),
			'expected_cash'     => __( 'See expected cash', 'woocommerce-pos' ),
			'approve_variance'  => __( 'Approve a variance or recount', 'woocommerce-pos' ),
			'reports'           => __( 'Reports', 'woocommerce-pos' ),
			'pos_settings'      => __( 'POS settings', 'woocommerce-pos' ),
			'health'            => __( 'Store health and logs', 'woocommerce-pos' ),
			'orders_page'       => __( 'Orders', 'woocommerce-pos' ),
			'customers_page'    => __( 'Customers', 'woocommerce-pos' ),
		);
		$rows = array();
		foreach ( $labels as $id => $label ) {
			$rows[ $id ] = array(
				'label' => $label,
				'note'  => null,
			);
		}
		/* translators: Shown under a permission on the Access screen. */
		$rows['view_costs']['note'] = __( "When off: your store stops sending cost, profit and margin to this role's tills.", 'woocommerce-pos' );
		/* translators: Shown under a permission on the Access screen. */
		$unenforced_note                = __( 'Not enforced yet. Coming in a later update.', 'woocommerce-pos' );
		$rows['pos_settings']['note']   = $unenforced_note;
		$rows['orders_page']['note']    = $unenforced_note;
		$rows['customers_page']['note'] = $unenforced_note;
		return $rows;
	}

	/**
	 * The Access screen's table: groups in screen order, and each owner-facing row with its capabilities.
	 *
	 * @return array{groups: list<array{id:string,label:string}>, rows: list<array{id:string,label:string,note:?string,group:string,kind:string,tier:string,capabilities:list<string>,administrator_locked:bool}>}
	 */
	public static function access_screen(): array {
		$by_row = array();
		foreach ( self::entries() as $entry ) {
			$by_row[ $entry['row'] ][] = $entry;
		}
		$rows = array();
		foreach ( self::rows() as $id => $row ) {
			if ( ! isset( $by_row[ $id ] ) ) {
				continue;
			}
			$first  = $by_row[ $id ][0];
			$rows[] = array(
				'id'                   => $id,
				'label'                => $row['label'],
				'note'                 => $row['note'],
				'group'                => $first['group'],
				'kind'                 => $first['kind'],
				'tier'                 => $first['tier'],
				'capabilities'         => array_column( $by_row[ $id ], 'capability' ),
				'administrator_locked' => in_array( $id, self::ADMINISTRATOR_ROWS, true ),
			);
		}
		$groups      = array();
		$used_groups = array_column( $rows, 'group' );
		foreach ( self::groups() as $id => $label ) {
			if ( in_array( $id, $used_groups, true ) ) {
				$groups[] = compact( 'id', 'label' );
			}
		}
		return compact( 'groups', 'rows' );
	}

	/**
	 * Append a test capability.
	 *
	 * @internal Tests only.
	 * @param array $entry Entry with at least a capability name.
	 */
	public static function add_test_entry( array $entry ): void {
		self::$test_entries[] = $entry + array(
			'row'        => $entry['capability'],
			'group'      => 'pos',
			'kind'       => 'action',
			'tier'       => 'store',
			'defaults'   => array(),
			'introduced' => self::MARKER_BASELINE,
			'split_from' => null,
		);
	}

	/**
	 * Clear appended entries.
	 *
	 * @internal Tests only.
	 */
	public static function reset_test_entries(): void {
		self::$test_entries = array();
	}
}
