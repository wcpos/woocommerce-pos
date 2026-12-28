<?php
/**
 * WCPOS sync store component.
 *
 * @package WCPOS\WooCommercePOS\Sync
 */

namespace WCPOS\WooCommercePOS\Sync;

// phpcs:disable Squiz.Commenting, Generic.Commenting -- Ported lab documentation is preserved verbatim.
// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared -- Queries use internal table names and generated SQL fragments.
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Database failures are passed to exceptions, not rendered.

use WCPOS\WooCommercePOS\Logger;
use WCPOS\WooCommercePOS\Services\Order_Meta_Store;

final class Sync_Journal {
	/** Persisted order backfill cursor. */
	public const BACKFILL_OPTION = 'woocommerce_pos_sync_index_backfill';

	/** Generation marker for the journal sequence space. */
	public const EPOCH_OPTION = 'woocommerce_pos_sync_journal_epoch';

	/** Wall-clock ms spent inside record() during the CURRENT request. */
	public static float $request_write_ms = 0.0;

	/** Per-request dedup of identical customer lifecycle events. */
	private array $recorded_this_request = array();

	/**
	 * The ONE order whose `hook:update` row is owed but not yet written.
	 *
	 * WooCommerce saves an order many times while building it: one Store API
	 * checkout fires `woocommerce_update_order` eleven times, and even a plain
	 * `$order->save()` on a CPT store fires it three times. Every firing used to
	 * append a row (an fsync, ~3 ms) after a three-query `wc_get_order()` — 12
	 * rows and ~66 ms for ONE online order, measured 2026-09-03 on dev-next.
	 * A journal row is a change POINTER (ADR 0033), so one row per order per
	 * request carries the same information.
	 *
	 * Capacity one preserves ordering before a different order or other-origin
	 * row. Static so that guarantee holds across journal instances. The first
	 * instance needing the queue binds its writer, including after shutdown;
	 * all instances write the same table. Retaining the hook's order object
	 * avoids a refetch. See Request_Write_Queue for the queue mechanics.
	 */
	private static ?Request_Write_Queue $pending_updates = null;

	/** Most post ids one INSERT ... SELECT names. */
	private const ATTRIBUTE_FLUSH_CHUNK = 5000;

	/**
	 * Attribute changes owed a journal row, by blog id and kind, values as keys:
	 * `reordered` and `renamed` term ids, `taxonomies` edited, `products` that had
	 * a deleted term. One drag moves many terms of the same products, so the rows
	 * are written once at the end of the request.
	 *
	 * @var array<int, array<string, array<int|string, true>>>
	 */
	private static array $pending_attribute_changes = array();

	/**
	 * Rows written while an order update's transaction is open, by hold key, or null when rows are not held.
	 *
	 * A row inserted early in a transaction takes its sequence at the insert but becomes visible at the
	 * commit, so a reader whose checkpoint passed a higher sequence committed meanwhile would never see it.
	 * Held rows are inserted as the transaction's last statements, just before its commit, so they commit
	 * with it and take their sequences when they become visible. Each keeps the table of the site it was
	 * written for. A rollback drops them, except announcements from wcpos_invalidate (origin `invalidate`):
	 * the change they announce is not one the rollback undoes, so they are inserted after it.
	 */
	private static ?array $held = null;

	/** Last hold key issued; never reused, so a marker from an earlier hold cannot name a later row. */
	private static int $held_key = 0;

	/** Sequences of released rows, by hold key, so a dedup marker can still remove its row. */
	private static array $released = array();

	/** Rows inserted before a commit that has not been confirmed: if it rolls back, their markers go and invalidations are republished. */
	private static array $unconfirmed = array();

	/** Hold the rows written from now until release(); see $held. */
	public static function hold(): void {
		self::$held        = array();
		self::$unconfirmed = array();
	}

	/** The commit the held rows were inserted for went through. */
	public static function confirm(): void {
		self::$unconfirmed = array();
	}

	/**
	 * Insert the held rows (before a commit) or only the invalidations among them (after a rollback,
	 * including those a failed commit took back with it).
	 *
	 * @param bool $commit Whether the transaction they were written in commits.
	 */
	public static function release( bool $commit ): void {
		global $wpdb;
		$rows              = $commit ? (array) self::$held : self::$unconfirmed + (array) self::$held;
		self::$held        = null;
		self::$unconfirmed = array();
		foreach ( $rows as $key => list( $table, $row ) ) {
			if ( $commit ) {
				self::$unconfirmed[ $key ] = array( $table, $row );
			}
			unset( self::$released[ $key ] );
			if ( ( $commit || 'invalidate' === $row['origin'] ) && false !== $wpdb->insert( $table, $row, array( '%s', '%d', '%d', '%s', '%s', '%s', '%s' ) ) ) {
				self::$released[ $key ] = (int) $wpdb->insert_id;
			}
		}
	}

	/**
	 * Insert one row, or hold it while rows are held.
	 *
	 * @param array $row Column values, in the table's column order.
	 * @return bool Whether the insert succeeded (a held row counts as written).
	 */
	private function insert_row( array $row ): bool {
		global $wpdb;
		if ( null !== self::$held ) {
			self::$held[ ++self::$held_key ] = array( $this->table_name(), $row );
			return true;
		}
		return false !== $wpdb->insert( $this->table_name(), $row, array( '%s', '%d', '%d', '%s', '%s', '%s', '%s' ) );
	}

	/**
	 * A dedup marker as it stands now: a held row's -key while it is held, its sequence once released, and
	 * nothing once it was dropped.
	 *
	 * @param string $dedup_key Dedup key.
	 * @return mixed Null when nothing is recorded.
	 */
	private function recorded( string $dedup_key ) {
		$marker = $this->recorded_this_request[ $dedup_key ] ?? null;
		if ( is_int( $marker ) && $marker < 0 && ! isset( self::$held[ -$marker ] ) ) {
			return self::$released[ -$marker ] ?? null;
		}
		return $marker;
	}

	/**
	 * Option-name prefix for the per-object-type lossy-prune watermarks.
	 *
	 * The watermark is scoped per object type for the same reason heads are
	 * stream-scoped: the streams share one AUTO_INCREMENT space, so a single
	 * global watermark advanced by an order prune would sit far above a quiet
	 * catalogue stream's head. Every catalogue cursor would then read as
	 * "below the horizon" and rebaseline on EVERY poll, forever — and
	 * symmetrically for the order lane. A stream's horizon may only move for
	 * rows that stream can serve.
	 */
	const PRUNE_WATERMARK_OPTION_PREFIX = 'wcpos_change_log_prune_watermark_';

	/** How long a missing sequence number may still be a transaction that has not committed. */
	private const HOLD_BACK_SECONDS = 10;

	/** Bounds the hold-back read to the newest rows; a store writing more in 10 s falls back to the order windows. */
	private const HOLD_BACK_SCAN = 1000;

	public function table_name(): string {
		global $wpdb;
		return $wpdb->prefix . Health::SYNC_JOURNAL_TABLE;
	}

	/**
	 * The `revision` column is a `date_modified` stamp for catalogue/customer
	 * rows and always `''` for order rows: an order journal row is a change
	 * pointer, and the order revision is computed at pull time from the served
	 * payload (ADR 0033). Schema 6 blanked the pre-#1746 stored hashes and the
	 * `'deleted'` tombstone markers older rows carried (#1757).
	 */
	public function schema_sql( string $table_name, string $charset_collate = '' ): string {
		return "CREATE TABLE {$table_name} (\n"
			. "  sequence BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,\n"
			. "  object_type VARCHAR(20) NOT NULL,\n"
			. "  object_id BIGINT UNSIGNED NOT NULL,\n"
			. "  deleted TINYINT(1) NOT NULL DEFAULT 0,\n"
			. "  revision VARCHAR(80) NOT NULL DEFAULT '',\n"
			. "  modified_gmt DATETIME NOT NULL,\n"
			. "  origin VARCHAR(40) NOT NULL DEFAULT 'hook',\n"
			. "  created_gmt DATETIME NOT NULL,\n"
			. "  PRIMARY KEY  (sequence),\n"
			. "  KEY type_sequence (object_type, sequence),\n"
			. "  KEY type_object (object_type, object_id)\n"
			. ") {$charset_collate};";
	}

