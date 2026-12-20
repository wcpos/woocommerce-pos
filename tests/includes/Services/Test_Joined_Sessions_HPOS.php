<?php
/**
 * Joined session coverage with HPOS and compatibility sync disabled.
 *
 * @package WCPOS\WooCommercePOS\Tests\Services
 */

namespace WCPOS\WooCommercePOS\Tests\Services;

use Automattic\WooCommerce\Internal\DataStores\Orders\OrdersTableDataStore;
use Automattic\WooCommerce\RestApi\UnitTests\Helpers\HPOSToggleTrait;

require_once __DIR__ . '/Test_Joined_Sessions.php';

/** Run the joined session contracts against order-table storage. */
class Test_Joined_Sessions_HPOS extends Test_Joined_Sessions {
	use HPOSToggleTrait;

	/** Enable HPOS before creating fixture orders. */
	public function setUp(): void {
		parent::setUp();
		add_filter( 'wc_allow_changing_orders_storage_while_sync_is_pending', '__return_true' );
		$this->setup_cot();
		$this->disable_cot_sync();
	}

	/** Remove committed HPOS rows after the fixture rollback, then restore posts storage. */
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
				$wpdb->query( "DELETE FROM {$table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- WooCommerce table names.
			}
		} finally {
			// The parent already restored the hook snapshot; drop the sync-option filter the
			// helpers installed after it so later non-HPOS tests read the real option.
			remove_all_filters( 'pre_option_' . \Automattic\WooCommerce\Internal\DataStores\Orders\DataSynchronizer::ORDERS_DATA_SYNC_ENABLED_OPTION );
			$this->clean_up_cot_setup();
			remove_filter( 'wc_allow_changing_orders_storage_while_sync_is_pending', '__return_true' );
		}
	}
}
