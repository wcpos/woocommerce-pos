<?php
/**
 * The customer-details fill with HPOS order storage (roadmap#633).
 *
 * @package WCPOS\WooCommercePOS\Tests\Services
 */

namespace WCPOS\WooCommercePOS\Tests\Services;

use Automattic\WooCommerce\RestApi\UnitTests\Helpers\HPOSToggleTrait;
use Automattic\WooCommerce\Utilities\OrderUtil;

/**
 * Runs every fill case with orders in the custom orders table.
 */
class Test_Customer_Details_Guard_HPOS extends Test_Customer_Details_Guard {
	use HPOSToggleTrait;

	/** Turn HPOS on before the order fixtures are built. */
	protected function arrange_storage(): void {
		add_filter( 'wc_allow_changing_orders_storage_while_sync_is_pending', '__return_true' );
		$this->setup_cot();
		$this->toggle_cot_feature_and_usage( true );
	}

	/** Turn HPOS off. */
	public function tearDown(): void {
		$this->toggle_cot_feature_and_usage( false );
		$this->clean_up_cot_setup();
		remove_all_filters( 'wc_allow_changing_orders_storage_while_sync_is_pending' );
		parent::tearDown();
	}

	/** The storage this class claims to exercise is the one in use. */
	public function test_customer_details_guard_hpos_storage_is_in_use(): void {
		$this->assertTrue( OrderUtil::custom_orders_table_usage_is_enabled() );
	}
}