	public function install(): void {
		global $wpdb;
		$table_name    = $this->table_name();
		$table_existed = Health::table_exists( $table_name );
		if ( ! function_exists( 'dbDelta' ) ) {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		}
		dbDelta( $this->schema_sql( $table_name, $wpdb->get_charset_collate() ) );
		$db_error = (string) $wpdb->last_error; // Read before the probe below clears it.
		Health::log_if_missing( $table_name, $db_error );

		if ( ! $table_existed && Health::table_exists( $table_name ) ) {
			self::reset_prune_watermarks();
		}
		if ( ! Health::table_exists( $table_name ) ) {
			return;
		}

		// The epoch marks a SEQUENCE GENERATION. Regenerate it only when the
		// table was actually (re)created — dbDelta on a surviving table is a
		// no-op and every row survives, so activation/upgrade re-runs must not
		// force every client (both lanes, since the epoch is journal-global)
		// into a needless resync-from-zero.
		if ( ! $table_existed ) {
			$this->regenerate_epoch();
		}
		$backfill = $this->backfill_status();
		$backfill_has_progress = 'idle' !== $backfill['status'] || $backfill['nextPage'] > 1 || $backfill['processed'] > 0;
		if ( 0 === $this->head_sequence() && $backfill_has_progress ) {
			delete_option( self::BACKFILL_OPTION );
		}

		// A store with no orders has nothing to backfill: mark it complete on a
		// fresh table so sequence-zero pulls are journal-authoritative from the
		// first write (Order_Query holds the baseline on the modified-date scan
		// until the backfill is complete). Stores WITH history stay incomplete
		// until the admin backfill runs. Runs after the stale-cursor cleanup
		// above so a carried-over cursor cannot masquerade as completion.
		if ( ! $table_existed && function_exists( 'wc_get_orders' ) ) {
			$existing = wc_get_orders(
				array(
					'type'   => 'shop_order',
					'limit'  => 1,
					'return' => 'ids',
				)
			);
			if ( is_array( $existing ) && array() === $existing ) {
				update_option(
					self::BACKFILL_OPTION,
					array(
						'status'      => 'complete',
						'nextPage'    => 1,
						'pageSize'    => null,
						'processed'   => 0,
						'lastOrderId' => 0,
						'lastRunGmt'  => gmdate( 'c' ),
					),
					false
				);
			}
		}
	}

	/** Return the stable id for the current sequence generation. */
	public function ensure_epoch(): string {
		$epoch = (string) get_option( self::EPOCH_OPTION, '' );
		if ( '' !== $epoch ) {
			return $epoch;
		}

		$epoch = $this->mint_epoch();
		add_option( self::EPOCH_OPTION, $epoch, '', true );
		return (string) get_option( self::EPOCH_OPTION, $epoch );
	}

	/** Force a new id for the current sequence generation. */
	public function regenerate_epoch(): string {
		$epoch = $this->mint_epoch();
		update_option( self::EPOCH_OPTION, $epoch, true );
		return $epoch;
	}

	private function mint_epoch(): string {
		return function_exists( 'wp_generate_uuid4' ) ? wp_generate_uuid4() : md5( uniqid( 'wcpos-epoch', true ) );
	}

	/** Append a schema-upgrade customer row for every live user. */
	public function append_customer_updates_for_all_users(): bool {
		global $wpdb;
		$now = gmdate( 'Y-m-d H:i:s' );

		return false !== $wpdb->query(
			$wpdb->prepare(
				'INSERT INTO ' . $this->table_name() . ' (object_type, object_id, deleted, revision, modified_gmt, origin, created_gmt)'
				. " SELECT 'customer', ID, 0, '', %s, 'schema-upgrade', %s FROM " . $wpdb->users . ' WHERE ID > 0',
				$now,
				$now
			)
		);
	}

