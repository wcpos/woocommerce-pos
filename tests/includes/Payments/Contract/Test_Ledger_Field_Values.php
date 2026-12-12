<?php
/**
 * Reader-scoped payment field value tests.
 *
 * @package WCPOS\WooCommercePOS\Tests\Payments\Contract
 */

namespace WCPOS\WooCommercePOS\Tests\Payments\Contract;

use WCPOS\WooCommercePOS\Payments\Contract\Capture_Mode_Registry;
use WCPOS\WooCommercePOS\Payments\Contract\Ledger;
use WCPOS\WooCommercePOS\Payments\Contract\Manual_Handler;
use WCPOS\WooCommercePOS\Tests\API\WCPOS_REST_Unit_Test_Case;

class Test_Ledger_Field_Values extends WCPOS_REST_Unit_Test_Case {
	private $registry_state = array();
	private $order;
	private $payment_id;

	public function setUp(): void {
		parent::setUp();
		$registry = Capture_Mode_Registry::instance();
		foreach ( array( 'handlers', 'instances' ) as $name ) {
			$property = new \ReflectionProperty( $registry, $name );
			wcpos_tests_reflection_access( $property );
			$this->registry_state[] = array( $property, $property->getValue( $registry ) );
		}
		$registry->register( 'server', Field_Values_Server_Handler::class );
		add_filter( 'wcpos_payment_method_capture_mode', static fn( $mode, $gateway ) => 'pos_card' === $gateway->id ? 'server' : $mode, 10, 2 );
		add_filter( 'wcpos_payment_gateways_settings', static function ( $settings ) {
			$settings['gateways']['pos_card']['enabled'] = true;
			return $settings;
		} );
		$component = array( 'component' => 'checkbox', 'id' => 'moto', 'scope' => 'reader', 'label' => 'Keyed in on the reader' );
		add_filter( 'wcpos_payment_method_fields', static fn( $fields, $gateway ) => 'pos_card' === $gateway->id ? array( 'components' => array( $component ) ) : $fields, 10, 2 );
		Field_Values_Server_Handler::$rows = array();
		$this->order = wc_create_order();
		$this->order->set_created_via( 'woocommerce-pos' );
		$this->order->set_status( 'pos-open' );
		$this->order->set_total( '92.95' );
		$this->order->save();
		$this->payment_id = wp_generate_uuid4();
	}

	public function tearDown(): void {
		foreach ( $this->registry_state as list( $property, $value ) ) {
			$property->setValue( Capture_Mode_Registry::instance(), $value );
		}
		parent::tearDown();
	}

	private function intent( array $context, array $input = array() ) {
		$input = $input + array( 'method_id' => 'pos_card', 'amount' => '5.00' );
		return Ledger::instance()->intent( $this->order, $this->payment_id, $input, $context );
	}

	private function stored_rows(): array {
		return Ledger::instance()->read( wc_get_order( $this->order->get_id() ) );
	}

	private function assert_mint_refused( $result, string $code = 'wcpos_invalid_field_values' ): void {
		$this->assertWPError( $result );
		$this->assertSame( $code, $result->get_error_code() );
		$this->assertSame( 400, $result->get_error_data()['status'] );
		$this->assertSame( array(), $this->stored_rows() );
		$this->assertSame( array(), Field_Values_Server_Handler::$rows );
	}

	public function test_intent_with_valid_values_stores_true_values_on_the_row(): void {
		$values = array( 'moto' => true );

		$result = $this->intent( array( 'reader' => 'tmr_moto', 'values' => $values ) );

		$this->assertIsArray( $result );
		$this->assertSame( $values, $this->stored_rows()[0]['field_values'] );
		$this->assertSame( $values, Field_Values_Server_Handler::$rows[0]['field_values'] );
	}

	public function test_intent_without_values_leaves_no_field_values_key(): void {
		$result = $this->intent( array() );

		$this->assertIsArray( $result );
		$this->assertArrayNotHasKey( 'field_values', $this->stored_rows()[0] );
	}

