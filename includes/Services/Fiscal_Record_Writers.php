<?php
/**
 * Fiscal history observers.
 *
 * @package WCPOS\WooCommercePOS\Services
 */

namespace WCPOS\WooCommercePOS\Services;

use WC_Order;
use WC_Order_Refund;
use WCPOS\WooCommercePOS\Logger;
use WCPOS\WooCommercePOS\Payments\Contract\Completion_History;
use WCPOS\WooCommercePOS\Payments\Contract\Ledger;
use WCPOS\WooCommercePOS\Payments\Contract\Money;
use WCPOS\WooCommercePOS\Payments\Contract\Order_Lock;
use WCPOS\WooCommercePOS\Sync\Pos_Uuid;

/** Writes history only; never changes order or payment state. */
final class Fiscal_Record_Writers {
	/**
	 * Sale documents whose insert failed, keyed by completion id: built at completion time and
	 * inserted unchanged by recover(). Prefixed keys hold late-sale and tender corrections. Server-owned.
	 */
	public const PENDING_META_KEY = '_wcpos_fiscal_pending';

	/**
	 * How far back the payments sweep looks for a completion whose sale record never landed: a week, so
	 * a shop closed over a long weekend (no traffic, so no WP-Cron) is still searched when it opens again,
	 * while each run reads one week of completions through the meta key index, never the order history.
	 */
	private const SWEEP_LOOKBACK_SECONDS = 7 * DAY_IN_SECONDS;

	/**
	 * The share of a sweep's batch, in percent (rounded down), the parked pass is given first; the
	 * never-written pass takes the rest, and either pass's unused share goes to the other. Half each,
	 * so neither a run of chronically failing parked documents nor a run of unwritten completions
	 * can take a whole batch while the other has candidates.
	 */
	private const SWEEP_PARKED_SHARE_PERCENT = 50;

	/**
	 * The parked document's first key once a recovery attempt has failed: when it was tried (a `c`
	 * date), so the sweep tries the never-tried and the longest-waiting first. Not a record field.
	 */
	private const ATTEMPTED_AT = 'attempted_at';

	/** A parked tender correction's key prefix in the same map (#2686); a completion id never holds a colon. */
	private const CORRECTION_PARK_PREFIX = 'tender_correction:';

	/** A completion can still owe a late_sale after its sale row exists. */
	private const LATE_SALE_PARK_PREFIX = 'late_sale:';

	/** The till waits for the close to answer. The sweep writes the rest. */
	private const UNLISTED_SALES_PER_CLOSE = 25;

	/** WP-Cron hook that retries a refund's late check after its register was held by a close. */
	public const REFUND_RETRY_HOOK = 'wcpos_fiscal_refund_retry';

	/** WP-Cron hook that retries a reallocation after its register was held by a close. */
	public const ALLOCATION_RETRY_HOOK = 'wcpos_fiscal_allocation_retry';

	/** WP-Cron hook that retries a tender correction's late check after its register was held by a close. */
	public const CORRECTION_RETRY_HOOK = 'wcpos_fiscal_correction_retry';

	/** A close holds its register for seconds, so a minute later it has committed or failed. */
	private const LATE_RETRY_DELAY_SECONDS = 60;

	/**
	 * Attempts at a refund's or reallocation's late check before giving up: five minutes of closes is
	 * a stuck register. Every attempt is signalled through fail_quietly(); after the cap nothing retries.
	 */
	private const LATE_RETRY_MAX_ATTEMPTS = 5;

	/**
	 * Singleton keeps the order-service listeners armed once.
	 *
	 * @var self|null
	 */
	private static $instance;
	/**
	 * Shared insert authority.
	 *
	 * @var Fiscal_Record_Store
	 */
	private $store;

	/** Arm observers when the order services become ready. */
	private function __construct() {
		$this->store = new Fiscal_Record_Store();
		add_action( 'wcpos_sale_completed', array( $this, 'handle_sale_completed' ), 10, 2 );
		add_action( 'wcpos_payment_voided', array( $this, 'handle_void' ), 10, 4 );
		add_action( 'woocommerce_order_status_cancelled', array( $this, 'handle_cancellation' ), 10, 2 );
		add_action( 'wcpos_refund_allocated', array( $this, 'handle_allocation' ), 10, 4 );
		add_action( 'woocommerce_order_refunded', array( $this, 'handle_refund' ), 10, 2 );
		add_action( self::REFUND_RETRY_HOOK, array( $this, 'handle_refund' ), 10, 3 );
		add_action( self::ALLOCATION_RETRY_HOOK, array( $this, 'retry_allocation' ), 10, 5 );
		add_action( 'wcpos_payment_corrected', array( $this, 'handle_correction' ), 10, 4 );
		add_action( self::CORRECTION_RETRY_HOOK, array( $this, 'retry_correction' ), 10, 3 );
	}

	/** Construct once from the order-services-ready hook. */
	public static function instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Insert through the store and make a failed write visible on the order.
	 *
	 * Except for reattribution and sale-day correction, the business transition has already happened, so a
	 * refused insert (lock timeout, database error) cannot roll it back. The
	 * sale row is recovered by the next money command or refund on the order, or the payments sweep (recover());
	 * every failure is surfaced as an order note and an action for a recovery job.
	 *
	 * @param WC_Order $order  Order the record describes.
	 * @param array    $fields Record fields.
	 * @param bool     $notify False from the sweep, which repeats: a failure is logged, with no note or action.
	 */
	private function write( WC_Order $order, array $fields, bool $notify = true ): bool {
		if ( null !== $this->store->record( $fields ) ) {
			return true;
		}
		$type = (string) ( $fields['type'] ?? '' );
		if ( ! $notify ) {
			Logger::log( sprintf( 'Fiscal %s record for order #%d (source %s) could not be written; the sweep retries.', $type, $order->get_id(), (string) ( $fields['source_id'] ?? '' ) ) );
			return false;
		}
		if ( ! in_array( $type, array( 'reattribution', 'sale_day_correction' ), true ) ) {
			/* translators: %s: fiscal record type (sale, refund, void, cancellation). */
			$order->add_order_note( sprintf( __( 'POS fiscal %s record could not be written; it will need recovery.', 'woocommerce-pos' ), $type ) );
		}
		/**
		 * Fires when a write-once fiscal record could not be inserted.
		 *
		 * @param string   $type   Record type.
		 * @param WC_Order $order  Order.
		 * @param array    $fields Record fields as offered to the store.
		 */
		do_action( 'wcpos_fiscal_record_failed', $type, $order, $fields );
		do_action_deprecated( 'woocommerce_pos_fiscal_record_failed', array( $type, $order, $fields ), '2.0.0', 'wcpos_fiscal_record_failed' );
		return false;
	}

	/**
	 * Append an attribution correction to the latest sale, outside all session and closure figures.
	 *
	 * @param WC_Order $order       Order whose attribution changed.
	 * @param int      $actor_id    Acting user.
	 * @param int      $old_cashier Previous cashier.
	 * @param int      $new_cashier Current cashier.
	 * @param string   $old_store   Previous store.
	 * @param string   $new_store   Current store.
	 */
	public function record_reattribution( WC_Order $order, int $actor_id, int $old_cashier, int $new_cashier, string $old_store, string $new_store ): bool {
		$latest = Completion_History::of( $order )->latest();
		if ( is_array( $latest ) ) {
			$this->recover( $order );
		}
		$sale = is_array( $latest ) ? $this->store->find_sale( $order->get_id(), (string) $latest['id'] ) : $this->store->find_sale( $order->get_id() );
		if ( null === $sale ) {
			return ! is_array( $latest ) || ! empty( $latest['legacy'] );
		}
		$changes = array();
		foreach ( array(
			'cashier' => array( $old_cashier, $new_cashier ),
			'store' => array( $old_store, $new_store ),
		) as $field => $values ) {
			if ( $values[0] !== $values[1] ) {
				$changes[] = array(
					'field' => $field,
					'from' => $values[0],
					'to' => $values[1],
				);
			}
		}
		return $this->write(
			$order,
			array(
				'type' => 'reattribution',
				'order_id' => $order->get_id(),
				'corrects_record_id' => $sale['id'],
				'source_id' => wp_generate_uuid4(),
				'cashier_id' => $new_cashier,
				'store_id' => ctype_digit( $new_store ) && (int) $new_store > 0 ? (int) $new_store : null,
				'approver_id' => $actor_id,
				'payload' => array(
					'changes' => $changes,
					'changed_by' => $actor_id,
					'changed_at_gmt' => current_time( 'mysql', true ),
				),
			)
		);
	}

	/**
	 * Append a reporting-day correction to the latest sale, outside all session and closure figures.
	 *
	 * @param WC_Order $order          Order whose reporting day changed.
	 * @param int      $actor_id       Acting user.
	 * @param string   $from_gmt       Previous reporting instant in UTC, or empty.
	 * @param string   $to_gmt         Corrected reporting instant in UTC.
	 * @param string   $reason         Reason for the correction.
	 * @param string   $changed_at_gmt Change time in UTC, in MySQL format.
	 */
	public function record_sale_day_correction( WC_Order $order, int $actor_id, string $from_gmt, string $to_gmt, string $reason, string $changed_at_gmt ): bool {
		$latest = Completion_History::of( $order )->latest();
		if ( is_array( $latest ) ) {
			$this->recover( $order );
		}
		$sale = is_array( $latest ) ? $this->store->find_sale( $order->get_id(), (string) $latest['id'] ) : $this->store->find_sale( $order->get_id() );
		if ( null === $sale ) {
			return ! is_array( $latest ) || ! empty( $latest['legacy'] );
		}
		$provenance = $this->store->provenance_from_order( $order );
		$store = (string) $provenance['store_id'];
		return $this->write(
			$order,
			array(
				'type' => 'sale_day_correction',
				'order_id' => $order->get_id(),
				'store_id' => ctype_digit( $store ) && (int) $store > 0 ? (int) $store : null,
				'cashier_id' => $provenance['cashier_id'],
				'corrects_record_id' => $sale['id'],
				// The identity is the request and the order's state before it: the same manager's retry after a failed save reuses its record.
				'source_id' => Fiscal_Record_Store::digest_source_id( 'sale_day:' . $sale['id'] . ':' . $to_gmt . ':' . $actor_id . ':' . md5( $reason . wp_json_encode( $order->get_meta( '_wcpos_sale_day' ) ) ) ),
				'approver_id' => $actor_id,
				'payload' => array(
					'changes' => array(
						array(
							'field' => 'sale_day',
							'from' => $from_gmt,
							'to' => $to_gmt,
						),
					),
					'reason' => $reason,
					'changed_by' => $actor_id,
					'changed_at_gmt' => $changed_at_gmt,
				),
			)
		);
	}