	/**
	 * Schema 6 (#1757): clear every stored order revision. Order rows are change
	 * pointers; the revision is computed at pull, so a stored value — a pre-#1746
	 * `sha256:` hash or a `'deleted'` marker — must never be readable. Idempotent.
	 *
	 * @return bool False when the UPDATE failed; the installer keeps the old latch and retries.
	 */
	public function blank_order_revisions(): bool {
		global $wpdb;
		$table_name = $this->table_name();

		return false !== $wpdb->query( "UPDATE {$table_name} SET revision = '' WHERE object_type = 'order' AND revision <> ''" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Internal table name.
	}

	/**
	 * Append one tombstone per catalogue post id, in a single statement.
	 *
	 * The per-record `record_post_deleted()` path loads a `WC_Product` for the revision stamp, which
	 * is fine for the handful of records one settings write moves and hopeless for the whole hidden
	 * set of a store that keeps thousands of products online-only. This is the bulk form, shaped like
	 * `append_customer_updates_for_all_users()`: one INSERT ... SELECT, no revision (a tombstone
	 * carries no state the client compares), and the post type read from `wp_posts` so a stale id in
	 * the merchant's list cannot announce a change to an unrelated record.
	 *
	 * @param int[] $ids Product / variation post ids.
	 */
	public function append_catalogue_tombstones( array $ids ): bool {
		return $this->append_catalogue_rows( $ids, true, 'visibility-seed' );
	}

	/**
	 * Append one row per product / variation id, in a single statement.
	 *
	 * @param int[]  $ids     Product / variation post ids.
	 * @param bool   $deleted Whether the rows are tombstones. Live rows skip posts the till cannot fetch.
	 * @param string $origin  Row origin.
	 */
	private function append_catalogue_rows( array $ids, bool $deleted, string $origin ): bool {
		global $wpdb;

		$ids = array_values(
			array_unique(
				array_filter(
					array_map( 'intval', $ids ),
					static function ( int $id ): bool {
						return $id > 0;
					}
				)
			)
		);
		if ( array() === $ids ) {
			return true;
		}

		$now          = gmdate( 'Y-m-d H:i:s' );
		$placeholders = self::placeholders( $ids );
		$status       = $deleted ? '' : " AND p.post_status NOT IN ('trash','auto-draft')";

		return false !== $wpdb->query(
			$wpdb->prepare(
				'INSERT INTO ' . $this->table_name()
				. ' (object_type, object_id, deleted, revision, modified_gmt, origin, created_gmt)'
				. " SELECT CASE p.post_type WHEN 'product_variation' THEN 'variation' ELSE 'product' END,"
				. " p.ID, %d, '', %s, %s, %s"
				. " FROM {$wpdb->posts} p"
				. " WHERE p.post_type IN ('product','product_variation') AND p.ID IN ({$placeholders})" // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- %d placeholder list generated from count(); the ids are bound below.
				. $status . ' ORDER BY p.ID',
				$deleted ? 1 : 0,
				$now,
				$origin,
				$now,
				...$ids
			)
		);
	}

	/** One prepare() placeholder per value, comma separated. */
	private static function placeholders( array $values, string $format = '%d' ): string {
		return implode( ',', array_fill( 0, count( $values ), $format ) );
	}

	public function register_hooks(): void {
		add_action( 'woocommerce_new_product', array( $this, 'record_product_created' ), 10, 1 );
		add_action( 'woocommerce_update_product', array( $this, 'record_product_updated' ), 10, 1 );
		add_action( 'woocommerce_new_product_variation', array( $this, 'record_variation_created' ), 10, 1 );
		add_action( 'woocommerce_update_product_variation', array( $this, 'record_variation_updated' ), 10, 1 );
		add_action( 'woocommerce_new_coupon', array( $this, 'record_coupon_created' ), 10, 1 );
		add_action( 'woocommerce_update_coupon', array( $this, 'record_coupon_updated' ), 10, 1 );
		add_action( 'wp_trash_post', array( $this, 'record_post_deleted' ), 10, 1 );
		add_action( 'before_delete_post', array( $this, 'record_post_deleted' ), 10, 1 );
		add_action( 'untrashed_post', array( $this, 'record_post_untrashed' ), 10, 1 );
		add_action( 'woocommerce_tax_rate_added', array( $this, 'record_tax_rate_created' ), 10, 1 );
		add_action( 'woocommerce_tax_rate_updated', array( $this, 'record_tax_rate_updated' ), 10, 1 );
		add_action( 'woocommerce_tax_rate_deleted', array( $this, 'record_tax_rate_deleted' ), 10, 1 );
		add_action( 'created_term', array( $this, 'record_term_created' ), 10, 3 );
		add_action( 'edited_term', array( $this, 'record_term_edited' ), 10, 3 );
		add_action( 'delete_term', array( $this, 'record_term_deleted' ), 10, 5 );
		add_action( 'added_term_meta', array( $this, 'record_term_meta_change' ), 10, 3 );
		add_action( 'updated_term_meta', array( $this, 'record_term_meta_change' ), 10, 3 );
		add_action( 'deleted_term_meta', array( $this, 'record_term_meta_deleted' ), 10, 3 );
		add_action( 'woocommerce_attribute_updated', array( $this, 'record_attribute_updated' ), 10, 2 );
		add_action( 'user_register', array( $this, 'record_customer_created' ), 10, 1 );
		add_action( 'woocommerce_created_customer', array( $this, 'record_customer_created_persisted' ), 10, 1 );
		add_action( 'woocommerce_new_customer', array( $this, 'record_customer_created_persisted' ), 10, 1 );
		add_action( 'profile_update', array( $this, 'record_customer_profile_update' ), 10, 2 );
		add_action( 'set_user_role', array( $this, 'record_customer_role_change' ), 10, 3 );
		add_action( 'add_user_role', array( $this, 'record_customer_role_added' ), 10, 2 );
		add_action( 'remove_user_role', array( $this, 'record_customer_role_removed' ), 10, 2 );
		add_action( 'woocommerce_update_customer', array( $this, 'record_customer_updated' ), 10, 1 );
		add_action( 'delete_user', array( $this, 'record_customer_deleted' ), 10, 1 );
		add_action( 'woocommerce_new_order', array( $this, 'record_order_created' ), 10, 1 );
		// Two args: the data store passes ($order_id, $order). Keeping the object
		// lets the coalesced flush read modified_gmt without a refetch.
		add_action( 'woocommerce_update_order', array( $this, 'record_order_updated' ), 10, 2 );
		// Request boundary for the coalesced order update row. LAST on shutdown:
		// WooCommerce saves the customer at 10 and the session at 20, and any
		// save those trigger must still find the slot open. Zero accepted args:
		// do_action( 'shutdown' ) passes an empty string otherwise.
		add_action( 'shutdown', array( $this, 'flush_pending_order_updates_at_shutdown' ), PHP_INT_MAX, 0 );
		add_action( 'shutdown', array( $this, 'flush_pending_attribute_changes' ), PHP_INT_MAX, 0 );
		add_action( 'woocommerce_before_trash_order', array( $this, 'record_order_deleted' ), 10, 1 );
		add_action( 'woocommerce_before_delete_order', array( $this, 'record_order_deleted' ), 10, 1 );
		add_action( 'woocommerce_untrash_order', array( $this, 'record_cot_order_untrashed' ), 10, 1 );
		add_action( 'wcpos_invalidate', array( $this, 'record_invalidation' ), 10, 2 );
		// Extensions fire this one, so the bridge lives on the listener side
		// (ADR 0041): the 1.x name re-fires the 2.0 name until 2.2.
		add_action( 'woocommerce_pos_invalidate', array( $this, 'record_legacy_invalidation' ), 10, 2 );
	}

	/**
	 * Re-fire `woocommerce_pos_invalidate` (1.x) as `wcpos_invalidate`.
	 *
	 * @param string $object_type Canonical (singular) journal object type.
	 * @param int    $object_id   Changed object ID.
	 */
	public function record_legacy_invalidation( $object_type = '', $object_id = 0 ): void {
		_deprecated_hook( 'woocommerce_pos_invalidate', '2.0.0', 'wcpos_invalidate' );
		do_action( 'wcpos_invalidate', $object_type, $object_id );
	}

	/**
	 * Record an out-of-band change announced by an extension.
	 *
	 * Plugins fire `wcpos_invalidate` when they change a record's
	 * SERVED representation in a way no save hook announces — a filter-only
	 * output change (a pricing filter, an added payload field). The journal
	 * appends a pointer row; clients hydrate pointer rows by sequence, so the
	 * re-served payload carries the plugin's change. Formula fingerprints
	 * (#1742) will eventually make representation changes directly detectable;
	 * until then this action is the documented relief valve.
	 *
	 * `$object_type` is the registry's SINGULAR journal name: `product`,
	 * `variation`, `customer`, `order`, `tax_rate`, and the other journalled
	 * catalogue types. A plural (`products`) or unknown type is logged and
	 * ignored. Rows land with origin `invalidate` on every type.
	 *
	 * @since 1.10.3
	 *
	 * @param string $object_type Canonical (singular) journal object type.
	 * @param int    $object_id   Changed object ID.
	 */
	public function record_invalidation( $object_type = '', $object_id = 0 ): void {
		// Loose signature on purpose: a public action handler whose posture is
		// log-and-ignore — a one-arg or wrong-typed do_action() must not fatal
		// the calling plugin's request.
		$object_type = is_scalar( $object_type ) ? (string) $object_type : '';
		$object_id   = is_scalar( $object_id ) ? (int) $object_id : 0;
		$collection  = Collections::by_object_type( $object_type );
		if ( $object_id <= 0 || null === $collection || ! isset( $collection['journal'] ) ) {
			Logger::log( sprintf( 'WCPOS sync: ignored invalidation for object_type "%s" (id %d)', $object_type, $object_id ) );
			return;
		}

		if ( 'order' === $object_type ) {
			$this->record_order_change( $object_id, 'invalidate', false );
			return;
		}
		$loader = (string) ( $collection['identity']['loader'] ?? '' );
		if ( 'product' === $loader ) {
			$object = function_exists( 'wc_get_product' ) ? wc_get_product( $object_id ) : null;
			$this->record( $object_type, $object_id, false, self::object_revision( $object ), 'invalidate' );
			if ( 'variation' === $object_type ) {
				// Native variation paths always pair the parent row — the parent
				// document carries the variable price range — so an invalidation
				// must too, or the relief valve half-works. Recorded inline (not via
				// record_variation_parent) so the paired row keeps the 'invalidate'
				// origin the contract above promises for every row this action lands.
				$parent_id = function_exists( 'wp_get_post_parent_id' ) ? (int) wp_get_post_parent_id( $object_id ) : 0;
				if ( $parent_id > 0 ) {
					$parent = function_exists( 'wc_get_product' ) ? wc_get_product( $parent_id ) : null;
					$this->record( 'product', $parent_id, false, self::object_revision( $parent ), 'invalidate' );
				}
			}
			return;
		}
		if ( 'customer' === $loader ) {
			try {
				$customer = class_exists( '\\WC_Customer' ) ? new \WC_Customer( $object_id ) : null;
			} catch ( \Exception $e ) {
				Logger::log( sprintf( 'WCPOS sync: ignored invalidation for missing customer %d', $object_id ) );
				return;
			}
			$this->record( 'customer', $object_id, false, self::object_revision( $customer ), 'invalidate', true, 'invalidate' );
			return;
		}
		$this->record( $object_type, $object_id, false, '', 'invalidate' );
	}

	public function record_product_created( int $product_id ): void {
		$this->record_catalogue_object( 'product', $product_id, false );
	}

	public function record_product_updated( int $product_id ): void {
		$this->record_catalogue_object( 'product', $product_id, false );
	}

	public function record_variation_created( int $variation_id ): void {
		$this->record_catalogue_object( 'variation', $variation_id, false );
		$this->record_variation_parent( $variation_id );
	}

	public function record_variation_updated( int $variation_id ): void {
		$this->record_catalogue_object( 'variation', $variation_id, false );
		$this->record_variation_parent( $variation_id );
	}

	/** Record the representation change to a variation's parent product. */
	private function record_variation_parent( int $variation_id ): void {
		$parent_id = function_exists( 'wp_get_post_parent_id' ) ? (int) wp_get_post_parent_id( $variation_id ) : 0;
		if ( $parent_id > 0 ) {
			$this->record_catalogue_object( 'product', $parent_id, false );
		}
	}

	public function record_post_deleted( int $post_id ): void {
		$post_type = get_post_type( $post_id );
		if ( 'product' === $post_type ) {
			$this->record_catalogue_object( 'product', $post_id, true );
			return;
		}
		if ( 'product_variation' === $post_type ) {
			$this->record_catalogue_object( 'variation', $post_id, true );
			$this->record_variation_parent( $post_id );
			return;
		}
		if ( 'shop_coupon' === $post_type ) {
			$this->record( 'coupon', $post_id, true );
			return;
		}
		if ( 'shop_order' === $post_type ) {
			$this->record_order_deleted( $post_id );
		}
	}

	public function record_post_untrashed( int $post_id ): void {
		$post_type = get_post_type( $post_id );
		if ( 'product' === $post_type ) {
			$this->record_product_updated( $post_id );
			return;
		}
		if ( 'product_variation' === $post_type ) {
			$this->record_variation_updated( $post_id );
			return;
		}
		if ( 'shop_coupon' === $post_type ) {
			$this->record_coupon_updated( $post_id );
			return;
		}
		if ( 'shop_order' === $post_type ) {
			$this->record_order_untrashed( $post_id );
		}
	}

	public function record_coupon_created( int $coupon_id ): void {
		$this->record( 'coupon', $coupon_id, false );
	}

	public function record_coupon_updated( int $coupon_id ): void {
		$this->record( 'coupon', $coupon_id, false );
	}

	/** Map tracked product taxonomies to journal object types. */
	private static function term_taxonomy_object_types(): array {
		$map = array();
		foreach ( Collections::with( 'identity' ) as $row ) {
			if ( isset( $row['identity']['taxonomy'] ) ) {
				$map[ $row['identity']['taxonomy'] ] = $row['object_type'];
			}
		}
		return $map;
	}

	public function record_term_created( int $term_id, int $tt_id, string $taxonomy ): void {
		$this->record_term_change( $term_id, $taxonomy, 'create' );
	}

	public function record_term_edited( int $term_id, int $tt_id, string $taxonomy ): void {
		if ( self::is_attribute_taxonomy( $taxonomy ) ) {
			self::owe_attribute_change( 'renamed', $term_id );
		}
		$this->record_term_change( $term_id, $taxonomy, 'update' );
	}

	/** Only `$object_ids` still names the products: the relations are gone when this fires. */
	public function record_term_deleted( int $term_id, int $tt_id, string $taxonomy, $deleted_term = null, $object_ids = array() ): void {
		if ( self::is_attribute_taxonomy( $taxonomy ) ) {
			foreach ( (array) $object_ids as $object_id ) {
				self::owe_attribute_change( 'products', (int) $object_id );
			}
		}
		$this->record_term_change( $term_id, $taxonomy, 'delete' );
	}

	/** Record a saved global attribute: its label, slug or default sort order may have changed. */
	public function record_attribute_updated( int $attribute_id, $data = array() ): void {
		if ( isset( $data['attribute_name'] ) ) {
			self::owe_attribute_change( 'taxonomies', wc_attribute_taxonomy_name( $data['attribute_name'] ) );
		}
	}

	/** By prefix: a renamed attribute's taxonomy may not be registered yet in the same request. */
	private static function is_attribute_taxonomy( string $taxonomy ): bool {
		return 0 === strpos( $taxonomy, 'pa_' );
	}

	/**
	 * Remember one attribute change until {@see flush_pending_attribute_changes()}.
	 *
	 * @param string     $kind  See {@see $pending_attribute_changes}.
	 * @param int|string $value Term id, taxonomy or product id.
	 */
	private static function owe_attribute_change( string $kind, $value ): void {
		self::$pending_attribute_changes[ get_current_blog_id() ][ $kind ][ $value ] = true;
	}

	/** Write one row for every product and variation the owed attribute changes reach. */
	public function flush_pending_attribute_changes(): void {
		$pending                         = self::$pending_attribute_changes;
		self::$pending_attribute_changes = array();
		foreach ( $pending as $blog => $changes ) {
			$switch = is_multisite() && get_current_blog_id() !== $blog;
			if ( $switch ) {
				switch_to_blog( $blog );
			}
			try {
				foreach ( array_chunk( $this->attribute_change_post_ids( $changes ), self::ATTRIBUTE_FLUSH_CHUNK ) as $ids ) {
					$this->append_catalogue_rows( $ids, false, 'hook' );
				}
			} finally {
				if ( $switch ) {
					restore_current_blog();
				}
			}
		}
	}

	/**
	 * The posts one blog's owed attribute changes reach, each id once.
	 *
	 * @param array<string, array<int|string, true>> $changes Owed changes by kind.
	 * @return int[]
	 */
	private function attribute_change_post_ids( array $changes ): array {
		global $wpdb;

		// A changed name reaches the variations too: the till matches a variation to
		// its product by option name, so refreshing only the product breaks the match.
		$products = array_keys( $changes['products'] ?? array() );
		$renames  = array(
			array( 'tt.term_id', '%d', array_keys( $changes['renamed'] ?? array() ) ),
			array( 'tt.taxonomy', '%s', array_keys( $changes['taxonomies'] ?? array() ) ),
		);
		foreach ( $renames as list( $column, $format, $values ) ) {
			if ( array() !== $values ) {
				$sql      = "SELECT DISTINCT tr.object_id FROM {$wpdb->term_relationships} tr"
					. " JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id"
					. " WHERE {$column} IN (" . self::placeholders( $values, $format ) . ')';
				$products = array_merge( $products, $wpdb->get_col( $wpdb->prepare( $sql, $values ) ) );
			}
		}
		$ids = $products;
		foreach ( array_chunk( $products, self::ATTRIBUTE_FLUSH_CHUNK ) as $parents ) {
			$sql = "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'product_variation' AND post_parent IN (" . self::placeholders( $parents ) . ')';
			$ids = array_merge( $ids, $wpdb->get_col( $wpdb->prepare( $sql, $parents ) ) );
		}

		// A product with one term of the attribute has no order to get wrong.
		$reordered = array_keys( $changes['reordered'] ?? array() );
		if ( array() !== $reordered ) {
			$sql = "SELECT DISTINCT tr.object_id FROM {$wpdb->term_relationships} tr"
				. " JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id"
				. " JOIN {$wpdb->term_relationships} other_tr ON other_tr.object_id = tr.object_id AND other_tr.term_taxonomy_id <> tr.term_taxonomy_id"
				. " JOIN {$wpdb->term_taxonomy} other_tt ON other_tt.term_taxonomy_id = other_tr.term_taxonomy_id AND other_tt.taxonomy = tt.taxonomy"
				. ' WHERE tt.term_id IN (' . self::placeholders( $reordered ) . ')';
			$ids = array_merge( $ids, $wpdb->get_col( $wpdb->prepare( $sql, $reordered ) ) );
		}

		return array_values( array_unique( array_map( 'intval', $ids ) ) );
	}

	private function record_term_change( int $term_id, string $taxonomy, string $change_type ): void {
		$object_type = self::term_taxonomy_object_types()[ $taxonomy ] ?? null;
		if ( null !== $object_type ) {
			$this->record( $object_type, $term_id, 'delete' === $change_type );
		}
	}

	/** Record added or updated metadata for a tracked term. */
	public function record_term_meta_change( int $meta_id, int $term_id, $meta_key = '' ): void {
		$this->record_term_representation_change( $term_id, $meta_key );
	}

	/** Record deleted metadata for a tracked term. */
	public function record_term_meta_deleted( array $meta_ids, int $term_id, $meta_key = '' ): void {
		$this->record_term_representation_change( $term_id, $meta_key );
	}

	/** Resolve a meta hook's term and record it only when tracked. */
	private function record_term_representation_change( int $term_id, $meta_key ): void {
		$term = get_term( $term_id );
		if ( is_object( $term ) && isset( $term->taxonomy ) ) {
			if ( 'order' === $meta_key && self::is_attribute_taxonomy( (string) $term->taxonomy ) ) {
				self::owe_attribute_change( 'reordered', $term_id );
			}
			$this->record_term_change( $term_id, (string) $term->taxonomy, 'update' );
		}
	}

	public function record_tax_rate_created( int $tax_rate_id ): void {
		$this->record( 'tax_rate', $tax_rate_id, false );
	}

	public function record_tax_rate_updated( int $tax_rate_id ): void {
		$this->record( 'tax_rate', $tax_rate_id, false );
	}

	public function record_tax_rate_deleted( int $tax_rate_id ): void {
		$this->record( 'tax_rate', $tax_rate_id, true );
	}

	public function record_customer_created( int $customer_id ): void {
		$this->record_customer( $customer_id, false, true, 'create' );
	}

	/** WooCommerce create hooks for any user — definitive post-persist create with persisted dedup. */
	public function record_customer_created_persisted( int $customer_id ): void {
		$this->record_customer( $customer_id, false, false, 'create' );
	}

	/** Record the definitive post-persist customer update. */
	public function record_customer_updated( int $customer_id ): void {
		$this->record_customer( $customer_id, false, false );
	}

	/** Record a WordPress profile update as a customer update. */
	public function record_customer_profile_update( int $user_id, $old_user_data = null ): void {
		$this->record_customer( $user_id, false );
	}

	/** Record a customer role replacement. */
	public function record_customer_role_change( int $user_id, $role = '', $old_roles = array() ): void {
		$this->record_customer( $user_id, false );
	}

	/** add_user_role handler — any added role changes the served customer record. */
	public function record_customer_role_added( int $user_id, $role = '' ): void {
		$this->record_customer( $user_id, false );
	}

	/** Record a removed customer role as a present update. */
	public function record_customer_role_removed( int $user_id, $role = '' ): void {
		$this->record_customer( $user_id, false );
	}

	/** delete_user handler — deletion removes any user from the POS customer space. */
	public function record_customer_deleted( int $customer_id ): void {
		$this->record_customer( $customer_id, true, true, 'delete' );
	}

	public function record_order_created( int $order_id ): void {
		$this->record_order_change( $order_id, 'hook:create', false );
	}

	/**
	 * Mark an order's `hook:update` row as owed; the row lands on flush.
	 *
	 * See {@see $pending_updates} for why this is deferred. Direct callers
	 * that need an immediate row use {@see record_order_change()}.
	 *
	 * @param int                       $order_id Order id from the hook.
	 * @param \WC_Abstract_Order|mixed  $order    Order object from the hook (second
	 *                                            argument of `woocommerce_update_order`),
	 *                                            or anything else to fall back to a
	 *                                            refetch at flush time.
	 */
	public function record_order_updated( int $order_id, $order = null ): void {
		$order = $order instanceof \WC_Abstract_Order ? $order : null;
		$this->queue()->owe( 'order', $order_id, $order );
	}

	/**
	 * Write the owed `hook:update` row, if any.
	 *
	 * Called from {@see record_order_change()} before any other-origin row and
	 * from the shutdown flush. Safe to call repeatedly: a flushed order is no
	 * longer pending.
	 */
	public function flush_pending_order_updates(): void {
		if ( null !== self::$pending_updates ) {
			self::$pending_updates->flush();
		}
	}

	/**
	 * The `shutdown` callback: flush, then write every later update immediately.
	 */
	public function flush_pending_order_updates_at_shutdown(): void {
		$this->queue()->flush_at_shutdown();
	}

	/**
	 * Discard per-request coalescing state. Tests only: the PHPUnit process
	 * never reaches `shutdown`, so the static queue would leak between
	 * test cases otherwise.
	 *
	 * @internal
	 */
	public static function reset_request_state(): void {
		self::$pending_updates           = null;
		self::$pending_attribute_changes = array();
	}

	/** Bind the first journal instance to the request's shared queue. */
	private function queue(): Request_Write_Queue {
		if ( null === self::$pending_updates ) {
			self::$pending_updates = new Request_Write_Queue(
				1,
				function ( $type, $id, $order ): void {
					$this->record_order_change( $id, 'hook:update', false, $order );
				}
			);
		}
		return self::$pending_updates;
	}

	public function record_order_deleted( int $order_id ): void {
		$this->record_order_change( $order_id, 'hook:delete', true );
	}

	public function record_order_untrashed( int $order_id ): void {
		$this->record_order_change( $order_id, 'hook:untrash', false );
	}

	/**
	 * Record an HPOS order's restore once the status change has settled.
	 *
	 * `woocommerce_untrash_order` fires BEFORE the data store restores the
	 * status, so the row cannot be written there. The restore then performs
	 * MORE THAN ONE object save, so the journal row's modified_gmt must be read
	 * from the SETTLED order for checkpoint ordering. The revision is computed
	 * at pull time rather than stored here.
	 *
	 * Measured sequence for an HPOS untrash (status read from wc_orders):
	 *
	 *   woocommerce_untrash_order                stored=trash
	 *   after_order_object_save  object=pending  stored=wc-pending
	 *   after_order_object_save  object=pending  stored=wc-pending
	 *   woocommerce_order_status_changed         stored=wc-pending  from=trash
	 *
	 * `woocommerce_order_status_changed` fires once, last, with the stored
	 * status settled — so observe that instead. CPT orders never reach here:
	 * their restore fires only `untrashed_post` (see record_post_untrashed).
	 *
	 * @param int $order_id Order being restored.
	 */
	public function record_cot_order_untrashed( int $order_id ): void {
		$handler = function ( $id, $from ) use ( $order_id, &$handler ): void {
			if ( (int) $id !== $order_id || 'trash' !== $from ) {
				return;
			}
			remove_action( 'woocommerce_order_status_changed', $handler );
			$this->record_order_untrashed( $order_id );
		};
		add_action( 'woocommerce_order_status_changed', $handler, 10, 2 );
	}

	/**
	 * Append one order row immediately.
	 *
	 * @param int                      $order_id Order id.
	 * @param string                   $origin   Row origin (`hook:create`, `hook:update`, …).
	 * @param bool                     $deleted  Whether the row is a tombstone.
	 * @param \WC_Abstract_Order|mixed $order    The order object when the caller already holds it;
	 *                                           anything else triggers a refetch.
	 *
	 * @return bool Whether the insert succeeded.
	 */
	public function record_order_change( int $order_id, string $origin, bool $deleted, $order = null ): bool {
		global $wpdb;
		if ( $order_id <= 0 ) {
			return true; // No order has an id below 1, so there is nothing to write; see record().
		}
		if ( 'hook:update' !== $origin ) {
			if ( 'hook:create' === $origin && $this->queue()->owes( 'order', $order_id ) ) {
				// The Store API saves a checkout-draft several times BEFORE
				// `woocommerce_new_order` fires. Both rows would point at the same
				// live record, so the create row makes the owed update row redundant.
				$this->queue()->drop( 'order', $order_id );
			} else {
				// Land the owed update row FIRST so the stream never reads as
				// delete-then-update (a replay would resurrect a trashed order).
				$this->flush_pending_order_updates();
			}
		}
		if ( ! $order instanceof \WC_Abstract_Order ) {
			$order = wc_get_order( $order_id );
		}
		$modified_date = $order ? $order->get_date_modified() : null;
		$modified      = $modified_date ? gmdate( 'Y-m-d H:i:s', $modified_date->getTimestamp() ) : gmdate( 'Y-m-d H:i:s' );
		// Order revisions are computed at pull time from the served payload (ADR 0033,
		// #1746) — an order journal row is a change pointer, not a content stamp, so
		// the column is empty for live rows AND tombstones (#1757); readers branch on
		// the `deleted` flag.
		$now = gmdate( 'Y-m-d H:i:s' );
		return $this->insert_row(
			array(
				'object_type' => 'order',
				'object_id' => $order_id,
				'deleted' => $deleted ? 1 : 0,
				'revision' => '',
				'modified_gmt' => $modified,
				'origin' => $origin,
				'created_gmt' => $now,
			)
		);
	}

	private function record_catalogue_object( string $object_type, int $object_id, bool $deleted ): void {
		$object = function_exists( 'wc_get_product' ) ? wc_get_product( $object_id ) : null;
		$this->record( $object_type, $object_id, $deleted, self::object_revision( $object ) );
	}

	private function record_customer( int $customer_id, bool $deleted, bool $dedup = true, string $dedup_namespace = 'update' ): void {
		$customer = class_exists( '\\WC_Customer' ) ? new \WC_Customer( $customer_id ) : null;
		$this->record( 'customer', $customer_id, $deleted, self::object_revision( $customer ), 'hook', $dedup, $dedup_namespace );
	}

	private static function object_revision( $object ): string {
		$date = is_object( $object ) && method_exists( $object, 'get_date_modified' ) ? $object->get_date_modified() : null;
		return $date && method_exists( $date, 'getTimestamp' ) ? gmdate( 'Y-m-d H:i:s', $date->getTimestamp() ) : '';
	}

	public function record( string $object_type, int $object_id, bool $deleted, string $revision = '', string $origin = 'hook', bool $dedup = true, string $dedup_namespace = '' ): void {
		global $wpdb;
		// No server record has an id below 1. Customer 0 is the client's Guest sentinel,
		// and a row for it wedges the client's change-signal lane (customers?include=0).
		if ( $object_id <= 0 ) {
			return;
		}
		$dedup_key = null;
		if ( 'customer' === $object_type ) {
			$dedup_key = ( $dedup ? '' : 'persisted:' ) . $object_id . ':' . ( '' !== $dedup_namespace ? $dedup_namespace : ( $deleted ? 'delete' : 'update' ) );
			$recorded = $this->recorded( $dedup_key );
			if ( null !== $recorded ) {
				if ( $dedup ) {
					return; // a pre-persist duplicate carries no new state
				}
				if ( (int) $recorded < 0 ) {
					unset( self::$held[ - (int) $recorded ] );
				} else {
					$wpdb->delete( $this->table_name(), array( 'sequence' => (int) $recorded ), array( '%d' ) );
				}
			}
		}
		$started = microtime( true );
		$now = gmdate( 'Y-m-d H:i:s' );
		$this->insert_row(
			array(
				'object_type' => $object_type,
				'object_id' => $object_id,
				'deleted' => $deleted ? 1 : 0,
				'revision' => $revision,
				'modified_gmt' => $now,
				'origin' => $origin,
				'created_gmt' => $now,
			)
		);
		if ( null !== $dedup_key ) {
			$this->recorded_this_request[ $dedup_key ] = null !== self::$held ? -self::$held_key : ( $dedup ? true : (int) $wpdb->insert_id );
		}
		self::$request_write_ms += ( microtime( true ) - $started ) * 1000;
	}

	/** Return the persisted order-backfill cursor. */
	public function backfill_status(): array {
		$status = get_option( self::BACKFILL_OPTION, array() );
		$status = is_array( $status ) ? $status : array();

		return array(
			'status' => isset( $status['status'] ) ? (string) $status['status'] : 'idle',
			'nextPage' => isset( $status['nextPage'] ) ? max( 1, (int) $status['nextPage'] ) : 1,
			'pageSize' => isset( $status['pageSize'] ) ? max( 1, min( 250, (int) $status['pageSize'] ) ) : null,
			'processed' => isset( $status['processed'] ) ? max( 0, (int) $status['processed'] ) : 0,
			'lastOrderId' => isset( $status['lastOrderId'] ) ? max( 0, (int) $status['lastOrderId'] ) : 0,
			'lastRunGmt' => isset( $status['lastRunGmt'] ) ? (string) $status['lastRunGmt'] : null,
		);
	}

	/** Clear the full persisted order-backfill cursor. */
	public function reset_backfill_state(): void {
		delete_option( self::BACKFILL_OPTION );
	}

	/** Append one bounded page of existing orders to the journal. */
	public function run_backfill_chunk( int $limit ): array {
		$requested_limit = max( 1, min( 250, $limit ) );
		$status          = $this->backfill_status();
		if ( 'complete' === $status['status'] ) {
			return array_merge( $status, array( 'processedThisRun' => 0 ) );
		}

		$page_size     = null === $status['pageSize'] ? $requested_limit : (int) $status['pageSize'];
		$last_order_id = $status['lastOrderId'];
		$query_args    = array(
			'type' => 'shop_order',
			'limit' => $page_size,
			'orderby' => 'ID',
			'order' => 'ASC',
			'return' => 'ids',
		);
		$posts_where = null;
		if ( $last_order_id > 0 ) {
			if ( Order_Meta_Store::hpos() ) {
				$query_args['field_query'] = array(
					array(
						'field' => 'id',
						'value' => $last_order_id,
						'compare' => '>',
					),
				);
			} else {
				$posts_where = static function ( string $where ) use ( $last_order_id ): string {
					global $wpdb;
					return $where . $wpdb->prepare( " AND {$wpdb->posts}.ID > %d", $last_order_id );
				};
				add_filter( 'posts_where', $posts_where );
			}
		}
		try {
			/** @var array<int|numeric-string>|mixed $queried_ids The 'return' => 'ids' arg yields ids; the stub over-narrows to WC_Order[]. */
			$queried_ids = wc_get_orders( $query_args );
		} finally {
			if ( null !== $posts_where ) {
				remove_filter( 'posts_where', $posts_where );
			}
		}
		$ids = is_array( $queried_ids ) ? array_map( 'absint', $queried_ids ) : array();
		$processed_this_run = 0;
		$failed_this_run    = 0;
		foreach ( $ids as $id ) {
			if ( $this->record_order_change( $id, 'backfill', false ) ) {
				$processed_this_run++;
				$last_order_id = $id;
			} else {
				$failed_this_run++;
				break;
			}
		}

		$all_writes_succeeded = 0 === $failed_this_run;
		$complete             = $all_writes_succeeded && count( $ids ) < $page_size;
		$advance_page         = $all_writes_succeeded && count( $ids ) === $page_size;
		$next_status          = array(
			'status' => $complete ? 'complete' : 'running',
			'nextPage' => $advance_page ? $status['nextPage'] + 1 : $status['nextPage'],
			'pageSize' => $page_size,
			'processed' => $status['processed'] + $processed_this_run,
			'lastOrderId' => $last_order_id,
			'lastRunGmt' => gmdate( 'c' ),
		);
		update_option( self::BACKFILL_OPTION, $next_status, false );

		return array_merge( $next_status, array( 'processedThisRun' => $processed_this_run ) );
	}

	/**
	 * The catalogue pointer-stream's object types, projected from the registry —
	 * every journal-covered collection except orders (which consume the journal
	 * via the payload-windowed pull lane). Single source for the sequence-log
	 * `all` stream and the purge's per-stream head protection.
	 *
	 * @return string[]
	 */
	public static function catalogue_object_types(): array {
		$types = array();
		foreach ( Collections::with( 'journal' ) as $row ) {
			$object_type = (string) ( $row['journal']['object_type'] ?? '' );
			if ( '' !== $object_type && 'order' !== $object_type ) {
				$types[] = $object_type;
			}
		}

		return $types;
	}

	/**
	 * Head of the sequence space — the change stream's current end.
	 *
	 * With `$object_types`, the head is STREAM-SCOPED: the highest sequence any
	 * row of those types holds. Every reader must serve the head of the stream
	 * it serves — orders and catalogue share one AUTO_INCREMENT space, so the
	 * global head moves on foreign writes. A stream-scoped head is what lets a
	 * cursor actually reach `head` (the 304 idle condition) while the other
	 * lane keeps writing, and is the pre-unification semantic of both lanes.
	 *
	 * @param string[] $object_types Empty = global head (retention clamps only).
	 */
	public function head_sequence( array $object_types = array() ): int {
		global $wpdb;
		if ( ! $this->table_available() ) {
			return 0;
		}

		$types = array_values( array_filter( array_map( 'strval', $object_types ), static fn( string $t ): bool => '' !== $t ) );
		if ( array() === $types ) {
			return (int) $wpdb->get_var( 'SELECT MAX(sequence) FROM ' . $this->table_name() );
		}

		$placeholders = implode( ',', array_fill( 0, count( $types ), '%s' ) );

		return (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT MAX(sequence) FROM ' . $this->table_name() . " WHERE object_type IN ({$placeholders})", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- %s placeholder list generated from count().
				...$types
			)
		);
	}

