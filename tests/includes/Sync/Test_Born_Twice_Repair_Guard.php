<?php
/**
 * The born-twice and recovery repair writes only to the caller's own POS order.
 *
 * A v2 order `create` whose recordId resolves to an existing order takes the
 * born-twice path; a replayed poison mutationId takes the recovery path. Both
 * fill missing audit keys (`_pos_user`, `_pos_store`, cash tender, provenance)
 * and assert `created_via`. A known-uuid replay must not claim or alter an order
 * that is not the caller's own POS sale.
 *
 * @package WCPOS\WooCommercePOS\Tests\Sync
 */

namespace WCPOS\WooCommercePOS\Tests\Sync;

use WCPOS\WooCommercePOS\API\V2\Write_Controller;
use WCPOS\WooCommercePOS\API\V2\Writers\Order_Writer;
use WCPOS\WooCommercePOS\Services\Tax_Id_Reader;
use WCPOS\WooCommercePOS\Services\Tax_Id_Types;
use WCPOS\WooCommercePOS\Sync\Mutation_Store;
use WCPOS\WooCommercePOS\Sync\Pos_Uuid;
use WP_REST_Response;

/**
 * Born-twice and recovery repair guard.
 *
 * @covers \WCPOS\WooCommercePOS\API\V2\Writers\Order_Writer
 * @internal
 */
class Test_Born_Twice_Repair_Guard extends Sync_REST_Store_Test_Case {
	private const UUID     = '63000000-0000-4000-8000-000000000001';
	private const MID      = '64000000-0000-4000-8000-000000000001';
	private const REGISTER = '65000000-0000-4000-8000-000000000001';

	/**
	 * The cashier making the push.
	 *
	 * @var int
	 */
	private int $cashier;

	/**
	 * Enable the push route and log in a cashier with POS access.
	 */
	public function setUp(): void {
		parent::setUp();
		$_SERVER['HTTP_X_WCPOS'] = '1';
		$this->cashier           = self::factory()->user->create( array( 'role' => 'cashier' ) );
		wp_set_current_user( $this->cashier );
	}

	/**
	 * Restore global state changed by the REST fixture.
	 */
	public function tearDown(): void {
		unset( $_SERVER['HTTP_X_WCPOS'] );
		parent::tearDown();
	}

	/** T1: a web order is not claimed, and no cash tender is attached. */
	public function test_born_twice_on_a_web_order_writes_nothing(): void {
		$this->assert_born_twice_writes_nothing( $this->make_order( 'checkout', array() ) );
	}

	/** T1b: a matching `_pos_user` alone does not make a web order a POS sale. */
	public function test_born_twice_on_a_web_order_carrying_the_callers_pos_user_writes_nothing(): void {
		$this->assert_born_twice_writes_nothing( $this->make_order( 'checkout', array( '_pos_user' => (string) $this->cashier ) ) );
	}

	/** T2: an admin order is not claimed. */
	public function test_born_twice_on_an_admin_order_writes_nothing(): void {
		$this->assert_born_twice_writes_nothing( $this->make_order( 'admin', array() ) );
	}

	/** T3: a legacy POS order without a cashier is not claimed. */
	public function test_born_twice_on_a_legacy_pos_order_without_pos_user_writes_nothing(): void {
		$this->assert_born_twice_writes_nothing( $this->make_order( 'woocommerce-pos', array() ) );
	}

	/** T2b: an admin order carrying the caller's `_pos_user` is not claimed. */
	public function test_born_twice_on_an_admin_order_carrying_the_callers_pos_user_writes_nothing(): void {
		$this->assert_born_twice_writes_nothing( $this->make_order( 'admin', array( '_pos_user' => (string) $this->cashier ) ) );
	}

	/** T3b: a legacy order with no `created_via` but the caller's `_pos_user` is not claimed. */
	public function test_born_twice_on_a_legacy_order_without_created_via_carrying_the_callers_pos_user_writes_nothing(): void {
		$this->assert_born_twice_writes_nothing( $this->make_order( '', array( '_pos_user' => (string) $this->cashier ) ) );
	}

	/** T4: another cashier's POS order is not altered, even where a till key is missing. */
	public function test_born_twice_on_another_cashiers_pos_order_writes_nothing(): void {
		$other = self::factory()->user->create( array( 'role' => 'cashier' ) );
		$this->assert_born_twice_writes_nothing( $this->make_order( 'woocommerce-pos', array( '_pos_user' => (string) $other ) ) );
	}

