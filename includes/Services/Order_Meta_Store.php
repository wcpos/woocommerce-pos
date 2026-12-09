<?php
/**
 * The active order store's tables, for direct reads.
 *
 * @package WCPOS\WooCommercePOS\Services
 */

namespace WCPOS\WooCommercePOS\Services;

use Automattic\WooCommerce\Utilities\OrderUtil;

/**
 * Every "HPOS or posts?" decision, made in one place.
 *
 * WooCommerce keeps orders in `wc_orders` + `wc_orders_meta` under HPOS and as `shop_order`
 * posts + `postmeta` otherwise; an install uses one at a time. `wc_get_orders()` with a
 * `meta_query` is not supported on the posts datastore (it fires `doing_it_wrong` and returns
 * unfiltered results), so indexed meta lookups read the meta table directly, through here.
 *
 * Reads only: writes go through the order object. Identifiers come from this class, never from a
 * caller; every value goes through `$wpdb->prepare()`.
 *
 * Forgetting an order: each level drops this request's copies, so the next read reaches storage. A caller takes
 * the level for what it reads, and no more.
 *
 * | Level                    | Drops                                                         | Used by                          |
 * |--------------------------|---------------------------------------------------------------|----------------------------------|
 * | forget_datastore_cache() | HPOS data-store row and meta                                  | reread_meta(); Pro               |
 * | reread_meta()            | the above, then a forced meta read into the caller's object   | print counter, late legs, command log, gateway undo, fiscal writers |
 * | forget_meta()            | WC_Data meta key, post meta, OrderCache, HPOS data store      | receipt snapshot cleanup         |
 * | forget()                 | WC_Data meta key, posts (`last_changed`), the item list, OrderCache, HPOS data store | fresh(); session figures |
 * | forget_items()           | each item's row, item meta and WC_Data meta (ids read from the item table) | Ledger retotal (item totals) |
 */
final class Order_Meta_Store {
	/** Column identifiers per storage; schema() adds the table names. */
	private const SCHEMA = array(
		'hpos'  => array(
			'id'       => 'id',
			'type'     => 'type',
			'status'   => 'status',
			'created'  => 'date_created_gmt',
			'modified' => 'date_updated_gmt',
			'owner'    => 'order_id',
			'meta_id'  => 'id',
		),
		'posts' => array(
			'id'       => 'ID',
			'type'     => 'post_type',
			'status'   => 'post_status',
			'created'  => 'post_date_gmt',
			'modified' => 'post_modified_gmt',
			'owner'    => 'post_id',
			'meta_id'  => 'meta_id',
		),
	);

	/** Whether orders live in the HPOS tables. */
	public static function hpos(): bool {
		return class_exists( OrderUtil::class ) && OrderUtil::custom_orders_table_usage_is_enabled();
	}

	/**
	 * Drop WooCommerce's HPOS data-store caches (the order row and its meta) for one order or refund, so a forced read
	 * goes to the database when that caching is on. On posts storage, and when those classes are missing, it does nothing.
	 *
	 * @param int $id Order or refund id.
	 */
	public static function forget_datastore_cache( int $id ): void {
		if ( function_exists( 'wc_get_container' ) && class_exists( \Automattic\WooCommerce\Internal\DataStores\Orders\OrdersTableDataStore::class ) ) {
			$data_store = wc_get_container()->get( \Automattic\WooCommerce\Internal\DataStores\Orders\OrdersTableDataStore::class );
			if ( method_exists( $data_store, 'clear_cached_data' ) ) {
				$data_store->clear_cached_data( array( $id ) );
			}
			if ( class_exists( \Automattic\WooCommerce\Internal\DataStores\Orders\OrdersTableDataStoreMeta::class ) ) {
				$meta_store = wc_get_container()->get( \Automattic\WooCommerce\Internal\DataStores\Orders\OrdersTableDataStoreMeta::class );
				if ( method_exists( $meta_store, 'clear_cached_data' ) ) {
					$meta_store->clear_cached_data( array( $id ) );
				}
			}
		}
	}

