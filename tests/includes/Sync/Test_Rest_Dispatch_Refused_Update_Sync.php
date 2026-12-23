<?php
/**
 * The refused-update pins with WooCommerce's compatibility sync on.
 *
 * @package WCPOS\WooCommercePOS\Tests\Sync
 */

namespace WCPOS\WooCommercePOS\Tests\Sync;

use Automattic\WooCommerce\Internal\DataStores\Orders\OrdersTableDataStore;
use Automattic\WooCommerce\RestApi\UnitTests\Helpers\HPOSToggleTrait;

/**
 * Runs every Test_Rest_Dispatch_Refused_Update case with the posts table
 * authoritative and the compatibility sync on: each order save copies the order
 * into the orders table through WooCommerce's own migration, which manages a
 * transaction of its own. Both copies must be as they were after a refusal.
 *
 * @internal
 * @coversNothing
 */
class Test_Rest_Dispatch_Refused_Update_Sync extends Test_Rest_Dispatch_Refused_Update {
	use HPOSToggleTrait;

	/**
	 * Turn the sync on over posts storage after the inherited REST setup.
	 */
	public function setUp(): void {
		parent::setUp();
		$this->enable_cot_sync();
	}

	/**
	 * Turn the sync off after each inherited test.
	 */
	public function tearDown(): void {
		$this->disable_cot_sync();
		parent::tearDown();
	}

	/**
	 * The stored order, and its copy in the orders table.
	 *
	 * @param int $order_id Order id.
	 */
	protected function stored( int $order_id ): array {
		global $wpdb;
		$stored = parent::stored( $order_id );
		$table  = OrdersTableDataStore::get_orders_table_name();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Known internal table name.
		$stored['copy'] = $wpdb->get_row( $wpdb->prepare( "SELECT status, total_amount, date_updated_gmt FROM {$table} WHERE id = %d", $order_id ), ARRAY_A );

		return $stored;
	}

	/** The sync is really on: the accepted write reaches the copy. */
	public function test_accepted_update_still_writes(): void {
		parent::test_accepted_update_still_writes();

		$order_id = (int) wc_get_orders(
			array(
				'limit'  => 1,
				'return' => 'ids',
			)
		)[0];
		$this->assertSame( '29.00000000', $this->stored( $order_id )['copy']['total_amount'] );
	}
}
