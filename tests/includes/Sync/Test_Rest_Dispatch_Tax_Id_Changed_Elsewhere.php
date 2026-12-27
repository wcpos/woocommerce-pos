<?php
/**
 * Route-dispatch pins for a tax ID another plugin changed after the till saved it (TallyUI#3407).
 *
 * These drive the real push routes and read storage back on a fresh record.
 *
 * @package WCPOS\WooCommercePOS\Tests\Sync
 */

namespace WCPOS\WooCommercePOS\Tests\Sync;

use WCPOS\WooCommercePOS\Services\Tax_Id_Detector;
use WCPOS\WooCommercePOS\Sync\Api;
use WCPOS\WooCommercePOS\Sync\Meta_Normalizer;
use WCPOS\WooCommercePOS\Sync\Order_Serializer;
use WCPOS\WooCommercePOS\Sync\Revision;
use WP_REST_Request;

/**
 * An update from the till never deletes or overwrites a number WCPOS did not write.
 *
 * @internal
 *
 * @covers \WCPOS\WooCommercePOS\API\V2\Write_Controller
 */
class Test_Rest_Dispatch_Tax_Id_Changed_Elsewhere extends Sync_REST_Store_Test_Case {
	private const REC     = '7c1d9e2f-3a5b-4c7d-8e9f-0a1b2c3d4e5f';
	private const OURS    = 'DE111111111';
	private const FOREIGN = 'DE888888888';

	/**
	 * Mark the request as the till's, which the customer read filter needs.
	 */
	public function setUp(): void {
		parent::setUp();
		Tax_Id_Detector::reset_request_state();
		wp_set_current_user( $this->factory->user->create( array( 'role' => 'administrator' ) ) );
		$_SERVER['HTTP_X_WCPOS'] = '1';
	}

	/**
	 * Clear the request header.
	 */
	public function tearDown(): void {
		unset( $_SERVER['HTTP_X_WCPOS'] );
		Tax_Id_Detector::reset_request_state();
		parent::tearDown();
	}

	/**
	 * What the till can send after the change: nothing, another number, or its old copy.
	 *
	 * @return array<string,array{0:string,1:array<int,array<string,string>>}>
	 */
	public static function updates(): array {
		$cases = array();
		foreach ( array( 'orders', 'customers' ) as $collection ) {
			$cases[ $collection . ' empty list' ]   = array( $collection, array() );
			$cases[ $collection . ' other number' ] = array( $collection, array( self::vat( 'FR22222222222' ) ) );
			$cases[ $collection . ' old number' ]   = array( $collection, array( self::vat( self::OURS ) ) );
		}

		return $cases;
	}

	/**
	 * The other plugin's number survives the update and the till gets it back.
	 *
	 * @dataProvider updates
	 *
	 * @param string                          $collection orders or customers.
	 * @param array<int,array<string,string>> $tax_ids    List the till sends.
	 */
	public function test_update_leaves_a_tax_id_another_plugin_changed( string $collection, array $tax_ids ): void {
		// Arrange.
		$id = $this->create_through_the_till( $collection );
		$this->change_as_another_plugin( $collection, $id );

		// Act.
		$response = $this->send( $collection, 'update', array( 'tax_ids' => $tax_ids ), $this->revision( $collection, $id ) );

		// Assert.
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$this->assertSame( self::FOREIGN, $this->stored_number( $collection, $id ) );
		$this->assertSame( array( self::FOREIGN ), array_column( $response->get_data()['document']['tax_ids'], 'value' ) );
		$this->assertSame( array( $this->refusal( $collection ) ), $response->get_data()['refused'] ?? null );
	}

	/**
	 * The two collections that carry tax IDs.
	 *
	 * @return array<string,array{0:string}>
	 */
	public static function collections(): array {
		return array(
			'orders'    => array( 'orders' ),
			'customers' => array( 'customers' ),
		);
	}

	/**
	 * The first number from the till does not replace one already in the key the merchant chose in the settings.
	 *
	 * @dataProvider collections
	 *
	 * @param string $collection orders or customers.
	 */
	public function test_first_update_leaves_a_number_in_the_merchants_own_key( string $collection ): void {
		// Arrange.
		update_option( 'woocommerce_pos_settings_tax_ids', array( 'write_map' => array( 'eu_vat' => '_my_vat_field' ) ) );
		Tax_Id_Detector::reset_request_state(); // The write map is cached per request.
		$id = $this->create_through_the_till( $collection, array() );
		$this->change_as_another_plugin( $collection, $id, '_my_vat_field' );

		// Act.
		$response = $this->send( $collection, 'update', array( 'tax_ids' => array( self::vat( self::OURS ) ) ), $this->revision( $collection, $id ) );

		// Assert.
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$this->assertSame( self::FOREIGN, $this->stored_number( $collection, $id, '_my_vat_field' ) );
		$this->assertSame( array( self::FOREIGN ), array_column( $response->get_data()['document']['tax_ids'], 'value' ) );
		$this->assertSame( array( $this->refusal( $collection ) ), $response->get_data()['refused'] ?? null );
	}

	/**
	 * An ordinary edit of our own number is stored and reports nothing.
	 *
	 * @dataProvider collections
	 *
	 * @param string $collection orders or customers.
	 */
	public function test_update_of_an_unchanged_tax_id_reports_nothing( string $collection ): void {
		// Arrange.
		$id = $this->create_through_the_till( $collection );

		// Act.
		$response = $this->send( $collection, 'update', array( 'tax_ids' => array( self::vat( 'FR22222222222' ) ) ), $this->revision( $collection, $id ) );

		// Assert.
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$this->assertArrayNotHasKey( 'refused', $response->get_data() );
		$this->assertSame( 'FR22222222222', $this->stored_number( $collection, $id ) );
	}

