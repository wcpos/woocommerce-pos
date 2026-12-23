<?php
/**
 * Sync write controller pipeline tests ported from the lab.
 *
 * @package WCPOS\WooCommercePOS\Tests\Sync
 */

namespace WCPOS\WooCommercePOS\Tests\Sync;

// phpcs:disable Squiz.Commenting, Generic.Commenting, Generic.Files.OneObjectStructurePerFile, WordPress.NamingConventions -- Ported lab suite preserves its fake-store vocabulary and compact scenarios.

use Automattic\WooCommerce\RestApi\UnitTests\Helpers\CouponHelper;
use Automattic\WooCommerce\RestApi\UnitTests\Helpers\HPOSToggleTrait;
use Automattic\WooCommerce\RestApi\UnitTests\Helpers\OrderHelper;
use Automattic\WooCommerce\RestApi\UnitTests\Helpers\ProductHelper;
use WCPOS\WooCommercePOS\API\V2\Write_Controller;
use WCPOS\WooCommercePOS\Payments\Contract\Completion_History;
use WCPOS\WooCommercePOS\Services\Auth;
use WCPOS\WooCommercePOS\Services\Fiscal_Record_Store;
use WCPOS\WooCommercePOS\Services\Sale_Action_Guard;
use WCPOS\WooCommercePOS\Services\Selling_Guard;
use WCPOS\WooCommercePOS\Services\Settings\Access_Section;
use WCPOS\WooCommercePOS\Services\Tax_Id_Reader;
use WCPOS\WooCommercePOS\Services\Tax_Id_Types;
use WCPOS\WooCommercePOS\Services\Tax_Id_Writer;
use WCPOS\WooCommercePOS\Sync\Meta_Normalizer;
use WCPOS\WooCommercePOS\Sync\Order_Serializer;
use WCPOS\WooCommercePOS\Sync\Pos_Uuid;
use WCPOS\WooCommercePOS\Sync\Revision;
use WCPOS\WooCommercePOS\Sync\Sync_Journal;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;
use const WCPOS\WooCommercePOS\VERSION;

class Test_Write_Controller extends WP_UnitTestCase {
	use Sync_Observer_Unhook_Trait;
	use HPOSToggleTrait;

	private bool $attributionHpos = false;

	public const REC = '5b8e1a3c-2f4d-4a6b-9c8e-1d2f3a4b5c6d';
	/** The throwaway cashier-tier role the Access-settings grant test mutates. */
	private const ROLE = 'wcpos_access_test_cashier';
	private const MID = 'a1b2c3d4-1111-4222-8333-444455556666';
	private const DEFAULT_FINGERPRINT = 'e3e6ca70cef8d8720aeedb9e7df682b8a4349d76774d86682e0943ed87475585';
	private const ORDER_FINGERPRINT = '987129ae825778cabd9640deb6b3d92fe5b6e3f89ff58e7fd69340587718c62b';

	/** Whether the throwaway catalog-access role needs removing in tearDown. */
	private bool $catalogTestRoleAdded = false;

	protected function setUp(): void {
		parent::setUp();
		unset( $GLOBALS['wcpos_sync_test_rest_do_request_response'], $GLOBALS['wcpos_sync_test_rest_do_request_calls'], $GLOBALS['wcpos_sync_test_rest_do_request_queue'], $GLOBALS['wcpos_sync_test_wc_permissions'] );
		wp_set_current_user( 0 );
		add_filter( 'rest_pre_dispatch', array( $this, 'intercept_wc_request' ), 1, 3 );
	}

	protected function tearDown(): void {
		if ( $this->attributionHpos ) {
			$this->clean_up_cot_setup();
			remove_filter( 'wc_allow_changing_orders_storage_while_sync_is_pending', '__return_true' );
		}
		remove_filter( 'rest_pre_dispatch', array( $this, 'intercept_wc_request' ), 1 );
		remove_filter( 'user_has_cap', array( $this, 'grant_custom_lines_cap' ) );
		// $wp_roles is an in-memory global the transaction rollback does not restore,
		// so the granted role must go before the next test reads role capabilities.
		if ( $this->catalogTestRoleAdded ) {
			remove_role( self::ROLE );
			$this->catalogTestRoleAdded = false;
		}
		unset( $GLOBALS['wcpos_sync_test_rest_do_request_response'], $GLOBALS['wcpos_sync_test_rest_do_request_calls'], $GLOBALS['wcpos_sync_test_rest_do_request_queue'], $GLOBALS['wcpos_sync_test_wc_permissions'] );
		parent::tearDown();
	}

	/**
	 * Grants only Selling_Guard::CUSTOM_LINES, so a line for an unknown product
	 * (a custom line to the guard) reaches the forward in field-stripping tests.
	 */
	public function grant_custom_lines_cap( array $allcaps ): array {
		$allcaps[ Selling_Guard::CUSTOM_LINES ] = true;
		return $allcaps;
	}

	private function allowCustomLines(): void {
		add_filter( 'user_has_cap', array( $this, 'grant_custom_lines_cap' ) );
	}

	public function intercept_wc_request( $result, $server, WP_REST_Request $request ) {
		if ( 0 !== strpos( $request->get_route(), '/wc/v3/' ) ) {
			return $result;
		}
		$GLOBALS['wcpos_sync_test_rest_do_request_calls'][] = $request;
		if ( 'GET' !== $request->get_method() ) {
			foreach ( array( 'product', 'product_variation', 'shop_coupon' ) as $post_type ) {
				foreach ( array( 'create', 'edit', 'delete' ) as $context ) {
					$GLOBALS['wcpos_sync_test_wc_permissions'][ $post_type ][ $context ] = apply_filters( 'woocommerce_rest_check_permissions', false, $context, 0, $post_type );
				}
			}
			$GLOBALS['wcpos_sync_test_wc_permissions']['product']['read'] = apply_filters( 'woocommerce_rest_check_permissions', false, 'read', 0, 'product' );
			foreach ( array( 'read', 'create', 'edit', 'delete' ) as $context ) {
				$GLOBALS['wcpos_sync_test_wc_permissions']['shop_order'][ $context ] = apply_filters( 'woocommerce_rest_check_permissions', false, $context, 0, 'shop_order' );
			}
		}
		if ( ! empty( $GLOBALS['wcpos_sync_test_rest_do_request_queue'] ) ) {
			return array_shift( $GLOBALS['wcpos_sync_test_rest_do_request_queue'] );
		}
		if ( isset( $GLOBALS['wcpos_sync_test_rest_do_request_response'] ) ) {
			return $GLOBALS['wcpos_sync_test_rest_do_request_response'];
		}
		return $result;
	}

	private function request( array $params ): WP_REST_Request {
		$r = new WP_REST_Request( 'POST', '' );
		$r->set_header( 'Content-Type', 'application/json' );
		// The controller reads the canonical envelope from the JSON body (get_json_params); a real
		// JSON body is required so an absent key (e.g. a delete's payload) stays absent, exactly as
		// the lab stub's get_json_params returned set_body_params verbatim (tests/bootstrap.php:148).
		$r->set_body( (string) wp_json_encode( $params ) );
		return $r;
	}

	private function envelope( array $over = array() ): array {
		$envelope = array_merge(
			array(
				'collection'   => 'customers',
				'mutationId'   => self::MID,
				'operation'    => 'create',
				'recordId'     => self::REC,
				'baseRevision' => null,
				'payload'      => array(
					'email' => 'a@b.c',
					'meta_data' => array(
						array(
							'key' => Pos_Uuid::META_KEY,
							'value' => self::REC,
						),
					),
				),
			),
			$over
		);
		if ( 'delete' === $envelope['operation'] && array_key_exists( 'payload', $over ) && null === $over['payload'] ) {
			unset( $envelope['payload'] );
		}
		return $envelope;
	}

	/** A real, editable order and its document (a paid order would refuse the line edits these forward-shape pins send). */
	private function real_order_payload(): array {
		$order = OrderHelper::create_order();
		$order->set_status( 'pending' );
		$order->save();
		$payload = ( new Order_Serializer() )->serialize_order( $order->get_id(), new WP_REST_Request() );
		return array( $order->get_id(), $payload );
	}

	private function setRestResponse( $data, int $status = 200 ): void {
		$GLOBALS['wcpos_sync_test_rest_do_request_response'] = new WP_REST_Response( $data, $status );
	}

	private function push( Fake_Mutation_Store $store, array $envOver = array() ) {
		return ( new Write_Controller( $store ) )->push( $this->request( $this->envelope( $envOver ) ) );
	}

	private function metaUuid( array $data ): ?string {
		foreach ( $data['meta_data'] ?? array() as $e ) {
			if ( Pos_Uuid::META_KEY === $e['key'] ) {
				return $e['value'];
			}
		}
		return null;
	}

	/**
	 * A meta value from a document, whether meta_data holds plain arrays (the
	 * faked wc/v3 responses) or WC_Meta_Data objects (a real re-read document).
	 */
	private function metaValue( array $data, string $key ) {
		foreach ( $data['meta_data'] ?? array() as $entry ) {
			$entry_key = is_array( $entry ) ? ( $entry['key'] ?? null ) : ( is_object( $entry ) ? $entry->key : null );
			if ( $key === $entry_key ) {
				return is_array( $entry ) ? $entry['value'] : $entry->value;
			}
		}
		return null;
	}

	private function noteContents( int $order_id ): array {
		return array_map(
			static fn( $note ) => $note->content,
			wc_get_order_notes( array( 'order_id' => $order_id ) )
		);
	}

	private function updateOrder( $order, array $payload ) {
		$store = new Fake_Mutation_Store();
		$store->resolve = $order->get_id();
		$current = ( new Order_Serializer() )->serialize_order( $order->get_id(), new WP_REST_Request() );
		return $this->push(
			$store,
			array(
				'collection'   => 'orders',
				'operation'    => 'update',
				'baseRevision' => Order_Serializer::canonical_revision( $current ),
				'payload'      => $payload,
			)
		);
	}

	private function provenance_tuple(): array {
		return array(
			'_wcpos_register' => wp_generate_uuid4(),
			'_wcpos_till' => wp_generate_uuid4(),
			'_wcpos_sale_time' => gmdate( 'Y-m-d\TH:i:s\Z', time() - 60 ),
			'_wcpos_sale_tz' => 'Europe/Madrid',
			'_wcpos_sale_counter' => '123',
			'_wcpos_session' => wp_generate_uuid4(),
			'_wcpos_app_version' => 'test',
			'_wcpos_app_build' => '456',
		);
	}

	private function provenance_payload( array $tuple ): array {
		$meta = array();
		foreach ( $tuple as $key => $value ) {
			$meta[] = array(
				'key' => $key,
				'value' => $value,
			);
		}
		return array( 'meta_data' => $meta );
	}

	private function update_provenance_order( $order, array $payload ) {
		// Keep identity resolution fake, but exercise the real missing-only audit store.
		$fake = new Fake_Mutation_Store();
		$fake->resolve = $order->get_id();
		$store = new class( $fake ) {
			private $fake;
			public function __construct( Fake_Mutation_Store $fake ) {
				$this->fake = $fake;
			}
			public function __call( $method, $arguments ) {
				return $this->fake->{$method}( ...$arguments );
			}
			public function persist_order_audit_meta( int $id, array $meta, string $created_via = '' ): void {
				( new \WCPOS\WooCommercePOS\Sync\Mutation_Store() )->persist_order_audit_meta( $id, $meta, $created_via );
			}
		};
		$current = ( new Order_Serializer() )->serialize_order( $order->get_id(), new WP_REST_Request() );
		$envelope = $this->envelope(
			array(
				'collection' => 'orders',
				'operation' => 'update',
				'baseRevision' => Order_Serializer::canonical_revision( $current ),
				'payload' => $payload,
			)
		);
		return ( new Write_Controller( $store ) )->push( $this->request( $envelope ) );
	}

	/**
	 * A line edit holds the order lock from the revision read through the write (ADR 0040 rule 6b):
	 * a lock held by a money command answers a retryable 409 with nothing written.
	 */
	public function test_line_edit_push_is_refused_409_while_another_writer_holds_the_order_lock(): void {
		// Arrange: a POS order with a line, and another owner holding its order lock.
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$order = OrderHelper::create_order();
		$order->set_created_via( 'woocommerce-pos' );
		$order->set_status( 'pos-open' );
		$order->save();
		$item_id        = array_key_first( $order->get_items() );
		$quantity       = $order->get_item( $item_id )->get_quantity();
		$payload        = array(
			'customer_note' => 'Must wait',
			'line_items'    => array(
				array(
					'id' => $item_id,
					'quantity' => $quantity + 2,
				),
			),
		);
		$store          = new Fake_Mutation_Store();
		$store->resolve = $order->get_id();
		$push           = function () use ( $store, $order, $payload ) {
			$current  = ( new Order_Serializer() )->serialize_order( $order->get_id(), new WP_REST_Request() );
			$envelope = $this->envelope(
				array(
					'collection' => 'orders',
					'operation' => 'update',
					'baseRevision' => Order_Serializer::canonical_revision( $current ),
					'payload' => $payload,
				)
			);
			return ( new Write_Controller( $store ) )->push( $this->request( $envelope ) );
		};
		$lock = new \WCPOS\WooCommercePOS\Payments\Contract\Order_Lock();
		$this->assertTrue( $lock->acquire( $order->get_id() ) );

		// Act.
		try {
			$refused = $push();
		} finally {
			$lock->release( $order->get_id() );
		}

		// Assert: refused before anything was written, the reservation released for a retry.
		$this->assertInstanceOf( WP_Error::class, $refused );
		$this->assertSame( 'woo_rxdb_sync_record_locked', $refused->get_error_code() );
		$this->assertSame( 409, $refused->get_error_data()['status'] );
		$this->assertSame( '', wc_get_order( $order->get_id() )->get_customer_note() );
		$this->assertSame( $quantity, wc_get_order( $order->get_id() )->get_item( $item_id )->get_quantity() );
		$this->assertNull( $store->lookup( 'orders', self::MID ) );

		// Act: the same push once the lock is free.
		$retried = $push();

		// Assert.
		$this->assertNotInstanceOf( WP_Error::class, $retried );
		$this->assertLessThan( 300, $retried->get_status() );
		$this->assertSame( 'Must wait', wc_get_order( $order->get_id() )->get_customer_note() );
		$this->assertSame( $quantity + 2, wc_get_order( $order->get_id() )->get_item( $item_id )->get_quantity() );
	}

	/** A push that moves no money (a note) is not held up by a money command on the order. */
	public function test_note_only_push_proceeds_while_the_order_lock_is_held(): void {
		// Arrange.
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$order = OrderHelper::create_order();
		$order->set_created_via( 'woocommerce-pos' );
		$order->set_status( 'pos-open' );
		$order->save();
		$store          = new Fake_Mutation_Store();
		$store->resolve = $order->get_id();
		$current        = ( new Order_Serializer() )->serialize_order( $order->get_id(), new WP_REST_Request() );
		$envelope       = $this->envelope(
			array(
				'collection' => 'orders',
				'operation' => 'update',
				'baseRevision' => Order_Serializer::canonical_revision( $current ),
				'payload' => array( 'customer_note' => 'Goes through' ),
			)
		);
		$lock           = new \WCPOS\WooCommercePOS\Payments\Contract\Order_Lock();
		$this->assertTrue( $lock->acquire( $order->get_id() ) );

		// Act.
		try {
			$result = ( new Write_Controller( $store ) )->push( $this->request( $envelope ) );
		} finally {
			$lock->release( $order->get_id() );
		}

		// Assert.
		$this->assertNotInstanceOf( WP_Error::class, $result );
		$this->assertLessThan( 300, $result->get_status() );
		$this->assertSame( 'Goes through', wc_get_order( $order->get_id() )->get_customer_note() );
	}

	/**
	 * An address push waits for the order lock too: wc/v3 recalculates the totals whenever
	 * billing or shipping is sent, so an address change can move tax and total (ADR 0040 rule 6b).
	 */
	public function test_address_only_push_waits_for_the_order_lock(): void {
		// Arrange: a POS order, and another owner holding its order lock.
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$order = OrderHelper::create_order();
		$order->set_created_via( 'woocommerce-pos' );
		$order->set_status( 'pos-open' );
		$order->save();
		$city           = $order->get_billing_city();
		$store          = new Fake_Mutation_Store();
		$store->resolve = $order->get_id();
		$push           = function () use ( $store, $order ) {
			$current  = ( new Order_Serializer() )->serialize_order( $order->get_id(), new WP_REST_Request() );
			$envelope = $this->envelope(
				array(
					'collection'   => 'orders',
					'operation'    => 'update',
					'baseRevision' => Order_Serializer::canonical_revision( $current ),
					'payload'      => array( 'billing' => array( 'city' => 'Elsewhere' ) ),
				)
			);
			return ( new Write_Controller( $store ) )->push( $this->request( $envelope ) );
		};
		$lock = new \WCPOS\WooCommercePOS\Payments\Contract\Order_Lock();
		$this->assertTrue( $lock->acquire( $order->get_id() ) );

		// Act.
		try {
			$refused = $push();
		} finally {
			$lock->release( $order->get_id() );
		}

		// Assert: refused before anything was written.
		$this->assertInstanceOf( WP_Error::class, $refused );
		$this->assertSame( 'woo_rxdb_sync_record_locked', $refused->get_error_code() );
		$this->assertSame( 409, $refused->get_error_data()['status'] );
		$this->assertSame( $city, wc_get_order( $order->get_id() )->get_billing_city() );

		// Act: the same push once the lock is free.
		$retried = $push();

		// Assert.
		$this->assertNotInstanceOf( WP_Error::class, $retried );
		$this->assertLessThan( 300, $retried->get_status() );
		$this->assertSame( 'Elsewhere', wc_get_order( $order->get_id() )->get_billing_city() );
	}

	public function test_create_full_provenance_tuple_is_stored_with_received_time(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$tuple = $this->provenance_tuple();
		$before = time();
		$result = $this->push(
			new Fake_Mutation_Store(),
			array(
				'collection' => 'orders',
				'payload' => $this->provenance_payload( $tuple ),
			)
		);
		$this->assertSame( 201, $result->get_status() );
		$order = wc_get_order( (int) $result->get_data()['document']['id'] );
		foreach ( $tuple as $key => $value ) {
			$this->assertSame( $value, $order->get_meta( $key ), $key );
		}
		$this->assertGreaterThanOrEqual( $before, strtotime( $order->get_meta( '_wcpos_sale_received_gmt' ) ) );
		$this->assertLessThanOrEqual( time(), strtotime( $order->get_meta( '_wcpos_sale_received_gmt' ) ) );
	}

	/**
	 * An unpaid sale with no provenance yet takes the till's tuple and a receipt time from the push.
	 * Under ADR 0040 the push carries no money, so the sale completes later through a money command
	 * against an order whose provenance is already stored; a `set_paid` in the push completes nothing.
	 */
	public function test_update_unpaid_sale_fills_missing_provenance_and_completes_nothing(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$order = OrderHelper::create_order();
		$order->set_created_via( 'woocommerce-pos' );
		$order->set_status( 'pending' );
		$order->calculate_totals( false );
		$order->save();
		$tuple     = $this->provenance_tuple();
		$completed = 0;
		$recorder  = static function () use ( &$completed ) {
			++$completed;
		};
		add_action( 'woocommerce_payment_complete', $recorder, 5 );
		try {
			$result = $this->update_provenance_order(
				$order,
				array_merge(
					$this->provenance_payload( $tuple ),
					array(
						'set_paid' => true,
						'payment_method' => 'pos_cash',
					)
				)
			);
		} finally {
			remove_action( 'woocommerce_payment_complete', $recorder, 5 );
		}
		$this->assertSame( 200, $result->get_status() );
		$order = wc_get_order( $order->get_id() );
		foreach ( $tuple as $key => $value ) {
			$this->assertSame( $value, $order->get_meta( $key ), $key );
		}
		$this->assertNotEmpty( $order->get_meta( '_wcpos_sale_received_gmt' ) );
		$this->assertSame( 0, $completed );
		$this->assertSame( 'pending', $order->get_status() );
	}

	public function test_update_changed_provenance_is_refused_with_one_note(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$order = OrderHelper::create_order();
		$tuple = $this->provenance_tuple();
		foreach ( $tuple as $key => $value ) {
			$order->update_meta_data( $key, $value );
		}
		$order->update_meta_data( '_wcpos_sale_received_gmt', '2026-01-01T00:00:00Z' );
		$order->set_created_via( 'woocommerce-pos' );
		$order->set_status( 'completed' );
		$order->save();
		$this->assertFalse( $order->needs_payment(), 'fixture must be a paid order' );
		$result = $this->update_provenance_order(
			$order,
			$this->provenance_payload(
				array(
					'_wcpos_register' => wp_generate_uuid4(),
					'_wcpos_till' => wp_generate_uuid4(),
					'_wcpos_sale_counter' => '124',
				)
			)
		);
		$this->assertSame( 200, $result->get_status() );
		$order = wc_get_order( $order->get_id() );
		$this->assertSame( $tuple['_wcpos_register'], $order->get_meta( '_wcpos_register' ) );
		$this->assertSame( $tuple['_wcpos_till'], $order->get_meta( '_wcpos_till' ) );
		$this->assertSame( '123', $order->get_meta( '_wcpos_sale_counter' ) );
		$this->assertSame( '2026-01-01T00:00:00Z', $order->get_meta( '_wcpos_sale_received_gmt' ) );
		$notes = array_values( array_filter( $this->noteContents( $order->get_id() ), static fn( $note ) => false !== strpos( $note, 'POS provenance keys cannot be changed after the sale:' ) ) );
		$this->assertCount( 1, $notes );
		$this->assertStringContainsString( '_wcpos_register', $notes[0] );
		$this->assertStringContainsString( '_wcpos_till', $notes[0] );
		$this->assertStringContainsString( '_wcpos_sale_counter', $notes[0] );
	}

	public function test_update_unpaid_order_restamps_provenance_and_received_time(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$order = OrderHelper::create_order();
		$tuple = $this->provenance_tuple();
		foreach ( $tuple as $key => $value ) {
			$order->update_meta_data( $key, $value );
		}
		$order->update_meta_data( '_wcpos_sale_received_gmt', '2026-01-01T00:00:00Z' );
		$order->set_created_via( 'woocommerce-pos' );
		$order->set_status( 'pending' );
		$order->calculate_totals( false );
		$order->save();
		$this->assertTrue( wc_get_order( $order->get_id() )->needs_payment(), 'fixture must still need payment' );
		$register = wp_generate_uuid4();
		$result   = $this->update_provenance_order(
			$order,
			$this->provenance_payload(
				array(
					'_wcpos_register' => $register,
					'_wcpos_sale_counter' => '124',
				)
			)
		);
		$this->assertSame( 200, $result->get_status() );
		$order = wc_get_order( $order->get_id() );
		$this->assertSame( $register, $order->get_meta( '_wcpos_register' ) );
		$this->assertSame( '124', $order->get_meta( '_wcpos_sale_counter' ) );
		$this->assertNotSame( '2026-01-01T00:00:00Z', $order->get_meta( '_wcpos_sale_received_gmt' ) );
		$this->assertSame( array(), array_values( array_filter( $this->noteContents( $order->get_id() ), static fn( $note ) => false !== strpos( $note, 'POS provenance keys cannot be changed' ) ) ) );
	}

