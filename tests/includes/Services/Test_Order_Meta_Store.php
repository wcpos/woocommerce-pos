<?php
/**
 * Order_Meta_Store under posts storage.
 *
 * @package WCPOS\WooCommercePOS\Tests\Services
 */

namespace WCPOS\WooCommercePOS\Tests\Services;

use Automattic\WooCommerce\Internal\DataStores\Orders\CustomOrdersTableController;
use Automattic\WooCommerce\Utilities\OrderUtil;
use WCPOS\WooCommercePOS\Services\Order_Meta_Store;
use WC_Unit_Test_Case;

/**
 * Every lookup the order-meta store offers, on the storage the class runs under; the `_HPOS`
 * subclass re-runs them all with the custom orders table in use.
 */
class Test_Order_Meta_Store extends WC_Unit_Test_Case {
	private const KEY = '_wcpos_meta_store_probe';

	/** The schema names the active store's tables and columns. */
	public function test_schema_active_store_names_its_tables_and_columns(): void {
		global $wpdb;
		// Arrange.
		$hpos = OrderUtil::custom_orders_table_usage_is_enabled();

		// Act.
		$schema = Order_Meta_Store::schema();

		// Assert.
		$this->assertSame( $hpos, Order_Meta_Store::hpos() );
		$this->assertSame( $hpos ? $wpdb->prefix . 'wc_orders' : $wpdb->posts, $schema['orders'] );
		$this->assertSame( $hpos ? $wpdb->prefix . 'wc_orders_meta' : $wpdb->postmeta, $schema['meta'] );
		$this->assertSame( $hpos ? 'order_id' : 'post_id', $schema['owner'] );
		$this->assertSame( $hpos ? 'date_updated_gmt' : 'post_modified_gmt', $schema['modified'] );
		$this->assertSame( array( 'orders', 'meta', 'id', 'type', 'status', 'created', 'modified', 'owner', 'meta_id' ), array_keys( $schema ) );
	}

	/** A value match finds every holder once, and only holders of that value. */
	public function test_order_ids_value_finds_each_holder_once(): void {
		// Arrange.
		$first  = $this->order_with( 'alpha' );
		$second = $this->order_with( 'alpha' );
		$second->add_meta_data( self::KEY, 'alpha' );
		$second->save();
		$this->order_with( 'beta' );

		// Act.
		$ids = Order_Meta_Store::order_ids(
			self::KEY,
			array(
				'value' => 'alpha',
				'order' => 'newest',
			)
		);

		// Assert.
		$this->assertSame( array( $second->get_id(), $first->get_id() ), $ids );
	}

	/** No holder is an empty list, and a limit below one reads nothing. */
	public function test_order_ids_no_holder_or_zero_limit_is_empty(): void {
		// Arrange.
		$this->order_with( 'alpha' );

		// Act.
		$missing = Order_Meta_Store::order_ids( self::KEY, array( 'value' => 'gamma' ) );
		$capped  = Order_Meta_Store::order_ids( self::KEY, array( 'limit' => 0 ) );

		// Assert.
		$this->assertSame( array(), $missing );
		$this->assertSame( array(), $capped );
	}

	/** An exact-key lookup skips the spellings the `_ci` PAD SPACE collation folds onto the key. */
	public function test_order_ids_exact_key_skips_collation_variants(): void {
		// Arrange.
		$exact   = $this->order_with( 'alpha' );
		$variant = wc_create_order();
		$variant->add_meta_data( strtoupper( self::KEY ) . ' ', 'alpha' );
		$variant->save();

		// Act.
		$loose = Order_Meta_Store::order_ids( self::KEY, array( 'value' => 'alpha' ) );
		$ids   = Order_Meta_Store::order_ids(
			self::KEY,
			array(
				'value' => 'alpha',
				'exact_key' => true,
			)
		);

		// Assert.
		$this->assertContains( $variant->get_id(), $loose );
		$this->assertSame( array( $exact->get_id() ), $ids );
	}

