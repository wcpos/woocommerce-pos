<?php
/**
 * Tests for a tax ID key another plugin changed after WCPOS wrote it.
 *
 * @package WCPOS\WooCommercePOS\Tests\Services
 */

namespace WCPOS\WooCommercePOS\Tests\Services;

use WC_REST_Unit_Test_Case;
use WCPOS\WooCommercePOS\Services\Tax_Id_Reader;
use WCPOS\WooCommercePOS\Services\Tax_Id_Settings;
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

	/** A number the default write map sends to the same key as a VAT number. */
	private const OTHER = array(
		'type'  => Tax_Id_Types::TYPE_OTHER,
		'value' => '12345',
	);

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
	 * A till that saves the other plugin's number back takes it over, so it can clear it later.
	 *
	 * @dataProvider records
	 *
	 * @param string $record Record type.
	 */
	public function test_write_list_with_the_current_number_makes_it_ours( string $record ): void {
		// Arrange.
		$id = $this->create_record_changed_by_another_plugin( $record );

		// Act.
		$plan           = $this->write( $record, $id, array( $this->vat( self::FOREIGN ) ) );
		$after_the_save = $this->raw( $record, $id, '_billing_vat_number' );
		$cleared        = $this->write( $record, $id, array() );

		// Assert.
		$this->assertSame( array(), $plan['left'] );
		$this->assertSame( self::FOREIGN, $after_the_save );
		$this->assertSame( array(), $cleared['left'] );
		$this->assertSame( '', $this->raw( $record, $id, '_billing_vat_number' ) );
		$this->assertSame( array(), $this->read_values( $record, $id ) );
	}

	/**
	 * Both records with our number re-saved in another format.
	 *
	 * @return array<string,array{0:string,1:string}>
	 */
	public static function other_formats(): array {
		$cases = array();
		foreach ( array( 'order', 'customer' ) as $record ) {
			$cases[ $record . ' without country prefix' ] = array( $record, '111111111' );
			$cases[ $record . ' with spaces' ]            = array( $record, 'de 111 111 111' );
		}

		return $cases;
	}

	/**
	 * Our own number in another format is still ours.
	 *
	 * @dataProvider other_formats
	 *
	 * @param string $record Record type.
	 * @param string $value  The number as the other plugin saved it.
	 */
	public function test_write_empty_list_clears_our_number_saved_in_another_format( string $record, string $value ): void {
		// Arrange.
		$id = $this->create_record_changed_by_another_plugin( $record );
		$this->set_raw( $record, $id, '_billing_vat_number', $value );

		// Act.
		$plan = $this->write( $record, $id, array() );

		// Assert.
		$this->assertSame( array(), $plan['left'] );
		$this->assertSame( '', $this->raw( $record, $id, '_billing_vat_number' ) );
		$this->assertSame( array(), $this->read_values( $record, $id ) );
	}

	/**
	 * A key the other plugin emptied holds nothing to protect.
	 *
	 * @dataProvider records
	 *
	 * @param string $record Record type.
	 */
	public function test_write_after_another_plugin_emptied_the_key_works_as_before( string $record ): void {
		// Arrange.
		$id = $this->create_record_changed_by_another_plugin( $record );
		$this->set_raw( $record, $id, '_billing_vat_number', '' );

		// Act.
		$plan = $this->write( $record, $id, array( $this->vat( self::NEWER ) ) );

		// Assert.
		$this->assertSame( array(), $plan['left'] );
		$this->assertSame( self::NEWER, $this->raw( $record, $id, '_billing_vat_number' ) );
		$this->assertSame( array( self::NEWER ), $this->read_values( $record, $id ) );
	}

	/**
	 * The Aelia array is left whole, with the fields WCPOS does not know.
	 *
	 * @dataProvider records
	 *
	 * @param string $record Record type.
	 */
	public function test_write_empty_list_leaves_a_changed_eu_vat_data_array( string $record ): void {
		// Arrange.
		$map     = array( Tax_Id_Types::TYPE_EU_VAT => '_eu_vat_data' );
		$foreign = array(
			'vat_number'   => '888888888',
			'country'      => 'DE',
			'is_valid'     => true,
			'company_name' => 'Example GmbH',
			'request_date' => '2026-12-01',
		);
		$id      = $this->create_record( $record );
		$this->write( $record, $id, array( $this->vat( self::OURS ) ), $map );
		$this->set_raw( $record, $id, '_eu_vat_data', $foreign );

		// Act.
		$plan = $this->write( $record, $id, array(), $map );

		// Assert.
		$this->assertSame( array( '_eu_vat_data' => '888888888' ), $plan['left'] );
		$this->assertSame( $foreign, $this->raw( $record, $id, '_eu_vat_data' ) );
		$this->assertSame( array( '888888888' ), $this->read_values( $record, $id ) );
	}

	/**
	 * Only the key another plugin changed is left; the other one is cleared.
	 *
	 * @dataProvider records
	 *
	 * @param string $record Record type.
	 */
	public function test_write_empty_list_clears_only_the_key_that_is_still_ours( string $record ): void {
		// Arrange.
		$id  = $this->create_record( $record );
		$cpf = array(
			'type'  => Tax_Id_Types::TYPE_BR_CPF,
			'value' => '12345678909',
		);
		$this->write( $record, $id, array( $this->vat( self::OURS ), $cpf ) );
		$this->assertSame( '12345678909', $this->raw( $record, $id, '_billing_cpf' ) );
		$this->set_raw( $record, $id, '_billing_vat_number', self::FOREIGN );

		// Act.
		$plan = $this->write( $record, $id, array() );

		// Assert.
		$this->assertSame( array( '_billing_vat_number' => self::FOREIGN ), $plan['left'] );
		$this->assertSame( self::FOREIGN, $this->raw( $record, $id, '_billing_vat_number' ) );
		$this->assertSame( '', $this->raw( $record, $id, '_billing_cpf' ) );
		$this->assertSame( array( self::FOREIGN ), $this->read_values( $record, $id ) );
	}

	/**
	 * An ABN kept in a VAT key is still shown as an ABN after the change.
	 *
	 * @dataProvider records
	 *
	 * @param string $record Record type.
	 */
	public function test_read_changed_number_keeps_the_type_wcpos_wrote( string $record ): void {
		// Arrange.
		$id  = $this->create_record( $record );
		$abn = array(
			'type'  => Tax_Id_Types::TYPE_AU_ABN,
			'value' => '51824753556',
			'label' => 'Business number',
		);
		$this->write( $record, $id, array( $abn ), array( Tax_Id_Types::TYPE_AU_ABN => '_billing_vat_number' ) );
		$this->set_raw( $record, $id, '_billing_vat_number', '53004085616' );

		// Act.
		$list = $this->read_list( $record, $id );

		// Assert.
		$this->assertCount( 1, $list );
		$this->assertSame( Tax_Id_Types::TYPE_AU_ABN, $list[0]['type'] );
		$this->assertSame( '53004085616', $list[0]['value'] );
		$this->assertSame( 'AU', $list[0]['country'] );
		$this->assertSame( 'Business number', $list[0]['label'] );
	}

	/**
	 * The underscored copy of a customer key is only deleted when it holds our number.
	 */
	public function test_write_empty_list_leaves_a_foreign_underscored_customer_key(): void {
		// Arrange.
		$id = $this->create_record( 'customer' );
		$this->write( 'customer', $id, array( $this->vat( self::OURS ) ) );
		update_user_meta( $id, '_billing_vat_number', self::FOREIGN );

		// Act.
		$plan = $this->write( 'customer', $id, array() );

		// Assert.
		$this->assertSame( array( '_billing_vat_number' => self::FOREIGN ), $plan['left'] );
		$this->assertSame( '', get_user_meta( $id, 'billing_vat_number', true ) );
		$this->assertSame( self::FOREIGN, get_user_meta( $id, '_billing_vat_number', true ) );
	}

	/**
	 * A key the merchant chose behaves the same when WCPOS wrote it first.
	 *
	 * @dataProvider records
	 *
	 * @param string $record Record type.
	 */
	public function test_changed_number_in_the_merchants_own_key_is_shown_and_left( string $record ): void {
		// Arrange.
		$id = $this->create_record( $record );
		$this->write( $record, $id, array( $this->vat( self::OURS ) ), self::OWN_KEY_MAP );
		$this->assertSame( self::OURS, $this->raw( $record, $id, '_my_vat_field' ) );
		$this->set_raw( $record, $id, '_my_vat_field', self::FOREIGN );

		// Act.
		$shown = $this->read_values( $record, $id );
		$plan  = $this->write( $record, $id, array(), self::OWN_KEY_MAP );

		// Assert.
		$this->assertSame( array( self::FOREIGN ), $shown );
		$this->assertSame( array( '_my_vat_field' => self::FOREIGN ), $plan['left'] );
		$this->assertSame( self::FOREIGN, $this->raw( $record, $id, '_my_vat_field' ) );
		$this->assertSame( array( self::FOREIGN ), $this->read_values( $record, $id ) );
	}

	/**
	 * A second number that shares the changed key stays in the list, in its place.
	 *
	 * @dataProvider records
	 *
	 * @param string $record Record type.
	 */
	public function test_read_changed_number_keeps_the_other_stored_entries( string $record ): void {
		// Arrange.
		$id   = $this->create_record( $record );
		$list = array(
			$this->vat( self::OURS ),
			array(
				'type'    => Tax_Id_Types::TYPE_GB_VAT,
				'value'   => 'GB222222222',
				'country' => 'GB',
			),
		);
		$this->write( $record, $id, $list );
		$this->set_raw( $record, $id, '_billing_vat_number', self::FOREIGN );

		// Act.
		$shown = $this->read_values( $record, $id );
		$this->write( $record, $id, $list );

		// Assert.
		$this->assertSame( array( self::FOREIGN, 'GB222222222' ), $shown );
		$this->assertSame( self::FOREIGN, $this->raw( $record, $id, '_billing_vat_number' ) );
		$this->assertSame( array( self::FOREIGN, 'GB222222222' ), $this->read_values( $record, $id ) );
	}

	/**
	 * The merchant's own key already holding the number the till sends is no conflict.
	 *
	 * @dataProvider records
	 *
	 * @param string $record Record type.
	 */
	public function test_first_write_of_the_number_already_in_the_merchants_own_key_reports_nothing( string $record ): void {
		// Arrange.
		$id = $this->create_record( $record );
		$this->set_raw( $record, $id, '_my_vat_field', self::OURS );

		// Act.
		$plan  = $this->write( $record, $id, array( $this->vat( self::OURS ) ), self::OWN_KEY_MAP );
		$shown = $this->read_values( $record, $id );
		$this->write( $record, $id, array(), self::OWN_KEY_MAP );

		// Assert.
		$this->assertSame( array(), $plan['left'] );
		$this->assertSame( array( self::OURS ), $shown );
		$this->assertSame( '', $this->raw( $record, $id, '_my_vat_field' ) );
	}

	/**
	 * The till was shown the number in a key the reader knows, so its first write replaces it.
	 *
	 * @dataProvider records
	 *
	 * @param string $record Record type.
	 */
	public function test_first_write_to_a_key_the_till_was_shown_replaces_its_number( string $record ): void {
		// Arrange.
		$id = $this->create_record( $record );
		$this->set_raw( $record, $id, '_billing_vat_number', self::FOREIGN );
		$this->assertSame( array( self::FOREIGN ), $this->read_values( $record, $id ) );

		// Act.
		$plan = $this->write( $record, $id, array( $this->vat( self::OURS ) ) );

		// Assert.
		$this->assertSame( array(), $plan['left'] );
		$this->assertSame( self::OURS, $this->raw( $record, $id, '_billing_vat_number' ) );
		$this->assertSame( array( self::OURS ), $this->read_values( $record, $id ) );
	}

	/**
	 * The till deletes the changed number and sends only the other one, which stays in the list.
	 *
	 * @dataProvider records
	 *
	 * @param string $record Record type.
	 */
	public function test_write_without_the_changed_number_keeps_the_other_sent_entry( string $record ): void {
		// Arrange.
		$map = Tax_Id_Settings::default_write_map();
		$id  = $this->create_record( $record );
		$this->write( $record, $id, array( $this->vat( self::OURS ), self::OTHER ), $map );
		$this->set_raw( $record, $id, '_billing_vat_number', self::FOREIGN );

		// Act.
		$plan = $this->write( $record, $id, array( self::OTHER ), $map );

		// Assert.
		$this->assertSame( array( '_billing_vat_number' => self::FOREIGN ), $plan['left'] );
		$this->assertSame( self::FOREIGN, $this->raw( $record, $id, '_billing_vat_number' ) );
		$this->assertSame( array( self::FOREIGN, '12345' ), $this->read_values( $record, $id ) );
	}

	/**
	 * The order of the till's list does not decide which number is dropped.
	 *
	 * @dataProvider records
	 *
	 * @param string $record Record type.
	 */
	public function test_write_in_another_order_keeps_the_other_sent_entry( string $record ): void {
		// Arrange.
		$map = Tax_Id_Settings::default_write_map();
		$id  = $this->create_record( $record );
		$this->write( $record, $id, array( $this->vat( self::OURS ), self::OTHER ), $map );
		$this->set_raw( $record, $id, '_billing_vat_number', self::FOREIGN );

		// Act.
		$plan = $this->write( $record, $id, array( self::OTHER, $this->vat( self::OURS ) ), $map );

		// Assert.
		$this->assertSame( array( '_billing_vat_number' => self::FOREIGN ), $plan['left'] );
		$this->assertSame( self::FOREIGN, $this->raw( $record, $id, '_billing_vat_number' ) );
		$this->assertSame( array( self::FOREIGN, '12345' ), $this->read_values( $record, $id ) );
	}

	/**
	 * A first write of two numbers to the merchant's own key loses neither the second one nor the one already there.
	 *
	 * @dataProvider records
	 *
	 * @param string $record Record type.
	 */
	public function test_first_write_to_the_merchants_own_key_keeps_both_sent_entries( string $record ): void {
		// Arrange.
		$map = array(
			Tax_Id_Types::TYPE_EU_VAT => '_my_vat_field',
			Tax_Id_Types::TYPE_GB_VAT => '_my_vat_field',
		);
		$gb  = array(
			'type'    => Tax_Id_Types::TYPE_GB_VAT,
			'value'   => 'GB222222222',
			'country' => 'GB',
		);
		$id  = $this->create_record( $record );
		$this->set_raw( $record, $id, '_my_vat_field', self::FOREIGN );

		// Act.
		$first       = $this->write( $record, $id, array( $this->vat( self::OURS ), $gb ), $map );
		$raw_first   = $this->raw( $record, $id, '_my_vat_field' );
		$shown_first = $this->read_list( $record, $id );
		$second      = $this->write( $record, $id, $shown_first, $map );

		// Assert.
		$this->assertSame( array( '_my_vat_field' => self::FOREIGN ), $first['left'] );
		$this->assertSame( self::FOREIGN, $raw_first );
		$this->assertSame( array( self::FOREIGN, 'GB222222222' ), array_column( $shown_first, 'value' ) );
		$this->assertSame( array(), $second['left'] );
		$this->assertSame( self::FOREIGN, $this->raw( $record, $id, '_my_vat_field' ) );
		$this->assertSame( array( self::FOREIGN, 'GB222222222' ), $this->read_values( $record, $id ) );
	}

	/**
	 * The changed number takes the place of the entry WCPOS wrote to the key, here the ABN.
	 *
	 * @dataProvider records
	 *
	 * @param string $record Record type.
	 */
	public function test_read_changed_number_replaces_the_entry_written_to_the_key( string $record ): void {
		// Arrange.
		$map  = Tax_Id_Settings::default_write_map();
		$list = array(
			array(
				'type'  => Tax_Id_Types::TYPE_AU_ABN,
				'value' => '51824753556',
			),
			$this->vat( self::OURS ),
		);
		$id   = $this->create_record( $record );
		$this->write( $record, $id, $list, $map );
		$this->assertSame( '51824753556', $this->raw( $record, $id, '_billing_vat_number' ) );
		$this->set_raw( $record, $id, '_billing_vat_number', '53004085616' );

		// Act.
		$shown = $this->read_list( $record, $id );
		$plan  = $this->write( $record, $id, $list, $map );

		// Assert.
		$this->assertSame( array( '53004085616', self::OURS ), array_column( $shown, 'value' ) );
		$this->assertSame( array( Tax_Id_Types::TYPE_AU_ABN, Tax_Id_Types::TYPE_EU_VAT ), array_column( $shown, 'type' ) );
		$this->assertSame( array( '_billing_vat_number' => '53004085616' ), $plan['left'] );
		$this->assertSame( '53004085616', $this->raw( $record, $id, '_billing_vat_number' ) );
		$this->assertSame( array( '53004085616', self::OURS ), $this->read_values( $record, $id ) );
	}

	/**
	 * A new number sent in front of the stale one is kept, and the stale one is dropped.
	 *
	 * @dataProvider records
	 *
	 * @param string $record Record type.
	 */
	public function test_write_new_number_before_the_stale_one_keeps_the_new_number( string $record ): void {
		// Arrange.
		$id = $this->create_record_changed_by_another_plugin( $record );

		// Act.
		$plan = $this->write( $record, $id, array( $this->vat( self::NEWER ), $this->vat( self::OURS ) ) );

		// Assert.
		$this->assertSame( array( '_billing_vat_number' => self::FOREIGN ), $plan['left'] );
		$this->assertSame( self::FOREIGN, $this->raw( $record, $id, '_billing_vat_number' ) );
		$this->assertEqualsCanonicalizing( array( self::FOREIGN, self::NEWER ), $this->read_values( $record, $id ) );
	}

	/**
	 * An Aelia array whose number is itself an array holds no number. PHPUnit fails on the conversion warning.
	 *
	 * @dataProvider records
	 *
	 * @param string $record Record type.
	 */
	public function test_read_aelia_number_that_is_an_array_shows_no_such_number( string $record ): void {
		// Arrange.
		$id = $this->create_record( $record );
		$this->write( $record, $id, array( $this->vat( self::OURS ) ), array( Tax_Id_Types::TYPE_EU_VAT => '_eu_vat_data' ) );
		$foreign = array(
			'vat_number' => array( '888888888' ),
			'country'    => 'DE',
		);
		$this->set_raw( $record, $id, '_eu_vat_data', $foreign );

		// Act.
		$values = $this->read_values( $record, $id );

		// Assert.
		$this->assertNotContains( 'ARRAY', $values );
	}

	/**
	 * The reader shows a customer key saved without its underscore, so the first write replaces its number.
	 */
	public function test_first_write_to_a_customer_key_without_underscore_replaces_the_shown_number(): void {
		// Arrange.
		$id = $this->create_record( 'customer' );
		update_user_meta( $id, 'billing_vat_number', self::FOREIGN );
		$this->assertSame( array( self::FOREIGN ), $this->read_values( 'customer', $id ) );

		// Act.
		$plan = $this->write( 'customer', $id, array( $this->vat( self::OURS ) ), array( Tax_Id_Types::TYPE_EU_VAT => 'billing_vat_number' ) );

		// Assert.
		$this->assertSame( array(), $plan['left'] );
		$this->assertSame( self::OURS, get_user_meta( $id, 'billing_vat_number', true ) );
		$this->assertSame( array( self::OURS ), $this->read_values( 'customer', $id ) );
	}

	/**
	 * On an order the same key is one the reader does not know, so its number stays.
	 */
	public function test_first_write_to_an_order_key_without_underscore_leaves_the_number(): void {
		// Arrange.
		$id = $this->create_record( 'order' );
		$this->set_raw( 'order', $id, 'billing_vat_number', self::FOREIGN );
		$this->assertSame( array(), $this->read_values( 'order', $id ) );

		// Act.
		$plan = $this->write( 'order', $id, array( $this->vat( self::OURS ) ), array( Tax_Id_Types::TYPE_EU_VAT => 'billing_vat_number' ) );

		// Assert.
		$this->assertSame( array( 'billing_vat_number' => self::FOREIGN ), $plan['left'] );
		$this->assertSame( self::FOREIGN, $this->raw( 'order', $id, 'billing_vat_number' ) );
	}

	/**
	 * The key setting before and after the merchant changed its spelling.
	 *
	 * @return array<string,array{0:string,1:string}>
	 */
	public static function key_spellings(): array {
		return array(
			'underscore removed' => array( '_billing_vat_number', 'billing_vat_number' ),
			'underscore added'   => array( 'billing_vat_number', '_billing_vat_number' ),
		);
	}

	/**
	 * Both spellings are the same customer field, so a new spelling does not overwrite the other plugin's number.
	 *
	 * @dataProvider key_spellings
	 *
	 * @param string $before Key WCPOS wrote first.
	 * @param string $after  Key in the setting now.
	 */
	public function test_write_customer_key_in_another_spelling_leaves_a_value_another_plugin_wrote( string $before, string $after ): void {
		// Arrange.
		$id = $this->create_record( 'customer' );
		$this->write( 'customer', $id, array( $this->vat( self::OURS ) ), array( Tax_Id_Types::TYPE_EU_VAT => $before ) );
		update_user_meta( $id, 'billing_vat_number', self::FOREIGN );

		// Act.
		$plan = $this->write( 'customer', $id, array( $this->vat( self::NEWER ) ), array( Tax_Id_Types::TYPE_EU_VAT => $after ) );

		// Assert.
		$this->assertSame( array( self::FOREIGN ), array_values( $plan['left'] ) );
		$this->assertSame( self::FOREIGN, get_user_meta( $id, 'billing_vat_number', true ) );
		$this->assertSame( array( self::FOREIGN ), $this->read_values( 'customer', $id ) );
	}

	/**
	 * Our own number is still replaced after the setting changed its spelling.
	 *
	 * @dataProvider key_spellings
	 *
	 * @param string $before Key WCPOS wrote first.
	 * @param string $after  Key in the setting now.
	 */
	public function test_write_customer_key_in_another_spelling_replaces_our_number( string $before, string $after ): void {
		// Arrange.
		$id = $this->create_record( 'customer' );
		$this->write( 'customer', $id, array( $this->vat( self::OURS ) ), array( Tax_Id_Types::TYPE_EU_VAT => $before ) );

		// Act.
		$plan = $this->write( 'customer', $id, array( $this->vat( self::NEWER ) ), array( Tax_Id_Types::TYPE_EU_VAT => $after ) );

		// Assert.
		$this->assertSame( array(), $plan['left'] );
		$this->assertSame( self::NEWER, get_user_meta( $id, 'billing_vat_number', true ) );
		$this->assertSame( array( self::NEWER ), $this->read_values( 'customer', $id ) );
	}

	/**
	 * The reader never shows a plain number in `eu_vat_data`, so the first write leaves it.
	 */
	public function test_first_write_to_a_customer_key_named_eu_vat_data_leaves_a_plain_number(): void {
		// Arrange.
		$id = $this->create_record( 'customer' );
		update_user_meta( $id, 'eu_vat_data', self::FOREIGN );
		$this->assertSame( array(), $this->read_values( 'customer', $id ) );

		// Act.
		$plan = $this->write( 'customer', $id, array( $this->vat( self::OURS ) ), array( Tax_Id_Types::TYPE_EU_VAT => 'eu_vat_data' ) );

		// Assert.
		$this->assertSame( array( 'eu_vat_data' => self::FOREIGN ), $plan['left'] );
		$this->assertSame( self::FOREIGN, get_user_meta( $id, 'eu_vat_data', true ) );
	}

	/**
	 * After the setting changes from Aelia's key to `eu_vat_data`, the number is stored as plain text.
	 */
	public function test_write_customer_key_changed_from_the_aelia_key_stores_a_string(): void {
		// Arrange.
		$id = $this->create_record( 'customer' );
		$this->write( 'customer', $id, array( $this->vat( self::OURS ) ), array( Tax_Id_Types::TYPE_EU_VAT => '_eu_vat_data' ) );

		// Act.
		$plan = $this->write( 'customer', $id, array( $this->vat( self::NEWER ) ), array( Tax_Id_Types::TYPE_EU_VAT => 'eu_vat_data' ) );

		// Assert.
		$this->assertSame( array(), $plan['left'] );
		$this->assertSame( self::NEWER, get_user_meta( $id, 'eu_vat_data', true ) );
	}

	/**
	 * An Aelia array whose country is an array still shows its number. PHPUnit fails on the conversion warning.
	 *
	 * @dataProvider records
	 *
	 * @param string $record Record type.
	 */
	public function test_read_aelia_country_that_is_an_array_shows_the_number( string $record ): void {
		// Arrange.
		$id      = $this->create_record( $record );
		$foreign = array(
			'vat_number' => self::FOREIGN,
			'country'    => array( 'DE' ),
		);
		$this->set_raw( $record, $id, '_eu_vat_data', $foreign );

		// Act.
		$values = $this->read_values( $record, $id );

		// Assert.
		$this->assertSame( array( self::FOREIGN ), $values );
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
		return array_column( $this->read_list( $record, $id ), 'value' );
	}

	/**
	 * The list the reader gives the till.
	 *
	 * @param string $record Record type.
	 * @param int    $id     Record ID.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	private function read_list( string $record, int $id ): array {
		return 'customer' === $record
			? ( new Tax_Id_Reader() )->read_for_user( $id )
			: ( new Tax_Id_Reader() )->read_for_order( wc_get_order( $id ) );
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
