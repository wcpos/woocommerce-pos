<?php
/**
 * Tests for `meta_data` rows that carry a tax number next to `tax_ids` in one update (#3174).
 *
 * @package WCPOS\WooCommercePOS\Tests\Services
 */

namespace WCPOS\WooCommercePOS\Tests\Services;

use WCPOS\WooCommercePOS\Services\Tax_Id_Detector;
use WCPOS\WooCommercePOS\Sync\Meta_Normalizer;
use WCPOS\WooCommercePOS\Sync\Order_Serializer;
use WCPOS\WooCommercePOS\Sync\Revision;
use WCPOS\WooCommercePOS\Tests\Sync\Sync_REST_Store_Test_Case;
use WP_REST_Request;

/**
 * `tax_ids` alone decides the numbers. A row with the till's old copy never reaches storage.
 * Runs on posts storage here and, for orders, on HPOS storage in Test_Tax_Id_Meta_Rows_HPOS.
 *
 * @internal
 *
 * @coversNothing
 */
class Test_Tax_Id_Meta_Rows extends Sync_REST_Store_Test_Case {
	private const OURS   = 'DE111111111';
	private const THEIRS = 'DE888888888';
	private const NEWER  = 'FR22222222222';

	/** @var array<int,string> POS uuid per record id. */
	private $uuids = array();

	/** Mark the request as the till's. */
	public function setUp(): void {
		parent::setUp();
		Tax_Id_Detector::reset_request_state();
		wp_set_current_user( $this->factory->user->create( array( 'role' => 'administrator' ) ) );
		$_SERVER['HTTP_X_WCPOS'] = '1';
	}

	/** Clear the request header and the cached write map. */
	public function tearDown(): void {
		unset( $_SERVER['HTTP_X_WCPOS'] );
		Tax_Id_Detector::reset_request_state();
		parent::tearDown();
	}

	/** Route version, collection and the key the number is stored under. */
	public static function lanes(): array {
		return array(
			'v2 customer'         => array( 'v2', 'customers', 'billing_vat_number' ),
			'v1 customer'         => array( 'v1', 'customers', 'billing_vat_number' ),
			'v1 order'            => array( 'v1', 'orders', '_billing_vat_number' ),
			'v2 order own key'    => array( 'v2', 'orders', 'my_vat_field' ),
			'v2 order hidden key' => array( 'v2', 'orders', '_billing_vat_number' ),
		);
	}

	/** Each lane with each way a row can address the stored number: value, by id, row key. */
	public static function stale_rows(): array {
		$cases = array();
		foreach ( static::lanes() as $name => $lane ) {
			foreach ( array( self::OURS, null ) as $value ) {
				$what = $name . ( null === $value ? ': delete' : ': old number' );

				$cases[ $what . ' by key' ]                  = array_merge( $lane, array( $value, false, $lane[2] ) );
				$cases[ $what . ' by id' ]                   = array_merge( $lane, array( $value, true, $lane[2] ) );
				$cases[ $what . ' by id under another key' ] = array_merge( $lane, array( $value, true, 'renamed_field' ) );
			}
		}
		return $cases;
	}

	/**
	 * The other plugin's number stays under its own key, and a v2 till is told.
	 *
	 * @dataProvider stale_rows
	 */
	public function test_update_with_an_old_row_leaves_the_number_another_plugin_saved( string $version, string $collection, string $key, ?string $value, bool $by_id, string $row_key ): void {
		// Arrange.
		$id  = $this->create( $collection, $key, self::THEIRS );
		$row = self::row( $row_key, $value );
		if ( $by_id ) {
			$row['id'] = $this->meta_id( $collection, $id, $key );
		}

		// Act.
		$data = $this->update( $version, $collection, $id, array( $row ), array( self::vat( self::OURS ) ) );

		// Assert.
		$this->assertSame( self::THEIRS, $this->stored( $collection, $id, $key ) );
		$this->assertSame( '', $this->stored( $collection, $id, 'renamed_field' ) );
		if ( 'v2' === $version ) {
			$this->assertSame( array( 'wcpos_tax_id_saved_elsewhere' ), array_column( $data['refused'] ?? array(), 'code' ) );
		}
	}