	/** A type keeps only records of that type; excluded statuses drop out. */
	public function test_order_ids_type_and_exclude_keep_live_orders_of_the_type(): void {
		// Arrange.
		$live    = $this->order_with( 'alpha' );
		$trashed = $this->order_with( 'alpha' );
		$trashed->delete( false );
		$draft = $this->order_with( 'alpha' );
		$this->stamp( $draft->get_id(), time(), 'auto-draft' );
		$refund = new \WC_Order_Refund();
		$refund->set_parent_id( $live->get_id() );
		$refund->add_meta_data( self::KEY, 'alpha' );
		$refund->save();

		// Act.
		$orders  = Order_Meta_Store::order_ids(
			self::KEY,
			array(
				'value' => 'alpha',
				'type' => 'shop_order',
				'exclude' => array( 'trash', 'auto-draft' ),
				'order' => 'newest',
			)
		);
		$refunds = Order_Meta_Store::order_ids(
			self::KEY,
			array(
				'value' => 'alpha',
				'type' => 'shop_order_refund',
			)
		);

		// Assert.
		$this->assertSame( array( $live->get_id() ), $orders );
		$this->assertSame( array( $refund->get_id() ), $refunds );
	}

	/** Modified ordering puts the least recently modified first and the limit keeps the oldest. */
	public function test_order_ids_modified_order_is_oldest_first_within_the_limit(): void {
		// Arrange.
		$newest = $this->order_with( 'alpha' );
		$oldest = $this->order_with( 'alpha' );
		$middle = $this->order_with( 'alpha' );
		$this->stamp( $newest->get_id(), time() - 60 );
		$this->stamp( $oldest->get_id(), time() - 3600 );
		$this->stamp( $middle->get_id(), time() - 600 );
		$this->stamp( $this->order_with( 'alpha' )->get_id(), time() - 7200, 'trash' );

		// Act.
		$all = Order_Meta_Store::order_ids(
			self::KEY,
			array(
				'type' => 'shop_order',
				'exclude' => array( 'trash' ),
				'order' => 'modified',
			)
		);
		$two = Order_Meta_Store::order_ids(
			self::KEY,
			array(
				'type' => 'shop_order',
				'exclude' => array( 'trash' ),
				'order' => 'modified',
				'limit' => 2,
			)
		);

		// Assert.
		$this->assertSame( array( $oldest->get_id(), $middle->get_id(), $newest->get_id() ), $all );
		$this->assertSame( array( $oldest->get_id(), $middle->get_id() ), $two );
	}

	/** Contains is a literal substring, LIKE wildcards included; value_ci folds case on both sides. */
	public function test_order_ids_contains_is_literal_and_value_ci_folds_case(): void {
		// Arrange.
		$literal = $this->order_with( '{"session":"a_%b"}' );
		$this->order_with( '{"session":"aXYb"}' );
		$upper = $this->order_with( 'ABC-Session' );

		// Act.
		$contains = Order_Meta_Store::order_ids( self::KEY, array( 'contains' => '"a_%b"' ) );
		$folded   = Order_Meta_Store::order_ids( self::KEY, array( 'value_ci' => 'abc-SESSION' ) );

		// Assert.
		$this->assertSame( array( $literal->get_id() ), $contains );
		$this->assertSame( array( $upper->get_id() ), $folded );
	}

	/** A failed read is null, never an empty list. */
	public function test_order_ids_failed_read_is_null(): void {
		global $wpdb;
		// Arrange.
		$this->order_with( 'alpha' );
		$break = static function ( string $query ): string {
			return false !== strpos( $query, self::KEY ) ? 'SELECT missing_column FROM wcpos_missing_meta_table' : $query;
		};
		add_filter( 'query', $break );
		$suppress = $wpdb->suppress_errors( true );

		// Act.
		$ids = Order_Meta_Store::order_ids( self::KEY, array( 'value' => 'alpha' ) );

		// Assert.
		remove_filter( 'query', $break );
		$wpdb->suppress_errors( $suppress );
		$this->assertNull( $ids );
	}

	/** A status filter or modified ordering without a type is refused. */
	public function test_order_ids_status_filter_without_type_is_refused(): void {
		// Assert.
		$this->expectException( \InvalidArgumentException::class );

		// Act.
		Order_Meta_Store::order_ids( self::KEY, array( 'order' => 'modified' ) );
	}