	/** T5: the caller's own POS order still gets its missing till keys. */
	public function test_born_twice_on_own_pos_order_repairs_missing_till_keys(): void {
		// Arrange.
		$id     = $this->make_order( 'woocommerce-pos', array( '_pos_user' => (string) $this->cashier ) );
		$before = $this->snapshot( $id );

		// Act.
		$response = $this->push_create( $this->payload() );

		// Assert.
		$this->assert_existing_document( 200, $id, $response );
		$after = $this->snapshot( $id );
		$this->assertSame( '7', $after['meta']['_pos_store'] ?? null );
		$this->assertSame( $before['meta'], array_intersect_key( $after['meta'], $before['meta'] ) );
		$this->assertSame( 'woocommerce-pos', $after['created_via'] );
	}

	/** T6: recovery on a non-owned order writes no audit meta and no tax ids. */
	public function test_replayed_create_on_a_non_owned_order_writes_nothing(): void {
		// Arrange.
		$id     = $this->make_order( 'checkout', array() );
		$before = $this->snapshot( $id );
		$this->assertSame( array(), ( new Tax_Id_Reader() )->read_for_order( wc_get_order( $id ) ) );
		$payload = $this->payload( true );
		$this->seed_poison( $id, $payload );

		// Act.
		$response = $this->push_create( $payload );

		// Assert.
		$this->assert_existing_document( 201, $id, $response );
		$this->assertSame( $before, $this->snapshot( $id ) );
		$this->assertSame( array(), ( new Tax_Id_Reader() )->read_for_order( wc_get_order( $id ) ) );
		$this->assertSame( 'done', ( new Mutation_Store() )->lookup( 'orders', self::MID )['status'] ?? null );
	}

	/** T7: recovery on the caller's own POS order restores till keys and tax ids. */
	public function test_replayed_create_on_own_pos_order_repairs(): void {
		// Arrange.
		$id      = $this->make_order( 'woocommerce-pos', array( '_pos_user' => (string) $this->cashier ) );
		$before  = $this->snapshot( $id );
		$payload = $this->payload( true );
		$this->seed_poison( $id, $payload );

		// Act.
		$response = $this->push_create( $payload );

		// Assert.
		$this->assert_existing_document( 201, $id, $response );
		$after = $this->snapshot( $id );
		$this->assertSame( '7', $after['meta']['_pos_store'] ?? null );
		$this->assertSame( $before['meta'], array_intersect_key( $after['meta'], $before['meta'] ) );
		$tax_ids = ( new Tax_Id_Reader() )->read_for_order( wc_get_order( $id ) );
		$this->assertCount( 1, $tax_ids );
		$this->assertSame( '12345678909', $tax_ids[0]['value'] );
	}

	/**
	 * T8: a logged-out caller does not own a POS order whose `_pos_user` is `'0'`.
	 *
	 * The push route cannot reach this, because its capability check comes
	 * first, so this calls the writer directly and pins the writer's own guard.
	 */
	public function test_logged_out_direct_writer_on_a_pos_order_with_pos_user_zero_writes_nothing(): void {
		// Arrange.
		$id     = $this->make_order( 'woocommerce-pos', array( '_pos_user' => '0' ) );
		$before = $this->snapshot( $id );
		wp_set_current_user( 0 );
		$writer = new Order_Writer( new Mutation_Store() );

		// Act.
		$result = $writer->validate_existing_create( $id, $this->payload(), array() );
		$writer->after_recovery( $id, $this->payload( true ) );

		// Assert.
		$this->assertNull( $result );
		$this->assertSame( $before, $this->snapshot( $id ) );
		$this->assertSame( array(), ( new Tax_Id_Reader() )->read_for_order( wc_get_order( $id ) ) );
	}

	/** T9: a zero-padded `_pos_user` is not the caller's id, so the order is not claimed. */
	public function test_born_twice_on_a_pos_order_with_a_zero_padded_pos_user_writes_nothing(): void {
		// Arrange.
		$id     = $this->make_order( 'woocommerce-pos', array( '_pos_user' => '0' . $this->cashier ) );
		$before = $this->snapshot( $id );

		// Act.
		( new Order_Writer( new Mutation_Store() ) )->validate_existing_create( $id, $this->payload(), array() );

		// Assert.
		$this->assertSame( $before, $this->snapshot( $id ) );
	}

	/**
	 * Push a born-twice create at the order and assert it changed nothing.
	 *
	 * @param int $id The existing order id.
	 */
	private function assert_born_twice_writes_nothing( int $id ): void {
		// Arrange.
		$before = $this->snapshot( $id );

		// Act.
		$response = $this->push_create( $this->payload() );

		// Assert.
		$this->assert_existing_document( 200, $id, $response );
		$after = $this->snapshot( $id );
		$this->assertSame( $before, $after );
		foreach ( array( '_pos_user', '_pos_store', '_pos_cash_amount_tendered', '_pos_cash_change', '_wcpos_register' ) as $key ) {
			$this->assertSame( $before['meta'][ $key ] ?? null, $after['meta'][ $key ] ?? null, $key );
		}
	}