	/**
	 * A new number replaces ours, then an empty list clears it, whatever the old row says.
	 *
	 * @dataProvider lanes
	 */
	public function test_update_with_an_old_row_stores_what_tax_ids_says( string $version, string $collection, string $key ): void {
		// Arrange.
		$id  = $this->create( $collection, $key );
		$row = self::row( $key, self::OURS );

		// Act and assert.
		$this->update( $version, $collection, $id, array( $row ), array( self::vat( self::NEWER ) ) );
		$this->assertSame( self::NEWER, $this->stored( $collection, $id, $key ) );

		$this->update( $version, $collection, $id, array( $row ), array() );
		$this->assertSame( '', $this->stored( $collection, $id, $key ) );
	}

	/**
	 * An empty list clears only our number: the other plugin's stays, and a v2 till is told.
	 *
	 * @dataProvider lanes
	 */
	public function test_update_with_an_old_row_and_an_empty_list_leaves_the_number_another_plugin_saved( string $version, string $collection, string $key ): void {
		// Arrange.
		$id = $this->create( $collection, $key, self::THEIRS );

		// Act.
		$data = $this->update( $version, $collection, $id, array( self::row( $key, self::OURS ) ), array() );

		// Assert.
		$this->assertSame( self::THEIRS, $this->stored( $collection, $id, $key ) );
		if ( 'v2' === $version ) {
			$this->assertSame( array( 'wcpos_tax_id_saved_elsewhere' ), array_column( $data['refused'] ?? array(), 'code' ) );
		}
	}

	/** Each route and collection with the merchant's own key, which only the write map names. */
	public static function own_key_lanes(): array {
		$cases = array();
		foreach ( static::lanes() as $lane ) {
			$cases[ $lane[0] . ' ' . rtrim( $lane[1], 's' ) . ' own key' ] = array( $lane[0], $lane[1], 'my_vat_field' );
		}
		return $cases;
	}

	/**
	 * The first number WCPOS sends to a record leaves the one another plugin saved, and a v2 till is told.
	 *
	 * @dataProvider own_key_lanes
	 */
	public function test_first_number_with_an_old_row_leaves_the_number_another_plugin_saved( string $version, string $collection, string $key ): void {
		// Arrange.
		$id = $this->create( $collection, $key, self::THEIRS, array() );
		$this->assertSame( '', $this->stored( $collection, $id, '_wcpos_tax_ids_owned_keys' ) );

		// Act.
		$data = $this->update( $version, $collection, $id, array( self::row( $key, self::OURS ) ), array( self::vat( self::OURS ) ) );

		// Assert.
		$this->assertSame( self::THEIRS, $this->stored( $collection, $id, $key ) );
		if ( 'v2' === $version ) {
			$this->assertSame( array( 'wcpos_tax_id_saved_elsewhere' ), array_column( $data['refused'] ?? array(), 'code' ) );
		}
	}

	/** Only the customer lanes. Uses self, so the HPOS class, which has no customer lanes, still gets a data set. */
	public static function customer_lanes(): array {
		return array_intersect_key( self::lanes(), array_flip( array( 'v2 customer', 'v1 customer' ) ) );
	}

	/**
	 * Both spellings of a key are one customer field, so the underscored row is dropped too.
	 *
	 * @dataProvider customer_lanes
	 */
	public function test_update_with_an_old_row_in_the_other_spelling_stores_no_second_number( string $version, string $collection, string $key ): void {
		// Arrange.
		$id = $this->create( $collection, $key, self::THEIRS );
		// WooCommerce 11.3 drops protected customer keys itself, so let this one through as a plugin can.
		$allow = static function ( $is_protected, $meta_key ) use ( $key ) {
			return '_' . $key === $meta_key ? false : $is_protected;
		};
		add_filter( 'is_protected_meta', $allow, 10, 2 );

		// Act.
		$this->update( $version, $collection, $id, array( self::row( '_' . $key, self::OURS ) ), array( self::vat( self::OURS ) ) );

		// Assert.
		$this->assertSame( self::THEIRS, $this->stored( $collection, $id, $key ) );
		$this->assertSame( array(), get_user_meta( $id, '_' . $key, false ) );
	}

