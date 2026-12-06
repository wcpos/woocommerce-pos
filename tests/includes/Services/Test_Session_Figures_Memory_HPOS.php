<?php
/**
 * Session figure memory bounds with HPOS and compatibility sync disabled (woocommerce-pos#2939).
 *
 * Repo place: tests/includes/Services/Test_Session_Figures_Memory_HPOS.php
 *
 * @package WCPOS\WooCommercePOS\Tests\Services
 */

namespace WCPOS\WooCommercePOS\Tests\Services;

use Automattic\WooCommerce\Internal\DataStores\Orders\OrdersTableDataStore;
use Automattic\WooCommerce\RestApi\UnitTests\Helpers\HPOSToggleTrait;

require_once __DIR__ . '/Test_Session_Figures_Memory.php';

/** Run the memory bounds against order-table storage. */
class Test_Session_Figures_Memory_HPOS extends Test_Session_Figures_Memory {
	use HPOSToggleTrait;

	/** Enable HPOS before creating fixture orders. */
	public function setUp(): void {
		parent::setUp();
		add_filter( 'wc_allow_changing_orders_storage_while_sync_is_pending', '__return_true' );
		$this->setup_cot();
		$this->disable_cot_sync();
	}

	/** Restore posts storage; same order as Test_Session_Figures_HPOS::tearDown(). */
	public function tearDown(): void {
		parent::tearDown();
		global $wpdb;
		try {
			foreach ( array(
				OrdersTableDataStore::get_orders_table_name(),
				OrdersTableDataStore::get_addresses_table_name(),
				OrdersTableDataStore::get_operational_data_table_name(),
				OrdersTableDataStore::get_meta_table_name(),
			) as $table ) {
				$wpdb->query( "DELETE FROM {$table}" );
			}
		} finally {
			remove_all_filters( 'pre_option_' . \Automattic\WooCommerce\Internal\DataStores\Orders\DataSynchronizer::ORDERS_DATA_SYNC_ENABLED_OPTION );
			$this->clean_up_cot_setup();
			remove_filter( 'wc_allow_changing_orders_storage_while_sync_is_pending', '__return_true' );
		}
	}
}