	public function test_update_open_order_empty_register_clears_meta(): void {
		// Arrange.
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$order = OrderHelper::create_order();
		$order->set_created_via( 'woocommerce-pos' );
		$order->set_status( 'pos-open' );
		$order->update_meta_data( '_wcpos_register', wp_generate_uuid4() );
		$order->calculate_totals( false );
		$order->save();
		$this->assertTrue( wc_get_order( $order->get_id() )->needs_payment() );
		$notes = $this->noteContents( $order->get_id() );

		// Act.
		$result = $this->update_provenance_order( $order, $this->provenance_payload( array( '_wcpos_register' => '' ) ) );

		// Assert: removing the clear branch must leave the stored register and fail here.
		$this->assertSame( 200, $result->get_status() );
		$order = wc_get_order( $order->get_id() );
		$this->assertFalse( $order->meta_exists( '_wcpos_register' ) );
		$this->assertSame( $notes, $this->noteContents( $order->get_id() ) );
	}

	public function test_update_paid_order_empty_register_keeps_meta(): void {
		// Arrange.
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$order = OrderHelper::create_order();
		$register = wp_generate_uuid4();
		$order->set_created_via( 'woocommerce-pos' );
		$order->set_status( 'completed' );
		$order->update_meta_data( '_wcpos_register', $register );
		$order->save();
		$this->assertFalse( wc_get_order( $order->get_id() )->needs_payment() );
		$notes = $this->noteContents( $order->get_id() );

		// Act.
		$result = $this->update_provenance_order( $order, $this->provenance_payload( array( '_wcpos_register' => '' ) ) );

		// Assert.
		$this->assertSame( 200, $result->get_status() );
		$order = wc_get_order( $order->get_id() );
		$this->assertSame( $register, $order->get_meta( '_wcpos_register' ) );
		$this->assertSame( $notes, $this->noteContents( $order->get_id() ) );
	}

	public function test_create_loose_sale_time_shapes_are_dropped(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		foreach ( array( '2026-6-1 12:00+02:00', 'tomorrow +00:00', '2026-06-01T12:00:00', '2026-02-30T12:00:00+02:00' ) as $shape ) {
			$result = $this->push(
				new Fake_Mutation_Store(),
				array(
					'collection' => 'orders',
					'payload' => $this->provenance_payload( array( '_wcpos_sale_time' => $shape ) ),
				)
			);
			$this->assertSame( 201, $result->get_status() );
			$order = wc_get_order( (int) $result->get_data()['document']['id'] );
			$this->assertSame( '', $order->get_meta( '_wcpos_sale_time' ), $shape );
		}
	}

	public function test_update_paid_order_never_gains_a_missing_provenance_key(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$order = OrderHelper::create_order();
		$order->set_created_via( 'woocommerce-pos' );
		$order->set_status( 'completed' );
		$order->save();
		$this->assertFalse( $order->needs_payment() );
		$result = $this->update_provenance_order( $order, $this->provenance_payload( array( '_wcpos_sale_counter' => '9' ) ) );
		$this->assertSame( 200, $result->get_status() );
		$order = wc_get_order( $order->get_id() );
		$this->assertSame( '', $order->get_meta( '_wcpos_sale_counter' ) );
		$this->assertSame( '', $order->get_meta( '_wcpos_sale_received_gmt' ) );
	}

	public function test_payment_completing_between_pre_read_and_write_refuses_provenance_with_a_note(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$order = OrderHelper::create_order();
		$order->set_created_via( 'woocommerce-pos' );
		$order->set_status( 'pending' );
		$order->calculate_totals( false );
		$order->save();
		$this->assertTrue( wc_get_order( $order->get_id() )->needs_payment() );
		// Simulate a gateway completing the order after the writer's pre-read.
		$race = static function ( $incoming ) use ( $order ) {
			if ( $incoming instanceof \WC_Order && $incoming->get_id() === $order->get_id() ) {
				$incoming->set_status( 'completed' );
			}
			return $incoming;
		};
		add_filter( 'woocommerce_rest_pre_insert_shop_order_object', $race, 5 );
		try {
			$result = $this->update_provenance_order(
				$order,
				$this->provenance_payload(
					array(
						'_wcpos_sale_counter' => '77',
						'_wcpos_register' => wp_generate_uuid4(),
					)
				)
			);
		} finally {
			remove_filter( 'woocommerce_rest_pre_insert_shop_order_object', $race, 5 );
		}
		$this->assertSame( 200, $result->get_status() );
		$order = wc_get_order( $order->get_id() );
		$this->assertSame( '', $order->get_meta( '_wcpos_sale_counter' ) );
		$this->assertSame( '', $order->get_meta( '_wcpos_sale_received_gmt' ) );
		$notes = array_values( array_filter( $this->noteContents( $order->get_id() ), static fn( $note ) => false !== strpos( $note, 'POS provenance keys cannot be changed after the sale:' ) ) );
		$this->assertCount( 1, $notes );
		$this->assertStringContainsString( '_wcpos_sale_counter', $notes[0] );
	}

	public function test_create_far_future_sale_time_is_kept(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$tuple  = array( '_wcpos_sale_time' => '2031-06-01T12:00:00+02:00' );
		$result = $this->push(
			new Fake_Mutation_Store(),
			array(
				'collection' => 'orders',
				'payload' => $this->provenance_payload( $tuple ),
			)
		);
		$this->assertSame( 201, $result->get_status() );
		$order = wc_get_order( (int) $result->get_data()['document']['id'] );
		$this->assertSame( '2031-06-01T12:00:00+02:00', $order->get_meta( '_wcpos_sale_time' ) );
		$this->assertNotSame( '', $order->get_meta( '_wcpos_sale_received_gmt' ) );
	}

	public function test_create_invalid_provenance_is_silently_dropped(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$tuple = array(
			'_wcpos_register' => 'bad',
			'_wcpos_till' => 'bad',
			'_wcpos_session' => 'bad',
			'_wcpos_sale_time' => '2026-01-01T12:00:00',
			'_wcpos_sale_tz' => 'Not/AZone',
			'_wcpos_sale_counter' => '0',
		);
		$result = $this->push(
			new Fake_Mutation_Store(),
			array(
				'collection' => 'orders',
				'payload' => $this->provenance_payload( $tuple ),
			)
		);
		$this->assertSame( 201, $result->get_status() );
		$order = wc_get_order( (int) $result->get_data()['document']['id'] );
		foreach ( $tuple as $key => $value ) {
			$this->assertSame( '', $order->get_meta( $key ), $key );
		}
		$this->assertSame( '', $order->get_meta( '_wcpos_sale_received_gmt' ) );
	}

	public function test_unknown_collection_is_rejected_400_without_reserving(): void {
		$store = new Fake_Mutation_Store();
		$result = $this->push( $store, array( 'collection' => 'nonsense' ) );
		$this->assertSame( 'woo_rxdb_sync_unknown_collection', $result->get_error_code() );
		$this->assertSame( array(), $store->reserved );
	}

	public function test_validate_rejects_bad_envelope_before_reserving(): void {
		$store = new Fake_Mutation_Store();
		$c     = new Write_Controller( $store );
		$this->assertSame( 'woo_rxdb_sync_bad_mutation_id', $c->push( $this->request( $this->envelope( array( 'mutationId' => 'nope' ) ) ) )->get_error_code() );
		$this->assertSame( 'woo_rxdb_sync_bad_operation', $c->push( $this->request( $this->envelope( array( 'operation' => 'frob' ) ) ) )->get_error_code() );
		$this->assertSame( 'woo_rxdb_sync_bad_record_id', $c->push( $this->request( $this->envelope( array( 'recordId' => 'nope' ) ) ) )->get_error_code() );
		$this->assertSame( 'woo_rxdb_sync_bad_payload', $c->push( $this->request( $this->envelope( array( 'payload' => 'not-an-array' ) ) ) )->get_error_code() );
		$bad = $this->envelope(
			array(
				'payload' => array(
					'meta_data' => array(
						array(
							'key' => Pos_Uuid::META_KEY,
							'value' => '00000000-0000-4000-8000-000000000099',
						),
					),
				),
			)
		);
		$this->assertSame( 'woo_rxdb_sync_identity_conflict', $c->push( $this->request( $bad ) )->get_error_code() );
		$this->assertSame( array(), $store->reserved ); // nothing reserved for an invalid envelope
	}

	public function test_create_reserves_forwards_persists_uuid_and_finalizes(): void {
		$store = new Fake_Mutation_Store(); // resolve=0, reserve wins
		$this->setRestResponse(
			array(
				'id' => 4242,
				'email' => 'a@b.c',
			),
			201
		); // wc/v3 dropped the protected uuid
		$result = $this->push( $store );
		$this->assertSame( 201, $result->get_status() );
		$this->assertSame( 4242, $result->get_data()['document']['id'] );
		$this->assertSame( self::REC, $this->metaUuid( $result->get_data()['document'] ) ); // uuid reflected in the document
		$this->assertStringStartsWith( 'sha256:', $result->get_data()['currentRevision'] ); // revision for the next update's baseRevision
		$this->assertSame( array( self::MID ), $store->reserved );
		$this->assertSame( array( self::MID => 4242 ), $store->finalized );
		$this->assertSame( array(), $store->released );
		$this->assertSame(
			array(
				array(
					'id_type' => 'user',
					'id' => 4242,
					'uuid' => self::REC,
				),
			),
			$store->persisted
		);
		$this->assertCount( 2, $GLOBALS['wcpos_sync_test_rest_do_request_calls'] ); // POST plus coherent GET ack
	}

	/** Cashier catalog writes follow the shipped role capabilities without widening deletes. */
	public function test_cashier_push_requires_real_catalog_capabilities(): void {
		$admin_id   = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$cashier_id = self::factory()->user->create( array( 'role' => 'cashier' ) );
		wp_set_current_user( $cashier_id );
		$this->setRestResponse( array( 'id' => 4242 ), 201 );

		$this->push(
			new Fake_Mutation_Store(),
			array(
				'collection' => 'products',
				'payload'    => array( 'name' => 'Cashier product' ),
			)
		);

		// Decision amended 2026-08-07: create/edit are default cashier grants;
		// delete remains a merchant opt-in through POS Access settings.
		foreach (
			array(
				'products'   => 'product',
				'variations' => 'product_variation',
				'coupons'    => 'shop_coupon',
			) as $collection => $post_type
		) {
			$record_id = $this->catalogRecord( $collection, $admin_id );
			$this->assertTrue( wc_rest_check_post_permissions( $post_type, 'create' ), $post_type . ':create' );
			$this->assertTrue( wc_rest_check_post_permissions( $post_type, 'edit', $record_id ), $post_type . ':edit' );
			$this->assertFalse( wc_rest_check_post_permissions( $post_type, 'delete', $record_id ), $post_type . ':delete' );
		}
		// Orders re-map through the caps the cashier role actually holds (the HPOS
		// placehold post type breaks WC's own mapping): cashier has publish/edit/
		// read_private but NOT delete_shop_orders, so delete stays denied.
		$this->assertTrue( $GLOBALS['wcpos_sync_test_wc_permissions']['shop_order']['create'] );
		$this->assertFalse( $GLOBALS['wcpos_sync_test_wc_permissions']['shop_order']['edit'] ); // edit requires an object id
		$this->assertTrue( $GLOBALS['wcpos_sync_test_wc_permissions']['shop_order']['read'] );
		$this->assertFalse( $GLOBALS['wcpos_sync_test_wc_permissions']['shop_order']['delete'] );
		$this->assertFalse( apply_filters( 'woocommerce_rest_check_permissions', false, 'create', 0, 'product' ) );
	}

	public function test_cashier_customer_create_and_edit_permissions_use_existing_user_capabilities(): void {
		$cashier_id  = self::factory()->user->create( array( 'role' => 'cashier' ) );
		$customer_id = self::factory()->user->create( array( 'role' => 'customer' ) );
		wp_set_current_user( $cashier_id );

		$this->assertTrue( wc_rest_check_user_permissions( 'create' ) );
		$this->assertTrue( wc_rest_check_user_permissions( 'edit', $customer_id ) );
	}

	/** @dataProvider deniedCatalogMutationPreconditions */
	public function test_catalog_permissions_precede_mutation_preconditions( string $collection, string $post_type, string $operation, ?string $base_revision ): void {
		$cashier_id = self::factory()->user->create( array( 'role' => 'cashier' ) );
		$post_id    = self::factory()->post->create(
			array(
				'post_type'   => $post_type,
				'post_status' => 'publish',
			)
		);
		$store      = new Fake_Mutation_Store();
		$store->resolve = $post_id;
		wp_set_current_user( $cashier_id );

		$result = $this->push(
			$store,
			array(
				'collection'   => $collection,
				'operation'    => $operation,
				'baseRevision' => $base_revision,
				'payload'      => 'delete' === $operation ? null : array( 'name' => 'Denied update' ),
			)
		);

		$this->assertWPError( $result );
		$this->assertSame( 'woocommerce_rest_cannot_delete', $result->get_error_code() );
		$this->assertSame( 403, $result->get_error_data()['status'] );
		$this->assertSame( array( self::MID ), $store->released );
		$this->assertEmpty( $GLOBALS['wcpos_sync_test_rest_do_request_calls'] ?? array() );
	}

	public static function deniedCatalogMutationPreconditions(): array {
		$cases = array();

		foreach (
			array(
				'products'   => 'product',
				'variations' => 'product_variation',
				'coupons'    => 'shop_coupon',
			) as $collection => $post_type
		) {
			$cases[ "$collection delete without revision" ] = array( $collection, $post_type, 'delete', null );
			$cases[ "$collection delete with stale revision" ] = array( $collection, $post_type, 'delete', 'sha256:stale' );
		}

		return $cases;
	}

	/** @dataProvider grantedCatalogMutations */
	public function test_stock_cashier_catalog_update_conflicts_then_succeeds( string $collection, string $post_type ): void {
		$admin_id   = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$cashier_id = self::factory()->user->create( array( 'role' => 'cashier' ) );
		$record_id  = $this->catalogRecord( $collection, $admin_id );
		wp_set_current_user( $cashier_id );

		$this->assertTrue( wc_rest_check_post_permissions( $post_type, 'edit', $record_id ) );
		$revision = $this->assertPushConflicted( $this->pushCatalog( $collection, $record_id, 'update', 'sha256:stale' ), 'stale update' );
		$updated  = $this->pushCatalog( $collection, $record_id, 'update', $revision, array( 'description' => 'Updated by stock cashier' ) );
		$this->assertPushSucceeded( $updated, 'update' );
		$this->assertSame( 'Updated by stock cashier', $this->catalogDescription( $collection, $record_id ) );
	}

	/** @dataProvider grantedCatalogMutations */
	public function test_stock_cashier_catalog_delete_push_is_denied( string $collection, string $post_type ): void {
		$admin_id   = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$cashier_id = self::factory()->user->create( array( 'role' => 'cashier' ) );
		$record_id  = $this->catalogRecord( $collection, $admin_id );
		wp_set_current_user( $cashier_id );

		$result = $this->pushCatalog( $collection, $record_id, 'delete', 'sha256:stale' );
		$this->assertWPError( $result, $post_type );
		$this->assertSame( 'woocommerce_rest_cannot_delete', $result->get_error_code(), $post_type );
		$this->assertSame( 403, $result->get_error_data()['status'], $post_type );
	}

	public function test_access_settings_revoke_denies_stock_cashier_product_update(): void {
		$edit_capabilities = array( 'publish_products', 'edit_product', 'edit_products', 'edit_published_products', 'edit_others_products' );
		$admin_id          = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$cashier_id        = self::factory()->user->create( array( 'role' => 'cashier' ) );
		$record_id         = $this->catalogRecord( 'products', $admin_id );

		try {
			wp_set_current_user( $admin_id );
			$result = ( new Access_Section() )->write(
				array(
					'cashier' => array(
						'capabilities' => array( 'wc' => array_fill_keys( $edit_capabilities, false ) ),
					),
				)
			);
			$this->assertNotWPError( $result );

			wp_set_current_user( $cashier_id );
			$denied = $this->pushCatalog( 'products', $record_id, 'update', 'sha256:stale' );
			$this->assertWPError( $denied );
			$this->assertSame( 'woocommerce_rest_cannot_edit', $denied->get_error_code() );
			$this->assertSame( 403, $denied->get_error_data()['status'] );
		} finally {
			$role = get_role( 'cashier' );
			foreach ( $edit_capabilities as $capability ) {
				$role->add_cap( $capability );
			}
		}
	}

	/**
	 * The documented opt-in path (#1514 / PR #1501 review P1): a cashier-tier role
	 * that a merchant grants catalog write access to THROUGH POS ACCESS SETTINGS
	 * can update and delete catalog records over v2 push — including records
	 * another user authored, which is the normal case for a POS cashier.
	 *
	 * This pins the settings screen's capability list as SUFFICIENT for the
	 * `wc_rest_check_post_permissions()` gate the controller applies. It grants
	 * exactly what the settings screen offers (every `wc` capability the section
	 * exposes for the role) and nothing else, so a missing primitive capability
	 * fails here rather than only in production.
	 *
	 * @dataProvider grantedCatalogMutations
	 *
	 * @param string $collection The push collection.
	 * @param string $post_type  The WordPress post type behind it.
	 */
	public function test_access_settings_grant_authorizes_catalog_mutations( string $collection, string $post_type ): void {
		// Arrange: an administrator owns the record; a minimal cashier-tier test role
		// starts without catalog mutation capabilities.
		$admin_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$this->addCatalogTestRole();
		$cashier_id = self::factory()->user->create( array( 'role' => self::ROLE ) );
		$record_id  = $this->catalogRecord( $collection, $admin_id );

		// The deny side: without the grant, the gate refuses edit AND delete.
		wp_set_current_user( $cashier_id );
		$this->assertFalse( wc_rest_check_post_permissions( $post_type, 'edit', $record_id ), 'edit denied before grant' );
		$this->assertFalse( wc_rest_check_post_permissions( $post_type, 'delete', $record_id ), 'delete denied before grant' );

		// Act 1: the merchant opts the role into catalog writes through Access settings.
		wp_set_current_user( $admin_id );
		$this->grantEveryAccessSettingsWcCapability( self::ROLE );
		wp_set_current_user( $cashier_id );

		$this->assertTrue( wc_rest_check_post_permissions( $post_type, 'edit', $record_id ), 'edit allowed after grant' );
		$this->assertTrue( wc_rest_check_post_permissions( $post_type, 'delete', $record_id ), 'delete allowed after grant' );

		// Act 2: a real v2 push update. A deliberately stale precondition proves the
		// permission gate is passed (409, not 403) and hands back the canonical
		// revision to replay the write with.
		$conflict = $this->pushCatalog( $collection, $record_id, 'update', 'sha256:stale' );
		$revision = $this->assertPushConflicted( $conflict, 'stale update' );

		$updated = $this->pushCatalog( $collection, $record_id, 'update', $revision, array( 'description' => 'Granted through Access settings' ) );
		$this->assertPushSucceeded( $updated, 'update' );
		$this->assertSame( 'Granted through Access settings', $this->catalogDescription( $collection, $record_id ) );

		// Act 3: a real v2 push delete of the same other-authored record.
		$conflict = $this->pushCatalog( $collection, $record_id, 'delete', 'sha256:stale' );
		$revision = $this->assertPushConflicted( $conflict, 'stale delete' );

		$deleted = $this->pushCatalog( $collection, $record_id, 'delete', $revision );
		$this->assertPushSucceeded( $deleted, 'delete' );
		// The grant is what let the delete through. Without `force` a product or coupon lands in
		// the trash (#1741); a variation cannot be trashed, so its delete is permanent.
		if ( 'product_variation' === $post_type ) {
			$this->assertNull( get_post( $record_id ), 'variation delete is permanent' );
		} else {
			$this->assertSame( 'trash', get_post_status( $record_id ) );
		}
	}

	public static function grantedCatalogMutations(): array {
		return array(
			'products'   => array( 'products', 'product' ),
			'variations' => array( 'variations', 'product_variation' ),
			'coupons'    => array( 'coupons', 'shop_coupon' ),
		);
	}

	/**
	 * A throwaway cashier-tier role, so granting delete capabilities cannot bleed
	 * into the tests that assert the shipped `cashier` role keeps deletes denied.
	 */
	private function addCatalogTestRole(): void {
		remove_role( self::ROLE );
		add_role(
			self::ROLE,
			'POS Access Test Cashier',
			array(
				'read'                      => true,
				'access_woocommerce_pos'    => true,
				'read_private_products'     => true,
				'read_private_shop_coupons' => true,
			)
		);
		$this->catalogTestRoleAdded = true;
	}

	/**
	 * Grant every capability the Access settings screen exposes in its `wc` group —
	 * the whole of what a merchant can tick — and nothing beyond it.
	 */
	private function grantEveryAccessSettingsWcCapability( string $role ): void {
		$section = new Access_Section();
		$view    = $section->read();
		$section->write(
			array(
				$role => array(
					'capabilities' => array(
						'wc' => array_fill_keys( array_keys( $view[ $role ]['capabilities']['wc'] ), true ),
					),
				),
			)
		);
	}

	/** A published catalog record authored by $author_id. */
	private function catalogRecord( string $collection, int $author_id ): int {
		switch ( $collection ) {
			case 'variations':
				$parent = ProductHelper::create_variation_product();
				$children = $parent->get_children();
				$id = (int) $children[0];
				wp_update_post(
					array(
						'ID' => $parent->get_id(),
						'post_author' => $author_id,
					)
				);
				break;
			case 'coupons':
				$id = (int) CouponHelper::create_coupon( 'pos-access-' . wp_generate_password( 6, false ) )->get_id();
				break;
			default:
				$id = (int) ProductHelper::create_simple_product()->get_id();
				break;
		}
		wp_update_post(
			array(
				'ID' => $id,
				'post_author' => $author_id,
			)
		);
		return $id;
	}

	/** One v2 push against a catalog record, each on its own reservation store. */
	private function pushCatalog( string $collection, int $record_id, string $operation, ?string $base_revision, ?array $payload = null ) {
		$store = new Fake_Mutation_Store();
		$store->resolve = $record_id;
		return $this->push(
			$store,
			array(
				'collection'   => $collection,
				'operation'    => $operation,
				'baseRevision' => $base_revision,
				'payload'      => 'delete' === $operation ? null : ( $payload ?? array( 'description' => 'Denied update' ) ),
			)
		);
	}

	/** The push reached the CAS stage (so the permission gate passed) — returns the canonical revision. */
	private function assertPushConflicted( $result, string $context ): string {
		$this->assertNotWPError( $result, $context );
		$this->assertInstanceOf( WP_REST_Response::class, $result, $context );
		$this->assertSame( 409, $result->get_status(), $context . ': ' . wp_json_encode( $result->get_data() ) );
		return (string) $result->get_data()['currentRevision'];
	}

	/** The push was applied through wc/v3. */
	private function assertPushSucceeded( $result, string $context ): void {
		$this->assertNotWPError( $result, $context );
		$this->assertInstanceOf( WP_REST_Response::class, $result, $context );
		$this->assertLessThan( 300, $result->get_status(), $context . ': ' . wp_json_encode( $result->get_data() ) );
	}

