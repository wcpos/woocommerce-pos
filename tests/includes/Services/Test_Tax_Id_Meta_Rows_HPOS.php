<?php
/**
 * HPOS coverage for `meta_data` rows that carry a tax number next to `tax_ids` (#3174).
 *
 * @package WCPOS\WooCommercePOS\Tests\Services
 */

namespace WCPOS\WooCommercePOS\Tests\Services;

use Automattic\WooCommerce\RestApi\UnitTests\Helpers\HPOSToggleTrait;

require_once __DIR__ . '/Test_Tax_Id_Meta_Rows.php';

/**
 * Run the order cases with orders stored in the HPOS tables and compatibility sync off.
 *
 * @internal
 *
 * @coversNothing
 */
class Test_Tax_Id_Meta_Rows_HPOS extends Test_Tax_Id_Meta_Rows {
	use HPOSToggleTrait;

	/** Enable HPOS without syncing to the posts tables, before creating orders. */
	public function setUp(): void {
		parent::setUp();
		add_filter( 'wc_allow_changing_orders_storage_while_sync_is_pending', '__return_true' );
		$this->setup_cot();
		$this->disable_cot_sync();
	}

	/** Restore posts storage. */
	public function tearDown(): void {
		$this->clean_up_cot_setup();
		remove_filter( 'wc_allow_changing_orders_storage_while_sync_is_pending', '__return_true' );
		parent::tearDown();
	}

	/** Only the order lanes: customers do not change with order storage. */
	public static function lanes(): array {
		return array_filter(
			parent::lanes(),
			static function ( $lane ) {
				return 'orders' === $lane[1];
			}
		);
	}
}
