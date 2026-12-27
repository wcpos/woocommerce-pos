<?php
/**
 * HPOS coverage for a tax ID key another plugin changed after WCPOS wrote it.
 *
 * @package WCPOS\WooCommercePOS\Tests\Services
 */

namespace WCPOS\WooCommercePOS\Tests\Services;

use Automattic\WooCommerce\RestApi\UnitTests\Helpers\HPOSToggleTrait;

require_once __DIR__ . '/Test_Tax_Id_Foreign_Value.php';

/**
 * Run the changed key tests with orders stored in the HPOS tables and compatibility
 * sync off, the WooCommerce default for new stores.
 *
 * @internal
 *
 * @coversNothing
 */
class Test_Tax_Id_Foreign_Value_HPOS extends Test_Tax_Id_Foreign_Value {
	use HPOSToggleTrait;

	/**
	 * Enable HPOS without syncing to the posts tables, before creating orders.
	 */
	public function setUp(): void {
		parent::setUp();

		add_filter( 'wc_allow_changing_orders_storage_while_sync_is_pending', '__return_true' );
		$this->setup_cot();
		$this->disable_cot_sync();
	}

	/**
	 * Restore posts storage.
	 */
	public function tearDown(): void {
		$this->clean_up_cot_setup();
		remove_filter( 'wc_allow_changing_orders_storage_while_sync_is_pending', '__return_true' );

		parent::tearDown();
	}
}