	/** The description the wc/v3 write should have landed on the record. */
	private function catalogDescription( string $collection, int $record_id ): string {
		if ( 'coupons' === $collection ) {
			return ( new \WC_Coupon( $record_id ) )->get_description();
		}
		$product = wc_get_product( $record_id );
		return $product ? (string) $product->get_description() : '';
	}

	/**
	 * The shop_order re-map grants nothing beyond the user's own role caps: a user
	 * without any shop_orders capabilities keeps every order context denied.
	 */
	public function test_capless_push_scoped_inner_permissions_deny_order_mutations(): void {
		$user_id = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		wp_set_current_user( $user_id );
		$this->setRestResponse( array( 'id' => 4242 ), 201 );

		$this->push(
			new Fake_Mutation_Store(),
			array(
				'collection' => 'products',
				'payload'    => array( 'name' => 'Capless product' ),
			)
		);

		foreach ( array( 'read', 'create', 'edit', 'delete' ) as $context ) {
			$this->assertFalse( $GLOBALS['wcpos_sync_test_wc_permissions']['shop_order'][ $context ], 'shop_order:' . $context );
		}
	}

	/**
	 * POS-legit values the stock wc/v3 order schema rejects are dropped from the
	 * forwarded body (v1 relaxed the schema itself — see V1\Orders_Controller
	 * wcpos_get_item_schema): a blank billing.email (walk-in sale, fails the email
	 * format check) and line_items[].parent_name null (WC recomputes it). A raw
	 * forward would 400 the CREATE and strand the record client-side forever.
	 *
	 * @dataProvider wcRejectedCreateBillingEmails
	 */
	public function test_order_forward_drops_wc_rejected_pos_values( $billing_email ): void {
		$this->allowCustomLines(); // product 55 does not exist, so the guard sees a custom line.
		$store = new Fake_Mutation_Store();
		$store->resolveResults = array( 0, 901 );
		$GLOBALS['wcpos_sync_test_rest_do_request_queue'] = array(
			new WP_REST_Response( array( 'id' => 901 ), 201 ),
			new WP_REST_Response( array( 'id' => 901 ), 200 ),
		);

		$result = $this->push(
			$store,
			array(
				'collection' => 'orders',
				'payload'    => array(
					'billing'    => array(
						'first_name' => 'Walk-in',
						'last_name'  => 'Customer',
						'email'      => $billing_email,
					),
					'line_items' => array(
						array(
							'product_id'  => 55,
							'name'        => 'Simple product',
							'quantity'    => 1,
							'parent_name' => null,
						),
					),
					'meta_data'  => array(
						array(
							'key' => Pos_Uuid::META_KEY,
							'value' => self::REC,
						),
					),
				),
			)
		);

		$this->assertSame( 201, $result->get_status() );
		$forwarded = $GLOBALS['wcpos_sync_test_rest_do_request_calls'][0]->get_body_params();
		$this->assertArrayNotHasKey( 'email', $forwarded['billing'] );
		$this->assertSame( 'Walk-in', $forwarded['billing']['first_name'] );
		$this->assertSame( 'Customer', $forwarded['billing']['last_name'] );
		$this->assertArrayNotHasKey( 'parent_name', $forwarded['line_items'][0] );
		$this->assertSame( 55, $forwarded['line_items'][0]['product_id'] ); // rest of the line intact
	}

	public static function wcRejectedCreateBillingEmails(): array {
		return array(
			'empty string' => array( '' ),
			'null'         => array( null ),
		);
	}

	/**
	 * UPDATE keeps the strict-schema workaround while applying an explicit email clear.
	 */
	public function test_order_update_forward_drops_empty_email_but_keeps_real_values(): void {
		$this->allowCustomLines(); // product 66 does not exist, so the guard sees a custom line.
		list( $order_id, $bare ) = $this->real_order_payload();
		$order = wc_get_order( $order_id );
		$order->set_billing_email( 'stale@example.test' );
		$order->save();
		$bare = ( new Order_Serializer() )->serialize_order( $order_id, new WP_REST_Request() );
		$cleared = $bare;
		$cleared['billing']['email'] = '';
		$store = new Fake_Mutation_Store();
		$store->resolve = $order_id;
		$revision = Order_Serializer::canonical_revision( $bare );
		$GLOBALS['wcpos_sync_test_rest_do_request_queue'] = array(
			new WP_REST_Response( $bare, 200 ),
			new WP_REST_Response( $bare, 200 ),
			new WP_REST_Response( $cleared, 200 ),
		);

		$result = $this->push(
			$store,
			array(
				'operation'    => 'update',
				'collection'   => 'orders',
				'baseRevision' => $revision,
				'payload'      => array(
					'billing'    => array(
						'first_name' => 'Kept',
						'email'      => '',
					),
					'line_items' => array(
						array(
							'product_id'  => 66,
							'name'        => 'Line kept',
							'quantity'    => 2,
							'parent_name' => 'Variable parent', // non-null → preserved
						),
					),
					'meta_data'  => array(
						array(
							'key' => Pos_Uuid::META_KEY,
							'value' => self::REC,
						),
					),
				),
			)
		);

		$puts = array_values(
			array_filter(
				$GLOBALS['wcpos_sync_test_rest_do_request_calls'],
				static fn( WP_REST_Request $r ) => 'PUT' === $r->get_method()
			)
		);
		$this->assertNotEmpty( $puts );
		$forwarded = $puts[0]->get_body_params();
		$this->assertArrayNotHasKey( 'email', $forwarded['billing'] );
		$this->assertSame( 'Kept', $forwarded['billing']['first_name'] );
		$this->assertSame( 'Variable parent', $forwarded['line_items'][0]['parent_name'] );
		$this->assertSame( '', wc_get_order( $order_id )->get_billing_email() );
		$this->assertSame( '', $result->get_data()['document']['billing']['email'] );
		$revision_document = $result->get_data()['document'];
		unset( $revision_document['tax_ids'] ); // ack-only decoration; wc/v3 revision source omits it.
		$this->assertSame( Order_Serializer::canonical_revision( $revision_document ), $result->get_data()['currentRevision'] );
	}

	public function test_order_update_forward_strips_line_item_meta_display_fields(): void {
		list( $order_id, $bare ) = $this->real_order_payload();
		$store = new Fake_Mutation_Store();
		$store->resolve = $order_id;
		$this->setRestResponse( $bare, 200 );

		$this->push(
			$store,
			array(
				'operation'    => 'update',
				'collection'   => 'orders',
				'baseRevision' => Order_Serializer::canonical_revision( $bare ),
				'payload'      => array(
					'line_items' => array(
						array(
							'id'        => 123,
							'meta_data' => array(
								array(
									'key'           => 'options',
									'value'         => array( 'size' => 'large' ),
									'display_key'   => array( 'rendered' => 'Options' ),
									'display_value' => array( 'size' => 'large' ),
								),
							),
						),
					),
					'meta_data'  => array(
						array(
							'key'   => Pos_Uuid::META_KEY,
							'value' => self::REC,
						),
					),
				),
			)
		);

		$puts = array_values(
			array_filter(
				$GLOBALS['wcpos_sync_test_rest_do_request_calls'],
				static fn( WP_REST_Request $request ) => 'PUT' === $request->get_method()
			)
		);
		$this->assertNotEmpty( $puts );
		$meta = $puts[0]->get_body_params()['line_items'][0]['meta_data'][0];
		$this->assertSame( 'options', $meta['key'] );
		$this->assertSame( array( 'size' => 'large' ), $meta['value'] );
		$this->assertArrayNotHasKey( 'display_key', $meta );
		$this->assertArrayNotHasKey( 'display_value', $meta );
	}

	/**
	 * Line-item REMOVAL uses wc/v3's null-as-delete convention: the client marks a
	 * pushed line for deletion by nulling product_id (fees: name, shipping:
	 * method_id, coupons: code — see WC_REST_Orders_V2_Controller::item_is_null).
	 * This must survive the v2 forward's strict-schema validation END TO END, so
	 * this test runs against the REAL wc/v3 dispatch (no stubbed responses) — it
	 * guards the whole create → remove round trip, not just our sanitizer.
	 */
	public function test_order_update_removes_line_item_via_null_product_id_through_real_wc(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$product = \Automattic\WooCommerce\RestApi\UnitTests\Helpers\ProductHelper::create_simple_product();
		$store   = new Fake_Mutation_Store();
		$created = $this->push(
			$store,
			array(
				'collection' => 'orders',
				'payload'    => array(
					'status'     => 'pending',
					'line_items' => array(
						array(
							'product_id' => $product->get_id(),
							'quantity'   => 1,
						),
					),
					'meta_data'  => array(
						array(
							'key' => Pos_Uuid::META_KEY,
							'value' => self::REC,
						),
					),
				),
			)
		);
		$this->assertSame( 201, $created->get_status() );
		$order_id = (int) $created->get_data()['document']['id'];
		$lines    = $created->get_data()['document']['line_items'];
		$this->assertCount( 1, $lines );
		$line_id  = (int) $lines[0]['id'];
		$revision = $created->get_data()['currentRevision'];

		$store->resolve = $order_id;
		$removed = $this->push(
			$store,
			array(
				'collection'   => 'orders',
				'operation'    => 'update',
				'mutationId'   => '00000000-0000-4000-8000-00000000dead',
				'baseRevision' => $revision,
				'payload'      => array(
					'line_items' => array(
						array(
							'id'         => $line_id,
							'product_id' => null,
						),
					),
					'meta_data'  => array(
						array(
							'key' => Pos_Uuid::META_KEY,
							'value' => self::REC,
						),
					),
				),
			)
		);

		$this->assertSame( 200, $removed->get_status() );
		$this->assertCount( 0, wc_get_order( $order_id )->get_items() );
	}

	public function test_order_create_preserves_valid_client_date_created_gmt_through_real_wc(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$client_date = gmdate( 'Y-m-d\TH:i:s\Z', time() - HOUR_IN_SECONDS );

		$created = $this->push(
			new Fake_Mutation_Store(),
			array(
				'collection' => 'orders',
				'payload'    => array( 'date_created_gmt' => $client_date ),
			)
		);

		$this->assertSame( 201, $created->get_status() );
		$order = wc_get_order( (int) $created->get_data()['document']['id'] );
		$this->assertSame( $client_date, gmdate( 'Y-m-d\TH:i:s\Z', $order->get_date_created()->getTimestamp() ) );
	}

	public function test_order_create_exposes_validated_store_meta_during_tax_calculation(): void {
		// Authenticate with a REAL wcpos JWT, exactly like the app: this ARMS
		// Core_Order_Audit_Guard on the inner wc/v3 forward. The first version of
		// this fix put till meta in the forwarded payload — every unit test passed
		// (cookie auth, guard dormant) while every live request 403'd. The guard
		// must be active here or this test cannot see that failure mode.
		$cashier_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $cashier_id );
		$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . Auth::instance()->generate_access_token( get_user_by( 'id', $cashier_id ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		$store_at_tax_calculation      = null;
		$tax_location_filter = static function ( $location, $order ) use ( &$store_at_tax_calculation ) {
			if ( null === $store_at_tax_calculation ) {
				$store_at_tax_calculation = $order->get_meta( '_pos_store' );
			}
			return $location;
		};
		add_filter( 'woocommerce_order_get_tax_location', $tax_location_filter, 10, 2 );

		try {
			$created = $this->push(
				new Fake_Mutation_Store(),
				array(
					'collection' => 'orders',
					'payload'    => array(
						'meta_data' => array(
							array(
								'key'   => '_pos_store',
								'value' => '123',
							),
							array(
								'key'   => '_pos_user',
								'value' => '999',
							),
						),
					),
				)
			);
		} finally {
			remove_filter( 'woocommerce_order_get_tax_location', $tax_location_filter, 10 );
			unset( $_SERVER['HTTP_AUTHORIZATION'] );
		}

		// The guard must NOT have rejected the create — till meta travels in-memory,
		// never through the guarded core-route payload.
		$this->assertSame( 201, $created->get_status(), 'push response: ' . wp_json_encode( $created->get_data() ) );
		$this->assertSame( '123', $store_at_tax_calculation );
		$order      = wc_get_order( (int) $created->get_data()['document']['id'] );
		$store_meta = array_values(
			array_filter(
				$order->get_meta_data(),
				static fn( $meta ) => '_pos_store' === $meta->get_data()['key']
			)
		);
		$this->assertCount( 1, $store_meta );
		$this->assertSame( '123', $store_meta[0]->get_data()['value'] );
		$this->assertSame( (string) $cashier_id, $order->get_meta( '_pos_user' ) );
		$this->assertNotSame( '999', $order->get_meta( '_pos_user' ) );
	}

	public function test_store_reassignment_respects_the_authorization_filter(): void {
		// #1550: v1 applied a store change only after Pro authorization; the v2
		// default stays permissive (free single-store) but the filter must be
		// respected — an unauthorized reassignment is IGNORED (v1 semantics),
		// leaving the stored value and adding no store-change note.
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$order = OrderHelper::create_order();
		$order->set_created_via( 'woocommerce-pos' );
		$order->update_meta_data( '_pos_store', '5' );
		$order->save();

		add_filter( 'wcpos_order_store_reassignment_allowed', '__return_false' );
		try {
			$updated = $this->updateOrder(
				$order,
				array(
					'meta_data' => array(
						array(
							'key'   => '_pos_store',
							'value' => '999',
						),
					),
				)
			);
		} finally {
			remove_filter( 'wcpos_order_store_reassignment_allowed', '__return_false' );
		}

		$this->assertSame( 200, $updated->get_status(), 'push response: ' . wp_json_encode( $updated->get_data() ) );
		$order = wc_get_order( $order->get_id() );
		$this->assertSame( '5', $order->get_meta( '_pos_store' ), 'unauthorized reassignment must be ignored' );
		foreach ( $this->noteContents( $order->get_id() ) as $note ) {
			$this->assertStringNotContainsString( '999', $note, 'no store-change note for a rejected reassignment' );
		}
	}

	public function test_authorized_store_reassignment_is_visible_during_the_forward(): void {
		// #1550 timing: an update that reassigns AND recalculates must run the
		// inner wc/v3 mutation against the NEW store — tax location, cloud-print
		// selection, and attribution all read _pos_store inside the forward.
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$order = OrderHelper::create_order();
		$order->set_created_via( 'woocommerce-pos' );
		$order->update_meta_data( '_pos_store', '5' );
		$order->save();

		$store_during_forward = null;
		$recorder = static function ( $forwarded ) use ( &$store_during_forward ) {
			if ( $forwarded instanceof \WC_Order && null === $store_during_forward ) {
				$store_during_forward = (string) $forwarded->get_meta( '_pos_store' );
			}
			return $forwarded;
		};
		// Priority 20: AFTER the write controller's fill filter stamps the order.
		add_filter( 'woocommerce_rest_pre_insert_shop_order_object', $recorder, 20, 1 );
		try {
			$updated = $this->updateOrder(
				$order,
				array(
					'meta_data' => array(
						array(
							'key'   => '_pos_store',
							'value' => '7',
						),
					),
				)
			);
		} finally {
			remove_filter( 'woocommerce_rest_pre_insert_shop_order_object', $recorder, 20 );
		}

		$this->assertSame( 200, $updated->get_status(), 'push response: ' . wp_json_encode( $updated->get_data() ) );
		$this->assertSame( '7', $store_during_forward, 'the NEW store must be on the order INSIDE the forward' );
		$order = wc_get_order( $order->get_id() );
		$this->assertSame( '7', $order->get_meta( '_pos_store' ), 'reassignment must persist' );
		$found_note = false;
		foreach ( $this->noteContents( $order->get_id() ) as $note ) {
			if ( false !== strpos( $note, '7' ) && false !== strpos( $note, '5' ) ) {
				$found_note = true;
			}
		}
		$this->assertTrue( $found_note, 'the store-change note must record old and new store' );
	}

	public function test_customer_create_tolerates_empty_billing_email(): void {
		// v1 parity: a walk-in customer has no billing email and the client spells
		// that as ''. The v1 customers controller relaxed the wc/v3 schema for it;
		// the v2 forward must drop the empty value or the whole create 400s.
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$created = $this->push(
			new Fake_Mutation_Store(),
			array(
				'collection' => 'customers',
				'payload'    => array(
					'email'      => 'walk-in-' . wp_generate_password( 6, false ) . '@example.test',
					'first_name' => 'Walk',
					'billing'    => array(
						'first_name' => 'Walk',
						'email'      => '',
					),
				),
			)
		);

		$this->assertSame( 201, $created->get_status(), 'push response: ' . wp_json_encode( $created->get_data() ) );
		$document = $created->get_data()['document'] ?? array();
		$this->assertSame( 'Walk', $document['billing']['first_name'] ?? null, 'billing fields other than the empty email must persist' );
	}

	public function test_order_create_rejects_invalid_client_date_created_gmt(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$result = $this->push(
			new Fake_Mutation_Store(),
			array(
				'collection' => 'orders',
				'payload'    => array( 'date_created_gmt' => 'not-a-date' ),
			)
		);

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'woocommerce_pos_rest_invalid_date_created_gmt', $result->get_error_code() );
	}