	public function test_intent_with_only_false_values_leaves_no_field_values_key(): void {
		$result = $this->intent( array( 'reader' => 'tmr_plain', 'values' => array( 'moto' => false ) ) );

		$this->assertIsArray( $result );
		$this->assertArrayNotHasKey( 'field_values', $this->stored_rows()[0] );
	}

	public function test_intent_values_that_are_not_an_object_are_refused(): void {
		$result = $this->intent( array( 'reader' => 'tmr_moto', 'values' => 'moto' ) );

		$this->assert_mint_refused( $result, 'rest_invalid_param' );
	}

	public function test_intent_values_on_a_non_server_leg_are_refused(): void {
		add_filter( 'wcpos_payment_method_capture_mode', static fn( $mode, $gateway ) => 'pos_card' === $gateway->id ? 'manual' : $mode, 11, 2 );

		$result = $this->intent( array( 'reader' => 'tmr_moto', 'values' => array( 'moto' => true ) ) );

		$this->assert_mint_refused( $result );
	}

	public function test_intent_values_on_a_device_leg_of_a_server_and_device_method_are_refused(): void {
		Capture_Mode_Registry::instance()->register( 'device', Field_Values_Device_Handler::class );
		add_filter( 'wcpos_payment_method_capture_modes', static fn( $modes, $gateway ) => 'pos_card' === $gateway->id ? array( 'server', 'device' ) : $modes, 10, 2 );

		$result = $this->intent( array( 'reader' => 'tmr_moto', 'values' => array( 'moto' => true ) ), array( 'capture_mode' => 'device' ) );

		$this->assert_mint_refused( $result );
	}

	public function test_intent_undeclared_value_id_is_refused(): void {
		$result = $this->intent( array( 'reader' => 'tmr_moto', 'values' => array( 'unknown' => false ) ) );

		$this->assert_mint_refused( $result );
	}

	public function test_intent_non_boolean_value_is_refused(): void {
		$result = $this->intent( array( 'reader' => 'tmr_moto', 'values' => array( 'moto' => 1 ) ) );

		$this->assert_mint_refused( $result );
	}

	public function test_intent_values_without_a_reader_are_refused(): void {
		$result = $this->intent( array( 'values' => array( 'moto' => true ) ) );

		$this->assert_mint_refused( $result );
	}

	public function test_intent_values_on_a_reader_that_does_not_accept_them_are_refused(): void {
		$result = $this->intent( array( 'reader' => 'tmr_plain', 'values' => array( 'moto' => true ) ) );

		$this->assert_mint_refused( $result );
	}

	public function test_intent_values_on_an_unknown_reader_are_refused(): void {
		$result = $this->intent( array( 'reader' => 'tmr_unknown', 'values' => array( 'moto' => true ) ) );

		$this->assert_mint_refused( $result );
	}

	public static function different_payment_readers(): array {
		return array(
			'context reader lacks the field' => array( 'tmr_moto', 'tmr_plain' ),
			'payment reader differs' => array( 'tmr_plain', 'tmr_moto' ),
		);
	}

	/** @dataProvider different_payment_readers */
	public function test_intent_values_with_a_different_payment_reader_are_refused( string $payment_reader, string $context_reader ): void {
		$input = array( 'provider_refs' => array( 'reader' => $payment_reader ) );
		$context = array( 'reader' => $context_reader, 'values' => array( 'moto' => true ) );

		$result = $this->intent( $context, $input );

		$this->assert_mint_refused( $result );
	}

	public function test_intent_values_with_only_a_payment_reader_are_refused(): void {
		$input = array( 'provider_refs' => array( 'reader' => 'tmr_moto' ) );

		$result = $this->intent( array( 'values' => array( 'moto' => true ) ), $input );

		$this->assert_mint_refused( $result );
	}