	/** Each lane with each row that would change WCPOS's own record: its key, value, and whether to rename it by id. */
	public static function own_rows(): array {
		$cases = array();
		foreach ( static::lanes() as $name => $lane ) {
			$cases[ $name . ': list' ]         = array_merge( $lane, array( '_wcpos_tax_ids', (string) wp_json_encode( array( self::vat( self::THEIRS ) ) ), false ) );
			$cases[ $name . ': list renamed' ] = array_merge( $lane, array( '_wcpos_tax_ids', 'x', true ) );
			$cases[ $name . ': owned keys' ]   = array_merge( $lane, array( '_wcpos_tax_ids_owned_keys', array(), false ) );
			$cases[ $name . ': verified' ]     = array_merge( $lane, array( '_wcpos_tax_ids_verified', array( array( 'type' => 'eu_vat' ) ), false ) );
		}
		return $cases;
	}

	/**
	 * A row for WCPOS's own record gives the same result as the request without it.
	 *
	 * @dataProvider own_rows
	 */
	public function test_update_with_a_row_for_our_own_record_changes_nothing( string $version, string $collection, string $key, string $own_key, $value, bool $rename ): void {
		// Arrange.
		$without = $this->create( $collection, $key, self::THEIRS );
		$with    = $this->create( $collection, $key, self::THEIRS );
		$row     = self::row( $rename ? 'renamed_field' : $own_key, $value );
		if ( $rename ) {
			$row['id'] = $this->meta_id( $collection, $with, $own_key );
		}

		// Act.
		$this->update( $version, $collection, $without, array(), array( self::vat( self::OURS ) ) );
		$this->update( $version, $collection, $with, array( $row ), array( self::vat( self::OURS ) ) );

		// Assert.
		$this->assertSame( self::THEIRS, $this->stored( $collection, $with, $key ) );
		foreach ( array( '_wcpos_tax_ids', '_wcpos_tax_ids_owned_keys', '_wcpos_tax_ids_verified', 'renamed_field' ) as $meta_key ) {
			$this->assertSame( $this->stored( $collection, $without, $meta_key ), $this->stored( $collection, $with, $meta_key ), $meta_key );
		}
	}

	/**
	 * Without `tax_ids` a row is saved as before; a v2 update has never written an existing hidden order key.
	 *
	 * @dataProvider lanes
	 */
	public function test_update_without_tax_ids_saves_the_row( string $version, string $collection, string $key ): void {
		// Arrange.
		$id = $this->create( $collection, $key, self::THEIRS );

		// Act.
		$this->update( $version, $collection, $id, array( self::row( $key, self::NEWER ) ), null );

		// Assert.
		$expected = 'v2' === $version && '_billing_vat_number' === $key ? self::THEIRS : self::NEWER;
		$this->assertSame( $expected, $this->stored( $collection, $id, $key ) );
	}

	/**
	 * Rows around the tax number are saved in the order they were sent.
	 *
	 * @dataProvider lanes
	 */
	public function test_update_saves_the_other_rows_in_order( string $version, string $collection, string $key ): void {
		// Arrange.
		$id   = $this->create( $collection, $key );
		$rows = array( self::row( 'till_note_b', 'first' ), self::row( $key, self::OURS ), self::row( 'till_note_a', 'second' ) );

		// Act.
		$this->update( $version, $collection, $id, $rows, array( self::vat( self::OURS ) ) );

		// Assert.
		$this->assertSame( 'first', $this->stored( $collection, $id, 'till_note_b' ) );
		$this->assertSame( 'second', $this->stored( $collection, $id, 'till_note_a' ) );
		$this->assertLessThan( $this->meta_id( $collection, $id, 'till_note_a' ), $this->meta_id( $collection, $id, 'till_note_b' ) );
	}

	/**
	 * An empty list on a record without a WCPOS number: no scan of recent orders, and only WCPOS's own rows are dropped.
	 *
	 * @dataProvider lanes
	 */
	public function test_update_with_an_empty_list_does_not_ask_the_detector( string $version, string $collection, string $key ): void {
		// Arrange.
		$id    = $this->create( $collection, $key, null, array() );
		$rows  = array( self::row( $key, self::NEWER ), self::row( '_wcpos_tax_ids_owned_keys', array( $key ) ) );
		$scans = 0;
		$count = static function ( $args ) use ( &$scans ) {
			$scans += 200 === ( $args['limit'] ?? null ) ? 1 : 0;
			return $args;
		};
		add_filter( 'woocommerce_order_query_args', $count );
		Tax_Id_Detector::reset_request_state();

		// Act and assert.
		$this->update( $version, $collection, $id, $rows, array() );
		$this->assertSame( 0, $scans );
		$this->assertSame( self::NEWER, $this->stored( $collection, $id, $key ) );
		$this->assertSame( '', $this->stored( $collection, $id, '_wcpos_tax_ids_owned_keys' ) );

		// The counter does see the scan that a number needs.
		$this->update( $version, $collection, $id, array(), array( self::vat( self::NEWER ) ) );
		$this->assertSame( 1, $scans );
	}