	public function table_available(): bool {
		global $wpdb;
		$table = $this->table_name();
		return $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );
	}

	/** Return one sequence page for the order pull lane. */
	public function rows_after_sequence( int $sequence, int $limit, string $object_type = 'order' ): array {
		global $wpdb;
		if ( ! $this->table_available() ) {
			return array();
		}

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT sequence, object_id AS order_id, modified_gmt, revision, deleted, origin, created_gmt FROM ' . $this->table_name()
				. ' WHERE object_type = %s AND sequence > %d ORDER BY sequence ASC LIMIT %d',
				$object_type,
				max( 0, $sequence ),
				max( 1, min( 251, $limit ) )
			),
			ARRAY_A
		);

		return is_array( $rows ) ? array_map( array( self::class, 'normalize_order_row' ), $rows ) : array();
	}

	private static function normalize_order_row( array $row ): array {
		return array(
			'sequence' => isset( $row['sequence'] ) ? (int) $row['sequence'] : 0,
			'order_id' => isset( $row['order_id'] ) ? (int) $row['order_id'] : 0,
			'modified_gmt' => isset( $row['modified_gmt'] ) ? (string) $row['modified_gmt'] : gmdate( 'Y-m-d H:i:s' ),
			'revision' => isset( $row['revision'] ) ? (string) $row['revision'] : '',
			'deleted' => ! empty( $row['deleted'] ) ? 1 : 0,
			'origin' => isset( $row['origin'] ) ? (string) $row['origin'] : 'hook:update',
			'created_gmt' => isset( $row['created_gmt'] ) ? (string) $row['created_gmt'] : gmdate( 'Y-m-d H:i:s' ),
		);
	}

	/** Oldest sequence that remains available to incremental-sync clients. */
	public function oldest_sequence(): int {
		global $wpdb;

		return (int) $wpdb->get_var( 'SELECT MIN(sequence) FROM ' . $this->table_name() );
	}

	/** Delete one batch of superseded rows through the supplied sequence. */
	public function compact( int $cutoff_sequence, string $cutoff_gmt, int $batch ): int {
		global $wpdb;
		if ( $cutoff_sequence <= 0 || $batch <= 0 ) {
			return 0;
		}

		$table   = $this->table_name();
		$deleted = $wpdb->query(
			$wpdb->prepare(
				'DELETE FROM ' . $table . ' WHERE sequence <= %d AND sequence IN ('
				. ' SELECT sequence FROM ('
				. ' SELECT stale.sequence FROM ' . $table . ' stale'
				. ' WHERE stale.sequence <= %d'
				. ' AND stale.created_gmt < %s'
				. ' AND EXISTS ('
				. ' SELECT 1 FROM ' . $table . ' newer'
				. ' WHERE newer.object_type = stale.object_type'
				. ' AND newer.object_id = stale.object_id'
				. ' AND newer.sequence > stale.sequence'
				. ' ) ORDER BY stale.sequence ASC LIMIT %d'
				. ' ) compactable'
				. ' )',
				$cutoff_sequence,
				$cutoff_sequence,
				$cutoff_gmt,
				$batch
			)
		);

		return false === $deleted ? 0 : (int) $deleted;
	}

	/**
	 * Delete one batch of expired tombstones — the log's only LOSSY deletion.
	 *
	 * @param int    $cutoff_sequence Highest sequence this batch may remove.
	 * @param string $cutoff_gmt      Rows created before this are expired.
	 * @param int    $batch           Maximum rows to remove.
	 * @param array  $object_types    Restrict to one stream's types; empty = every type.
	 */
	public function prune_tombstones( int $cutoff_sequence, string $cutoff_gmt, int $batch, array $object_types = array() ): array {
		global $wpdb;
		$none = array(
			'deleted'   => 0,
			'watermark' => 0,
		);
		if ( $cutoff_sequence <= 0 || $batch <= 0 ) {
			return $none;
		}

		// Each stream is pruned under its OWN cutoff (Sync_Journal_Purge), so the
		// batch must not reach across streams: an order tombstone is not eligible
		// merely because the catalogue's cutoff cleared it.
		$types      = array_values( array_unique( array_filter( array_map( 'strval', $object_types ), static fn( string $type ): bool => '' !== $type ) ) );
		$type_where = '';
		$type_args  = array();
		if ( array() !== $types ) {
			$type_where = ' AND object_type IN (' . implode( ',', array_fill( 0, \count( $types ), '%s' ) ) . ')';
			$type_args  = $types;
		}

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT sequence, object_type FROM ' . $this->table_name()
				. ' WHERE deleted = 1 AND sequence <= %d AND created_gmt < %s' . $type_where // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- %s placeholder list generated from count().
				. ' ORDER BY sequence ASC LIMIT %d',
				$cutoff_sequence,
				$cutoff_gmt,
				...array_merge( $type_args, array( $batch ) )
			),
			ARRAY_A
		);
		if ( empty( $rows ) ) {
			return $none;
		}

		// Each pruned row raises ONLY its own object type's watermark: a client
		// reading a stream that never held these rows has missed nothing.
		$sequences = array();
		$per_type  = array();
		foreach ( $rows as $row ) {
			$sequence      = (int) $row['sequence'];
			$object_type   = (string) $row['object_type'];
			$sequences[]   = $sequence;
			$per_type[ $object_type ] = max( $per_type[ $object_type ] ?? 0, $sequence );
		}
		$watermark = max( $sequences );

		// Publish every watermark BEFORE deleting anything. A row deleted while
		// its type's horizon still reads below it is silently lost history — no
		// client would ever learn to reconcile it — so a failed write aborts the
		// whole batch and the next run retries it.
		foreach ( $per_type as $object_type => $sequence ) {
			$this->advance_prune_watermark( $object_type, $sequence );
			if ( $this->prune_watermark( array( $object_type ) ) < $sequence ) {
				return $none;
			}
		}

		$deleted = $wpdb->query(
			'DELETE FROM ' . $this->table_name()
			. ' WHERE sequence IN (' . implode( ',', $sequences ) . ')'
		);

		return array(
			'deleted'   => false === $deleted ? 0 : (int) $deleted,
			'watermark' => $watermark,
		);
	}

	/** Resolve a wall-clock cutoff to one stable sequence boundary. */
	public function sequence_at_or_before( string $cutoff_gmt ): int {
		global $wpdb;

		return (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT MAX(sequence) FROM ' . $this->table_name() . ' WHERE created_gmt < %s',
				$cutoff_gmt
			)
		);
	}

	/** Option holding one object type's lossy-prune watermark. */
	public static function prune_watermark_option( string $object_type ): string {
		return self::PRUNE_WATERMARK_OPTION_PREFIX . $object_type;
	}

	/**
	 * Highest sequence ever removed by lossy tombstone pruning FROM A STREAM.
	 *
	 * Mirrors head_sequence(): the caller names the object types its stream
	 * serves and gets that stream's boundary. An empty list means every
	 * registered type — the whole journal's boundary.
	 *
	 * @param array $object_types Object types the reading stream serves.
	 */
	public function prune_watermark( array $object_types = array() ): int {
		$watermark = 0;
		foreach ( self::watermark_object_types( $object_types ) as $object_type ) {
			$watermark = max( $watermark, (int) get_option( self::prune_watermark_option( $object_type ), 0 ) );
		}

		return $watermark;
	}

	/**
	 * Advance one object type's persisted watermark (never moves backwards).
	 *
	 * @param string $object_type Journal object type the pruned rows belonged to.
	 * @param int    $sequence    Highest sequence pruned for that type.
	 */
	public function advance_prune_watermark( string $object_type, int $sequence ): void {
		global $wpdb;
		if ( $sequence <= 0 || '' === $object_type ) {
			return;
		}

		$option = self::prune_watermark_option( $object_type );
		$wpdb->query(
			$wpdb->prepare(
				'INSERT INTO ' . $wpdb->options . " (option_name, option_value, autoload) VALUES (%s, %d, 'yes')"
				. ' ON DUPLICATE KEY UPDATE option_value = GREATEST(CAST(option_value AS UNSIGNED), %d)',
				$option,
				$sequence,
				$sequence
			)
		);
		wp_cache_delete( $option, 'options' );
		wp_cache_delete( 'alloptions', 'options' );
		wp_cache_delete( 'notoptions', 'options' );
	}

	/** Drop every per-type watermark — the journal's history is starting over. */
	public static function reset_prune_watermarks(): void {
		global $wpdb;

		// Trailing separator trimmed from the LIKE so this also clears the single
		// pre-stream-scoping watermark a pre-release install may still carry.
		$names = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s",
				$wpdb->esc_like( rtrim( self::PRUNE_WATERMARK_OPTION_PREFIX, '_' ) ) . '%'
			)
		);
		foreach ( (array) $names as $name ) {
			delete_option( (string) $name );
		}
	}

	/**
	 * Object types a watermark read covers: the named stream, or all of them.
	 *
	 * @param array $object_types Object types named by the caller.
	 */
	private static function watermark_object_types( array $object_types ): array {
		$types = array_values(
			array_filter(
				array_map( 'strval', $object_types ),
				static fn( string $type ): bool => '' !== $type
			)
		);
		if ( array() !== $types ) {
			return array_unique( $types );
		}

		return array_unique( array_merge( array( 'order' ), self::catalogue_object_types() ) );
	}

	/**
	 * One page of the change stream past a cursor, plus the head it was read against.
	 *
	 * `$hold_back` never moves a cursor past a number an open transaction may still commit:
	 * rows stop at the settled sequence and head drops to the stream's last row at or below
	 * it, never below `$since`. Without it the page reads exactly what it always has.
	 */
	public function page( array $object_types, int $since, int $limit, bool $hold_back = false ): array {
		global $wpdb;
		$types = array();
		foreach ( $object_types as $object_type ) {
			$object_type = (string) $object_type;
			if ( '' !== $object_type ) {
				$types[] = $object_type;
			}
		}
		// Read BEFORE the rows: every number up to it was visible then, so a row that commits
		// between the two reads waits for the next page instead of being jumped.
		$settled = $hold_back ? $this->settled_sequence( max( 0, $since ) ) : null;

		$sql  = 'SELECT sequence, object_id, object_type, deleted, revision, modified_gmt FROM ' . $this->table_name() . ' WHERE ';
		$args = array();
		if ( array() !== $types ) {
			$sql .= 'object_type IN (' . implode( ',', array_fill( 0, count( $types ), '%s' ) ) . ') AND ';
			$args = $types;
		}
		$sql .= 'sequence > %d';
		$args[] = max( 0, $since );
		if ( null !== $settled ) {
			$sql   .= ' AND sequence <= %d';
			$args[] = $settled;
		}
		$sql .= ' ORDER BY sequence ASC LIMIT %d';
		$args[] = max( 1, $limit );

		$rows = $wpdb->get_results( $wpdb->prepare( $sql, ...$args ), ARRAY_A );

		$head = $this->head_sequence( $types );
		if ( null !== $settled && $head > $settled ) {
			// Below the gap for a fresh client, which jumps to head; never below a held cursor, whose row may be gone.
			$in   = array() !== $types ? 'object_type IN (' . implode( ',', array_fill( 0, count( $types ), '%s' ) ) . ') AND ' : '';
			$head = max( $since, (int) $wpdb->get_var( $wpdb->prepare( 'SELECT MAX(sequence) FROM ' . $this->table_name() . ' WHERE ' . $in . 'sequence <= %d', ...array_merge( $types, array( $settled ) ) ) ) );
		}

		return array(
			'rows' => array_map(
				static function ( array $row ): array {
					return self::normalize_row( $row );
				},
				is_array( $rows ) ? $rows : array()
			),
			'head' => $head,
		);
	}

	/**
	 * The highest sequence at or above `$since` that a cursor at `$since` may move to.
	 *
	 * Every type shares one AUTO_INCREMENT, so a number is missing only when no row holds it.
	 * The first missing number whose next row is young (either way, so a row stamped ahead by
	 * a fast clock cannot hold) may be an open transaction; older gaps are permanent.
	 */
	private function settled_sequence( int $since ): int {
		global $wpdb;
		$tail = $wpdb->get_results( $wpdb->prepare( 'SELECT sequence, created_gmt FROM ' . $this->table_name() . ' WHERE sequence > %d ORDER BY sequence DESC LIMIT %d', $since, self::HOLD_BACK_SCAN ), ARRAY_A );
		if ( ! is_array( $tail ) || array() === $tail ) {
			return $since; // No rows, or a failed read: settle nothing.
		}
		$tail = array_reverse( $tail );
		// A full tail may start above unread numbers: its first row is then taken as following the one before.
		$previous = \count( $tail ) < self::HOLD_BACK_SCAN ? $since : (int) $tail[0]['sequence'] - 1;
		$now      = time();
		foreach ( $tail as $row ) {
			$sequence = (int) $row['sequence'];
			$created  = strtotime( (string) $row['created_gmt'] . ' UTC' );
			if ( $sequence !== $previous + 1 && false !== $created && abs( $now - $created ) < self::HOLD_BACK_SECONDS ) {
				return $previous;
			}
			$previous = $sequence;
		}

		return $previous;
	}

	/** Coerce a raw journal row to the served scalar types. */
	private static function normalize_row( array $row ): array {
		return array(
			'sequence' => isset( $row['sequence'] ) ? (int) $row['sequence'] : 0,
			'object_id' => isset( $row['object_id'] ) ? (int) $row['object_id'] : 0,
			'object_type' => isset( $row['object_type'] ) ? (string) $row['object_type'] : '',
			'deleted' => ! empty( $row['deleted'] ) ? 1 : 0,
			'revision' => isset( $row['revision'] ) ? (string) $row['revision'] : '',
			'modified_gmt' => isset( $row['modified_gmt'] ) ? (string) $row['modified_gmt'] : gmdate( 'Y-m-d H:i:s' ),
		);
	}
}