	public function test_intent_values_with_a_matching_payment_reader_are_stored(): void {
		$input = array( 'provider_refs' => array( 'reader' => 'tmr_moto' ) );
		$context = array( 'reader' => 'tmr_moto', 'values' => array( 'moto' => true ) );

		$result = $this->intent( $context, $input );

		$this->assertIsArray( $result );
		$row = $this->stored_rows()[0];
		$this->assertSame( array( 'moto' => true ), $row['field_values'] );
		$this->assertSame( 'tmr_moto', $row['provider_refs']['reader'] );
	}

	public function test_resume_without_values_keeps_the_stored_values(): void {
		$values = array( 'moto' => true );
		$this->assertIsArray( $this->intent( array( 'reader' => 'tmr_moto', 'values' => $values ) ) );

		$result = $this->intent( array( 'reader' => 'tmr_moto' ) );

		$this->assertIsArray( $result );
		$this->assertSame( $values, $this->stored_rows()[0]['field_values'] );
		$this->assertSame( $values, Field_Values_Server_Handler::$rows[1]['field_values'] );
	}

	public function test_resume_with_equal_values_goes_on(): void {
		$context = array( 'reader' => 'tmr_moto', 'values' => array( 'moto' => true ) );
		$this->assertIsArray( $this->intent( $context ) );

		$result = $this->intent( $context );

		$this->assertSame( $this->payment_id, $result['payment']['id'] );
		$this->assertSame( $context['values'], Field_Values_Server_Handler::$rows[1]['field_values'] );
	}

	public static function conflicting_values(): array {
		return array(
			'enable after mint' => array( array(), true ),
			'disable after mint' => array( array( 'values' => array( 'moto' => true ) ), false ),
		);
	}

	/** @dataProvider conflicting_values */
	public function test_resume_with_different_values_is_refused( array $initial, bool $requested ): void {
		$this->assertIsArray( $this->intent( $initial + array( 'reader' => 'tmr_moto' ) ) );
		$before = $this->stored_rows();

		$result = $this->intent( array( 'reader' => 'tmr_moto', 'values' => array( 'moto' => $requested ) ) );

		$this->assertWPError( $result );
		$this->assertSame( 'wcpos_field_values_conflict', $result->get_error_code() );
		$this->assertSame( 409, $result->get_error_data()['status'] );
		$this->assertSame( $before, $this->stored_rows() );
		$this->assertCount( 1, Field_Values_Server_Handler::$rows );
	}

	public function test_resume_on_another_reader_is_refused(): void {
		$this->assertIsArray( $this->intent( array( 'reader' => 'tmr_moto', 'values' => array( 'moto' => true ) ) ) );
		$before = $this->stored_rows();

		$result = $this->intent( array( 'reader' => 'tmr_plain' ) );

		$this->assertWPError( $result );
		$this->assertSame( 'wcpos_reader_conflict', $result->get_error_code() );
		$this->assertSame( 409, $result->get_error_data()['status'] );
		$this->assertSame( $before, $this->stored_rows() );
		$this->assertCount( 1, Field_Values_Server_Handler::$rows );
	}

	public function test_resume_without_a_reader_is_refused(): void {
		$this->assertIsArray( $this->intent( array( 'reader' => 'tmr_moto', 'values' => array( 'moto' => true ) ) ) );
		$before = $this->stored_rows();

		$result = $this->intent( array() );

		$this->assertWPError( $result );
		$this->assertSame( 'wcpos_reader_conflict', $result->get_error_code() );
		$this->assertSame( 409, $result->get_error_data()['status'] );
		$this->assertSame( $before, $this->stored_rows() );
		$this->assertCount( 1, Field_Values_Server_Handler::$rows );
	}

