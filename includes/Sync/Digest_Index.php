<?php
/**
 * WCPOS sync store component.
 *
 * @package WCPOS\WooCommercePOS\Sync
 */

namespace WCPOS\WooCommercePOS\Sync;

use WCPOS\WooCommercePOS\Logger;
use WCPOS\WooCommercePOS\Services\Barcode_Field;
use WCPOS\WooCommercePOS\Services\Order_Meta_Store;

// phpcs:disable Squiz.Commenting, Generic.Commenting -- Ported lab documentation is preserved verbatim.
// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Queries use internal table names and generated SQL fragments.

/**
 * The READ half of the integrity-digest store — the sync engine's query object.
 *
 * {@see Integrity_Digest} owns the WRITE half (hook-time upserts, deletes and the
 * rebuild); this class owns every question the read surface asks of the digest
 * store, and the canonical SQL both halves share. Callers name a COLLECTION, a
 * bucket RANGE and (optionally) FILTERS — never a table, a column or a JOIN.
 *
 * Three questions, one per REST consumer:
 *
 *   - {@see bucket_aggregates} — stored-vs-current BIT_XOR per id-range bucket (the scan).
 *   - {@see bucket_drift}      — the per-id mismatches inside ONE bucket (the drill-down).
 *   - {@see bucket_listing}    — the authoritative live {id, digest, object_type} for one bucket.
 *
 * Plus the two scoping questions the same id-space owns:
 * {@see published_product_ids} (the readable-catalog filter, one home for a rule
 * that used to be re-spelled in every consumer) and {@see needs_product_rebuild}.
 *
 * Servable scoping — publish state and POS visibility — lives HERE rather than in
 * the controllers, so "what the POS may see" is answered identically wherever the
 * digest store is read. Visibility comes from {@see Pos_Visibility}, unchanged.
 */
final class Digest_Index {

	/**
	 * Legacy baseline of postmeta keys covered by the product/variation digest. Must include every key the
	 * sql-bypass fixture mutates (_price and _regular_price today — see
	 * class-fixtures-controller.php sql_bypass()) plus the keys a
	 * hook-bypassing import/inventory tool plausibly touches.
	 *
	 * Changing the MEMBERSHIP of this set moves two things, with two different
	 * levers (ADR 0036): the STORED digests rebuild automatically — this set
	 * feeds {@see digest_formula_fingerprint}, whose move schedules the guarded
	 * product-digest rebuild — and the digests CLIENTS hold go stale, which is
	 * what bumping Config_Fingerprint::PAYLOAD_CONTRACT_VERSION for BOTH owners
	 * (products AND variations — the set is shared) in the same commit repairs.
	 * Reordering without a membership change is a no-op everywhere (SQL sorts).
	 * The fingerprint tests pin the semantic set.
	 */
	public const DIGESTED_META_KEYS = array( '_global_unique_id', '_price', '_regular_price', '_sale_price', '_sku', '_stock', '_stock_status' );

	/**
	 * Option recording the key set the STORED digests were computed from.
	 * Never autoloaded — read only on the scan path. See {@see digest_formula_fingerprint}.
	 */
	public const FORMULA_FP_OPTION = 'wcpos_integrity_digest_formula_fp';

	/**
	 * Customer usermeta folded into the digest (ADR 0015, Leg-3 phase 7). Kept small + stable —
	 * identity/existence fields the POS keys on, NOT every usermeta row (a churny meta bloats the digest
	 * with irrelevant drift). The customer's core columns (email, display name, registered) come from
	 * wp_users directly; these four are the identifying usermeta. The site-prefixed `capabilities`
	 * meta joins them at runtime in {@see customer_digest_select_sql} (the prefix is per-site, so it
	 * cannot live in a const): roles are part of the served record under #1379, and a hookless
	 * capabilities write (direct update_user_meta/SQL/import) must drift the digest so the
	 * integrity scan can repair the stale role — no role/profile hook fires for those writes.
	 *
	 * Changing the MEMBERSHIP of this set (ADR 0036): bump
	 * Config_Fingerprint::PAYLOAD_CONTRACT_VERSION for `customers` in the same
	 * commit so clients re-pull — and know that the STORED customer digests have
	 * NO automatic rebuild trigger today: {@see digest_formula_fingerprint} folds
	 * the product keys only, so the scan reports store-wide false customer drift
	 * until a manual rebuild. Extending the rebuild trigger to this set is
	 * #1756 phase 2/3 work; until it lands, a change here also needs a
	 * deliberate rebuild plan. The fingerprint tests pin the semantic set.
	 */
	public const CUSTOMER_DIGESTED_META_KEYS = array( 'first_name', 'last_name', 'billing_email', 'billing_phone' );

	/**
	 * Order postmeta folded into the digest under the CPT (legacy) storage path (ADR 0015, Leg-3 phase 7).
	 * Under HPOS these live as wc_orders COLUMNS (total_amount, customer_id) so no meta join is needed;
	 * this allowlist only applies to the wp_posts fallback. Kept minimal — existence/identity signal.
	 *
	 * Changing the MEMBERSHIP of this set (ADR 0036): bump
	 * Config_Fingerprint::PAYLOAD_CONTRACT_VERSION for `orders` in the same
	 * commit. Like the customer set, it has NO automatic stored-digest rebuild
	 * trigger today ({@see digest_formula_fingerprint} folds product keys only) —
	 * #1756 phase 2/3 owns that. The fingerprint tests pin the semantic set.
	 */
	public const ORDER_DIGESTED_META_KEYS = array( '_order_total', '_customer_user' );

	/**
	 * The digest object_types sharing the wp_posts (product-space) id range.
	 */
	public const OBJECT_TYPES_SQL = "('product','variation')";

	/** The wp_posts types that make up the product id-space, as an SQL list. */
	public const PRODUCT_POST_TYPES_SQL = "('product','product_variation')";
	/** Statuses outside the live product (and order) set, as an SQL list. The published-only scope is published_product_predicate_sql(). */
	public const EXCLUDED_POST_STATUSES_SQL = "('trash','auto-draft')";

	/**
	 * Request-level memo for {@see digested_meta_keys}, KEYED BY BLOG ID. The hook write path
	 * recomputes the digest on every product save, and the barcode key costs an option read to
	 * resolve, so the set is resolved once per blog per request. Deliberately NOT invalidated
	 * when the setting changes mid-request: every digest written during one request must use
	 * ONE key set, or the stored side of a single request disagrees with itself.
	 *
	 * The blog-id key is load-bearing on multisite (the plugin network-activates). `barcode_field`
	 * is a per-site option and `Abstract_Section::read()` re-reads it uncached, so the SETTING
	 * follows switch_to_blog() correctly — a process-wide memo would not, and a batch that walks
	 * sites would then digest site B's products under site A's barcode key: the stored side would
	 * silently cover the wrong meta key, which is the exact staleness this class exists to catch.
	 *
	 * @var array<int, string[]>
	 */
	private static array $memoized_digested_meta_keys = array();