	/**
	 * Drop the order or refund itself: status, totals, meta and its item list (see the class table).
	 *
	 * @param int $id Order or refund id.
	 */
	public static function forget( int $id ): void {
		clean_post_cache( $id );
		wp_cache_delete( 'order-items-' . $id, 'orders' );
		self::forget_order_caches( $id );
	}

	/**
	 * Drop the order's or refund's meta only; posts caches stay (see the class table).
	 *
	 * @param int $id Order or refund id.
	 */
	public static function forget_meta( int $id ): void {
		wp_cache_delete( $id, 'post_meta' );
		self::forget_order_caches( $id );
	}

	/**
	 * Drop each item's row and meta, so item totals read storage; costs one query on the item table (see the class
	 * table). Call it before the order's items are loaded.
	 *
	 * @param int $id Order or refund id.
	 */
	public static function forget_items( int $id ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Ids to evict, read uncached: the item list cache may be gone.
		foreach ( (array) $wpdb->get_col( $wpdb->prepare( "SELECT order_item_id FROM {$wpdb->prefix}woocommerce_order_items WHERE order_id = %d", $id ) ) as $item_id ) {
			wp_cache_delete( 'item-' . $item_id, 'order-items' );
			wp_cache_delete( (int) $item_id, 'order_item_meta' );
			wp_cache_delete( \WC_Order_Item::generate_meta_cache_key( (int) $item_id, 'order-items' ), 'order-items' );
		}
	}

	/**
	 * The caches forget() and forget_meta() share.
	 *
	 * @param int $id Order or refund id.
	 */
	private static function forget_order_caches( int $id ): void {
		// WC_Data caches raw metadata separately from posts and OrderCache, even on posts storage.
		wp_cache_delete( \WC_Order::generate_meta_cache_key( $id, 'orders' ), 'orders' );
		if ( function_exists( 'wc_get_container' ) && class_exists( \Automattic\WooCommerce\Caches\OrderCache::class ) ) {
			wc_get_container()->get( \Automattic\WooCommerce\Caches\OrderCache::class )->remove( $id );
		}
		self::forget_datastore_cache( $id );
	}

	/**
	 * The order or refund as storage holds it: status, totals, meta and the item list, none from this request's caches.
	 * Item totals need forget_items() first. No lock is taken; a caller that decides from it holds its own.
	 *
	 * @param int $id Order or refund id.
	 * @return \WC_Abstract_Order|null Null when no order or refund has that id.
	 */
	public static function fresh( int $id ): ?\WC_Abstract_Order {
		self::forget( $id );
		$order = wc_get_order( $id );
		if ( ! $order instanceof \WC_Abstract_Order ) {
			return null;
		}
		$order->read_meta_data( true );
		return $order;
	}

	/**
	 * Re-read the caller's own object's meta from storage, for a caller that must keep (and may save) that object.
	 * The HPOS data-store caches go first, or the forced read is served from them when that caching is on.
	 *
	 * @param \WC_Abstract_Order $order Order or refund.
	 */
	public static function reread_meta( \WC_Abstract_Order $order ): void {
		self::forget_datastore_cache( $order->get_id() );
		$order->read_meta_data( true );
	}

	/**
	 * The active order store's identifiers, for a join order_ids() does not cover: `orders` and `meta`
	 * (full table names), and the columns `id`, `type`, `status`, `created`, `modified` (GMT) of the
	 * orders table and `owner`, `meta_id` of the meta table.
	 *
	 * @return array<string,string>
	 */
	public static function schema(): array {
		global $wpdb;
		$hpos = self::hpos();
		return array(
			'orders' => $hpos ? $wpdb->prefix . 'wc_orders' : $wpdb->posts,
			'meta'   => $hpos ? $wpdb->prefix . 'wc_orders_meta' : $wpdb->postmeta,
		) + self::SCHEMA[ $hpos ? 'hpos' : 'posts' ];
	}

