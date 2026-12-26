<?php
/**
 * Tests for the array order meta Tax_Id_Writer saves.
 *
 * @package WCPOS\WooCommercePOS\Tests\Services
 */

namespace WCPOS\WooCommercePOS\Tests\Services;

use WC_Abstract_Order;
use WC_REST_Unit_Test_Case;
use WCPOS\WooCommercePOS\Services\Order_Meta_Store;
use WCPOS\WooCommercePOS\Services\Tax_Id_Types;
use WCPOS\WooCommercePOS\Services\Tax_Id_Writer;

/**
 * `_eu_vat_data` and the verification list hold exactly what was sent.
 *
 * Runs on posts storage here and on HPOS storage in Test_Tax_Id_Writer_Order_Arrays_HPOS.
 *
 * @internal
 *
 * @coversNothing
 */
class Test_Tax_Id_Writer_Order_Arrays extends WC_REST_Unit_Test_Case {
	/**
	 * Whether this class runs with orders in the HPOS tables.
	 *
	 * @var bool
	 */
	protected $uses_hpos = false;

	/**
	 * Rows added by the first write keep their backslashes.
	 */
	public function test_write_for_order_new_rows_with_backslashes_are_stored_identical(): void {
		// Arrange.
		$order = $this->create_order();

		// Act.
		$this->write( $order, 'DE12\\3', 'Reg\\No "old"' );

		// Assert.
		$this->assertSame(
			$this->expected_meta( 'DE12\\3', 'Reg\\No "old"' ),
			$this->read_meta( wc_get_order( $order->get_id() ) )
		);
	}

	/**
	 * Rows a later write changes keep their backslashes, and gain none.
	 */
	public function test_write_for_order_existing_rows_with_backslashes_are_stored_identical(): void {
		// Arrange.
		$order = $this->create_order();
		$this->write( $order, 'DE1', 'First' );
		$order = wc_get_order( $order->get_id() );

		// Act.
		$this->write( $order, 'DE45\\6', 'New\\Name' );

		// Assert.
		$this->assertSame(
			$this->expected_meta( 'DE45\\6', 'New\\Name' ),
			$this->read_meta( wc_get_order( $order->get_id() ) )
		);
	}

	/**
	 * The order object holds what was sent, and saving it again changes nothing.
	 */
	public function test_write_for_order_with_backslashes_leaves_the_order_object_as_sent(): void {
		// Arrange.
		$order    = $this->create_order();
		$expected = $this->expected_meta( 'DE12\\3', 'Reg\\No "old"' );

		// Act.
		$this->write( $order, 'DE12\\3', 'Reg\\No "old"' );

		// Assert.
		$this->assertSame( $expected, $this->read_meta( $order ), 'The order object after the write.' );

		// Act.
		$order->save();

		// Assert.
		$this->assertSame( $expected, $this->read_meta( wc_get_order( $order->get_id() ) ), 'The stored order after a second save.' );
	}

	/**
	 * Create an order, on the storage this class is meant to cover.
	 *
	 * @return WC_Abstract_Order
	 */
	private function create_order(): WC_Abstract_Order {
		$this->assertSame( $this->uses_hpos, Order_Meta_Store::hpos() );

		return wc_create_order();
	}

	/**
	 * Write one verified EU VAT number to the order.
	 *
	 * @param WC_Abstract_Order $order Order.
	 * @param string            $value VAT number.
	 * @param string            $name  Verified name.
	 */
	private function write( WC_Abstract_Order $order, string $value, string $name ): void {
		( new Tax_Id_Writer() )->write_for_order(
			$order,
			array(
				array(
					'type'     => Tax_Id_Types::TYPE_EU_VAT,
					'value'    => $value,
					'country'  => 'DE',
					'verified' => array(
						'status' => 'verified',
						'name'   => $name,
					),
				),
			),
			array( Tax_Id_Types::TYPE_EU_VAT => '_eu_vat_data' )
		);
	}

	/**
	 * Both array values, as the order should hold them.
	 *
	 * @param string $value VAT number.
	 * @param string $name  Verified name.
	 *
	 * @return array<string,mixed>
	 */
	private function expected_meta( string $value, string $name ): array {
		return array(
			'_eu_vat_data'                   => array(
				'vat_number' => $value,
				'country'    => 'DE',
				'is_valid'   => true,
			),
			Tax_Id_Writer::VERIFIED_META_KEY => array(
				array(
					'type'     => Tax_Id_Types::TYPE_EU_VAT,
					'value'    => $value,
					'verified' => array(
						'status' => 'verified',
						'name'   => $name,
					),
				),
			),
		);
	}

	/**
	 * Both array values, as the given order object holds them.
	 *
	 * @param WC_Abstract_Order $order Order.
	 *
	 * @return array<string,mixed>
	 */
	private function read_meta( WC_Abstract_Order $order ): array {
		return array(
			'_eu_vat_data'                   => $order->get_meta( '_eu_vat_data', true ),
			Tax_Id_Writer::VERIFIED_META_KEY => $order->get_meta( Tax_Id_Writer::VERIFIED_META_KEY, true ),
		);
	}
}