	/** A fresh read sees a status another request committed after this request cached the order. */
	public function test_fresh_reads_status_committed_after_the_order_was_cached(): void {
		// Arrange.
		global $wpdb;
		$order = wc_create_order();
		$order->set_status( 'pending' );
		$order->save();
		$id = $order->get_id();
		$this->assertSame( 'pending', wc_get_order( $id )->get_status(), 'Precondition: this request caches the pending order.' );
		$hpos = OrderUtil::custom_orders_table_usage_is_enabled();
		if ( $hpos ) {
			$wpdb->update( $wpdb->prefix . 'wc_orders', array( 'status' => 'wc-processing' ), array( 'id' => $id ) );
		}
		if ( ! $hpos || OrderUtil::is_custom_order_tables_in_sync() ) {
			$wpdb->update( $wpdb->posts, array( 'post_status' => 'wc-processing' ), array( 'ID' => $id ) );
		}

		// Act.
		$fresh = Order_Meta_Store::fresh( $id );

		// Assert.
		$this->assertSame( 'processing', $fresh->get_status() );
	}

	/** A fresh read sees meta another request committed after this request cached the order. */
	public function test_fresh_reads_meta_committed_after_the_order_was_cached(): void {
		// Arrange.
		$id = $this->order_with( 'alpha' )->get_id();
		$this->assertSame( 'alpha', wc_get_order( $id )->get_meta( self::KEY ), 'Precondition: this request caches the order.' );
		$this->store_meta( $id, 'beta' );

		// Act.
		$fresh = Order_Meta_Store::fresh( $id );

		// Assert.
		$this->assertSame( 'beta', $fresh->get_meta( self::KEY ) );
	}

	/** A fresh read sees line items another request stored after this request read the order's items. */
	public function test_fresh_reads_items_committed_after_the_order_was_cached(): void {
		// Arrange.
		global $wpdb;
		$id = wc_create_order()->get_id();
		$this->assertSame( array(), wc_get_order( $id )->get_items( 'fee' ), 'Precondition: this request caches the order\'s items, with no fee.' );
		$wpdb->insert(
			$wpdb->prefix . 'woocommerce_order_items',
			array(
				'order_item_name' => 'Late fee',
				'order_item_type' => 'fee',
				'order_id'        => $id,
			)
		);

		// Act.
		$fresh = Order_Meta_Store::fresh( $id );

		// Assert.
		$this->assertSame( array( 'Late fee' ), array_values( array_map( fn( $item ) => $item->get_name(), $fresh->get_items( 'fee' ) ) ) );
	}

	/** After forget_items(), a fresh read sees line totals another request changed on items this request already read. */
	public function test_forget_items_then_fresh_reads_item_totals_changed_after_the_items_were_read(): void {
		// Arrange.
		global $wpdb;
		$order = wc_create_order();
		$fee   = new \WC_Order_Item_Fee();
		$fee->set_name( 'Fee' );
		$fee->set_total( '10' );
		$order->add_item( $fee );
		$line = new \WC_Order_Item_Product();
		$line->set_name( 'Line' );
		$line->set_quantity( 1 );
		$line->set_subtotal( '20' );
		$line->set_total( '20' );
		$order->add_item( $line );
		$order->save();
		$id   = $order->get_id();
		$read = wc_get_order( $id );
		$this->assertSame( array( '10', '20' ), $this->totals( $read ), 'Precondition: this request has read the items.' );
		$changed = array(
			$fee->get_id()  => '25',
			$line->get_id() => '30',
		);
		foreach ( $changed as $item_id => $total ) {
			$wpdb->update(
				$wpdb->prefix . 'woocommerce_order_itemmeta',
				array( 'meta_value' => $total ), // phpcs:ignore WordPress.DB.SlowDBQuery -- Test fixture.
				array(
					'order_item_id' => $item_id,
					'meta_key'      => '_line_total', // phpcs:ignore WordPress.DB.SlowDBQuery -- Test fixture.
				)
			);
		}

		// Act.
		Order_Meta_Store::forget_items( $id );
		$fresh = Order_Meta_Store::fresh( $id );

		// Assert.
		$this->assertSame( array( '25', '30' ), $this->totals( $fresh ) );
	}

	/** A fresh read of a refund id is the refund. */
	public function test_fresh_refund_id_is_the_refund(): void {
		// Arrange.
		$refund = new \WC_Order_Refund();
		$refund->set_parent_id( wc_create_order()->get_id() );
		$refund->save();

		// Act.
		$fresh = Order_Meta_Store::fresh( $refund->get_id() );

		// Assert.
		$this->assertInstanceOf( \WC_Order_Refund::class, $fresh );
		$this->assertSame( $refund->get_id(), $fresh->get_id() );
	}