	/**
	 * The ids of the records holding $key, filtered as $match says:
	 *
	 * - `value` (string): the value equals it; `value_ci`: the case-folded value equals it, case-folded;
	 *   `contains`: the value contains it, escaped for LIKE.
	 * - `exact_key` (bool): the key matches byte-exactly too; `meta_key` compares under a `_ci` PAD
	 *   SPACE collation, so `_KEY` and `_key ` match `_key` otherwise.
	 * - `type` (string): only records of this order type; `exclude` (string[]): nor in these statuses
	 *   (needs `type`).
	 * - `order`: `modified` (least recently modified first; needs `type`) or `newest` (highest id first);
	 *   unordered otherwise.
	 * - `limit` (int): at most this many; below one, none.
	 *
	 * @param string $key   Meta key.
	 * @param array  $match Filters, above.
	 * @return int[]|null Ids, or null when the read failed.
	 * @throws \InvalidArgumentException When a filter needs `type` and has none.
	 */
	public static function order_ids( string $key, array $match = array() ): ?array {
		global $wpdb;
		if ( isset( $match['limit'] ) && $match['limit'] < 1 ) {
			return array();
		}
		$type = $match['type'] ?? null;
		if ( null === $type && ( isset( $match['exclude'] ) || 'modified' === ( $match['order'] ?? null ) ) ) {
			throw new \InvalidArgumentException( 'Order meta lookup: a status filter or modified ordering needs a type.' );
		}
		$s = self::schema();

		$meta = array( 'm.meta_key = %s' );
		$args = array( $key );
		if ( ! empty( $match['exact_key'] ) ) {
			$meta[] = 'CAST(m.meta_key AS BINARY) = %s';
			$args[] = $key;
		}
		foreach ( array(
			'value'    => 'm.meta_value = %s',
			'value_ci' => 'LOWER(m.meta_value) = %s',
			'contains' => 'm.meta_value LIKE %s',
		) as $option => $clause ) {
			if ( isset( $match[ $option ] ) ) {
				$meta[] = $clause;
				$value  = (string) $match[ $option ];
				$args[] = 'value_ci' === $option ? strtolower( $value ) : ( 'contains' === $option ? '%' . $wpdb->esc_like( $value ) . '%' : $value );
			}
		}
		$meta = implode( ' AND ', $meta );

		$excluded = array_values( array_map( 'strval', (array) ( $match['exclude'] ?? array() ) ) );
		$statuses = array() === $excluded ? '' : " AND o.{$s['status']} NOT IN (" . implode( ', ', array_fill( 0, \count( $excluded ), '%s' ) ) . ')';
		$limit    = isset( $match['limit'] ) ? ' LIMIT %d' : '';
		$tail     = isset( $match['limit'] ) ? array( (int) $match['limit'] ) : array();

		if ( 'modified' === ( $match['order'] ?? null ) ) {
			// Driven from the orders table: DISTINCT cannot sort on a column it does not select.
			$sql  = "SELECT o.{$s['id']} FROM {$s['orders']} o WHERE o.{$s['type']} = %s{$statuses}"
				. " AND EXISTS ( SELECT 1 FROM {$s['meta']} m WHERE m.{$s['owner']} = o.{$s['id']} AND {$meta} )"
				. " ORDER BY o.{$s['modified']} ASC{$limit}";
			$args = array_merge( array( $type ), $excluded, $args, $tail );
		} else {
			$join = null === $type ? '' : " JOIN {$s['orders']} o ON o.{$s['id']} = m.{$s['owner']} AND o.{$s['type']} = %s";
			$sort = 'newest' === ( $match['order'] ?? null ) ? " ORDER BY m.{$s['owner']} DESC" : '';
			$sql  = "SELECT DISTINCT m.{$s['owner']} FROM {$s['meta']} m{$join} WHERE {$meta}{$statuses}{$sort}{$limit}";
			$args = array_merge( null === $type ? array() : array( $type ), $args, $excluded, $tail );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- Identifiers are this class's own; every value is a placeholder. An index lookup, never cached.
		$ids = $wpdb->get_col( $wpdb->prepare( $sql, $args ) );
		if ( '' !== $wpdb->last_error ) {
			return null;
		}
		return array_map( 'intval', (array) $ids );
	}
}