	/**
	 * The postmeta keys the product/variation digest ACTUALLY covers: the legacy baseline plus
	 * the site's configured WCPOS barcode key (mono#1234).
	 *
	 * The barcode field is merchant-configurable to any meta key, and only `_sku` /
	 * `_global_unique_id` are baseline keys. A custom carrier key was therefore undigested:
	 * a hookless write to it (importer, direct SQL, inventory tool) produced no journal row
	 * and no digest mismatch, so a till's barcodes went stale INDEFINITELY — the one field
	 * cashiers key on. Folding the configured key in closes that at tier-2 latency.
	 *
	 * Sorted so the set has ONE spelling, which is what makes
	 * {@see digest_formula_fingerprint} stable across requests.
	 *
	 * @return string[]
	 */
	public static function digested_meta_keys(): array {
		$blog_id = get_current_blog_id();
		if ( ! isset( self::$memoized_digested_meta_keys[ $blog_id ] ) ) {
			$keys = array_values( array_unique( array_merge( self::DIGESTED_META_KEYS, array( Barcode_Field::meta_key() ) ) ) );
			sort( $keys );
			self::$memoized_digested_meta_keys[ $blog_id ] = $keys;
		}

		return self::$memoized_digested_meta_keys[ $blog_id ];
	}

	/**
	 * Fingerprint of the key set the digest formula currently uses.
	 *
	 * Stored and live digests are only comparable when BOTH were computed from the same key
	 * set. Change the set without rebuilding and every stored digest is an old-formula value:
	 * every bucket mismatches at once and the merchant sees a store-wide false "N records need
	 * attention" for data that is already correct. So the set that produced the stored digests
	 * is recorded (by {@see \WCPOS\WooCommercePOS\Sync\Integrity_Digest::rebuild}) and
	 * compared on scan.
	 */
	public static function digest_formula_fingerprint(): string {
		return md5( implode( ',', self::digested_meta_keys() ) );
	}

	/**
	 * Fingerprint of the BARE baseline — the formula every install used before mono#1234.
	 *
	 * The upgrade path must not flood. Installs upgrading into this code have no recorded
	 * fingerprint, and assuming the worst would schedule a rebuild on every store. A default
	 * store (barcode = `_sku` or `_global_unique_id`, both already baseline keys) has an
	 * unchanged set, so seeding the missing option with THIS value rebuilds only the stores
	 * whose formula genuinely moved: the custom-carrier ones.
	 */
	public static function legacy_formula_fingerprint(): string {
		$keys = self::DIGESTED_META_KEYS;
		sort( $keys );

		return md5( implode( ',', $keys ) );
	}

	/**
	 * The POS servable-set contract (ADR 0014 WP-M5). Injectable for tests; the
	 * default instance reads the live visibility option.
	 */
	private Pos_Visibility $visibility;

	public function __construct( ?Pos_Visibility $visibility = null ) {
		$this->visibility = $visibility ?? new Pos_Visibility();
	}

	public function table_name(): string {
		global $wpdb;

		return $wpdb->prefix . Health::STORED_DIGEST_TABLE;
	}

	/**
	 * Raise the session `group_concat_max_len` before ANY query built on {@see row_digest_select_sql}.
	 * That expression GROUP_CONCATs the digested meta; MySQL's default (1024 bytes) SILENTLY TRUNCATES
	 * for a row with many/large meta. And because the consumers (hook upsert, rebuild, scan,
	 * drill-down, bucket listing) MUST produce byte-identical digests, a truncation on one path but not
	 * another is a PERMANENT false-drift bug — the bucket never converges. So raise it identically
	 * everywhere the expression runs.
	 */
	public function raise_group_concat_max_len(): void {
		global $wpdb;
		$wpdb->query( 'SET SESSION group_concat_max_len = 1048576' );
	}

	/**
	 * Canonical per-row digest SELECT, shared verbatim by the hook upsert,
	 * the scan's current-side aggregate, the drill-down and the rebuild —
	 * the stored-vs-current comparison is only sound when every consumer
	 * computes the digest with the byte-identical expression.
	 *
	 * 64-bit digest — CAST(CONV(SUBSTRING(MD5(CONCAT_WS('|', ...)),1,16),16,10) AS UNSIGNED) — over the wp_posts content columns plus
	 * the {@see digested_meta_keys} rows (key=value pairs ordered by meta_key then
	 * meta_id, so duplicate meta rows digest deterministically). Every
	 * nullable operand is COALESCE'd because CONCAT_WS silently SKIPS NULL
	 * arguments — ('a', NULL, 'b') would collide with ('a', 'b', '') —
	 * while COALESCE keeps every position present and deterministic.
	 *
	 * $where_sql may reference alias p and contain placeholders; callers
	 * run the final statement through $wpdb->prepare.
	 *
	 * @internal Engine-internal: the digest expression, not a read-surface contract.
	 */
	public function row_digest_select_sql( string $where_sql = '' ): string {
		global $wpdb;
		// esc_sql because one of these keys is merchant-settable free text: the
		// `barcode_field` setting's REST validator accepts any string, so an
		// apostrophe would otherwise terminate the IN list — breaking EVERY digest
		// query (hook upsert and scan alike) and taking the integrity backstop down
		// with it. The baseline keys are literals; the barcode key is not.
		$meta_keys_sql = "('" . implode( "','", array_map( 'esc_sql', self::digested_meta_keys() ) ) . "')";

		return 'SELECT p.ID AS id,'
			. " CASE WHEN p.post_type = 'product_variation' THEN 'variation' ELSE 'product' END AS object_type,"
			. " CAST(CONV(SUBSTRING(MD5(CONCAT_WS('|',"
			. ' p.ID,'
			. " COALESCE(p.post_title,''),"
			. " COALESCE(p.post_excerpt,''),"
			. " COALESCE(p.post_content,''),"
			. " COALESCE(p.post_status,''),"
			. ' COALESCE(p.post_parent,0),'
			. ' COALESCE(p.menu_order,0),'
			. " COALESCE(p.post_modified_gmt,''),"
			. " COALESCE(GROUP_CONCAT(CONCAT(pm.meta_key,'=',COALESCE(pm.meta_value,'')) ORDER BY pm.meta_key ASC, pm.meta_id ASC SEPARATOR '|'),'')"
			// 64-bit digest (ADR 0014 M1): the top 16 hex of MD5 → an integer that still folds under
			// BIT_XOR and fits the BIGINT UNSIGNED column, dropping the CRC32 collision floor from
			// 2^-32 to 2^-64 (a stable per-bucket false "in sync" is unacceptable in a convergence
			// backstop, and CRC32 is linear so structured bulk edits correlate collisions).
			. ')),1,16),16,10) AS UNSIGNED) AS crc'
			. " FROM {$wpdb->posts} p"
			. " LEFT JOIN {$wpdb->postmeta} pm ON pm.post_id = p.ID AND pm.meta_key IN {$meta_keys_sql}"
			. ' WHERE ' . $this->live_product_predicate_sql( 'p' )
			. ( '' === $where_sql ? '' : ' AND ' . $where_sql )
			. ' GROUP BY p.ID';
	}