	/**
	 * Write the sale record for completion n, the one path every completion takes (ADR 0040 rule 1c).
	 *
	 * @param mixed $order Order, read after the completion entry was stored.
	 * @param mixed $n     Completion number.
	 */
	public function handle_sale_completed( $order, $n ): void {
		if ( ! $order instanceof WC_Order ) {
			return;
		}
		$completion = Completion_History::of( $order )->by_n( (int) $n );
		if ( null !== $completion ) {
			$this->record_sale_safely( $order, $completion );
		}
	}

	/**
	 * Insert every parked sale document (built at its completion, inserted unchanged), then let the
	 * completion's late correction follow. Nothing parked, nothing to recover: a document is never
	 * rebuilt from the order as it is now. Fires no completion event. The drain runs under the order
	 * lock on a fresh read of the parked map and the history, so a document parked by another request
	 * since the caller loaded the order is neither overwritten nor left without its late correction;
	 * while the lock is held elsewhere it is skipped and the next writer recovers.
	 *
	 * @param WC_Order $order Order; it serves only the pre-check and the id, the drain reads a fresh copy.
	 */
	public function recover( WC_Order $order ): void {
		if ( ! self::parked_sales( $order ) ) {
			return; // A stale "nothing parked" only defers recovery to the next writer.
		}
		$lock = Order_Lock::instance();
		if ( ! $lock->acquire( $order->get_id() ) ) {
			Logger::log( sprintf( 'Fiscal sale recovery on order #%d skipped: the order is locked elsewhere; the next writer recovers.', $order->get_id() ) );
			return;
		}
		try {
			$fresh = wc_get_order( $order->get_id() );
			if ( ! $fresh instanceof WC_Order ) {
				return;
			}
			Order_Meta_Store::reread_meta( $fresh );
			$history = Completion_History::of( $fresh );
			foreach ( self::parked_sales( $fresh ) as $completion_id => $document ) {
				// The previous document's late correction may have parked an entry through another copy.
				Order_Meta_Store::reread_meta( $fresh );
				$completion_id = (string) $completion_id;
				$entry         = $history->by_id( $completion_id );
				$sessions      = null !== $entry
					? $this->sale_sessions( $fresh, $entry )
					: $this->sale_session( $fresh, array( 'session' => (string) ( $document['session_id'] ?? '' ) ) );
				try {
					// The insert and its late correction run together under the close's locks, so a close
					// cannot land between them and leave a recovered row without its correction.
					$locked = $this->under_close_locks(
						$order->get_id(),
						$sessions,
						function () use ( $order, $fresh, $completion_id, $document, $entry ): void {
							$this->recover_document( $order, $fresh, $completion_id, (array) $document, $entry );
						}
					);
					if ( ! $locked ) {
						Logger::log( sprintf( 'Fiscal sale recovery for completion %s on order #%d skipped: its register is held by a close; the sweep retries.', $completion_id, $order->get_id() ) );
						self::attempted( $fresh, $completion_id );
						continue;
					}
				} catch ( \Throwable $error ) {
					Logger::log( 'Fiscal sale recovery failed: ' . $error->getMessage() );
					self::attempted( $fresh, (string) $completion_id );
				}
			}
		} finally {
			$lock->release( $order->get_id() );
		}
	}

	/**
	 * Insert one parked document, unpark it, and let its completion's late correction follow.
	 *
	 * @param WC_Order   $order         Order the caller passed; its id builds the fields.
	 * @param WC_Order   $fresh         Fresh copy holding the parked map.
	 * @param string     $completion_id Completion entry id.
	 * @param array      $document      The parked document.
	 * @param array|null $entry         The completion entry, when the history still has it.
	 */
	private function recover_document( WC_Order $order, WC_Order $fresh, string $completion_id, array $document, ?array $entry ): void {
		if ( null === $this->store->record( self::fields_of( $order, $document ) ) ) {
			Logger::log( sprintf( 'Fiscal sale recovery for completion %s on order #%d failed again.', $completion_id, $order->get_id() ) );
			self::attempted( $fresh, $completion_id );
			return;
		}
		self::unpark( $fresh, $completion_id );
		$fresh->add_order_note( __( 'POS fiscal sale record recovered.', 'woocommerce-pos' ) );
		if ( null !== $entry ) {
			$this->record_sale_safely( $fresh, $entry ); // The row exists now: only its late correction runs.
		}
	}

	/**
	 * Run a closure writer under the close's locks, in the one order (order, then sorted registers, then the
	 * fiscal sequence inside the store), so a close either counted this money or committed before the
	 * writer's closure check reads it. A session the server does not know has no closure: no lock.
	 *
	 * @param int             $order_id    Order ID.
	 * @param string|string[] $session_ids Sessions the money was taken in.
	 * @param callable        $work        The closure checks and their late corrections.
	 * @return bool False, with $work not run, when any lock is held elsewhere.
	 */
	private function under_close_locks( int $order_id, $session_ids, callable $work ): bool {
		$sessions = new Register_Session_Store();
		$ids      = array();
		foreach ( array_filter( (array) $session_ids ) as $session_id ) {
			$session = $sessions->get( $session_id );
			if ( ! empty( $session['register_id'] ) ) {
				$ids[ strtolower( $session['register_id'] ) ] = true;
			}
		}
		if ( ! $ids ) {
			$work();
			return true;
		}
		ksort( $ids, SORT_STRING );
		$order_lock = Order_Lock::instance();
		if ( ! $order_lock->acquire( $order_id ) ) {
			return false;
		}
		$registers = new Register_Store();
		$taken     = array();
		try {
			foreach ( array_keys( $ids ) as $register_id ) {
				if ( ! $registers->lock( $register_id ) ) {
					return false;
				}
				$taken[] = $register_id;
			}
			$work();
		} finally {
			foreach ( $taken as $register_id ) {
				$registers->unlock( $register_id );
			}
			$order_lock->release( $order_id );
		}
		return true;
	}

	/**
	 * The session a completion took its money in: its own, else the order's.
	 *
	 * @param WC_Order $order      Order.
	 * @param array    $completion Completion entry.
	 */
	private function sale_session( WC_Order $order, array $completion ): string {
		$session = (string) ( $completion['session'] ?? '' );
		return '' !== $session ? $session : (string) $order->get_meta( '_wcpos_session', true );
	}

	/** Only a completion that names a session can leave sale figures to take back.
	 *
	 * @param WC_Order $order      Source order.
	 * @param array    $completion Completion entry.
	 */
	private function previous_completion( WC_Order $order, array $completion ): ?array {
		$previous = null;
		foreach ( Completion_History::of( $order )->entries() as $entry ) {
			if ( ( $entry['id'] ?? null ) === $completion['id'] ) {
				return $previous;
			}
			if ( is_string( $entry['session'] ?? null ) && '' !== $entry['session'] ) {
				$previous = $entry;
			}
		}
		return null;
	}

	/**
	 * The completion's session comes first. A leg with a closure stamp was counted,
	 * so we skip it to avoid locking its register for nothing.
	 * The previous session may need its sale figures taken back even when no payment is late.
	 * A payment this completion did not count belongs to a later completion.
	 *
	 * @param WC_Order $order      Order.
	 * @param array    $completion Completion entry.
	 * @return string[] Session ids.
	 */
	private function sale_sessions( WC_Order $order, array $completion ): array {
		$sessions = array( $this->sale_session( $order, $completion ) );
		if ( is_string( $completion['session'] ?? null ) && '' !== $completion['session'] ) {
			$sessions[] = $this->previous_completion( $order, $completion )['session'] ?? '';
		}
		foreach ( Ledger::instance()->read( $order ) as $row ) {
			if ( 'captured' === ( $row['status'] ?? null ) && empty( $row['closure_id'] )
				&& in_array( $row['id'] ?? null, (array) ( $completion['payment_ids'] ?? array() ), true ) ) {
				$sessions[] = $row['session_id'] ?? '';
			}
		}
		return array_values( array_unique( array_filter( $sessions ) ) );
	}