	public function test_order_create_rejects_non_utc_client_date_created_gmt(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$result = $this->push(
			new Fake_Mutation_Store(),
			array(
				'collection' => 'orders',
				'payload'    => array( 'date_created_gmt' => '2026-05-07T12:30:45-05:00' ),
			)
		);

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'woocommerce_pos_rest_invalid_date_created_gmt', $result->get_error_code() );
	}

	public function test_order_create_rejects_client_date_created_gmt_more_than_24_hours_future(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$result = $this->push(
			new Fake_Mutation_Store(),
			array(
				'collection' => 'orders',
				'payload'    => array( 'date_created_gmt' => gmdate( 'Y-m-d\TH:i:s\Z', time() + DAY_IN_SECONDS + HOUR_IN_SECONDS ) ),
			)
		);

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'woocommerce_pos_rest_future_date_created_gmt', $result->get_error_code() );
	}

	public function test_order_create_without_date_created_gmt_uses_server_time_through_real_wc(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$created = $this->push(
			new Fake_Mutation_Store(),
			array(
				'collection' => 'orders',
				'payload'    => array( 'status' => 'pending' ),
			)
		);

		$this->assertSame( 201, $created->get_status() );
		$this->assertNotFalse( wc_get_order( (int) $created->get_data()['document']['id'] ) );
	}

	public function test_order_create_without_customer_keeps_guest_customer_id_zero(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$created = $this->push(
			new Fake_Mutation_Store(),
			array(
				'collection' => 'orders',
				'payload'    => array( 'status' => 'pending' ),
			)
		);

		$this->assertSame( 201, $created->get_status() );
		$order = wc_get_order( (int) $created->get_data()['document']['id'] );
		$this->assertInstanceOf( \WC_Order::class, $order );
		$this->assertSame( 0, $order->get_customer_id() );
	}

	public function test_order_create_persists_explicit_tax_ids_and_returns_them_in_ack(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$tax_ids = array(
			array(
				'type'    => Tax_Id_Types::TYPE_BR_CPF,
				'value'   => '12345678909',
				'country' => 'BR',
			),
		);

		$created = $this->push(
			new Fake_Mutation_Store(),
			array(
				'collection' => 'orders',
				'payload'    => array(
					'billing' => array( 'country' => 'BR' ),
					'tax_ids' => $tax_ids,
				),
			)
		);

		$this->assertSame( 201, $created->get_status() );
		$order_tax_ids = ( new Tax_Id_Reader() )->read_for_order( wc_get_order( (int) $created->get_data()['document']['id'] ) );
		$this->assertCount( 1, $order_tax_ids );
		$this->assertSame( '12345678909', $order_tax_ids[0]['value'] );
		$this->assertSame( $order_tax_ids, $created->get_data()['document']['tax_ids'] );
	}

	public function test_order_create_snapshots_customer_tax_ids_when_payload_omits_them(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$customer_id = self::factory()->user->create( array( 'role' => 'customer' ) );
		( new Tax_Id_Writer() )->write_for_user(
			$customer_id,
			array(
				array(
					'type'    => Tax_Id_Types::TYPE_EU_VAT,
					'value'   => 'DE123456789',
					'country' => 'DE',
				),
			)
		);

		$created = $this->push(
			new Fake_Mutation_Store(),
			array(
				'collection' => 'orders',
				'payload'    => array(
					'customer_id' => $customer_id,
					'billing'     => array( 'country' => 'DE' ),
				),
			)
		);

		$this->assertSame( 201, $created->get_status() );
		$order_tax_ids = ( new Tax_Id_Reader() )->read_for_order( wc_get_order( (int) $created->get_data()['document']['id'] ) );
		$this->assertCount( 1, $order_tax_ids );
		$this->assertSame( 'DE123456789', $order_tax_ids[0]['value'] );
	}

	public function test_order_update_overwrites_explicit_tax_ids_and_omission_does_not_clobber_them(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$store = new Fake_Mutation_Store();
		$created = $this->push(
			$store,
			array(
				'collection' => 'orders',
				'payload'    => array(
					'billing' => array( 'country' => 'BR' ),
					'tax_ids' => array(
						array(
							'type'  => Tax_Id_Types::TYPE_BR_CPF,
							'value' => '12345678909',
						),
					),
				),
			)
		);
		$order_id = (int) $created->get_data()['document']['id'];

		$updated = $this->push(
			$store,
			array(
				'collection'   => 'orders',
				'operation'    => 'update',
				'mutationId'   => '00000000-0000-4000-8000-00000000f001',
				'baseRevision' => $created->get_data()['currentRevision'],
				'payload'      => array(
					'tax_ids' => array(
						array(
							'type'  => Tax_Id_Types::TYPE_BR_CNPJ,
							'value' => '12345678000195',
						),
					),
				),
			)
		);
		$updated_tax_ids = ( new Tax_Id_Reader() )->read_for_order( wc_get_order( $order_id ) );
		$this->assertCount( 1, $updated_tax_ids );
		$this->assertSame( '12345678000195', $updated_tax_ids[0]['value'] );

		$without_tax_ids = $this->push(
			$store,
			array(
				'collection'   => 'orders',
				'operation'    => 'update',
				'mutationId'   => '00000000-0000-4000-8000-00000000f002',
				'baseRevision' => $updated->get_data()['currentRevision'],
				'payload'      => array( 'status' => 'on-hold' ),
			)
		);

		$this->assertSame( 200, $without_tax_ids->get_status() );
		$preserved_tax_ids = ( new Tax_Id_Reader() )->read_for_order( wc_get_order( $order_id ) );
		$this->assertCount( 1, $preserved_tax_ids );
		$this->assertSame( '12345678000195', $preserved_tax_ids[0]['value'] );
	}

	public function test_order_create_rejects_malformed_tax_ids_before_forwarding(): void {
		// An unsupported type would be silently remapped to `other` by Tax_Id_Writer once tax_ids is
		// stripped from the wc/v3 forward; the v1 schema enum rejects it with a 400 instead. Reject
		// BEFORE forwarding so no order is created for a mutation whose ack would drop the client's IDs.
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$result = $this->push(
			new Fake_Mutation_Store(),
			array(
				'collection' => 'orders',
				'payload'    => array(
					'billing' => array( 'country' => 'BR' ),
					'tax_ids' => array(
						array(
							'type'  => 'not_a_supported_type',
							'value' => '12345678909',
						),
					),
				),
			)
		);

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'woocommerce_pos_rest_invalid_tax_ids', $result->get_error_code() );
		$this->assertSame( 400, $result->get_error_data()['status'] );
		$this->assertEmpty( $GLOBALS['wcpos_sync_test_rest_do_request_calls'] ?? array() );
	}

	/**
	 * @dataProvider provide_incomplete_tax_id_entries
	 */
	public function test_order_create_rejects_tax_id_entry_missing_required_field_before_forwarding( array $entry ): void {
		// value/type are required by the schema: without them Tax_Id_Writer would drop the entry or
		// remap it to `other`, so the ack would silently differ from what the client submitted. Reject
		// with a 400 BEFORE forwarding so no order is created for a mutation whose ack would mutate it.
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$result = $this->push(
			new Fake_Mutation_Store(),
			array(
				'collection' => 'orders',
				'payload'    => array(
					'billing' => array( 'country' => 'BR' ),
					'tax_ids' => array( $entry ),
				),
			)
		);

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'woocommerce_pos_rest_invalid_tax_ids', $result->get_error_code() );
		$this->assertSame( 400, $result->get_error_data()['status'] );
		$this->assertEmpty( $GLOBALS['wcpos_sync_test_rest_do_request_calls'] ?? array() );
	}

	public function provide_incomplete_tax_id_entries(): array {
		return array(
			'missing value' => array( array( 'type' => 'eu_vat' ) ),
			'missing type'  => array( array( 'value' => '12345678909' ) ),
			'empty object'  => array( array() ),
		);
	}

	public function test_order_create_rejects_non_object_tax_id_entry_before_forwarding(): void {
		// Each entry must be an object per the v1 schema — a bare scalar would be dropped by the
		// writer's is_array() guard; validate here so the client learns their submission was rejected.
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$result = $this->push(
			new Fake_Mutation_Store(),
			array(
				'collection' => 'orders',
				'payload'    => array(
					'billing' => array( 'country' => 'BR' ),
					'tax_ids' => array( 'not-an-object' ),
				),
			)
		);

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'woocommerce_pos_rest_invalid_tax_ids', $result->get_error_code() );
		$this->assertSame( 400, $result->get_error_data()['status'] );
		$this->assertEmpty( $GLOBALS['wcpos_sync_test_rest_do_request_calls'] ?? array() );
	}

	public function test_order_update_rejects_malformed_tax_ids_before_forwarding(): void {
		// Updates strip tax_ids from the wc/v3 forward too, so the same v1 schema check applies.
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$store   = new Fake_Mutation_Store();
		$created = $this->push(
			$store,
			array(
				'collection' => 'orders',
				'payload'    => array( 'billing' => array( 'country' => 'BR' ) ),
			)
		);
		$this->assertSame( 201, $created->get_status() );
		$forwards_after_create = \count( $GLOBALS['wcpos_sync_test_rest_do_request_calls'] ?? array() );

		$result = $this->push(
			$store,
			array(
				'collection'   => 'orders',
				'operation'    => 'update',
				'mutationId'   => '00000000-0000-4000-8000-00000000f003',
				'baseRevision' => $created->get_data()['currentRevision'],
				'payload'      => array(
					'tax_ids' => array(
						array(
							'type'  => 'not_a_supported_type',
							'value' => '12345678909',
						),
					),
				),
			)
		);

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'woocommerce_pos_rest_invalid_tax_ids', $result->get_error_code() );
		$this->assertSame( 400, $result->get_error_data()['status'] );
		// The malformed update must be rejected before the PUT forward (no new wc/v3 write).
		$this->assertSame( $forwards_after_create, \count( $GLOBALS['wcpos_sync_test_rest_do_request_calls'] ?? array() ) );
	}

	public function test_order_poison_recovery_replays_tax_ids_without_reforwarding(): void {
		// A create can die after mark_poison() but before the separate tax-ID save. Prove the poison
		// recovery path replays the create-time tax_ids persistence: reach poison via a failed uuid
		// stamp (which DID persist tax IDs on the first attempt), strip them to model the crash, then
		// retry and assert recovery restores them — without a second wc/v3 forward.
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$store = new Fake_Mutation_Store();
		$store->persistUuidOk = false;
		$env = array(
			'collection' => 'orders',
			'payload'    => array(
				'billing' => array( 'country' => 'BR' ),
				'tax_ids' => array(
					array(
						'type'    => Tax_Id_Types::TYPE_BR_CPF,
						'value'   => '12345678909',
						'country' => 'BR',
					),
				),
			),
		);

		$first = $this->push( $store, $env );
		$this->assertSame( 'woo_rxdb_sync_identity_persistence_failed', $first->get_error_code() );
		$order_id = $store->poisoned[ self::MID ];
		$this->assertGreaterThan( 0, $order_id );

		// Model the crash-before-tax-save: wipe the tax IDs the first attempt happened to write.
		( new Tax_Id_Writer() )->write_for_order( wc_get_order( $order_id ), array() );
		$this->assertCount( 0, ( new Tax_Id_Reader() )->read_for_order( wc_get_order( $order_id ) ) );
		$posts_before_retry = $this->count_forward_posts();

		$store->persistUuidOk = true;
		$retry = $this->push( $store, $env );

		$this->assertSame( 201, $retry->get_status() );
		// Recovery re-reads via a wc/v3 GET but must NOT re-create the order.
		$this->assertSame( $posts_before_retry, $this->count_forward_posts() );
		$recovered = ( new Tax_Id_Reader() )->read_for_order( wc_get_order( $order_id ) );
		$this->assertCount( 1, $recovered );
		$this->assertSame( '12345678909', $recovered[0]['value'] );
		$this->assertSame( $recovered, $retry->get_data()['document']['tax_ids'] );
	}

	private function count_forward_posts(): int {
		return \count(
			array_filter(
				$GLOBALS['wcpos_sync_test_rest_do_request_calls'] ?? array(),
				static function ( WP_REST_Request $r ) {
					return 'POST' === $r->get_method();
				}
			)
		);
	}

	public function test_create_order_persists_server_authoritative_pos_audit_meta_directly(): void {
		// gap §3.3: the audit meta is persisted DIRECTLY after create (server-authoritative). Pro
		// analytics joins on created_via/_pos_user (a client can't forge channel/cashier); the
		// till-sourced _pos_store + cash meta are preserved from the client payload.
		$store = new Fake_Mutation_Store();
		$store->resolveResults = array( 0, 900 ); // create resolve (born-twice check) miss, then post-create reload
		$cashier_id = self::factory()->user->create();
		wp_set_current_user( $cashier_id );
		// POST create → 201; GET re-read → 200 (distinct, so the status-preservation is actually tested).
		$GLOBALS['wcpos_sync_test_rest_do_request_queue'] = array(
			new WP_REST_Response( array( 'id' => 900 ), 201 ),
			new WP_REST_Response( array( 'id' => 900 ), 200 ),
		);

		$result = $this->push(
			$store,
			array(
				'collection' => 'orders',
				'payload'    => array(
					'total'     => '9.99',
					'meta_data' => array(
						array(
							'key' => Pos_Uuid::META_KEY,
							'value' => self::REC,
						),
						array(
							'key' => '_pos_user',
							'value' => '999',
						),                   // client-forged → ignored
						array(
							'key' => '_woocommerce_pos_version',
							'value' => '0.0.0',
						),                   // client-forged → replaced by the accepting server version
						array(
							'key' => '_pos_store',
							'value' => '3',
						),                    // till → preserved
						array(
							'key' => '_pos_cash_amount_tendered',
							'value' => '20.00',
						), // till → preserved
					),
				),
			)
		);

		$this->assertCount( 1, $store->auditMeta );
		$call = $store->auditMeta[0];
		$this->assertSame( 900, $call['id'] );
		$this->assertSame( 'woocommerce-pos', $call['created_via'] );          // channel enforced
		$this->assertSame( (string) $cashier_id, $call['meta']['_pos_user'] );                 // server-derived cashier, not client's 999
		$this->assertSame( (string) $cashier_id, $call['meta']['_pos_user_created'] );         // immutable creator anchor, stamped at create
		$this->assertSame( VERSION, $call['meta']['_woocommerce_pos_version'] ); // accepting server version
		$this->assertSame( '3', $call['meta']['_pos_store'] );                 // till store preserved
		$this->assertSame( '20.00', $call['meta']['_pos_cash_amount_tendered'] ); // cash meta preserved

		// The forwarded create carries created_via (WC honors it) but has ALL _pos_* audit keys
		// STRIPPED from its meta_data — server-derived keys because the server is their sole
		// writer, and till keys because Core_Order_Audit_Guard 403s audit keys on core routes for
		// JWT-authenticated requests. Till values reach the order in-memory via the pre-insert
		// filter instead (asserted by the tax-calculation regression test) and are persisted by
		// the post-create stamp. The uuid (a different protected key) is untouched.
		$body     = $GLOBALS['wcpos_sync_test_rest_do_request_calls'][0]->get_body_params();
		$fwdKeys  = array_map( static fn ( $e ) => $e['key'], $body['meta_data'] );
		$this->assertSame( 'woocommerce-pos', $body['created_via'] );
		$this->assertNotContains( '_pos_user', $fwdKeys );
		$this->assertNotContains( '_woocommerce_pos_version', $fwdKeys );
		$this->assertNotContains( '_pos_store', $fwdKeys );
		$this->assertNotContains( '_pos_cash_amount_tendered', $fwdKeys );
		$this->assertContains( Pos_Uuid::META_KEY, $fwdKeys ); // uuid not stripped

		// A fresh create reports the POST's 201, not the GET re-read's 200.
		$this->assertSame( 201, $result->get_status() );
	}

	public function test_order_create_adds_creation_note_with_cashier_and_store(): void {
		$cashier_id = self::factory()->user->create(
			array(
				'display_name' => 'Create Cashier',
				'role'         => 'administrator',
			)
		);
		$store_id = self::factory()->post->create(
			array(
				'post_type'  => 'wcpos_store',
				'post_title' => 'Create Store',
			)
		);
		wp_set_current_user( $cashier_id );

		$result = $this->push(
			new Fake_Mutation_Store(),
			array(
				'collection' => 'orders',
				'payload'    => array(
					'meta_data' => array(
						array(
							'key'   => '_pos_store',
							'value' => (string) $store_id,
						),
					),
				),
			)
		);

		$this->assertSame( 201, $result->get_status() );
		$this->assertContains(
			'Order created via POS by Create Cashier at Create Store.',
			$this->noteContents( (int) $result->get_data()['document']['id'] )
		);
	}

	public function test_order_update_reassigns_cashier_to_authenticated_user_and_acknowledges_meta(): void {
		$old_id = self::factory()->user->create( array( 'display_name' => 'Old Cashier' ) );
		$new_id = self::factory()->user->create(
			array(
				'display_name' => 'New Cashier',
				'role'         => 'administrator',
			)
		);
		$order  = OrderHelper::create_order();
		$order->update_meta_data( '_pos_user', (string) $old_id );
		$order->save();
		wp_set_current_user( $new_id );

		$result = $this->updateOrder(
			$order,
			array(
				'meta_data' => array(
					array(
						'key'   => '_pos_user',
						'value' => (string) $new_id,
					),
				),
			)
		);

		$this->assertSame( (string) $new_id, wc_get_order( $order->get_id() )->get_meta( '_pos_user' ) );
		$this->assertSame( (string) $new_id, (string) $this->metaValue( $result->get_data()['document'], '_pos_user' ) );
		$this->assertContains( 'POS cashier changed from Old Cashier to New Cashier.', $this->noteContents( $order->get_id() ) );
		$this->assertSame( array(), ( new Fiscal_Record_Store() )->list( array( 'order_id' => $order->get_id() ) ) );
	}

	public function test_cashier_reassignment_without_sale_writes_no_fiscal_record(): void {
		// Arrange: an uncompleted order has no sale to correct.
		$actor = self::factory()->user->create_and_get( array( 'role' => 'administrator' ) );
		$actor->add_cap( 'reassign_woocommerce_pos_sales' );
		$old_id = self::factory()->user->create( array( 'display_name' => 'Old Cashier' ) );
		$target_id = self::factory()->user->create(
			array(
				'role' => 'cashier',
				'display_name' => 'New Cashier',
			)
		);
		$order = OrderHelper::create_order();
		$order->set_status( 'pending' );
		$order->update_meta_data( '_pos_user', (string) $old_id );
		$order->save();
		$this->assertSame( array(), ( new Fiscal_Record_Store() )->list( array( 'order_id' => $order->get_id() ) ) );
		wp_set_current_user( $actor->ID );

		// Act.
		$result = $this->updateOrder(
			$order,
			array(
				'meta_data' => array(
					array(
						'key' => '_pos_user',
						'value' => (string) $target_id,
					),
				),
			)
		);

		// Assert.
		$this->assertSame( 200, $result->get_status() );
		$this->assertSame( (string) $target_id, wc_get_order( $order->get_id() )->get_meta( '_pos_user' ) );
		$this->assertContains( 'POS cashier changed from Old Cashier to New Cashier.', $this->noteContents( $order->get_id() ) );
		$this->assertCount(
			0,
			( new Fiscal_Record_Store() )->list(
				array(
					'order_id' => $order->get_id(),
					'type' => 'reattribution',
				)
			)
		);
		$this->assertSame( array(), ( new Fiscal_Record_Store() )->list( array( 'order_id' => $order->get_id() ) ) );
	}

	public function test_reopened_legacy_order_self_claim_changes_cashier_without_refusal_note(): void {
		// Arrange: first reopen synthesises a legacy completion, with no fiscal sale.
		$old_id = self::factory()->user->create( array( 'display_name' => 'Old Cashier' ) );
		$actor = self::factory()->user->create_and_get(
			array(
				'role' => 'cashier',
				'display_name' => 'New Cashier',
			)
		);
		$actor->add_cap( 'reassign_woocommerce_pos_sales', false );
		$order = OrderHelper::create_order();
		$order->set_created_via( 'woocommerce-pos' );
		$order->set_date_paid( time() );
		$order->set_status( 'completed' );
		$order->update_meta_data( '_pos_user', (string) $old_id );
		$order->save();
		$order->set_status( 'pos-open' );
		$order->save();
		$order = wc_get_order( $order->get_id() );
		$this->assertTrue( Completion_History::of( $order )->latest()['legacy'] );
		$this->assertSame( array(), ( new Fiscal_Record_Store() )->list( array( 'order_id' => $order->get_id() ) ) );
		wp_set_current_user( $actor->ID );

		// Match the production pull lane when hashing structured completion meta.
		Meta_Normalizer::register_hooks();

		// Act: the reopened cart is handed over to the authenticated cashier.
		$result = $this->updateOrder(
			$order,
			array(
				'meta_data' => array(
					array(
						'key' => '_pos_user',
						'value' => (string) $actor->ID,
					),
				),
			)
		);

		// Assert.
		$this->assertSame( 200, $result->get_status(), wp_json_encode( $result->get_data() ) );
		$this->assertSame( (string) $actor->ID, wc_get_order( $order->get_id() )->get_meta( '_pos_user' ) );
		$notes = $this->noteContents( $order->get_id() );
		$this->assertContains( 'POS cashier changed from Old Cashier to New Cashier.', $notes );
		$this->assertCount( 0, array_filter( $notes, static fn( $note ) => false !== strpos( $note, 'not applied' ) ) );
		$this->assertSame( array(), ( new Fiscal_Record_Store() )->list( array( 'order_id' => $order->get_id() ) ) );
	}

	public function test_completed_order_self_claim_reopen_writes_no_reattribution_record(): void {
		// Arrange: self-claim reopens a completed order with an existing sale.
		$old_id = self::factory()->user->create( array( 'role' => 'cashier' ) );
		$actor = self::factory()->user->create_and_get( array( 'role' => 'cashier' ) );
		$actor->add_cap( 'reassign_woocommerce_pos_sales', false );
		$order = OrderHelper::create_order();
		$order->set_status( 'completed' );
		$order->update_meta_data( '_pos_user', (string) $old_id );
		$order->save();
		$order->set_date_paid( null ); // No money taken: a paid sale is refunded, not reopened (#3184).
		$order->save();
		$sale = $this->seedAttributionSale( $order );
		$this->assertSame( 'sale', $sale['type'] );
		wp_set_current_user( $actor->ID );

		// Act.
		$result = $this->updateOrder(
			$order,
			array(
				'status' => 'pos-open',
				'meta_data' => array(
					array(
						'key' => '_pos_user',
						'value' => (string) $actor->ID,
					),
				),
			)
		);

		// Assert.
		$this->assertSame( 200, $result->get_status() );
		$reread = wc_get_order( $order->get_id() );
		$this->assertSame( 'pos-open', $reread->get_status() );
		$this->assertSame( (string) $actor->ID, $reread->get_meta( '_pos_user' ) );
		$this->assertCount( 1, array_filter( $this->noteContents( $order->get_id() ), static fn( $note ) => 0 === strpos( $note, 'Order re-opened via POS' ) ) );
		$this->assertCount(
			0,
			( new Fiscal_Record_Store() )->list(
				array(
					'order_id' => $order->get_id(),
					'type' => 'reattribution',
				)
			)
		);
	}

	/** Seed the immutable document an attribution correction must reference. */
	private function seedAttributionSale( \WC_Order $order ): array {
		return ( new Fiscal_Record_Store() )->record(
			array(
				'type' => 'sale',
				'order_id' => $order->get_id(),
				'source_id' => wp_generate_uuid4(),
				'cashier_id' => (int) $order->get_meta( '_pos_user' ),
				'store_id' => (int) $order->get_meta( '_pos_store' ),
				'payload' => array( 'total' => $order->get_total() ),
			)
		);
	}

	/** @dataProvider acceptedCashierChanges */
	public function test_completed_cashier_reassignment_writes_immutable_record( bool $self_claim, bool $hpos ): void {
		// Arrange: self-claim does not require the reassignment capability.
		global $wpdb;
		if ( $hpos ) {
			add_filter( 'wc_allow_changing_orders_storage_while_sync_is_pending', '__return_true' );
			$this->setup_cot();
			$this->disable_cot_sync();
			$this->attributionHpos = true;
		}
		$old_id = self::factory()->user->create( array( 'display_name' => 'Original Cashier' ) );
		$actor = self::factory()->user->create_and_get( array( 'role' => 'administrator' ) );
		$actor->add_cap( 'reassign_woocommerce_pos_sales', ! $self_claim );
		$target_id = $self_claim ? $actor->ID : self::factory()->user->create( array( 'role' => 'cashier' ) );
		$order = OrderHelper::create_order();
		$order->set_status( 'completed' );
		$order->update_meta_data( '_pos_user', (string) $old_id );
		$order->update_meta_data( '_pos_store', '12' );
		$order->save();
		$sale = $this->seedAttributionSale( $order );
		$table = ( new Fiscal_Record_Store() )->table_name();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Owned fiscal table; compare the raw stored bytes.
		$before = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $sale['id'] ), ARRAY_A );
		wp_set_current_user( $actor->ID );

		// Act.
		$result = $this->updateOrder(
			$order,
			array(
				'meta_data' => array(
					array(
						'key' => '_pos_user',
						'value' => (string) $target_id,
					),
				),
			)
		);

		// Assert.
		$this->assertSame( 200, $result->get_status() );
		$this->assertSame( (string) $target_id, wc_get_order( $order->get_id() )->get_meta( '_pos_user' ) );
		$this->assertCount( 1, array_filter( $this->noteContents( $order->get_id() ), static fn( $note ) => 0 === strpos( $note, 'POS cashier changed' ) ) );
		$records = ( new Fiscal_Record_Store() )->list(
			array(
				'order_id' => $order->get_id(),
				'type' => 'reattribution',
			)
		);
		$this->assertCount( 1, $records );
		$record = $records[0];
		$this->assertSame( $sale['id'], $record['corrects_record_id'] );
		$this->assertSame( $order->get_id(), $record['order_id'] );
		$this->assertSame( $actor->ID, $record['approver_id'] );
		$this->assertSame( $target_id, $record['cashier_id'] );
		$this->assertSame( 12, $record['store_id'] );
		$this->assertSame(
			array(
				array(
					'field' => 'cashier',
					'from' => $old_id,
					'to' => $target_id,
				),
			),
			$record['payload']['changes']
		);
		$this->assertSame( $actor->ID, $record['payload']['changed_by'] );
		$this->assertMatchesRegularExpression( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $record['payload']['changed_at_gmt'] );
		$this->assertLessThanOrEqual( 5, abs( strtotime( $record['received_at_gmt'] ) - strtotime( $record['payload']['changed_at_gmt'] ) ) );
		$this->assertTrue( wp_is_uuid( $record['source_id'], 4 ) );
		foreach ( array( 'register_id', 'session_id', 'closure_id', 'carried_by_closure_id' ) as $field ) {
			$this->assertNull( $record[ $field ], $field );
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Owned fiscal table.
		$this->assertSame( $before, $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $sale['id'] ), ARRAY_A ) );
	}

	public function acceptedCashierChanges(): array {
		return array(
			'another POS user' => array( false, false ),
			'self claim' => array( true, false ),
			'another POS user HPOS' => array( false, true ),
			'self claim HPOS' => array( true, true ),
		);
	}

	/** @dataProvider ignoredCashierChanges */
	public function test_completed_cashier_reassignment_unauthorized_target_is_ignored( bool $authorized, string $target ): void {
		// Arrange.
		$actor = self::factory()->user->create_and_get( array( 'role' => 'administrator' ) );
		$actor->add_cap( 'reassign_woocommerce_pos_sales', $authorized );
		$target_id = 'missing' === $target ? 999999999 : self::factory()->user->create( array( 'role' => $target ) );
		$order = OrderHelper::create_order();
		$order->set_status( 'completed' );
		$order->update_meta_data( '_pos_user', (string) $actor->ID );
		$order->save();
		$this->seedAttributionSale( $order );
		$notes = $this->noteContents( $order->get_id() );
		wp_set_current_user( $actor->ID );

		// Act.
		$result = $this->updateOrder(
			$order,
			array(
				'meta_data' => array(
					array(
						'key' => '_pos_user',
						'value' => (string) $target_id,
					),
				),
			)
		);

		// Assert.
		$this->assertSame( 200, $result->get_status() );
		$this->assertSame( (string) $actor->ID, wc_get_order( $order->get_id() )->get_meta( '_pos_user' ) );
		$this->assertSame( $notes, $this->noteContents( $order->get_id() ) );
		$this->assertSame(
			array(),
			( new Fiscal_Record_Store() )->list(
				array(
					'order_id' => $order->get_id(),
					'type' => 'reattribution',
				)
			)
		);
	}

	public function ignoredCashierChanges(): array {
		return array(
			'no capability' => array( false, 'cashier' ),
			'no POS access' => array( true, 'subscriber' ),
			'missing user' => array( true, 'missing' ),
		);
	}

	private function saleDayOrder( bool $hpos, string $role = 'shop_manager', string $status = 'completed' ): \WC_Order {
		Meta_Normalizer::register_hooks(); // Match the production pull lane when calculating revisions for JSON meta.
		if ( $hpos ) {
			add_filter( 'wc_allow_changing_orders_storage_while_sync_is_pending', '__return_true' );
			$this->setup_cot();
			$this->disable_cot_sync();
			$this->attributionHpos = true;
		}
		$actor = self::factory()->user->create_and_get( array( 'role' => $role ) );
		wp_set_current_user( $actor->ID );
		$order = OrderHelper::create_order();
		$order->set_created_via( 'woocommerce-pos' );
		$order->set_status( $status );
		$order->set_date_paid( '2026-11-24T01:00:00Z' );
		$order->update_meta_data( '_pos_user', (string) $actor->ID );
		$order->save();
		return $order;
	}

	private function seedSaleDaySale( \WC_Order $order ): array {
		$completion = \WCPOS\WooCommercePOS\Tests\Services\Completion_Fixture::seed( $order );
		return ( new Fiscal_Record_Store() )->record(
			array(
				'type' => 'sale',
				'order_id' => $order->get_id(),
				'source_id' => $completion['id'],
				'payload' => array( 'total' => $order->get_total() ),
			)
		);
	}

	private function saleDayPayload( $value ): array {
		return array(
			'meta_data' => array(
				array(
					'key' => '_wcpos_sale_day_request',
					'value' => $value,
				),
			),
		);
	}

	private function saleDayRecords( int $id ): array {
		return ( new Fiscal_Record_Store() )->list(
			array(
				'order_id' => $id,
				'type' => 'sale_day_correction',
			)
		);
	}

	/** @dataProvider saleDayPaidSources */
	public function test_sale_day_paid_manager_correction_records_then_applies( bool $hpos, bool $ledger_only ): void {
		$order = $this->saleDayOrder( $hpos );
		update_option( 'timezone_string', 'America/Los_Angeles' );
		update_option( 'date_format', 'Y-m-d' );
		\WCPOS\WooCommercePOS\Tests\Helpers\Ledger_Seed::rows(
			$order,
			array(
				array(
					'id' => wp_generate_uuid4(),
					'method_id' => 'pos_cash',
					'capture_mode' => 'manual',
					'amount' => $order->get_total(),
					'currency' => $order->get_currency(),
					'status' => 'captured',
				),
			),
			false
		);
		if ( $ledger_only ) {
			$order->set_date_paid( null );
			$order->save();
		}
		$sale = $this->seedSaleDaySale( $order );
		$order = wc_get_order( $order->get_id() );
		$paid = $order->get_date_paid() ? $order->get_date_paid()->format( 'c' ) : null;
		$unchanged = array();
		foreach ( array( '_wcpos_payments', '_wcpos_completions', '_wcpos_completed_at', '_wcpos_sale_time' ) as $key ) {
			$unchanged[ $key ] = $order->get_meta( $key );
		}
		$from = $ledger_only ? '' : '2026-11-24T01:00:00Z';
		$to = '2026-11-23T01:00:00Z';
		$reason = 'Card payment taken the day before';
		$before = ( new Order_Serializer() )->serialize_order( $order->get_id(), new WP_REST_Request() );

		$result = $this->updateOrder(
			$order,
			$this->saleDayPayload(
				wp_json_encode(
					array(
						'at_gmt' => $to,
						'from' => '',
						'reason' => '  <b>' . $reason . '</b>  ',
					)
				)
			)
		);

		$this->assertSame( 200, $result->get_status(), wp_json_encode( $result->get_data() ) );
		$after = wc_get_order( $order->get_id() );
		$stored = json_decode( $after->get_meta( '_wcpos_sale_day' ), true );
		$this->assertSame( $to, $stored['at_gmt'] );
		$this->assertSame( $reason, $stored['reason'] );
		$this->assertSame( get_current_user_id(), $stored['by'] );
		$this->assertMatchesRegularExpression( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $stored['changed_at_gmt'] );
		$this->assertLessThanOrEqual( 5, abs( time() - strtotime( $stored['changed_at_gmt'] ) ) );
		$this->assertSame( (string) strtotime( $to ), $after->get_meta( '_wcpos_sale_day_at' ) );
		$this->assertSame( $paid, $after->get_date_paid() ? $after->get_date_paid()->format( 'c' ) : null );
		foreach ( $unchanged as $key => $value ) {
			$this->assertSame( $value, $after->get_meta( $key ), $key );
		}
		$this->assertSame( $sale, ( new Fiscal_Record_Store() )->get( $sale['id'] ) );
		$this->assertNotSame( Order_Serializer::canonical_revision( $before ), Order_Serializer::canonical_revision( $result->get_data()['document'] ) );
		$note = $ledger_only ? 'POS sale day set to 2026-11-22. Reason: ' : 'POS sale day changed from 2026-11-23 to 2026-11-22. Reason: ';
		$this->assertContains( $note . $reason, $this->noteContents( $order->get_id() ) );
		$records = $this->saleDayRecords( $order->get_id() );
		$this->assertCount( 1, $records );
		$record = $records[0];
		$this->assertSame( $sale['id'], $record['corrects_record_id'] );
		$this->assertSame( $order->get_id(), $record['order_id'] );
		$this->assertSame( get_current_user_id(), $record['approver_id'] );
		$this->assertMatchesRegularExpression( '/^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$/', $record['source_id'] );
		$this->assertSame(
			array(
				array(
					'field' => 'sale_day',
					'from' => $from,
					'to' => $to,
				),
			),
			$record['payload']['changes']
		);
		$this->assertSame( $reason, $record['payload']['reason'] );
		$this->assertSame( get_current_user_id(), $record['payload']['changed_by'] );
		$this->assertSame( get_current_user_id(), $record['cashier_id'] );
		$this->assertSame( gmdate( 'Y-m-d H:i:s', strtotime( $stored['changed_at_gmt'] ) ), $record['payload']['changed_at_gmt'] );
		$this->assertLessThanOrEqual( 5, abs( time() - strtotime( $record['payload']['changed_at_gmt'] ) ) );
		foreach ( array( 'register_id', 'session_id', 'closure_id', 'carried_by_closure_id', 'store_id' ) as $key ) {
			$this->assertNull( $record[ $key ], $key );
		}

		// The next correction starts at the stored correction, not the paid date; 500 Unicode characters fit.
		$second = '2026-11-21T01:00:00Z';
		$result = $this->updateOrder(
			$after,
			$this->saleDayPayload(
				wp_json_encode(
					array(
						'at_gmt' => $second,
						'from' => $to,
						'reason' => str_repeat( 'é', 500 ),
					)
				)
			)
		);
		$this->assertSame( 200, $result->get_status(), wp_json_encode( $result->get_data() ) );
		$records = $this->saleDayRecords( $order->get_id() );
		$this->assertCount( 2, $records );
		$this->assertSame(
			array(
				array(
					'field' => 'sale_day',
					'from' => $to,
					'to' => $second,
				),
			),
			$records[0]['payload']['changes']
		);
		$this->assertSame( $second, json_decode( wc_get_order( $order->get_id() )->get_meta( '_wcpos_sale_day' ), true )['at_gmt'] );
	}

	public function saleDayPaidSources(): array {
		return array(
			'paid CPT' => array( false, false ),
			'paid HPOS' => array( true, false ),
			'ledger CPT' => array( false, true ),
			'ledger HPOS' => array( true, true ),
		);
	}

	/** @dataProvider ignoredSaleDays */
	public function test_sale_day_refused_request_is_ignored( string $case, bool $hpos ): void {
		$order = $this->saleDayOrder( $hpos, 'cashier' === $case ? 'cashier' : 'shop_manager' );
		$value = array(
			'at_gmt' => '2026-11-23T09:12:00Z',
			'reason' => 'Correct sale day',
			'from' => '',
		);
		if ( 'unpaid' === $case ) {
			$order->set_status( 'pos-open' );
			$order->set_date_paid( null );
		} elseif ( 'future' === $case ) {
			$value['at_gmt'] = gmdate( 'Y-m-d\TH:i:s\Z', time() + HOUR_IN_SECONDS );
		} elseif ( 'malformed' === $case ) {
			$value['at_gmt'] = '2026-02-31T09:12:00Z';
		} elseif ( 'not instant' === $case ) {
			$value['at_gmt'] = 'yesterday';
		} elseif ( 'empty reason' === $case ) {
			$value['reason'] = '   ';
		} elseif ( 'long reason' === $case ) {
			$value['reason'] = str_repeat( 'é', 501 );
		} elseif ( 'non string reason' === $case ) {
			$value['reason'] = 123;
		} elseif ( 'markup reason' === $case ) {
			$value['reason'] = '<b></b>';
		} elseif ( 'nbsp reason' === $case ) {
			$value['reason'] = "\u{00A0}";
		} elseif ( 'long value' === $case ) {
			$value['padding'] = str_repeat( 'x', 4096 );
		} elseif ( 'paid instant' === $case ) {
			$value['at_gmt'] = '2026-11-24T01:00:00Z';
		} elseif ( in_array( $case, array( 'unchanged', 'server by', 'server time', 'stored empty from', 'stored older from' ), true ) ) {
			$order->update_meta_data(
				'_wcpos_sale_day',
				wp_json_encode(
					array(
						'at_gmt' => $value['at_gmt'],
						'reason' => 'Original reason',
						'by' => 1,
					)
				)
			);
			$order->update_meta_data( '_wcpos_sale_day_at', (string) strtotime( $value['at_gmt'] ) );
			$value['from'] = $value['at_gmt'];
		}
		$order->save();
		$this->seedSaleDaySale( $order );
		if ( in_array( $case, array( 'server by', 'server time' ), true ) ) {
			$value['at_gmt'] = '2026-11-22T09:12:00Z';
			$value[ 'server by' === $case ? 'by' : 'changed_at_gmt' ] = null;
		}
		if ( 'missing from' === $case ) {
			unset( $value['from'] );
		} elseif ( 'non string from' === $case ) {
			$value['from'] = 123;
		} elseif ( 'null from' === $case ) {
			$value['from'] = null;
		} elseif ( 'array from' === $case ) {
			$value['from'] = array();
		} elseif ( 'no correction stale from' === $case ) {
			$value['from'] = '2026-11-22T09:12:00Z';
		} elseif ( in_array( $case, array( 'stored empty from', 'stored older from' ), true ) ) {
			$value['at_gmt'] = '2026-11-21T09:12:00Z';
			$value['from'] = 'stored empty from' === $case ? '' : '2026-11-22T09:12:00Z';
		}
		$before = $order->get_meta( '_wcpos_sale_day' );
		$before_at = $order->get_meta( '_wcpos_sale_day_at' );
		$notes = $this->noteContents( $order->get_id() );
		$raw = 'invalid json' === $case ? '{' : ( 'array value' === $case ? $value : wp_json_encode( $value ) );
		$payload = $this->saleDayPayload( $raw );
		if ( in_array( $case, array( 'old key', 'server by', 'server time' ), true ) ) {
			// Echoed facts and requests under the old key are stripped, never interpreted.
			$payload['meta_data'][0]['key'] = '_wcpos_sale_day';
		}
		$payload['meta_data'][] = array(
			'key' => '_wcpos_sale_day_at',
			'value' => '123',
		);
		if ( in_array( $case, array( 'reopen', 'reopen pending' ), true ) ) {
			$payload['status'] = 'reopen' === $case ? 'pos-open' : 'pending';
		}

		$result = $this->updateOrder( $order, $payload );

		if ( in_array( $case, array( 'reopen', 'reopen pending' ), true ) ) {
			// The sale is paid, so the reopen is refused (#3184) and its request with it.
			$this->assertInstanceOf( WP_Error::class, $result );
			$this->assertSame( 'wcpos_reopen_paid', $result->get_error_code() );
		} else {
			$this->assertSame( 200, $result->get_status() );
			$this->assertNotContains( '_wcpos_sale_day_request', array_column( $result->get_data()['document']['meta_data'], 'key' ) );
		}
		$after = wc_get_order( $order->get_id() );
		$this->assertSame( $before, $after->get_meta( '_wcpos_sale_day' ) );
		$this->assertSame( $before_at, $after->get_meta( '_wcpos_sale_day_at' ) );
		$this->assertFalse( $after->meta_exists( '_wcpos_sale_day_request' ) );
		$this->assertSame( array(), $this->saleDayRecords( $order->get_id() ) );
		$this->assertSame( $notes, $this->noteContents( $order->get_id() ) );
		foreach ( $GLOBALS['wcpos_sync_test_rest_do_request_calls'] as $request ) {
			if ( 'GET' !== $request->get_method() ) {
				$keys = array_column( $request->get_param( 'meta_data' ) ?? array(), 'key' );
				$this->assertNotContains( '_wcpos_sale_day', $keys );
				$this->assertNotContains( '_wcpos_sale_day_at', $keys );
				$this->assertNotContains( '_wcpos_sale_day_request', $keys );
			}
		}
		if ( 'unchanged' === $case ) {
			// A different day must still apply: ignoring every request is not an unchanged-date guard.
			$result = $this->updateOrder( $after, $this->saleDayPayload( '{"at_gmt":"2026-11-22T09:12:00Z","reason":"A different day","from":"2026-11-23T09:12:00Z"}' ) );
			$this->assertSame( 200, $result->get_status() );
			$this->assertCount( 1, $this->saleDayRecords( $order->get_id() ) );
		}
	}

	public function ignoredSaleDays(): array {
		$cases = array();
		foreach ( array( 'cashier', 'unpaid', 'future', 'malformed', 'not instant', 'empty reason', 'long reason', 'non string reason', 'unchanged', 'reopen', 'invalid json', 'array value', 'reopen pending', 'paid instant', 'markup reason', 'nbsp reason', 'long value', 'server by', 'server time', 'old key', 'missing from', 'non string from', 'null from', 'array from', 'no correction stale from', 'stored empty from', 'stored older from' ) as $case ) {
			$cases[ $case . ' CPT' ] = array( $case, false );
			$cases[ $case . ' HPOS' ] = array( $case, true );
		}
		return $cases;
	}

	/** @dataProvider saleDayStorage */
	public function test_sale_day_failed_record_applies_nothing_and_adds_one_note( bool $hpos ): void {
		$order = $this->saleDayOrder( $hpos );
		$this->seedSaleDaySale( $order );
		$notes = $this->noteContents( $order->get_id() );
		$stuck = static fn( $value, $old ) => $old;
		add_filter( 'pre_update_option_wcpos_fiscal_sequence_sale_day_correction', $stuck, 10, 2 );
		try {
			$result = $this->updateOrder( $order, $this->saleDayPayload( '{"at_gmt":"2026-11-23T09:12:00Z","reason":"Correct sale day","from":""}' ) );
		} finally {
			remove_filter( 'pre_update_option_wcpos_fiscal_sequence_sale_day_correction', $stuck, 10 );
		}
		$this->assertSame( 200, $result->get_status() );
		$this->assertSame( '', wc_get_order( $order->get_id() )->get_meta( '_wcpos_sale_day' ) );
		$this->assertSame( '', wc_get_order( $order->get_id() )->get_meta( '_wcpos_sale_day_at' ) );
		$this->assertSame( array(), $this->saleDayRecords( $order->get_id() ) );
		$new_notes = array_values( array_diff( $this->noteContents( $order->get_id() ), $notes ) );
		$this->assertSame( array( 'POS sale day change was not applied because its change record could not be written. Try again.' ), $new_notes );
	}

	/** @dataProvider saleDayStorage */
	public function test_sale_day_meta_only_push_waits_for_order_lock( bool $hpos ): void {
		$order = $this->saleDayOrder( $hpos );
		$this->seedSaleDaySale( $order );
		$notes = $this->noteContents( $order->get_id() );
		$lock = new \WCPOS\WooCommercePOS\Payments\Contract\Order_Lock();
		$this->assertTrue( $lock->acquire( $order->get_id() ) );
		try {
			$result = $this->updateOrder( $order, $this->saleDayPayload( '{"at_gmt":"2026-11-23T09:12:00Z","reason":"Correct sale day","from":""}' ) );
		} finally {
			$lock->release( $order->get_id() );
		}
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'woo_rxdb_sync_record_locked', $result->get_error_code() );
		$this->assertSame( '', wc_get_order( $order->get_id() )->get_meta( '_wcpos_sale_day' ) );
		$this->assertSame( $notes, $this->noteContents( $order->get_id() ) );
		$this->assertSame( array(), $this->saleDayRecords( $order->get_id() ) );
	}

	/** @dataProvider saleDayUncompleted */
	public function test_sale_day_without_completion_is_ignored( bool $hpos, bool $partial ): void {
		$order = $this->saleDayOrder( $hpos, 'shop_manager', $partial ? 'pos-partial' : 'completed' );
		if ( $partial ) {
			$order->set_total( '100.00' );
			$order->save();
			\WCPOS\WooCommercePOS\Tests\Helpers\Ledger_Seed::rows(
				$order,
				array(
					array(
						'id' => wp_generate_uuid4(),
						'method_id' => 'pos_cash',
						'capture_mode' => 'manual',
						'amount' => '1.00',
						'currency' => $order->get_currency(),
						'status' => 'captured',
					),
				),
				false
			);
		} else {
			$order->set_created_via( 'checkout' );
			$order->save();
		}
		$this->assertNull( Completion_History::of( $order )->latest() );
		$this->assertNotNull( $order->get_date_paid() );
		$notes = $this->noteContents( $order->get_id() );
		$result = $this->updateOrder( $order, $this->saleDayPayload( '{"at_gmt":"2026-11-23T09:12:00Z","reason":"Correct sale day","from":""}' ) );
		$this->assertSame( 200, $result->get_status() );
		$this->assertSame( '', wc_get_order( $order->get_id() )->get_meta( '_wcpos_sale_day' ) );
		$this->assertSame( '', wc_get_order( $order->get_id() )->get_meta( '_wcpos_sale_day_at' ) );
		$this->assertSame( $notes, $this->noteContents( $order->get_id() ) );
		$this->assertSame( array(), $this->saleDayRecords( $order->get_id() ) );
	}

	public function saleDayUncompleted(): array {
		return array(
			'partial CPT' => array( false, true ),
			'partial HPOS' => array( true, true ),
			'web CPT' => array( false, false ),
			'web HPOS' => array( true, false ),
		);
	}

	/** @dataProvider saleDayReopens */
	public function test_sale_day_correction_stays_when_a_reopen_of_the_paid_sale_is_refused_for_any_user( bool $hpos, string $role, string $status ): void {
		$order = $this->saleDayOrder( $hpos, $role );
		$this->seedSaleDaySale( $order );
		$order->update_meta_data( '_wcpos_sale_day', '{"at_gmt":"2026-11-23T09:12:00Z","reason":"Previous correction","by":1}' );
		$order->update_meta_data( '_wcpos_sale_day_at', '1795425120' );
		$order->save();
		$result = $this->updateOrder( $order, array( 'status' => $status ) );
		// A paid sale is refunded, not reopened (#3184): its completion, and the correction with it, stay.
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'wcpos_reopen_paid', $result->get_error_code() );
		$after = wc_get_order( $order->get_id() );
		$this->assertSame( 'completed', $after->get_status() );
		$this->assertSame( '{"at_gmt":"2026-11-23T09:12:00Z","reason":"Previous correction","by":1}', $after->get_meta( '_wcpos_sale_day' ) );
		$this->assertSame( '1795425120', $after->get_meta( '_wcpos_sale_day_at' ) );
		$this->assertSame( array(), $this->saleDayRecords( $order->get_id() ) );
		$this->assertSame( array(), array_values( array_filter( $this->noteContents( $order->get_id() ), static fn( $note ) => false !== strpos( $note, 'POS sale day' ) ) ) );
	}

	/** @dataProvider saleDayStorage */
	public function test_sale_day_on_a_reopened_sale_is_ignored( bool $hpos ): void {
		$order = $this->saleDayOrder( $hpos );
		$this->seedSaleDaySale( $order );
		wc_get_order( $order->get_id() )->update_status( 'pos-open' ); // Reopened directly: the push lane refuses a paid sale (#3184).
		$result = $this->updateOrder( wc_get_order( $order->get_id() ), $this->saleDayPayload( '{"at_gmt":"2026-11-23T09:12:00Z","reason":"Correct sale day","from":""}' ) );
		$this->assertSame( 200, $result->get_status() );
		$after = wc_get_order( $order->get_id() );
		$this->assertSame( '', $after->get_meta( '_wcpos_sale_day' ) );
		$this->assertSame( array(), $this->saleDayRecords( $order->get_id() ) );
	}

	/** @dataProvider saleDayStorage */
	public function test_sale_day_correction_leaves_when_its_completion_is_reopened( bool $hpos ): void {
		$order = $this->saleDayOrder( $hpos );
		$this->seedSaleDaySale( $order );
		$order->update_meta_data( '_wcpos_sale_day', '{"at_gmt":"2026-11-23T09:12:00Z","reason":"Previous correction","by":1}' );
		$order->update_meta_data( '_wcpos_sale_day_at', '1795425120' );
		$order->save();
		// The one place every reopen passes through, whichever entry point changed the status.
		\WCPOS\WooCommercePOS\Payments\Contract\Completion_Stamp::reopen( wc_get_order( $order->get_id() ) );
		$after = wc_get_order( $order->get_id() );
		$this->assertSame( '', $after->get_meta( '_wcpos_sale_day' ) );
		$this->assertSame( '', $after->get_meta( '_wcpos_sale_day_at' ) );
	}

	public function saleDayReopens(): array {
		return array(
			'manager CPT' => array( false, 'shop_manager', 'pos-open' ),
			'manager HPOS' => array( true, 'shop_manager', 'pos-open' ),
			'cashier CPT' => array( false, 'cashier', 'pending' ),
			'cashier HPOS' => array( true, 'cashier', 'pending' ),
		);
	}

	/** @dataProvider saleDayStorage */
	public function test_sale_day_stored_array_supplies_previous_instant( bool $hpos ): void {
		$order = $this->saleDayOrder( $hpos );
		$this->seedSaleDaySale( $order );
		$order->update_meta_data( '_wcpos_sale_day', array( 'at_gmt' => '2026-11-22T09:12:00Z' ) );
		$order->save();
		$result = $this->updateOrder( $order, $this->saleDayPayload( '{"at_gmt":"2026-11-23T09:12:00Z","reason":"Correct sale day","from":"2026-11-22T09:12:00Z"}' ) );
		$this->assertSame( 200, $result->get_status() );
		$records = $this->saleDayRecords( $order->get_id() );
		$this->assertCount( 1, $records );
		$this->assertSame( '2026-11-22T09:12:00Z', $records[0]['payload']['changes'][0]['from'] );
	}

	public function test_sale_day_slow_record_keeps_one_change_time(): void {
		$order = $this->saleDayOrder( false );
		$this->seedSaleDaySale( $order );
		$slow = static function ( $value ) {
			usleep( 1100000 );
			return $value;
		};
		add_filter( 'pre_update_option_wcpos_fiscal_sequence_sale_day_correction', $slow );
		try {
			$result = $this->updateOrder( $order, $this->saleDayPayload( '{"at_gmt":"2026-11-23T09:12:00Z","reason":"Correct sale day","from":""}' ) );
		} finally {
			remove_filter( 'pre_update_option_wcpos_fiscal_sequence_sale_day_correction', $slow );
		}
		$this->assertSame( 200, $result->get_status() );
		$stored = json_decode( wc_get_order( $order->get_id() )->get_meta( '_wcpos_sale_day' ), true );
		$records = $this->saleDayRecords( $order->get_id() );
		$this->assertSame( strtotime( $stored['changed_at_gmt'] ), strtotime( $records[0]['payload']['changed_at_gmt'] . ' UTC' ) );
	}

	public function test_sale_day_retry_keeps_the_reused_records_change_time(): void {
		$order = $this->saleDayOrder( false );
		$this->seedSaleDaySale( $order );
		// The record of an earlier attempt whose order save failed.
		$this->assertTrue( \WCPOS\WooCommercePOS\Services\Fiscal_Record_Writers::instance()->record_sale_day_correction( $order, get_current_user_id(), '2026-11-24T01:00:00Z', '2026-11-23T09:12:00Z', 'Correct sale day', '2026-11-24 10:11:12' ) );
		$result = $this->updateOrder( $order, $this->saleDayPayload( '{"at_gmt":"2026-11-23T09:12:00Z","reason":"Correct sale day","from":""}' ) );
		$this->assertSame( 200, $result->get_status() );
		$stored = json_decode( wc_get_order( $order->get_id() )->get_meta( '_wcpos_sale_day' ), true );
		$this->assertCount( 1, $this->saleDayRecords( $order->get_id() ) );
		$this->assertSame( '2026-11-24T10:11:12Z', $stored['changed_at_gmt'] );
	}

	/** @dataProvider saleDayRequestOrigins */
	public function test_sale_day_matching_request_applies_once_and_is_never_stored( bool $hpos, string $from ): void {
		$order = $this->saleDayOrder( $hpos );
		$this->seedSaleDaySale( $order );
		if ( '' !== $from ) {
			$order->update_meta_data( '_wcpos_sale_day', wp_json_encode( array( 'at_gmt' => $from ) ) );
			$order->update_meta_data( '_wcpos_sale_day_at', (string) strtotime( $from ) );
			$order->save();
		}
		$notes = $this->noteContents( $order->get_id() );
		$payload = $this->saleDayPayload(
			wp_json_encode(
				array(
					'at_gmt' => '2026-11-21T09:12:00Z',
					'reason' => 'Correct sale day',
					'from' => $from,
					// These are no longer refusal markers, but remain server-derived in the fact.
					'by' => -1,
					'changed_at_gmt' => '2000-01-01T00:00:00Z',
				)
			)
		);
		$stored = null;
		for ( $attempt = 0; $attempt < 2; ++$attempt ) {
			$result = $this->updateOrder( wc_get_order( $order->get_id() ), $payload );
			$this->assertSame( 200, $result->get_status() );
			$after = wc_get_order( $order->get_id() );
			$fact = json_decode( $after->get_meta( '_wcpos_sale_day' ), true );
			$this->assertSame( '2026-11-21T09:12:00Z', $fact['at_gmt'] );
			$this->assertSame( get_current_user_id(), $fact['by'] );
			$this->assertNotSame( '2000-01-01T00:00:00Z', $fact['changed_at_gmt'] );
			$this->assertArrayNotHasKey( 'from', $fact );
			if ( null !== $stored ) {
				$this->assertSame( $stored, $fact );
			}
			$stored = $fact;
			$this->assertFalse( $after->meta_exists( '_wcpos_sale_day_request' ) );
			$this->assertNotContains( '_wcpos_sale_day_request', array_column( $result->get_data()['document']['meta_data'], 'key' ) );
			$returned = Meta_Normalizer::decode_to_array( $this->metaValue( $result->get_data()['document'], '_wcpos_sale_day' ) );
			$this->assertSame( $fact['at_gmt'], $returned['at_gmt'] ?? null );
			$this->assertCount( 1, $this->saleDayRecords( $order->get_id() ) );
			$this->assertCount( count( $notes ) + 1, $this->noteContents( $order->get_id() ) );
		}
	}

	public function saleDayRequestOrigins(): array {
		return array(
			'uncorrected CPT' => array( false, '' ),
			'uncorrected HPOS' => array( true, '' ),
			'corrected CPT' => array( false, '2026-11-22T09:12:00Z' ),
			'corrected HPOS' => array( true, '2026-11-22T09:12:00Z' ),
		);
	}

	public function saleDayStorage(): array {
		return array(
			'CPT' => array( false ),
			'HPOS' => array( true ),
		);
	}

	/** Store identifiers must survive the caller and the fiscal payload unchanged. */
	public function test_completed_store_reassignment_preserves_non_numeric_identifiers(): void {
		$order = OrderHelper::create_order();
		$order->set_status( 'completed' );
		$order->update_meta_data( '_pos_store', 'store-a' );
		$order->save();
		$this->seedAttributionSale( $order );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$result = $this->updateOrder(
			$order,
			array(
				'meta_data' => array(
					array(
						'key' => '_pos_store',
						'value' => 'store-b',
					),
				),
			)
		);

		$this->assertSame( 200, $result->get_status() );
		$this->assertSame( 'store-b', wc_get_order( $order->get_id() )->get_meta( '_pos_store' ) );
		$records = ( new Fiscal_Record_Store() )->list(
			array(
				'order_id' => $order->get_id(),
				'type' => 'reattribution',
			)
		);
		$this->assertCount( 1, $records );
		$this->assertSame(
			array(
				array(
					'field' => 'store',
					'from' => 'store-a',
					'to' => 'store-b',
				),
			),
			$records[0]['payload']['changes']
		);
		$this->assertNull( $records[0]['store_id'] );
	}

	/**
	 * A refused record preserves attribution and lets the same push be retried.
	 *
	 * @dataProvider failed_attribution_changes
	 * @param string $field Attribution to change.
	 * @param string $old_store Previous store, including an unfilled store.
	 * @param bool   $hpos Whether HPOS is authoritative.
	 */
	public function test_reassignment_failed_record_preserves_attribution_and_retry_writes_once( string $field, string $old_store, bool $hpos ): void {
		if ( $hpos ) {
			add_filter( 'wc_allow_changing_orders_storage_while_sync_is_pending', '__return_true' );
			$this->setup_cot();
			$this->disable_cot_sync();
			$this->attributionHpos = true;
		}
		$actor = self::factory()->user->create_and_get(
			array(
				'role' => 'administrator',
				'display_name' => 'Change Actor',
			)
		);
		$actor->add_cap( 'reassign_woocommerce_pos_sales' );
		$old_id = self::factory()->user->create( array( 'display_name' => 'Old Cashier' ) );
		$order = OrderHelper::create_order();
		$order->set_status( 'completed' );
		$order->update_meta_data( '_pos_user', (string) $old_id );
		$order->update_meta_data( '_pos_store', $old_store );
		$order->save();
		$this->seedAttributionSale( $order );
		wp_set_current_user( $actor->ID );
		$meta = array();
		if ( 'store' !== $field ) {
			$meta[] = array(
				'key' => '_pos_user',
				'value' => (string) $actor->ID,
			);
		}
		if ( 'cashier' !== $field ) {
			$meta[] = array(
				'key' => '_pos_store',
				'value' => 'store-b',
			);
		}
		$payload = array( 'meta_data' => $meta );
		$before_notes = wp_list_pluck( wc_get_order_notes( array( 'order_id' => $order->get_id() ) ), 'id' );
		$stuck = static fn( $value, $old ) => $old;
		add_filter( 'pre_update_option_wcpos_fiscal_sequence_reattribution', $stuck, 10, 2 );
		try {
			$result = $this->updateOrder( $order, $payload );
		} finally {
			remove_filter( 'pre_update_option_wcpos_fiscal_sequence_reattribution', $stuck, 10 );
		}

		$this->assertSame( 200, $result->get_status() );
		$after = wc_get_order( $order->get_id() );
		$this->assertSame( (string) $old_id, $after->get_meta( '_pos_user' ) );
		$this->assertSame( $old_store, (string) $after->get_meta( '_pos_store' ) );
		$this->assertSame( (string) $old_id, (string) $this->metaValue( $result->get_data()['document'], '_pos_user' ) );
		$this->assertSame( $old_store, (string) $this->metaValue( $result->get_data()['document'], '_pos_store' ) );
		$notes = wc_get_order_notes( array( 'order_id' => $order->get_id() ) );
		$notes = array_filter( $notes, static fn( $note ) => ! in_array( $note->id, $before_notes, true ) );
		$this->assertCount( 1, $notes );
		$note = reset( $notes );
		$this->assertSame( 'POS cashier or store change was not applied because its change record could not be written. Try again.', $note->content );
		$this->assertSame( 'Change Actor', $note->added_by );
		$store = new Fiscal_Record_Store();
		$query = array(
			'order_id' => $order->get_id(),
			'type' => 'reattribution',
		);
		$this->assertSame( array(), $store->list( $query ) );

		$result = $this->updateOrder( $after, $payload );

		$this->assertSame( 200, $result->get_status() );
		$after = wc_get_order( $order->get_id() );
		$this->assertSame( (string) ( 'store' === $field ? $old_id : $actor->ID ), $after->get_meta( '_pos_user' ) );
		$this->assertSame( 'cashier' === $field ? $old_store : 'store-b', $after->get_meta( '_pos_store' ) );
		$this->assertCount( 1, $store->list( $query ) );
	}

	/** Failure coverage for both storage engines and an early fill of an empty store. */
	public function failed_attribution_changes(): array {
		return array(
			'cashier posts' => array( 'cashier', 'store-a', false ),
			'cashier HPOS' => array( 'cashier', 'store-a', true ),
			'store posts' => array( 'store', 'store-a', false ),
			'store HPOS' => array( 'store', 'store-a', true ),
			'empty store' => array( 'store', '', false ),
			'both' => array( 'both', 'store-a', false ),
		);
	}

	public function test_completed_store_reassignment_preserves_totals_and_line_taxes(): void {
		// Arrange: non-zero stored taxes must not be recalculated for the new store.
		$order = OrderHelper::create_order();
		foreach ( $order->get_items() as $item ) {
			$item->set_taxes(
				array(
					'total' => array( 1 => '2.34' ),
					'subtotal' => array( 1 => '2.34' ),
				)
			);
			$item->save();
		}
		$order->set_cart_tax( '2.34' );
		$order->set_total( '12.34' );
		$order->set_status( 'completed' );
		$order->update_meta_data( '_pos_store', '12' );
		$order->save();
		$this->seedAttributionSale( $order );
		$before = wc_get_order( $order->get_id() );
		$taxes = array_map( static fn( $item ) => $item->get_taxes(), $before->get_items() );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		// Act.
		$result = $this->updateOrder(
			$order,
			array(
				'meta_data' => array(
					array(
						'key' => '_pos_store',
						'value' => '13',
					),
				),
			)
		);

		// Assert.
		$after = wc_get_order( $order->get_id() );
		$this->assertSame( 200, $result->get_status() );
		$this->assertSame( '13', $after->get_meta( '_pos_store' ) );
		$this->assertSame( $before->get_total(), $after->get_total() );
		$this->assertSame( $before->get_total_tax(), $after->get_total_tax() );
		$this->assertSame( $taxes, array_map( static fn( $item ) => $item->get_taxes(), $after->get_items() ) );
		$records = ( new Fiscal_Record_Store() )->list(
			array(
				'order_id' => $order->get_id(),
				'type' => 'reattribution',
			)
		);
		$this->assertCount( 1, $records );
		$this->assertSame(
			array(
				array(
					'field' => 'store',
					'from' => '12',
					'to' => '13',
				),
			),
			$records[0]['payload']['changes']
		);
		$this->assertSame( 13, $records[0]['store_id'] );
	}

	public function test_creator_anchor_survives_reassignment_and_forgery(): void {
		// 2026-08-07 ruling: `_pos_user` is reassignable (park/reopen), so the
		// CREATOR is anchored once in `_pos_user_created` and never rewritten —
		// not by a reassigning update, and not by a forged payload value (it is
		// a SERVER_META_KEY, stripped from every forwarded body).
		$creator_id = self::factory()->user->create( array( 'display_name' => 'Ringer' ) );
		$claimer_id = self::factory()->user->create(
			array(
				'display_name' => 'Closer',
				'role'         => 'administrator',
			)
		);
		$order = OrderHelper::create_order();
		$order->update_meta_data( '_pos_user', (string) $creator_id );
		$order->update_meta_data( '_pos_user_created', (string) $creator_id );
		$order->save();
		wp_set_current_user( $claimer_id );

		$this->updateOrder(
			$order,
			array(
				'meta_data' => array(
					array(
						'key'   => '_pos_user',
						'value' => (string) $claimer_id,
					),
					array(
						'key'   => '_pos_user_created',
						'value' => (string) $claimer_id,
					),
				),
			)
		);

		$reread = wc_get_order( $order->get_id() );
		$this->assertSame( (string) $claimer_id, $reread->get_meta( '_pos_user' ), 'Reassignment moves _pos_user.' );
		$this->assertSame( (string) $creator_id, $reread->get_meta( '_pos_user_created' ), 'The creator anchor must survive reassignment and forgery.' );
	}

	public function test_order_update_silently_ignores_different_cashier_user(): void {
		$old_id = self::factory()->user->create( array( 'display_name' => 'Current Cashier' ) );
		$other_id = self::factory()->user->create( array( 'display_name' => 'Other Cashier' ) );
		$actor_id = self::factory()->user->create(
			array(
				'display_name' => 'Actor',
				'role'         => 'administrator',
			)
		);
		$order = OrderHelper::create_order();
		$order->update_meta_data( '_pos_user', (string) $old_id );
		$order->save();
		wp_set_current_user( $actor_id );

		$this->updateOrder(
			$order,
			array(
				'meta_data' => array(
					array(
						'key'   => '_pos_user',
						'value' => (string) $other_id,
					),
				),
			)
		);

		$this->assertSame( (string) $old_id, wc_get_order( $order->get_id() )->get_meta( '_pos_user' ) );
		$this->assertCount( 0, array_filter( $this->noteContents( $order->get_id() ), static fn( $note ) => 0 === strpos( $note, 'POS cashier changed' ) ) );
	}

	public function test_order_update_meta_id_targeting_cannot_rename_audit_rows(): void {
		// WooCommerce resolves a meta_data entry by `id` BEFORE `key` and overwrites both,
		// so an id-addressed entry under a harmless key would rename the audit row away.
		$old_id = self::factory()->user->create( array( 'display_name' => 'Original Cashier' ) );
		$actor_id = self::factory()->user->create(
			array(
				'display_name' => 'Actor',
				'role'         => 'administrator',
			)
		);
		$order = OrderHelper::create_order();
		$order->update_meta_data( '_pos_user', (string) $old_id );
		$order->save();
		wp_set_current_user( $actor_id );

		$user_meta_id = 0;
		foreach ( $order->get_meta_data() as $meta ) {
			$data = $meta->get_data();
			if ( '_pos_user' === $data['key'] ) {
				$user_meta_id = (int) $data['id'];
			}
		}
		$this->assertGreaterThan( 0, $user_meta_id );

		$this->updateOrder(
			$order,
			array(
				'meta_data' => array(
					array(
						'id'    => $user_meta_id,
						'key'   => '_x',
						'value' => '1',
					),
				),
			)
		);

		$updated = wc_get_order( $order->get_id() );
		$this->assertSame( (string) $old_id, $updated->get_meta( '_pos_user' ) );
		$this->assertSame( '', $updated->get_meta( '_x' ) );
	}

	public function test_order_update_reassigns_store_and_adds_change_note(): void {
		$old_store = self::factory()->post->create(
			array(
				'post_type'  => 'wcpos_store',
				'post_title' => 'Old Store',
			)
		);
		$new_store = self::factory()->post->create(
			array(
				'post_type'  => 'wcpos_store',
				'post_title' => 'New Store',
			)
		);
		$order = OrderHelper::create_order();
		$order->update_meta_data( '_pos_store', (string) $old_store );
		$order->save();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$this->updateOrder(
			$order,
			array(
				'meta_data' => array(
					array(
						'key'   => '_pos_store',
						'value' => (string) $new_store,
					),
				),
			)
		);

		$this->assertSame( (string) $new_store, wc_get_order( $order->get_id() )->get_meta( '_pos_store' ) );
		$this->assertContains( 'POS store changed from Old Store to New Store.', $this->noteContents( $order->get_id() ) );
	}

	public function test_order_reopen_suppresses_reassignment_notes(): void {
		$old_user = self::factory()->user->create( array( 'display_name' => 'Old Cashier' ) );
		$new_user = self::factory()->user->create(
			array(
				'display_name' => 'Reopening Cashier',
				'role'         => 'administrator',
			)
		);
		$old_store = self::factory()->post->create(
			array(
				'post_type'  => 'wcpos_store',
				'post_title' => 'Old Store',
			)
		);
		$new_store = self::factory()->post->create(
			array(
				'post_type'  => 'wcpos_store',
				'post_title' => 'Reopen Store',
			)
		);
		$order = OrderHelper::create_order();
		$order->set_status( 'completed' );
		$order->update_meta_data( '_pos_user', (string) $old_user );
		$order->update_meta_data( '_pos_store', (string) $old_store );
		$order->save();
		$order->set_date_paid( null ); // No money taken: a paid sale is refunded, not reopened (#3184).
		$order->save();
		$this->seedAttributionSale( $order );
		wp_set_current_user( $new_user );

		$this->updateOrder(
			$order,
			array(
				'status'    => 'pos-open',
				'meta_data' => array(
					array(
						'key'   => '_pos_user',
						'value' => (string) $new_user,
					),
					array(
						'key'   => '_pos_store',
						'value' => (string) $new_store,
					),
				),
			)
		);

		$this->assertSame(
			array(),
			( new Fiscal_Record_Store() )->list(
				array(
					'order_id' => $order->get_id(),
					'type' => 'reattribution',
				)
			)
		);
		$this->assertSame( (string) $new_user, wc_get_order( $order->get_id() )->get_meta( '_pos_user' ) );
		$notes = $this->noteContents( $order->get_id() );
		$this->assertCount( 1, array_filter( $notes, static fn( $note ) => 0 === strpos( $note, 'Order re-opened via POS' ) ) );
		$this->assertCount( 0, array_filter( $notes, static fn( $note ) => 0 === strpos( $note, 'POS cashier changed' ) ) );
		$this->assertCount( 0, array_filter( $notes, static fn( $note ) => 0 === strpos( $note, 'POS store changed' ) ) );
	}

	public function test_order_update_changing_customer_adds_pos_note(): void {
		$old_customer = self::factory()->user->create( array( 'display_name' => 'Old Customer' ) );
		$new_customer = self::factory()->user->create( array( 'display_name' => 'New Customer' ) );
		$order = OrderHelper::create_order();
		$order->set_customer_id( $old_customer );
		$order->save();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$this->updateOrder( $order, array( 'customer_id' => $new_customer ) );

		$this->assertContains( 'Customer changed from Old Customer to New Customer via WCPOS.', $this->noteContents( $order->get_id() ) );
	}

	public function test_non_order_create_persists_no_audit_meta(): void {
		$store = new Fake_Mutation_Store();
		$cashier_id = self::factory()->user->create();
		wp_set_current_user( $cashier_id );
		$this->setRestResponse( array( 'id' => 4242 ), 201 );
		$this->push( $store ); // default collection = customers (id_type 'user')

		$this->assertSame( array(), $store->auditMeta ); // not an order → no audit-meta write
	}

	public function test_order_audit_validates_till_values_cash_numeric_store_is_an_identifier(): void {
		// Till meta bypasses wc/v3 validation. Cash AMOUNTS must be numeric (a malformed one is
		// dropped). _pos_store is an IDENTIFIER — the store-scope model allows a uuid/slug — so a
		// non-numeric store id is preserved.
		$store = new Fake_Mutation_Store();
		$store->resolveResults = array( 0, 900 );
		$cashier_id = self::factory()->user->create();
		wp_set_current_user( $cashier_id );
		$GLOBALS['wcpos_sync_test_rest_do_request_queue'] = array(
			new WP_REST_Response( array( 'id' => 900 ), 201 ),
			new WP_REST_Response( array( 'id' => 900 ), 200 ),
		);

		$this->push(
			$store,
			array(
				'collection' => 'orders',
				'payload'    => array(
					'meta_data' => array(
						array(
							'key' => Pos_Uuid::META_KEY,
							'value' => self::REC,
						),
						array(
							'key' => '_pos_store',
							'value' => 'store-uuid-abc',
						),         // identifier → kept
						array(
							'key' => '_pos_cash_amount_tendered',
							'value' => 'not-a-num',
						), // bad amount → dropped
						array(
							'key' => '_pos_cash_change',
							'value' => '5.00',
						),             // valid amount → kept
					),
				),
			)
		);

		$meta = $store->auditMeta[0]['meta'];
		$this->assertSame( 'store-uuid-abc', $meta['_pos_store'] );          // string store id preserved
		$this->assertArrayNotHasKey( '_pos_cash_amount_tendered', $meta );   // non-numeric amount dropped
		$this->assertSame( '5.00', $meta['_pos_cash_change'] );              // numeric amount kept
		$this->assertSame( (string) $cashier_id, $meta['_pos_user'] );
	}

	public function test_order_update_strips_audit_meta_from_the_forwarded_body(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$order = OrderHelper::create_order();
		$order->update_meta_data( '_woocommerce_pos_version', 'trusted-version' );
		$order->update_meta_data( '_wcpos_receipt_print_count', 2 );
		$order->save();

		$result = $this->updateOrder(
			$order,
			array(
				'status'      => 'on-hold',
				'created_via' => 'online',
				'meta_data'   => array(
					array(
						'key'   => '_pos_user',
						'value' => '999',
					),
					array(
						'key'   => '_pos_store',
						'value' => '5',
					),
					array(
						'key'   => '_woocommerce_pos_version',
						'value' => 'forged-version',
					),
					array(
						'key'   => '_wcpos_receipt_print_count',
						'value' => '999',
					),
					array(
						'key'   => 'custom',
						'value' => 'keep',
					),
				),
			)
		);
		$this->assertSame( 200, $result->get_status() );

		$put = null;
		foreach ( $GLOBALS['wcpos_sync_test_rest_do_request_calls'] as $call ) {
			if ( 'PUT' === $call->get_method() ) {
				$put = $call;
				break; }
		}
		$this->assertNotNull( $put );
		$body = $put->get_body_params();
		$keys = array_map( static fn( $entry ) => $entry['key'], $body['meta_data'] );
		$this->assertNotContains( '_pos_user', $keys );
		$this->assertNotContains( '_pos_store', $keys );
		$this->assertNotContains( '_woocommerce_pos_version', $keys );
		$this->assertNotContains( '_wcpos_receipt_print_count', $keys );
		$this->assertSame( 2, (int) wc_get_order( $order->get_id() )->get_meta( '_wcpos_receipt_print_count' ) );
		$this->assertContains( 'custom', $keys );
		$this->assertArrayNotHasKey( 'created_via', $body );
		$this->assertSame( 'trusted-version', wc_get_order( $order->get_id() )->get_meta( '_woocommerce_pos_version' ) );
	}


	public function test_malformed_order_meta_data_passes_through_to_woo_validation(): void {
		// A non-array meta_data must NOT be silently replaced with [] — it passes through so wc/v3's
		// schema validation rejects it, rather than finalizing a write with metadata discarded.
		$store = new Fake_Mutation_Store();
		$store->resolveResults = array( 0, 900 );
		$this->setRestResponse( array( 'id' => 900 ), 201 );

		$this->push(
			$store,
			array(
				'collection' => 'orders',
				'payload'    => array( 'meta_data' => 'not-an-array' ),
			)
		);

		$body = $GLOBALS['wcpos_sync_test_rest_do_request_calls'][0]->get_body_params();
		$this->assertSame( 'not-an-array', $body['meta_data'] ); // untouched → wc/v3 validates + rejects
	}

	public function test_order_audit_tolerates_a_malformed_meta_key_without_fataling(): void {
		// A meta_data entry whose `key` is an array/object must not be used as an array offset
		// (PHP fatal) — it's skipped, and well-formed entries still process.
		$store = new Fake_Mutation_Store();
		$store->resolveResults = array( 0, 900 );
		$cashier_id = self::factory()->user->create();
		wp_set_current_user( $cashier_id );
		$GLOBALS['wcpos_sync_test_rest_do_request_queue'] = array(
			new WP_REST_Response( array( 'id' => 900 ), 201 ),
			new WP_REST_Response( array( 'id' => 900 ), 200 ),
		);

		$this->push(
			$store,
			array(
				'collection' => 'orders',
				'payload'    => array(
					'meta_data' => array(
						array(
							'key' => array( 'nested' ),
							'value' => 'x',
						), // malformed key → skipped, no fatal
						array(
							'key' => '_pos_store',
							'value' => '3',
						),
					),
				),
			)
		);

		$this->assertSame( '3', $store->auditMeta[0]['meta']['_pos_store'] ); // well-formed entry still processed
	}

	public function test_born_twice_order_create_restamps_audit_meta(): void {
		// A retry after a crash that persisted the order but not (all of) its audit meta hits the
		// born-twice guard; it must re-stamp so the recovered order still carries the audit trail.
		$store = new Fake_Mutation_Store();
		$cashier_id = self::factory()->user->create();
		wp_set_current_user( $cashier_id );
		// The repair touches only the caller's own POS order, so the existing order is a real one.
		$order = new \WC_Order();
		$order->set_created_via( 'woocommerce-pos' );
		$order->update_meta_data( '_pos_user', (string) $cashier_id );
		$order->save();
		$order_id = $order->get_id();
		$store->resolve = $order_id; // order already exists → born-twice path (no POST)
		$this->setRestResponse( array( 'id' => $order_id ), 200 );

		$this->push(
			$store,
			array(
				'collection' => 'orders',
				'payload'    => array(
					'meta_data' => array(
						array(
							'key' => Pos_Uuid::META_KEY,
							'value' => self::REC,
						),
						array(
							'key' => '_pos_store',
							'value' => '3',
						),
					),
				),
			)
		);

		$this->assertCount( 1, $store->auditMeta );
		$this->assertSame( $order_id, $store->auditMeta[0]['id'] );
		$this->assertSame( 'woocommerce-pos', $store->auditMeta[0]['created_via'] );
		$this->assertSame( (string) $cashier_id, $store->auditMeta[0]['meta']['_pos_user'] );
		$this->assertArrayNotHasKey( '_woocommerce_pos_version', $store->auditMeta[0]['meta'] );
		$this->assertSame( '3', $store->auditMeta[0]['meta']['_pos_store'] );
	}

	public function test_apply_runs_inside_the_per_record_lock(): void {
		// F1: the read-current → compare → forward critical section must be serialised per
		// record, so the resolve (the first thing apply does) falls between acquire and release.
		$store = new Fake_Mutation_Store();
		$store->resolve = 10;
		$this->setRestResponse(
			array(
				'id' => 10,
				'email' => 'a@b.c',
			),
			200
		);
		$this->push( $store, array( 'operation' => 'update' ) ); // null baseRevision → blind update proceeds
		$this->assertSame( array( 'acquire', 'resolve', 'release' ), $store->lockTrace );
	}

	public function test_record_lock_unavailable_returns_409_without_applying(): void {
		// Another writer holds the record past the lock timeout → don't apply (which could
		// lose an update); release the reservation so the client retries.
		$store = new Fake_Mutation_Store();
		$store->recordLockOk = false;
		$store->resolve = 10;
		$result = $this->push( $store, array( 'operation' => 'update' ) );
		$this->assertSame( 409, $result->get_status() );
		$this->assertSame( 'woo_rxdb_sync_record_locked', $result->get_data()['code'] );
		$this->assertSame( array( self::MID ), $store->released ); // reservation released for a retry
		$this->assertSame( array( 'acquire' ), $store->lockTrace ); // apply never ran, lock never (needed) releasing
		$this->assertEmpty( $GLOBALS['wcpos_sync_test_rest_do_request_calls'] ?? array() );
	}

	public function test_orders_are_accepted_on_the_generic_surface_and_keyed_as_an_order(): void {
		$store = new Fake_Mutation_Store(); // resolve=0 ⇒ a fresh create
		$store->resolveResults = array( 0, 7001 ); // no existing order, then uuid resolves after persist_uuid()
		$this->setRestResponse(
			array(
				'id' => 7001,
				'status' => 'processing',
			),
			201
		);
		$result = $this->push( $store, array( 'collection' => 'orders' ) );
		$this->assertSame( 201, $result->get_status() );
		$this->assertSame( 7001, $result->get_data()['document']['id'] );
		$this->assertSame( self::REC, $this->metaUuid( $result->get_data()['document'] ) ); // uuid reflected on the order doc
		$this->assertSame( 'order', $store->persisted[0]['id_type'] ); // dispatched as an HPOS order, NOT a post
		$this->assertSame( array( self::MID => 7001 ), $store->finalized );
	}

	public function test_order_create_response_carries_pos_links(): void {
		$order = OrderHelper::create_order();
		$store = new Fake_Mutation_Store();
		$store->resolveResults = array( 0, $order->get_id() );
		$this->setRestResponse(
			array(
				'id'     => $order->get_id(),
				'status' => $order->get_status(),
			),
			201
		);

		$result = $this->push( $store, array( 'collection' => 'orders' ) );

		$this->assertSame(
			add_query_arg(
				array(
					'pay_for_order' => true,
					'key'           => $order->get_order_key(),
				),
				wcpos_checkout_url( 'order-pay/' . $order->get_id() )
			),
			$result->get_data()['document']['links']['payment'][0]['href']
		);
		$this->assertSame(
			add_query_arg(
				array( 'key' => $order->get_order_key() ),
				wcpos_checkout_url( 'wcpos-receipt/' . $order->get_id() )
			),
			$result->get_data()['document']['links']['receipt'][0]['href']
		);
	}

	public function test_order_create_fails_closed_when_uuid_stamp_cannot_be_verified(): void {
		$store = new Fake_Mutation_Store();
		$store->resolveResults = array( 0, 0 ); // no existing order, and still not resolvable after persist_uuid()
		$this->setRestResponse(
			array(
				'id' => 7001,
				'status' => 'processing',
			),
			201
		);

		$result = $this->push( $store, array( 'collection' => 'orders' ) );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'woo_rxdb_sync_identity_persistence_failed', $result->get_error_code() );
		$this->assertSame( 500, $result->get_error_data()['status'] );
		$this->assertSame(
			array(
				array(
					'id_type' => 'order',
					'id' => 7001,
					'uuid' => self::REC,
				),
			),
			$store->persisted
		);
		$this->assertSame( array(), $store->finalized );
		$this->assertSame( array( self::MID => 7001 ), $store->poisoned );
		$this->assertSame( array(), $store->released );
	}

	public function test_orders_update_with_a_stale_revision_conflicts(): void {
		$store = new Fake_Mutation_Store();
		$store->resolve = 7001; // the uuid resolves to an existing order
		$this->setRestResponse(
			array(
				'id' => 7001,
				'status' => 'processing',
			),
			200
		); // the current-state GET
		$result = $this->push(
			$store,
			array(
				'collection' => 'orders',
				'operation' => 'update',
				'baseRevision' => 'sha256:STALE',
			)
		);
		$this->assertSame( 409, $result->get_status() );
		$this->assertSame( 'woo_rxdb_sync_conflict', $result->get_data()['code'] );
	}

	public function test_order_ack_revision_is_computed_from_the_returned_document_single_read(): void {
		$store = new Fake_Mutation_Store();
		$store->resolve = 7001;
		$document = array(
			'id' => 7001,
			'status' => 'processing',
			'total' => '10.00',
		);
		$GLOBALS['wcpos_sync_test_rest_do_request_response'] = new WP_REST_Response( $document, 200 );
		$store->lookups[ self::MID ] = array(
			'remote_id' => 7001,
			'operation' => 'create',
			'record_uuid' => self::REC,
			'status' => 'done',
			'fingerprint' => self::ORDER_FINGERPRINT,
		);

		$result = $this->push( $store, array( 'collection' => 'orders' ) );

		$this->assertSame( $document['status'], $result->get_data()['document']['status'] );
		$this->assertSame( Order_Serializer::canonical_revision( $document ), $result->get_data()['currentRevision'] );
		$this->assertCount( 1, $GLOBALS['wcpos_sync_test_rest_do_request_calls'] );
	}


	/** @dataProvider termMutationOperations */
	public function test_term_id_revision_conflicts( string $operation ): void {
		$current = array(
			'id' => 10,
			'name' => 'Current',
		);
		$store = new Fake_Mutation_Store();
		$store->resolve = 10;
		$this->setRestResponse( $current, 200 );
		$result = $this->push(
			$store,
			array(
				'collection' => 'categories',
				'operation' => $operation,
				'baseRevision' => '10',
				'payload' => 'delete' === $operation ? null : array( 'name' => 'Updated' ),
			)
		);
		$this->assertSame( 409, $result->get_status() );
		$this->assertSame( 'woo_rxdb_sync_conflict', $result->get_data()['code'] );
	}

	public static function termMutationOperations(): array {
		return array(
			'update' => array( 'update' ),
			'delete' => array( 'delete' ),
		);
	}

	/** @dataProvider productMutationOperations */
	public function test_product_mutation_rejects_noncanonical_taxonomy_revision( string $operation ): void {
		$admin_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$product  = ProductHelper::create_simple_product();
		$current  = array(
			'categories' => array(
				array(
					'id'   => 68,
					'name' => 'Pants',
				),
				array(
					'id'   => 66,
					'name' => 'Pants',
				),
			),
			'id'         => $product->get_id(),
		);
		$pre_deployment_revision = 'sha256:' . hash( 'sha256', (string) wp_json_encode( $current ) );
		$store                       = new Fake_Mutation_Store();
		$store->resolve              = $product->get_id();

		wp_set_current_user( $admin_id );
		$this->assertNotSame( $pre_deployment_revision, Revision::compute( $current ) );
		$this->setRestResponse( $current, 200 );

		$result = $this->push(
			$store,
			array(
				'collection'   => 'products',
				'operation'    => $operation,
				'baseRevision' => $pre_deployment_revision,
				'payload'      => 'delete' === $operation ? null : array( 'description' => 'Updated' ),
			)
		);

		$this->assertSame( 409, $result->get_status() );
		$this->assertSame( 'woo_rxdb_sync_conflict', $result->get_data()['code'] );
	}

	public static function productMutationOperations(): array {
		return array(
			'update' => array( 'update' ),
			'delete' => array( 'delete' ),
		);
	}

	public function test_orders_update_rejects_noncanonical_revision_for_current_payload(): void {
		$store = new Fake_Mutation_Store();
		$store->resolve = 7001;
		$payload = array(
			'id'         => 7001,
			'status'     => 'processing',
			'line_items' => array(
				array(
					'id'        => 17,
					'image'     => array( 'id' => '23' ),
					'meta_data' => array(
						array(
							'key'   => Pos_Uuid::META_KEY,
							'value' => '5b8e1a3c-2f4d-4a6b-9c8e-1d2f3a4b5c6d',
						),
					),
				),
			),
		);
		$previous_revision = Revision::compute( $payload );
		$current_revision  = Order_Serializer::canonical_revision( $payload );
		$this->assertNotSame( $previous_revision, $current_revision );
		$this->setRestResponse( $payload, 200 );

		$result = $this->push(
			$store,
			array(
				'collection'   => 'orders',
				'operation'    => 'update',
				'baseRevision' => $previous_revision,
				'payload'      => array( 'status' => 'on-hold' ),
			)
		);

		$this->assertSame( 409, $result->get_status() );
		$this->assertSame( 'woo_rxdb_sync_conflict', $result->get_data()['code'] );
		$this->assertSame( $current_revision, $result->get_data()['currentRevision'] );
	}

	public function test_orders_update_rejects_date_revision_matching_current_document(): void {
		$store = new Fake_Mutation_Store();
		$store->resolve = 7001;
		$payload = array(
			'id' => 7001,
			'status' => 'processing',
			'date_modified_gmt' => '2026-07-01T10:00:00',
		);
		$this->setRestResponse( $payload, 200 );

		$result = $this->push(
			$store,
			array(
				'collection' => 'orders',
				'operation' => 'update',
				'baseRevision' => '2026-07-01T10:00:00',
				'payload' => array( 'status' => 'on-hold' ),
			)
		);
		$this->assertSame( 409, $result->get_status() );
		$this->assertSame( 'woo_rxdb_sync_conflict', $result->get_data()['code'] );
	}


	public function test_orders_update_accepts_pull_revision_that_ignores_identity_meta(): void {
		// The push changes the status, so act as a user Sale_Action_Guard lets do that (626-C).
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertTrue( current_user_can( Sale_Action_Guard::ORDER_STATUS ) );
		$store = new Fake_Mutation_Store();
		$store->resolve = 7001;
		$payload = array(
			'id' => 7001,
			'status' => 'processing',
			'total' => '10.00',
		);
		$revision = Order_Serializer::canonical_revision( $payload );
		$this->setRestResponse( $payload, 200 );

		$result = $this->push(
			$store,
			array(
				'collection' => 'orders',
				'operation' => 'update',
				'baseRevision' => $revision,
				'payload' => array( 'status' => 'on-hold' ),
			)
		);

		$this->assertSame( 200, $result->get_status() );
		$this->assertSame( $revision, $result->get_data()['currentRevision'] );
		$this->assertSame( array( self::MID => 7001 ), $store->finalized );
		$this->assertSame( 'order', $store->persisted[0]['id_type'] );
		$this->assertSame( array( 'GET', 'PUT', 'GET' ), array_map( static fn( $request ) => $request->get_method(), $GLOBALS['wcpos_sync_test_rest_do_request_calls'] ) );
	}


	public function test_create_born_twice_reuses_existing_and_finalizes_without_forwarding(): void {
		$store = new Fake_Mutation_Store();
		$store->resolve = 77;
		$this->setRestResponse(
			array(
				'id' => 77,
				'meta_data' => array(
					array(
						'key' => Pos_Uuid::META_KEY,
						'value' => self::REC,
					),
				),
			),
			200
		);
		$result = $this->push( $store );
		$this->assertSame( 77, $result->get_data()['document']['id'] );
		$this->assertSame( array( self::MID => 77 ), $store->finalized );
		$this->assertCount( 1, $GLOBALS['wcpos_sync_test_rest_do_request_calls'] ); // only the GET document_for
		$this->assertSame( 'GET', $GLOBALS['wcpos_sync_test_rest_do_request_calls'][0]->get_method() );
	}

	public function test_create_fails_closed_and_releases_when_wc_v3_returns_no_id(): void {
		$store = new Fake_Mutation_Store();
		$this->setRestResponse( array( 'email' => 'a@b.c' ), 201 ); // 2xx but no usable id
		$result = $this->push( $store );
		$this->assertSame( 'woo_rxdb_sync_create_no_id', $result->get_error_code() );
		$this->assertSame( array(), $store->finalized ); // not finalized
		$this->assertSame( 'blocked', $store->lookups[ self::MID ]['status'] );
		$this->assertSame( array(), $store->released );
	}

	public function test_create_no_id_retains_blocked_marker_and_existing_error(): void {
		$store = new Fake_Mutation_Store();
		$this->setRestResponse( array( 'email' => 'a@b.c' ), 201 );

		$result = $this->push( $store );

		$this->assertSame( 'woo_rxdb_sync_create_no_id', $result->get_error_code() );
		$this->assertSame( 502, $result->get_error_data()['status'] );
		$this->assertSame( 'blocked', $store->lookups[ self::MID ]['status'] );
		$this->assertSame( array(), $store->released );
	}

	public function test_create_no_id_stays_non_reclaimable_when_blocked_transition_fails(): void {
		$store = new Fake_Mutation_Store();
		$store->indeterminateOk = false;
		$this->setRestResponse( array( 'email' => 'a@b.c' ), 202 );

		$result = $this->push( $store );

		$this->assertSame( 'woo_rxdb_sync_create_no_id', $result->get_error_code() );
		$this->assertSame( 'pending', $store->lookups[ self::MID ]['status'] );
		$this->assertSame( array(), $store->released );
		$retry = $this->push( $store );
		$this->assertSame( 'woo_rxdb_sync_in_progress', $retry->get_data()['code'] );
		$this->assertCount( 1, $GLOBALS['wcpos_sync_test_rest_do_request_calls'] );
	}

	public function test_create_checkpoint_failure_stamps_known_identity_before_returning(): void {
		$store = new Fake_Mutation_Store();
		$store->poisonOk = false;
		$this->setRestResponse(
			array(
				'id' => 4242,
				'email' => 'a@b.c',
			),
			201
		);

		$result = $this->push( $store );

		$this->assertSame( 'woo_rxdb_sync_finalize_failed', $result->get_error_code() );
		$this->assertSame( 4242, $store->resolve );
		$this->assertSame( 4242, $store->persisted[0]['id'] );
		$this->assertSame( 'blocked', $store->lookups[ self::MID ]['status'] );
		$this->assertSame( array(), $store->released );
	}

	public function test_create_identity_persistence_failure_poison_retries_stamp_original_without_reforwarding(): void {
		$store = new Fake_Mutation_Store();
		$store->persistUuidOk = false;
		$this->setRestResponse(
			array(
				'id' => 4242,
				'email' => 'a@b.c',
			),
			201
		);
		$result = $this->push( $store );
		$this->assertSame( 500, $result->get_error_data()['status'] );
		$this->assertSame( 'woo_rxdb_sync_identity_persistence_failed', $result->get_error_code() );
		$this->assertSame( array(), $store->finalized );
		$this->assertSame( array( self::MID => 4242 ), $store->poisoned );
		$this->assertSame( array(), $store->released );

		$store->persistUuidOk = true;
		$GLOBALS['wcpos_sync_test_rest_do_request_response'] = new WP_REST_Response(
			array(
				'id' => 4242,
				'email' => 'a@b.c',
			),
			200
		);
		$retry = $this->push( $store );
		$this->assertSame( 201, $retry->get_status() );
		$this->assertCount( 2, $GLOBALS['wcpos_sync_test_rest_do_request_calls'] );
		$this->assertSame( array( 'POST', 'GET' ), array_map( static fn( $r ) => $r->get_method(), $GLOBALS['wcpos_sync_test_rest_do_request_calls'] ) );
	}

	public function test_order_poison_retry_does_not_guess_accepting_version(): void {
		$store = new Fake_Mutation_Store();
		$store->persistUuidOk = false;
		// Recovery repairs only the caller's own POS order, so the created order is a real one.
		$cashier_id = self::factory()->user->create();
		wp_set_current_user( $cashier_id );
		$order = new \WC_Order();
		$order->set_created_via( 'woocommerce-pos' );
		$order->update_meta_data( '_pos_user', (string) $cashier_id );
		$order->save();
		$order_id = $order->get_id();
		$this->setRestResponse( array( 'id' => $order_id ), 201 );

		$result = $this->push( $store, array( 'collection' => 'orders' ) );
		$this->assertSame( 'woo_rxdb_sync_identity_persistence_failed', $result->get_error_code() );

		$store->persistUuidOk = true;
		$this->setRestResponse( array( 'id' => $order_id ), 200 );
		$retry = $this->push( $store, array( 'collection' => 'orders' ) );

		$this->assertSame( 201, $retry->get_status() );
		$this->assertCount( 1, $store->auditMeta );
		$this->assertArrayNotHasKey( '_woocommerce_pos_version', $store->auditMeta[0]['meta'] );
	}

	public function test_poison_with_uuid_resolving_to_different_remote_id_errors_without_forwarding(): void {
		$store = new Fake_Mutation_Store();
		$store->lookups[ self::MID ] = array(
			'remote_id' => 4242,
			'operation' => 'create',
			'record_uuid' => self::REC,
			'status' => 'poison',
			'fingerprint' => self::DEFAULT_FINGERPRINT,
		);
		$store->resolve = 9999;
		$result = $this->push( $store );
		$this->assertSame( 'woo_rxdb_sync_identity_persistence_failed', $result->get_error_code() );
		$this->assertEmpty( $GLOBALS['wcpos_sync_test_rest_do_request_calls'] ?? array() );
	}

	public function test_poison_retry_rejects_a_different_record_id_without_stamping_the_original(): void {
		$different = '6c9f2b4d-3a5e-4b7c-8d9f-2e3a4b5c6d7e';
		$store = new Fake_Mutation_Store();
		$store->lookups[ self::MID ] = array(
			'remote_id' => 4242,
			'operation' => 'create',
			'record_uuid' => self::REC,
			'status' => 'poison',
			'fingerprint' => self::DEFAULT_FINGERPRINT,
		);

		$result = $this->push(
			$store,
			array(
				'recordId' => $different,
				'payload'  => array(
					'email' => 'a@b.c',
					'meta_data' => array(
						array(
							'key' => Pos_Uuid::META_KEY,
							'value' => $different,
						),
					),
				),
			)
		);

		$this->assertSame( 422, $result->get_error_data()['status'] );
		$this->assertSame( 'woo_rxdb_sync_bad_mutation_id', $result->get_error_code() );
		$this->assertSame( array(), $store->persisted );
		$this->assertSame( 'poison', $store->lookups[ self::MID ]['status'] );
		$this->assertEmpty( $GLOBALS['wcpos_sync_test_rest_do_request_calls'] ?? array() );
	}

	public function test_delete_forbids_payload_and_create_rejects_json_array_payload(): void {
		$store = new Fake_Mutation_Store();
		$this->assertSame(
			'woo_rxdb_sync_bad_payload',
			$this->push(
				$store,
				array(
					'operation' => 'delete',
					'payload' => array(),
				)
			)->get_error_code()
		);
		$this->assertSame( 'woo_rxdb_sync_bad_payload', $this->push( $store, array( 'payload' => array( 'not-an-object' ) ) )->get_error_code() );
	}

	public function test_finalize_failure_returns_500_keeps_reservation_and_replay_finalizes_without_reapplying(): void {
		$store = new Fake_Mutation_Store();
		$store->finalizeOk = false;
		$this->setRestResponse(
			array(
				'id' => 4242,
				'email' => 'a@b.c',
			),
			202
		);
		$first = $this->push( $store );
		$this->assertSame( 500, $first->get_error_data()['status'] );
		$this->assertSame( 'woo_rxdb_sync_finalize_failed', $first->get_error_code() );
		$this->assertSame( array(), $store->released );
		$this->assertCount( 1, $GLOBALS['wcpos_sync_test_rest_do_request_calls'] );

		$store->finalizeOk = true;
		$store->resolve = 4242;
		$GLOBALS['wcpos_sync_test_rest_do_request_response'] = new WP_REST_Response(
			array(
				'id' => 4242,
				'email' => 'a@b.c',
			),
			200
		);
		$second = $this->push( $store );
		$this->assertSame( 202, $second->get_status() );
		$this->assertSame( array( self::MID => 4242 ), $store->finalized );
		$this->assertCount( 2, $GLOBALS['wcpos_sync_test_rest_do_request_calls'] ); // replay GET only; no second POST
		$this->assertSame( 'GET', $GLOBALS['wcpos_sync_test_rest_do_request_calls'][1]->get_method() );
	}

	public function test_update_without_base_revision_is_rejected_428_before_forwarding(): void {
		$store = new Fake_Mutation_Store();
		$store->resolve = 10;
		$result = $this->push( $store, array( 'operation' => 'update' ) );
		$this->assertSame( 428, $result->get_status() );
		$this->assertSame( 'woo_rxdb_sync_revision_required', $result->get_data()['code'] );
		$this->assertSame( array( self::MID ), $store->released );
		$this->assertEmpty( $GLOBALS['wcpos_sync_test_rest_do_request_calls'] ?? array() );
	}

	public function test_update_not_found_404_and_releases(): void {
		$store = new Fake_Mutation_Store(); // resolve=0
		$result = $this->push( $store, array( 'operation' => 'update' ) );
		$this->assertSame( 'woo_rxdb_sync_record_not_found', $result->get_error_code() );
		$this->assertSame( array( self::MID ), $store->released );
	}

	public function test_update_stale_base_revision_409_and_releases(): void {
		$store = new Fake_Mutation_Store();
		$store->resolve = 10;
		$current = array(
			'id' => 10,
			'email' => 'server@b.c',
			'meta_data' => array(
				array(
					'key' => Pos_Uuid::META_KEY,
					'value' => self::REC,
				),
			),
		);
		$this->setRestResponse( $current, 200 );
		$result = $this->push(
			$store,
			array(
				'operation' => 'update',
				'baseRevision' => 'sha256:stale',
			)
		);
		$this->assertSame( 409, $result->get_status() );
		$this->assertSame( 'woo_rxdb_sync_conflict', $result->get_data()['code'] );
		$this->assertSame( $current, $result->get_data()['current'] );
		$this->assertSame( array(), $store->finalized );
		$this->assertSame( array( self::MID ), $store->released ); // conflict ⇒ reservation released
	}

	public function test_update_propagates_a_failed_current_read_instead_of_a_false_conflict(): void {
		$store = new Fake_Mutation_Store();
		$store->resolve = 10; // the uuid resolves to an id…
		$this->setRestResponse(
			array(
				'code' => 'woocommerce_rest_product_invalid_id',
				'message' => 'Invalid ID.',
			),
			404
		); // …but the GET fails
		$result = $this->push(
			$store,
			array(
				'operation' => 'update',
				'baseRevision' => 'sha256:whatever',
			)
		);
		$this->assertInstanceOf( WP_REST_Response::class, $result );
		$this->assertSame( 404, $result->get_status() ); // the real error is propagated…
		$this->assertNotSame( 'woo_rxdb_sync_conflict', $result->get_data()['code'] ?? null ); // …NOT a false stale-revision conflict
		$this->assertSame( array(), $store->finalized );
		$this->assertSame( array( self::MID ), $store->released ); // reservation released (failure)
	}

	public function test_order_update_with_a_failed_current_read_carries_no_order_key(): void {
		// Arrange: a real order (so the POS links could be built) whose current read is refused.
		list( $order_id ) = $this->real_order_payload();
		$order_key = wc_get_order( $order_id )->get_order_key();
		$store = new Fake_Mutation_Store();
		$store->resolve = $order_id;
		$this->setRestResponse(
			array(
				'code' => 'woocommerce_rest_cannot_view',
				'message' => 'Sorry, you cannot view this resource.',
			),
			403
		);

		// Act.
		$result = $this->push(
			$store,
			array(
				'collection'   => 'orders',
				'operation'    => 'update',
				'baseRevision' => 'sha256:whatever',
				'payload'      => array( 'status' => 'on-hold' ),
			)
		);

		// Assert: the refusal is propagated, and the error body carries no pay or receipt link.
		$this->assertInstanceOf( WP_REST_Response::class, $result );
		$this->assertSame( 403, $result->get_status() );
		$this->assertSame( 'woocommerce_rest_cannot_view', $result->get_data()['code'] );
		$this->assertArrayNotHasKey( 'links', $result->get_data() );
		$this->assertStringNotContainsString( $order_key, (string) wp_json_encode( $result->get_data() ) );
	}

	public function test_delete_already_gone_is_idempotent_success(): void {
		$store = new Fake_Mutation_Store(); // resolve=0 ⇒ already gone
		$result = $this->push(
			$store,
			array(
				'operation' => 'delete',
				'payload' => null,
			)
		);
		$this->assertSame( 200, $result->get_status() );
		$this->assertSame( array( self::MID => 0 ), $store->finalized );
		$this->assertSame( array(), $store->released );
		$this->assertEmpty( $GLOBALS['wcpos_sync_test_rest_do_request_calls'] ?? array() );
	}

	/**
	 * F4a: a uuid that resolves to MORE THAN ONE record (importer/clone/staging copy) is
	 * ambiguous — every mutation kind must FAIL CLOSED (409 identity_ambiguous, reservation
	 * released, nothing forwarded) rather than write/delete/create against an arbitrary match.
	 */
	private function ambiguousResolveStore(): Fake_Mutation_Store {
		$store = new Fake_Mutation_Store();
		$store->resolve = new WP_Error( 'woo_rxdb_sync_identity_ambiguous', 'uuid on >1 record', array( 'status' => 409 ) );
		return $store;
	}

	public function test_update_with_ambiguous_identity_aborts_409_and_releases(): void {
		$store  = $this->ambiguousResolveStore();
		$result = $this->push( $store, array( 'operation' => 'update' ) );
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'woo_rxdb_sync_identity_ambiguous', $result->get_error_code() );
		$this->assertSame( 409, $result->get_error_data()['status'] );
		$this->assertSame( array( self::MID ), $store->released );
		$this->assertEmpty( $GLOBALS['wcpos_sync_test_rest_do_request_calls'] ?? array() ); // never forwarded
	}

	public function test_delete_with_ambiguous_identity_aborts_409_and_releases(): void {
		$store  = $this->ambiguousResolveStore();
		$result = $this->push(
			$store,
			array(
				'operation' => 'delete',
				'payload' => null,
				'baseRevision' => 'sha256:r',
			)
		);
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'woo_rxdb_sync_identity_ambiguous', $result->get_error_code() );
		$this->assertSame( array( self::MID ), $store->released );
		$this->assertSame( array(), $store->finalized );           // nothing deleted
		$this->assertEmpty( $GLOBALS['wcpos_sync_test_rest_do_request_calls'] ?? array() );
	}

	public function test_create_with_ambiguous_identity_aborts_without_inserting_a_third(): void {
		// The born-twice guard resolves the uuid before forwarding; an ambiguous result must
		// abort, NOT POST a third record carrying the duplicated uuid.
		$store  = $this->ambiguousResolveStore();
		$result = $this->push( $store );
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'woo_rxdb_sync_identity_ambiguous', $result->get_error_code() );
		$this->assertSame( array( self::MID ), $store->released );
		$this->assertSame( array(), $store->finalized );
		$this->assertEmpty( $GLOBALS['wcpos_sync_test_rest_do_request_calls'] ?? array() ); // no POST
	}

	public function test_delete_with_stale_base_revision_409_and_does_not_delete(): void {
		// A stale offline delete must NOT destroy a record another client just updated.
		$store = new Fake_Mutation_Store();
		$store->resolve = 10;
		$current = array(
			'id' => 10,
			'email' => 'server@b.c',
			'meta_data' => array(
				array(
					'key' => Pos_Uuid::META_KEY,
					'value' => self::REC,
				),
			),
		);
		$this->setRestResponse( $current, 200 ); // the current-state GET
		$result = $this->push(
			$store,
			array(
				'operation' => 'delete',
				'payload' => null,
				'baseRevision' => 'sha256:stale',
			)
		);
		$this->assertSame( 409, $result->get_status() );
		$this->assertSame( 'woo_rxdb_sync_conflict', $result->get_data()['code'] );
		$this->assertSame( $current, $result->get_data()['current'] );
		$this->assertSame( array(), $store->finalized );          // not finalized
		$this->assertSame( array( self::MID ), $store->released );  // conflict ⇒ reservation released
		// Crucially: only the current-state GET ran — NO DELETE was issued.
		$calls = $GLOBALS['wcpos_sync_test_rest_do_request_calls'] ?? array();
		$this->assertCount( 1, $calls );
		$this->assertSame( 'GET', $calls[0]->get_method() );
	}

	public function test_delete_with_matching_base_revision_proceeds(): void {
		$store = new Fake_Mutation_Store();
		$store->resolve = 7001;
		$payload = array(
			'id' => 7001,
			'status' => 'processing',
			'total' => '10.00',
		);
		$revision = Order_Serializer::canonical_revision( $payload );
		$this->setRestResponse( $payload, 200 );

		$result = $this->push(
			$store,
			array(
				'collection' => 'orders',
				'operation' => 'delete',
				'payload' => null,
				'baseRevision' => $revision,
			)
		);

		$this->assertSame( 200, $result->get_status() );
		$this->assertSame( array( self::MID => 7001 ), $store->finalized );
		$this->assertSame( array( 'GET', 'DELETE' ), array_map( static fn( $request ) => $request->get_method(), $GLOBALS['wcpos_sync_test_rest_do_request_calls'] ) );
	}

	/** #1741: a delete push with no `force` trashes a post-backed record instead of destroying it. */
	public function test_product_delete_without_force_moves_post_to_trash(): void {
		// Arrange: an administrator's product; a stale precondition hands back the canonical revision.
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$product_id = ProductHelper::create_simple_product()->get_id();
		$revision   = $this->assertPushConflicted( $this->pushCatalog( 'products', $product_id, 'delete', 'sha256:stale' ), 'stale delete' );

		// Act.
		$deleted = $this->pushCatalog( 'products', $product_id, 'delete', $revision );

		// Assert: in the trash, not gone.
		$this->assertPushSucceeded( $deleted, 'delete' );
		$this->assertSame( 'trash', get_post_status( $product_id ) );
	}

	/**
	 * #1741: trashing a variable product from the till cascades to its variations (WooCommerce's
	 * own `wp_trash_post` handling) and the parent's LAST journal row is the tombstone — each
	 * cascaded variation delete appends a non-deleted parent row, so hook order matters. The
	 * bootstrap detaches every journal observer, so the pin attaches its own.
	 */
	public function test_variable_product_delete_without_force_trashes_variations_and_tombstones_parent(): void {
		// Arrange.
		global $wpdb;
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$parent        = ProductHelper::create_variation_product();
		$parent_id     = $parent->get_id();
		$variation_ids = $parent->get_children();
		$this->assertNotEmpty( $variation_ids );
		$revision = $this->assertPushConflicted( $this->pushCatalog( 'products', $parent_id, 'delete', 'sha256:stale' ), 'stale delete' );
		$journal  = new Sync_Journal();
		$journal->install();
		$journal->register_hooks();
		$cursor = $journal->head_sequence();

		try {
			// Act.
			$deleted = $this->pushCatalog( 'products', $parent_id, 'delete', $revision );
		} finally {
			$this->remove_observer_callbacks( array( $journal ) );
		}

		// Assert.
		$this->assertPushSucceeded( $deleted, 'delete' );
		$this->assertSame( 'trash', get_post_status( $parent_id ) );
		foreach ( $variation_ids as $variation_id ) {
			$this->assertSame( 'trash', get_post_status( $variation_id ), "variation {$variation_id}" );
		}
		$last = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT deleted FROM ' . $journal->table_name() . " WHERE object_type = 'product' AND object_id = %d AND sequence > %d ORDER BY sequence DESC LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Known internal table name.
				$parent_id,
				$cursor
			)
		);
		$this->assertNotNull( $last, 'the delete wrote a parent journal row' );
		$this->assertSame( 1, (int) $last->deleted );
	}

	/** #1741: an explicit `force: true` is honoured — the post is removed outright. */
	public function test_product_delete_with_force_true_removes_post_entirely(): void {
		// Arrange.
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$product_id = ProductHelper::create_simple_product()->get_id();
		$revision   = $this->assertPushConflicted( $this->pushCatalog( 'products', $product_id, 'delete', 'sha256:stale' ), 'stale delete' );
		$store      = new Fake_Mutation_Store();
		$store->resolve = $product_id;

		// Act.
		$deleted = $this->push(
			$store,
			array(
				'collection'   => 'products',
				'operation'    => 'delete',
				'payload'      => null,
				'baseRevision' => $revision,
				'force'        => true,
			)
		);

		// Assert.
		$this->assertPushSucceeded( $deleted, 'force delete' );
		$this->assertNull( get_post( $product_id ) );
	}

	public function test_delete_of_existing_record_without_base_revision_is_rejected_428(): void {
		// An existing record must not be force-deleted without a precondition — the client
		// defaults deletes to a null baseRevision, so an unconditional delete is refused
		// (otherwise the F2 data-loss path stays open in practice).
		$store = new Fake_Mutation_Store();
		$store->resolve = 10;
		$result = $this->push(
			$store,
			array(
				'operation' => 'delete',
				'payload' => null,
			)
		); // baseRevision defaults to null
		$this->assertSame( 428, $result->get_status() );
		$this->assertSame( 'woo_rxdb_sync_precondition_required', $result->get_data()['code'] );
		$this->assertSame( array(), $store->finalized );          // record NOT deleted
		$this->assertSame( array( self::MID ), $store->released );  // released so a retry-with-revision can re-claim
		// Refused before touching the record — no GET, no DELETE.
		$this->assertEmpty( $GLOBALS['wcpos_sync_test_rest_do_request_calls'] ?? array() );
	}

	/** @dataProvider recordedCreateReplayStatuses */
	public function test_done_create_replays_with_its_recorded_response_status( int $recorded_status ): void {
		$store = new Fake_Mutation_Store();
		$store->resolve = 4242;
		$store->lookups[ self::MID ] = array(
			'remote_id' => 4242,
			'operation' => 'create',
			'record_uuid' => self::REC,
			'status' => 'done',
			'response_status' => $recorded_status,
			'fingerprint' => self::DEFAULT_FINGERPRINT,
		);
		$this->setRestResponse(
			array(
				'id' => 4242,
				'email' => 'a@b.c',
			),
			200
		);
		$result = $this->push( $store );
		$this->assertSame( $recorded_status, $result->get_status() );
		$this->assertSame( 4242, $result->get_data()['document']['id'] );
		$this->assertSame( self::REC, $this->metaUuid( $result->get_data()['document'] ) ); // uuid reflected on replay too
		$this->assertSame( array(), $store->reserved ); // replay short-circuits BEFORE reserve
	}

	/**
	 * A stored mutationId replays ONLY for its own record and operation — a
	 * reused id targeting a different record or operation is a 422 envelope
	 * rejection, never a silent ack (codex increment-3 finding).
	 */
	public function test_replay_rejects_mutation_id_reused_for_another_record(): void {
		$store = new Fake_Mutation_Store();
		$store->lookups[ self::MID ] = array(
			'remote_id' => 4242,
			'operation' => 'create',
			'record_uuid' => '99999999-9999-4999-8999-999999999999',
			'status' => 'done',
			'response_status' => 201,
		);
		$result = $this->push( $store );
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'woo_rxdb_sync_bad_mutation_id', $result->get_error_code() );
		$this->assertSame( 422, $result->get_error_data()['status'] );
		$this->assertSame( array(), $store->reserved );
	}

	public function test_replay_rejects_mutation_id_reused_for_another_operation(): void {
		$store = new Fake_Mutation_Store();
		$store->lookups[ self::MID ] = array(
			'remote_id' => 4242,
			'operation' => 'delete',
			'record_uuid' => self::REC,
			'status' => 'done',
			'response_status' => 200,
		);
		// The default push() envelope is a create — same record, different operation.
		$result = $this->push( $store );
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'woo_rxdb_sync_bad_mutation_id', $result->get_error_code() );
		$this->assertSame( 422, $result->get_error_data()['status'] );
	}

	/** @dataProvider mutationFingerprintMismatches */
	public function test_replay_rejects_mutation_id_reused_with_a_different_envelope( array $override ): void {
		$store = new Fake_Mutation_Store();
		$this->setRestResponse(
			array(
				'id' => 4242,
				'email' => 'a@b.c',
			),
			201
		);
		$this->assertSame( 201, $this->push( $store )->get_status() );
		$this->assertNotSame( '', $store->fingerprints[ self::MID ] );

		$result = $this->push( $store, $override );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'woo_rxdb_sync_bad_mutation_id', $result->get_error_code() );
		$this->assertSame( 422, $result->get_error_data()['status'] );
	}

	public static function mutationFingerprintMismatches(): array {
		return array(
			'base revision' => array( array( 'baseRevision' => 'sha256:different' ) ),
			'payload' => array( array( 'payload' => array( 'email' => 'different@example.test' ) ) ),
			'collection' => array( array( 'collection' => 'products' ) ),
		);
	}

	public function test_reserve_loser_rechecks_fingerprint_before_reclaim(): void {
		$store = new Fake_Mutation_Store();
		$store->lookupResults = array(
			null,
			array(
				'collection' => 'customers',
				'remote_id' => 0,
				'operation' => 'create',
				'record_uuid' => self::REC,
				'status' => 'pending',
				'fingerprint' => str_repeat( 'f', 64 ),
			),
		);
		$store->reserveResults = array( false );
		$store->reclaimOk = true;

		$result = $this->push( $store );

		$this->assertSame( 'woo_rxdb_sync_bad_mutation_id', $result->get_error_code() );
		$this->assertSame( array( self::MID ), $store->reserved );
		$this->assertSame( array(), $store->finalized );
	}

	public function test_legacy_row_without_fingerprint_fails_closed(): void {
		$store = new Fake_Mutation_Store();
		$store->lookups[ self::MID ] = array(
			'collection' => 'customers',
			'remote_id' => 4242,
			'operation' => 'create',
			'record_uuid' => self::REC,
			'status' => 'done',
			'fingerprint' => '',
		);

		$result = $this->push( $store );

		$this->assertSame( 'woo_rxdb_sync_bad_mutation_id', $result->get_error_code() );
		$this->assertSame( 422, $result->get_error_data()['status'] );
	}

	public static function recordedCreateReplayStatuses(): array {
		return array(
			'accepted create' => array( 202 ),
			'applied create' => array( 201 ),
			'born-twice create' => array( 200 ),
		);
	}

	public function test_replay_410_when_uuid_no_longer_maps_to_recorded_id(): void {
		$store = new Fake_Mutation_Store();
		$store->resolve = 0; // the uuid no longer resolves to the recorded id
		$store->lookups[ self::MID ] = array(
			'remote_id' => 99,
			'operation' => 'create',
			'record_uuid' => self::REC,
			'status' => 'done',
			'fingerprint' => self::DEFAULT_FINGERPRINT,
		);
		$result = $this->push( $store );
		$this->assertSame( 'woo_rxdb_sync_orphaned_mutation', $result->get_error_code() );
	}

	public function test_concurrent_reserve_lost_and_not_yet_done_reports_in_progress_409(): void {
		$store = new Fake_Mutation_Store();
		$store->reserveResults = array( false ); // another request holds the in-flight reservation
		$store->reclaimOk = false; // not stale
		$result = $this->push( $store );
		$this->assertInstanceOf( WP_REST_Response::class, $result );
		$this->assertSame( 409, $result->get_status() );
		$this->assertSame( 'woo_rxdb_sync_in_progress', $result->get_data()['code'] );
		$this->assertSame( array(), $store->finalized );
	}

	public function test_reserve_lost_pending_create_is_not_reclaimed(): void {
		$store = new Fake_Mutation_Store();
		$store->reserveResults = array( false );
		$store->reclaimOk = true;
		$this->setRestResponse(
			array(
				'id' => 500,
				'email' => 'a@b.c',
			),
			201
		);
		$result = $this->push( $store );
		$this->assertSame( 409, $result->get_status() );
		$this->assertSame( 'woo_rxdb_sync_in_progress', $result->get_data()['code'] );
		$this->assertSame( array(), $store->finalized );
		$this->assertSame( array( self::MID ), $store->reserved );
		$this->assertEmpty( $GLOBALS['wcpos_sync_test_rest_do_request_calls'] ?? array() );
	}

	private function pushWithHeaders( Fake_Mutation_Store $store, array $headers, array $envOver = array() ) {
		$request = $this->request( $this->envelope( $envOver ) );
		foreach ( $headers as $name => $value ) {
			$request->set_header( $name, $value );
		}
		return ( new Write_Controller( $store ) )->push( $request );
	}

	public function test_matching_mirror_header_passes_through_to_normal_handling(): void {
		// Idempotency-Key == body mutationId → mirror passes, so the create runs (201), NOT a 422 mismatch.
		$store = new Fake_Mutation_Store();
		$this->setRestResponse(
			array(
				'id' => 4242,
				'email' => 'a@b.c',
			),
			201
		);
		$result = $this->pushWithHeaders( $store, array( 'Idempotency-Key' => self::MID ) );
		$this->assertInstanceOf( 'WP_REST_Response', $result );
		$this->assertSame( 201, $result->get_status() );
		$this->assertSame( array( self::MID ), $store->reserved );
	}

	public function test_diverging_idempotency_key_header_returns_422_before_reserving(): void {
		$store = new Fake_Mutation_Store();
		$result = $this->pushWithHeaders( $store, array( 'Idempotency-Key' => '99999999-9999-4999-8999-999999999999' ) );
		$this->assertInstanceOf( 'WP_Error', $result );
		$this->assertSame( 'woo_rxdb_sync_header_body_mismatch', $result->get_error_code() );
		$this->assertSame( 422, $result->get_error_data()['status'] );
		$this->assertSame( array(), $store->reserved ); // rejected before any reservation
	}

	public function test_diverging_if_match_header_returns_422(): void {
		$store = new Fake_Mutation_Store();
		$result = $this->pushWithHeaders(
			$store,
			array( 'If-Match' => '"rev-other"' ),
			array(
				'operation' => 'update',
				'baseRevision' => 'rev-1',
			)
		);
		$this->assertInstanceOf( 'WP_Error', $result );
		$this->assertSame( 'woo_rxdb_sync_header_body_mismatch', $result->get_error_code() );
		$this->assertSame( array(), $store->reserved );
	}

	public function test_weak_and_quoted_if_match_is_unquoted_before_compare(): void {
		// W/"rev-1" must unquote to rev-1 and MATCH the body baseRevision → mirror passes, so the request
		// reaches the normal update path (404 record-not-found here), NOT a false 422.
		$store = new Fake_Mutation_Store(); // resolve=0 → update finds no record
		$result = $this->pushWithHeaders(
			$store,
			array( 'If-Match' => 'W/"rev-1"' ),
			array(
				'operation' => 'update',
				'baseRevision' => 'rev-1',
			)
		);
		$this->assertInstanceOf( 'WP_Error', $result );
		$this->assertSame( 'woo_rxdb_sync_record_not_found', $result->get_error_code() );
	}
}
