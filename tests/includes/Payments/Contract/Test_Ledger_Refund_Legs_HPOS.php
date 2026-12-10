<?php
/**
 * Refunds returned across legs, under HPOS storage.
 *
 * @package WCPOS\WooCommercePOS\Tests\Payments\Contract
 */

namespace WCPOS\WooCommercePOS\Tests\Payments\Contract;

use Automattic\WooCommerce\RestApi\UnitTests\Helpers\HPOSToggleTrait;
use Automattic\WooCommerce\Internal\DataStores\Orders\CustomOrdersTableController;
use Automattic\WooCommerce\Utilities\OrderUtil;
use WCPOS\WooCommercePOS\Payments\Contract\Ledger;
use WCPOS\WooCommercePOS\Services\Order_Meta_Store;
use WCPOS\WooCommercePOS\Tests\Helpers\Ledger_Seed;

/** Re-runs every refund_legs case with the custom orders table enabled, where the data store caches meta. */
class Test_Ledger_Refund_Legs_HPOS extends Test_Ledger_Refund_Legs {
	use HPOSToggleTrait;

	/** Enable HPOS. */
	public function setUp(): void {
		parent::setUp();
		add_filter( 'wc_allow_changing_orders_storage_while_sync_is_pending', '__return_true' );
		$this->setup_cot();
		$this->toggle_cot_feature_and_usage( true );
	}

	/** Restore posts storage. */
	public function tearDown(): void {
		$this->toggle_cot_feature_and_usage( false );
		$this->clean_up_cot_setup();
		remove_filter( 'wc_allow_changing_orders_storage_while_sync_is_pending', '__return_true' );
		parent::tearDown();
	}

	/** The storage this class claims to exercise is the one in use. */
	public function test_hpos_storage_is_in_use(): void {
		$this->assertTrue( OrderUtil::custom_orders_table_usage_is_enabled() );
	}

	/** With the data store caching the order, a leg is judged against the row as stored, not as cached. */
	public function test_refund_legs_with_hpos_datastore_caching_judges_the_row_as_stored_not_as_cached(): void {
		if ( ! defined( CustomOrdersTableController::class . '::HPOS_DATASTORE_CACHING_ENABLED_OPTION' ) ) {
			$this->markTestSkipped( 'HPOS data-store caching needs a WooCommerce version that has it.' );
		}
		// A filter, not the option: nothing a commit could leave set for later tests.
		$on = static fn() => 'yes';
		add_filter( 'pre_option_' . CustomOrdersTableController::HPOS_DATASTORE_CACHING_ENABLED_OPTION, $on );
		try {
			$this->assertTrue( OrderUtil::custom_orders_table_datastore_cache_enabled(), 'Precondition: data-store caching is on.' );
			// Arrange: this request caches the order, then another request returns 15.00 of the row's 20.00.
			$order  = wc_create_order();
			$row    = array(
				'id'           => wp_generate_uuid4(),
				'method_id'    => 'pos_cash',
				'amount'       => '20.00',
				'status'       => 'captured',
				'kind'         => 'cash',
				'capture_mode' => 'manual',
			);
			Ledger_Seed::rows( $order->get_id(), array( $row ), false );
			$refund = new \WC_Order_Refund();
			$refund->set_parent_id( $order->get_id() );
			$refund->set_amount( '10.00' );
			$refund->save();
			$cached  = wc_get_order( $order->get_id() );
			$earlier = array(
				'id'           => 900001,
				'amount'       => '15.00',
				'status'       => 'succeeded',
				'provider_ref' => null,
			);
			$this->store_refunds_directly( $order->get_id(), array( $earlier ) );

			// Act.
			$result = Ledger::instance()->refund_legs(
				$cached,
				$refund->get_id(),
				array(
					array(
						'payment_id' => $row['id'],
						'amount'     => '10.00',
					),
				)
			);

			// Assert: only 5.00 is left, so nothing is returned and the earlier allocation stands.
			$this->assertInstanceOf( \WP_Error::class, $result );
			$this->assertSame( 'wcpos_refund_not_allocatable', $result->get_error_code() );
			$this->assertSame( array( $earlier ), $this->stored_ledger( $order->get_id() )['payments'][0]['refunds'] );
		} finally {
			remove_filter( 'pre_option_' . CustomOrdersTableController::HPOS_DATASTORE_CACHING_ENABLED_OPTION, $on );
		}
	}

	/**
	 * The stored ledger, read from the meta table.
	 *
	 * @param int $order_id Order ID.
	 */
	private function stored_ledger( int $order_id ): array {
		global $wpdb;
		$s = Order_Meta_Store::schema();
		return json_decode( (string) $wpdb->get_var( $wpdb->prepare( "SELECT meta_value FROM {$s['meta']} WHERE {$s['owner']} = %d AND meta_key = %s", $order_id, Ledger::META_KEY ) ), true ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Order_Meta_Store table and column names.
	}

	/**
	 * Store the first row's refunds the way another request's save leaves them: in the meta table, without
	 * clearing this request's caches.
	 *
	 * @param int   $order_id Order ID.
	 * @param array $refunds  Allocations.
	 */
	private function store_refunds_directly( int $order_id, array $refunds ): void {
		global $wpdb;
		$s      = Order_Meta_Store::schema();
		$ledger = $this->stored_ledger( $order_id );
		$ledger['payments'][0]['refunds']         = $refunds;
		$ledger['payments'][0]['refunded_amount'] = '15.00';
		$wpdb->query( $wpdb->prepare( "UPDATE {$s['meta']} SET meta_value = %s WHERE {$s['owner']} = %d AND meta_key = %s", wp_json_encode( $ledger ), $order_id, Ledger::META_KEY ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Order_Meta_Store table and column names.
	}
}