	/**
	 * Canonical per-CUSTOMER digest SELECT (ADR 0015, Leg-3 phase 7) — the wp_users analogue of
	 * {@see row_digest_select_sql}. Same 64-bit MD5-derived formula (BIT_XOR-foldable), over a customer's
	 * identity columns + the allowlisted usermeta. ALL wp_users rows are POS customers under #1379
	 * (1.9 parity). `$where_sql` narrows to a single user for the hook upsert (`u.ID = %d`);
	 * empty selects every user.
	 *
	 * @internal Engine-internal: the digest expression, not a read-surface contract.
	 */
	public function customer_digest_select_sql( string $where_sql = '' ): string {
		global $wpdb;
		$meta_keys_sql = "('" . implode( "','", array_merge( self::CUSTOMER_DIGESTED_META_KEYS, array( $wpdb->prefix . 'capabilities' ) ) ) . "')";

		return 'SELECT u.ID AS id,'
			. " 'customer' AS object_type,"
			. " CAST(CONV(SUBSTRING(MD5(CONCAT_WS('|',"
			. ' u.ID,'
			. " COALESCE(u.user_email,''),"
			. " COALESCE(u.display_name,''),"
			. " COALESCE(u.user_registered,''),"
			. " COALESCE(GROUP_CONCAT(CONCAT(um.meta_key,'=',COALESCE(um.meta_value,'')) ORDER BY um.meta_key ASC, um.umeta_id ASC SEPARATOR '|'),'')"
			// 64-bit digest (ADR 0014 M1): top 16 hex of MD5 → BIGINT UNSIGNED, folds under BIT_XOR.
			. ')),1,16),16,10) AS UNSIGNED) AS crc'
			. " FROM {$wpdb->users} u"
			. " LEFT JOIN {$wpdb->usermeta} um ON um.user_id = u.ID AND um.meta_key IN {$meta_keys_sql}"
			. ( '' === $where_sql ? '' : ' WHERE ' . $where_sql )
			. ' GROUP BY u.ID';
	}

	/**
	 * Canonical per-ORDER digest SELECT (ADR 0015, Leg-3 phase 7) — HPOS/CPT-aware. Under HPOS orders live
	 * in WooCommerce's own {prefix}wc_orders table (status/total/customer are COLUMNS); under legacy CPT
	 * they're wp_posts + postmeta. Per install exactly ONE path runs (an install is HPOS or CPT, never both),
	 * so stored-vs-current always uses the same path — self-consistent. Same 64-bit formula.
	 *
	 * `$id_condition` narrows to a single order / a bucket range using the neutral `{id}` placeholder,
	 * substituted with the path's real id column (o.id HPOS, p.ID CPT) so callers stay path-agnostic.
	 *
	 * LIVE-VERIFY: the HPOS column set is shape-asserted here (fake wpdb); verify against a real HPOS store.
	 *
	 * @internal Engine-internal: the digest expression, not a read-surface contract.
	 */
	public function order_digest_select_sql( string $id_condition = '' ): string {
		global $wpdb;
		$hpos = Order_Meta_Store::hpos();
		$id_col = $hpos ? 'o.id' : 'p.ID';
		$condition = '' === $id_condition ? '' : ' AND ' . str_replace( '{id}', $id_col, $id_condition );

		if ( $hpos ) {
			$orders_table = $wpdb->prefix . 'wc_orders';
			return 'SELECT o.id AS id,'
				. " 'order' AS object_type,"
				. " CAST(CONV(SUBSTRING(MD5(CONCAT_WS('|',"
				. ' o.id,'
				. " COALESCE(o.status,''),"
				. " COALESCE(o.type,''),"
				. " COALESCE(o.total_amount,''),"
				. ' COALESCE(o.customer_id,0),'
				. " COALESCE(o.date_updated_gmt,''))),1,16),16,10) AS UNSIGNED) AS crc"
				. " FROM {$orders_table} o"
				. ' WHERE ' . $this->live_order_predicate_sql( 'o' )
				. $condition;
		}

		$meta_keys_sql = "('" . implode( "','", self::ORDER_DIGESTED_META_KEYS ) . "')";
		return 'SELECT p.ID AS id,'
			. " 'order' AS object_type,"
			. " CAST(CONV(SUBSTRING(MD5(CONCAT_WS('|',"
			. ' p.ID,'
			. " COALESCE(p.post_status,''),"
			. " COALESCE(p.post_modified_gmt,''),"
			. " COALESCE(GROUP_CONCAT(CONCAT(pm.meta_key,'=',COALESCE(pm.meta_value,'')) ORDER BY pm.meta_key ASC, pm.meta_id ASC SEPARATOR '|'),''))),1,16),16,10) AS UNSIGNED) AS crc"
			. " FROM {$wpdb->posts} p"
			. " LEFT JOIN {$wpdb->postmeta} pm ON pm.post_id = p.ID AND pm.meta_key IN {$meta_keys_sql}"
			. ' WHERE ' . $this->live_order_predicate_sql( 'p' )
			. $condition
			. ' GROUP BY p.ID';
	}

	/**
	 * Whether an order was created within the integrity window (ADR 0036).
	 * NULL means the order is gone, so stored-side scans can still detect deletes.
	 *
	 * @internal Engine-internal SQL predicate; $id_expr is never request data.
	 */
	public function order_window_predicate_sql( string $id_expr ): string {
		$schema = Order_Meta_Store::schema();

		return "(SELECT window_order.{$schema['created']} IS NOT NULL AND window_order.{$schema['created']} >= DATE_SUB(UTC_TIMESTAMP(), INTERVAL "
			. Integrity_Digest::ORDER_DIGEST_WINDOW_DAYS . ' DAY)'
			. " FROM {$schema['orders']} window_order WHERE window_order.{$schema['id']} = {$id_expr})";
	}