	/**
	 * Create an order that already carries the pushed record uuid.
	 *
	 * @param string $created_via The order's channel.
	 * @param array  $meta        Extra meta to store on it.
	 */
	private function make_order( string $created_via, array $meta ): int {
		$order = new \WC_Order();
		$order->set_created_via( $created_via );
		$order->set_status( 'pending' );
		$order->update_meta_data( Pos_Uuid::META_KEY, self::UUID );
		foreach ( $meta as $key => $value ) {
			$order->update_meta_data( $key, $value );
		}
		$order->save();
		$this->assertSame( $created_via, wc_get_order( $order->get_id() )->get_created_via(), 'Precondition: created_via' );
		return $order->get_id();
	}

	/**
	 * The order's created_via and every meta key → value, read fresh.
	 *
	 * @param int $id The order id.
	 */
	private function snapshot( int $id ): array {
		$order = wc_get_order( $id );
		$meta  = array();
		foreach ( $order->get_meta_data() as $entry ) {
			$data                  = $entry->get_data();
			$meta[ $data['key'] ] = $data['value'];
		}
		ksort( $meta );
		return array(
			'created_via' => $order->get_created_via(),
			'meta'        => $meta,
		);
	}

	/**
	 * A create payload carrying till, cash and provenance keys (and tax ids).
	 *
	 * @param bool $with_tax_ids Whether to carry tax ids.
	 */
	private function payload( bool $with_tax_ids = false ): array {
		$payload = array(
			'status'    => 'pending',
			'meta_data' => array(
				array(
					'key'   => '_pos_store',
					'value' => '7',
				),
				array(
					'key'   => '_pos_cash_amount_tendered',
					'value' => '50.00',
				),
				array(
					'key'   => '_pos_cash_change',
					'value' => '5.00',
				),
				array(
					'key'   => '_wcpos_register',
					'value' => self::REGISTER,
				),
			),
		);
		if ( $with_tax_ids ) {
			$payload['billing'] = array( 'country' => 'BR' );
			$payload['tax_ids'] = array(
				array(
					'type'    => Tax_Id_Types::TYPE_BR_CPF,
					'value'   => '12345678909',
					'country' => 'BR',
				),
			);
		}
		return $payload;
	}

	/**
	 * The create envelope for the fixed mutationId and recordId.
	 *
	 * @param array $payload The create payload.
	 */
	private function envelope( array $payload ): array {
		return array(
			'mutationId'   => self::MID,
			'operation'    => 'create',
			'collection'   => 'orders',
			'recordId'     => self::UUID,
			'baseRevision' => null,
			'payload'      => $payload,
		);
	}

	/**
	 * Dispatch the create envelope through the real push route.
	 *
	 * @param array $payload The create payload.
	 */
	private function push_create( array $payload ): WP_REST_Response {
		$request = $this->wp_rest_post_request( '/wcpos/v2/push/orders' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( (string) wp_json_encode( $this->envelope( $payload ) ) );
		return $this->server->dispatch( $request );
	}

	/**
	 * Leave the mutation poisoned at the order, as a create that died before its identity proof does.
	 *
	 * @param int   $id      The order the create made.
	 * @param array $payload The create payload the client will replay.
	 */
	private function seed_poison( int $id, array $payload ): void {
		$fingerprint = wcpos_tests_reflection_access( new \ReflectionMethod( Write_Controller::class, 'envelope_fingerprint' ) );
		$hash  = $fingerprint->invoke( new Write_Controller(), json_decode( (string) wp_json_encode( $this->envelope( $payload ) ), true ) );
		$store = new Mutation_Store();
		$this->assertTrue( $store->reserve( 'orders', self::MID, self::UUID, 'create', $hash ) );
		$this->assertTrue( $store->mark_poison( self::MID, $id, 201 ) );
	}

	/**
	 * Assert the push answered with the existing order's document.
	 *
	 * @param int              $status   The expected HTTP status.
	 * @param int              $id       The existing order id.
	 * @param WP_REST_Response $response The push response.
	 */
	private function assert_existing_document( int $status, int $id, WP_REST_Response $response ): void {
		$this->assertSame( $status, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$this->assertSame( $id, (int) ( $response->get_data()['document']['id'] ?? 0 ) );
	}
}
