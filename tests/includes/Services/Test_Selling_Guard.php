<?php
/**
 * Unit pins for the selling judges on a v2 order push (roadmap#625).
 *
 * @package WCPOS\WooCommercePOS\Tests\Services
 */

namespace WCPOS\WooCommercePOS\Tests\Services;

use Automattic\WooCommerce\RestApi\UnitTests\Helpers\ProductHelper;
use WCPOS\WooCommercePOS\Payments\Contract\Ledger;
use WCPOS\WooCommercePOS\Services\Permission_Registry;
use WCPOS\WooCommercePOS\Services\Quick_Discount;
use WCPOS\WooCommercePOS\Services\Selling_Guard;
use WP_UnitTestCase;

/**
 * Selling_Guard unit pins.
 *
 * @covers \WCPOS\WooCommercePOS\Services\Selling_Guard
 */
class Test_Selling_Guard extends WP_UnitTestCase {
	/** The five selling capabilities. */
	private const SELLING = array(
		'apply_woocommerce_pos_discounts',
		'edit_woocommerce_pos_prices',
		'apply_woocommerce_pos_coupons',
		'add_woocommerce_pos_custom_lines',
		'edit_woocommerce_pos_taxes',
	);

	/** Sign in an administrator holding every selling capability. */
	public function setUp(): void {
		parent::setUp();
		$user = new \WP_User( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		foreach ( self::SELLING as $cap ) {
			$user->add_cap( $cap );
		}
		wp_set_current_user( $user->ID );
	}

	/** Sign out. */
	public function tearDown(): void {
		wp_set_current_user( 0 );
		parent::tearDown();
	}

	/**
	 * Deny the given capabilities to the current user.
	 *
	 * @param string ...$caps Capabilities.
	 */
	private function deny( string ...$caps ): void {
		foreach ( $caps as $cap ) {
			wp_get_current_user()->add_cap( $cap, false );
		}
	}

	/**
	 * A `_woocommerce_pos_data` meta entry.
	 *
	 * @param string $price      Price.
	 * @param string $regular    Regular price.
	 * @param string $tax_status Tax status.
	 */
	private function pos_entry( string $price, string $regular, string $tax_status = 'taxable' ): array {
		return array(
			'key'   => '_woocommerce_pos_data',
			'value' => wp_json_encode(
				array(
					'price'         => $price,
					'regular_price' => $regular,
					'tax_status'    => $tax_status,
				)
			),
		);
	}

	/**
	 * A saved order with one line at 10/10, quantity 1.
	 *
	 * @return array{0: \WC_Order, 1: int} The order and the line's id.
	 */
	private function stored_order(): array {
		$order = wc_create_order();
		$item  = new \WC_Order_Item_Product();
		$item->set_product( ProductHelper::create_simple_product() );
		$item->set_quantity( 1 );
		$item->set_subtotal( '10' );
		$item->set_total( '10' );
		$entry = $this->pos_entry( '10', '10' );
		$item->add_meta_data( $entry['key'], $entry['value'] );
		$order->add_item( $item );
		$order->save();

		return array( wc_get_order( $order->get_id() ), $item->get_id() );
	}

	/** A create forward that trips all five permissions. */
	private function forward_tripping_all_five(): array {
		$product = ProductHelper::create_simple_product();

		return array(
			'line_items'   => array(
				array(
					'product_id' => $product->get_id(),
					'quantity'   => 1,
					'meta_data'  => array( $this->pos_entry( '12', (string) $product->get_regular_price() ) ),
				),
			),
			'coupon_lines' => array(
				array(
					'code'      => 'pos-discount',
					'meta_data' => array(
						array(
							'key'   => Quick_Discount::META_KEY,
							'value' => array(
								'discount_type' => 'fixed_cart',
								'amount'        => '2',
							),
						),
					),
				),
				array( 'code' => 'store-coupon' ),
			),
			'fee_lines'    => array(
				array(
					'name'  => 'Service',
					'total' => '5',
				),
			),
			'meta_data'    => array(
				array(
					'key'   => 'is_vat_exempt',
					'value' => 'yes',
				),
			),
		);
	}

	/** Entries come one per permission, in the registry's order. */
	public function test_judge_reports_permissions_in_registry_order(): void {
		// Arrange.
		$this->deny( ...self::SELLING );
		$registry = array_values( array_intersect( array_column( Permission_Registry::entries(), 'capability' ), self::SELLING ) );

		// Act.
		$judged = Selling_Guard::judge( null, $this->forward_tripping_all_five(), false );

		// Assert.
		$this->assertCount( 5, $registry );
		$this->assertSame( $registry, array_column( $judged['refused'], 'permission' ) );
	}

	/** Money compares in minor units at the store's price decimals. */
	public function test_judge_prices_compares_at_store_price_decimals(): void {
		// Arrange.
		list( $order, $item_id ) = $this->stored_order();
		$this->deny( 'edit_woocommerce_pos_prices', 'apply_woocommerce_pos_discounts' );
		$line = static function ( array $entry ) use ( $item_id ): array {
			return array(
				'line_items' => array(
					array(
						'id'        => $item_id,
						'meta_data' => array( $entry ),
					),
				),
			);
		};

		// Act.
		$within = Selling_Guard::judge_prices( $order, $line( $this->pos_entry( '10.004', '10' ) ), false, Selling_Guard::judge_taxes( $order, $line( $this->pos_entry( '10.004', '10' ) ), false )['state'] );
		$above  = Selling_Guard::judge_prices( $order, $line( $this->pos_entry( '10.006', '10' ) ), false, Selling_Guard::judge_taxes( $order, $line( $this->pos_entry( '10.006', '10' ) ), false )['state'] );

		// Assert.
		$this->assertSame( array(), $within['refused'] );
		$this->assertSame( array( 'edit_woocommerce_pos_prices' ), array_column( $above['refused'], 'permission' ) );
	}

	/** The stored tip fee is the ledger's (decision Q5): neither judge reads it. */
	public function test_judge_custom_lines_and_taxes_skip_the_stored_tip_fee(): void {
		// Arrange.
		$order = wc_create_order();
		$fee   = new \WC_Order_Item_Fee();
		$fee->set_name( 'Tip' );
		$fee->set_total( '2' );
		$fee->set_tax_status( 'none' );
		$fee->add_meta_data( Ledger::TIP_FEE_META_KEY, 'pay-1' );
		$order->add_item( $fee );
		$order->save();
		$order   = wc_get_order( $order->get_id() );
		$forward = array(
			'fee_lines' => array(
				array(
					'id'         => $fee->get_id(),
					'total'      => '3',
					'tax_status' => 'taxable',
				),
			),
		);
		$this->deny( 'add_woocommerce_pos_custom_lines', 'edit_woocommerce_pos_taxes' );

		// Act.
		$judged = Selling_Guard::judge( $order, $forward, false );

		// Assert.
		$this->assertSame( array(), $judged['refused'] );
		$this->assertSame( $forward, $judged['forward'] );
	}

	/** A tax-status change is judged at the app's money for the new status (Line_Port), not skipped. */
	public function test_judge_prices_judges_a_tax_status_change_at_the_apps_money(): void {
		// Arrange.
		update_option( 'woocommerce_calc_taxes', 'yes' );
		update_option( 'woocommerce_prices_include_tax', 'yes' );
		list( $order, $item_id ) = $this->stored_order();
		$this->deny( 'edit_woocommerce_pos_prices' );
		$push = fn( string $money ) => array(
			'line_items' => array(
				array(
					'id'        => $item_id,
					'quantity'  => 1,
					'subtotal'  => $money,
					'total'     => $money,
					'meta_data' => array( $this->pos_entry( '10', '10', 'none' ) ),
				),
			),
		);

		// Act.
		$honest = Selling_Guard::judge_prices( $order, $push( '10' ), false, Selling_Guard::judge_taxes( $order, $push( '10' ), false )['state'] );
		$raised = Selling_Guard::judge_prices( $order, $push( '11' ), false, Selling_Guard::judge_taxes( $order, $push( '11' ), false )['state'] );

		// Assert.
		$this->assertSame( array(), $honest['refused'] );
		$this->assertContains( 'edit_woocommerce_pos_prices', array_column( $raised['refused'], 'permission' ) );
	}

	/** A user with every permission gets the forward back as pushed. */
	public function test_judge_with_every_permission_returns_the_forward_untouched(): void {
		// Arrange.
		list( $order, $item_id ) = $this->stored_order();
		$forward = array(
			'line_items' => array(
				array(
					'id'        => $item_id,
					'quantity'  => 1,
					'subtotal'  => '12',
					'total'     => '12',
					'tax_class' => 'reduced-rate',
					'meta_data' => array( $this->pos_entry( '12', '10', 'none' ) ),
				),
			),
			'fee_lines'  => array(
				array(
					'name'  => 'Service',
					'total' => '5',
				),
			),
		);

		// Act.
		$judged = Selling_Guard::judge( $order, $forward, false );

		// Assert.
		$this->assertSame( $forward, $judged['forward'] );
		$this->assertSame( array(), $judged['refused'] );
	}

	/** A sale with money is never altered: every entry is kept. */
	public function test_judge_on_a_paid_sale_keeps_the_forward_and_marks_every_entry_kept(): void {
		// Arrange.
		$this->deny( ...self::SELLING );
		$forward = $this->forward_tripping_all_five();

		// Act.
		$judged = Selling_Guard::judge( null, $forward, true );

		// Assert.
		$this->assertSame( $forward, $judged['forward'] );
		$this->assertCount( 5, $judged['refused'] );
		$this->assertSame( array( true ), array_values( array_unique( array_column( $judged['refused'], 'kept' ) ) ) );
	}

	/** A create naming a store that does not resolve is judged against the default store's tax basis. */
	public function test_judge_taxes_with_an_unresolved_store_judges_the_default_store_basis(): void {
		// Arrange.
		update_option( 'woocommerce_tax_based_on', 'billing' );
		$asked   = array();
		$unknown = static function ( $store, $the_store ) use ( &$asked ) {
			$asked[] = $the_store;
			return '999' === (string) $the_store ? false : $store;
		};
		add_filter( 'wcpos_get_store', $unknown, 10, 2 );
		$this->deny( 'edit_woocommerce_pos_taxes' );
		$forward = array(
			'meta_data' => array(
				array(
					'key'   => '_pos_store',
					'value' => '999',
				),
				array(
					'key'   => '_woocommerce_pos_tax_based_on',
					'value' => 'base',
				),
			),
		);

		// Act.
		$judged = Selling_Guard::judge_taxes( null, $forward, false, 999 );
		remove_filter( 'wcpos_get_store', $unknown, 10 );

		// Assert.
		$this->assertContains( 999, $asked );
		$this->assertSame( array( 'edit_woocommerce_pos_taxes' ), array_column( $judged['refused'], 'permission' ) );
		$this->assertSame(
			array(
				'_pos_store'                    => '999',
				'_woocommerce_pos_tax_based_on' => 'billing',
			),
			array_column( $judged['forward']['meta_data'], 'value', 'key' )
		);
	}

	/** The reference filter is told the till store judge() is given on a create. */
	public function test_judge_prices_passes_the_create_store_to_the_reference_filter(): void {
		// Arrange.
		$product = ProductHelper::create_simple_product();
		$stores  = array();
		$capture = static function ( $ref, $product, $store_id ) use ( &$stores ) {
			$stores[] = $store_id;
			return $ref;
		};
		add_filter( 'wcpos_selling_reference', $capture, 10, 3 );
		$this->deny( 'edit_woocommerce_pos_prices' );
		$forward = array(
			'line_items' => array(
				array(
					'product_id' => $product->get_id(),
					'quantity'   => 1,
					'meta_data'  => array( $this->pos_entry( (string) $product->get_price(), (string) $product->get_regular_price() ) ),
				),
			),
			'meta_data'  => array(
				array(
					'key'   => '_pos_store',
					'value' => '42',
				),
			),
		);

		// Act.
		try {
			$judged = Selling_Guard::judge_prices( null, $forward, false, Selling_Guard::judge_taxes( null, $forward, false, 42 )['state'], 42 );
		} finally {
			remove_filter( 'wcpos_selling_reference', $capture, 10 );
		}

		// Assert.
		$this->assertSame( array(), $judged['refused'] );
		$this->assertSame( array( 42 ), array_values( array_unique( $stores ) ) );
	}

	/** On an update the reference filter is told the stored order's store, not one the push names. */
	public function test_judge_prices_passes_the_stored_store_on_an_update_to_the_reference_filter(): void {
		// Arrange.
		list( $order ) = $this->stored_order();
		$order->update_meta_data( '_pos_store', '7' );
		$order->save();
		$order   = wc_get_order( $order->get_id() );
		$product = ProductHelper::create_simple_product();
		$stores  = array();
		$capture = static function ( $ref, $product, $store_id ) use ( &$stores ) {
			$stores[] = $store_id;
			return $ref;
		};
		add_filter( 'wcpos_selling_reference', $capture, 10, 3 );
		$this->deny( 'edit_woocommerce_pos_prices' );
		$forward = array(
			'line_items' => array(
				array(
					'product_id' => $product->get_id(),
					'quantity'   => 1,
					'meta_data'  => array( $this->pos_entry( (string) $product->get_price(), (string) $product->get_regular_price() ) ),
				),
			),
			'meta_data'  => array(
				array(
					'key'   => '_pos_store',
					'value' => '9',
				),
			),
		);

		// Act.
		try {
			Selling_Guard::judge_prices( $order, $forward, false, Selling_Guard::judge_taxes( $order, $forward, false )['state'] );
		} finally {
			remove_filter( 'wcpos_selling_reference', $capture, 10 );
		}

		// Assert.
		$this->assertSame( array( 7 ), array_values( array_unique( $stores ) ) );
	}
}