	/**
	 * A till that keeps sending its old number adds one internal note, not one per save.
	 */
	public function test_repeated_order_update_adds_one_internal_note(): void {
		// Arrange.
		$id = $this->create_through_the_till( 'orders' );
		$this->change_as_another_plugin( 'orders', $id );

		// Act.
		foreach ( array( 'first', 'second' ) as $save ) {
			$response = $this->send( 'orders', 'update', array( 'tax_ids' => array( self::vat( self::OURS ) ) ), $this->revision( 'orders', $id ) );
			$this->assertSame( 200, $response->get_status(), $save . ' save: ' . (string) wp_json_encode( $response->get_data() ) );
		}

		// Assert.
		$message = $this->refusal( 'orders' )['message'];
		$notes   = array_values(
			array_filter(
				wc_get_order_notes( array( 'order_id' => $id ) ),
				static function ( $note ) use ( $message ) {
					return $message === $note->content;
				}
			)
		);
		$this->assertCount( 1, $notes );
		$this->assertFalse( $notes[0]->customer_note );
	}

	/**
	 * The entry the answer carries for the number that was left.
	 *
	 * @param string $collection orders or customers.
	 *
	 * @return array{code:string,message:string,kept:bool}
	 */
	private function refusal( string $collection ): array {
		return array(
			'code'    => 'wcpos_tax_id_saved_elsewhere',
			'message' => 'Another plugin saved the tax ID ' . self::FOREIGN . ' on this ' . ( 'orders' === $collection ? 'order' : 'customer' ) . ', so WCPOS left it as it is.',
			'kept'    => false,
		);
	}

	/**
	 * Create the record through the route.
	 *
	 * @param string                               $collection orders or customers.
	 * @param array<int,array<string,string>>|null $tax_ids    List the till sends, its own number by default.
	 *
	 * @return int Record ID.
	 */
	private function create_through_the_till( string $collection, ?array $tax_ids = null ): int {
		$payload = array(
			'billing' => array( 'country' => 'DE' ),
			'tax_ids' => $tax_ids ?? array( self::vat( self::OURS ) ),
		);
		if ( 'customers' === $collection ) {
			$payload['email'] = 'changed-elsewhere@example.test';
		}
		$response = $this->send( $collection, 'create', $payload );
		$this->assertSame( 201, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$id = (int) $response->get_data()['document']['id'];
		$this->assertSame( null === $tax_ids ? self::OURS : '', $this->stored_number( $collection, $id ) );

		return $id;
	}

	/**
	 * Save the other plugin's number.
	 *
	 * @param string $collection orders or customers.
	 * @param int    $id         Record ID.
	 * @param string $key        Order meta key; customers hold it without the leading underscore.
	 */
	private function change_as_another_plugin( string $collection, int $id, string $key = '_billing_vat_number' ): void {
		if ( 'customers' === $collection ) {
			update_user_meta( $id, ltrim( $key, '_' ), self::FOREIGN );
			return;
		}
		$order = wc_get_order( $id );
		$order->update_meta_data( $key, self::FOREIGN );
		$order->save();
	}

	/**
	 * The number now stored.
	 *
	 * @param string $collection orders or customers.
	 * @param int    $id         Record ID.
	 * @param string $key        Order meta key; customers hold it without the leading underscore.
	 *
	 * @return mixed
	 */
	private function stored_number( string $collection, int $id, string $key = '_billing_vat_number' ) {
		return 'customers' === $collection
			? get_user_meta( $id, ltrim( $key, '_' ), true )
			: wc_get_order( $id )->get_meta( $key, true );
	}

	/**
	 * The revision the till holds after pulling the current record.
	 *
	 * @param string $collection orders or customers.
	 * @param int    $id         Record ID.
	 *
	 * @return string
	 */
	private function revision( string $collection, int $id ): string {
		if ( 'customers' === $collection ) {
			$response = rest_do_request( new WP_REST_Request( 'GET', '/wc/v3/customers/' . $id ) );
			return Revision::compute( Meta_Normalizer::normalize( $response->get_data() ) );
		}

		return Order_Serializer::canonical_revision( Meta_Normalizer::normalize( Order_Serializer::compared_read( $id )->get_data() ) );
	}

	/**
	 * Send one mutation to the real route.
	 *
	 * @param string      $collection    orders or customers.
	 * @param string      $operation     create or update.
	 * @param array       $payload       Document fields.
	 * @param string|null $base_revision Revision for an update.
	 *
	 * @return \WP_REST_Response
	 */
	private function send( string $collection, string $operation, array $payload, ?string $base_revision = null ) {
		$payload['meta_data'] = array(
			array(
				'key'   => '_woocommerce_pos_uuid',
				'value' => self::REC,
			),
		);
		$request = $this->wp_rest_post_request( '/' . Api::ROUTE_NAMESPACE . '/push/' . $collection );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body(
			(string) wp_json_encode(
				array(
					'mutationId'   => wp_generate_uuid4(),
					'operation'    => $operation,
					'collection'   => $collection,
					'recordId'     => self::REC,
					'baseRevision' => $base_revision,
					'payload'      => $payload,
				)
			)
		);

		return $this->server->dispatch( $request );
	}

	/**
	 * An EU VAT entry as the till sends it.
	 *
	 * @param string $value VAT number with its country prefix.
	 *
	 * @return array<string,string>
	 */
	private static function vat( string $value ): array {
		return array(
			'type'    => 'eu_vat',
			'value'   => $value,
			'country' => substr( $value, 0, 2 ),
		);
	}
}
