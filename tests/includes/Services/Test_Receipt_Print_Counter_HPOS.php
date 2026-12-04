<?php
/**
 * Receipt print counter under HPOS storage.
 *
 * @package WCPOS\WooCommercePOS\Tests\Services
 */

namespace WCPOS\WooCommercePOS\Tests\Services;

use Automattic\WooCommerce\Internal\DataStores\Orders\CustomOrdersTableController;
use Automattic\WooCommerce\RestApi\UnitTests\Helpers\HPOSToggleTrait;
use Automattic\WooCommerce\RestApi\UnitTests\Helpers\OrderHelper;
use Automattic\WooCommerce\Utilities\OrderUtil;
use WCPOS\WooCommercePOS\Services\Order_Meta_Store;
use WCPOS\WooCommercePOS\Services\Receipt_Print_Counter;

/** The counter's forced read under the lock with the custom orders table enabled. */
class Test_Receipt_Print_Counter_HPOS extends \WC_REST_Unit_Test_Case {
	use HPOSToggleTrait;

	/**
	 * Enable HPOS.
	 */
	public function setUp(): void {
		parent::setUp();

		add_filter( 'wc_allow_changing_orders_storage_while_sync_is_pending', '__return_true' );
		$this->setup_cot();
		$this->toggle_cot_feature_and_usage( true );
	}

	/**
	 * Restore posts storage.
	 */
	public function tearDown(): void {
		$this->toggle_cot_feature_and_usage( false );
		$this->clean_up_cot_setup();
		remove_filter( 'wc_allow_changing_orders_storage_while_sync_is_pending', '__return_true' );

		parent::tearDown();
	}

	/** With WooCommerce's HPOS data-store caching on, a count another request stored after this one cached the order is the one counted on. */
	public function test_count_reads_a_count_stored_after_the_order_was_cached_with_hpos_datastore_caching(): void {
		if ( ! defined( CustomOrdersTableController::class . '::HPOS_DATASTORE_CACHING_ENABLED_OPTION' ) ) {
			$this->markTestSkipped( 'This WooCommerce version has no HPOS data-store caching.' );
		}
		update_option( CustomOrdersTableController::HPOS_DATASTORE_CACHING_ENABLED_OPTION, 'yes' );
		try {
			$this->assertTrue( OrderUtil::custom_orders_table_datastore_cache_enabled(), 'Precondition: data-store caching is on.' );

			// Arrange: this request prints once and caches the order; another request then prints and stores 2.
			global $wpdb;
			$order = OrderHelper::create_order();
			$this->assertSame( 1, ( new Receipt_Print_Counter() )->count( $order ) );
			$cached = wc_get_order( $order->get_id() );
			$this->assertSame( '1', $cached->get_meta( '_wcpos_receipt_print_count' ), 'Precondition: this request has cached the order.' );
			$s = Order_Meta_Store::schema();
			$wpdb->query( $wpdb->prepare( "UPDATE {$s['meta']} SET meta_value = '2' WHERE {$s['owner']} = %d AND meta_key = '_wcpos_receipt_print_count'", $order->get_id() ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Order_Meta_Store table and column names.

			// Act.
			$count = ( new Receipt_Print_Counter() )->count( $cached );

			// Assert.
			$this->assertSame( 3, $count );
			$this->assertSame( '3', $wpdb->get_var( $wpdb->prepare( "SELECT meta_value FROM {$s['meta']} WHERE {$s['owner']} = %d AND meta_key = '_wcpos_receipt_print_count'", $order->get_id() ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Order_Meta_Store table and column names.
		} finally {
			delete_option( CustomOrdersTableController::HPOS_DATASTORE_CACHING_ENABLED_OPTION );
		}
	}
}