	public function test_resume_with_a_matching_payment_reader_and_another_context_reader_is_refused(): void {
		$this->assertIsArray( $this->intent( array( 'reader' => 'tmr_moto', 'values' => array( 'moto' => true ) ) ) );
		$before = $this->stored_rows();
		$input = array( 'provider_refs' => array( 'reader' => 'tmr_moto' ) );

		$result = $this->intent( array( 'reader' => 'tmr_plain' ), $input );

		$this->assertWPError( $result );
		$this->assertSame( 'wcpos_reader_conflict', $result->get_error_code() );
		$this->assertSame( 409, $result->get_error_data()['status'] );
		$this->assertSame( $before, $this->stored_rows() );
		$this->assertCount( 1, Field_Values_Server_Handler::$rows );
	}

	public function test_resume_without_a_reader_on_a_row_without_values_goes_on(): void {
		$this->assertIsArray( $this->intent( array( 'reader' => 'tmr_moto' ) ) );

		$result = $this->intent( array() );

		$this->assertIsArray( $result );
		$this->assertCount( 2, Field_Values_Server_Handler::$rows );
	}

	public function test_resume_with_empty_values_keeps_the_stored_values(): void {
		$values = array( 'moto' => true );
		$this->assertIsArray( $this->intent( array( 'reader' => 'tmr_moto', 'values' => $values ) ) );

		$result = $this->intent( array( 'reader' => 'tmr_moto', 'values' => array() ) );

		$this->assertIsArray( $result );
		$this->assertSame( $values, $this->stored_rows()[0]['field_values'] );
		$this->assertSame( $values, Field_Values_Server_Handler::$rows[1]['field_values'] );
	}

	public function test_order_save_keeps_stored_field_values(): void {
		$values = array( 'moto' => true );
		$this->assertIsArray( $this->intent( array( 'reader' => 'tmr_moto', 'values' => $values ) ) );
		$order = wc_get_order( $this->order->get_id() );
		$rows = Ledger::instance()->read( $order );
		unset( $rows[0]['field_values'] );

		$order->update_meta_data( Ledger::META_KEY, wp_json_encode( array( 'schema' => Ledger::SCHEMA, 'payments' => $rows ) ) );
		$order->save();

		$this->assertSame( $values, $this->stored_rows()[0]['field_values'] );
	}

	public function test_order_save_cannot_add_field_values_to_a_stored_row(): void {
		$this->assertIsArray( $this->intent( array( 'reader' => 'tmr_moto' ) ) );
		$order = wc_get_order( $this->order->get_id() );
		$rows = Ledger::instance()->read( $order );
		$rows[0]['field_values'] = array( 'moto' => true );

		$order->update_meta_data( Ledger::META_KEY, wp_json_encode( array( 'schema' => Ledger::SCHEMA, 'payments' => $rows ) ) );
		$order->save();

		$this->assertArrayNotHasKey( 'field_values', $this->stored_rows()[0] );
	}

	/**
	 * @dataProvider reader_pushes
	 */
	public function test_order_save_keeps_the_stored_reader_of_a_row_with_field_values( string $push ): void {
		$values = array( 'moto' => true );
		$this->assertIsArray( $this->intent( array( 'reader' => 'tmr_moto', 'values' => $values ) ) );
		$order = wc_get_order( $this->order->get_id() );
		$rows = Ledger::instance()->read( $order );

		switch ( $push ) {
			case 'reader rewritten':
				$rows[0]['provider_refs']['reader'] = 'tmr_plain';
				break;
			case 'reader dropped':
				unset( $rows[0]['provider_refs']['reader'] );
				break;
			case 'refs removed':
				unset( $rows[0]['provider_refs'] );
				break;
		}
		$order->update_meta_data( Ledger::META_KEY, wp_json_encode( array( 'schema' => Ledger::SCHEMA, 'payments' => $rows ) ) );
		$order->save();

		$this->assertSame( 'tmr_moto', $this->stored_rows()[0]['provider_refs']['reader'] );
		$this->assertSame( $values, $this->stored_rows()[0]['field_values'] );
	}

	public static function reader_pushes(): array {
		return array(
			'reader rewritten' => array( 'reader rewritten' ),
			'reader dropped'   => array( 'reader dropped' ),
			'refs removed'     => array( 'refs removed' ),
		);
	}