	/** A fresh read of an order that is gone is null. */
	public function test_fresh_missing_order_is_null(): void {
		// Arrange.
		$order = wc_create_order();
		$id    = $order->get_id();
		$order->delete( true );

		// Act.
		$fresh = Order_Meta_Store::fresh( $id );

		// Assert.
		$this->assertNull( $fresh );
	}

	/** A meta re-read puts meta another request committed onto the caller's own object. */
	public function test_reread_meta_updates_the_callers_object_from_storage(): void {
		// Arrange.
		$id     = $this->order_with( 'alpha' )->get_id();
		$cached = wc_get_order( $id );
		$this->assertSame( 'alpha', $cached->get_meta( self::KEY ), 'Precondition: this request caches the order.' );
		$this->store_meta( $id, 'beta' );

		// Act.
		Order_Meta_Store::reread_meta( $cached );

		// Assert.
		$this->assertSame( 'beta', $cached->get_meta( self::KEY ) );
	}

	/** With WooCommerce's HPOS data-store caching on, fresh() and reread_meta() still read storage. */
	public function test_fresh_and_reread_meta_read_storage_with_hpos_datastore_caching(): void {
		if ( ! OrderUtil::custom_orders_table_usage_is_enabled() || ! defined( CustomOrdersTableController::class . '::HPOS_DATASTORE_CACHING_ENABLED_OPTION' ) ) {
			$this->markTestSkipped( 'HPOS data-store caching needs HPOS storage and a WooCommerce version that has it.' );
		}
		// A filter, not the option: nothing a commit could leave set for later tests.
		$on = static fn() => 'yes';
		add_filter( 'pre_option_' . CustomOrdersTableController::HPOS_DATASTORE_CACHING_ENABLED_OPTION, $on );
		try {
			$this->assertTrue( OrderUtil::custom_orders_table_datastore_cache_enabled(), 'Precondition: data-store caching is on.' );

			// Same Arrange, Act and Assert, now with the order row and meta cached by the data store.
			$this->test_fresh_reads_status_committed_after_the_order_was_cached();
			$this->test_fresh_reads_meta_committed_after_the_order_was_cached();
			$this->test_reread_meta_updates_the_callers_object_from_storage();
		} finally {
			remove_filter( 'pre_option_' . CustomOrdersTableController::HPOS_DATASTORE_CACHING_ENABLED_OPTION, $on );
		}
	}

	/**
	 * The order's fee total and line-item total, as strings.
	 *
	 * @param \WC_Abstract_Order $order Order.
	 */
	private function totals( \WC_Abstract_Order $order ): array {
		return array( (string) current( $order->get_items( 'fee' ) )->get_total(), (string) current( $order->get_items() )->get_total() );
	}

	/**
	 * Write the probe key's value straight to the active meta table, as another request would.
	 *
	 * @param int    $order_id Order id.
	 * @param string $value    Stored value.
	 */
	private function store_meta( int $order_id, string $value ): void {
		global $wpdb;
		$s = Order_Meta_Store::schema();
		$wpdb->update(
			$s['meta'],
			array( 'meta_value' => $value ), // phpcs:ignore WordPress.DB.SlowDBQuery -- Test fixture.
			array(
				$s['owner'] => $order_id,
				'meta_key'  => self::KEY, // phpcs:ignore WordPress.DB.SlowDBQuery -- Test fixture.
			)
		);
	}

	/**
	 * A saved order holding the probe key.
	 *
	 * @param string $value Meta value.
	 */
	private function order_with( string $value ): \WC_Order {
		$order = wc_create_order();
		$order->add_meta_data( self::KEY, $value );
		$order->save();
		return $order;
	}

	/**
	 * Write an order's modified time, and optionally its status, straight to storage.
	 *
	 * @param int         $order_id Order id.
	 * @param int         $modified Modified timestamp.
	 * @param string|null $status   Stored status.
	 */
	private function stamp( int $order_id, int $modified, ?string $status = null ): void {
		global $wpdb;
		$hpos = OrderUtil::custom_orders_table_usage_is_enabled();
		$data = array( ( $hpos ? 'date_updated_gmt' : 'post_modified_gmt' ) => gmdate( 'Y-m-d H:i:s', $modified ) );
		if ( null !== $status ) {
			$data[ $hpos ? 'status' : 'post_status' ] = $status;
		}
		$wpdb->update( $hpos ? $wpdb->prefix . 'wc_orders' : $wpdb->posts, $data, array( ( $hpos ? 'id' : 'ID' ) => $order_id ) );
		clean_post_cache( $order_id );
	}
}