	/**
	 * The orders the payments sweep retries, at most $limit, the batch shared by two passes
	 * (SWEEP_PARKED_SHARE_PERCENT): orders holding a parked entry, never-tried first, then by
	 * their last attempt, skipping any tried within $grace; and orders whose standing completion has no
	 * sale record and nothing parked. A parked document that keeps failing so moves to the back.
	 *
	 * @param int $limit Batch cap.
	 * @param int $grace Seconds a completion, or a parked document's last attempt, is left alone.
	 * @return int[] Order ids.
	 */
	public static function orders_owed_a_sale( int $limit, int $grace ): array {
		global $wpdb;
		$store = new Fiscal_Record_Store();
		$store->ensure_installed();
		$schema = Order_Meta_Store::schema();
		$meta   = $schema['meta'];
		$key    = $schema['owner'];
		$marker = '"' . self::ATTEMPTED_AT . '":"';
		// The first document's leading key (attempted() writes it there), else '' (never tried): `c` dates compare as strings.
		$attempt = 'IF( LOCATE( %s, LEFT( meta_value, 100 ) ) > 0, SUBSTRING( meta_value, LOCATE( %s, meta_value ) + %d, 25 ), \'\' )';
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- Storage-selected identifiers; an index lookup, never cached.
		$parked = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT k FROM ( SELECT {$key} AS k, {$attempt} AS attempt FROM {$meta} WHERE meta_key = %s ) a WHERE a.attempt < %s ORDER BY a.attempt, a.k LIMIT %d",
				$marker,
				$marker,
				strlen( $marker ),
				self::PENDING_META_KEY,
				gmdate( 'c', time() - $grace ),
				$limit
			)
		);
		// phpcs:enable
		$parked    = array_map( 'intval', (array) $parked );
		$unwritten = Completion_History::orders_standing_without_a_record( $store->table_name(), self::PENDING_META_KEY, time() - self::SWEEP_LOOKBACK_SECONDS, time() - $grace, $limit );
		$share     = intdiv( $limit * self::SWEEP_PARKED_SHARE_PERCENT, 100 );
		$unwritten = array_slice( $unwritten, 0, $limit - min( count( $parked ), $share ) );
		return array_merge( array_slice( $parked, 0, $limit - count( $unwritten ) ), $unwritten );
	}

	/**
	 * The payments sweep's retry of one order, under its order lock (#2378): insert parked sale documents, then
	 * build the standing completion's sale record when it never landed (the request died between the
	 * entry's save and `wcpos_sale_completed`, or the build threw), as record_sale() would have then.
	 * The store is read first and record() replays by the completion id, so one completion never gets
	 * two sale records. Retry parked late sales even for reopened completions, then tender corrections.
	 *
	 * @param WC_Order $order Order.
	 */
	public function retry( WC_Order $order ): void {
		$this->recover( $order );
		$this->retry_standing( $order );
		$this->recover_late_sales( $order );
		$this->recover_corrections( $order );
	}

	/**
	 * Build the standing completion's missing sale record, as retry() describes.
	 *
	 * @param WC_Order $order Order.
	 */
	private function retry_standing( WC_Order $order ): void {
		$fresh = Order_Meta_Store::fresh( $order->get_id() );
		if ( ! $fresh instanceof WC_Order ) {
			return;
		}
		$standing = Completion_History::of( $fresh )->standing();
		if ( null === $standing || ! empty( $standing['legacy'] ) || ! is_string( $standing['id'] ?? null ) ) {
			return;
		}
		if ( isset( self::parked( $fresh )[ strtolower( $standing['id'] ) ] ) || null !== $this->store->find_sale( $fresh->get_id(), $standing['id'] ) ) {
			return; // Recorded, or parked again and left to the next run.
		}
		try {
			$this->record_sale( $fresh, $standing );
		} catch ( \Throwable $error ) {
			// Logged, not noted: the next run retries, and a note per run would bury the order's history.
			Logger::log( sprintf( 'Fiscal sale record for completion %d on order #%d failed again: %s', (int) $standing['n'], $fresh->get_id(), $error->getMessage() ) );
			return;
		}
		if ( null !== $this->store->find_sale( $fresh->get_id(), $standing['id'] ) ) {
			$fresh->add_order_note( __( 'POS fiscal sale record recovered.', 'woocommerce-pos' ) );
		}
	}

	/**
	 * Record a sale and make a failure visible, never interrupting the caller.
	 *
	 * @param WC_Order $order      Order.
	 * @param array    $completion Completion entry.
	 */
	private function record_sale_safely( WC_Order $order, array $completion ): void {
		try {
			$this->record_sale( $order, $completion );
		} catch ( \Throwable $error ) {
			Logger::log( 'Fiscal sale record failed: ' . $error->getMessage() );
			/* translators: %s: fiscal record type (sale, refund, void, cancellation). */
			$order->add_order_note( sprintf( __( 'POS fiscal %s record could not be written; it will need recovery.', 'woocommerce-pos' ), 'sale' ) );
			do_action( 'wcpos_fiscal_record_failed', 'sale', $order, array() );
			do_action_deprecated( 'woocommerce_pos_fiscal_record_failed', array( 'sale', $order, array() ), '2.0.0', 'wcpos_fiscal_record_failed' );
		}
	}

	/**
	 * Store the sale record of one completion once, using the record store's minted sequence.
	 *
	 * Its predecessor is completion n−1: the record names that completion's sale row (when it
	 * landed), its total, and the signed adjustment from it (ADR 0040, fiscal section).
	 *
	 * @param WC_Order   $order      Source order.
	 * @param array|null $completion Completion entry; null for the latest one.
	 * @throws \RuntimeException When the order or its register is held elsewhere: no row is written, and the
	 *                           standing completion's document is parked for recover() when it can be; or
	 *                           as record_sale_locked() re-throws an insert error after parking its document.
	 */
	public function record_sale( WC_Order $order, ?array $completion = null ): void {
		$history    = Completion_History::of( $order );
		$completion = $completion ?? $history->latest();
		// Only a completion the server stamped at a register is a fiscal sale; a legacy entry's row already exists.
		if ( ! is_array( $completion ) || ! empty( $completion['legacy'] ) || ! is_string( $completion['id'] ?? null ) ) {
			return;
		}
		$sessions = $this->sale_sessions( $order, $completion );
		$locked   = $this->under_close_locks(
			$order->get_id(),
			$sessions,
			function () use ( $order, $completion, $history, $sessions ): void {
				$this->record_sale_locked( $order, $completion, $history, $sessions );
			}
		);
		if ( ! $locked ) {
			// No row: the document is parked when it can be, record_sale_safely() signals, and the sweep's
			// recover() inserts it under the locks with its late correction (retry() builds it when nothing was parked).
			$this->park_turned_away( $order, $completion, $history );
			throw new \RuntimeException( 'Fiscal sale register lock failed.' );
		}
	}

	/**
	 * Park the document of a sale the close's locks turned away, built now while its completion stands.
	 *
	 * A completion can stop standing (the sale is reopened) before the sweep runs, and retry() builds a
	 * sale only from the standing completion: only a parked document survives that. Parks nothing when
	 * another request holds the order (parking would save order meta under it; retry() still covers the
	 * order), when the row exists, when this completion is already parked, or when it no longer stands.
	 *
	 * @param WC_Order           $order      Source order.
	 * @param array              $completion Completion entry.
	 * @param Completion_History $history    The order's history.
	 */
	private function park_turned_away( WC_Order $order, array $completion, Completion_History $history ): void {
		$lock = Order_Lock::instance();
		if ( ! $lock->acquire( $order->get_id(), 0 ) ) {
			return;
		}
		try {
			$standing = $history->standing();
			if ( null !== $this->store->find_sale( $order->get_id(), $completion['id'] )
				|| isset( self::parked( $order )[ strtolower( $completion['id'] ) ] )
				|| null === $standing
				|| $standing['id'] !== $completion['id'] ) {
				return;
			}
			self::park( $order, $completion['id'], $this->sale_document( $order, $completion, $history ) );
		} finally {
			$lock->release( $order->get_id() );
		}
	}

	/**
	 * The body of record_sale(), under the close's locks.
	 *
	 * @param WC_Order           $order      Source order.
	 * @param array              $completion Completion entry.
	 * @param Completion_History $history    The order's history.
	 * @param array              $sessions   Sessions to check for late legs.
	 * @throws \Throwable When the sale or a late correction throws.
	 */
	private function record_sale_locked( WC_Order $order, array $completion, Completion_History $history, array $sessions ): void {
		$n       = (int) $completion['n'];
		$missing = null === $this->store->find_sale( $order->get_id(), $completion['id'] );
		$parked  = self::parked( $order );
		if ( $missing && isset( $parked[ $completion['id'] ] ) ) {
			// Its document was built at the completion and parked when the insert failed: insert that.
			$this->recover( $order );
			return;
		}
		$standing = $history->standing();
		if ( $missing && ( null === $standing || $standing['id'] !== $completion['id'] ) ) {
			// Only the completion that stands may be built from the live order; any other has its parked
			// document or nothing (the failure note at its insert names it for a human).
			Logger::log( sprintf( 'Fiscal sale record for completion %d on order #%d was not built: the completion no longer stands and nothing is parked.', $n, $order->get_id() ) );
			return;
		}
		if ( $missing ) {
			$document = $this->sale_document( $order, $completion, $history );
			try {
				$written = $this->write( $order, self::fields_of( $order, $document ) );
			} catch ( \Throwable $error ) {
				self::park( $order, $completion['id'], $document );
				throw $error;
			}
			if ( ! $written ) {
				self::park( $order, $completion['id'], $document );
				return;
			}
		}
		// Each late correction must name this completion's own sale row.
		$sale = $this->store->find_sale( $order->get_id(), (string) $completion['id'] );
		if ( $sale ) {
			$this->write_late_sales( $order, $completion, $sale, $sessions, true );
		}
	}

	/**
	 * Try every session before parking the completion or reporting its first exception.
	 *
	 * @param WC_Order $order      Source order.
	 * @param array    $completion Completion entry.
	 * @param array    $sale       Its sale record.
	 * @param array    $sessions   Sessions in correction order.
	 * @param bool     $notify     Whether a refusal notes the order.
	 * @return bool True when every session's correction was written or was not owed.
	 * @throws \Throwable The first session error.
	 */
	private function write_late_sales( WC_Order $order, array $completion, array $sale, array $sessions, bool $notify ): bool {
		$done  = true;
		$first = null;
		foreach ( $sessions as $session_id ) {
			try {
				if ( ! $this->write_late_sale( $order, $completion, $sale, $session_id, $notify ) ) {
					$done = false;
				}
			} catch ( \Throwable $error ) {
				$done  = false;
				$first = $first ?? $error;
			}
		}
		$key = strtolower( self::LATE_SALE_PARK_PREFIX . $completion['id'] );
		if ( ! $done ) {
			$document = array(
				'kind'          => 'late_sale',
				'completion_id' => $completion['id'],
			);
			if ( ! $this->update_parked_entry( $order->get_id(), $key, $document ) ) {
				Logger::log( sprintf( 'Fiscal late_sale for completion %s on order #%d could not be parked: the sweep will not find it.', $completion['id'], $order->get_id() ) );
			}
		} elseif ( isset( self::parked( $order )[ $key ] ) ) {
			$this->update_parked_entry( $order->get_id(), $key, null );
		}
		if ( null !== $first ) {
			throw $first;
		}
		return $done;
	}

	/**
	 * Correct one closed session for the payments this completion counted and the closure missed.
	 * Add any missing facts for the latest completion and take back those held for the previous one.
	 *
	 * @param WC_Order $order      Source order.
	 * @param array    $completion Completion entry.
	 * @param array    $sale       Its sale record.
	 * @param string   $session_id Session to check.
	 * @param bool     $notify     Whether a refusal notes the order.
	 * @return bool True when written or nothing is owed.
	 */
	private function write_late_sale( WC_Order $order, array $completion, array $sale, string $session_id, bool $notify ): bool {
		$closure = ( new Closure_Store() )->for_session( $session_id );
		if ( null !== $closure ) {
			$completed_in = $this->sale_session( $order, $completion );
			// Joined tills share one closure, so a completion on either writes the same record.
			$own       = $session_id === $completed_in
				|| ( '' !== $completed_in && ( ( new Closure_Store() )->for_session( $completed_in )['id'] ?? null ) === $closure['id'] );
			$source_id = $own
				? Fiscal_Record_Store::digest_source_id( 'late_sale:' . $sale['id'] )
				: Fiscal_Record_Store::digest_source_id( 'late_sale:' . $sale['id'] . ':' . $closure['id'] );
			// Legs another completion's late correction already carried (an earlier one, or a later one by the time the sweep runs) are not late again.
			$carried = $this->carried_leg_ids( $order->get_id(), $source_id );
			// A payment this completion did not count can still be voided or belongs to a later completion.
			$rows = array_values(
				array_filter(
					Session_Figures::late_legs( $order, $closure ),
					static fn( $leg ) => ! in_array( $leg['id'] ?? null, $carried, true )
						&& in_array( $leg['id'] ?? null, (array) ( $completion['payment_ids'] ?? array() ), true )
				)
			);
			$facts = $this->owed_sale_facts( $order, $completion, $sale, $closure );
			if ( false === $facts ) {
				return false;
			}
			if ( $rows || null !== $facts ) {
				$delta = Session_Figures::tender_totals( $rows );
				// Where and when the completion took the money, as the sale row says (the order's write-once
				// tuple only where the entry names nothing).
				$till       = $this->store->provenance_from_order( $order );
				$provenance = $till;
				foreach ( array(
					'register_id' => 'register',
					'session_id'  => 'session',
					'device_time' => 'sale_time',
					'device_tz'   => 'sale_tz',
				) as $column => $field ) {
					$provenance[ $column ] = $completion[ $field ] ?? $provenance[ $column ];
				}
				if ( strtolower( (string) $provenance['register_id'] ) !== strtolower( (string) $till['register_id'] )
					|| strtolower( (string) $provenance['session_id'] ) !== strtolower( (string) $till['session_id'] ) ) {
					// The order's clock belongs to the till that opened it.
					$provenance['device_time'] = $completion['sale_time'] ?? null;
					$provenance['device_tz']   = $completion['sale_tz'] ?? null;
				}
				if ( ! $own ) {
					// The completion's clock cannot date a payment taken in another session.
					$provenance['register_id'] = $closure['register_id'];
					$provenance['session_id']  = $closure['session_id'];
					$provenance['device_time'] = null;
					$provenance['device_tz']   = null;
				}
				return $this->write(
					$order,
					array_merge(
						$provenance,
						array(
							'type' => 'late_sale',
							'order_id' => $order->get_id(),
							'source_id' => $source_id,
							'closure_id' => $closure['id'],
							'corrects_record_id' => $sale['id'],
							'payload' => array(
								'tender_rows' => self::tender_rows( $rows ),
								'expected_delta' => $delta,
								'variance_delta' => ( new Closure_Store() )->variance( array_fill_keys( array_keys( $closure['counted'] ), '0' ), $delta ),
							) + ( null !== $facts ? array( 'sale_facts' => $facts ) : array() ),
						)
					),
					$notify
				);
			}
		}
		return true;
	}

	/**
	 * Take back earlier figures so the till holds the latest sale's items, tax and discounts once.
	 * The sales count stays.
	 *
	 * @param WC_Order $order      Source order.
	 * @param array    $completion Completion entry.
	 * @param array    $sale       Its sale record.
	 * @param array    $closure    Closure to correct.
	 * @return array|null|false Figures owed, null for none, or false while the previous sale is parked.
	 */
	private function owed_sale_facts( WC_Order $order, array $completion, array $sale, array $closure ) {
		$listed = $closure['breakdowns']['counted_sales'] ?? null;
		if ( ! is_array( $listed ) || array_values( $listed ) !== $listed ) {
			return null;
		}
		$session_id = $completion['session'] ?? null;
		if ( ! is_string( $session_id ) || '' === $session_id ) {
			return null;
		}

		// A sale completed on a joined till is in this drawer too.
		$members  = ( new Register_Session_Store() )->member_ids( $closure['session_id'] );
		$ids      = array();
		$followed = false;
		$position = null;
		foreach ( Completion_History::of( $order )->entries() as $entry ) {
			if ( in_array( $entry['session'] ?? null, $members, true ) ) {
				$ids[] = $entry['id'];
			}
			if ( ( $entry['id'] ?? null ) === $completion['id'] ) {
				$position = count( $ids );
			} elseif ( null !== $position ) {
				$followed = true;
			}
		}

		$uuid  = strtolower( Pos_Uuid::read_valid_uuid_from_meta( (array) $order->get_meta_data() ) );
		$count = 0;
		$counted_facts = null;
		foreach ( $listed as $entry ) {
			if ( '' !== $uuid && strtolower( (string) ( $entry['order_uuid'] ?? '' ) ) === $uuid ) {
				$count += (int) ( $entry['count'] ?? 0 );
				$counted_facts = Session_Figures::counted_sale_facts( $entry['counted_facts'] ?? null ) ?? $counted_facts;
			}
		}
		$listed_id = $ids[ min( $count, count( $ids ) ) - 1 ] ?? null;
		$late      = in_array( $session_id, $members, true ) && $position > $count;
		$facts     = $late && ! $followed ? Session_Figures::recorded_sale_facts( (array) $sale['payload'] ) : null;
		$previous  = $this->previous_completion( $order, $completion );
		if ( null === $previous || ! in_array( $previous['session'], $members, true ) || ( in_array( $session_id, $members, true ) && ! $late ) ) {
			return $facts;
		}
		if ( $listed_id === $previous['id'] && null !== $counted_facts ) {
			return Session_Figures::sale_facts_less( $facts, $counted_facts );
		}
		$earlier = $this->store->find_sale( $order->get_id(), $previous['id'] );
		$held    = $listed_id === $previous['id'];
		if ( ! $held && null !== $earlier ) {
			foreach ( $this->late_sale_records( $order->get_id() ) as $record ) {
				if ( $closure['id'] === $record['closure_id'] && $earlier['id'] === $record['corrects_record_id']
					&& 0 < ( $record['payload']['sale_facts']['transaction_count'] ?? 0 ) ) {
					$held = true;
					break;
				}
			}
		}
		if ( ! $held ) {
			return $facts;
		}
		if ( null === $earlier ) {
			if ( array_key_exists( strtolower( $previous['id'] ), self::parked( $order ) ) ) {
				return false;
			}
			Logger::log( sprintf( 'Sale figures for completion %s on order #%d are missing.', $previous['id'], $order->get_id() ) );
			return null;
		}
		return Session_Figures::sale_facts_less( $facts, Session_Figures::recorded_sale_facts( (array) $earlier['payload'] ) );
	}

	/** Earlier corrections show which payments and sale figures have already been counted.
	 *
	 * @param int $order_id Order ID.
	 */
	private function late_sale_records( int $order_id ): array {
		$args = array(
			'order_id' => $order_id,
			'type'     => 'late_sale',
			'per_page' => Fiscal_Record_Store::MAX_PER_PAGE,
		);
		return $this->store->list( $args );
	}

	/**
	 * The ids of the legs the order's other late_sale records already carry: a leg one late_sale
	 * names is counted, and no second late_sale may name it again.
	 *
	 * @param int    $order_id         Order ID.
	 * @param string $except_source_id The caller's own late_sale source id, whose legs a replay may rewrite.
	 * @return array Leg ids.
	 */
	private function carried_leg_ids( int $order_id, string $except_source_id ): array {
		$carried = array();
		foreach ( $this->late_sale_records( $order_id ) as $earlier ) {
			if ( $earlier['source_id'] !== $except_source_id ) {
				$carried = array_merge( $carried, array_column( (array) ( $earlier['payload']['tender_rows'] ?? array() ), 'id' ) );
			}
		}
		return $carried;
	}

	/**
	 * The sale document of one completion, built from the order while that completion stands: what
	 * the insert writes, or what is parked when it cannot be inserted.
	 *
	 * @param WC_Order           $order      Source order.
	 * @param array              $completion The standing completion entry.
	 * @param Completion_History $history    The order's history.
	 */
	private function sale_document( WC_Order $order, array $completion, Completion_History $history ): array {
		$n          = (int) $completion['n'];
		$previous   = $history->by_n( $n - 1 );
		$prior      = $previous ? $this->store->find_sale( $order->get_id(), (string) $previous['id'] ) : null;
		$supersedes = $previous ? array(
			'record_id'     => $prior['id'] ?? null,
			'completion_id' => $previous['id'],
			'total'         => $previous['total'],
		) : null;
		$adjustment = $previous ? Money::format( Money::minor( $completion['total'] ) - Money::minor( $previous['total'] ) ) : null;
		// The builder reads the standing completion's till tuple: this one (every caller checks it stands).
		$snapshot   = ( new Receipt_Data_Builder() )->build( $order, 'fiscal' );
		$provenance = $this->store->provenance_from_order( $order );
		unset( $snapshot['i18n'] );
		return array(
			'type'               => 'sale',
			'order_id'           => $order->get_id(),
			'source_id'          => strtolower( $completion['id'] ),
			'corrects_record_id' => $prior['id'] ?? null,
			'register_id'        => $completion['register'] ?? null,
			'session_id'         => $completion['session'] ?? null,
			'device_time'        => $completion['sale_time'] ?? null,
			'device_tz'          => $completion['sale_tz'] ?? null,
			'store_id'           => $provenance['store_id'],
			// A later completion names its own cashier when its entry carries one; the sale's `_pos_user` otherwise.
			'cashier_id'         => $n >= 2 && ! empty( $completion['cashier'] ) ? (int) $completion['cashier'] : $provenance['cashier_id'],
			'n'                  => $n,
			'supersedes'         => $supersedes,
			'adjustment'         => $adjustment,
			'snapshot'           => $snapshot,
		);
	}

	/**
	 * Record only the reversal of an already captured payment.
	 *
	 * @param WC_Order $order Order.
	 * @param array    $previous_row Row before the void.
	 * @param array    $applied Row after the void.
	 * @param string   $reason Operator reason.
	 */
	public function handle_void( WC_Order $order, array $previous_row, array $applied, string $reason ): void {
		if ( 'captured' !== $previous_row['status'] || 'voided' !== $applied['status'] || ! $this->is_register_sale( $order ) ) {
			return;
		}
		$this->write(
			$order,
			array_merge(
				$this->store->provenance_from_order( $order ),
				array(
					'type' => 'void',
					'order_id' => $order->get_id(),
					'payment_id' => $previous_row['id'],
					'corrects_record_id' => $this->store->find_sale( $order->get_id() )['id'] ?? null,
					'device_time' => null,
					'device_tz' => null,
					'payload' => array(
						'row' => self::tender_rows( array( $previous_row ) )[0],
						'voided_row' => self::tender_rows( array( $applied ) )[0],
						'reason' => $reason,
						'actor_id' => get_current_user_id(),
					),
				)
			)
		);
	}

	/**
	 * Tender rows as a fiscal payload keeps them: without the server's command maps, which are
	 * idempotency bookkeeping (ADR 0040 rule 5), not facts of the sale.
	 *
	 * @param array $rows Ledger rows.
	 */
	private static function tender_rows( array $rows ): array {
		return array_map(
			static function ( array $row ): array {
				unset( $row['commands'] );
				return $row;
			},
			$rows
		);
	}

	/**
	 * A cancelled unpaid cart has no fiscal sale to cancel.
	 *
	 * @param int      $order_id Order ID.
	 * @param WC_Order $order Order.
	 */
	public function handle_cancellation( int $order_id, WC_Order $order ): void {
		if ( ! $this->is_register_sale( $order ) ) {
			return;
		}
		// The cancellation names the completion it cancels: the latest one, or for an order
		// completed before the history existed, its legacy sale (named by its row's digest).
		$latest = Completion_History::of( $order )->latest();
		$sale   = is_array( $latest ) ? $this->store->find_sale( $order_id, (string) $latest['id'] ) : $this->store->find_sale( $order_id );
		if ( ! $sale ) {
			return;
		}
		$completion_id = is_array( $latest ) ? strtolower( (string) $latest['id'] ) : Fiscal_Record_Store::digest_source_id( 'sale:' . $sale['id'] );
		$this->write(
			$order,
			array_merge(
				$this->store->provenance_from_order( $order ),
				array(
					'type' => 'cancellation',
					'order_id' => $order_id,
					'source_id' => $completion_id,
					'corrects_record_id' => $sale['id'],
					'payload' => array(
						'sale' => array(
							'record_id' => $sale['id'],
							'number' => $sale['number'],
							'immutable_id' => $sale['payload']['fiscal']['immutable_id'] ?? null,
							'checksum' => $sale['checksum'],
						),
						'actor_id' => get_current_user_id(),
						'cancelled_at_gmt' => current_time( 'mysql', true ),
					),
				)
			)
		);
	}

	/**
	 * Capture refunds from every lane, including wp-admin.
	 *
	 * The refund record is written first and never waits on a close; its late check runs under the
	 * close's locks and is retried through REFUND_RETRY_HOOK while a close holds the register.
	 *
	 * @param int $order_id  Parent order ID.
	 * @param int $refund_id Refund ID.
	 * @param int $attempt   Late check attempt, counted by the retry hook.
	 */
	public function handle_refund( int $order_id, int $refund_id, int $attempt = 1 ): void {
		$order = wc_get_order( $order_id );
		$refund = wc_get_order( $refund_id );
		if ( ! $order instanceof WC_Order || ! $this->is_register_sale( $order ) || ! $refund instanceof WC_Order_Refund ) {
			return;
		}
		try {
			$sale       = $this->sale_for_refund( $order );
			$provenance = $this->refund_provenance( $order, $refund );
			$this->write(
				$order,
				array_merge(
					$provenance,
					array(
						'type' => 'refund',
						'order_id' => $order_id,
						'refund_id' => $refund_id,
						'corrects_record_id' => $sale['id'] ?? null,
						'device_time' => null,
						'device_tz' => null,
						'cashier_id' => (int) $refund->get_refunded_by(),
						'payload' => static function ( int $number ) use ( $order, $refund, $sale, $provenance ): array {
							return ( new Receipt_Data_Builder() )->build_refund_document( $order, $refund, $number, $sale['payload']['fiscal']['immutable_id'] ?? null, $provenance );
						},
					)
				)
			);
			$locked = $this->under_close_locks(
				$order_id,
				(string) $provenance['session_id'],
				function () use ( $order, $refund_id, $provenance ): void {
					// The close stamps `_wcpos_closure` on the refund: read it now, not as loaded before the lock.
					$fresh = wc_get_order( $refund_id );
					if ( ! $fresh instanceof WC_Order_Refund ) {
						return;
					}
					Order_Meta_Store::reread_meta( $fresh );
					$closure = $provenance['session_id'] ? ( new Closure_Store() )->for_session( $provenance['session_id'] ) : null;
					$record  = $this->store->find_refund( $order->get_id(), $refund_id );
					// A refund the closure counted (or a replay of one) is not late.
					if ( $closure && $record && ! Session_Figures::counted( $fresh->get_meta( '_wcpos_closure', true ), $closure ) ) {
						$this->record_late_arrival( $order, $fresh, $provenance, $record, $closure );
					}
				}
			);
			if ( ! $locked ) {
				$this->fail_quietly( 'late_refund', $order, $refund, new \RuntimeException( 'Refund late check could not take the order and register locks.' ) );
				if ( $attempt >= self::LATE_RETRY_MAX_ATTEMPTS || true !== wp_schedule_single_event( time() + self::LATE_RETRY_DELAY_SECONDS, self::REFUND_RETRY_HOOK, array( $order_id, $refund_id, $attempt + 1 ) ) ) {
					$this->log_retry_dropped( $order_id, $refund_id, $attempt );
				}
			}
		} catch ( \Throwable $error ) {
			// The refund is durable; fiscal bookkeeping must not fail its request, only signal.
			$this->fail_quietly( 'refund', $order, $refund, $error );
		}
	}

	/**
	 * A sale at a register: a POS order, or any order the server completed at one (an online order
	 * finished at the counter is a sale at that register).
	 *
	 * @param WC_Order $order Order.
	 */
	private function is_register_sale( WC_Order $order ): bool {
		return wcpos_is_pos_order( $order ) || ! Completion_History::of( $order )->is_empty();
	}

	/**
	 * The sale record a refund corrects: the latest completion's own record, or none while it is
	 * missing (never completion n−1's, and never rebuilt from the order the refund just changed). An
	 * order without a history (completed before it existed) keeps its latest sale. A parked sale
	 * document is drained first (under the order lock; skipped while another request holds it), so a
	 * refund written after a failed sale insert names the recovered sale; Fiscal_Record_Store::record()
	 * is idempotent by source_id under the sequence lock, so a recovery racing a money command inserts once.
	 *
	 * @param WC_Order $order Parent order.
	 */
	private function sale_for_refund( WC_Order $order ): ?array {
		$this->recover( $order );
		$latest = Completion_History::of( $order )->latest();
		if ( ! is_array( $latest ) ) {
			return $this->store->find_sale( $order->get_id() );
		}
		return $this->store->find_sale( $order->get_id(), (string) $latest['id'] );
	}

	/**
	 * The store fields of a sale document: the parked columns, and a payload that stamps the minted
	 * number into the completion-time snapshot and runs the enrich filter.
	 *
	 * @param WC_Order $order    Order.
	 * @param array    $document Built (or parked) document.
	 */
	private static function fields_of( WC_Order $order, array $document ): array {
		$fields            = array_intersect_key( $document, array_flip( array( 'type', 'order_id', 'source_id', 'corrects_record_id', 'register_id', 'session_id', 'device_time', 'device_tz', 'store_id', 'cashier_id' ) ) );
		$order_id          = $order->get_id();
		$snapshot          = (array) ( $document['snapshot'] ?? array() );
		$n                 = (int) ( $document['n'] ?? 0 );
		$supersedes        = $document['supersedes'] ?? null;
		$adjustment        = $document['adjustment'] ?? null;
		$fields['payload'] = static function ( int $number ) use ( $order_id, $snapshot, $n, $supersedes, $adjustment ): array {
			$snapshot['fiscal']['sequence'] = $number;
			$snapshot['fiscal']['receipt_number'] = (string) $number;
			$snapshot['fiscal']['immutable_id'] = $order_id . ':' . $number;
			$snapshot['fiscal']['completion'] = $n;
			$snapshot['fiscal']['supersedes'] = $supersedes;
			$snapshot['fiscal']['adjustment'] = $adjustment;
			/**
			 * Enrich the numbered, label-free document before storage.
			 *
			 * Runs under wcpos_fiscal_sequence_lock (five-second wait,
			 * shared by all record types): local computation only, no
			 * network I/O. Submit asynchronously after the row exists.
			 *
			 * @param array $snapshot Fiscal document.
			 * @param int   $order_id Order ID.
			 */
			$enriched = apply_filters( 'wcpos_fiscal_snapshot_enrich', $snapshot, $order_id );
			$enriched = apply_filters_deprecated( 'woocommerce_pos_fiscal_snapshot_enrich', array( $enriched, $order_id ), '2.0.0', 'wcpos_fiscal_snapshot_enrich' );
			return is_array( $enriched ) ? $enriched : $snapshot;
		};
		return $fields;
	}

	/**
	 * The order's parked sale documents and corrections.
	 *
	 * @param WC_Order $order Order.
	 */
	private static function parked( WC_Order $order ): array {
		$raw     = $order->get_meta( self::PENDING_META_KEY, true );
		$decoded = is_string( $raw ) ? json_decode( $raw, true ) : $raw;
		return is_array( $decoded ) ? $decoded : array();
	}

	/**
	 * Only sale documents can be inserted by recover().
	 *
	 * @param WC_Order $order Order.
	 */
	private static function parked_sales( WC_Order $order ): array {
		return array_filter(
			self::parked( $order ),
			static fn( $key ) => 0 !== strpos( (string) $key, self::CORRECTION_PARK_PREFIX )
				&& 0 !== strpos( (string) $key, self::LATE_SALE_PARK_PREFIX ),
			ARRAY_FILTER_USE_KEY
		);
	}

	/**
	 * Park a sale document or a correction for recovery.
	 *
	 * @param WC_Order $order         Order.
	 * @param string   $completion_id Completion id or prefixed correction key.
	 * @param array    $document      The built document.
	 */
	private static function park( WC_Order $order, string $completion_id, array $document ): void {
		$parked                                 = self::parked( $order );
		$parked[ strtolower( $completion_id ) ] = $document;
		$order->update_meta_data( self::PENDING_META_KEY, wp_json_encode( $parked ) );
		Ledger::save_meta( $order );
	}

	/**
	 * Stamp a parked document's failed recovery attempt as its first key, and its document first in the map.
	 *
	 * @param WC_Order $order         Order.
	 * @param string   $completion_id Completion id or prefixed correction key.
	 */
	private static function attempted( WC_Order $order, string $completion_id ): void {
		$parked = self::parked( $order );
		if ( ! isset( $parked[ $completion_id ] ) ) {
			return;
		}
		$document = array( self::ATTEMPTED_AT => gmdate( 'c' ) ) + array_diff_key( (array) $parked[ $completion_id ], array( self::ATTEMPTED_AT => true ) );
		unset( $parked[ $completion_id ] );
		$order->update_meta_data( self::PENDING_META_KEY, wp_json_encode( array( $completion_id => $document ) + $parked ) );
		Ledger::save_meta( $order );
	}

	/**
	 * Drop an entry when there is nothing left to recover.
	 *
	 * @param WC_Order $order         Order.
	 * @param string   $completion_id Completion id or prefixed correction key.
	 */
	private static function unpark( WC_Order $order, string $completion_id ): void {
		$parked = self::parked( $order );
		unset( $parked[ $completion_id ] );
		if ( $parked ) {
			$order->update_meta_data( self::PENDING_META_KEY, wp_json_encode( $parked ) );
		} else {
			$order->delete_meta_data( self::PENDING_META_KEY );
		}
		Ledger::save_meta( $order );
	}

	/** Log a lost correction and fire the recovery signal without failing the caller.
	 *
	 * @param string          $type Record type.
	 * @param WC_Order        $order Parent order.
	 * @param WC_Order_Refund $refund Refund object.
	 * @param \Throwable      $error What went wrong.
	 */
	private function fail_quietly( string $type, WC_Order $order, WC_Order_Refund $refund, \Throwable $error ): void {
		Logger::log( 'Fiscal ' . $type . ' record failed: ' . $error->getMessage() );
		do_action( 'wcpos_fiscal_record_failed', $type, $order, array( 'refund_id' => $refund->get_id() ) );
		do_action_deprecated( 'woocommerce_pos_fiscal_record_failed', array( $type, $order, array( 'refund_id' => $refund->get_id() ) ), '2.0.0', 'wcpos_fiscal_record_failed' );
	}

	/** Provenance for a refund's records: the refund's own stamp and its session's store.
	 *
	 * @param WC_Order        $order Parent order.
	 * @param WC_Order_Refund $refund Refund object.
	 * @throws \RuntimeException When the session row cannot be read.
	 */
	private function refund_provenance( WC_Order $order, WC_Order_Refund $refund ): array {
		$provenance = $this->store->provenance_from_order( $order );
		foreach ( array(
			'register_id' => '_wcpos_register',
			'session_id' => '_wcpos_session',
		) as $key => $meta ) {
			$value = $refund->get_meta( $meta, true );
			$provenance[ $key ] = Pos_Uuid::is_uuid( $value ) ? strtolower( $value ) : null;
		}
		global $wpdb;
		$session = $provenance['session_id'] ? ( new Register_Session_Store() )->get( $provenance['session_id'] ) : null;
		if ( '' !== $wpdb->last_error ) {
			// A failed read must not freeze the sale's store onto the refund's record.
			throw new \RuntimeException( 'Refund session read failed.' );
		}
		$provenance['store_id'] = $session['store_id'] ?? $provenance['store_id'];
		return $provenance;
	}

	/** Write the late-arrival correction for a refund received after its closure.
	 *
	 * @param WC_Order        $order Parent order.
	 * @param WC_Order_Refund $refund Refund object.
	 * @param array           $provenance Refund provenance.
	 * @param array           $record The refund record.
	 * @param array           $closure The closure it arrived after.
	 */
	private function record_late_arrival( WC_Order $order, WC_Order_Refund $refund, array $provenance, array $record, array $closure ): void {
		$order_id = $order->get_id();
		$refund_id = $refund->get_id();
		$rows = Session_Figures::refund_tender_rows( $refund );
		$delta = Session_Figures::tender_totals( $rows );
		$this->write(
			$order,
			array_merge(
				$provenance,
				array(
					'type' => 'late_refund',
					'source_id' => 'refund:' . $refund_id,
					'order_id' => $order_id,
					'refund_id' => $refund_id,
					'closure_id' => $closure['id'],
					'corrects_record_id' => $record['id'],
					'cashier_id' => (int) $refund->get_refunded_by(),
					'device_time' => null,
					'device_tz' => null,
					'payload' => array(
						'reason' => (string) $refund->get_reason(),
						'amount' => Closure_Store::sum( array( (string) $refund->get_amount() ) ),
						'tender_rows' => $rows,
						'expected_delta' => $delta,
						'variance_delta' => ( new Closure_Store() )->variance( array_fill_keys( array_keys( $closure['counted'] ), '0' ), $delta ),
					),
				)
			)
		);
	}

	/** Record a post-closure shift from a refund's unallocated remainder tender to a payment tender.
	 *
	 * @param WC_Order        $order Parent order.
	 * @param array           $row Allocated payment row.
	 * @param WC_Order_Refund $refund Refund object.
	 * @param string          $amount Normalized allocation amount.
	 * @param int             $attempt Attempt, counted by the retry hook.
	 */
	public function handle_allocation( WC_Order $order, array $row, WC_Order_Refund $refund, string $amount, int $attempt = 1 ): void {
		try {
			$succeeded = false;
			foreach ( $row['refunds'] ?? array() as $allocation ) {
				if ( (int) $allocation['id'] === $refund->get_id() && 'succeeded' === ( $allocation['status'] ?? null ) ) {
					$succeeded = true;
				}
			}
			$session_id = $refund->get_meta( '_wcpos_session', true );
			// A pending allocation has moved no money yet; the remainder's own tender to itself is no shift at all; no session, no closure.
			if ( ! $succeeded || Session_Figures::tender_key( $row ) === Session_Figures::tender_key( $this->remainder_tender( $order, $refund ) ) || ! Pos_Uuid::is_uuid( $session_id ) ) {
				return;
			}
			$session_id = strtolower( $session_id );
			$locked     = $this->under_close_locks(
				$order->get_id(),
				$session_id,
				function () use ( $order, $row, $refund, $amount, $session_id ): void {
					// The close stamps `_wcpos_closure` on the refund: read it now, not as loaded before the lock.
					$fresh = wc_get_order( $refund->get_id() );
					if ( $fresh instanceof WC_Order_Refund ) {
						Order_Meta_Store::reread_meta( $fresh );
						$this->record_reallocation( $order, $row, $fresh, $amount, $session_id );
					}
				}
			);
			if ( ! $locked ) {
				$this->fail_quietly( 'late_refund', $order, $refund, new \RuntimeException( 'Reallocation could not take the order and register locks.' ) );
				if ( $attempt >= self::LATE_RETRY_MAX_ATTEMPTS || true !== wp_schedule_single_event( time() + self::LATE_RETRY_DELAY_SECONDS, self::ALLOCATION_RETRY_HOOK, array( $order->get_id(), (string) $row['id'], $refund->get_id(), $amount, $attempt + 1 ) ) ) {
					$this->log_retry_dropped( $order->get_id(), $refund->get_id(), $attempt );
				}
			}
		} catch ( \Throwable $error ) {
			// The allocation is already saved; fiscal bookkeeping must not fail the request.
			$this->fail_quietly( 'late_refund', $order, $refund, $error );
		}
	}

	/**
	 * The allocation retry hook: reload what handle_allocation() needs and run it again. The
	 * reallocation's source id is a digest of the allocation, so a replay writes nothing twice.
	 *
	 * @param int    $order_id   Parent order ID.
	 * @param string $payment_id Allocated payment row id.
	 * @param int    $refund_id  Refund ID.
	 * @param string $amount     Normalized allocation amount.
	 * @param int    $attempt    Attempt.
	 */
	public function retry_allocation( int $order_id, string $payment_id, int $refund_id, string $amount, int $attempt ): void {
		$order  = wc_get_order( $order_id );
		$refund = wc_get_order( $refund_id );
		$row    = $order instanceof WC_Order ? Ledger::instance()->find( $order, $payment_id ) : null;
		if ( ! $order instanceof WC_Order || ! $refund instanceof WC_Order_Refund || ! is_array( $row ) ) {
			Logger::log( sprintf( 'Fiscal reallocation retry for refund #%d on order #%d dropped: the order, the refund or payment %s is gone.', $refund_id, $order_id, $payment_id ) );
			return;
		}
		$this->handle_allocation( $order, $row, $refund, $amount, $attempt );
	}

	/**
	 * Log a late check a close's register lock turned away that will not be retried:
	 * the attempt cap is reached or the retry could not be scheduled.
	 *
	 * @param int $order_id  Parent order ID.
	 * @param int $refund_id Refund ID.
	 * @param int $attempt   The attempt that failed.
	 */
	private function log_retry_dropped( int $order_id, int $refund_id, int $attempt ): void {
		Logger::log( sprintf( 'Fiscal late check for refund #%d on order #%d not retried after attempt %d: its register stayed held, or the retry could not be scheduled.', $refund_id, $order_id, $attempt ) );
	}

	/**
	 * Record a tender correction (#3647) its session's closure did not count: the money moved between tenders.
	 *
	 * @param WC_Order $order    Order.
	 * @param array    $original The corrected row.
	 * @param array    $minus    R-, the row's money out of its method.
	 * @param array    $plus     R+, the same money on the target method.
	 * @param int      $attempt  Attempt, counted by the retry hook.
	 */
	public function handle_correction( WC_Order $order, array $original, array $minus, array $plus, int $attempt = 1 ): void {
		try {
			$session_id = strtolower( (string) ( $plus['session_id'] ?? '' ) );
			if ( ! Pos_Uuid::is_uuid( $session_id ) ) {
				return;
			}
			// Null: the locks were held elsewhere. False: the insert was refused, and write() noted it.
			$written = $this->correct_under_locks( $order, $minus, $plus, $session_id );
			if ( null === $written ) {
				Logger::log( sprintf( 'Fiscal late_sale for payment correction %s on order #%d could not take the order and register locks.', $plus['id'], $order->get_id() ) );
			}
			// A refused insert retries like a held lock; after the last attempt the parked entry is the sweep's.
			if ( ! $written ) {
				if ( $attempt >= self::LATE_RETRY_MAX_ATTEMPTS || true !== wp_schedule_single_event( time() + self::LATE_RETRY_DELAY_SECONDS, self::CORRECTION_RETRY_HOOK, array( $order->get_id(), (string) $plus['id'], $attempt + 1 ) ) ) {
					Logger::log( sprintf( 'Fiscal late check for payment correction %s on order #%d not retried after attempt %d: its register stayed held, or the retry could not be scheduled.', $plus['id'], $order->get_id(), $attempt ) );
					$context = array( 'source_id' => Fiscal_Record_Store::digest_source_id( 'tender_correction:' . $plus['id'] ) );
					if ( $this->store->find_by_source( 'late_sale', $context['source_id'] ) ) {
						Logger::log( sprintf( 'Fiscal late_sale for payment correction %s on order #%d was already written by the sweep.', $plus['id'], $order->get_id() ) );
						return;
					}
					if ( null === $written ) {
						// Only the sweep retries it now (the parked entry selects the order): tell a human once.
						$order->add_order_note( __( 'POS fiscal tender correction record could not be written; it will need recovery.', 'woocommerce-pos' ) );
						do_action( 'wcpos_fiscal_record_failed', 'late_sale', $order, $context );
						do_action_deprecated( 'woocommerce_pos_fiscal_record_failed', array( 'late_sale', $order, $context ), '2.0.0', 'wcpos_fiscal_record_failed' );
					}
					$fresh = wc_get_order( $order->get_id() );
					if ( $fresh instanceof WC_Order ) {
						Order_Meta_Store::reread_meta( $fresh );
					}
					if ( ! $fresh instanceof WC_Order || ! isset( self::parked( $fresh )[ strtolower( self::CORRECTION_PARK_PREFIX . $plus['id'] ) ] ) ) {
						Logger::log( sprintf( 'Fiscal late_sale for payment correction %s on order #%d could not be parked: the sweep will not find it.', $plus['id'], $order->get_id() ) );
					}
				}
			}
		} catch ( \Throwable $error ) {
			// The correction is already saved; fiscal bookkeeping must not fail the request.
			Logger::log( sprintf( 'Fiscal late_sale for payment correction %s on order #%d failed: %s', $plus['id'] ?? '', $order->get_id(), $error->getMessage() ) );
		}
	}

	/**
	 * The correction retry hook: reload the rows handle_correction() needs and run it again. The
	 * record's source id is a digest of R+'s id, so a replay writes nothing twice.
	 *
	 * @param int    $order_id Order ID.
	 * @param string $plus_id  R+'s id.
	 * @param int    $attempt  This attempt.
	 */
	public function retry_correction( int $order_id, string $plus_id, int $attempt ): void {
		$order = wc_get_order( $order_id );
		$rows  = $order instanceof WC_Order ? self::correction_rows( $order, $plus_id ) : null;
		if ( ! $rows ) {
			Logger::log( sprintf( 'Fiscal correction retry for payment %s on order #%d found no correction to record.', $plus_id, $order_id ) );
			return;
		}
		$this->handle_correction( $order, $rows[0], $rows[1], $rows[2], $attempt );
	}

	/**
	 * A correction as the ledger holds it now: the corrected row, R- and R+; null without R-.
	 *
	 * @param WC_Order $order   Order.
	 * @param string   $plus_id R+'s id.
	 */
	private static function correction_rows( WC_Order $order, string $plus_id ): ?array {
		$plus     = Ledger::instance()->find( $order, $plus_id );
		$original = $plus ? Ledger::instance()->find( $order, (string) ( $plus['corrects'] ?? '' ) ) : null;
		$minus    = null;
		foreach ( $original ? Ledger::instance()->read( $order ) : array() as $row ) {
			if ( 'captured' === ( $row['status'] ?? null ) && ( $row['reverses'] ?? null ) === $plus['corrects'] ) {
				$minus = $row;
			}
		}
		return $minus ? array( (array) $original, $minus, (array) $plus ) : null;
	}

	/**
	 * Run record_correction() under the close's locks; park R+ for the sweep when it could not run, threw
	 * or its write failed, unpark it once it ran: written, counted or carried already, or its session open.
	 *
	 * @param WC_Order $order      Order.
	 * @param array    $minus      R-.
	 * @param array    $plus       R+.
	 * @param string   $session_id Lowercase session id.
	 * @param bool     $notify     Whether a failed write notes the order; see write().
	 * @return bool|null Null when the locks were held elsewhere; else record_correction()'s answer.
	 */
	private function correct_under_locks( WC_Order $order, array $minus, array $plus, string $session_id, bool $notify = true ): ?bool {
		$done = false;
		$work = function () use ( $order, $minus, $plus, $session_id, $notify, &$done ): void {
			$done = $this->record_correction( $order, $minus, $plus, $session_id, $notify );
		};
		try {
			$locked = $this->under_close_locks( $order->get_id(), $session_id, $work );
		} finally {
			$key      = strtolower( self::CORRECTION_PARK_PREFIX . $plus['id'] );
			$document = $done ? null : array(
				'kind'       => 'tender_correction',
				'plus_id'    => (string) $plus['id'],
				'session_id' => $session_id,
			);
			$this->update_parked_entry( $order->get_id(), $key, $document );
		}
		return $locked ? $done : null;
	}

	/**
	 * Park a correction, stamp its next failed attempt or remove its entry on a fresh read under the order lock.
	 *
	 * @param int        $order_id Order ID.
	 * @param string     $key      Prefixed map key.
	 * @param array|null $document Entry to park, or null to unpark.
	 * @return bool False when the order is held elsewhere or unavailable.
	 */
	private function update_parked_entry( int $order_id, string $key, ?array $document ): bool {
		if ( ! Order_Lock::instance()->acquire( $order_id, 0 ) ) {
			return false;
		}
		try {
			$fresh = wc_get_order( $order_id );
			if ( ! $fresh instanceof WC_Order ) {
				return false;
			}
			Order_Meta_Store::reread_meta( $fresh );
			$parked = isset( self::parked( $fresh )[ $key ] );
			if ( null !== $document ) {
				$parked ? self::attempted( $fresh, $key ) : self::park( $fresh, $key, $document );
			} elseif ( $parked ) {
				self::unpark( $fresh, $key );
			}
			return true;
		} finally {
			Order_Lock::instance()->release( $order_id );
		}
	}

	/** A repeated close repairs what an interrupted request missed. Never throws. Call with no register lock or open transaction.
	 *
	 * @param array $closure Stored closure.
	 * @return void
	 */
	public function correct_unlisted_sales( array $closure ): void {
		$listed = $closure['breakdowns']['counted_sales'] ?? null;
		if ( ! is_array( $listed ) || array_values( $listed ) !== $listed ) {
			return;
		}
		try {
			$left = self::UNLISTED_SALES_PER_CLOSE;
			foreach ( ( new Register_Session_Store() )->member_ids( $closure['session_id'] ) as $session_id ) {
				$args             = array( 'session_id' => $session_id );
				$args['type']     = 'sale';
				$args['per_page'] = Fiscal_Record_Store::MAX_PER_PAGE;
				$args['page']     = 1;
				do {
					$sales = $this->store->list( $args );
					foreach ( $sales as $sale ) {
						$left = $this->correct_unlisted_sale( $closure, $sale, $left );
						Order_Meta_Store::forget( (int) $sale['order_id'] );
					}
					++$args['page'];
				} while ( isset( $sales[ Fiscal_Record_Store::MAX_PER_PAGE - 1 ] ) );
			}
		} catch ( \Throwable $error ) {
			Logger::log( sprintf( 'Fiscal sale check for closure %s failed: %s', $closure['id'], $error->getMessage() ) );
		}
	}

	/** Correct one recorded sale or park it for the sweep.
	 *
	 * @param array $closure Stored closure.
	 * @param array $sale    Sale record.
	 * @param int   $left    Corrections this request may still write.
	 * @return int Remaining corrections, zero to park all later ones.
	 */
	private function correct_unlisted_sale( array $closure, array $sale, int $left ): int {
		try {
			if ( null === $sale['source_id'] || null !== $this->store->find_by_source( 'late_sale', Fiscal_Record_Store::digest_source_id( 'late_sale:' . $sale['id'] ) ) ) {
				return $left;
			}
			$order      = Order_Meta_Store::fresh( (int) $sale['order_id'] );
			$completion = $order instanceof WC_Order ? Completion_History::of( $order )->by_id( $sale['source_id'] ) : null;
			if ( null === $completion ) {
				return $left;
			}
			$owed = $this->owed_sale_facts( $order, $completion, $sale, $closure );
			if ( null === $owed ) {
				return $left;
			}
			if ( false !== $owed && $left > 0 ) {
				// Stop on a busy lock, refusal or exception so lock waits never add up.
				$remaining = $left;
				$left      = 0;
				$started   = false;
				$sessions  = $this->sale_sessions( $order, $completion );
				$work      = function () use ( $order, $completion, $sale, $sessions, $remaining, &$started, &$left ): void {
					$started = true;
					// The order may have reopened and completed again before we took the lock.
					Order_Meta_Store::reread_meta( $order );
					if ( $this->write_late_sales( $order, $completion, $sale, $sessions, false ) ) {
						$left = $remaining - 1;
					}
				};
				$this->under_close_locks( $order->get_id(), $sessions, $work );
				if ( $started ) {
					return $left;
				}
			}
			$key                       = strtolower( self::LATE_SALE_PARK_PREFIX . $completion['id'] );
			$document                  = array( 'kind' => 'late_sale' );
			$document['completion_id'] = $completion['id'];
			if ( ! isset( self::parked( $order )[ $key ] ) && ! $this->update_parked_entry( $order->get_id(), $key, $document ) ) {
				Logger::log( sprintf( 'Could not park completion %s on order #%d. Only a repeated close will write its correction.', $completion['id'], $order->get_id() ) );
			}
		} catch ( \Throwable $error ) {
			Logger::log( sprintf( 'Fiscal correction for sale #%d on order #%d failed: %s', $sale['id'], $sale['order_id'], $error->getMessage() ) );
		}
		return $left;
	}

	/**
	 * Retry the corrections owed by recorded sales, even after a reopen.
	 *
	 * @param WC_Order $order Order held by the sweep.
	 */
	private function recover_late_sales( WC_Order $order ): void {
		$order_id = $order->get_id();
		$fresh    = wc_get_order( $order_id );
		if ( ! $fresh instanceof WC_Order ) {
			return;
		}
		Order_Meta_Store::reread_meta( $fresh );
		foreach ( self::parked( $fresh ) as $key => $document ) {
			if ( 0 !== strpos( (string) $key, self::LATE_SALE_PARK_PREFIX ) ) {
				continue;
			}
			$started = false;
			try {
				try {
					$completion_id = $document['completion_id'];
					$completion    = Completion_History::of( $fresh )->by_id( $completion_id );
					if ( null === $completion ) {
						Logger::log( sprintf( 'Fiscal late_sale recovery on order #%d found no completion %s.', $order_id, $completion_id ) );
						$document = null;
						continue;
					}
					$sale = $this->store->find_sale( $order_id, $completion_id );
					if ( null === $sale ) {
						continue;
					}
					$sessions = $this->sale_sessions( $fresh, $completion );
					$locked   = $this->under_close_locks(
						$order_id,
						$sessions,
						function () use ( $fresh, $completion, $sale, $sessions, &$started ): void {
							$started = true;
							$this->write_late_sales( $fresh, $completion, $sale, $sessions, false );
						}
					);
					if ( ! $locked ) {
						Logger::log( sprintf( 'Fiscal late_sale recovery for completion %s on order #%d could not take the order and register locks.', $completion_id, $order_id ) );
					}
				} finally {
					// Once started, write_late_sales() handles the entry even when a session throws.
					if ( ! $started ) {
						$this->update_parked_entry( $order_id, $key, $document );
					}
				}
			} catch ( \Throwable $error ) {
				Logger::log( sprintf( 'Fiscal late_sale recovery for %s on order #%d failed: %s', $key, $order_id, $error->getMessage() ) );
			}
		}
	}

	/**
	 * The sweep's tender corrections (#2686): each parked one and each captured R+ gets its late_sale when
	 * owed and missing, by handle_correction()'s locked path and source id. No note: the sweep repeats.
	 *
	 * @param WC_Order $order Order.
	 */
	private function recover_corrections( WC_Order $order ): void {
		$fresh = wc_get_order( $order->get_id() );
		if ( ! $fresh instanceof WC_Order ) {
			return;
		}
		Order_Meta_Store::reread_meta( $fresh );
		$ids = array_column( array_diff_key( self::parked( $fresh ), self::parked_sales( $fresh ) ), 'plus_id' );
		foreach ( Ledger::instance()->read( $fresh ) as $row ) {
			$ids[] = 'captured' === ( $row['status'] ?? null ) && ! empty( $row['corrects'] ) ? (string) $row['id'] : null;
		}
		foreach ( array_filter( array_unique( $ids ) ) as $plus_id ) {
			try {
				// False: recorded already. Null: R- is gone, and nothing is owed.
				$rows = $this->store->find_by_source( 'late_sale', Fiscal_Record_Store::digest_source_id( 'tender_correction:' . $plus_id ) ) ? false : self::correction_rows( $fresh, $plus_id );
				if ( null === $rows ) {
					Logger::log( sprintf( 'Fiscal correction recovery for payment %s on order #%d found no correction to record.', $plus_id, $fresh->get_id() ) );
				}
				if ( is_array( $rows ) ) {
					$this->correct_under_locks( $fresh, $rows[1], $rows[2], strtolower( (string) ( $rows[2]['session_id'] ?? '' ) ), false );
				} else {
					$this->update_parked_entry( $fresh->get_id(), strtolower( self::CORRECTION_PARK_PREFIX . $plus_id ), null );
				}
			} catch ( \Throwable $error ) {
				// One failing correction must not starve the rest; correct_under_locks() kept it parked.
				Logger::log( sprintf( 'Fiscal correction recovery for payment %s on order #%d failed: %s', $plus_id, $fresh->get_id(), $error->getMessage() ) );
			}
		}
	}

	/** The write behind handle_correction(), under the close's locks.
	 *
	 * @param WC_Order $order      Order.
	 * @param array    $minus      R-.
	 * @param array    $plus       R+.
	 * @param string   $session_id Lowercase session id.
	 * @param bool     $notify     Whether a failed write notes the order; see write().
	 * @return bool False only when the insert failed; true when written or when nothing is owed.
	 */
	private function record_correction( WC_Order $order, array $minus, array $plus, string $session_id, bool $notify = true ): bool {
		$closure = ( new Closure_Store() )->for_session( $session_id );
		if ( null === $closure ) {
			return true; // The session is open: its close counts both legs as corrections.
		}
		$source_id = Fiscal_Record_Store::digest_source_id( 'tender_correction:' . $plus['id'] );
		$ids       = array( $minus['id'], $plus['id'] );
		// A later completion's late_sale may already carry both legs (this check was deferred meanwhile).
		$carried = $this->carried_leg_ids( $order->get_id(), $source_id );
		$rows    = array_values( array_filter( Session_Figures::late_legs( $order, $closure ), static fn( $leg ) => in_array( $leg['id'] ?? null, $ids, true ) && ! in_array( $leg['id'] ?? null, $carried, true ) ) );
		if ( count( $rows ) < 2 ) {
			return true; // The closure counted them, or another late_sale carries them.
		}
		$delta      = Session_Figures::tender_totals( $rows );
		$provenance = $this->store->provenance_from_order( $order );
		return $this->write(
			$order,
			array_merge(
				$provenance,
				array(
					'type' => 'late_sale',
					'order_id' => $order->get_id(),
					'source_id' => $source_id,
					'closure_id' => $closure['id'],
					'corrects_record_id' => $this->store->find_sale( $order->get_id() )['id'] ?? null,
					'register_id' => $plus['register_id'] ?? $provenance['register_id'],
					'session_id' => $session_id,
					'cashier_id' => (int) $plus['cashier_id'],
					'device_time' => null,
					'device_tz' => null,
					'payload' => array(
						'kind' => 'tender_correction',
						'tender_rows' => self::tender_rows( $rows ),
						'expected_delta' => $delta,
						'variance_delta' => ( new Closure_Store() )->variance( array_fill_keys( array_keys( $closure['counted'] ), '0' ), $delta ),
					),
				)
			),
			$notify
		);
	}

	/** The write behind handle_allocation(), under the close's locks: a succeeded allocation the closure did not count, on a tender other than the remainder's, shifts the figures.
	 *
	 * @param WC_Order        $order Parent order.
	 * @param array           $row Allocated payment row.
	 * @param WC_Order_Refund $refund Refund object, read under the locks.
	 * @param string          $amount Normalized allocation amount.
	 * @param string          $session_id The refund's session, lowercased.
	 */
	private function record_reallocation( WC_Order $order, array $row, WC_Order_Refund $refund, string $amount, string $session_id ): void {
		$closure = ( new Closure_Store() )->for_session( $session_id );
		if ( ! $this->is_register_sale( $order ) || ! $closure ) {
			return;
		}
		$record = $this->store->find_refund( $order->get_id(), $refund->get_id() );
		if ( ! $record ) {
			// The refund record never landed: the refund observer is idempotent, so run it again
			// (it also writes the late arrival for an uncounted refund) before deciding anything.
			$this->handle_refund( $order->get_id(), $refund->get_id() );
			$record = $this->store->find_refund( $order->get_id(), $refund->get_id() );
			if ( ! $record ) {
				return;
			}
		}
		$provenance = $this->refund_provenance( $order, $refund );
		// A refund the closure did not count is a late arrival whose record projects the live
		// allocations: recover that record if its insert failed, and never write a reallocation.
		if ( ! Session_Figures::counted( $refund->get_meta( '_wcpos_closure', true ), $closure ) ) {
			if ( ! $this->store->find_by_source( 'late_refund', 'refund:' . $refund->get_id() ) ) {
				$this->record_late_arrival( $order, $refund, $provenance, $record, $closure );
			}
			return;
		}
		// The close reads live allocations, so one it counted is in the closure already, whichever ran first.
		if ( Session_Figures::allocation_counted( $refund, (string) $row['id'] ) ) {
			return;
		}
		$amount = Closure_Store::sum( array( $amount ) );
		$tender = array_intersect_key( $row, array_flip( array( 'method_id', 'kind' ) ) );
		$tender['amount'] = '-' . $amount;
		$tender['refund_id'] = $refund->get_id();
		// The counter-leg gives back the tender the close booked the unallocated remainder to.
		$counter = array_merge( $tender, $this->remainder_tender( $order, $refund ) );
		$counter['amount'] = $amount;
		$delta = Session_Figures::tender_totals( array( $tender, $counter ) );
		$provenance['type'] = 'late_refund';
		// The column is CHAR(36): a deterministic UUID-shaped digest of the allocation identity.
		$provenance['source_id'] = Fiscal_Record_Store::digest_source_id( 'refund:' . $refund->get_id() . ':' . $row['id'] );
		$provenance['order_id'] = $order->get_id();
		$provenance['refund_id'] = $refund->get_id();
		$provenance['closure_id'] = $closure['id'];
		$provenance['corrects_record_id'] = $record['id'];
		$provenance['cashier_id'] = (int) $refund->get_refunded_by();
		$provenance['device_time'] = null;
		$provenance['device_tz'] = null;
		$provenance['payload'] = array(
			'kind' => 'reallocation',
			'reason' => (string) $refund->get_reason(),
			'amount' => $amount,
			'tender_rows' => array( $tender, $counter ),
			'expected_delta' => $delta,
			'variance_delta' => ( new Closure_Store() )->variance( array_fill_keys( array_keys( $closure['counted'] ), '0' ), $delta ),
		);
		$this->write( $order, $provenance );
	}

	/** The tender the close booked a refund's unallocated remainder to (Session_Figures::remainder_tender()).
	 *
	 * @param WC_Order        $order Parent order.
	 * @param WC_Order_Refund $refund Refund object.
	 */
	private function remainder_tender( WC_Order $order, WC_Order_Refund $refund ): array {
		return Session_Figures::remainder_tender( (string) $refund->get_meta( Session_Figures::REFUND_DESTINATION_META, true ), $order->get_payment_method() );
	}
}
