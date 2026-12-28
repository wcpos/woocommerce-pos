<?php
/**
 * Order collection writer.
 *
 * @package WCPOS\WooCommercePOS\API\V2\Writers
 */

// phpcs:disable Squiz.Commenting, Generic.Commenting -- Lifecycle docblocks are intentionally concise.

namespace WCPOS\WooCommercePOS\API\V2\Writers;

use WCPOS\WooCommercePOS\Logger;
use WCPOS\WooCommercePOS\Payments\Contract\Completion_History;
use WCPOS\WooCommercePOS\Payments\Contract\Completion_Origin;
use WCPOS\WooCommercePOS\Payments\Contract\Descriptor_Builder;
use WCPOS\WooCommercePOS\Payments\Contract\Ledger;
use WCPOS\WooCommercePOS\Payments\Contract\Money;
use WCPOS\WooCommercePOS\Payments\Contract\Order_Lock;
use WCPOS\WooCommercePOS\Payments\Contract\Sale_State;
use WCPOS\WooCommercePOS\Services\Fiscal_Record_Store;
use WCPOS\WooCommercePOS\Services\Fiscal_Record_Writers;
use WCPOS\WooCommercePOS\Services\Order_Notes;
use WCPOS\WooCommercePOS\Services\Order_Write_Intent;
use WCPOS\WooCommercePOS\Services\Pos_Order_Audit;
use WCPOS\WooCommercePOS\Services\Quick_Discount;
use WCPOS\WooCommercePOS\Services\Refused_Coupon;
use WCPOS\WooCommercePOS\Services\Sale_Action_Guard;
use WCPOS\WooCommercePOS\Services\Selling_Guard;
use WCPOS\WooCommercePOS\Services\Settings as SettingsService;
use WCPOS\WooCommercePOS\Services\Stock_Validator;
use WCPOS\WooCommercePOS\Sync\Meta_Entry;
use WCPOS\WooCommercePOS\Sync\Meta_Normalizer;
use WCPOS\WooCommercePOS\Sync\Order_Serializer;
use WCPOS\WooCommercePOS\Sync\Order_Write_Payload;
use WCPOS\WooCommercePOS\Sync\Pos_Uuid;
use WCPOS\WooCommercePOS\Sync\Sync_Journal;
use WP_Error;
use WP_REST_Response;
use const WCPOS\WooCommercePOS\VERSION;

/** Owns order audit, tax, reassignment, hook, note, email, and stock behavior. */
class Order_Writer extends Null_Writer {
	/**
	 * Payload keys that can move money on the order: a push carrying one is serialised against the
	 * money commands. Billing and shipping count because wc/v3 recalculates the totals when either is sent.
	 */
	private const MONEY_SENSITIVE_KEYS = array( 'line_items', 'fee_lines', 'shipping_lines', 'coupon_lines', 'currency', 'status', 'customer_id', 'date_created_gmt', 'billing', 'shipping' );

	/** @var object Mutation store used for HPOS-safe audit persistence. */
	private $store;

	/** @var Order_Write_Payload Order forward payload shaper. */
	private Order_Write_Payload $order_payload;

	/** @var Pushable_Document What a push may forward to wc/v3. */
	private Pushable_Document $document;

	/**
	 * Provenance keys the pre-insert callback refused because the order had
	 * been paid between the pre-read and the write; consumed by the update
	 * phase's order note so the refusal never goes unrecorded.
	 *
	 * @var string[]
	 */
	private array $late_provenance_refusals = array();

	/** @var array Selling corrections to report after the create's identity proof. */
	private array $create_corrections = array();

	/** Construct the order writer. */
	public function __construct( object $store, ?Order_Write_Payload $order_payload = null ) {
		$this->store         = $store;
		$this->order_payload = $order_payload ?? new Order_Write_Payload();
		$this->document      = new Pushable_Document( $this->order_payload );
	}

	/** Prepare an order create and its create-only hook policy. */
	public function prepare_create( array $meta, array $payload, callable $validate_tax_ids ) {
		$created_gmt = $this->order_payload->validate_client_created_gmt( $payload );
		if ( is_wp_error( $created_gmt ) ) {
			return $created_gmt;
		}
		$error = $validate_tax_ids( $payload );
		if ( is_wp_error( $error ) ) {
			return $error;
		}
		$forward = $this->document->shape( $payload );
		if ( is_wp_error( $forward ) ) {
			return $forward;
		}
		$refusal = Sale_Action_Guard::judge_push( null, null, $forward );
		if ( $refusal ) {
			return $refusal;
		}
		$meta_data = isset( $payload['meta_data'] ) && is_array( $payload['meta_data'] ) ? $payload['meta_data'] : array();
		$till_meta = Pos_Order_Audit::till_meta_from_payload( $meta_data );
		// A v2 push cannot create a paid sale, so a create is always the open case. The shaped forward has lost
		// `_pos_store`, so the guard is told the till store the order is stamped with.
		$judged  = Selling_Guard::judge( null, $forward, false, (int) ( $till_meta['_pos_store'] ?? 0 ) );
		if ( is_wp_error( $judged ) ) {
			return $judged;
		}
		$this->create_corrections = $judged['corrections'] ?? array();

		$forward = $judged['forward'];
		if ( isset( $till_meta['_wcpos_sale_time'] ) ) {
			$till_meta['_wcpos_sale_received_gmt'] = gmdate( 'Y-m-d\TH:i:s\Z' );
		}
		$till_meta['_pos_user']         = (string) get_current_user_id();
		$till_meta['_pos_user_created'] = $till_meta['_pos_user'];
		return array(
			'method' => 'POST',
			'route' => $meta['route'],
			'payload' => $forward,
			'context' => array(
				'operation' => 'create',
				'created_gmt' => $created_gmt,
				'fill_meta' => $till_meta,
				'selling_refused' => $judged['refused'],
			),
		);
	}

	/** Prepare an order update and its update-only hook/reassignment policy. */
	public function prepare_update( array $meta, int $id, array $payload, callable $validate_tax_ids ) {
		// Validated up front, exactly as on create: a bad value is a 400 before the
		// pre-read, and the late context only decides whether the order may take it.
		$created_gmt = $this->order_payload->validate_client_created_gmt( $payload );
		if ( is_wp_error( $created_gmt ) ) {
			return $created_gmt;
		}
		$error = $validate_tax_ids( $payload );
		if ( is_wp_error( $error ) ) {
			return $error;
		}
		// The pushable-status check runs on the locked pre-read: a full document echoes the
		// order's current status, and an unchanged status is not a push of that status.
		return array(
			'method' => 'PUT',
			'route' => $meta['route'] . '/' . $id,
			'payload' => $payload,
			'context' => array(),
			'context_factory' => function () use ( $id, $payload, $created_gmt ) {
				return $this->prepare_order_update_after_read( $id, $payload, $created_gmt );
			},
		);
	}

	/** Repair an existing born-twice order without inventing a version stamp. */
	public function validate_existing_create( int $id, array $payload, array $prepared ) {
		if ( $this->repairs_existing_order( $id ) ) {
			$this->stamp_order_audit( $id, $payload, false );
		}
		return null;
	}

	/** A known-uuid replay must not claim or alter a record that is not the caller's own POS sale. */
	private function repairs_existing_order( int $id ): bool {
		$order = wc_get_order( $id );
		return $order instanceof \WC_Order
			&& 'woocommerce-pos' === $order->get_created_via()
			&& get_current_user_id() > 0
			&& (string) $order->get_meta( '_pos_user' ) === (string) get_current_user_id();
	}

	/**
	 * Hold the order lock (the one the money commands hold) from the
	 * revision read through the wc/v3 write when the push can move money (ADR 0040 rule 6b) or carries `_wcpos_sale_day_request`,
	 * so a capture cannot land between the compare and the write. The Mutation_Store record
	 * lock is already held; Order_Lock falls back to its option lease on servers that cannot
	 * nest named locks. A note-only push takes no order lock.
	 */
	public function with_write_lock( int $id, array $payload, callable $work ) {
		foreach ( is_array( $payload['meta_data'] ?? null ) ? $payload['meta_data'] : array() as $entry ) {
			if ( '_wcpos_sale_day_request' === Meta_Entry::key( $entry ) ) {
				return self::under_order_lock( $id, $work );
			}
		}
		if ( ! array_intersect( self::MONEY_SENSITIVE_KEYS, array_keys( $payload ) ) ) {
			return $work();
		}
		return self::under_order_lock( $id, $work );
	}

	/** A delete always takes the order lock: it is refused while money is in motion (rule 3), as a cancel is. */
	public function with_delete_lock( int $id, callable $work ) {
		return self::under_order_lock( $id, $work );
	}

	/** Run the work holding the order lock; a busy lock is a retryable 409. */
	private static function under_order_lock( int $id, callable $work ) {
		if ( ! Order_Lock::instance()->acquire( $id ) ) {
			return new WP_Error( 'woo_rxdb_sync_record_locked', 'Record is being written; retry shortly.', array( 'status' => 409 ) );
		}
		try {
			return $work();
		} finally {
			Order_Lock::instance()->release( $id );
		}
	}