	/**
	 * Bulk-read the STORED 64-bit digests for ONE collection's id-space -> `[id => digest string]`.
	 *
	 * ONE reader for every id-space. The registry row names the object types the
	 * collection stores (products carries product+variation; customers and orders
	 * carry their own), so no id-space can bleed into another's reconcile and a
	 * fourth id-space needs no fourth body. A collection with no digest group reads
	 * nothing rather than falling through to the products digests.
	 *
	 * The digest is BIGINT UNSIGNED (above PHP_INT_MAX), so it is returned as a
	 * STRING (ADR 0014 M1). Ids with no stored digest yet (never hooked/rebuilt) are
	 * simply absent from the result.
	 *
	 * @param string $collection Canonical plural collection name.
	 * @param int[]  $ids        Requested ids in the collection's own id-space.
	 *
	 * @return array<int, string>
	 */
	public function read_digests( string $collection, array $ids ): array {
		if ( Digest_Support::is_disabled() ) {
			return array();
		}
		global $wpdb;
		// Order/customer upserts are coalesced per request and land at shutdown
		// (see Integrity_Digest::$pending_digests). A read inside the same
		// request — the pull lane stamping `_rxdb_digest` after a write — must
		// see the settled digest, so land what is owed before reading.
		Integrity_Digest::flush_pending_digests();
		$object_types = self::digest_object_types( $collection );
		if ( array() === $object_types ) {
			return array();
		}
		$ids = array_values(
			array_unique(
				array_filter(
					array_map( 'intval', $ids ),
					static function ( $id ) {
						return $id > 0;
					}
				)
			)
		);
		if ( array() === $ids ) {
			return array();
		}
		$placeholders = implode( ',', array_fill( 0, \count( $ids ), '%d' ) );
		$rows         = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT object_id, digest FROM ' . $this->table_name()
				. ' WHERE ' . self::object_type_predicate_sql( $object_types )
				. ' AND object_id IN (' . $placeholders . ')',
				...$ids
			),
			ARRAY_A
		);
		$out = array();
		foreach ( (array) $rows as $row ) {
			$out[ (int) $row['object_id'] ] = (string) $row['digest'];
		}

		return $out;
	}

	/**
	 * Narrow a collection's ids to what this store will still serve — the digest
	 * endpoint's authoritative-absence answer.
	 *
	 * FAIL-OPEN, deliberately: on ANY SQL error every requested id comes back
	 * servable. The caller turns an UNservable id into `deleted: true` and the till
	 * acts on that by dropping its local record — for orders, order data — so a
	 * database hiccup must never be able to manufacture a deletion. The same rule
	 * covers a collection this store cannot answer for at all.
	 *
	 * @param string $collection Canonical plural collection name.
	 * @param int[]  $ids        Requested ids in request order.
	 *
	 * @return int[] Servable ids in request order.
	 */
	public function servable( string $collection, array $ids ): array {
		global $wpdb;
		$ids = array_values( array_map( 'intval', $ids ) );
		if ( array() === $ids ) {
			return array();
		}
		$row       = Collections::row( $collection );
		$live_rows = isset( $row['digest']['live_rows'] ) ? (string) $row['digest']['live_rows'] : '';
		// Products are the one collection whose servability is NARROWER than a live
		// row: POS visibility and the readable-catalog scope both apply, so the
		// richer reader owns them. Every other id-space is exactly its live row.
		$servable = $row['digest']['servable'] ?? null;
		if ( null === $servable && ( '' === $live_rows || ! method_exists( $this, $live_rows ) ) ) {
			return $ids;
		}
		$wpdb->last_error = '';
		if ( null !== $servable ) {
			$servable_ids = $this->$servable( $ids, true );
		} else {
			$predicate    = (string) \call_user_func( array( $this, $live_rows ), 'requested.id' );
			$requested    = implode( ' UNION ALL ', array_fill( 0, \count( $ids ), 'SELECT %d AS id' ) );
			$servable_ids = $wpdb->get_col(
				$wpdb->prepare(
					'SELECT requested.id FROM (' . $requested . ') requested WHERE ' . $predicate,
					...$ids
				)
			);
		}
		/** @var string $last_error */
		$last_error = $wpdb->last_error;

		return '' !== $last_error
			? $ids
			: array_values( array_intersect( $ids, array_map( 'intval', (array) $servable_ids ) ) );
	}

	/**
	 * The registry's digest object types for a collection; empty when the collection
	 * owns no digest id-space (fail closed — never a fall-through to products).
	 *
	 * @return string[]
	 */
	private static function digest_object_types( string $collection ): array {
		$row = Collections::row( $collection );

		return isset( $row['digest']['object_types'] ) ? (array) $row['digest']['object_types'] : array();
	}

	/**
	 * `object_type = 'x'` for a single-type id-space, `object_type IN (...)` for a
	 * shared one. Values are registry constants, never request data.
	 *
	 * @param string[] $object_types Stored object types.
	 */
	private static function object_type_predicate_sql( array $object_types ): string {
		$quoted = array();
		foreach ( $object_types as $object_type ) {
			$quoted[] = "'" . $object_type . "'";
		}

		return 1 === \count( $quoted )
			? 'object_type = ' . $quoted[0]
			: 'object_type IN (' . implode( ',', $quoted ) . ')';
	}

	/**
	 * Live-row predicate reused by the drill-down's deleted branch and the rebuild's orphan prune.
	 *
	 * @internal Engine-internal SQL fragment.
	 */
	public function live_row_exists_sql( string $id_expr ): string {
		global $wpdb;

		return "EXISTS (SELECT 1 FROM {$wpdb->posts} lp WHERE lp.ID = {$id_expr}"
			. ' AND ' . $this->live_product_predicate_sql( 'lp' ) . ')';
	}

	/**
	 * Customer analogue of {@see live_row_exists_sql}: the id still names any WordPress user (ADR 0015).
	 *
	 * @internal Engine-internal SQL fragment.
	 */
	public function customer_live_row_exists_sql( string $id_expr ): string {
		global $wpdb;

		return "EXISTS (SELECT 1 FROM {$wpdb->users} lu WHERE lu.ID = {$id_expr})";
	}

	/**
	 * Order analogue of {@see live_row_exists_sql} — HPOS/CPT-aware (ADR 0015, Leg-3 phase 7).
	 *
	 * @internal Engine-internal SQL fragment.
	 */
	public function order_live_row_exists_sql( string $id_expr ): string {
		global $wpdb;
		if ( Order_Meta_Store::hpos() ) {
			$orders_table = $wpdb->prefix . 'wc_orders';
			return "EXISTS (SELECT 1 FROM {$orders_table} lo WHERE lo.id = {$id_expr}"
				. ' AND ' . $this->live_order_predicate_sql( 'lo' ) . ')';
		}
		return "EXISTS (SELECT 1 FROM {$wpdb->posts} lp WHERE lp.ID = {$id_expr}"
			. ' AND ' . $this->live_order_predicate_sql( 'lp' ) . ')';
	}

	/**
	 * Stored-vs-current bucket aggregate over one id window (the integrity scan).
	 *
	 * Bucket aggregate: BIT_XOR over per-row 64-bit digests, deliberately instead of
	 * MD5(GROUP_CONCAT(... ORDER BY id)). XOR is commutative and associative, so the
	 * aggregate needs no ORDER BY and carries no group_concat_max_len truncation
	 * hazard; its state is a constant-size integer regardless of bucket population.
	 * Record counts travel alongside so add/delete imbalances that could cancel in
	 * XOR still flag.
	 *
	 * Digests are unsigned 64-bit (ADR 0014 M1) — above PHP_INT_MAX, so an (int) cast
	 * would SATURATE two distinct high-bit values to the same number and report a
	 * drifted bucket as `match`, hiding drift. They stay strings end to end.
	 *
	 * `max_id` is the larger of both sides' max id, so orphaned stored digests past
	 * the last live post still get scanned before the walk is called complete.
	 *
	 * @param array $range { Bucket window. @type int $bucket_size, @type int $start, @type int $end }
	 * @return array{buckets: array<int, array<string, mixed>>, max_id: int}
	 *
	 * @throws \RuntimeException When a query carrying the product scope fails.
	 */
	public function bucket_aggregates( array $range, string $collection = 'products', array $filters = array() ): array {
		global $wpdb;
		$bucket_size  = max( 1, (int) ( $range['bucket_size'] ?? 1 ) );
		$window_start = max( 0, (int) ( $range['start'] ?? 0 ) );
		$window_end   = max( 0, (int) ( $range['end'] ?? 0 ) );
		$digest       = Collections::row( $collection )['digest'] ?? null;
		if ( null === $digest ) {
			return array(
				'buckets' => array(),
				'max_id'  => 0,
			);
		}
		$publish      = isset( Collections::row( $collection )['digest']['published_ids'] ) && 'publish' === ( $filters['status'] ?? '' );
		$object_types = "('" . implode( "','", $digest['object_types'] ) . "')";
		$order_window = 'orders' === $collection ? ' AND ' . $this->order_window_predicate_sql( $digest['id_column'] ) : '';
		$current_sql  = $this->{$digest['select']}( $digest['id_column'] . ' >= %d AND ' . $digest['id_column'] . ' < %d' . $order_window );
		$current_scope = $publish ? $this->product_servable_predicate_sql( 't.id', true ) : array(
			'sql' => '',
			'args' => array(),
		);
		$stored_scope  = $publish ? $this->product_servable_predicate_sql( 'd.object_id', true ) : array(
			'sql' => '',
			'args' => array(),
		);
		$current_join  = $publish ? $this->servable_product_join_sql( 't.id' ) : '';
		$stored_join   = $publish ? $this->servable_product_join_sql( 'd.object_id' ) : '';
		// The extension scope narrows the products id-space whether or not the scan is publish-scoped.
		$current_product_scope = isset( $digest['servable'] ) ? self::product_scope_sql( 't.id' ) : '';
		$stored_product_scope  = isset( $digest['servable'] ) ? self::product_scope_sql( 'd.object_id' ) : '';
		// Without a servable scope the clause opens the WHERE, so its leading ' AND ' goes.
		$current_where = '' === $current_scope['sql'] ? (string) substr( $current_product_scope, 5 ) : $current_scope['sql'] . $current_product_scope;
		// A gone order has no creation date; retain its stored digest as the deletion signal until rebuild.
		$stored_order_window = 'orders' === $collection ? ' AND COALESCE(' . $this->order_window_predicate_sql( 'd.object_id' ) . ', 1)' : '';

		// Current side: one SQL pass — per-row canonical digests aggregated
		// per bucket inside the DB engine. Raw rows are digested for
		// DETECTION only; hydration goes through filtered REST (ADR 0003).
		// Raise group_concat_max_len so the current-side digest matches the
		// stored-side (written by the hook) byte-for-byte (ADR 0014 / no truncation drift).
		$this->raise_group_concat_max_len();
		if ( '' !== $current_product_scope ) {
			$wpdb->last_error = '';
		}
		$current_rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT FLOOR(t.id / %d) AS bucket, COUNT(*) AS record_count, BIT_XOR(t.crc) AS digest'
				. ' FROM (' . $current_sql . ') t' . $current_join . ( '' === $current_where ? '' : ' WHERE ' . $current_where )
				. ' GROUP BY bucket ORDER BY bucket',
				$bucket_size,
				$window_start,
				$window_end,
				...$current_scope['args']
			),
			ARRAY_A
		);
		self::fail_on_scope_error( $current_product_scope );

		// Stored side: one SQL pass over the hook-maintained digest table.
		if ( '' !== $stored_product_scope ) {
			$wpdb->last_error = '';
		}
		$stored_rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT FLOOR(d.object_id / %d) AS bucket, COUNT(*) AS record_count, BIT_XOR(d.digest) AS digest'
				. ' FROM ' . $this->table_name() . ' d' . $stored_join
				. ' WHERE d.object_type IN ' . $object_types
				. $stored_order_window
				. ' AND d.object_id >= %d AND d.object_id < %d' . ( '' === $stored_scope['sql'] ? '' : ' AND ' . $stored_scope['sql'] ) . $stored_product_scope
				. ' GROUP BY bucket ORDER BY bucket',
				$bucket_size,
				$window_start,
				$window_end,
				...$stored_scope['args']
			),
			ARRAY_A
		);
		self::fail_on_scope_error( $stored_product_scope );

		$sides = array();
		foreach ( \is_array( $stored_rows ) ? $stored_rows : array() as $row ) {
			$sides[ (int) $row['bucket'] ]['stored'] = $row;
		}
		foreach ( \is_array( $current_rows ) ? $current_rows : array() as $row ) {
			$sides[ (int) $row['bucket'] ]['current'] = $row;
		}
		ksort( $sides );

		$buckets = array();
		foreach ( $sides as $bucket => $side ) {
			$stored_count   = isset( $side['stored'] ) ? (int) $side['stored']['record_count'] : 0;
			$current_count  = isset( $side['current'] ) ? (int) $side['current']['record_count'] : 0;
			// A side with no rows is '0', the XOR of nothing (what the client's xor64([]) gives).
			$stored_digest  = isset( $side['stored'] ) ? (string) $side['stored']['digest'] : '0';
			$current_digest = isset( $side['current'] ) ? (string) $side['current']['digest'] : '0';
			$buckets[]      = array(
				'bucket'         => $bucket,
				'range'          => array(
					'start' => $bucket * $bucket_size,
					'end' => ( $bucket + 1 ) * $bucket_size,
				),
				'stored_count'   => $stored_count,
				'current_count'  => $current_count,
				'stored_digest'  => $stored_digest,
				'current_digest' => $current_digest,
				'match'          => $stored_count === $current_count && $stored_digest === $current_digest,
			);
		}

		// Completion id: the larger of the last LIVE id under the collection's own
		// servable predicate and the last STORED id. The live side is MAX(id)
		// straight off the base table — wrapping the un-windowed per-row digest
		// SELECT as a derived table just to take its max digested the whole
		// collection on every scan page (0.4–3 s on real stores; #1805, ADR 0038).
		$live_max  = $this->live_max_id_sql( $collection, $publish );
		$max_query = 'SELECT GREATEST(COALESCE((' . $live_max['sql'] . '), 0),'
			. ' COALESCE((SELECT MAX(d.object_id) FROM ' . $this->table_name() . ' d'
			. ' WHERE d.object_type IN ' . $object_types . $stored_order_window . '), 0))';
		$max_id    = (int) $wpdb->get_var( empty( $live_max['args'] ) ? $max_query : $wpdb->prepare( $max_query, ...$live_max['args'] ) );

		return array(
			'buckets' => $buckets,
			'max_id' => $max_id,
		);
	}

	/**
	 * Per-id stored-vs-current comparison inside ONE bucket (the scan drill-down).
	 *
	 * Three mismatch shapes: changed (both sides present, digests differ),
	 * missing_stored (live row never digested — created without hooks or
	 * pre-backfill), deleted (stored digest whose row is gone — hook-bypassing
	 * delete). Digests stay strings (ADR 0014 M1) and are null where the side is
	 * absent.
	 *
	 * @param array $range { Bucket window. @type int $start, @type int $end }
	 *
	 * @return array<int, array<string, mixed>>
	 *
	 * @throws \RuntimeException When the query carrying the product scope fails.
	 */
	public function bucket_drift( array $range ): array {
		global $wpdb;
		$range_start = max( 0, (int) ( $range['start'] ?? 0 ) );
		$range_end   = max( 0, (int) ( $range['end'] ?? 0 ) );
		$digest      = Collections::row( 'products' )['digest'];
		$table       = $this->table_name();
		$cur_scope   = isset( $digest['servable'] ) ? self::product_scope_sql( 'cur.id' ) : '';
		$d_scope     = isset( $digest['servable'] ) ? self::product_scope_sql( 'd.object_id' ) : '';

		// Same-formula invariant: the current side must digest identically to the stored side.
		$this->raise_group_concat_max_len();
		if ( '' !== $cur_scope . $d_scope ) {
			$wpdb->last_error = '';
		}
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT cur.id AS id,'
				. " CASE WHEN d.digest IS NULL THEN 'missing_stored' ELSE 'changed' END AS status,"
				. ' d.digest AS stored_digest, cur.crc AS current_digest, cur.object_type AS object_type'
				. ' FROM (' . $this->{$digest['select']}( $digest['id_column'] . ' >= %d AND ' . $digest['id_column'] . ' < %d' ) . ') cur'
				. " LEFT JOIN {$table} d ON d.object_id = cur.id AND d.object_type = cur.object_type"
				. ( '' === $cur_scope ? ' WHERE d.digest IS NULL OR d.digest <> cur.crc' : ' WHERE (d.digest IS NULL OR d.digest <> cur.crc)' . $cur_scope )
				. ' UNION ALL'
				. " SELECT d.object_id AS id, 'deleted' AS status, d.digest AS stored_digest, NULL AS current_digest, d.object_type AS object_type"
				. " FROM {$table} d"
				. ' WHERE d.object_type IN ' . "('" . implode( "','", $digest['object_types'] ) . "')"
				. ' AND d.object_id >= %d AND d.object_id < %d'
				. ' AND NOT ' . $this->{$digest['live_rows']}( 'd.object_id' ) . $d_scope
				. ' ORDER BY id ASC',
				$range_start,
				$range_end,
				$range_start,
				$range_end
			),
			ARRAY_A
		);
		self::fail_on_scope_error( $cur_scope . $d_scope );

		return array_map(
			static function ( array $row ): array {
				return array(
					'id' => (int) $row['id'],
					'status' => (string) $row['status'],
					'object_type' => (string) ( $row['object_type'] ?? '' ),
					// Unsigned 64-bit (ADR 0014 M1): keep as strings — a (int) cast (and JS Number) can't
					// hold values above PHP_INT_MAX / 2^53 without precision loss.
					'stored_digest' => null === $row['stored_digest'] ? null : (string) $row['stored_digest'],
					'current_digest' => null === $row['current_digest'] ? null : (string) $row['current_digest'],
				);
			},
			\is_array( $rows ) ? $rows : array()
		);
	}

	/**
	 * The authoritative current {id, digest, object_type} for every live SERVABLE record whose id falls
	 * in the given range of the collection's own id-space (products/variations over wp_posts, customers
	 * over wp_users, orders over HPOS or CPT). Digests come from the SAME 64-bit formula the client's
	 * manifest stores, so the two compare apples-to-apples.
	 *
	 * Products carry the servable scoping the pull filter applies, so the reconcile prunes anything the
	 * POS may no longer see: the optional `status => publish` readable-catalog filter, and ALWAYS the
	 * POS-hidden (`online_only`) ids. READ-SIDE ONLY — a visibility toggle changes no product row (no
	 * hook fires), so stored per-record digests are never touched; omitting the ids from this read is
	 * enough because the client folds THIS list. Products and variations share the wp_posts id-space, so
	 * their two hidden lists union safely on cur.id.
	 *
	 * @param string $collection Digest id-space owner: products | customers | orders.
	 * @param array  $range      { @type int $start, @type int $end }
	 * @param array  $filters    { @type string $status 'publish' scopes products to the readable catalog. }
	 *
	 * @return array<int, array{id: int, digest: string, object_type: string}>
	 *
	 * @throws \RuntimeException When the query carrying the product scope fails.
	 */
	public function bucket_listing( string $collection, array $range, array $filters = array() ): array {
		global $wpdb;
		$range_start = max( 0, (int) ( $range['start'] ?? 0 ) );
		$range_end   = max( 0, (int) ( $range['end'] ?? 0 ) );

		$servable_join   = '';
		$servable_filter = '';
		$servable_args   = array();
		$product_scope   = '';
		$digest          = Collections::row( $collection )['digest'] ?? null;
		if ( null === $digest ) {
			return array();
		}
		$order_window = 'orders' === $collection ? ' AND ' . $this->order_window_predicate_sql( $digest['id_column'] ) : '';
		$inner_sql = $this->{$digest['select']}( $digest['id_column'] . ' >= %d AND ' . $digest['id_column'] . ' < %d' . $order_window );
		if ( isset( $digest['servable'] ) ) {
			$servable_join = " INNER JOIN {$wpdb->posts} catalog_post ON catalog_post.ID = cur.id";
			if ( 'publish' === ( $filters['status'] ?? '' ) ) {
				$servable_join .= " LEFT JOIN {$wpdb->posts} parent_product ON parent_product.ID = catalog_post.post_parent"
					. " AND catalog_post.post_type = 'product_variation'";
			}
			$servable        = $this->product_servable_predicate_sql( 'cur.id', 'publish' === ( $filters['status'] ?? '' ) );
			$product_scope   = self::product_scope_sql( 'cur.id' );
			$servable_filter = ( '' === $servable['sql'] ? '' : ' WHERE ' . $servable['sql'] ) . $product_scope;
			$servable_args   = $servable['args'];
		}

		// Same-formula invariant + GROUP_CONCAT stability, exactly as the scan's current side.
		$this->raise_group_concat_max_len();
		if ( '' !== $product_scope ) {
			$wpdb->last_error = '';
		}
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT cur.id AS id, cur.crc AS digest, cur.object_type AS object_type FROM ('
				. $inner_sql
				. ') cur' . $servable_join . $servable_filter . ' ORDER BY cur.id ASC',
				$range_start,
				$range_end,
				...$servable_args
			),
			ARRAY_A
		);
		self::fail_on_scope_error( $product_scope );

		return array_map(
			static function ( array $row ): array {
				return array(
					'id' => (int) $row['id'],
					// Unsigned 64-bit (ADR 0014 M1): keep as a string — (int)/JS Number lose precision above 2^53.
					'digest' => (string) $row['digest'],
					'object_type' => (string) $row['object_type'],
				);
			},
			\is_array( $rows ) ? $rows : array()
		);
	}

	/**
	 * Narrow product-space ids to the readable catalog: published products, and variations whose parent
	 * product is published. The SAME rule {@see bucket_listing} applies with `status => publish`, so the
	 * prime-pass digest read and the reconcile listing can never disagree about what "publish" means.
	 *
	 * @param int[] $ids Requested product-space ids.
	 *
	 * @return int[] The subset that is readable, in the caller's order.
	 */
	public function published_product_ids( array $ids ): array {
		global $wpdb;
		$ids = array_values( array_map( 'intval', $ids ) );
		if ( array() === $ids ) {
			return array();
		}
		$placeholders  = implode( ',', array_fill( 0, \count( $ids ), '%d' ) );
		$published_ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT p.ID FROM {$wpdb->posts} p"
				. " LEFT JOIN {$wpdb->posts} parent ON parent.ID = p.post_parent AND p.post_type = 'product_variation'"
				. ' WHERE p.ID IN (' . $placeholders . ')'
				. ' AND ' . $this->published_product_predicate_sql( 'p', 'parent' ) . self::product_scope_sql( 'p.ID' ),
				...$ids
			)
		);

		return array_values( array_intersect( $ids, array_map( 'intval', (array) $published_ids ) ) );
	}

	/** Narrow product-space ids to the integrity scan's canonical servable membership. */
	public function servable_product_ids( array $ids, bool $publish = false ): array {
		global $wpdb;
		$ids = array_values( array_map( 'intval', $ids ) );
		if ( array() === $ids ) {
			return array();
		}
		$placeholders = implode( ',', array_fill( 0, \count( $ids ), '%d' ) );
		$servable     = $this->product_servable_predicate_sql( 'catalog_post.ID', $publish );
		$query_args   = array_merge( $ids, $servable['args'] );
		$servable_ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT catalog_post.ID FROM {$wpdb->posts} catalog_post"
				. ( $publish ? " LEFT JOIN {$wpdb->posts} parent_product ON parent_product.ID = catalog_post.post_parent AND catalog_post.post_type = 'product_variation'" : '' )
				. ' WHERE catalog_post.ID IN (' . $placeholders . ') AND ' . $servable['sql'] . self::product_scope_sql( 'catalog_post.ID' ),
				...$query_args
			)
		);

		return array_values( array_intersect( $ids, array_map( 'intval', (array) $servable_ids ) ) );
	}

	/**
	 * True when the product space holds live rows but carries NO stored digests at all — the
	 * "stored side was never backfilled (or was wiped)" signal the scan answers with a guarded rebuild
	 * instead of reporting the whole catalog as drift.
	 */
	public function needs_product_rebuild(): bool {
		global $wpdb;

		return (bool) $wpdb->get_var(
			'SELECT EXISTS (SELECT 1 FROM ' . $wpdb->posts . ' p'
			. ' WHERE ' . $this->live_product_predicate_sql( 'p' ) . ' LIMIT 1)'
			. ' AND NOT EXISTS (SELECT 1 FROM ' . $this->table_name()
			. ' WHERE object_type IN ' . self::OBJECT_TYPES_SQL . ' LIMIT 1)'
		);
	}

	/**
	 * The products id-space scope as a clause to append to a WHERE: `' AND (<predicate>)'`, or ''.
	 *
	 * @internal Sync read-side use only; extensions hook the filter, not this method.
	 *
	 * @param string $id_expr  Qualified SQL expression for the product or variation ID at the call site.
	 * @param bool   $prepared True when the query later goes through $wpdb->prepare, so a literal `%` is doubled.
	 */
	public static function product_scope_sql( string $id_expr, bool $prepared = true ): string {
		/**
		 * Filters the SQL predicate that scopes the products id-space of the sync digest.
		 *
		 * Some product rows are never sent to the POS, for example translations in another language when
		 * the hydrated pull is language-filtered. Such rows must be left out of the integrity scan, the
		 * drill-down and the products listing; otherwise their stored digests, which can go stale when an
		 * extension writes them through direct `$wpdb`, drift for good and the scan never matches.
		 *
		 * The predicate is applied at read time to every read that decides which products and variations
		 * belong to the digest id-space (the scan, the drill-down, the listing and the publish-mode `/digests`
		 * membership answers; the non-publish `/digests` read of named ids is not scoped), on both the stored
		 * and the current side, and to the products fast path. It must
		 * select exactly the rows the hydrated products and variations pull serves for the request being
		 * answered; a predicate that differs from the pull makes the till prune and re-pull rows on every
		 * reconcile. On a multi-store site (Pro) the request's store is
		 * `\WCPOS\WooCommercePOS\Sync\Store_Scope::current()`, null when the request names no store. The
		 * predicate may differ per store; the scan cache is keyed on the predicate string.
		 *
		 * Write it as an exclusion (`NOT EXISTS (SELECT 1 FROM … WHERE <col> = {$id_expr} AND …)`) so that
		 * ids with no row in the extension's table, including deleted ones, stay in scope. Do not use
		 * `{$id_expr} NOT IN (SELECT …)`: a subquery that yields a single NULL puts every product out of
		 * scope and empties the till's catalog. A variation whose parent product is excluded must be
		 * excluded too, even when the variation has no row of its own in the extension's table. It must
		 * be deterministic within a request. Do not use `$wpdb->prepare` placeholders: escape values
		 * yourself (`esc_sql`, `absint`). A literal `%` is handled. Combine with an incoming non-empty
		 * $scope rather than replacing it. Return '' for no scope. When the extension cannot name the
		 * language, return `$scope` unchanged; never build a predicate from an empty value.
		 *
		 * Example, keeping only the store's language on a WPML site, where `my_store_language()` stands
		 * for the extension's own store-to-language mapping and returns null when it has none. The example
		 * assumes the pull hides untranslated products; a "display as translated" site needs a predicate
		 * that keeps them:
		 *
		 *     add_filter( 'wcpos_product_digest_scope_sql', function ( $scope, $id_expr ) {
		 *         global $wpdb;
		 *         $lang   = my_store_language( \WCPOS\WooCommercePOS\Sync\Store_Scope::current() )
		 *             ?? apply_filters( 'wpml_default_language', null );
		 *         if ( null === $lang || '' === $lang ) {
		 *             return $scope;
		 *         }
		 *         $tr     = "{$wpdb->prefix}icl_translations";
		 *         $clause = "NOT EXISTS (SELECT 1 FROM {$tr} wcpos_tr WHERE wcpos_tr.element_id = {$id_expr}"
		 *             . " AND wcpos_tr.element_type IN ('post_product','post_product_variation')"
		 *             . " AND wcpos_tr.language_code <> '" . esc_sql( $lang ) . "')"
		 *             . " AND NOT EXISTS (SELECT 1 FROM {$wpdb->posts} wcpos_var"
		 *             . " JOIN {$tr} wcpos_ptr ON wcpos_ptr.element_id = wcpos_var.post_parent"
		 *             . " WHERE wcpos_var.ID = {$id_expr} AND wcpos_var.post_type = 'product_variation'"
		 *             . " AND wcpos_ptr.element_type = 'post_product'"
		 *             . " AND wcpos_ptr.language_code <> '" . esc_sql( $lang ) . "')";
		 *         return '' === $scope ? $clause : "({$scope}) AND {$clause}";
		 *     }, 10, 2 );
		 *
		 * @since 2.0.10
		 *
		 * @param string $scope   SQL predicate, default ''.
		 * @param string $id_expr Qualified SQL expression for the product or variation ID at the call site.
		 */
		$predicate = apply_filters( 'wcpos_product_digest_scope_sql', '', $id_expr );
		if ( ! \is_string( $predicate ) || '' === trim( $predicate ) ) {
			return '';
		}

		return ' AND (' . ( $prepared ? str_replace( '%', '%%', $predicate ) : $predicate ) . ')';
	}

	/**
	 * Fail a scoped read whose query errored, so an extension's broken predicate never reads as an empty
	 * bucket (the till would prune that bucket and re-pull it on every reconcile). An empty scope checks nothing.
	 *
	 * @param string $scope The product scope clause the read carried, '' for none.
	 *
	 * @throws \RuntimeException When the scope is set and the last query failed.
	 */
	private static function fail_on_scope_error( string $scope ): void {
		global $wpdb;
		if ( '' === $scope || '' === $wpdb->last_error ) {
			return;
		}
		Logger::error( 'Digest scope query failed: ' . $wpdb->last_error );

		throw new \RuntimeException( 'Digest scope query failed.' );
	}

	/**
	 * The readable-catalog predicate over a post alias and its parent alias — a published product,
	 * or a variation whose parent product is published. One home for the rule. The wcpos/v2 products
	 * ID fast path ({@see \WCPOS\WooCommercePOS\API\V2\Proxy\Products_Proxy_Behavior::fast_response()}) calls it too.
	 */
	public static function published_product_predicate_sql( string $post_alias, string $parent_alias ): string {
		return "(({$post_alias}.post_type = 'product' AND {$post_alias}.post_status = 'publish')"
			. " OR ({$post_alias}.post_type = 'product_variation' AND {$parent_alias}.post_type = 'product'"
			. " AND {$parent_alias}.post_status = 'publish'))";
	}

	/**
	 * A LIVE product-space row over a `wp_posts` alias: a product or variation that
	 * is not trashed/auto-draft. ONE spelling for the digest SELECT, the live-row
	 * probes, the rebuild guard and the completion id — the scan is only sound
	 * while every side agrees on what "live" means.
	 */
	private function live_product_predicate_sql( string $alias ): string {
		return "{$alias}.post_type IN " . self::PRODUCT_POST_TYPES_SQL
			. " AND {$alias}.post_status NOT IN " . self::EXCLUDED_POST_STATUSES_SQL;
	}

	/**
	 * A LIVE order over the active order store's alias — `wc_orders` under HPOS,
	 * `wp_posts` under legacy CPT — with the same one-spelling rule as
	 * {@see live_product_predicate_sql}.
	 */
	private function live_order_predicate_sql( string $alias ): string {
		if ( Order_Meta_Store::hpos() ) {
			return "{$alias}.type = 'shop_order' AND {$alias}.status NOT IN " . self::EXCLUDED_POST_STATUSES_SQL;
		}

		return "{$alias}.post_type = 'shop_order' AND {$alias}.post_status NOT IN " . self::EXCLUDED_POST_STATUSES_SQL;
	}

	/**
	 * The joins {@see product_servable_predicate_sql} reads through: the post row
	 * behind `$id_expr` as `catalog_post`, and its parent as `parent_product` when
	 * it is a variation. One spelling for every side of the scan.
	 */
	private function servable_product_join_sql( string $id_expr ): string {
		global $wpdb;

		return " INNER JOIN {$wpdb->posts} catalog_post ON catalog_post.ID = {$id_expr}" . $this->parent_product_join_sql();
	}

	/**
	 * `catalog_post`'s parent as `parent_product` when it is a variation (NULL otherwise).
	 */
	private function parent_product_join_sql(): string {
		global $wpdb;

		return " LEFT JOIN {$wpdb->posts} parent_product ON parent_product.ID = catalog_post.post_parent AND catalog_post.post_type = 'product_variation'";
	}

	/**
	 * `MAX(id)` of a collection's LIVE rows under the same predicate its digest
	 * SELECT uses — off the base table, never through a digested row (#1805).
	 *
	 * Customers are every `wp_users` row (#1379), so this is the primary key's end.
	 * Orders and products carry a type/status predicate, so this is one index pass
	 * over the live rows of that type — the honest floor, since no index ends on
	 * the id under a status filter. Under the published product scope the servable
	 * predicate (published, or a variation of a published parent, and not POS-hidden)
	 * applies to the post row itself, exactly as the windowed sides apply it.
	 *
	 * @return array{sql: string, args: array<int, int>}
	 */
	private function live_max_id_sql( string $collection, bool $publish ): array {
		$digest = Collections::row( $collection )['digest'] ?? null;
		if ( null === $digest ) {
			return array(
				'sql'  => 'SELECT NULL WHERE 1 = 0',
				'args' => array(),
			);
		}
		return $this->{$digest['live_max']}( $publish );
	}

	private function customer_live_max_id_sql(): array {
		global $wpdb;
		return array(
			'sql' => "SELECT MAX(u.ID) FROM {$wpdb->users} u",
			'args' => array(),
		);
	}

	private function order_live_max_id_sql(): array {
		global $wpdb;
		if ( Order_Meta_Store::hpos() ) {
			$orders_table = $wpdb->prefix . 'wc_orders';
			return array(
				'sql' => "SELECT MAX(o.id) FROM {$orders_table} o WHERE " . $this->live_order_predicate_sql( 'o' )
					. ' AND ' . $this->order_window_predicate_sql( 'o.id' ),
				'args' => array(),
			);
		}
		return array(
			'sql' => "SELECT MAX(p.ID) FROM {$wpdb->posts} p WHERE " . $this->live_order_predicate_sql( 'p' )
				. ' AND ' . $this->order_window_predicate_sql( 'p.ID' ),
			'args' => array(),
		);
	}

	private function product_live_max_id_sql( bool $publish ): array {
		global $wpdb;
		if ( ! $publish ) {
			return array(
				'sql' => "SELECT MAX(p.ID) FROM {$wpdb->posts} p WHERE " . $this->live_product_predicate_sql( 'p' ),
				'args' => array(),
			);
		}
		$scope = $this->product_servable_predicate_sql( 'catalog_post.ID', true );
		return array(
			'sql' => "SELECT MAX(catalog_post.ID) FROM {$wpdb->posts} catalog_post" . $this->parent_product_join_sql()
				. ' WHERE ' . $scope['sql'],
			'args' => $scope['args'],
		);
	}

	private function product_servable_predicate_sql( string $id_expr, bool $publish ): array {
		$predicates = array(
			'catalog_post.post_type IN ' . self::PRODUCT_POST_TYPES_SQL,
			'catalog_post.post_status NOT IN ' . self::EXCLUDED_POST_STATUSES_SQL,
		);
		if ( $publish ) {
			$predicates[] = $this->published_product_predicate_sql( 'catalog_post', 'parent_product' );
		}
		$hidden = $this->pos_hidden_product_ids();
		if ( array() !== $hidden ) {
			$predicates[] = $id_expr . ' NOT IN (' . implode( ',', array_fill( 0, \count( $hidden ), '%d' ) ) . ')';
		}
		return array(
			'sql' => implode( ' AND ', $predicates ),
			'args' => $hidden,
		);
	}

	/**
	 * Product-space ids hidden from the POS (`online_only`), products and variations unioned — they share
	 * the wp_posts id-space. Read through the {@see Pos_Visibility} contract, never from the option.
	 *
	 * @return int[]
	 */
	private function pos_hidden_product_ids(): array {
		return array_values(
			array_unique(
				array_map(
					'intval',
					array_merge(
						$this->visibility->hidden_ids( Pos_Visibility::PRODUCTS ),
						$this->visibility->hidden_ids( Pos_Visibility::VARIATIONS )
					)
				)
			)
		);
	}
}
