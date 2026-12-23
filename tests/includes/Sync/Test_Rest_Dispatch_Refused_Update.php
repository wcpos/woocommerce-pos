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

	/** wc/v3 moves a completed sale's stock while it prepares the line, before the coupon is refused. */
	public function test_refused_reopen_leaves_the_stock_and_the_order_as_they_were(): void {
		$order_id = $this->completed_sale( '' );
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
		$order_id = $this->completed_sale( 'bacs' );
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

		$this->assertSame( array( 'SELECT @@SESSION.autocommit', 'START TRANSACTION', 'ROLLBACK', 'SELECT @@SESSION.autocommit', 'START TRANSACTION', 'COMMIT' ), $issued );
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
}
