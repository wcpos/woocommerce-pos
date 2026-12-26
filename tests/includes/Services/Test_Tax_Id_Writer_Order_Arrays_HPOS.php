<?php
/**
 * HPOS coverage for the array order meta Tax_Id_Writer saves.
 *
 * @package WCPOS\WooCommercePOS\Tests\Services
 */

namespace WCPOS\WooCommercePOS\Tests\Services;

use Automattic\WooCommerce\RestApi\UnitTests\Helpers\HPOSToggleTrait;

require_once __DIR__ . '/Test_Tax_Id_Writer_Order_Arrays.php';

/**
 * Run the array meta tests with orders stored in the HPOS tables and compatibility
 * sync off, the WooCommerce default for new stores.
 *
 * @internal
 *
 * @coversNothing
 */
class Test_Tax_Id_Writer_Order_Arrays_HPOS extends Test_Tax_Id_Writer_Order_Arrays {
	use HPOSToggleTrait;

	/**
	 * Whether this class runs with orders in the HPOS tables.
	 *
	 * @var bool
	 */
	protected $uses_hpos = true;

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
