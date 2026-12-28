<?php
/**
 * Route-dispatch pins: an update the store refuses leaves the order exactly as it was.
 *
 * The wc/v3 update saves a posted line (sent with its id) while it prepares the order, saves the order
 * again when it recalculates the totals, and only then checks the coupons; a coupon it refuses
 * answered 400 over an order whose new quantity was already stored. Ruled 2026-12-23: "Free
 * leaves the order exactly as it was when an update is refused, by checking the coupons before
 * anything is written or by restoring the order."
 *
 * @package WCPOS\WooCommercePOS\Tests\Sync
 */

namespace WCPOS\WooCommercePOS\Tests\Sync;

// phpcs:disable Squiz.Commenting, Generic.Commenting -- Compact pin scenarios.

use Automattic\WooCommerce\RestApi\UnitTests\Helpers\ProductHelper;
use WCPOS\WooCommercePOS\Services\Fiscal_Record_Store;
use WCPOS\WooCommercePOS\Services\Fiscal_Record_Writers;
use WCPOS\WooCommercePOS\Sync\Api;
use WCPOS\WooCommercePOS\Sync\Meta_Normalizer;
use WCPOS\WooCommercePOS\Sync\Order_Serializer;
use WCPOS\WooCommercePOS\Sync\Pos_Uuid;
use WCPOS\WooCommercePOS\Sync\Sync_Journal;
use WC_Coupon;
use WC_Product;
use WP_REST_Request;

/**
 * @covers \WCPOS\WooCommercePOS\API\V2\Writers\Order_Writer
 */
class Test_Rest_Dispatch_Refused_Update extends Sync_REST_Store_Test_Case {
	use Sync_Observer_Unhook_Trait;

	private const REC     = '0b7e5c1a-2d3f-4a6b-8c9d-0e1f2a3b4c5d';
	private $mutation_seq = 0;

	/** @var Sync_Journal */
	private $journal;

	/** @var WC_Product */
	private $product;

	public function setUp(): void {
		parent::setUp();
		Sync_Journal::reset_request_state();
		$this->journal = new Sync_Journal();
		$this->journal->register_hooks();
		wp_set_current_user( $this->factory->user->create( array( 'role' => 'administrator' ) ) );
		$_SERVER['HTTP_X_WCPOS'] = '1';
		$this->product = ProductHelper::create_simple_product(
			array(
				'regular_price'  => 10,
				'price'          => 10,
				'manage_stock'   => true,
				'stock_quantity' => 10,
			)
		);
		$this->coupon( 'kept-ok', null );
		$this->coupon( 'added-ok', null );
		$this->coupon( 'expired', time() - DAY_IN_SECONDS );
	}

	public function tearDown(): void {
		unset( $_SERVER['HTTP_X_WCPOS'] );
		$this->remove_observer_callbacks( array( $this->journal ) );
		Sync_Journal::reset_request_state();
		parent::tearDown();
	}

	private function coupon( string $code, ?int $expires ): void {
		$coupon = new WC_Coupon();
		$coupon->set_code( $code );
		$coupon->set_discount_type( 'fixed_cart' );
		$coupon->set_amount( 1 );
		$coupon->set_date_expires( $expires );
		$coupon->save();
	}