	public function test_resume_after_a_reader_rewrite_is_checked_against_the_stored_reader(): void {
		$this->assertIsArray( $this->intent( array( 'reader' => 'tmr_moto', 'values' => array( 'moto' => true ) ) ) );
		$order = wc_get_order( $this->order->get_id() );
		$rows = Ledger::instance()->read( $order );
		$rows[0]['provider_refs']['reader'] = 'tmr_plain';
		$order->update_meta_data( Ledger::META_KEY, wp_json_encode( array( 'schema' => Ledger::SCHEMA, 'payments' => $rows ) ) );
		$order->save();
		// Resume through the saved order, not the stale copy from setUp.
		$this->order = $order;
		$before = $this->stored_rows();

		$result = $this->intent( array( 'reader' => 'tmr_plain' ) );

		$this->assertWPError( $result );
		$this->assertSame( 'wcpos_reader_conflict', $result->get_error_code() );
		$this->assertSame( 409, $result->get_error_data()['status'] );
		$this->assertSame( $before, $this->stored_rows() );
		$this->assertCount( 1, Field_Values_Server_Handler::$rows );

		$result = $this->intent( array( 'reader' => 'tmr_moto' ) );

		$this->assertIsArray( $result );
		$this->assertSame( 'tmr_moto', Field_Values_Server_Handler::$rows[1]['provider_refs']['reader'] );
	}

	public function test_order_save_on_a_row_without_field_values_takes_the_pushed_reader(): void {
		$this->assertIsArray( $this->intent( array( 'reader' => 'tmr_moto' ) ) );
		$order = wc_get_order( $this->order->get_id() );
		$rows = Ledger::instance()->read( $order );

		$rows[0]['provider_refs']['reader'] = 'tmr_plain';
		$order->update_meta_data( Ledger::META_KEY, wp_json_encode( array( 'schema' => Ledger::SCHEMA, 'payments' => $rows ) ) );
		$order->save();

		$this->assertSame( 'tmr_plain', $this->stored_rows()[0]['provider_refs']['reader'] );
	}

	public function test_order_create_drops_forged_field_values(): void {
		foreach ( array( true, false ) as $typed ) {
			$order = new \WC_Order();
			$row = array( 'id' => wp_generate_uuid4(), 'field_values' => array( 'moto' => true ), 'amount' => '5.00' );
			$value = array( 'schema' => Ledger::SCHEMA, 'payments' => array( $row ) );
			$order->update_meta_data( Ledger::META_KEY, $typed ? $value : wp_json_encode( $value ) );

			$order->save();
			$rows = Ledger::instance()->read( wc_get_order( $order->get_id() ) );

			$this->assertCount( 1, $rows );
			$this->assertSame( $row['id'], $rows[0]['id'] );
			$this->assertArrayNotHasKey( 'field_values', $rows[0] );
		}
	}
}

// phpcs:disable Generic.Files.OneObjectStructurePerFile.MultipleFound -- Reader fixture stays with its tests.
class Field_Values_Server_Handler extends Manual_Handler {
	public static $rows = array();

	public function describe( \WC_Payment_Gateway $gateway ): array {
		$descriptor = parent::describe( $gateway );
		$descriptor['capture']['mode'] = 'server';
		$descriptor['capture']['hardware'] = array( 'readers' => array(
			array( 'id' => 'tmr_moto', 'label' => 'A', 'fields' => array( 'moto' ) ),
			array( 'id' => 'tmr_plain', 'label' => 'B' ),
		) );
		return $descriptor;
	}

	public function intent( array $row, array $context ) {
		self::$rows[] = $row;
		return $row;
	}
}

class Field_Values_Device_Handler extends Field_Values_Server_Handler {
	public function describe( \WC_Payment_Gateway $gateway ): array {
		$descriptor = parent::describe( $gateway );
		$descriptor['capture']['mode'] = 'device';
		return $descriptor;
	}
}
