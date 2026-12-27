<?php
/**
 * Tests for a tax ID key another plugin changed after WCPOS wrote it.
 *
 * @package WCPOS\WooCommercePOS\Tests\Services
 */

namespace WCPOS\WooCommercePOS\Tests\Services;

use WC_REST_Unit_Test_Case;
use WCPOS\WooCommercePOS\Services\Tax_Id_Reader;
use WCPOS\WooCommercePOS\Services\Tax_Id_Types;
use WCPOS\WooCommercePOS\Services\Tax_Id_Writer;

/**
 * A value WCPOS did not write is shown to the till and never deleted or overwritten.
 *
 * Runs on posts storage here and on HPOS storage in Test_Tax_Id_Foreign_Value_HPOS.
 *
 * @internal
 *
 * @coversNothing
 */
class Test_Tax_Id_Foreign_Value extends WC_REST_Unit_Test_Case {
	private const OURS    = 'DE111111111';
	private const FOREIGN = 'DE888888888';
	private const NEWER   = 'FR22222222222';

	private const WRITE_MAP = array(
		Tax_Id_Types::TYPE_EU_VAT => '_billing_vat_number',
		Tax_Id_Types::TYPE_GB_VAT => '_billing_vat_number',
		Tax_Id_Types::TYPE_BR_CPF => '_billing_cpf',
	);

	/** A key the merchant chose, which the reader does not know, so the till never saw what it holds. */
	private const OWN_KEY_MAP = array( Tax_Id_Types::TYPE_EU_VAT => '_my_vat_field' );

	/**
	 * The two records that carry tax IDs.
	 *
	 * @return array<string,array{0:string}>
	 */
	public static function records(): array {
		return array(
			'order'    => array( 'order' ),
			'customer' => array( 'customer' ),
		);
	}

	/**
	 * The reader shows the number the other plugin saved, not the one it replaced.
	 *
	 * @dataProvider records
	 *
	 * @param string $record Record type.
	 */
	public function test_read_key_changed_by_another_plugin_shows_the_current_value( string $record ): void {
		// Arrange.
		$id = $this->create_record_changed_by_another_plugin( $record );

		// Act.
		$values = $this->read_values( $record, $id );

		// Assert.
		$this->assertSame( array( self::FOREIGN ), $values );
	}

	/**
	 * An empty list from the till does not delete the other plugin's number.
	 *
	 * @dataProvider records
	 *
	 * @param string $record Record type.
	 */
	public function test_write_empty_list_leaves_a_value_another_plugin_wrote( string $record ): void {
		// Arrange.
		$id = $this->create_record_changed_by_another_plugin( $record );

		// Act.
		$this->write( $record, $id, array() );

		// Assert.
		$this->assertSame( self::FOREIGN, $this->raw( $record, $id, '_billing_vat_number' ) );
		$this->assertSame( array( self::FOREIGN ), $this->read_values( $record, $id ) );
	}

	/**
	 * A different number from the till does not overwrite the other plugin's number.
	 *
	 * @dataProvider records
	 *
	 * @param string $record Record type.
	 */
	public function test_write_new_number_leaves_a_value_another_plugin_wrote( string $record ): void {
		// Arrange.
		$id = $this->create_record_changed_by_another_plugin( $record );

		// Act.
		$this->write( $record, $id, array( $this->vat( self::NEWER ) ) );

		// Assert.
		$this->assertSame( self::FOREIGN, $this->raw( $record, $id, '_billing_vat_number' ) );
		$this->assertSame( array( self::FOREIGN ), $this->read_values( $record, $id ) );
	}

	/**
	 * A till that still holds the old number and saves twice (a form saves each field) changes nothing.
	 *
	 * @dataProvider records
	 *
	 * @param string $record Record type.
	 */
	public function test_write_stale_number_twice_leaves_a_value_another_plugin_wrote( string $record ): void {
		// Arrange.
		$id = $this->create_record_changed_by_another_plugin( $record );

		// Act.
		$this->write( $record, $id, array( $this->vat( self::OURS ) ) );
		$this->write( $record, $id, array( $this->vat( self::OURS ) ) );

		// Assert.
		$this->assertSame( self::FOREIGN, $this->raw( $record, $id, '_billing_vat_number' ) );
		$this->assertSame( array( self::FOREIGN ), $this->read_values( $record, $id ) );
	}

	/**
	 * The first number written to a key the merchant chose does not replace one already there.
	 *
	 * @dataProvider records
	 *
	 * @param string $record Record type.
	 */
	public function test_first_write_to_the_merchants_own_key_leaves_a_number_already_there( string $record ): void {
		// Arrange.
		$id = $this->create_record( $record );
		$this->set_raw( $record, $id, '_my_vat_field', self::FOREIGN );

		// Act.
		$this->write( $record, $id, array( $this->vat( self::OURS ) ), self::OWN_KEY_MAP );

		// Assert.
		$this->assertSame( self::FOREIGN, $this->raw( $record, $id, '_my_vat_field' ) );
		$this->assertSame( array( self::FOREIGN ), $this->read_values( $record, $id ) );
	}