	protected function push( string $operation, array $payload, $base_revision = null ) {
		$payload['meta_data'] = array(
			array(
				'key'   => Pos_Uuid::META_KEY,
				'value' => self::REC,
			),
		);
		$request = $this->wp_rest_post_request( '/' . Api::ROUTE_NAMESPACE . '/push/orders' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body(
			(string) wp_json_encode(
				array(
					'mutationId'   => sprintf( '3a9c1e7f-2b4d-4e6f-8a0b-%012d', ++$this->mutation_seq ),
					'operation'    => $operation,
					'collection'   => 'orders',
					'recordId'     => self::REC,
					'baseRevision' => $base_revision,
					'payload'      => $payload,
				)
			)
		);

		return $this->server->dispatch( $request );
	}

	/** A pos-open sale of two units through the push, with the given coupons. */
	protected function open_sale( array $codes ): int {
		$response = $this->push(
			'create',
			array(
				'status'       => 'pos-open',
				'line_items'   => array(
					array(
						'product_id' => $this->product->get_id(),
						'quantity'   => 2,
					),
				),
				'coupon_lines' => self::coupon_lines( $codes ),
			)
		);
		$this->assertSame( 201, $response->get_status(), wp_json_encode( $response->get_data() ) );

		return (int) $response->get_data()['document']['id'];
	}

	/** A sale paid and completed the way the server completes one: stock reduced. */
	private function completed_sale( string $payment_method ): int {
		$order = wc_create_order();
		$order->add_product( $this->product, 2 );
		$order->set_created_via( 'woocommerce-pos' );
		$order->set_payment_method( $payment_method );
		$order->calculate_totals();
		$order->set_status( 'pending' );
		$order->update_meta_data( Pos_Uuid::META_KEY, self::REC );
		$order->save();
		$order->payment_complete();
		$order = wc_get_order( $order->get_id() );
		$order->set_status( 'completed' );
		$order->save();
		$this->assertSame( 8, $this->stock() );

		return $order->get_id();
	}

	/** A completed sale no money was taken for (no paid date, transaction id or ledger row): it still reopens (#3146). */
	private function unpaid_completed_sale(): int {
		$order = wc_get_order( $this->completed_sale( '' ) );
		$order->set_date_paid( null );
		$order->save();
		$this->assertNull( wc_get_order( $order->get_id() )->get_date_paid( 'edit' ) );

		return $order->get_id();
	}

	/** A sale a gateway paid outside the ledger, On hold (the money has not arrived): it still reopens (#3146) and adopts the tender. */
	private function on_hold_gateway_paid_sale(): int {
		$order = wc_create_order();
		$order->add_product( $this->product, 2 );
		$order->set_created_via( 'woocommerce-pos' );
		$order->set_payment_method( 'bacs' );
		$order->calculate_totals();
		$order->update_meta_data( Pos_Uuid::META_KEY, self::REC );
		$order->set_date_paid( time() - HOUR_IN_SECONDS );
		$order->set_status( 'on-hold' );
		$order->save();

		return $order->get_id();
	}

	protected static function coupon_lines( array $codes ): array {
		return array_map(
			static function ( $code ) {
				return array( 'code' => $code );
			},
			$codes
		);
	}

	protected function line_id( int $order_id ): int {
		return (int) array_key_first( wc_get_order( $order_id )->get_items() );
	}

	private function stock(): int {
		return (int) wc_get_product( $this->product->get_id() )->get_stock_quantity();
	}

	protected function order_revision( int $order_id ): string {
		$request = new WP_REST_Request( 'GET', '/wc/v3/orders/' . $order_id );
		$request->set_param( 'dp', '6' );
		$data = Meta_Normalizer::normalize( rest_do_request( $request )->get_data() );
		$data = Order_Serializer::add_pos_links( $data, wc_get_order( $order_id ) );

		return Order_Serializer::canonical_revision( $data );
	}

	/**
	 * Everything a refused write could have moved, read the way the next request reads it. The
	 * journal's owed order row is written first, as the end of the request writes it.
	 */
	protected function stored( int $order_id ): array {
		global $wpdb;
		$journal = $this->journal;
		$journal->flush_pending_order_updates();
		$order = wc_get_order( $order_id );
		$items = array();
		foreach ( $order->get_items( array( 'line_item', 'fee', 'shipping', 'coupon', 'tax' ) ) as $id => $item ) {
			$items[ $id ] = array( $item->get_type(), $item->get_name(), $item->get_quantity(), wp_list_pluck( $item->get_meta_data(), 'value', 'key' ), array_diff_key( $item->get_data(), array( 'meta_data' => true ) ) );
		}
		$usage = array();
		foreach ( array( 'kept-ok', 'added-ok', 'expired' ) as $code ) {
			$usage[ $code ] = ( new WC_Coupon( $code ) )->get_usage_count();
		}

		return array(
			'status'   => $order->get_status(),
			'totals'   => array( $order->get_total(), $order->get_subtotal(), $order->get_discount_total(), $order->get_total_tax() ),
			'items'    => $items,
			'coupons'  => array_values( $order->get_coupon_codes() ),
			'meta'     => wp_list_pluck( $order->get_meta_data(), 'value', 'key' ),
			'notes'    => count( wc_get_order_notes( array( 'order_id' => $order_id ) ) ),
			'revision' => $this->order_revision( $order_id ),
			'stock'    => $this->stock(),
			'usage'    => $usage,
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Known internal table name.
			'journal'  => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$journal->table_name()} WHERE object_type = 'order' AND object_id = %d", $order_id ) ),
		);
	}