	/** Forward within the named order hook lifecycle. */
	public function forward( array $prepared, callable $forward ) {
		$declared = $prepared['context'];
		if ( ! in_array( $declared['operation'] ?? '', array( 'create', 'update' ), true ) ) {
			return $this->forward_with_reserved_stock( $prepared, $forward );
		}
		$payload = $prepared['payload'];
		$declared['requested_status'] = isset( $payload['status'] ) ? (string) $payload['status'] : '';
		$prepared['context']          = $declared;
		$write                        = function () use ( $declared, $prepared, $forward ) {
			return Order_Write_Intent::open(
				$declared,
				function () use ( $prepared, $forward ) {
					return $this->forward_with_reserved_stock( $prepared, $forward );
				}
			);
		};
		if ( 'update' !== $declared['operation'] ) {
			return $write();
		}
		return self::undone_when_refused(
			(int) $declared['id'],
			static function () use ( $declared, $write ) {
				// D5: written before the status moves, and undone with the update when it is refused.
				$order   = empty( $declared['reopens'] ) ? null : wc_get_order( $declared['id'] );
				$adopted = $order instanceof \WC_Order ? self::adopt_original_tender( $order ) : null;
				return $adopted ?? $write();
			}
		);
	}

	/**
	 * Run an update so a refusal leaves the order exactly as it was (ruled 2026-12-23).
	 *
	 * wc/v3 saves a line posted with its id while it prepares the order and saves the order again when it
	 * recalculates the totals; only then does it check the coupons (and, after the first line, the customer
	 * and the lines after it). The update runs in one READ COMMITTED transaction (that transaction only),
	 * committed when it is written and rolled back when it is refused: at REPEATABLE READ, MariaDB's
	 * snapshot isolation fails a write to a row another till committed meanwhile, and WooCommerce does not
	 * check. With autocommit off a transaction is already open (the test framework's), so the update nests
	 * in it as a savepoint. A statement that fails inside the transaction fails the whole save: the writes
	 * after it are not sent, so none can commit on its own after a deadlock ends the transaction, and the
	 * till is told to retry. The one failure expected is WooCommerce's compatibility sync setting its own
	 * isolation level, which the database refuses inside a transaction, so the sync opens no transaction
	 * of its own and cannot commit this one early. Journal rows (Sync_Journal::$held) are inserted just
	 * before the commit and fiscal sequence locks are kept until after it. An accepted update then drops
	 * what a reader may have cached from before its commit; a refused one flushes the object cache, which
	 * holds what the refused write cached.
	 *
	 * @param int      $id    Order id.
	 * @param callable $write The update.
	 * @return mixed The update's response.
	 */
	private static function undone_when_refused( int $id, callable $write ) {
		global $wpdb;
		// Binary logging by statement refuses a READ COMMITTED write (error 1665): there the update stays at the
		// session's level, and a snapshot conflict fails the save like any other failed statement. Read once.
		static $statement_log = null;
		$statement_log = $statement_log ?? '1' === (string) $wpdb->get_var( "SELECT @@log_bin = 1 AND @@SESSION.binlog_format = 'STATEMENT'" );
		$nested        = '0' === (string) $wpdb->get_var( 'SELECT @@SESSION.autocommit' );
		list( $begin, $commit, $rollback ) = $nested
			? array( 'SAVEPOINT wcpos_order_update', 'RELEASE SAVEPOINT wcpos_order_update', 'ROLLBACK TO SAVEPOINT wcpos_order_update' )
			: array( 'START TRANSACTION', 'COMMIT', 'ROLLBACK' );
		// A row an earlier save owed lands now, outside this update's hold.
		( new Sync_Journal() )->flush_pending_order_updates();
		if ( ( ! $nested && ! $statement_log && false === $wpdb->query( 'SET TRANSACTION ISOLATION LEVEL READ COMMITTED' ) ) || false === $wpdb->query( $begin ) ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- A fixed transaction statement.
			Logger::error( 'WCPOS: the order update runs without a transaction: ' . $wpdb->last_error );
			return $write();
		}
		$connection = self::connection_id( $wpdb );
		$before     = self::cached_with( $id );
		$failed     = '';
		// wpdb reconnects and reruns a statement after a lost connection: that statement commits on its own, and
		// the transaction it belonged to is gone, so a changed connection fails the save before the next write.
		$watch = static function ( $sql ) use ( $wpdb, $connection, &$failed ) {
			if ( '' === $failed && '' !== $wpdb->last_error && 0 !== stripos( ltrim( $wpdb->last_query ), 'SET TRANSACTION' ) ) {
				$failed = $wpdb->last_error;
			}
			$writes = 1 === preg_match( '/^\s*(INSERT|UPDATE|DELETE|REPLACE)\b/i', (string) $sql );
			if ( '' === $failed && $writes && self::connection_id( $wpdb ) !== $connection ) {
				$failed = 'The database connection was lost during the update.';
			}
			return '' !== $failed && $writes ? '' : $sql;
		};
		add_filter( 'query', $watch, PHP_INT_MAX );
		Sync_Journal::hold();
		Fiscal_Record_Store::hold_locks();
		$written = false;
		try {
			$response = $write();
			$refused  = is_wp_error( $response ) || ( $response instanceof WP_REST_Response && $response->is_error() );
			if ( ! $refused ) {
				Sync_Journal::release( true );
			}
			$watch( '' );
			$written = ! $refused && '' === $failed && false !== $wpdb->query( $commit ) && self::connection_id( $wpdb ) === $connection; // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- A fixed transaction statement.
			if ( $written || $refused ) {
				return $response;
			}
			Logger::error( 'WCPOS: the order update failed in the database and was rolled back: ' . ( '' !== $failed ? $failed : $wpdb->last_error ) );
			return new WP_Error( 'wcpos_order_update_failed', 'The order update could not be saved; retry.', array( 'status' => 503 ) );
		} finally {
			remove_filter( 'query', $watch, PHP_INT_MAX );
			if ( $written ) {
				Sync_Journal::confirm();
				self::forget_cached( $id, $before );
			} else {
				( new Sync_Journal() )->flush_pending_order_updates();
				if ( false === $wpdb->query( $rollback ) ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- A fixed transaction statement.
					Logger::error( 'WCPOS: the refused order update could not be rolled back: ' . $wpdb->last_error );
				}
				Sync_Journal::release( false );
				wp_cache_flush();
			}
			Fiscal_Record_Store::release_held_locks();
		}
	}

	/**
	 * The database connection's thread id, which changes when wpdb reconnects.
	 *
	 * @param \wpdb $wpdb Database.
	 */
	private static function connection_id( \wpdb $wpdb ): int {
		$dbh = \Closure::bind(
			static function ( \wpdb $db ) {
				return $db->dbh;
			},
			null,
			\wpdb::class
		)( $wpdb );
		return $dbh instanceof \mysqli ? (int) mysqli_thread_id( $dbh ) : 0; // phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysqli_thread_id -- wpdb has no accessor for its connection's id.
	}