	/** Create a record through the till, then let another plugin save $theirs. */
	private function create( string $collection, string $key, ?string $theirs = null, ?array $tax_ids = null ): int {
		if ( 'my_vat_field' === $key ) {
			update_option( 'woocommerce_pos_settings_tax_ids', array( 'write_map' => array( 'eu_vat' => $key ) ) );
			Tax_Id_Detector::reset_request_state();
		}
		$uuid    = wp_generate_uuid4();
		$payload = array(
			'billing'   => array( 'country' => 'DE' ),
			'tax_ids'   => $tax_ids ?? array( self::vat( self::OURS ) ),
			'meta_data' => array( self::row( '_woocommerce_pos_uuid', $uuid ) ),
		);
		if ( 'customers' === $collection ) {
			$payload['email'] = $uuid . '@example.test';
		}
		$id = (int) $this->mutate( $collection, 'create', $uuid, null, $payload )['document']['id'];
		$this->assertSame( null === $tax_ids ? self::OURS : '', $this->stored( $collection, $id, $key ) );
		$this->uuids[ $id ] = $uuid;
		if ( null !== $theirs ) {
			$record = $this->record( $collection, $id );
			$record->update_meta_data( $key, $theirs );
			$record->save();
		}
		return $id;
	}

	/** Update a record through its route; null $tax_ids leaves the field out. */
	private function update( string $version, string $collection, int $id, array $rows, ?array $tax_ids ): array {
		$payload = array( 'meta_data' => array_merge( array( self::row( '_woocommerce_pos_uuid', $this->uuids[ $id ] ) ), $rows ) );
		if ( null !== $tax_ids ) {
			$payload['tax_ids'] = $tax_ids;
		}
		if ( 'v1' === $version ) {
			return $this->send( '/wcpos/v1/' . $collection . '/' . $id, $payload, 200 );
		}
		$revision = 'customers' === $collection
			? Revision::compute( Meta_Normalizer::normalize( rest_do_request( new WP_REST_Request( 'GET', '/wc/v3/customers/' . $id ) )->get_data() ) )
			: Order_Serializer::canonical_revision( Meta_Normalizer::normalize( Order_Serializer::compared_read( $id )->get_data() ) );
		return $this->mutate( $collection, 'update', $this->uuids[ $id ], $revision, $payload );
	}

	/** Send one v2 mutation. */
	private function mutate( string $collection, string $operation, string $uuid, ?string $revision, array $payload ): array {
		$body = compact( 'operation', 'collection', 'payload' );
		$body = $body + array(
			'mutationId'   => wp_generate_uuid4(),
			'recordId'     => $uuid,
			'baseRevision' => $revision,
		);
		return $this->send( '/wcpos/v2/push/' . $collection, $body, 'create' === $operation ? 201 : 200 );
	}

	/** Post JSON to a route, require the status, and return the data. */
	private function send( string $route, array $body, int $status ): array {
		$request = $this->wp_rest_post_request( $route );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( (string) wp_json_encode( $body ) );
		$response = $this->server->dispatch( $request );
		$this->assertSame( $status, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		return $response->get_data();
	}

	/** The record, freshly read. */
	private function record( string $collection, int $id ): \WC_Data {
		return 'customers' === $collection ? new \WC_Customer( $id ) : wc_get_order( $id );
	}

	/** The stored value of a key, an empty string when it has none. */
	private function stored( string $collection, int $id, string $key ) {
		return $this->record( $collection, $id )->get_meta( $key, true );
	}

	/** The id of the stored row for a key. */
	private function meta_id( string $collection, int $id, string $key ): int {
		return (int) array_search( $key, wp_list_pluck( $this->record( $collection, $id )->get_meta_data(), 'key', 'id' ), true );
	}

	/** One `meta_data` row. */
	private static function row( string $key, $value ): array {
		return compact( 'key', 'value' );
	}

	/** An EU VAT entry as the till sends it. */
	private static function vat( string $value ): array {
		return array( 'type' => 'eu_vat', 'value' => $value, 'country' => substr( $value, 0, 2 ) );
	}
}