	/** Asserts the refusal, then the order as both a cached and an uncached read see it. */
	private function assert_refused_and_unchanged( $response, string $code, array $before, int $order_id ): void {
		$this->assertSame( 400, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$this->assertSame( $code, $response->get_data()['code'] );
		$this->assertSame( $before, $this->stored( $order_id ) );
		wp_cache_flush();
		$this->assertSame( $before, $this->stored( $order_id ) );
	}

	/** The probe: a changed quantity sent with the line's id, and an expired coupon. */
	public function test_quantity_change_with_an_expired_coupon_leaves_the_order_as_it_was(): void {
		$order_id = $this->open_sale( array() );
		$before   = $this->stored( $order_id );

		$response = $this->push(
			'update',
			array(
				'line_items'   => array(
					array(
						'id'       => $this->line_id( $order_id ),
						'quantity' => 3,
					),
				),
				'coupon_lines' => self::coupon_lines( array( 'expired' ) ),
			),
			$before['revision']
		);

		$this->assert_refused_and_unchanged( $response, 'woocommerce_rest_invalid_coupon', $before, $order_id );
	}

	/** A coupon already on the order is removed and re-applied; the re-apply is refused after the removal saved. */
	public function test_refusal_when_an_applied_coupon_is_re_applied_leaves_the_order_as_it_was(): void {
		$order_id = $this->open_sale( array( 'kept-ok' ) );
		$coupon   = new WC_Coupon( 'kept-ok' );
		$coupon->set_date_expires( time() - DAY_IN_SECONDS );
		$coupon->save();
		$before = $this->stored( $order_id );

		$response = $this->push(
			'update',
			array(
				'line_items'   => array(
					array(
						'id'       => $this->line_id( $order_id ),
						'quantity' => 3,
					),
				),
				'coupon_lines' => self::coupon_lines( array( 'kept-ok', 'added-ok' ) ),
			),
			$before['revision']
		);

		$this->assert_refused_and_unchanged( $response, 'woocommerce_rest_invalid_coupon', $before, $order_id );
	}

	/** wc/v3 moves an unpaid completed sale's stock while it prepares the line, before the coupon is refused. */
	public function test_refused_reopen_leaves_the_stock_and_the_order_as_they_were(): void {
		$order_id = $this->unpaid_completed_sale();
		$before   = $this->stored( $order_id );

		$response = $this->push(
			'update',
			array(
				'status'       => 'pos-open',
				'line_items'   => array(
					array(
						'id'       => $this->line_id( $order_id ),
						'quantity' => 3,
					),
				),
				'coupon_lines' => self::coupon_lines( array( 'expired' ) ),
			),
			$before['revision']
		);

		$this->assert_refused_and_unchanged( $response, 'woocommerce_rest_invalid_coupon', $before, $order_id );
		$this->assertSame( 8, $this->stock() );
	}

	/** A reopen adopts a gateway's tender onto the ledger before wc/v3 writes; a refusal keeps no row. */
	public function test_refused_reopen_of_a_gateway_paid_sale_adopts_no_tender(): void {
		$order_id = $this->on_hold_gateway_paid_sale();
		$before   = $this->stored( $order_id );

		$response = $this->push(
			'update',
			array(
				'status'       => 'pos-open',
				'line_items'   => array(
					array(
						'id'       => $this->line_id( $order_id ),
						'quantity' => 3,
					),
				),
				'coupon_lines' => self::coupon_lines( array( 'expired' ) ),
			),
			$before['revision']
		);

		$this->assert_refused_and_unchanged( $response, 'woocommerce_rest_invalid_coupon', $before, $order_id );
	}

	/** A second line naming an item the order does not have is refused after the first line saved. */
	public function test_refusal_of_a_second_line_leaves_the_first_line_as_it_was(): void {
		$order_id = $this->open_sale( array() );
		$before   = $this->stored( $order_id );

		$response = $this->push(
			'update',
			array(
				'line_items' => array(
					array(
						'id'       => $this->line_id( $order_id ),
						'quantity' => 3,
					),
					array(
						'id'       => 999999,
						'quantity' => 1,
					),
				),
			),
			$before['revision']
		);

		$this->assert_refused_and_unchanged( $response, 'woocommerce_rest_invalid_item_id', $before, $order_id );
	}

	/** An unknown customer is refused after the posted line saved. */
	public function test_refused_customer_leaves_the_line_as_it_was(): void {
		$order_id = $this->open_sale( array() );
		$before   = $this->stored( $order_id );

		$response = $this->push(
			'update',
			array(
				'customer_id' => 999999,
				'line_items'  => array(
					array(
						'id'       => $this->line_id( $order_id ),
						'quantity' => 3,
					),
				),
			),
			$before['revision']
		);

		$this->assert_refused_and_unchanged( $response, 'woocommerce_rest_invalid_customer_id', $before, $order_id );
	}

	/**
	 * Outside a test, autocommit is on: the update opens its own transaction and rolls it back. The
	 * statements are recorded, and run as a savepoint inside this test's transaction so nothing commits.
	 */
	public function test_with_autocommit_on_a_refusal_rolls_its_own_transaction_back(): void {
		$order_id = $this->open_sale( array() );
		$before   = $this->stored( $order_id );
		$issued   = array();
		$as_if    = static function ( $sql ) use ( &$issued ) {
			$map = array(
				'SELECT @@SESSION.autocommit' => 'SELECT 1',
				'SET TRANSACTION ISOLATION LEVEL READ COMMITTED' => 'SELECT 1',
				'START TRANSACTION'           => 'SAVEPOINT as_if_autocommit',
				'COMMIT'                      => 'RELEASE SAVEPOINT as_if_autocommit',
				'ROLLBACK'                    => 'ROLLBACK TO SAVEPOINT as_if_autocommit',
			);
			if ( isset( $map[ $sql ] ) ) {
				$issued[] = $sql;
				return $map[ $sql ];
			}
			return $sql;
		};
		add_filter( 'query', $as_if );

		try {
			$response = $this->push(
				'update',
				array(
					'line_items'   => array(
						array(
							'id'       => $this->line_id( $order_id ),
							'quantity' => 3,
						),
					),
					'coupon_lines' => self::coupon_lines( array( 'expired' ) ),
				),
				$before['revision']
			);
			$accepted = $this->push( 'update', array( 'coupon_lines' => self::coupon_lines( array( 'added-ok' ) ) ), $before['revision'] );
		} finally {
			remove_filter( 'query', $as_if );
		}

		global $wpdb;
		// A server logging by statement keeps the session's isolation level (it refuses READ COMMITTED writes).
		$rc = '1' === (string) $wpdb->get_var( "SELECT @@log_bin = 1 AND @@SESSION.binlog_format = 'STATEMENT'" ) ? array() : array( 'SET TRANSACTION ISOLATION LEVEL READ COMMITTED' );
		$this->assertSame( array_merge( array( 'SELECT @@SESSION.autocommit' ), $rc, array( 'START TRANSACTION', 'ROLLBACK', 'SELECT @@SESSION.autocommit' ), $rc, array( 'START TRANSACTION', 'COMMIT' ) ), $issued );
		$this->assertSame( 200, $accepted->get_status(), wp_json_encode( $accepted->get_data() ) );
		$this->assertSame( 400, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$this->assertSame( array( 'added-ok' ), array_values( wc_get_order( $order_id )->get_coupon_codes() ) );
		$this->assertSame( 2.0, (float) wc_get_order( $order_id )->get_item( $this->line_id( $order_id ) )->get_quantity() );
	}

	/** The same update with a good coupon still writes, once: the quantity, the coupon and the totals. */
	public function test_accepted_update_still_writes(): void {
		$order_id = $this->open_sale( array() );

		$response = $this->push(
			'update',
			array(
				'line_items'   => array(
					array(
						'id'       => $this->line_id( $order_id ),
						'quantity' => 3,
						'subtotal' => '30',
						'total'    => '30',
					),
				),
				'coupon_lines' => self::coupon_lines( array( 'added-ok' ) ),
			),
			$this->order_revision( $order_id )
		);

		$this->assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );
		wp_cache_flush();
		$order = wc_get_order( $order_id );
		$this->assertSame( 3.0, (float) $order->get_item( $this->line_id( $order_id ) )->get_quantity() );
		$this->assertSame( array( 'added-ok' ), array_values( $order->get_coupon_codes() ) );
		$this->assertSame( '29.00', $order->get_total() );
	}

	/** A quantity edit and the given coupons, on the sale's first line. */
	private function quantity_edit( int $order_id, array $codes ): array {
		return array(
			'line_items'   => array(
				array(
					'id'       => $this->line_id( $order_id ),
					'quantity' => 3,
				),
			),
			'coupon_lines' => self::coupon_lines( $codes ),
		);
	}

	/** Journal rows for the product, through the sequence log's own page read. */
	private function product_rows( int $since ): array {
		return array_values(
			array_filter(
				$this->journal->page( array( 'product' ), $since, 100 )['rows'],
				function ( $row ) {
					return $this->product->get_id() === (int) $row['object_id'];
				}
			)
		);
	}

	/**
	 * Runs a statement map over this class's queries: each mapped statement is recorded and replaced.
	 *
	 * @param array    $map  Statement => replacement.
	 * @param callable $work The pushes.
	 * @return array The mapped statements issued, in order.
	 */
	private function with_statements( array $map, callable $work ): array {
		global $wpdb;
		$issued   = array();
		$rewrite  = static function ( $sql ) use ( $map, &$issued ) {
			if ( isset( $map[ $sql ] ) ) {
				$issued[] = $sql;
				return $map[ $sql ];
			}
			return $sql;
		};
		$suppress = $wpdb->suppress_errors( true );
		add_filter( 'query', $rewrite );
		try {
			$work();
		} finally {
			remove_filter( 'query', $rewrite );
			$wpdb->suppress_errors( $suppress );
		}
		return $issued;
	}

	/**
	 * A journal row the update writes takes its sequence when it is visible: after the commit.
	 * Another writer commits a row while the update's transaction is open; a reader whose checkpoint
	 * reaches that row must still find the update's row after it.
	 */
	public function test_a_row_written_inside_the_update_is_not_behind_a_row_committed_meanwhile(): void {
		global $wpdb;
		$order_id  = $this->open_sale( array() );
		$checkpoint = 0;
		$inside    = function ( $order ) use ( $wpdb, &$checkpoint ) {
			if ( 0 === $checkpoint ) {
				$this->journal->record( 'product', $this->product->get_id(), false );
				// Another connection's committed row, inserted directly.
				$wpdb->insert(
					$this->journal->table_name(),
					array(
						'object_type'  => 'product',
						'object_id'    => 999999,
						'deleted'      => 0,
						'revision'     => '',
						'modified_gmt' => gmdate( 'Y-m-d H:i:s' ),
						'origin'       => 'hook',
						'created_gmt'  => gmdate( 'Y-m-d H:i:s' ),
					)
				);
				$checkpoint = (int) $wpdb->insert_id;
			}
			return $order;
		};
		add_action( 'woocommerce_rest_insert_shop_order_object', $inside, 99 );

		try {
			$response = $this->push( 'update', $this->quantity_edit( $order_id, array( 'added-ok' ) ), $this->order_revision( $order_id ) );
		} finally {
			remove_action( 'woocommerce_rest_insert_shop_order_object', $inside, 99 );
		}

		$this->assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$this->assertGreaterThan( 0, $checkpoint );
		$this->assertCount( 1, $this->product_rows( $checkpoint ) );
	}

	/** A journal row written while a refused update runs is dropped with it. */
	public function test_a_refused_update_leaves_no_journal_row(): void {
		$order_id = $this->open_sale( array() );
		// The create's request ends here: its owed order row is written.
		$this->journal->flush_pending_order_updates();
		$head = $this->journal->head_sequence();
		$inside   = function () {
			$this->journal->record( 'product', $this->product->get_id(), false );
		};
		add_action( 'woocommerce_update_order', $inside );

		try {
			$response = $this->push( 'update', $this->quantity_edit( $order_id, array( 'expired' ) ), $this->order_revision( $order_id ) );
		} finally {
			remove_action( 'woocommerce_update_order', $inside );
		}

		$this->assertSame( 400, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$this->journal->flush_pending_order_updates();
		$this->assertSame( array(), $this->product_rows( $head ) );
		$this->assertSame( $head, $this->journal->head_sequence() );
	}

	/** A transaction that cannot start leaves the update to run as it did without one. */
	public function test_an_update_whose_transaction_cannot_start_still_writes(): void {
		$order_id = $this->open_sale( array() );
		$response = null;

		$issued = $this->with_statements(
			array(
				'SAVEPOINT wcpos_order_update' => 'SELECT wcpos_no_such_column FROM wcpos_no_such_table',
				'ROLLBACK TO SAVEPOINT wcpos_order_update' => 'ROLLBACK TO SAVEPOINT wcpos_order_update',
				'RELEASE SAVEPOINT wcpos_order_update' => 'RELEASE SAVEPOINT wcpos_order_update',
			),
			function () use ( $order_id, &$response ) {
				$response = $this->push( 'update', $this->quantity_edit( $order_id, array( 'added-ok' ) ), $this->order_revision( $order_id ) );
			}
		);

		$this->assertSame( array( 'SAVEPOINT wcpos_order_update' ), $issued );
		$this->assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$this->assertSame( 3.0, (float) wc_get_order( $order_id )->get_item( $this->line_id( $order_id ) )->get_quantity() );
		$this->assertSame( array( 'added-ok' ), array_values( wc_get_order( $order_id )->get_coupon_codes() ) );
	}

	/** A commit that fails is rolled back and answered as an error, never as a write. */
	public function test_an_update_whose_commit_fails_is_an_error_and_writes_nothing(): void {
		$order_id = $this->open_sale( array() );
		$before   = $this->stored( $order_id );
		$response = null;

		$issued = $this->with_statements(
			array(
				'SAVEPOINT wcpos_order_update'             => 'SAVEPOINT wcpos_order_update',
				'RELEASE SAVEPOINT wcpos_order_update'     => 'SELECT wcpos_no_such_column FROM wcpos_no_such_table',
				'ROLLBACK TO SAVEPOINT wcpos_order_update' => 'ROLLBACK TO SAVEPOINT wcpos_order_update',
			),
			function () use ( $order_id, $before, &$response ) {
				$response = $this->push( 'update', $this->quantity_edit( $order_id, array( 'added-ok' ) ), $before['revision'] );
			}
		);

		$this->assertSame( array( 'SAVEPOINT wcpos_order_update', 'RELEASE SAVEPOINT wcpos_order_update', 'ROLLBACK TO SAVEPOINT wcpos_order_update' ), $issued );
		$this->assertSame( 503, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$this->assertSame( 'wcpos_order_update_failed', $response->get_data()['code'] );
		$this->assertSame( $before, $this->stored( $order_id ) );
	}

	/**
	 * The object cache outlives the refused write (the test process keeps one cache across the simulated
	 * requests, as a persistent cache keeps one across real ones). The refused write caches its own state
	 * in several groups; read back through that cache afterwards, the order, its lines, the stock and the
	 * coupon usage are as they were.
	 */
	public function test_nothing_the_refused_write_cached_is_served_after_it(): void {
		global $wp_object_cache;
		$order_id = $this->open_sale( array( 'kept-ok' ) );
		$coupon   = new WC_Coupon( 'kept-ok' );
		$coupon->set_date_expires( time() - DAY_IN_SECONDS );
		$coupon->save();
		$before   = $this->stored( $order_id );
		$cached   = array_map( 'serialize', $wp_object_cache->cache );
		$touched  = array();
		$snapshot = static function ( $sql ) use ( $wp_object_cache, $cached, &$touched ) {
			if ( 'ROLLBACK TO SAVEPOINT wcpos_order_update' === $sql ) {
				foreach ( $wp_object_cache->cache as $group => $keys ) {
					if ( serialize( $keys ) !== ( $cached[ $group ] ?? null ) ) {
						$touched[] = $group;
					}
				}
			}
			return $sql;
		};
		add_filter( 'query', $snapshot );

		try {
			$response = $this->push( 'update', $this->quantity_edit( $order_id, array( 'kept-ok', 'added-ok' ) ), $before['revision'] );
		} finally {
			remove_filter( 'query', $snapshot );
		}

		$this->assertSame( 400, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$this->assertContains( 'orders', $touched, implode( ', ', $touched ) );
		$this->assertSame( $before, $this->stored( $order_id ), 'Groups the refused write cached: ' . implode( ', ', $touched ) );
	}

	/** A held customer row the same request records again is replaced in the hold, so one row is inserted. */
	public function test_a_held_row_recorded_again_is_inserted_once(): void {
		$head = $this->journal->head_sequence();
		Sync_Journal::hold();
		$this->journal->record( 'customer', 4242, false, '', 'hook', false );
		$this->journal->record( 'customer', 4242, false, '', 'hook', false );
		$this->assertSame( $head, $this->journal->head_sequence() );
		Sync_Journal::release( true );

		$this->assertCount( 1, $this->journal->page( array( 'customer' ), $head, 10 )['rows'] );
	}

	/** A statement that fails inside the update fails the whole save: nothing commits and no write after it is sent. */
	public function test_a_failed_statement_inside_the_update_fails_the_whole_save(): void {
		global $wpdb;
		$order_id = $this->open_sale( array() );
		$before   = $this->stored( $order_id );
		$after    = null;
		$inside   = function () use ( $wpdb, &$after ) {
			if ( null === $after ) {
				$after = $wpdb->query( 'SELECT wcpos_no_such_column FROM wcpos_no_such_table' );
				$after = $wpdb->query( "UPDATE {$wpdb->options} SET option_value = 'written after the failure' WHERE option_name = 'blogname'" );
			}
		};
		add_action( 'woocommerce_update_order', $inside );
		$suppress = $wpdb->suppress_errors( true );

		try {
			$response = $this->push( 'update', $this->quantity_edit( $order_id, array( 'added-ok' ) ), $before['revision'] );
		} finally {
			$wpdb->suppress_errors( $suppress );
			remove_action( 'woocommerce_update_order', $inside );
		}

		$this->assertSame( 503, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$this->assertSame( 'wcpos_order_update_failed', $response->get_data()['code'] );
		$this->assertFalse( $after );
		$this->assertNotSame( 'written after the failure', get_option( 'blogname' ) );
		$this->assertSame( $before, $this->stored( $order_id ) );
	}

	/**
	 * A completed register sale with its sale record, cancelled through the update or directly, and its
	 * cancellation record without the values that name the order, the sale or the time.
	 *
	 * @param bool $push Whether the cancellation comes through the v2 update.
	 */
	private function cancellation( bool $push ): array {
		global $wpdb;
		$order = wc_create_order();
		$order->add_product( $this->product, 1 );
		$order->set_created_via( 'woocommerce-pos' );
		$order->update_meta_data( Pos_Uuid::META_KEY, self::REC );
		$order->update_meta_data( '_pos_user', (string) get_current_user_id() );
		$order->calculate_totals();
		$order->set_status( 'completed' );
		$order->save();
		$store = new Fiscal_Record_Store();
		$sale  = $store->record(
			array(
				'type'      => 'sale',
				'order_id'  => $order->get_id(),
				'source_id' => Fiscal_Record_Store::digest_source_id( 'sale:' . $order->get_id() ),
				'payload'   => array( 'fiscal' => array( 'immutable_id' => 'pinned' ) ),
			)
		);
		if ( $push ) {
			$response = $this->push( 'update', array( 'status' => 'cancelled' ), $this->order_revision( $order->get_id() ) );
			$this->assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );
		} else {
			$order->update_status( 'cancelled' );
		}
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$store->table_name()} WHERE type = 'cancellation' AND order_id = %d", $order->get_id() ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Known internal table name.
		$this->assertIsArray( $row );
		$this->assertSame( (string) $sale['id'], (string) $row['corrects_record_id'] );
		$payload = json_decode( $row['payload'], true );
		$this->assertSame( array( (int) $sale['id'], (int) $sale['number'], 'pinned', $sale['checksum'] ), array( (int) $payload['sale']['record_id'], (int) $payload['sale']['number'], $payload['sale']['immutable_id'], $payload['sale']['checksum'] ) );
		unset( $payload['sale'], $payload['cancelled_at_gmt'], $row['id'], $row['order_id'], $row['source_id'], $row['corrects_record_id'], $row['number'], $row['checksum'], $row['received_at_gmt'], $row['payload'] );
		$this->assertSame( array( 'actor_id' ), array_keys( $payload ) );
		return array( $row, $payload );
	}

	/**
	 * The fiscal sequence lock a cancellation takes inside the update is held until the update ends, so a
	 * second till cannot read the uncommitted counter's old value; the record itself is the one a direct
	 * cancellation issues.
	 */
	public function test_a_cancellation_inside_the_update_keeps_its_sequence_lock_and_its_record(): void {
		global $wpdb;
		add_action( 'woocommerce_order_status_cancelled', array( Fiscal_Record_Writers::instance(), 'handle_cancellation' ), 10, 2 );
		$held  = null;
		$probe = static function () use ( $wpdb, &$held ) {
			$held = (int) $wpdb->get_var( "SELECT IS_USED_LOCK( 'wcpos_fiscal_sequence_lock' ) = CONNECTION_ID()" );
		};
		add_action( 'woocommerce_order_status_cancelled', $probe, 20 );
		$pushed = $this->cancellation( true );
		remove_action( 'woocommerce_order_status_cancelled', $probe, 20 );

		$this->assertSame( 1, $held );
		$this->assertSame( '1', (string) $wpdb->get_var( "SELECT IS_FREE_LOCK( 'wcpos_fiscal_sequence_lock' )" ) );
		$this->assertSame( $this->cancellation( false ), $pushed );
	}

	/**
	 * A reader that caches the order after WooCommerce's own invalidation, inside the transaction, caches
	 * what was committed before it. After the commit the order is read as the update left it.
	 */
	public function test_an_accepted_update_is_not_served_from_a_cache_primed_before_its_commit(): void {
		global $wp_object_cache;
		$order_id = $this->open_sale( array() );
		$revision = $this->order_revision( $order_id );
		$stale    = array_diff_key( $wp_object_cache->cache, array_flip( array( 'options', 'site-options', 'transient', 'site-transient' ) ) );
		$reprime  = static function ( $sql ) use ( $stale ) {
			if ( 'RELEASE SAVEPOINT wcpos_order_update' === $sql ) {
				foreach ( $stale as $group => $keys ) {
					foreach ( $keys as $key => $value ) {
						wp_cache_set( $key, $value, $group );
					}
				}
			}
			return $sql;
		};
		add_filter( 'query', $reprime );

		try {
			$response = $this->push( 'update', $this->quantity_edit( $order_id, array( 'added-ok' ) ), $revision );
		} finally {
			remove_filter( 'query', $reprime );
		}

		$this->assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$cached = array( (float) wc_get_order( $order_id )->get_item( $this->line_id( $order_id ) )->get_quantity(), array_values( wc_get_order( $order_id )->get_coupon_codes() ), $this->order_revision( $order_id ) );
		wp_cache_flush();
		$this->assertSame( array( 3.0, array( 'added-ok' ), $this->order_revision( $order_id ) ), $cached );
	}

	/** The rows an update writes are in the table when its transaction commits, not written after it. */
	public function test_the_update_journal_rows_commit_with_the_update(): void {
		global $wpdb;
		$order_id  = $this->open_sale( array() );
		$head      = $this->journal->head_sequence();
		$at_commit = null;
		$once      = false;
		$inside    = function () use ( &$once ) {
			if ( ! $once ) {
				$once = true;
				$this->journal->record( 'product', $this->product->get_id(), false );
			}
		};
		$commit    = function ( $sql ) use ( $head, &$at_commit ) {
			if ( 'RELEASE SAVEPOINT wcpos_order_update' === $sql ) {
				$at_commit = count( $this->product_rows( $head ) );
			}
			return $sql;
		};
		add_action( 'woocommerce_update_order', $inside );
		add_filter( 'query', $commit );

		try {
			$response = $this->push( 'update', $this->quantity_edit( $order_id, array( 'added-ok' ) ), $this->order_revision( $order_id ) );
		} finally {
			remove_action( 'woocommerce_update_order', $inside );
			remove_filter( 'query', $commit );
		}

		$this->assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$this->assertSame( 1, $at_commit );
	}

	/** A refusal drops the rows its write caused, but not an announcement of a change the rollback does not undo. */
	public function test_a_refused_update_keeps_an_invalidation_announced_during_it(): void {
		$order_id = $this->open_sale( array() );
		$head     = $this->journal->head_sequence();
		$once     = false;
		$inside   = function () use ( &$once ) {
			if ( ! $once ) {
				$once = true;
				$this->journal->record( 'product', $this->product->get_id(), false );
				do_action( 'wcpos_invalidate', 'product', $this->product->get_id() );
			}
		};
		add_action( 'woocommerce_update_order', $inside );

		try {
			$response = $this->push( 'update', $this->quantity_edit( $order_id, array( 'expired' ) ), $this->order_revision( $order_id ) );
		} finally {
			remove_action( 'woocommerce_update_order', $inside );
		}

		$this->assertSame( 400, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$rows = $this->product_rows( $head );
		$this->assertCount( 1, $rows );
		$this->assertSame( (int) $this->product->get_id(), (int) $rows[0]['object_id'] );
	}

	/** A dedup marker from an earlier hold replaces its own released row, never a row of a later hold. */
	public function test_a_marker_from_an_earlier_hold_never_removes_a_later_row(): void {
		$head = $this->journal->head_sequence();
		Sync_Journal::hold();
		$this->journal->record( 'customer', 4242, false, '', 'hook', false );
		Sync_Journal::release( true );
		Sync_Journal::hold();
		$this->journal->record( 'product', $this->product->get_id(), false );
		$this->journal->record( 'customer', 4242, false, '', 'hook', false );
		Sync_Journal::release( true );

		$this->assertCount( 1, $this->product_rows( $head ) );
		$this->assertCount( 1, $this->journal->page( array( 'customer' ), $head, 10 )['rows'] );
	}

	/** A row dropped with a refused hold does not count as recorded. */
	public function test_a_dropped_row_does_not_suppress_the_next_one(): void {
		$head = $this->journal->head_sequence();
		Sync_Journal::hold();
		$this->journal->record( 'customer', 4243, false );
		Sync_Journal::release( false );
		$this->journal->record( 'customer', 4243, false );

		$this->assertCount( 1, $this->journal->page( array( 'customer' ), $head, 10 )['rows'] );
	}

	/** A row inserted for a commit that then fails does not count as recorded. */
	public function test_a_row_a_failed_commit_took_back_does_not_suppress_the_next_one(): void {
		global $wpdb;
		$head = $this->journal->head_sequence();
		Sync_Journal::hold();
		$this->journal->record( 'customer', 4244, false );
		$wpdb->query( 'SAVEPOINT wcpos_failed_commit' );
		Sync_Journal::release( true );
		$wpdb->query( 'ROLLBACK TO SAVEPOINT wcpos_failed_commit' );
		Sync_Journal::release( false );
		$this->journal->record( 'customer', 4244, false );

		$this->assertCount( 1, $this->journal->page( array( 'customer' ), $head, 10 )['rows'] );
	}

	/** An invalidation announced during an update whose commit fails is published after the rollback. */
	public function test_an_invalidation_survives_a_failed_commit(): void {
		$order_id = $this->open_sale( array() );
		$head     = $this->journal->head_sequence();
		$once     = false;
		$inside   = function () use ( &$once ) {
			if ( ! $once ) {
				$once = true;
				do_action( 'wcpos_invalidate', 'product', $this->product->get_id() );
			}
		};
		add_action( 'woocommerce_update_order', $inside );
		$response = null;

		try {
			$this->with_statements(
				array(
					'SAVEPOINT wcpos_order_update'             => 'SAVEPOINT wcpos_order_update',
					'RELEASE SAVEPOINT wcpos_order_update'     => 'SELECT wcpos_no_such_column FROM wcpos_no_such_table',
					'ROLLBACK TO SAVEPOINT wcpos_order_update' => 'ROLLBACK TO SAVEPOINT wcpos_order_update',
				),
				function () use ( $order_id, &$response ) {
					$response = $this->push( 'update', $this->quantity_edit( $order_id, array( 'added-ok' ) ), $this->order_revision( $order_id ) );
				}
			);
		} finally {
			remove_action( 'woocommerce_update_order', $inside );
		}

		$this->assertSame( 503, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$this->assertCount( 1, $this->product_rows( $head ) );
	}

	/**
	 * A re-bound line gives its old product its stock back inside the update; a reader that cached that
	 * product before the commit must not keep serving the old stock.
	 */
	public function test_the_product_a_line_was_rebound_from_is_not_served_stale(): void {
		global $wp_object_cache;
		$order_id = $this->unpaid_completed_sale();
		$other    = ProductHelper::create_simple_product(
			array(
				'regular_price'  => 10,
				'price'          => 10,
				'manage_stock'   => true,
				'stock_quantity' => 10,
			)
		);
		$reopened = $this->push( 'update', array( 'status' => 'pos-open' ), $this->order_revision( $order_id ) );
		$this->assertSame( 200, $reopened->get_status(), wp_json_encode( $reopened->get_data() ) );
		$this->assertSame( 8, $this->stock() );
		$stale   = array_diff_key( $wp_object_cache->cache, array_flip( array( 'options', 'site-options', 'transient', 'site-transient' ) ) );
		$reprime = static function ( $sql ) use ( $stale ) {
			if ( 'RELEASE SAVEPOINT wcpos_order_update' === $sql ) {
				foreach ( $stale as $group => $keys ) {
					foreach ( $keys as $key => $value ) {
						wp_cache_set( $key, $value, $group );
					}
				}
			}
			return $sql;
		};
		add_filter( 'query', $reprime );

		try {
			$response = $this->push(
				'update',
				array(
					'line_items' => array(
						array(
							'id'         => $this->line_id( $order_id ),
							'product_id' => $other->get_id(),
							'quantity'   => 2,
						),
					),
				),
				$this->order_revision( $order_id )
			);
		} finally {
			remove_filter( 'query', $reprime );
		}

		$this->assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$this->assertSame( 10, $this->stock() );
	}

	/** A coupon the update removes has its usage given back inside it; a reader's earlier copy is not served after. */
	public function test_a_coupon_the_update_removed_is_not_served_stale(): void {
		global $wp_object_cache;
		$order_id = $this->open_sale( array( 'kept-ok' ) );
		$this->assertSame( 1, ( new WC_Coupon( 'kept-ok' ) )->get_usage_count() );
		$stale   = array_diff_key( $wp_object_cache->cache, array_flip( array( 'options', 'site-options', 'transient', 'site-transient' ) ) );
		$reprime = static function ( $sql ) use ( $stale ) {
			if ( 'RELEASE SAVEPOINT wcpos_order_update' === $sql ) {
				foreach ( $stale as $group => $keys ) {
					foreach ( $keys as $key => $value ) {
						wp_cache_set( $key, $value, $group );
					}
				}
			}
			return $sql;
		};
		add_filter( 'query', $reprime );

		try {
			$response = $this->push( 'update', array( 'coupon_lines' => array() ), $this->order_revision( $order_id ) );
		} finally {
			remove_filter( 'query', $reprime );
		}

		$this->assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$this->assertSame( array(), array_values( wc_get_order( $order_id )->get_coupon_codes() ) );
		$this->assertSame( 0, ( new WC_Coupon( 'kept-ok' ) )->get_usage_count() );
	}

	/** A row an earlier save of another order owed is written before the update's hold, so a refusal keeps it. */
	public function test_a_refused_update_keeps_the_row_another_order_owed(): void {
		global $wpdb;
		$order_id = $this->open_sale( array() );
		$this->journal->flush_pending_order_updates();
		$other = wc_create_order();
		$other->save();
		$other->set_customer_note( 'saved before the update' );
		$other->save();
		$count = function () use ( $wpdb, $other ): int {
			return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$this->journal->table_name()} WHERE object_type = 'order' AND object_id = %d", $other->get_id() ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Known internal table name.
		};
		$written = $count();

		$response = $this->push( 'update', $this->quantity_edit( $order_id, array( 'expired' ) ), $this->order_revision( $order_id ) );
		$this->journal->flush_pending_order_updates();

		$this->assertSame( 400, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$this->assertSame( $written + 1, $count() );
	}
}