	/**
	 * The lines, products and coupon codes an order holds, read from the database.
	 *
	 * @param int $id Order id.
	 * @return array{0: int[], 1: int[], 2: string[]} Line ids, product ids, coupon codes.
	 */
	private static function cached_with( int $id ): array {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT i.order_item_id, i.order_item_type, i.order_item_name, m.meta_value FROM {$wpdb->prefix}woocommerce_order_items i LEFT JOIN {$wpdb->prefix}woocommerce_order_itemmeta m ON m.order_item_id = i.order_item_id AND m.meta_key IN ( '_product_id', '_variation_id' ) WHERE i.order_id = %d", $id ) );
		$with = array( array(), array(), array() );
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$with[0][] = (int) $row->order_item_id;
			$with[1][] = (int) $row->meta_value;
			if ( 'coupon' === $row->order_item_type ) {
				$with[2][] = (string) $row->order_item_name;
			}
		}
		return $with;
	}

	/**
	 * Drop what a reader may have cached between WooCommerce's own invalidation, inside the transaction,
	 * and its commit: the order, and the lines, products and coupons it held before or after the update
	 * (a removed coupon's usage and a re-bound line's old product move too).
	 *
	 * @param int   $id     Order id.
	 * @param array $before What cached_with() read before the update.
	 */
	private static function forget_cached( int $id, array $before ): void {
		clean_post_cache( $id );
		wp_cache_delete( 'order-items-' . $id, 'orders' );
		wc_get_container()->get( \Automattic\WooCommerce\Caches\OrderCache::class )->remove( $id );
		\WC_Cache_Helper::invalidate_cache_group( 'orders' );
		\WC_Cache_Helper::invalidate_cache_group( 'coupons' );
		$after = self::cached_with( $id );
		foreach ( array_unique( array_merge( $before[0], $after[0] ) ) as $item_id ) {
			wp_cache_delete( 'item-' . $item_id, 'order-items' );
			wp_cache_delete( $item_id, 'order_item_meta' );
		}
		$coupons = array_map( 'wc_get_coupon_id_by_code', array_unique( array_merge( $before[2], $after[2] ) ) );
		foreach ( array_unique( array_filter( array_merge( $before[1], $after[1], $coupons ) ) ) as $post_id ) {
			clean_post_cache( $post_id );
			\WC_Cache_Helper::invalidate_cache_group( 'product_' . $post_id );
		}
	}

	/**
	 * The creation date a cart restart may write, or null when the order may not take it.
	 *
	 * A cart the cashier emptied restarts when its next line goes in
	 * (wcpos/monorepo#2183): the till restamps date_created_gmt and sends it on the
	 * next push. wc/v3 drops the field on PUT (readonly), so the update's intent
	 * carries it — only while the order is still an unpaid open cart with no payment
	 * rows, and only forward: a second till still holding the old date sends an
	 * older value, which is ignored, so a stale push cannot undo a restart.
	 * `needs_payment()` is the wrong gate here, but not because of the zero total: Free's
	 * woocommerce_order_needs_payment callback answers true for a 0-total pos-open order
	 * (Orders.php, pinned in Test_Orders). It is wrong because it does not say "open, unpaid,
	 * no payment rows" — it also answers true for pos-partial, which must never restart.
	 * The requested status is deliberately not consulted: wc/v3 applies it after pre-insert,
	 * so a push that restarts and closes the cart in one request takes the restart date.
	 *
	 * Decided twice on purpose: at the pre-read, and again at pre-insert on the order
	 * wc/v3 is about to write, so a payment that completed in between wins — the same
	 * shape as the provenance re-decision. A restart push is money-sensitive (it carries
	 * date_created_gmt), so both decisions run under the order lock (with_write_lock()).
	 *
	 * @param \WC_Order $order       The order as currently loaded.
	 * @param int|null  $created_gmt Validated client date_created_gmt (UTC timestamp), or null when absent.
	 */
	public static function cart_restart_gmt( \WC_Order $order, ?int $created_gmt ): ?int {
		if ( null === $created_gmt || 'pos-open' !== $order->get_status() || $order->get_date_paid( 'edit' ) ) {
			return null;
		}
		if ( array() !== Ledger::instance()->read( $order ) ) {
			return null;
		}
		$stored = $order->get_date_created( 'edit' );
		return ! $stored || $created_gmt > $stored->getTimestamp() ? $created_gmt : null;
	}

	/**
	 * Wrap the create forward in the shared create-pending -> reserve -> complete
	 * sequence, so this lane gets the SAME anti-overselling guarantee as wcpos/v1.
	 *
	 * Without this the only stock check on this lane is the `pre_insert` filter,
	 * which runs against an unsaved order (id 0) and so can only compare
	 * availability — it cannot take a reservation, and two terminals selling the
	 * last unit concurrently both pass it. See Stock_Validator::around_paid_create().
	 *
	 * @param array    $prepared Prepared forward.
	 * @param callable $forward  Underlying wc/v3 dispatch.
	 */
	private function forward_with_reserved_stock( array $prepared, callable $forward ) {
		$context = $prepared['context'];
		$payload = $prepared['payload'];
		$status  = isset( $payload['status'] ) ? (string) $payload['status'] : '';
		$validator = Stock_Validator::instance();

		// The push carries no money (ADR 0040), so `set_paid` is always false here: the one
		// pushable status that is not stock-exempt (`on-hold`) is created pending, held, then applied.
		if ( 'create' !== $context['operation']
			|| ! SettingsService::instance()->prevent_overselling_enabled()
			|| ! $validator->should_validate_create_payload( $status, false ) ) {
			return $this->forward_with_order_lifecycle( $prepared, $forward );
		}

		$response = null;
		$order    = $validator->around_paid_create(
			array( 'status' => $status ),
			function ( array $neutralised ) use ( $prepared, $forward, &$response ) {
				$prepared['payload']['status'] = $neutralised['status'];
				$response                      = $this->forward_with_order_lifecycle( $prepared, $forward );
				$data                            = $response instanceof \WP_REST_Response ? $response->get_data() : null;
				$id                              = is_array( $data ) && isset( $data['id'] ) ? (int) $data['id'] : 0;

				return $id > 0 ? wc_get_order( $id ) : $response;
			}
		);

		if ( is_wp_error( $order ) ) {
			return $order;
		}

		// The controller rebuilds its response document from wc_get_order( $id )
		// (see document()/build_response_document()), so the forwarded body does
		// not need re-shaping after payment completes — only the id has to be
		// right, and it is the same order throughout.
		return $response;
	}

	/** Persist tax IDs before the identity proof. */
	public function after_create( int $id, array $payload ): void {
		$this->order_payload->persist_tax_ids( $id, $payload, true );
	}

	/** Stamp audit metadata and add the creation note after the identity proof. */
	public function after_identity( int $id, array $payload ): void {
		$this->stamp_order_audit( $id, $payload, true );
		$order = wc_get_order( $id );
		if ( $order ) {
			Order_Notes::add_creation_note( $order, get_current_user_id(), $order->get_meta( '_pos_store' ) );
		}
		$this->report_selling_corrections( $id, $this->create_corrections );
		$this->create_corrections = array();
	}

	/** Restore audit metadata and tax IDs after recovery. */
	public function after_recovery( int $id, array $payload ): void {
		if ( ! $this->repairs_existing_order( $id ) ) {
			return;
		}
		$this->stamp_order_audit( $id, $payload, false );
		$this->order_payload->persist_tax_ids( $id, $payload, true );
	}

	/** Persist till metadata, tax IDs, reassignment, and email changes after update, naming each tax ID left as it was. */
	public function after_update( int $id, array $payload, array $current, array $response_data, array $context ): array {
		$this->stamp_order_till_meta( $id, $payload );
		$left = array();
		$this->order_payload->persist_tax_ids( $id, $payload, false, $left );
		$this->persist_cashier_store_reassignment( $id, $current, $response_data, $context );
		$this->persist_sale_day_correction( $id, $current, $response_data, $context );
		if ( ! empty( $context['frozen_addresses'] ) ) {
			// A non-editable order's address change lands without wc/v3's calculate_totals().
			$order = wc_get_order( $id );
			if ( $order ) {
				foreach ( $context['frozen_addresses'] as $type => $address ) {
					$order->set_address( $address, $type );
				}
				$order->save();
			}
		}
		if ( ! empty( $context['clear_email'] ) ) {
			$order = wc_get_order( $id );
			if ( $order ) {
				$order->set_billing_email( '' );
				$order->get_data_store()->update( $order );
			}
		}
		$this->report_kept_selling_changes( $id, $context['selling_refused'] ?? array() );
		$this->report_selling_corrections( $id, $context['selling_corrections'] ?? array() );

		$refused = array();
		foreach ( $left as $number ) {
			$refused[] = array(
				'code'    => 'wcpos_tax_id_saved_elsewhere',
				'message' => Order_Notes::tax_id_left_message( $number ),
				'kept'    => false,
			);
		}
		return $refused;
	}

	/** Log each open-sale price correction when its internal note is new. */
	private function report_selling_corrections( int $id, array $corrections ): void {
		if ( ! $corrections ) {
			return;
		}
		$order = wc_get_order( $id );
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		foreach ( $corrections as $entry ) {
			$text = Order_Notes::add_selling_correction_note( $order, $entry, get_current_user_id() );
			if ( is_string( $text ) ) {
				Logger::warning( sprintf( 'WCPOS order #%d: %s', $id, $text ), array( 'order_id' => $id ) );
			}
		}
	}

	/**
	 * Record each unpermitted selling change kept on a sale that already carries a payment:
	 * one order note and one POS log line per permission. An open-sale refusal was dropped
	 * from the forward and is reported in the ack only.
	 *
	 * @param int   $id      Order ID.
	 * @param array $refused Selling_Guard refusals for this push.
	 */
	private function report_kept_selling_changes( int $id, array $refused ): void {
		$kept = array_filter(
			$refused,
			static function ( $entry ) {
				return is_array( $entry ) && ! empty( $entry['kept'] );
			}
		);
		$order = $kept ? wc_get_order( $id ) : null;
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		foreach ( $kept as $entry ) {
			Order_Notes::add_unpermitted_change_note( $order, $entry['message'], get_current_user_id() );
			Logger::warning( sprintf( 'WCPOS order #%d: %s kept without %s because the sale carries a payment.', $id, $entry['code'], $entry['permission'] ), array( 'order_id' => $id ) );
		}
	}

	/**
	 * Execute delete with the named stock restore/rollback lifecycle. Run under the order lock
	 * (with_delete_lock()), a trash or a force delete is refused while money is in motion
	 * (`wcpos_money_in_motion`, rule 3), before any stock moves: the sweeper still has to resolve
	 * that money. Captured money does not block, as on cancel.
	 */
	public function delete( array $meta, int $id, array $mutation, callable $dispatch, callable $can_delete ) {
		$order = wc_get_order( $id );
		if ( $order ) {
			$state   = Ledger::instance()->sale_state( $order );
			$refusal = Sale_Action_Guard::judge_delete( $order, $state );
			if ( $refusal ) {
				return $refusal;
			}
			$motion = $state->in_motion();
			if ( null !== $motion ) {
				return self::in_motion_refusal( $motion );
			}
		}
		$force = (bool) ( $mutation['force'] ?? false );
		return $this->forward_with_stock_restore_rollback(
			$this->delete_request( $meta['route'] . '/' . $id, $id, $force ),
			$id,
			$force,
			$dispatch,
			$can_delete
		);
	}

	/** Read the order as both lanes compare it (Order_Serializer::compared_read()). */
	public function document( array $meta, int $id, callable $default_document ) {
		return Order_Serializer::compared_read( $id );
	}

	/** Build the canonical augmented order response document. */
	public function build_response_document( array $bare, string $record_id, array $meta, int $id, callable $default_builder ): array {
		$order = wc_get_order( $id );
		if ( $order ) {
			$bare = ( new Order_Serializer() )->document( $bare, Order_Serializer::V2_AUGMENTATIONS, null, $order );
		}
		return Pos_Uuid::ensure_in_payload( $bare, $record_id );
	}

	/** Apply create/update hook policies around one exact forwarded order. */
	private function forward_with_order_lifecycle( array $prepared, callable $forward ) {
		$context = $prepared['context'];
		$pre_insert = function ( $order, $request, $creating ) use ( $context ) {
			// Provenance on update: decided here, on the object about to be
			// written, so a payment that completed since the pre-read wins. The
			// intent named the subject at priority 1.
			$intent = Order_Write_Intent::current();
			if ( $order instanceof \WC_Order && null !== $intent && $intent->is_subject( $order ) ) {
				if ( isset( $context['restart_gmt'] ) ) {
					// Re-decided on the order about to be written: a payment row or
					// paid date that landed since the pre-read refuses the restart.
					$restart_gmt = self::cart_restart_gmt( $order, (int) $context['restart_gmt'] );
					if ( null !== $restart_gmt ) {
						$order->set_date_created( $restart_gmt );
					}
				}
				// Provenance only when there is provenance to write: a restart alone
				// must not restamp the receipt time, or Provenance_Health would read
				// a clock skew off an unchanged sale time.
				if ( $order->needs_payment() ) {
					if ( ! empty( $context['clear_register'] ) && $order->meta_exists( '_wcpos_register' ) ) {
						$order->delete_meta_data( '_wcpos_register' );
					}
					if ( array() === ( $context['fill_provenance'] ?? array() ) ) {
						return $order;
					}
					foreach ( $context['fill_provenance'] as $key => $value ) {
						$order->update_meta_data( $key, $value );
					}
					$order->update_meta_data( '_wcpos_sale_received_gmt', gmdate( 'Y-m-d\TH:i:s\Z' ) );
				} elseif ( ! empty( $context['fill_provenance'] ) ) {
					// Paid since the pre-read: refused here, noted after the forward.
					$this->late_provenance_refusals = array_keys( $context['fill_provenance'] );
				}
			}
			return $order;
		};
		$created_via = static function ( $order ) {
			$intent = Order_Write_Intent::current();
			if ( $order instanceof \WC_Order && null !== $intent && $intent->is_subject( $order ) && 'woocommerce-pos' !== $order->get_created_via() ) {
				$order->set_created_via( 'woocommerce-pos' );
			}
		};
		$qd               = new Quick_Discount();
		$written_id       = 0;
		$persist_discount = static function ( $order, $request, $creating ) use ( $qd, $context, $prepared, &$written_id ) {
			// save_object() reloads the order before this action: compare IDs, not objects.
			$intent  = Order_Write_Intent::current();
			$subject = null !== $intent ? $intent->subject() : null;
			$id      = 'create' === $context['operation'] ? ( $subject ? $subject->get_id() : 0 ) : $context['id'];
			if ( $order instanceof \WC_Order && $id === $order->get_id()
				&& $request->get_route() === $prepared['route'] && ( 'create' === $context['operation'] ) === $creating ) {
				$qd->persist( $order );
				$written_id = $order->get_id();
			}
		};
		// wc/v3 adjusts a set line's stock only on processing/completed/on-hold (and restores a removed
		// line's reduction itself); a reopened sale is pos-open with its stock still reduced, so after the
		// save every line is brought to its quantity. An unchanged line is a no-op: `_reduced_stock` matches.
		// Every movement runs after the save, so a failed write moves nothing (rule 4b).
		$adjust_stock = static function ( $order, $request, $creating ) use ( $context, $prepared ) {
			if ( ! $creating && $order instanceof \WC_Order && $context['id'] === $order->get_id() && $request->get_route() === $prepared['route'] ) {
				self::adjust_line_stock( $order, $context['bindings'] ?? array() );
			}
		};
		$use_filter = array() !== ( $context['fill_provenance'] ?? array() ) || isset( $context['restart_gmt'] ) || ! empty( $context['clear_register'] );
		if ( $use_filter ) {
			add_filter( 'woocommerce_rest_pre_insert_shop_order_object', $pre_insert, 10, 3 );
		}
		if ( 'create' === $context['operation'] ) {
			add_action( 'woocommerce_before_order_object_save', $created_via );
		}
		$refused = new Refused_Coupon( $prepared['route'], $prepared['payload']['coupon_lines'] ?? null );
		try {
			$error = $qd->register_from_lines( is_array( $prepared['payload']['coupon_lines'] ?? null ) ? $prepared['payload']['coupon_lines'] : array() );
			if ( is_wp_error( $error ) ) {
				return $error;
			}
			add_action( 'woocommerce_rest_insert_shop_order_object', $persist_discount, 10, 3 );
			if ( ! empty( $context['adjust_stock'] ) ) {
				add_action( 'woocommerce_rest_insert_shop_order_object', $adjust_stock, 10, 3 );
			}
			$response = $forward( $prepared['method'], $prepared['route'], $prepared['payload'] );
			// After the write, not in a wc/v3 hook: recalculate_coupons() saves, and it reads a line this
			// push added by its id. It matches coupon items by code, so the acked coupon line ids survive.
			// rest_do_request() answers a refused write with an error response, not a WP_Error.
			$written = ! is_wp_error( $response ) && ! ( $response instanceof \WP_REST_Response && $response->is_error() );
			if ( ! $written && 'create' === $context['operation'] ) {
				self::delete_refused_draft( $response );
			}
			$order   = ! empty( $context['recalculate_coupons'] ) && $written ? wc_get_order( $context['id'] ) : null;
			if ( $order instanceof \WC_Order ) {
				$order->recalculate_coupons();
			}
			$order = $written && $written_id ? wc_get_order( $written_id ) : null;
			if ( $order instanceof \WC_Order ) {
				$refused->record( $order );
				self::keep_posted_coupon_uuids( $order, $prepared['payload']['coupon_lines'] ?? null );
				Refused_Coupon::keep_names( $order, $context['refused_names'] ?? array(), $prepared['payload']['coupon_lines'] ?? null );
			}
			return $response;
		} finally {
			$qd->clear();
			$refused->clear();
			remove_action( 'woocommerce_rest_insert_shop_order_object', $persist_discount, 10 );
			remove_action( 'woocommerce_rest_insert_shop_order_object', $adjust_stock, 10 );
			if ( $use_filter ) {
				remove_filter( 'woocommerce_rest_pre_insert_shop_order_object', $pre_insert, 10 );
			}
			if ( 'create' === $context['operation'] ) {
				remove_action( 'woocommerce_before_order_object_save', $created_via );
			}
		}
	}

	/**
	 * Remove the order a refused create left behind (ruled 2026-12-22: delete the draft when the save is refused).
	 *
	 * wc/v3 saves a new order before it applies coupon_lines; when a coupon is then refused it marks
	 * that order `checkout-draft` and names it in `new_draft_order_id`. Nothing completes or removes
	 * it, and a retry of the same create would claim it by its uuid. Only the order this request
	 * created is removed: the id must be the intent's subject, the new order wc/v3 prepared.
	 *
	 * @param mixed $response The refused wc/v3 response.
	 */
	private static function delete_refused_draft( $response ): void {
		$data    = $response instanceof \WP_REST_Response ? $response->get_data() : null;
		$draft   = is_array( $data ) ? (int) ( $data['data']['new_draft_order_id'] ?? 0 ) : 0;
		$intent  = Order_Write_Intent::current();
		$subject = null !== $intent ? $intent->subject() : null;
		$order   = $draft > 0 && $subject instanceof \WC_Order && $draft === $subject->get_id() ? wc_get_order( $draft ) : null;
		if ( $order instanceof \WC_Order ) {
			$order->delete( true );
		}
	}

	/**
	 * D5: a sale a WooCommerce gateway paid outside the ledger (online, or before the ledger existed)
	 * shows that tender as a captured row once reopened, so its balance counts it and its refunds,
	 * and a later close completes on it. Written before the status moves, without deriving, so the
	 * reopen never completes the sale; a second reopen finds the row and adopts nothing.
	 *
	 * @param \WC_Order $order The order read under the push's order lock.
	 */
	private static function adopt_original_tender( \WC_Order $order ): ?WP_Error {
		$paid   = $order->get_date_paid( 'edit' );
		$method = (string) $order->get_payment_method( 'edit' );
		if ( null === $paid || '' === $method ) {
			return null;
		}
		foreach ( Ledger::instance()->read( $order ) as $row ) {
			if ( 'captured' === ( $row['status'] ?? '' ) ) {
				return null;
			}
		}
		$descriptor = Descriptor_Builder::instance()->get( $method );
		$at         = gmdate( 'c', $paid->getTimestamp() );
		$refunds    = array();
		$refunded   = 0;
		foreach ( $order->get_refunds() as $refund ) {
			$amount     = Money::normalize( $refund->get_amount() );
			$refunds[]  = array(
				'id'           => $refund->get_id(),
				'amount'       => $amount,
				'status'       => 'succeeded',
				'provider_ref' => null,
			);
			$refunded  += Money::minor( $amount );
		}
		$transaction = (string) $order->get_transaction_id( 'edit' );
		try {
			$adopted = Ledger::instance()->adopt(
				$order,
				array(
					'id'              => wp_generate_uuid4(),
					'source'          => 'woocommerce',
					'method_id'       => $method,
					'kind'            => $descriptor['kind'] ?? 'other',
					'provider'        => $descriptor['capture']['provider'] ?? null,
					'capture_mode'    => 'webview',
					'amount'          => $order->get_total(),
					'currency'        => $order->get_currency(),
					'status'          => 'captured',
					'created_at_gmt'  => $at,
					'captured_at_gmt' => $at,
					'provider_refs'   => array( 'transaction_id' => '' !== $transaction ? $transaction : null ),
					'cashier_id'      => (int) $order->get_meta( '_pos_user' ),
					'refunds'         => $refunds,
					'refunded_amount' => Money::format( $refunded ),
				),
				false,
				static fn( $stored ) => 'woocommerce' === ( $stored['source'] ?? null )
			);
		} catch ( \Throwable $error ) {
			return new WP_Error( 'woo_rxdb_sync_record_locked', $error->getMessage(), array( 'status' => 409 ) );
		}
		return is_wp_error( $adopted ) ? $adopted : null;
	}

	/**
	 * Give each coupon line this write applied the line uuid the till posted for its code.
	 *
	 * wc/v3 applies coupon_lines by code and drops their meta_data, so the store minted a fresh
	 * uuid on the next read and the till, which pairs acked lines by that uuid alone, could not
	 * find its line. A code appears once per order; a uuid posted on two codes would make two lines
	 * look like one, so it is not kept. A line posted without a usable uuid keeps the one the store
	 * makes; an unchanged coupon set never reaches wc/v3, so its lines are not touched.
	 *
	 * @param \WC_Order $order  The saved order.
	 * @param mixed     $posted The forwarded coupon_lines.
	 */
	private static function keep_posted_coupon_uuids( \WC_Order $order, $posted ): void {
		$uuids = array();
		foreach ( is_array( $posted ) ? $posted : array() as $line ) {
			if ( is_array( $line ) && is_string( $line['code'] ?? null ) && is_array( $line['meta_data'] ?? null ) ) {
				$uuids[ wc_strtolower( wc_format_coupon_code( $line['code'] ) ) ] = Pos_Uuid::read_valid_uuid_from_meta( $line['meta_data'] );
			}
		}
		$posted_count = array_count_values( array_filter( $uuids ) );
		foreach ( $order->get_coupons() as $item ) {
			$uuid = $uuids[ wc_strtolower( $item->get_code() ) ] ?? '';
			if ( '' !== $uuid && 1 === $posted_count[ $uuid ] && $uuid !== $item->get_meta( Pos_Uuid::META_KEY, true ) ) {
				$item->update_meta_data( Pos_Uuid::META_KEY, $uuid );
				$item->save();
			}
		}
	}

	/**
	 * After the save, move stock for a sale whose stock was already reduced. A line re-bound to
	 * another product first gives its old product back the reduction the pre-read recorded (wc/v3
	 * keeps the line's `_reduced_stock`); then every line is brought to its quantity with wc/v3's
	 * own helper and note. When the status change itself restored the order's stock (pending,
	 * cancelled), WooCommerce returned a re-bound line's reduction to its NEW product, so that
	 * unit is moved back to the old one. A helper that fails is logged and noted for the merchant,
	 * never rolled back: the write landed, and a retry would compare unchanged.
	 *
	 * @param \WC_Order $order    The saved order.
	 * @param array     $bindings Reduced lines as the pre-read saw them: id => [product, variation, reduced, name].
	 */
	private static function adjust_line_stock( \WC_Order $order, array $bindings ): void {
		$reduced_now = (bool) $order->get_data_store()->get_stock_reduced( $order->get_id() );
		require_once WC()->plugin_path() . '/includes/admin/wc-admin-functions.php';
		foreach ( $order->get_items( 'line_item' ) as $item ) {
			list( $product_id, $variation_id, $reduced, $name ) = $bindings[ $item->get_id() ] ?? array( 0, 0, 0, '' );
			if ( 0 != $reduced && $item instanceof \WC_Order_Item_Product
				&& ( $product_id !== $item->get_product_id() || $variation_id !== $item->get_variation_id() ) ) {
				if ( ! $reduced_now ) {
					self::move_stock( $order, $item->get_product(), $item->get_name(), $reduced, 'decrease' );
				}
				$moved = self::move_stock( $order, wc_get_product( $variation_id ? $variation_id : $product_id ), $name, $reduced, 'increase' );
				if ( ! $moved || ! $reduced_now ) {
					continue;
				}
				$item->update_meta_data( '_reduced_stock', '0' );
				$item->save();
			}
			if ( ! $reduced_now ) {
				continue;
			}
			$changed = wc_maybe_adjust_line_item_product_stock( $item );
			if ( is_array( $changed ) ) {
				/* translators: %s item name. */
				$order->add_order_note( sprintf( __( 'Adjusted stock: %s', 'woocommerce' ), sprintf( '%1$s (%2$s&rarr;%3$s)', $item->get_name(), $changed['from'], $changed['to'] ) ), 0, true );
			} elseif ( is_wp_error( $changed ) ) {
				$delta = wc_stock_amount( $item->get_quantity() ) - wc_stock_amount( $item->get_meta( '_restock_refunded_items', true ) ) - wc_stock_amount( $item->get_meta( '_reduced_stock', true ) );
				self::stock_not_adjusted( $order, $item->get_name(), $item->get_variation_id() ? $item->get_variation_id() : $item->get_product_id(), $delta, $changed->get_error_message() );
			}
		}
	}

	/**
	 * Move a stock-managed product's stock by a line's reduction, with wc/v3's note; a failure is noted.
	 *
	 * @param \WC_Order       $order     The order.
	 * @param \WC_Product|null $product   The product, or null/false when it is gone.
	 * @param string          $name      Line name for the note.
	 * @param int|float       $quantity  Units to move.
	 * @param string          $operation `increase` or `decrease`.
	 * @return bool Whether the stock moved (or needed no move: an unmanaged or missing product).
	 */
	private static function move_stock( \WC_Order $order, $product, string $name, $quantity, string $operation ): bool {
		if ( ! $product instanceof \WC_Product || ! $product->managing_stock() ) {
			return true;
		}
		// wc_update_product_stock() answers the new stock, or false/null when it could not update it.
		$to = wc_update_product_stock( $product, $quantity, $operation );
		if ( ! is_numeric( $to ) ) {
			self::stock_not_adjusted( $order, $name, $product->get_id(), 'increase' === $operation ? $quantity : -$quantity, 'wc_update_product_stock() did not update the stock' );
			return false;
		}
		$from = 'increase' === $operation ? $to - $quantity : $to + $quantity;
		/* translators: %s item name. */
		$order->add_order_note( sprintf( __( 'Adjusted stock: %s', 'woocommerce' ), sprintf( '%1$s (%2$s&rarr;%3$s)', $name, $from, $to ) ), 0, true );
		return true;
	}

	/**
	 * Log and note a stock movement that did not happen, for the merchant to reconcile.
	 *
	 * @param \WC_Order $order      The order.
	 * @param string    $name       Line name.
	 * @param int       $product_id Product whose stock did not move.
	 * @param int|float $delta      Units the stock should have moved by (positive back into stock).
	 * @param string    $message    The helper's error.
	 */
	private static function stock_not_adjusted( \WC_Order $order, string $name, int $product_id, $delta, string $message ): void {
		Logger::error( sprintf( 'WCPOS: stock not adjusted for %1$s (#%2$d) on order #%3$d: %4$s', $name, $product_id, $order->get_id(), $message ) );
		/* translators: 1: line name, 2: units. */
		$order->add_order_note( sprintf( __( 'WCPOS: stock for %1$s could not be adjusted by %2$s; reconcile the product\'s stock manually.', 'woocommerce-pos' ), $name, $delta ), 0, true );
	}

	/** Name and execute the permanent/trash stock restore/rollback protocol. */
	private function forward_with_stock_restore_rollback( $request, int $id, bool $force, callable $dispatch, callable $can_delete ) {
		$setting       = SettingsService::instance()->restore_stock_on_delete_enabled();
		$restore_stock = apply_filters( 'wcpos_restore_stock_on_delete', $setting, $id );
		$restore_stock = apply_filters_deprecated( 'woocommerce_pos_restore_stock_on_delete', array( $restore_stock, $id ), '2.0.0', 'wcpos_restore_stock_on_delete' );
		$pre_restored  = false;
		if ( $restore_stock && $force && $this->order_stock_reduced( $id ) && $can_delete( $id ) ) {
			wc_maybe_increase_stock_levels( $id );
			$pre_restored = true;
		}
		$response = $dispatch( $request );
		if ( $response->get_status() >= 400 ) {
			if ( $pre_restored ) {
				wc_maybe_reduce_stock_levels( $id );
			}
			return new WP_REST_Response( $response->get_data(), $response->get_status() );
		}
		if ( $restore_stock && ! $force ) {
			wc_maybe_increase_stock_levels( $id );
		}
		return $response;
	}

	/**
	 * Capture cashier/store reassignment and the `_wcpos_sale_day_request` row from the incoming document.
	 *
	 * @param int      $id          Order ID.
	 * @param array    $payload     Client order document.
	 * @param int|null $created_gmt Validated client date_created_gmt (UTC timestamp), or null when absent.
	 * @return array|WP_Error The late payload and context, or the refusal.
	 */
	private function prepare_order_update_after_read( int $id, array $payload, ?int $created_gmt = null ) {
		$order   = wc_get_order( $id );
		$forward = $this->document->shape( $payload, $id, $order instanceof \WC_Abstract_Order ? $order : null );
		if ( is_wp_error( $forward ) ) {
			return $forward;
		}
		// One state from the locked pre-read; adopt_original_tender() moves neither the status nor the completion.
		$state = $order ? Ledger::instance()->sale_state( $order ) : null;
		// A 403 before every 422 from money_gate(): a cashier without the permission is never told to reopen first.
		$refusal = Sale_Action_Guard::judge_push( $order instanceof \WC_Order ? $order : null, $state, $forward );
		if ( $refusal ) {
			return $refusal;
		}
		// Judged before lines_changed(), money_gate() and the coupon recalculation, so they see the stripped forward.
		$judged  = Selling_Guard::judge( $order instanceof \WC_Order ? $order : null, $forward, $state ? $state->has_money() : false );
		if ( is_wp_error( $judged ) ) {
			return $judged;
		}
		$forward = $judged['forward'];
		$reassignment = array();
		$sale_day = null;
		$clear_register = false;
		foreach ( is_array( $payload['meta_data'] ?? null ) ? $payload['meta_data'] : array() as $entry ) {
			$key = Meta_Entry::key( $entry );
			if ( '_wcpos_sale_day_request' === $key ) {
				$sale_day = Meta_Entry::value( $entry );
			}
			if ( '_wcpos_register' === $key ) {
				$clear_register = '' === Meta_Entry::value( $entry );
			}
			if ( is_scalar( $key ) && in_array( (string) $key, array( '_pos_user', '_pos_store' ), true ) ) {
				$reassignment[ (string) $key ] = Meta_Entry::value( $entry ) ?? '';
			}
		}
		$authorized = false;
		if ( isset( $reassignment['_pos_store'] ) && is_scalar( $reassignment['_pos_store'] ) && '' !== (string) $reassignment['_pos_store'] ) {
			$authorized = apply_filters( 'wcpos_order_store_reassignment_allowed', true, (string) $reassignment['_pos_store'], $id );
			$authorized = (bool) apply_filters_deprecated( 'woocommerce_pos_order_store_reassignment_allowed', array( $authorized, (string) $reassignment['_pos_store'], $id ), '2.0.0', 'wcpos_order_store_reassignment_allowed' );
		}
		// Read from the raw payload: the forward has already dropped an empty billing email.
		$clear_email = isset( $payload['billing'] ) && is_array( $payload['billing'] )
			&& array_key_exists( 'email', $payload['billing'] ) && '' === $payload['billing']['email'];
		$fill_meta          = array();
		$fill_provenance    = array();
		$provenance_refused = array();
		$pre_store   = null;
		$restart_gmt = null;
		if ( $order ) {
			// Cart restart (wcpos/monorepo#2183): a first decision on the pre-read;
			// the binding one is re-taken at pre-insert, see cart_restart_gmt().
			$restart_gmt = self::cart_restart_gmt( $order, $created_gmt );
			$pre_store = (string) $order->get_meta( '_pos_store' );
			foreach ( array( '_pos_user', '_pos_user_created' ) as $key ) {
				if ( '' === (string) $order->get_meta( $key ) ) {
					$fill_meta[ $key ] = (string) get_current_user_id();
				}
			}
			$till = Pos_Order_Audit::till_meta_from_payload( is_array( $payload['meta_data'] ?? null ) ? $payload['meta_data'] : array() );
			foreach ( Pos_Order_Audit::cash_meta_keys() as $key ) {
				if ( isset( $till[ $key ] ) && '' === (string) $order->get_meta( $key ) ) {
					$fill_meta[ $key ] = $till[ $key ];
				}
			}
			// Sale provenance is fillable while the order still needs payment (a
			// failed final leg re-stamps it) and frozen once the order is paid. The
			// decision is re-taken on the fresh order inside the pre-insert callback
			// (`fill_provenance`), so a payment completing between this read and the
			// write cannot be followed by a provenance write.
			$unpaid = $order->needs_payment();
			foreach ( Pos_Order_Audit::provenance_meta_keys() as $key ) {
				if ( ! isset( $till[ $key ] ) ) {
					continue;
				}
				$stored = (string) $order->get_meta( $key );
				if ( $unpaid && $stored !== $till[ $key ] ) {
					$fill_provenance[ $key ] = $till[ $key ];
				} elseif ( ! $unpaid && $stored !== $till[ $key ] ) {
					// A paid order is frozen: a missing key stays missing and a
					// different value is refused — nothing invents audit data later.
					$provenance_refused[] = $key;
				}
			}
			if ( $authorized && self::store_key( $order->get_meta( '_pos_store' ) ) !== self::store_key( $reassignment['_pos_store'] ) ) {
				$fill_meta['_pos_store'] = (string) $reassignment['_pos_store'];
			}
		}
		$context = array(
			'operation' => 'update',
			'id' => $id,
			'clear_email' => $clear_email,
			'clear_register' => $clear_register,
			'reassignment' => $reassignment,
			'sale_day' => $sale_day,
			'store_authorized' => $authorized,
			'pre_store' => $pre_store,
			'fill_meta' => $fill_meta,
			'fill_provenance' => $fill_provenance,
			'provenance_refused' => $provenance_refused,
			'selling_refused' => $judged['refused'],
			'selling_corrections' => $judged['corrections'] ?? array(),
		);
		if ( null !== $restart_gmt ) {
			$context['restart_gmt'] = $restart_gmt;
		}
		$lines_changed = $order && $this->order_payload->lines_changed( $order, $forward );
		$reopens       = $state && $state->reopens( (string) ( $forward['status'] ?? '' ) );
		$context['reopens'] = $reopens;
		$refusal       = $state ? $this->money_gate( $order, $state, $forward, $lines_changed ) : null;
		if ( null !== $refusal ) {
			return $refusal;
		}
		// A non-editable order that is not being reopened keeps its lines and totals: wc/v3 recalculates
		// whenever lines or an address are posted, which would move a paid order's tax. Its unchanged
		// lines are not forwarded and its addresses are applied after the write, without a recalculation.
		if ( $state && $state->locked() && ! $reopens && ! $lines_changed ) {
			unset( $forward['line_items'], $forward['fee_lines'], $forward['shipping_lines'], $forward['coupon_lines'] );
			$context['frozen_addresses'] = array_filter( array_intersect_key( $forward, array_flip( array( 'billing', 'shipping' ) ) ), 'is_array' );
			unset( $forward['billing'], $forward['shipping'] );
			$email = $context['frozen_addresses']['billing']['email'] ?? '';
			if ( ! is_scalar( $email ) || ( '' !== (string) $email && ! is_email( (string) $email ) ) ) {
				return new WP_Error( 'rest_invalid_param', 'Invalid parameter(s): billing', array( 'status' => 400 ) );
			}
		}
		// An unchanged coupon set is not forwarded, so wc/v3 never re-applies it: a line edit would keep
		// each coupon line's old discount while the totals move. It is re-applied in place after the write.
		$context['recalculate_coupons'] = $lines_changed && ! isset( $forward['coupon_lines'] ) && array() !== $order->get_coupons();
		$context['refused_names']       = $order instanceof \WC_Abstract_Order ? Refused_Coupon::names( $order ) : array();
		// Stock already reduced (a paid or reopened sale): the line edit moves stock by its delta (rule 4b).
		$context['adjust_stock'] = $lines_changed && (bool) $order->get_data_store()->get_stock_reduced( $id );
		// wc/v3 saves an updated line before the pre-insert filters run: keep each reduced line's binding as read.
		$context['bindings'] = array();
		foreach ( $context['adjust_stock'] ? $order->get_items( 'line_item' ) : array() as $item ) {
			$reduced = wc_stock_amount( $item->get_meta( '_reduced_stock', true ) );
			if ( 0 != $reduced && $item instanceof \WC_Order_Item_Product ) {
				$context['bindings'][ $item->get_id() ] = array( $item->get_product_id(), $item->get_variation_id(), $reduced, $item->get_name() );
			}
		}
		return array(
			'payload' => $forward,
			'context' => $context,
		);
	}

	/**
	 * Refuse a push the order may not take, on the locked read (ADR 0040 rules 3, 4 and 6b).
	 *
	 * A currency change is refused once any money exists on the order (`wcpos_currency_locked`,
	 * rule 6b): there is no conversion protocol, and a 100 USD row must not cover a 100 EUR total.
	 * A reopen (a non-editable order pushed into an editable status) or a cancel is refused
	 * while money is in motion (`wcpos_money_in_motion`, rule 3); captured, failed and voided
	 * rows never block, and nothing is archived. A reopen of a paid sale is refused
	 * (`wcpos_reopen_paid`, {@see Sale_State::paid_sale()}). A line change needs an editable order
	 * (`reopen_required`, rule 4) unless the same push reopens it (D3: reopen and edit are one
	 * write); `cancelled` never unlocks lines. An order with a refund keeps its tax location
	 * locked only when taxes are enabled (`wcpos_tax_location_locked`), because refunds keep their original rate ids.
	 *
	 * @param \WC_Order  $order         The order read under the order lock.
	 * @param Sale_State $state         Its state, from the same read.
	 * @param array      $forward       The forwarded update payload.
	 * @param bool       $lines_changed Whether the forward changes the order's money lines.
	 */
	private function money_gate( \WC_Order $order, Sale_State $state, array $forward, bool $lines_changed ): ?WP_Error {
		$currency = isset( $forward['currency'] ) && is_scalar( $forward['currency'] ) ? (string) $forward['currency'] : '';
		if ( '' !== $currency && $currency !== $order->get_currency( 'edit' ) && $state->has_money() ) {
			return new WP_Error( 'wcpos_currency_locked', 'The currency cannot change once a payment exists on this order.', array( 'status' => 422 ) );
		}
		$status  = (string) ( $forward['status'] ?? '' );
		$reopens = $state->reopens( $status );
		$cancels = 'cancelled' === $status && 'cancelled' !== $order->get_status();
		$motion  = ( $reopens || $cancels ) ? $state->in_motion() : null;
		if ( null !== $motion ) {
			return self::in_motion_refusal( $motion );
		}
		// A paid sale is refunded, not reopened (the till's rule, #3184): a stale Re-open re-anchored onto a sale another till closed reads the same.
		if ( $reopens && $state->paid_sale() ) {
			return new WP_Error( 'wcpos_reopen_paid', __( 'This sale is already paid. Refund it instead of re-opening it.', 'woocommerce-pos' ), array( 'status' => 422 ) );
		}
		if ( $state->locked() && ! $reopens && $lines_changed ) {
			return new WP_Error(
				'reopen_required',
				'Reopen the order before changing its lines.',
				array(
					'status'       => 422,
					'order_status' => $order->get_status(),
				)
			);
		}
		if ( wc_tax_enabled() && array() !== $order->get_refunds() && $this->tax_location_moves( $order, $forward ) ) {
			return new WP_Error( 'wcpos_tax_location_locked', 'The tax location cannot change once the order has a refund.', array( 'status' => 422 ) );
		}
		return null;
	}

	/**
	 * Whether the forward would move the location WooCommerce taxes the order at.
	 *
	 * The forward's address fields and stamped basis are applied to an unsaved clone, and the
	 * clone's taxable location (the `woocommerce_order_get_tax_location` filter included) is
	 * compared with the order's. The probe applies every forwarded basis entry the way wc/v3
	 * will, by id or by key, so a basis row renamed by id or sent without a value is seen.
	 *
	 * @param \WC_Order $order   The order read under the order lock.
	 * @param array     $forward The forwarded update payload.
	 */
	private function tax_location_moves( \WC_Order $order, array $forward ): bool {
		$basis_ids = array();
		foreach ( $order->get_meta_data() as $meta ) {
			if ( '_woocommerce_pos_tax_based_on' === $meta->key ) {
				$basis_ids[] = (int) $meta->id;
			}
		}
		$basis = array();
		foreach ( is_array( $forward['meta_data'] ?? null ) ? $forward['meta_data'] : array() as $entry ) {
			$id    = is_array( $entry ) && isset( $entry['id'] ) && is_numeric( $entry['id'] ) ? (int) $entry['id'] : ''; // The id wc/v3 uses: its schema casts a numeric string.
			$by_id = '' !== $id && in_array( $id, $basis_ids, true );
			if ( is_array( $entry ) && ( '_woocommerce_pos_tax_based_on' === ( $entry['key'] ?? '' ) || $by_id ) ) {
				$basis[] = array( $entry['key'] ?? null, $entry['value'] ?? null, $id );
			}
		}
		if ( ! is_array( $forward['billing'] ?? null ) && ! is_array( $forward['shipping'] ?? null ) && array() === $basis ) {
			return false;
		}
		$probe = clone $order;
		foreach ( array( 'billing', 'shipping' ) as $type ) {
			if ( is_array( $forward[ $type ] ?? null ) ) {
				$fields = array_filter( array_intersect_key( $forward[ $type ], array_flip( array( 'country', 'state', 'postcode', 'city' ) ) ), 'is_scalar' );
				foreach ( $fields as $key => $value ) {
					$probe->{"set_{$type}_{$key}"}( (string) $value );
				}
			}
		}
		if ( array() !== $basis ) {
			$probe->read_meta_data( true ); // The clone shares WC_Meta_Data objects with $order; re-read so the update touches only the probe.
			foreach ( $basis as list( $key, $value, $id ) ) {
				if ( is_string( $key ) ) {
					$probe->update_meta_data( $key, $value, $id ); // As wc/v3 applies it: by id when the id names a row, else by key.
				}
			}
		}
		return $order->get_taxable_location() !== $probe->get_taxable_location();
	}

	/**
	 * The push lane's refusal for money in motion: both keys present, the one not in motion null.
	 *
	 * @param array $motion {@see Sale_State::in_motion()}.
	 */
	private static function in_motion_refusal( array $motion ): WP_Error {
		$named = array(
			'payment_id' => $motion['payment_id'],
			'attempt_id' => null === $motion['payment_id'] ? (string) $motion['attempt_id'] : null,
		);
		return new WP_Error( 'wcpos_money_in_motion', 'A payment on this order is still in progress; finish or cancel it first.', array( 'status' => 422 ) + $named );
	}

	/** Correct a paid sale's reporting day only after its change record has been written. */
	private function persist_sale_day_correction( int $id, array $current, array $data, array $context ): void {
		$order = wc_get_order( $id );
		if ( ! $order ) {
			return;
		}
		// A reopen drops the correction with its completion (Completion_Stamp::reopen()).
		if ( ! empty( $context['reopens'] ) ) {
			return;
		}
		$value = $context['sale_day'] ?? null;
		if ( ! is_string( $value ) || strlen( $value ) > 4096 || ! current_user_can( 'reassign_woocommerce_pos_sales' ) ) {
			return;
		}
		$change = json_decode( $value, true );
		if ( ! is_array( $change ) || ! is_string( $change['at_gmt'] ?? null ) || ! is_string( $change['reason'] ?? null ) || ! is_string( $change['from'] ?? null ) ) {
			return;
		}
		$timestamp = $this->order_payload->validate_client_created_gmt( array( 'date_created_gmt' => $change['at_gmt'] ) );
		$reason = trim( sanitize_textarea_field( $change['reason'] ) );
		if ( ! is_int( $timestamp ) || $timestamp > time() || ! preg_match( '/\S/u', $reason ) || Pos_Order_Audit::char_length( $reason ) > 500 ) {
			return;
		}
		// A standing completion: a sale reopened since has no completion to correct.
		if ( ! is_array( Completion_History::of( $order )->standing() ) || ( ! $order->get_date_paid() && null === Completion_Origin::latest_captured( $order ) ) ) {
			return;
		}
		$to_gmt = gmdate( 'Y-m-d\TH:i:s\Z', $timestamp );
		$stored = Meta_Normalizer::decode_to_array( $order->get_meta( '_wcpos_sale_day' ) );
		if ( ( is_string( $stored['at_gmt'] ?? null ) ? $stored['at_gmt'] : '' ) !== $change['from'] ) {
			return;
		}
		$from_gmt = is_string( $stored['at_gmt'] ?? null ) ? $stored['at_gmt'] : ( $order->get_date_paid() ? gmdate( 'Y-m-d\TH:i:s\Z', $order->get_date_paid()->getTimestamp() ) : '' );
		if ( $from_gmt === $to_gmt ) {
			return;
		}
		$actor = get_current_user_id();
		$changed_at = time();
		if ( ! Fiscal_Record_Writers::instance()->record_sale_day_correction( $order, $actor, $from_gmt, $to_gmt, $reason, gmdate( 'Y-m-d H:i:s', $changed_at ) ) ) {
			$order->add_order_note( __( 'POS sale day change was not applied because its change record could not be written. Try again.', 'woocommerce-pos' ), 0, true );
			return;
		}
		// A reused record (the retry of a request whose save failed) keeps its own change time; the order follows the record.
		$record = ( new \WCPOS\WooCommercePOS\Services\Fiscal_Record_Store() )->list(
			array(
				'order_id' => $id,
				'type' => 'sale_day_correction',
				'per_page' => 1,
			)
		)[0] ?? null;
		if ( $record && ( $record['payload']['changes'][0]['to'] ?? null ) === $to_gmt && ! empty( $record['payload']['changed_at_gmt'] ) ) {
			$changed_at = (int) strtotime( $record['payload']['changed_at_gmt'] . ' UTC' );
		}
		$order->update_meta_data(
			'_wcpos_sale_day',
			wp_json_encode(
				array(
					'at_gmt' => $to_gmt,
					'reason' => $reason,
					'by' => $actor,
					'changed_at_gmt' => gmdate( 'Y-m-d\TH:i:s\Z', $changed_at ),
				)
			)
		);
		$order->update_meta_data( '_wcpos_sale_day_at', (string) $timestamp );
		$order->save();
		Order_Notes::add_sale_day_change_note( $order, $from_gmt, $to_gmt, $reason );
	}

	/** Persist reassignment and its mutually exclusive order-note policy. */
	private function persist_cashier_store_reassignment( int $id, array $current, array $data, array $context ): void {
		$order = wc_get_order( $id );
		if ( ! $order || ! is_array( $data ) ) {
			return;
		}
		$refused                        = array_values( array_unique( array_merge( $context['provenance_refused'] ?? array(), $this->late_provenance_refusals ) ) );
		$this->late_provenance_refusals = array();
		if ( ! empty( $refused ) ) {
			Order_Notes::add_provenance_refused_note( $order, $refused );
		}
		$current_user = get_current_user_id();
		$change       = $context['reassignment'];
		$old_user     = $order->get_meta( '_pos_user' );
		$old_store    = null !== $context['pre_store'] ? $context['pre_store'] : $order->get_meta( '_pos_store' );
		$new_user = isset( $change['_pos_user'] ) && is_numeric( $change['_pos_user'] ) ? (int) $change['_pos_user'] : null;
		$cashier_allowed = $new_user === $current_user;
		if ( null !== $new_user && ! $cashier_allowed && current_user_can( 'reassign_woocommerce_pos_sales' ) ) {
			$target_user = get_userdata( $new_user );
			$cashier_allowed = $target_user && $target_user->has_cap( 'access_woocommerce_pos' );
		}
		$cashier_changed = null !== $new_user && $cashier_allowed && (string) $old_user !== (string) $new_user;
		$store_changed = $context['store_authorized'] && self::store_key( $old_store ) !== self::store_key( $change['_pos_store'] );
		$enters_cart = $this->enters_pos_cart( $data, $current );
		if ( ( $cashier_changed || $store_changed ) && ! $enters_cart && ! Fiscal_Record_Writers::instance()->record_reattribution(
			$order,
			$current_user,
			(int) $old_user,
			$cashier_changed ? $new_user : (int) $old_user,
			(string) $old_store,
			$store_changed ? (string) $change['_pos_store'] : (string) $old_store
		) ) {
			if ( $store_changed ) {
				// fill_meta may already have persisted the requested store; restore the pre-push value.
				$order->update_meta_data( '_pos_store', (string) $old_store );
				$order->save();
			}
			$cashier_changed = false;
			$store_changed = false;
			$order->add_order_note( __( 'POS cashier or store change was not applied because its change record could not be written. Try again.', 'woocommerce-pos' ), 0, true );
		}
		if ( $cashier_changed ) {
			$order->update_meta_data( '_pos_user', (string) $new_user );
		}
		if ( $store_changed ) {
			$order->update_meta_data( '_pos_store', (string) $change['_pos_store'] );
		}
		if ( $cashier_changed || $store_changed ) {
			$order->save();
		}
		if ( $enters_cart ) {
			Order_Notes::add_reopen_note( $order, $current_user, $order->get_meta( '_pos_store' ) );
		} else {
			if ( $cashier_changed ) {
				Order_Notes::add_cashier_change_note( $order, $old_user, $new_user );
			}
			if ( $store_changed ) {
				Order_Notes::add_store_change_note( $order, $old_store, $change['_pos_store'] );
			}
		}
		if ( array_key_exists( 'customer_id', $current ) && array_key_exists( 'customer_id', $data ) && (int) $current['customer_id'] !== (int) $data['customer_id'] ) {
			Order_Notes::add_pos_customer_change_note( $order, $current['customer_id'], $data['customer_id'] );
		}
	}

	/**
	 * The store an order's `_pos_store` names, for comparing two of them: absent, '' and an id <= 0 ('0' is
	 * the till's single-store sentinel) are all the site's default store, as Order_Notes::store_name() names
	 * them. Without this a Free till echoing '0' over an order with no `_pos_store` read as a store change.
	 *
	 * @param mixed $store A stored or pushed `_pos_store` value.
	 */
	private static function store_key( $store ): string {
		return '' === (string) $store || ( is_numeric( $store ) && (int) $store <= 0 ) ? '' : (string) $store;
	}

	/**
	 * Whether this push moves the order into the POS cart: `pos-open` requested from any other status.
	 * The audit question (the re-open note, and no reattribution record). Not Sale_State::reopens(),
	 * the money question (a locked sale moving into an open status): the two can disagree.
	 *
	 * @param array $data    The pushed order data.
	 * @param array $current The order as it was before the push.
	 */
	private function enters_pos_cart( array $data, array $current ): bool {
		return 'pos-open' === ( $data['status'] ?? '' ) && 'pos-open' !== ( $current['status'] ?? '' );
	}

	/** Persist server-owned order audit metadata. */
	private function stamp_order_audit( int $id, array $payload, bool $stamp_version ): void {
		$meta = array( '_pos_user' => (string) get_current_user_id() );
		if ( $stamp_version ) {
			$meta['_woocommerce_pos_version'] = VERSION;
			$meta['_pos_user_created']         = $meta['_pos_user'];
		}
		$payload_meta = is_array( $payload['meta_data'] ?? null ) ? $payload['meta_data'] : array();
		$this->store->persist_order_audit_meta( $id, array_merge( $meta, Pos_Order_Audit::till_meta_from_payload( $payload_meta ) ), 'woocommerce-pos' );
	}

	/** Persist missing cash-tender metadata after update. */
	private function stamp_order_till_meta( int $id, array $payload ): void {
		$meta = array();
		foreach ( is_array( $payload['meta_data'] ?? null ) ? $payload['meta_data'] : array() as $entry ) {
			$key   = Meta_Entry::key( $entry );
			$value = Meta_Entry::value( $entry ) ?? '';
			if ( is_scalar( $key ) && in_array( (string) $key, Pos_Order_Audit::cash_meta_keys(), true ) && is_scalar( $value ) && '' !== (string) $value ) {
				$meta[ (string) $key ] = (string) $value;
			}
		}
		// Provenance is written pre-insert (prepare_order_update_after_read); the
		// post-forward fill stays cash-only so a paid order never gains a key here.

		if ( $meta ) {
			$this->store->persist_order_audit_meta( $id, $meta );
		}
	}

	/** Whether order stock was actually reduced before delete. */
	private function order_stock_reduced( int $id ): bool {
		$order = wc_get_order( $id );
		return $order instanceof \WC_Order && (bool) $order->get_data_store()->get_stock_reduced( $id );
	}
}