	/**
	 * Later writes leave it too: another number, then an empty list.
	 *
	 * @dataProvider records
	 *
	 * @param string $record Record type.
	 */
	public function test_later_writes_to_the_merchants_own_key_leave_a_number_already_there( string $record ): void {
		// Arrange.
		$id = $this->create_record( $record );
		$this->set_raw( $record, $id, '_my_vat_field', self::FOREIGN );
		$this->write( $record, $id, array( $this->vat( self::OURS ) ), self::OWN_KEY_MAP );

		// Act.
		$this->write( $record, $id, array( $this->vat( self::NEWER ) ), self::OWN_KEY_MAP );
		$this->write( $record, $id, array(), self::OWN_KEY_MAP );

		// Assert.
		$this->assertSame( self::FOREIGN, $this->raw( $record, $id, '_my_vat_field' ) );
		$this->assertSame( array( self::FOREIGN ), $this->read_values( $record, $id ) );
	}

	/**
	 * A record whose VAT number WCPOS wrote and another plugin then changed.
	 *
	 * @param string $record Record type.
	 *
	 * @return int Record ID.
	 */
	private function create_record_changed_by_another_plugin( string $record ): int {
		$id = $this->create_record( $record );
		$this->write( $record, $id, array( $this->vat( self::OURS ) ) );
		$this->assertSame( self::OURS, $this->raw( $record, $id, '_billing_vat_number' ) );
		$this->set_raw( $record, $id, '_billing_vat_number', self::FOREIGN );

		return $id;
	}

	/**
	 * Create an empty order or customer.
	 *
	 * @param string $record Record type.
	 *
	 * @return int Record ID.
	 */
	private function create_record( string $record ): int {
		if ( 'customer' === $record ) {
			return $this->factory->user->create( array( 'role' => 'customer' ) );
		}
		$order = wc_create_order();

		return $order->get_id();
	}

	/**
	 * Write a list the way the till's push does, on a freshly loaded record.
	 *
	 * @param string                         $record  Record type.
	 * @param int                            $id      Record ID.
	 * @param array<int,array<string,mixed>> $tax_ids Tax ID list.
	 * @param array<string,string>           $map     Type to meta key.
	 *
	 * @return array<string,mixed> The writer's plan.
	 */
	private function write( string $record, int $id, array $tax_ids, array $map = self::WRITE_MAP ): array {
		return 'customer' === $record
			? ( new Tax_Id_Writer() )->write_for_user( $id, $tax_ids, $map )
			: ( new Tax_Id_Writer() )->write_for_order( wc_get_order( $id ), $tax_ids, $map );
	}

	/**
	 * The values the reader gives the till.
	 *
	 * @param string $record Record type.
	 * @param int    $id     Record ID.
	 *
	 * @return array<int,string>
	 */
	private function read_values( string $record, int $id ): array {
		$list = 'customer' === $record
			? ( new Tax_Id_Reader() )->read_for_user( $id )
			: ( new Tax_Id_Reader() )->read_for_order( wc_get_order( $id ) );

		return array_column( $list, 'value' );
	}

	/**
	 * Read a stored key. Customers hold it without the leading underscore.
	 *
	 * @param string $record Record type.
	 * @param int    $id     Record ID.
	 * @param string $key    Order meta key.
	 *
	 * @return mixed
	 */
	private function raw( string $record, int $id, string $key ) {
		return 'customer' === $record
			? get_user_meta( $id, ltrim( $key, '_' ), true )
			: wc_get_order( $id )->get_meta( $key, true );
	}

	/**
	 * Change a stored key as another plugin would.
	 *
	 * @param string $record Record type.
	 * @param int    $id     Record ID.
	 * @param string $key    Order meta key.
	 * @param mixed  $value  New value.
	 */
	private function set_raw( string $record, int $id, string $key, $value ): void {
		if ( 'customer' === $record ) {
			update_user_meta( $id, ltrim( $key, '_' ), $value );
			return;
		}
		$order = wc_get_order( $id );
		$order->update_meta_data( $key, $value );
		$order->save();
	}

	/**
	 * An EU VAT entry as the till sends it.
	 *
	 * @param string $value VAT number with its country prefix.
	 *
	 * @return array<string,string>
	 */
	private function vat( string $value ): array {
		return array(
			'type'    => Tax_Id_Types::TYPE_EU_VAT,
			'value'   => $value,
			'country' => substr( $value, 0, 2 ),
		);
	}
}
