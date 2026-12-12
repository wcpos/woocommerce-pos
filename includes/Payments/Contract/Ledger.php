<?php
/**
 * WCPOS order payment ledger.
 *
 * @package WCPOS\WooCommercePOS\Payments\Contract
 */

namespace WCPOS\WooCommercePOS\Payments\Contract;

\defined( 'ABSPATH' ) || die;

use WC_Order;
use WCPOS\WooCommercePOS\Logger;
use WCPOS\WooCommercePOS\Services\Order_Meta_Store;
use WCPOS\WooCommercePOS\Services\Save_Hooks;
use WCPOS\WooCommercePOS\Services\Stock_Validator;
use WCPOS\WooCommercePOS\Sync\Pos_Uuid;
use WP_Error;

/** Persists payment legs and derives WooCommerce order payment state. */
class Ledger {
	public const META_KEY = '_wcpos_payments';
	/** Row field: the store's stored refusal of a capture (code, message, at, optional detail). Server-owned. */
	public const CAPTURE_VETO_KEY = 'capture_veto';
	/** Reader-scoped values validated at mint; server-owned like capture_veto, never in provider_refs because is_unanswered() treats other refs as answers. */
	public const FIELD_VALUES_KEY = 'field_values';
	/** The tips mode (`on_reader` or `none`) the method declared when the ledger created the row; server-owned. */
	public const TIPS_DECLARED_KEY = 'tips_declared';
	public const INDEX_META_KEY = '_wcpos_payment_method';
	public const PAYMENT_ID_META_KEY = '_wcpos_payment_id';
	/**
	 * One meta row per live leg, a row the ledger still has work to do on: pending, authorized, or one whose
	 * command owes the sale's paid transition. What the sweep selects orders by: a status
	 * filter would lose a leg on an order whose status moved on (a cancel, an earlier
	 * completion), which is exactly the leg that most needs reconciling.
	 */
	public const LIVE_LEG_META_KEY = '_wcpos_payment_live';
	/**
	 * One meta row per distinct session holding a captured leg: what `Session_Figures::legs()`
	 * selects orders by, an indexed equality instead of a LIKE over every order's ledger.
	 */
	public const SESSION_META_KEY = '_wcpos_payment_session';
	/** On a Tip fee item: the row whose on-reader capture added it, so a retried capture adds none. Server-owned (rule 2). */
	public const TIP_FEE_META_KEY = '_wcpos_tip_payment_id';
	/** Bound provider-event dedupe history without growing each row indefinitely. */
	public const SEEN_EVENTS_MAX = 20;
	/**
	 * Cap on the cashier event log a server-mode handler writes to the row (the audit's
	 * ask: server truth on the row instead of five browser-side panels). Free owns
	 * persistence, so Free enforces the cap; newest entries win.
	 */
	public const EVENTS_MAX = 100;
	/** Longest reference a tender correction stores, in characters: a slip or provider id, never a note. */
	private const CORRECTION_REFERENCE_MAX = 100;
	/**
	 * Top-level keys `record()` takes from the till. Everything else on a recorded
	 * row is the server's: money and method are re-derived from the validated
	 * input, `events` and `void_requested_at` belong to a handler leg, `tip` is
	 * written only when a provider confirms an on-reader amount, and an unknown
	 * key is not harmless (`Session_Figures::tender_key()` reads `method` before
	 * `method_id`). The Payments Contract's device facts stay: when and how the
	 * till took the money, and what the device handed it.
	 *
	 * @var string[]
	 */
	private const RECORD_INPUT_KEYS = array( 'id', 'method_id', 'capture_mode', 'amount', 'currency', 'status', 'tendered', 'register_id', 'session_id', 'recorded_offline', 'transport', 'created_at_gmt', 'captured_at_gmt', 'authorized_at_gmt', 'provider_refs', 'receipt' );
	public const SCHEMA = 1;
	public const LIVE_STATUSES = array( 'pending', 'authorized', 'captured' );
	/** Only captured money pays a sale (ADR 0040 rule 1, D6): an authorization is money in motion. */
	public const COUNTING_STATUSES = array( 'captured' );
	/** Provider answers whose amount and currency are verified against the row before they are applied. */
	private const VERIFIED_STATUSES = array( 'authorized', 'captured' );
	public const STATUSES = array( 'pending', 'authorized', 'captured', 'failed', 'voided' );

	/**
	 * Order statuses the ledger still projects. Once an order has completed (or is
	 * processing / on-hold / refunded) a ledger write never pulls it back — so that is
	 * also the boundary past which a captured cash leg is refunded rather than voided.
	 */
	public const IN_PROGRESS_STATUSES = array( 'pos-open', 'pos-partial', 'pending', 'failed' );
	public const KINDS = array( 'cash', 'card', 'stored_value', 'bank_transfer', 'other' );
	/** Who opened a row: the till, a webview mint, or WooCommerce itself (a tender adopted at reopen, D5). */
	public const SOURCES = array( 'app', 'webview', 'woocommerce' );
	/** Write modes: project and maybe complete; stage only; or close (may complete zero or on-hold). */
	public const MODE_AUTO  = 'auto';
	public const MODE_HOLD  = 'hold';
	public const MODE_CLOSE = 'close';

	/**
	 * Shared instance.
	 *
	 * @var self|null
	 */
	private static $instance = null;

	/**
	 * Ledgers already logged as invalid.
	 *
	 * @var array<int, bool>
	 */
	private $logged_invalid_ledgers = array();

	/**
	 * Writes in progress, by order id; a nested write counts.
	 *
	 * @var array<int, int>
	 */
	private static $writing = array();

	/**
	 * Deferred work by order id: [ work, label ] pairs.
	 *
	 * @var array<int, array<int, array{0: callable, 1: string}>>
	 */
	private static $deferred = array();

	/**
	 * The completion job by order id: run after the order's other deferred work, once per flush.
	 *
	 * @var array<int, array{0: callable, 1: string}>
	 */
	private static $completions = array();

	/**
	 * Depth of save_meta() calls.
	 *
	 * @var int
	 */
	private static $meta_only = 0;

	/** Get the shared ledger. */
	public static function instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Read stored payment rows. An order without a ledger reads as empty, silently.
	 *
	 * @param WC_Order $order Order object.
	 */
	public function read( WC_Order $order ): array {
		$raw = $order->get_meta( self::META_KEY, true );
		// The app sends the ledger as a typed-meta object on order writes, so the value may
		// arrive already decoded (array) rather than as the JSON string this class stores.
		if ( ! is_array( $raw ) && ( ! is_string( $raw ) || '' === $raw ) ) {
			return array();
		}
		$decoded = $this->decode( $raw );
		if ( null === $decoded ) {
			$id = $order->get_id();
			if ( empty( $this->logged_invalid_ledgers[ $id ] ) ) {
				Logger::log( sprintf( 'Invalid WCPOS payment ledger on order #%d; treating as empty.', $id ) );
				$this->logged_invalid_ledgers[ $id ] = true;
			}
			return array();
		}
		return $decoded['payments'];
	}

	/** Keep server-owned row fields on every order-writing lane. */
	public static function register_hooks(): void {
		add_action( 'woocommerce_before_order_object_save', array( self::instance(), 'keep_server_fields' ), 10, 1 );
	}

	/** Decode both typed meta and the stored JSON form.
	 *
	 * @param mixed $raw Ledger value.
	 */
	private function decode( $raw ): ?array {
		$value = is_array( $raw ) ? $raw : ( is_string( $raw ) ? json_decode( $raw, true ) : null );
		return is_array( $value ) && self::SCHEMA === ( $value['schema'] ?? null ) && isset( $value['payments'] ) && is_array( $value['payments'] ) ? $value : null;
	}

	/** Read storage, not the possibly stale order object.
	 *
	 * @param int  $order_id Order id.
	 * @param bool $lock Use a current locking read, not the transaction snapshot.
	 * @return array|null Meta id and payments, or no readable ledger.
	 * @throws Ledger_Persistence_Exception On a read failure or an invalid locked ledger: retryable.
	 */
	private function stored( int $order_id, bool $lock ): ?array {
		global $wpdb;
		$store = Order_Meta_Store::schema();
		$table = $store['meta'];
		$id = $store['meta_id'];
		$owner = $store['owner'];
		$suffix = $lock ? ' FOR UPDATE' : '';
		// `meta_key` compares under a `_ci` PAD SPACE collation, so `_WCPOS_PAYMENTS` matches too: the
		// binary comparison keeps only the exact key, and the plain one keeps the index usable.
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Storage identifiers and lock clause are selected above.
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT {$id} AS meta_id, meta_value FROM {$table} WHERE {$owner} = %d AND meta_key = %s AND CAST(meta_key AS BINARY) = %s ORDER BY {$id} ASC LIMIT 1{$suffix}", $order_id, self::META_KEY, self::META_KEY ), ARRAY_A );
		if ( '' !== $wpdb->last_error ) {
			throw new Ledger_Persistence_Exception( 'Ledger storage read failed.' );
		}
		if ( ! $row ) {
			return null;
		}
		$value = $this->decode( maybe_unserialize( $row['meta_value'] ) );
		if ( null === $value ) {
			if ( $lock ) {
				throw new Ledger_Persistence_Exception( 'Ledger storage decode failed.' );
			}
			return null;
		}
		return array(
			'meta_id' => (int) $row['meta_id'],
			'payments' => $value['payments'],
		);
	}

	/** Record permanently which legs a closure counted, without changing timestamps.
	 *
	 * The caller holds Order_Lock inside its transaction until commit or rollback.
	 * A locking read avoids erasing legs written after the caller's snapshot began.
	 *
	 * @param WC_Order $order Order object.
	 * @param array    $row_ids Counted leg ids.
	 * @param string   $closure_id Closure UUID.
	 * @throws \RuntimeException On missing/conflicting legs or an unverifiable write.
	 */
	public function stamp_closure( WC_Order $order, array $row_ids, string $closure_id ): void {
		$stored = $this->stored( $order->get_id(), true );
		if ( null === $stored && $row_ids ) {
			throw new \RuntimeException( 'Closure stamp: ledger missing.' );
		}
		$wanted = array_fill_keys( array_map( 'strtolower', $row_ids ), true );
		$missing = $wanted;
		$payments = $stored['payments'] ?? array();
		$changed = false;
		foreach ( $payments as &$row ) {
			$id = strtolower( $row['id'] );
			if ( ! isset( $wanted[ $id ] ) ) {
				continue;
			}
			unset( $missing[ $id ] );
			if ( ( $row['closure_id'] ?? null ) === $closure_id ) {
				continue;
			}
			if ( ! empty( $row['closure_id'] ) ) {
				throw new \RuntimeException( 'Closure stamp: leg belongs to another closure.' );
			}
			$row['closure_id'] = $closure_id;
			$changed = true;
		}
		unset( $row );
		if ( $missing ) {
			throw new \RuntimeException( 'Closure stamp: leg missing.' );
		}
		if ( ! $changed ) {
			return;
		}
		$json = wp_json_encode(
			array(
				'schema' => self::SCHEMA,
				'payments' => array_map( array( __CLASS__, 'to_wire' ), $payments ),
			)
		);
		$order->update_meta_data( self::META_KEY, $json, $stored['meta_id'] );
		self::save_meta( $order );
		$check = $this->stored( $order->get_id(), true );
		foreach ( $check['payments'] ?? array() as $row ) {
			if ( ( $row['closure_id'] ?? null ) === $closure_id ) {
				unset( $wanted[ strtolower( $row['id'] ) ] );
			}
		}
		if ( $wanted ) {
			throw new \RuntimeException( 'Closure stamp failed.' );
		}
	}

	/** Server-owned row fields and closure stamps come only from storage, except in the ledger's own write.
	 * Keep stored stamped legs and marked open rows, even when the writer omits them or sends an undecodable ledger.
	 *
	 * @param mixed $order Order about to be saved.
	 */
	public function keep_server_fields( $order ): void {
		if ( ! $order instanceof WC_Order ) {
			return;
		}
		$warned = false;
		if ( 0 >= $order->get_id() ) {
			// A new order has nothing in storage, so no stamp can be kept and every stamp it
			// carries is the client's claim: drop them all before the first save.
			$raw   = $order->get_meta( self::META_KEY, true );
			$value = $this->decode( $raw );
			if ( null === $value ) {
				// Its index rows are the client's claim too: no readable ledger, no index.
				$this->reindex( $order, array() );
				return;
			}
			$before = $value;
			$value['payments'] = $this->unique_rows( $value['payments'], 0, $warned );
			foreach ( $value['payments'] as &$row ) {
				// Server-owned history, command entries and refund allocations cannot arrive with a new order.
				unset( $row['closure_id'], $row['updated_at_gmt'], $row[ self::CAPTURE_VETO_KEY ], $row[ self::FIELD_VALUES_KEY ], $row[ self::TIPS_DECLARED_KEY ] );
				foreach ( array( 'seen_events', 'events', 'commands' ) as $field ) {
					if ( array_key_exists( $field, $row ) ) {
						$row[ $field ] = array();
					}
				}
				$row['refunded_amount'] = '0';
				if ( array_key_exists( 'refunds', $row ) ) {
					$row['refunds'] = array();
				}
			}
			unset( $row );
			if ( $value !== $before ) {
				$wire = array(
					'schema'   => self::SCHEMA,
					'payments' => array_map( array( __CLASS__, 'to_wire' ), $value['payments'] ),
				);
				$order->update_meta_data( self::META_KEY, is_array( $raw ) ? $value : wp_json_encode( $wire ) );
			}
			$this->reindex( $order, $value['payments'] );
			return;
		}
		// An index row pending on its own (a client re-pushed the ledger unchanged beside id-less
		// `_wcpos_payment_method` rows, which WooCommerce's REST meta loop collapses to one) must
		// also re-derive, or the collapsed index would be persisted as-is.
		$pending = false;
		foreach ( $order->get_meta_data() as $meta ) {
			if ( in_array( $meta->key, array( self::META_KEY, self::INDEX_META_KEY ), true ) && ( null === $meta->id || $meta->get_changes() ) ) {
				$pending = true;
				break;
			}
		}
		$deleting = false;
		try {
			$property = self::reflect_property( \WC_Data::class, 'meta_data' );
			foreach ( $property->getValue( $order ) as $meta ) {
				if ( self::META_KEY === $meta->key && null === $meta->value ) {
					$deleting = true;
					break;
				}
				if ( self::INDEX_META_KEY === $meta->key && null === $meta->value ) {
					// A collapsed or removed index row: re-derive from the ledger being saved.
					$pending = true;
				}
			}
		} catch ( \Throwable $error ) {
			// If raw metadata is unavailable, retain the normal pending-change check.
			$deleting = false;
		}
		if ( ! $pending && ! $deleting ) {
			return;
		}
		$order_id = $order->get_id();
		$stored = $this->stored( $order->get_id(), false );
		if ( $stored ) {
			$stored['payments'] = $this->unique_rows( $stored['payments'], $order_id, $warned );
		}
		$stamps = array();
		$stored_rows = array();
		$keep = false;
		foreach ( $stored['payments'] ?? array() as $row ) {
			$keep = $keep || self::push_keeps_row( $row );
			$stored_rows[ strtolower( $row['id'] ) ] = $row;
			if ( ! empty( $row['closure_id'] ) ) {
				$stamps[ strtolower( $row['id'] ) ] = $row['closure_id'];
			}
		}
		$raw = $order->get_meta( self::META_KEY, true );
		$value = $this->decode( $raw );
		if ( $deleting || null === $value ) {
			if ( $keep ) {
				$value = array(
					'schema'   => self::SCHEMA,
					'payments' => array_map( array( __CLASS__, 'to_wire' ), $stored['payments'] ),
				);
				$order->update_meta_data( self::META_KEY, wp_json_encode( $value ) );
			}
			$this->reindex( $order, $keep ? $stored['payments'] : array() );
			return;
		}
		$before = $value;
		$value['payments'] = $this->unique_rows( $value['payments'], $order_id, $warned );
		$present = array();
		foreach ( $value['payments'] as &$row ) {
			$id = strtolower( $row['id'] );
			$present[ $id ] = true;
			if ( ! self::is_writing( $order_id ) ) {
				// Event history, the change stamp and refund allocations are server-owned, not order-write intent.
				$previous = $stored_rows[ $id ] ?? null;
				foreach ( array( 'seen_events', 'events', 'commands' ) as $field ) {
					if ( array_key_exists( $field, $row ) || isset( $previous[ $field ] ) ) {
						$row[ $field ] = $previous[ $field ] ?? array();
					}
				}
				unset( $row['updated_at_gmt'] );
				if ( isset( $previous['updated_at_gmt'] ) ) {
					$row['updated_at_gmt'] = $previous['updated_at_gmt'];
				}
				unset( $row[ self::CAPTURE_VETO_KEY ] );
				if ( isset( $previous[ self::CAPTURE_VETO_KEY ] ) ) {
					$row[ self::CAPTURE_VETO_KEY ] = $previous[ self::CAPTURE_VETO_KEY ];
				}
				unset( $row[ self::FIELD_VALUES_KEY ] );
				if ( isset( $previous[ self::FIELD_VALUES_KEY ] ) ) {
					$row[ self::FIELD_VALUES_KEY ] = $previous[ self::FIELD_VALUES_KEY ];
					// Field values were validated for the stored reader, so a push cannot move them to another one.
					$refs = $row['provider_refs'] ?? array();
					$refs = is_array( $refs ) || is_object( $refs ) ? (array) $refs : array();
					if ( isset( $previous['provider_refs']['reader'] ) ) {
						$refs['reader'] = $previous['provider_refs']['reader'];
					} else {
						unset( $refs['reader'] );
					}
					$row['provider_refs'] = $refs;
				}
				unset( $row[ self::TIPS_DECLARED_KEY ] );
				if ( isset( $previous[ self::TIPS_DECLARED_KEY ] ) ) {
					$row[ self::TIPS_DECLARED_KEY ] = $previous[ self::TIPS_DECLARED_KEY ];
				}
				$row['refunded_amount'] = $previous['refunded_amount'] ?? '0';
				if ( array_key_exists( 'refunds', $row ) || isset( $previous['refunds'] ) ) {
					$row['refunds'] = $previous['refunds'] ?? array();
				}
			}
			if ( isset( $stamps[ $id ] ) ) {
				$row['closure_id'] = $stamps[ $id ];
			} else {
				unset( $row['closure_id'] );
			}
		}
		unset( $row );
		foreach ( $stored['payments'] ?? array() as $row ) {
			if ( ! isset( $present[ strtolower( $row['id'] ) ] ) && self::push_keeps_row( $row ) ) {
				$value['payments'][] = $row;
			}
		}
		if ( $value !== $before ) {
			if ( ! is_array( $raw ) ) {
				$value['payments'] = array_map( array( __CLASS__, 'to_wire' ), $value['payments'] );
			}
			$order->update_meta_data( self::META_KEY, is_array( $raw ) ? $value : wp_json_encode( $value ) );
		}
		$this->reindex( $order, $value['payments'] );
	}

	/** Keep the first occurrence of each row id on the order-write lane.
	 *
	 * @param array $rows     Pushed rows.
	 * @param int   $order_id Order ID (zero on create).
	 * @param bool  $warned   Whether malformed rows were already logged for this save.
	 */
	private function unique_rows( array $rows, int $order_id, bool &$warned ): array {
		$unique = array();
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) || ! is_string( $row['id'] ?? null ) || '' === trim( $row['id'] ) ) {
				if ( ! $warned ) {
					Logger::warning( 'Malformed payment rows dropped on an order save.', array( 'order_id' => $order_id ) );
					$warned = true;
				}
				continue;
			}
			$id = strtolower( $row['id'] );
			if ( isset( $unique[ $id ] ) ) {
				Logger::warning(
					'Duplicate payment row dropped on an order save.',
					array(
						'order_id' => $order_id,
						'payment_id' => $id,
					)
				);
				continue;
			}
			$unique[ $id ] = $row;
		}
		return array_values( $unique );
	}

	/**
	 * Find a payment row by UUID.
	 *
	 * @param WC_Order $order Order object.
	 * @param string   $id    Payment ID.
	 */
	public function find( WC_Order $order, string $id ): ?array {
		$id = strtolower( $id );
		foreach ( $this->read( $order ) as $row ) {
			if ( ( $row['id'] ?? null ) === $id ) {
				return $row;
			}
		}
		return null;
	}

	/**
	 * Sum captured rows.
	 *
	 * @param array $rows Payment rows.
	 */
	public function paid( array $rows ): string {
		$paid = 0;
		foreach ( $rows as $row ) {
			if ( in_array( $row['status'] ?? '', self::COUNTING_STATUSES, true ) ) {
				$paid += Money::minor( $row['amount'] ?? 0 );
			}
		}
		return Money::format( $paid );
	}

	/**
	 * Calculate the non-negative order balance.
	 *
	 * @param WC_Order $order Order object.
	 * @param array    $rows  Payment rows.
	 */
	public function balance( WC_Order $order, array $rows ): string {
		$paid = Money::minor( $this->paid( $rows ) );
		// An order paid before this ledger existed — an upgraded store, or a legacy
		// webview sale — has no rows to sum, so the ledger alone would report the whole
		// total as outstanding and let a second tender be recorded against money that
		// was already taken. Woo's own paid state is the fallback truth while the
		// ledger is empty; once there is a row the ledger is authoritative.
		if ( 0 === $paid && ( $order->is_paid() || $order->get_date_paid() ) ) {
			return Money::format( 0 );
		}
		return Money::format( max( 0, $this->signed_balance( $order, $rows ) ) );
	}

	/**
	 * The signed balance in minor units (ADR 0040 rule 1): total − Σ captured rows + Σ succeeded
	 * refund allocations. Positive is still due; negative is owed back to the customer. A pending
	 * allocation is a reservation shown beside it, never added.
	 *
	 * @param WC_Order $order Order object.
	 * @param array    $rows  Payment rows.
	 */
	public function signed_balance( WC_Order $order, array $rows ): int {
		$refunded = 0;
		foreach ( $rows as $row ) {
			$refunded += self::refunded_total( $row );
		}
		return Money::minor( $order->get_total() ) - Money::minor( $this->paid( $rows ) ) + $refunded;
	}

	/**
	 * Build the ledger-backed order summary.
	 *
	 * @param WC_Order   $order Order object.
	 * @param array|null $rows  Payment rows.
	 */
	public function summary( WC_Order $order, ?array $rows = null ): array {
		$rows = null === $rows ? $this->read( $order ) : $rows;
		$authorized = 0;
		$pending    = 0;
		foreach ( $rows as $row ) {
			if ( 'authorized' === ( $row['status'] ?? '' ) ) {
				$authorized += Money::minor( $row['amount'] ?? 0 );
			}
			foreach ( $row['refunds'] ?? array() as $allocation ) {
				$pending += 'pending' === ( $allocation['status'] ?? '' ) ? Money::minor( $allocation['amount'] ?? 0 ) : 0;
			}
		}
		return array(
			'status'               => $order->get_status(),
			'total'                => Money::normalize( $order->get_total() ),
			'paid'                 => $this->paid( $rows ),
			'authorized'           => Money::format( $authorized ),
			'balance'              => $this->balance( $order, $rows ),
			'refund_due'           => Money::format( max( 0, -$this->signed_balance( $order, $rows ) ) ),
			'refund_pending'       => Money::format( $pending ),
			'payment_method'       => $order->get_payment_method(),
			'payment_method_title' => $order->get_payment_method_title(),
		);
	}

	/**
	 * Select the till's allowed connection, defaulting to the primary for existing callers.
	 *
	 * @param array $descriptor Payment method descriptor.
	 * @param array $input      Payment input.
	 * @return array|WP_Error
	 */
	private function requested_capture( array $descriptor, array $input ) {
		if ( ! array_key_exists( 'capture_mode', $input ) ) {
			return $descriptor['capture'];
		}
		$mode = $input['capture_mode'];
		$capture = is_string( $mode ) ? Descriptor_Builder::capture_entry( $descriptor, $mode ) : null;
		if ( null === $capture ) {
			return new WP_Error(
				'wcpos_capture_mode_not_allowed',
				__( 'This till asked for a reader connection the store does not allow for this payment method.', 'woocommerce-pos' ),
				array( 'status' => 400 )
			);
		}
		return $capture;
	}

	/**
	 * Validate and record money already taken.
	 *
	 * @param WC_Order           $order   Order object.
	 * @param array              $input   Payment input.
	 * @param array              $context Payment context.
	 * @param Money_Command|null $command The till's command (its id is the row id); its entry rides the row's save.
	 *
	 * @return array|\WP_Error
	 * @throws Ledger_Persistence_Exception Retryable: the replay of the same command heals from storage.
	 */
	public function record( WC_Order $order, array $input, array $context = array(), ?Money_Command $command = null ) {
		// The till's row carries server-derived fields too (source, kind, change, refunds…); only these are inputs.
		$input = array_intersect_key( $input, array_flip( self::RECORD_INPUT_KEYS ) );
		$validated = $this->validate_input( $order, $input );
		if ( is_wp_error( $validated ) ) {
			return $validated;
		}
		list( $amount, $currency ) = $validated;
		$rows   = $this->read( $order );
		$stored = $this->find_in_rows( $rows, strtolower( $input['id'] ) );
		if ( $stored ) {
			if ( isset( $input['capture_mode'] ) && is_string( $input['capture_mode'] ) && $input['capture_mode'] !== $stored['capture_mode'] ) {
				return new WP_Error(
					'wcpos_capture_mode_conflict',
					__( 'This payment was started on a different reader connection.', 'woocommerce-pos' ),
					array( 'status' => 409 )
				);
			}
			return $this->replay( $order, $stored, $input, $amount, $currency ); // A route replay heals in Command_Log::run().
		}
		// A closed sale takes no new tender (§4.2). A paid one keeps the refused-row record below
		// (offline cash may already be in the drawer); one never paid is refused outright.
		$closed = $this->accepts_tender( $order );
		if ( $closed && 'wcpos_order_already_paid' !== $closed->get_error_code() ) {
			return $closed;
		}

		$descriptor = $this->validate_method( (string) ( $input['method_id'] ?? '' ) );
		if ( is_wp_error( $descriptor ) ) {
			return $descriptor;
		}
		$capture = $this->requested_capture( $descriptor, $input );
		if ( is_wp_error( $capture ) ) {
			return $capture;
		}
		// An omitted mode uses the primary capture block, whose capabilities live at the top level.
		if ( ! $this->is_recordable( $capture + array( 'capabilities' => $descriptor['capabilities'] ) ) ) {
			return new WP_Error(
				'wcpos_method_not_recordable',
				__( 'This payment method cannot be recorded; it has to run its own payment leg.', 'woocommerce-pos' ),
				array( 'status' => 400 )
			);
		}
		$status = isset( $input['status'] ) ? (string) $input['status'] : 'captured';
		if ( ! in_array( $status, array( 'captured', 'authorized' ), true ) ) {
			return $this->invalid( __( 'Recorded payments must be captured or authorized.', 'woocommerce-pos' ) );
		}
		if ( 'authorized' !== $status ) {
			unset( $input['authorized_at_gmt'] ); // The approval time belongs to an authorization; a captured record was never on hold.
		}
		$tendered = null;
		if ( array_key_exists( 'tendered', $input ) && null !== $input['tendered'] ) {
			if ( ! is_scalar( $input['tendered'] ) ) {
				return $this->invalid( __( 'Tendered amount is invalid for this payment method.', 'woocommerce-pos' ) );
			}
			$value = wc_format_decimal( $input['tendered'], wc_get_price_decimals() );
			if ( 'cash' !== $descriptor['kind'] || empty( ( $capture['capabilities'] ?? $descriptor['capabilities'] )['change'] ) || '' === $value || ! is_numeric( $value ) || Money::minor( $value ) < Money::minor( $amount ) ) {
				return $this->invalid( __( 'Tendered amount is invalid for this payment method.', 'woocommerce-pos' ) );
			}
			$tendered = Money::normalize( $value );
		}

		$row = array_merge(
			$input,
			array(
				'id'              => strtolower( $input['id'] ),
				'source'          => 'app',
				'order_id'        => $order->get_id(),
				'method_id'       => $descriptor['id'],
				'provider'        => $capture['provider'],
				'kind'            => $descriptor['kind'],
				'capture_mode'    => $capture['mode'],
				self::TIPS_DECLARED_KEY => self::declared_tips( $descriptor, $capture ),
				'amount'          => $amount,
				'currency'        => $currency,
				'tendered'        => $tendered,
				'status'          => $status,
				'failure_reason'  => null,
				'refunded_amount' => Money::format( 0 ),
				'refunds'         => array(),
				'seen_events'     => array(),
				'expires_at'      => null,
				'register_id'     => Pos_Uuid::is_uuid( $input['register_id'] ?? null ) ? strtolower( $input['register_id'] ) : null,
				'session_id'      => Pos_Uuid::is_uuid( $input['session_id'] ?? null ) ? strtolower( $input['session_id'] ) : null,
				'cashier_id'      => (int) ( $context['cashier_id'] ?? get_current_user_id() ),
				'store_id'        => isset( $context['store_id'] ) ? (int) $context['store_id'] : null,
			)
		);

		$balance = $closed ? 0 : Money::minor( $this->balance( $order, $rows ) );
		// A provider leg still pending has reserved its share of the balance: cash taken on top
		// of it would count twice if the terminal later confirms (the money moved both ways).
		// A leg the till has already asked to cancel does not block cash: the cashier accepted
		// that risk by releasing it, and a provider outage must not stop the sale.
		$reserved = $this->pending_reserved( $rows, false );
		if ( 0 === $balance || Money::minor( $amount ) > $balance || Money::minor( $amount ) > $balance - $reserved ) {
			$row['status']          = 'failed';
			$row['failure_reason']  = 0 === $balance ? 'order_already_paid' : ( Money::minor( $amount ) > $balance ? 'amount_exceeds_balance' : 'payment_in_flight' );
			$row['captured_at_gmt'] = null;
			// The refusal is the command's stored outcome: its replay answers the same refusal.
			$this->write(
				$order,
				static function ( Ledger_Draft $draft ) use ( $row ): array {
					$draft->put( $row );
					return $row;
				},
				self::MODE_AUTO,
				$command
			);
			$this->refresh( $order );
			Settlement::instance()->apply_parked( $order, $row['id'] );
			$row = $this->find( $order, $row['id'] ) ?? $row;
			Logger::warning( sprintf( 'WCPOS payment %s refused on order #%d: %s (%s %s against %s owed)', $row['id'], $order->get_id(), $row['failure_reason'], $amount, $currency, Money::format( $balance ) ) );
			/**
			 * Fires after a new payment row is saved as refused.
			 *
			 * @param WC_Order $order Order object.
			 * @param array    $row   Failed payment row.
			 *
			 * @hook wcpos_payment_refused
			 */
			do_action( 'wcpos_payment_refused', $order, $row );
			do_action_deprecated( 'woocommerce_pos_payment_refused', array( $order, $row ), '2.0.0', 'wcpos_payment_refused' );
			return $this->refusal_error( $row, $order );
		}

		// Prevent-overselling holds the sale's stock before money is taken for it (§7.5).
		$held = Stock_Validator::instance()->validate_checkout( $order );
		if ( is_wp_error( $held ) ) {
			return $held;
		}
		// The arrival is stored and indexed with its entry, without completing, a confirmation already parked for
		// it applied on the draft. Only then is parking checked again under its lock: one parked meanwhile is
		// applied before the paid transition, and any later one finds the row. The sale completes from storage.
		$parked = Settlement::instance()->parked( $row['id'] );
		$failed = null;
		$first  = null;
		$this->write(
			$order,
			function ( Ledger_Draft $draft ) use ( $row, $parked, &$first ): array {
				$draft->put( $row );
				$first = null === $parked ? null : $this->confirm( $draft, $row['id'], $parked );
				return $row;
			},
			self::MODE_HOLD,
			$command
		);
		$settled = Settlement::instance()->drain(
			$row['id'],
			function ( array $patch ) use ( $order, $row, $parked, $first, $command, &$failed ) {
				$answer = $first;
				if ( $patch !== $parked ) {
					// The confirmation may complete the sale: its write carries the command, for its origin. The change answers
					// null, so the command's entry stays the row's own.
					$this->write(
						$order,
						function ( Ledger_Draft $draft ) use ( $row, $patch, &$answer ): void {
							$answer = $this->confirm( $draft, $row['id'], $patch );
						},
						self::MODE_AUTO,
						$command
					);
				}
				$failed = is_array( $answer ) ? array( $answer, $patch ) : null;
				return $answer;
			}
		);
		$this->refresh( $order );
		if ( is_wp_error( $settled ) ) {
			return $settled;
		}
		$refusal = null;
		if ( null !== $failed ) {
			$this->note_mismatch( $order, ...$failed );
			$refusal = $this->refusal_error( (array) $this->find( $order, $row['id'] ), $order );
		}
		if ( $refusal ) {
			return $refusal;
		}
		$this->write( $order, null, self::MODE_AUTO, $command ); // Completes from storage when completion_due() says so.
		$this->refresh( $order );
		$row = $this->find( $order, $row['id'] );
		Logger::log( sprintf( 'WCPOS payment %s recorded on order #%d: %s %s via %s (%s) by cashier #%d', $row['id'], $order->get_id(), $row['amount'], $row['currency'], $row['method_id'], $row['status'], $row['cashier_id'] ) );
		/**
		 * Fires after a new payment row is recorded and the order is saved.
		 *
		 * @param WC_Order $order Order object.
		 * @param array    $row   Recorded payment row.
		 *
		 * @hook wcpos_payment_recorded
		 */
		do_action( 'wcpos_payment_recorded', $order, $row );
		do_action_deprecated( 'woocommerce_pos_payment_recorded', array( $order, $row ), '2.0.0', 'wcpos_payment_recorded' );
		return $row;
	}

	/**
	 * Start a provider payment without recording money before the handler succeeds.
	 *
	 * @param WC_Order           $order   Order object.
	 * @param string             $id      Payment ID.
	 * @param array              $input   Payment input.
	 * @param array              $context Provider context.
	 * @param Money_Command|null $command The till's command; null stores no entry.
	 * @return array|WP_Error
	 */
	public function intent( WC_Order $order, string $id, array $input, array $context, ?Money_Command $command = null ) {
		$input['id'] = $id;
		$validated = $this->validate_input( $order, $input );
		if ( is_wp_error( $validated ) ) {
			return $validated;
		}
		list( $amount, $currency ) = $validated;
		$descriptor = $this->validate_method( (string) ( $input['method_id'] ?? '' ) );
		if ( is_wp_error( $descriptor ) ) {
			return $descriptor;
		}
		$values = $this->context_values( $context );
		if ( is_wp_error( $values ) ) {
			return $values;
		}
		$rows = $this->read( $order );
		$row = $this->find_in_rows( $rows, strtolower( $id ) );
		if ( $row ) {
			if ( isset( $input['capture_mode'] ) && is_string( $input['capture_mode'] ) && $input['capture_mode'] !== $row['capture_mode'] ) {
				return new WP_Error(
					'wcpos_capture_mode_conflict',
					__( 'This payment was started on a different reader connection.', 'woocommerce-pos' ),
					array( 'status' => 409 )
				);
			}
			if ( null !== $values && self::true_values( $values ) !== self::true_values( (array) ( $row[ self::FIELD_VALUES_KEY ] ?? array() ) ) ) {
				return new WP_Error( 'wcpos_field_values_conflict', __( 'This payment was started with different payment options.', 'woocommerce-pos' ), array( 'status' => 409 ) );
			}
			if ( ! empty( $row[ self::FIELD_VALUES_KEY ] ) ) {
				$requested = self::context_reader( $context );
				if ( null === $requested || ( $row['provider_refs']['reader'] ?? null ) !== $requested ) {
					return new WP_Error( 'wcpos_reader_conflict', __( 'This payment was started on a different reader.', 'woocommerce-pos' ), array( 'status' => 409 ) );
				}
			}
			$replayed = $this->replay( $order, $row, $input, $amount, $currency );
			if ( is_wp_error( $replayed ) ) {
				return $replayed;
			}
			// A leg still in flight RESUMES at the provider (§4.3): handlers key their
			// provider call on the row id, so calling intent() again returns the same
			// provider intent — and with it the handoff the app lost when the first
			// response never arrived. A settled leg has nothing left to hand off.
			if ( 'pending' !== ( $replayed['status'] ?? '' ) ) {
				return array(
					'payment' => $replayed,
					'handoff' => array(),
				);
			}
			$handler = Capture_Mode_Registry::instance()->resolve( (string) $replayed['capture_mode'], $replayed['provider'] ?? null );
			$resumed = $handler ? $handler->intent( $replayed, $context ) : $this->unsupported();
			if ( is_wp_error( $resumed ) ) {
				// A row the provider never answered (no ref but the reader) is live only on our
				// side: a determinate refusal on the retry ends it, as the sweeper would, so it
				// stops reserving the balance. An answered row keeps its provider object.
				if ( self::is_unanswered( $replayed ) && true !== ( $resumed->get_error_data()['indeterminate'] ?? false ) ) {
					$fail = array(
						'status'         => 'failed',
						'failure_reason' => $resumed->get_error_code(),
					);
					$this->write(
						$order,
						function ( Ledger_Draft $draft ) use ( $id, $fail, $command ): void {
							$failed = $this->apply_transition( (array) $draft->row( $id ), $fail );
							if ( ! is_wp_error( $failed ) ) {
								// The command failed, so it keeps no entry (spec §5.2): its retry is a fresh command.
								$draft->put( Command_Log::without_on_row( $failed, null === $command ? '' : $command->id() ) );
							}
						},
						self::MODE_AUTO,
						$command
					);
					$this->refresh( $order );
				}
				return $resumed;
			}
			$handoff = $resumed['handoff'] ?? array();
			// A resumed leg can come back captured (the reader finished while the till was
			// away), so it takes the same verification as capture(), never a bare transition.
			$applied = $this->apply_result( $order, $replayed['id'], $resumed, true, $command );
			if ( is_wp_error( $applied ) ) {
				return $applied;
			}
			return array(
				'payment' => $applied,
				'handoff' => $handoff,
			);
		}
		$capture = $this->requested_capture( $descriptor, $input );
		if ( is_wp_error( $capture ) ) {
			return $capture;
		}
		if ( null !== $values ) {
			$values = $this->validate_field_values( $values, $descriptor, $capture, $input, $context );
			if ( is_wp_error( $values ) ) {
				return $values;
			}
		}
		// Only a NEW leg needs the method enabled: a replay or resume above answers what already started.
		if ( ! $descriptor['pos_enabled'] ) {
			return new WP_Error( 'wcpos_payment_method_disabled', __( 'Payment method is disabled.', 'woocommerce-pos' ), array( 'status' => 403 ) );
		}
		$closed = $this->accepts_tender( $order );
		if ( $closed ) {
			return $closed;
		}
		$balance = Money::minor( $this->balance( $order, $rows ) );
		if ( 0 === $balance || Money::minor( $amount ) > $balance ) {
			return new WP_Error( 0 === $balance ? 'wcpos_order_already_paid' : 'wcpos_amount_exceeds_balance', 0 === $balance ? __( 'The order is already paid.', 'woocommerce-pos' ) : __( 'Payment amount exceeds the order balance.', 'woocommerce-pos' ), array( 'status' => 0 === $balance ? 409 : 400 ) );
		}
		$pending = $this->pending_reserved( $rows );
		$newest_pending = null;
		foreach ( $rows as $existing ) {
			if ( in_array( $existing['status'], array( 'pending', 'authorized' ), true ) && ( null === $newest_pending || strtotime( $existing['created_at_gmt'] ) >= strtotime( $newest_pending['created_at_gmt'] ) ) ) {
				$newest_pending = $existing;
			}
		}
		if ( Money::minor( $amount ) > $balance - $pending ) {
			return new WP_Error(
				'wcpos_payment_in_flight',
				__( 'Another payment is already in progress on this order.', 'woocommerce-pos' ),
				array(
					'status' => 409,
					'payment_id' => $newest_pending['id'],
				)
			);
		}
		$held = Stock_Validator::instance()->validate_checkout( $order );
		if ( is_wp_error( $held ) ) {
			return $held;
		}
		$row = $this->normalize_row(
			$order,
			array(
				'id' => $id,
				// The entry rides the save before the provider is asked: a lost answer still holds it.
				'commands' => $this->with_command( array(), $command )['commands'] ?? array(),
				'source' => in_array( $input['source'] ?? '', self::SOURCES, true ) ? $input['source'] : 'app',
				'method_id' => $descriptor['id'],
				'provider' => $capture['provider'],
				'kind' => $descriptor['kind'],
				'capture_mode' => $capture['mode'],
				self::TIPS_DECLARED_KEY => self::declared_tips( $descriptor, $capture ),
				'amount' => $amount,
				'currency' => $currency,
				'status' => 'pending',
				// The reader is the one provider ref the till knows before the provider does:
				// a device-mode leg is minted for a specific reader, and the order must say
				// which one took the money. Every other ref comes from the handler.
				'provider_refs' => $this->reader_ref( $input, $context ),
				'register_id' => $input['register_id'] ?? null,
				'session_id' => $input['session_id'] ?? null,
				'cashier_id' => (int) ( $context['cashier_id'] ?? get_current_user_id() ),
				'store_id' => isset( $context['store_id'] ) ? (int) $context['store_id'] : null,
			) + ( $values ? array( self::FIELD_VALUES_KEY => $values ) : array() )
		);
		// Persist before contacting the provider: a lost answer must not erase the leg.
		$had_ledger = null !== $this->stored( $order->get_id(), false );
		$this->write( $order, static fn( Ledger_Draft $draft ) => $draft->put( $row ), self::MODE_HOLD, $command );
		$this->refresh( $order );
		$handler = Capture_Mode_Registry::instance()->resolve( $row['capture_mode'], $row['provider'] );
		$new = $handler ? $handler->intent( $row, $context ) : $this->unsupported();
		if ( is_wp_error( $new ) ) {
			$indeterminate = true === ( $new->get_error_data()['indeterminate'] ?? false );
			$event         = array(
				't'       => gmdate( 'c' ),
				'level'   => 'warning',
				'message' => 'Provider did not answer: ' . $new->get_error_code(),
			);
			// Unanswered, the leg stays with a warning and the order projects it; refused, only this intent goes.
			$this->write(
				$order,
				static function ( Ledger_Draft $draft ) use ( $row, $indeterminate, $event, $had_ledger ): void {
					$stored = $draft->row( $row['id'] );
					if ( ! $indeterminate ) {
						$draft->drop( $row['id'] );
						if ( ! $had_ledger ) {
							$draft->unledger();
						}
					} elseif ( $stored ) {
						$stored['events'][] = $event;
						$draft->put( $stored );
					}
				},
				$indeterminate ? self::MODE_AUTO : self::MODE_HOLD,
				$command
			);
			$this->refresh( $order );
			return $new;
		}
		$handoff = $new['handoff'] ?? array();
		$row = $this->apply_result( $order, $row['id'], $new, false );
		if ( is_wp_error( $row ) ) {
			return $row;
		}
		// Drain parked confirmations before deriving: a parked void must be applied
		// before an authorization covering the balance could complete the order.
		$settled = Settlement::instance()->apply_parked( $order, $row['id'] );
		if ( is_wp_error( $settled ) ) {
			return $settled;
		}
		$this->write( $order, null, self::MODE_AUTO, $command );
		$this->refresh( $order );
		return array(
			'payment' => $this->find( $order, $row['id'] ),
			'handoff' => $handoff,
		);
	}

	/**
	 * Capture and verify provider-confirmed money before it counts toward payment.
	 *
	 * @param WC_Order           $order   Order object.
	 * @param string             $id      Payment ID.
	 * @param array              $context Provider context.
	 * @param Money_Command|null $command The till's command; null stores no entry.
	 * @return array|WP_Error
	 */
	public function capture( WC_Order $order, string $id, array $context, ?Money_Command $command = null ) {
		$rows = $this->read( $order );
		$row = $this->find_in_rows( $rows, strtolower( $id ) );
		if ( ! $row ) {
			return $this->not_found();
		}
		$refusal = $this->refusal_error( $row, $order );
		if ( $refusal ) {
			return $refusal;
		}
		if ( ! in_array( $row['status'], array( 'pending', 'authorized' ), true ) ) {
			return $this->invalid_transition();
		}
		$handler = Capture_Mode_Registry::instance()->resolve( $row['capture_mode'], $row['provider'] ?? null );
		$new = $handler ? $handler->capture( $row, $context ) : $this->unsupported();
		if ( is_wp_error( $new ) ) {
			$this->record_failure_events( $order, $id, $new );
			return $new;
		}
		return $this->apply_result( $order, $id, $new, true, $command );
	}

	/**
	 * Preserve provider diagnostics even when capture returns no payment result.
	 *
	 * @param WC_Order $order Order object.
	 * @param string   $id    Payment ID.
	 * @param WP_Error $error Provider error carrying redacted events.
	 */
	public function record_failure_events( WC_Order $order, string $id, WP_Error $error ): void {
		$events = $error->get_error_data()['events'] ?? null;
		if ( is_array( $events ) && ! empty( $events ) ) {
			$this->append_events( $order, $id, $events );
		}
	}

	/**
	 * Apply provider state under the caller's order lock, sharing capture verification.
	 *
	 * @param WC_Order           $order   Order object.
	 * @param string             $id      Payment ID.
	 * @param array              $new     Provider result.
	 * @param bool               $derive  Project payment state after applying.
	 * @param Money_Command|null $command The command this result answers; its entry rides the result's save.
	 * @return array|WP_Error
	 */
	public function apply_result( WC_Order $order, string $id, array $new, bool $derive = true, ?Money_Command $command = null ) {
		$row = $this->find( $order, $id );
		if ( ! $row ) {
			return $this->not_found();
		}
		$event = $new['event_id'] ?? null;
		if ( is_string( $event ) && in_array( $event, $row['seen_events'] ?? array(), true ) ) {
			return $row;
		}
		$refusal = $this->refusal_error( $row, $order );
		if ( $refusal ) {
			return $refusal;
		}
		$confirmed = $this->confirmed( $row, $new );
		if ( is_wp_error( $confirmed ) ) {
			return $confirmed;
		}
		list( $applied, , $mismatch ) = $confirmed;
		if ( $mismatch && Completion_History::of( $order )->counted( $row['id'] ) ) {
			$this->note_mismatch( $order, $row, $new ); // Counted money leaves only through a refund.
			return $row;
		}
		if ( ! $mismatch && ! is_string( $event ) && $this->with_command( $applied, $command ) === $row ) {
			return $row; // Nothing to store: a status poll that changed nothing writes nothing.
		}
		// One write: the result, its tip fee and totals (confirm()), and the command's entry land in S1; only a mismatch keeps
		// no entry. The command rides the write for its origin; the change answers null, so its entry is the row's own.
		$failed = null;
		$this->write(
			$order,
			function ( Ledger_Draft $draft ) use ( $id, $new, $command, &$failed ) {
				$failed = $this->confirm( $draft, $id, $new );
				$row    = $draft->row( $id );
				if ( null === $failed && $row ) {
					$draft->put( $this->with_command( $row, $command ) );
				}
			},
			$derive ? self::MODE_AUTO : self::MODE_HOLD,
			$command
		);
		$this->refresh( $order );
		if ( is_wp_error( $failed ) ) {
			return $failed;
		}
		$applied = $this->find( $order, $id ) ?? $applied;
		if ( null !== $failed ) {
			$this->note_mismatch( $order, $row, $new );
			return $this->refusal_error( $applied, $order );
		}
		return $applied;
	}

	/**
	 * A provider result on a row: the transition, then capture verification. A confirmation off by its
	 * amount or currency fails the row `amount_mismatch`; a captured on-reader tip raises the amount and
	 * is returned in minor units for the caller to add as a fee. Only rows without a valid tips stamp
	 * consult the live descriptor. Nothing is staged or saved.
	 *
	 * @param array $row Payment row.
	 * @param array $new Provider result.
	 * @return array|WP_Error `[ row, tip, mismatch ]`, or the transition's refusal.
	 */
	private function confirmed( array $row, array $new ) {
		$applied = $this->apply_transition( $row, $new );
		if ( is_wp_error( $applied ) || ! in_array( $applied['status'], self::VERIFIED_STATUSES, true ) ) {
			return is_wp_error( $applied ) ? $applied : array( $applied, 0, false );
		}
		$confirmed  = array_key_exists( 'amount', $new ) ? $new['amount'] : $row['amount'];
		$valid      = is_numeric( $confirmed );
		$difference = $valid ? Money::minor( $confirmed ) - Money::minor( $row['amount'] ) : 0;
		$currency   = ! array_key_exists( 'currency', $new ) || $new['currency'] === $row['currency'];
		$tip        = $difference > 0 && $this->tips_on_reader( $row );
		if ( ! $valid || ! $currency || ( 0 !== $difference && ! $tip ) ) {
			$applied['status']         = 'failed';
			$applied['failure_reason'] = 'amount_mismatch';
			return array( $applied, 0, true );
		}
		// An authorization above the leg is tolerated but takes no tip: the hold may yet be voided,
		// and only the captured amount confirms what the customer paid (the capture adds the fee).
		if ( ! $tip || 'captured' !== $applied['status'] ) {
			return array( $applied, 0, false );
		}
		$applied['amount'] = Money::normalize( $confirmed );
		$applied['tip']    = Money::format( $difference );
		return array( $applied, $difference, false );
	}

	/**
	 * The Tip fee an on-reader capture adds, or null when the order already carries the row's.
	 *
	 * The customer has already paid the confirmed amount, so a tax on the tip is carved OUT of the
	 * difference, never added on top of money nobody collected (that would leave a phantom balance on a
	 * fully paid order). Per-rate rounding matches how the order sums item taxes, so fee + tax equals
	 * the difference to the cent.
	 *
	 * @param WC_Order $order Order object.
	 * @param array    $row   Payment row before the tip.
	 * @param int      $tip   Tip in minor units.
	 */
	private function tip_fee( WC_Order $order, array $row, int $tip ): ?\WC_Order_Item_Fee {
		if ( array_filter( $order->get_fees(), static fn( $item ) => $row['id'] === $item->get_meta( self::TIP_FEE_META_KEY ) ) ) {
			return null;
		}
		$fee = new \WC_Order_Item_Fee();
		$fee->set_name( __( 'Tip', 'woocommerce-pos' ) );
		$fee->add_meta_data( self::TIP_FEE_META_KEY, $row['id'], true );
		$fee->set_tax_status( 'none' );
		$fee->set_total( Money::format( $tip ) );
		if ( apply_filters( 'wcpos_payment_tip_fee_taxable', false, $order, $row ) ) {
			$fee->set_tax_status( 'taxable' );
			$tax_location = $order->get_taxable_location();
			$tax_location = array( $tax_location['country'], $tax_location['state'], $tax_location['postcode'], $tax_location['city'] );
			$taxes        = array_map( 'wc_round_tax_total', \WC_Tax::calc_inclusive_tax( (float) Money::format( $tip ), \WC_Tax::get_rates_from_location( $fee->get_tax_class(), $tax_location ) ) );
			$fee->set_taxes( array( 'total' => $taxes ) );
			$fee->set_total( Money::format( $tip - Money::minor( array_sum( $taxes ) ) ) );
		}
		return $fee;
	}

	/**
	 * Apply a confirmation parked for a stored row through its own write, under the parking lock; a mismatch
	 * fails the row (a counted one stays) and is noted. For callers holding the order lock: a replay, the sweep.
	 *
	 * @param WC_Order           $order      Order.
	 * @param string             $payment_id Row id.
	 * @param Money_Command|null $command    The command replaying the arrival: a drained confirmation that completes the
	 *                                       sale completes at its origin. The change answers null, so its entry stays.
	 * @return true|WP_Error
	 */
	public function drain_parked( WC_Order $order, string $payment_id, ?Money_Command $command = null ) {
		return Settlement::instance()->drain(
			$payment_id,
			function ( array $patch ) use ( $order, $payment_id, $command ) {
				$answer = null;
				$this->write(
					$order,
					function ( Ledger_Draft $draft ) use ( $payment_id, $patch, &$answer ): void {
						$answer = $this->confirm( $draft, $payment_id, $patch );
					},
					self::MODE_AUTO,
					$command
				);
				if ( is_array( $answer ) ) {
					$this->note_mismatch( $order, $answer, $patch );
				}
				return $answer;
			}
		);
	}

	/**
	 * Note a provider confirmation that did not match its row.
	 *
	 * @param WC_Order $order Order object.
	 * @param array    $row   Payment row as it stood.
	 * @param array    $new   Provider result.
	 */
	private function note_mismatch( WC_Order $order, array $row, array $new ): void {
		$confirmed = array_key_exists( 'amount', $new ) ? $new['amount'] : $row['amount'];
		/* translators: 1: payment ID, 2: expected amount/currency, 3: confirmed amount/currency. */
		$note = sprintf( __( 'WCPOS payment %1$s amount mismatch: expected %2$s, confirmed %3$s.', 'woocommerce-pos' ), $row['id'], $row['amount'] . ' ' . $row['currency'], ( is_scalar( $confirmed ) ? (string) $confirmed : 'invalid' ) . ' ' . ( is_string( $new['currency'] ?? null ) ? $new['currency'] : $row['currency'] ) );
		$order->add_order_note( $note );
		Logger::warning( sprintf( '%s Order #%d.', $note, $order->get_id() ) );
	}

	/**
	 * A provider result (apply_result(), or a confirmation parked for an arrival) applied on the write's draft,
	 * so S1 stores it, its tip fee and the totals together and S2 decides from the money it confirms.
	 *
	 * @param Ledger_Draft $draft The write's draft.
	 * @param string       $id    Payment id.
	 * @param array        $patch Parked confirmation.
	 * @return array|WP_Error|null The row as it was when the confirmation failed it; the transition's refusal; null otherwise.
	 */
	private function confirm( Ledger_Draft $draft, string $id, array $patch ) {
		$row   = $draft->row( $id );
		$event = $patch['event_id'] ?? null;
		if ( ! $row ) {
			return null;
		}
		if ( 'failed' === $row['status'] ) {
			// A failed row takes only a same-status annotation, its events and provider refs: never a status, reason or money.
			if ( 'failed' === ( $patch['status'] ?? 'failed' ) && ( $patch['amount'] ?? $row['amount'] ) === $row['amount'] && ( $patch['currency'] ?? $row['currency'] ) === $row['currency'] ) {
				$annotated = $this->apply_transition( $row, array_intersect_key( $patch, array_flip( array( 'events', 'provider_refs' ) ) ) );
				if ( is_string( $event ) ) {
					$annotated['seen_events'] = array_slice( array_merge( $annotated['seen_events'] ?? array(), array( $event ) ), -self::SEEN_EVENTS_MAX );
				}
				$draft->put( $annotated );
			}
			return null;
		}
		if ( is_string( $event ) && in_array( $event, $row['seen_events'] ?? array(), true ) ) {
			// The provider's effect is applied; a retried S1 may still owe the tipped totals.
			$this->retotal( $draft->order(), $row );
			return null;
		}
		$confirmed = $this->confirmed( $row, $patch );
		if ( is_wp_error( $confirmed ) ) {
			return $confirmed;
		}
		list( $applied, $tip, $mismatch ) = $confirmed;
		$order = $draft->order();
		if ( $mismatch && Completion_History::of( $order )->counted( $row['id'] ) ) {
			return $row; // Counted money leaves only through a refund: the row stays, the caller notes it.
		}
		$this->retotal( $order, $applied );
		if ( is_string( $event ) ) {
			$applied['seen_events'][] = $event;
			$applied['seen_events']   = array_slice( $applied['seen_events'], -self::SEEN_EVENTS_MAX );
		}
		$draft->put( $applied );
		return $mismatch ? $row : null;
	}

	/**
	 * A tipped row's fee and the order totals, as apply_result() lands them: the fee insert is guarded and the
	 * totals are always recalculated by WooCommerce, the calculation authority (D5). Its update_taxes() and
	 * calculate_totals() save the order before S1 saves the rows; an S1 retry finds the fee and recalculates.
	 *
	 * @param WC_Order $order Draft order.
	 * @param array    $row   The row as the confirmation leaves it.
	 */
	private function retotal( WC_Order $order, array $row ): void {
		if ( null === ( $row['tip'] ?? null ) ) {
			return;
		}
		Order_Meta_Store::forget_items( $order->get_id() ); // calculate_totals() sums the item totals.
		$fee = $this->tip_fee( $order, $row, Money::minor( $row['tip'] ) );
		if ( $fee ) {
			$order->add_item( $fee );
		}
		$order->update_taxes();
		$order->calculate_totals( false );
	}

	/**
	 * Allocate an existing WooCommerce refund to a payment row, in two writes around the provider
	 * (ADR 0040 rules 7 and 8): reserved `pending` before the call, the answer after. Nothing thrown
	 * escapes; when the second write fails, the stored reservation is the answer, marked for a human.
	 *
	 * @param WC_Order           $order     Order object.
	 * @param string             $id        Payment ID.
	 * @param int                $refund_id WooCommerce refund ID.
	 * @param string             $amount    Allocation amount.
	 * @param Money_Command|null $command   The till's command; null (Pro's callers) stores no entry.
	 * @return array|WP_Error
	 */
	public function refund( WC_Order $order, string $id, int $refund_id, string $amount, ?Money_Command $command = null ) {
		$rows = $this->read( $order );
		$row = $this->find_in_rows( $rows, strtolower( $id ) );
		if ( ! $row ) {
			return $this->not_found();
		}
		if ( ! in_array( $row['status'], self::COUNTING_STATUSES, true ) ) {
			return $this->invalid_transition();
		}
		// A corrected row's money moved to its R+, and an R- is the move itself: only R+ carries it on to a refund.
		if ( ! empty( $row['reverses'] ) || in_array( $row['id'], self::reversed_ids( $rows ), true ) ) {
			return $this->invalid_transition();
		}
		foreach ( $row['refunds'] ?? array() as $refund ) {
			if ( (int) $refund['id'] === $refund_id ) {
				return $row; // Already allocated.
			}
		}
		$available = self::available_for_refund( $row );
		$refund = wc_get_order( $refund_id );
		if ( ! $refund || 'shop_order_refund' !== $refund->get_type() || $refund->get_parent_id() !== $order->get_id() ) {
			return $this->invalid( __( 'Refund must belong to this order.', 'woocommerce-pos' ) );
		}
		if ( ! is_numeric( $amount ) || Money::minor( $amount ) <= 0 ) {
			return new WP_Error( 'wcpos_refund_not_allocatable', __( 'Refund amount cannot be allocated to this payment.', 'woocommerce-pos' ), array( 'status' => 400 ) );
		}
		// The refund itself is a cap too: its allocations across every row may not exceed its amount
		// (so a zero-amount refund allocates nothing).
		$requested = Money::minor( $amount );
		$refund_allocated = 0;
		foreach ( $rows as $payment_row ) {
			foreach ( $payment_row['refunds'] ?? array() as $allocation ) {
				if ( (int) $allocation['id'] === $refund_id && in_array( $allocation['status'], array( 'succeeded', 'pending' ), true ) ) {
					$refund_allocated += Money::minor( $allocation['amount'] );
				}
			}
		}
		$refund_amount = Money::minor( $refund->get_amount() );
		if ( $requested > $available || $refund_allocated + $requested > $refund_amount ) {
			return new WP_Error( 'wcpos_refund_not_allocatable', __( 'Refund amount cannot be allocated to this payment.', 'woocommerce-pos' ), array( 'status' => 400 ) );
		}
		$handler = Capture_Mode_Registry::instance()->resolve( $row['capture_mode'], $row['provider'] ?? null );
		if ( ! $handler ) {
			return $this->unsupported();
		}
		// Rule 8, write 1: the allocation is reserved `pending`, with the command's entry, before the provider is asked.
		$reserve = array(
			'id'           => $refund_id,
			'amount'       => Money::normalize( $amount ),
			'status'       => 'pending',
			'provider_ref' => null,
		);
		$held              = $this->with_command( $row, $command, $refund_id );
		$held['refunds'][] = $reserve;
		// No money moved: take the reservation and its entry back out, so the same command runs again (§7.13).
		$refuse = fn( WP_Error $answer ): WP_Error => $this->withdraw( $order, $row, $reserve, $answer );
		$strand = fn( string $cause ): array => $this->strand( $order, $held, $reserve, $cause );
		$locked = new WP_Error( 'woo_rxdb_sync_record_locked', __( 'The refund could not be reserved; retry.', 'woocommerce-pos' ), array( 'status' => 409 ) );
		try {
			$this->write( $order, static fn( Ledger_Draft $draft ) => $draft->put( $held ), self::MODE_HOLD, $command );
			$this->refresh( $order );
		} catch ( \Throwable $error ) {
			// Returned, never thrown: Pro allocates one leg at a time inside WooCommerce's deleting catch. A write refused
			// at its lock stored nothing, so there is nothing to withdraw.
			return $error instanceof Ledger_Persistence_Exception && 'lock' === $error->stage ? $locked : $refuse( $locked );
		}
		try {
			// The row as it was before the reservation: every handler appends its own allocation.
			$new = $handler->refund( $row, $refund_id, Money::normalize( $amount ) );
		} catch ( \Throwable $error ) {
			return $strand( 'the provider call threw ' . get_class( $error ) . ': ' . $error->getMessage() );
		}
		if ( is_wp_error( $new ) ) {
			$data = $new->get_error_data();
			// The provider may have refunded: the reservation stands, and the answer is the stored row (§7.16).
			return is_array( $data ) && true === ( $data['indeterminate'] ?? false ) ? $strand( 'the provider answered indeterminately: ' . $new->get_error_message() ) : $refuse( $new );
		}
		// A check that fails once the handler reports money moved (or in motion) strands; only "no money moved" withdraws.
		$moved = (bool) array_filter( (array) ( $new['refunds'] ?? array() ), static fn( $allocation ) => (int) ( $allocation['id'] ?? 0 ) === $refund_id && in_array( $allocation['status'] ?? '', array( 'succeeded', 'pending' ), true ) );
		$fail  = fn( WP_Error $error ) => $moved ? $strand( 'the handler reported it, but ' . $error->get_error_code() . ': ' . $error->get_error_message() ) : $refuse( $error );
		$row   = $this->apply_transition( $row, $new );
		if ( is_wp_error( $row ) ) {
			return $fail( $row );
		}
		// A handler may save a different amount than was requested: hold it to the same caps, and it must be positive.
		$refunded = self::refunded_total( $row );
		$reserved = self::reserved_total( $row );
		$saved = 0;
		foreach ( $row['refunds'] as $allocation ) {
			if ( (int) $allocation['id'] === $refund_id && in_array( $allocation['status'], array( 'succeeded', 'pending' ), true ) ) {
				$saved += Money::minor( $allocation['amount'] );
			}
		}
		if ( $saved <= 0 || $reserved > Money::minor( $row['amount'] ) || $refund_allocated + $saved > $refund_amount ) {
			return $fail( new WP_Error( 'wcpos_refund_not_allocatable', __( 'Refund amount cannot be allocated to this payment.', 'woocommerce-pos' ), array( 'status' => 400 ) ) );
		}
		$row['refunded_amount'] = Money::format( $refunded );
		$row = $this->with_command( $row, $command, $refund_id );
		// Write 2: the handler's allocation replaces the reservation, read back before any paid transition (rule 1). A
		// reopened sale holding money owed back, which this refund returns, completes again on it as a close would.
		$owed = Money::minor( $order->get_total() ) > 0 && in_array( $order->get_status(), self::IN_PROGRESS_STATUSES, true ) && $this->signed_balance( $order, $this->read( $order ) ) < 0;
		try {
			// The command rides the write for its origin (a re-completion names the refunding cashier); put() answers null.
			$this->write( $order, static fn( Ledger_Draft $draft ) => $draft->put( $row ), $owed ? self::MODE_CLOSE : self::MODE_AUTO, $command );
		} catch ( \Throwable $error ) {
			if ( ! $error instanceof Ledger_Persistence_Exception || ! in_array( $error->stage, array( 'paid', 'completion' ), true ) ) {
				return $strand( 'its settle did not land: ' . $error->getMessage() ); // The stored reservation is the strand state.
			}
			// The allocation is stored; the replay, `close` or the sweep finishes the paid transition (rule 1).
			$this->report( $order, sprintf( 'WCPOS refund settled on order #%d, payment %s, but the paid transition after it failed: %s', $order->get_id(), $row['id'], $error->getMessage() ), false );
		}
		try {
			$this->refresh( $order );
			$row = $this->find( $order, $row['id'] ) ?? $row;
		} catch ( \Throwable $error ) {
			unset( $error ); // The settle was read back: the handler's row is what storage holds.
		}
		/**
		 * Fires after an allocation is saved, and again when a pending allocation settles
		 * (succeeded or failed) through settle_allocation(). $amount is the allocation's
		 * amount on this row. Listeners read the allocation's status from $row['refunds'].
		 *
		 * @param WC_Order        $order  Order object.
		 * @param array           $row    Payment row.
		 * @param \WC_Order_Refund $refund Refund object.
		 * @param string          $amount Allocation amount on this row.
		 *
		 * @hook wcpos_refund_allocated
		 */
		try {
			do_action( 'wcpos_refund_allocated', $order, $row, $refund, Money::format( $saved ) );
			do_action_deprecated( 'woocommerce_pos_refund_allocated', array( $order, $row, $refund, Money::format( $saved ) ), '2.0.0', 'wcpos_refund_allocated' );
		} catch ( \Throwable $error ) {
			// The allocation is stored; a listener's throw must not reach WooCommerce's deleting catch (rule 8).
			$this->report( $order, sprintf( 'WCPOS refund #%d allocated on order #%d, but a woocommerce_pos_refund_allocated listener threw: %s', $refund_id, $order->get_id(), $error->getMessage() ) );
		}
		return $row;
	}

	/**
	 * Return one WooCommerce refund across legs, in the order given, under the order lock against a fresh read.
	 * Stops at the first refused leg. When that is the first leg nothing moved, and its error is the answer (the
	 * caller lets WooCommerce delete the refund); after a returned leg the money stands and the rest is owed.
	 *
	 * @param WC_Order $order     Parent order.
	 * @param int      $refund_id WooCommerce refund ID.
	 * @param array    $legs      Legs, each `payment_id` and `amount`; any other key passes through to its outcome.
	 * @return array|WP_Error `returned`: legs with the allocation's `status` (succeeded|pending), `provider_ref` and
	 *                        `recorded_amount` (what the handler recorded, which may differ from the requested `amount`);
	 *                        `failed`: the refused leg with its `error` message, or null; `skipped`: legs never
	 *                        attempted. WP_Error: the lock, or the first leg, was refused.
	 */
	public function refund_legs( WC_Order $order, int $refund_id, array $legs ) {
		return Order_Lock::instance()->with_fresh_order(
			$order,
			function () use ( $order, $refund_id, $legs ) {
				$legs     = array_values( $legs );
				$returned = array();
				foreach ( $legs as $index => $leg ) {
					$row = $this->refund( $order, (string) $leg['payment_id'], $refund_id, (string) $leg['amount'] );
					if ( is_wp_error( $row ) ) {
						if ( array() === $returned ) {
							return $row;
						}
						$leg['error'] = $row->get_error_message();
						return array(
							'returned' => $returned,
							'failed'   => $leg,
							'skipped'  => array_slice( $legs, $index + 1 ),
						);
					}
					foreach ( $row['refunds'] ?? array() as $allocation ) {
						if ( (int) $allocation['id'] === $refund_id ) {
							$leg['status']          = (string) $allocation['status'];
							$leg['provider_ref']    = $allocation['provider_ref'] ?? null;
							$leg['recorded_amount'] = (string) $allocation['amount']; // A handler may record other than `amount`.
						}
					}
					$returned[] = $leg;
				}
				return array(
					'returned' => $returned,
					'failed'   => null,
					'skipped'  => array(),
				);
			}
		);
	}

	/**
	 * A refund whose answer storage does not hold, marked for a human in one log line and one order note (a comment
	 * row, written by its own query). Sent (the provider was, or may have been, asked): the reservation is written
	 * again in case the failed write took it, and the stored row is the answer, never an error (Pro's hook would throw
	 * and WooCommerce delete the refund; spec §7.16). Not sent: a refusal whose withdrawal did not land.
	 *
	 * @param WC_Order $order   Order object.
	 * @param array    $held    The reserved row (sent), or the row before the reservation.
	 * @param array    $reserve The reservation.
	 * @param string   $cause   What happened.
	 * @param bool     $sent    Whether the provider was (or may have been) asked.
	 */
	private function strand( WC_Order $order, array $held, array $reserve, string $cause, bool $sent = true ): array {
		$this->report( $order, sprintf( 'WCPOS refund #%d of %s on order #%d, payment %s: %s.', $reserve['id'], $reserve['amount'], $order->get_id(), $held['id'], $sent ? $cause . '; the allocation stays pending until it is confirmed with the provider' : $cause ) );
		/* translators: 1: refund ID, 2: amount with currency, 3: payment method ID */
		$note = $sent ? __( 'WCPOS: refund #%1$d for %2$s was sent to %3$s; confirm it with the provider before retrying.', 'woocommerce-pos' ) : __( 'WCPOS: refund #%1$d for %2$s did not go through %3$s but its reservation could not be removed; check the payment before retrying.', 'woocommerce-pos' );
		try {
			$order->add_order_note( sprintf( $note, $reserve['id'], $reserve['amount'] . ' ' . $order->get_currency(), $held['method_id'] ) );
		} catch ( \Throwable $error ) {
			// Note hooks run inside add_order_note(); their throw must not escape refund() (rule 8).
			$this->report( $order, sprintf( 'WCPOS refund #%d on order #%d: its order note failed: %s', $reserve['id'], $order->get_id(), $error->getMessage() ) );
		}
		if ( ! $sent ) {
			return $held;
		}
		try {
			$written = $this->write( $order, static fn( Ledger_Draft $draft ) => $draft->put( $held ), self::MODE_HOLD );
			$this->refresh( $order );
			return $this->find_in_rows( $written->rows, $held['id'] ) ?? $held;
		} catch ( \Throwable $error ) {
			$this->report( $order, sprintf( 'WCPOS refund #%d of %s on order #%d, payment %s: storage will not keep the reservation; the provider may have refunded with no allocation stored.', $reserve['id'], $reserve['amount'], $order->get_id(), $held['id'] ) );
			return $held;
		}
	}

	/**
	 * Take a reservation back out (no money moved): the row as it was before it, without the command's entry. A
	 * withdrawal that does not land is marked; the refusal is the answer either way.
	 *
	 * @param WC_Order $order   Order object.
	 * @param array    $row     The row before the reservation.
	 * @param array    $reserve The reservation.
	 * @param WP_Error $answer  The refusal to answer.
	 */
	private function withdraw( WC_Order $order, array $row, array $reserve, WP_Error $answer ): WP_Error {
		try {
			$this->write( $order, static fn( Ledger_Draft $draft ) => $draft->put( $row ), self::MODE_HOLD );
			$this->refresh( $order );
		} catch ( \Throwable $error ) {
			$this->strand( $order, $row, $reserve, 'it was refused (' . $answer->get_error_code() . '), but its reservation could not be withdrawn; the allocation stays pending until it is confirmed with the provider', false );
		}
		return $answer;
	}

	/**
	 * Log on the refund path, never throwing: a logger that throws is swallowed.
	 *
	 * @param WC_Order $order   Order object.
	 * @param string   $message Message.
	 * @param bool     $error   Error level, else warning.
	 */
	private function report( WC_Order $order, string $message, bool $error = true ): void {
		try {
			if ( $error ) {
				Logger::error( $message, array( 'order_id' => $order->get_id() ) );
			} else {
				Logger::warning( $message, array( 'order_id' => $order->get_id() ) );
			}
		} catch ( \Throwable $ignored ) {
			unset( $ignored ); // Nothing left to tell; the refund's answer stands.
		}
	}

	/**
	 * Append a leg the Ledger did not open: money a WooCommerce gateway already took
	 * (payment_complete(), the order-pay page), or a provider attempt started outside
	 * the POS. It does no balance check and no handler call. The caller decides that
	 * the payment is not already represented, with an optional locked identity recheck.
	 * One write(), so order meta the caller staged rides its S1 with the row.
	 *
	 * @param WC_Order      $order    Order object.
	 * @param array         $row      Payment row.
	 * @param bool          $derive   Whether to project payment state.
	 * @param callable|null $identity Whether a stored row already represents this payment.
	 * @throws Ledger_Persistence_Exception When the order lock cannot be acquired or a step of the write does not land.
	 * @return array|WP_Error
	 */
	public function adopt( WC_Order $order, array $row, bool $derive = true, ?callable $identity = null ) {
		$id = strtolower( (string) ( $row['id'] ?? '' ) );
		if ( ! Pos_Uuid::is_uuid( $id ) ) {
			return $this->invalid( __( 'Payment id must be a UUID.', 'woocommerce-pos' ) );
		}
		$lock = Order_Lock::instance();
		if ( ! $lock->acquire( $order->get_id() ) ) {
			throw new Ledger_Persistence_Exception( 'WCPOS payment ledger is locked.' );
		}
		try {
			if ( ! wc_get_order( $order->get_id() ) instanceof WC_Order ) {
				throw new Ledger_Persistence_Exception( 'WCPOS payment order no longer exists.' );
			}
			// Check identity against storage under the lock: a concurrent callback may have minted it.
			foreach ( null === $identity ? array() : ( $this->stored( $order->get_id(), false )['payments'] ?? array() ) as $existing ) {
				if ( $identity( $existing ) ) {
					return $existing;
				}
			}
			$rows = $this->read( $order );
			$stored = $this->find_in_rows( $rows, $id );
			if ( $stored ) {
				return new WP_Error(
					'wcpos_payment_conflict',
					__( 'Payment id conflicts with an existing payment.', 'woocommerce-pos' ),
					array(
						'status'  => 409,
						'payment' => self::to_wire( $stored ),
					)
				);
			}
			$row['id'] = $id;
			// Meta the caller staged on its order rides the write's S1 with the row.
			$this->write(
				$order,
				function ( Ledger_Draft $draft ) use ( $order, $row ): void {
					$this->carry_staged_meta( $order, $draft->order() );
					$draft->put( $row );
				},
				$derive ? self::MODE_AUTO : self::MODE_HOLD
			);
			$this->refresh( $order );
			return $this->find( $order, $id );
		} finally {
			$lock->release( $order->get_id() );
		}
	}

	/**
	 * Apply a provider's later answer to a pending refund allocation. A final answer
	 * (succeeded, failed) sets the allocation's status and reference, recomputes
	 * refunded_amount, and fires wcpos_refund_allocated again. A pending
	 * answer only records a reference the allocation does not have yet. An allocation
	 * that is no longer pending, or does not exist, is returned unchanged. The caller
	 * holds the order lock and has re-read the order's meta.
	 *
	 * @param WC_Order    $order        Order object.
	 * @param string      $id           Payment ID.
	 * @param int         $refund_id    WooCommerce refund ID.
	 * @param string      $status       Provider allocation status.
	 * @param string|null $provider_ref Provider reference, if answered.
	 * @param array       $events       Redacted cashier-log events.
	 * @return array|WP_Error
	 */
	public function settle_allocation( WC_Order $order, string $id, int $refund_id, string $status, ?string $provider_ref = null, array $events = array() ) {
		if ( ! in_array( $status, array( 'pending', 'succeeded', 'failed' ), true ) ) {
			return $this->invalid( __( 'Refund status is invalid.', 'woocommerce-pos' ) );
		}
		$row = $this->find( $order, $id );
		if ( ! $row ) {
			return $this->not_found();
		}
		$answered = null !== $provider_ref && '' !== $provider_ref ? $provider_ref : null;
		// The answer applied to a row: null when it changes nothing (no pending allocation, or a reference it already has).
		$settle = static function ( array $row ) use ( $refund_id, $status, $answered, $events ): ?array {
			foreach ( $row['refunds'] ?? array() as $i => $allocation ) {
				if ( (int) $allocation['id'] !== $refund_id || 'pending' !== ( $allocation['status'] ?? '' ) ) {
					continue;
				}
				if ( 'pending' === $status ) {
					if ( null === $answered || ! in_array( $allocation['provider_ref'] ?? null, array( null, '' ), true ) ) {
						return null;
					}
					$row['refunds'][ $i ]['provider_ref'] = $answered;
				} else {
					$row['refunds'][ $i ]['status']       = $status;
					$row['refunds'][ $i ]['provider_ref'] = $answered ?? ( $allocation['provider_ref'] ?? null );
					$row['refunded_amount']               = Money::format( self::refunded_total( $row ) );
				}
				$row['events'] = array_merge( $row['events'] ?? array(), $events );
				return $row;
			}
			return null;
		};
		$pending = current( array_filter( $row['refunds'] ?? array(), static fn( $allocation ) => (int) $allocation['id'] === $refund_id && 'pending' === ( $allocation['status'] ?? '' ) ) );
		if ( null === $settle( $row ) ) {
			return $row;
		}
		$this->write(
			$order,
			static function ( Ledger_Draft $draft ) use ( $id, $settle ): void {
				$settled = $settle( (array) $draft->row( $id ) );
				if ( null !== $settled ) {
					$draft->put( $settled );
				}
			},
			self::MODE_HOLD
		);
		$this->refresh( $order );
		$row = $this->find( $order, $id ) ?? $row;
		if ( 'pending' !== $status ) {
			$refund = wc_get_order( $refund_id );
			if ( $refund instanceof \WC_Order_Refund && $refund->get_parent_id() === $order->get_id() ) {
				do_action( 'wcpos_refund_allocated', $order, $row, $refund, Money::format( Money::minor( $pending['amount'] ) ) );
				do_action_deprecated( 'woocommerce_pos_refund_allocated', array( $order, $row, $refund, Money::format( Money::minor( $pending['amount'] ) ) ), '2.0.0', 'wcpos_refund_allocated' );
			}
		}
		return $row;
	}

	/**
	 * Pending and succeeded allocations reserve the leg. A failed one releases its
	 * amount. Minor units, never negative. A corrected row and an R- carry no refund capacity: the money moved to R+.
	 *
	 * @param array $row Payment row.
	 */
	public static function available_for_refund( array $row ): int {
		if ( ! empty( $row['reverses'] ) || ! empty( $row['corrected_by'] ) ) {
			return 0;
		}
		return max( 0, Money::minor( $row['amount'] ?? 0 ) - self::reserved_total( $row ) );
	}

	/**
	 * Append cashier-log events to one leg (capped at EVENTS_MAX, newest kept).
	 * Events are already redacted by the caller.
	 *
	 * @param WC_Order $order  Order object.
	 * @param string   $id     Payment ID.
	 * @param array    $events Redacted cashier-log events.
	 */
	public function append_events( WC_Order $order, string $id, array $events ): void {
		if ( ! $events ) {
			return;
		}
		if ( ! $this->find( $order, $id ) ) {
			return;
		}
		$this->write(
			$order,
			static function ( Ledger_Draft $draft ) use ( $id, $events ): void {
				$row = $draft->row( $id );
				if ( $row ) {
					$row['events'] = array_merge( $row['events'] ?? array(), $events );
					$draft->put( $row );
				}
			},
			self::MODE_HOLD
		);
		$this->refresh( $order );
	}

	/**
	 * Store a capture refusal on a pending or authorized row that has none yet.
	 *
	 * @param WC_Order $order Order, read under the lock.
	 * @param string   $id    Payment id, lower case.
	 * @param array    $mark ['code' => string, 'message' => string, 'at' => ISO 8601 GMT, 'detail' => mixed, optional].
	 */
	public function mark_capture_veto( WC_Order $order, string $id, array $mark ): void {
		$this->write(
			$order,
			static function ( Ledger_Draft $draft ) use ( $id, $mark ): void {
				$row = $draft->row( $id );
				if ( $row && in_array( $row['status'], array( 'pending', 'authorized' ), true ) && null === self::capture_veto( $row ) ) {
					$row[ self::CAPTURE_VETO_KEY ] = $mark;
					$draft->put( $row );
				}
			},
			self::MODE_HOLD
		);
		$this->refresh( $order );
	}

	/**
	 * Shared record/intent identity and money validation.
	 *
	 * @param WC_Order $order Order object.
	 * @param array    $input Payment input.
	 * @return array|WP_Error
	 */
	private function validate_input( WC_Order $order, array $input ) {
		if ( ! Pos_Uuid::is_uuid( $input['id'] ?? null ) ) {
			return $this->invalid( __( 'Payment id must be a UUID.', 'woocommerce-pos' ) );
		}
		if ( ! isset( $input['amount'] ) || ! is_scalar( $input['amount'] ) ) {
			return $this->invalid( __( 'Payment amount must be positive.', 'woocommerce-pos' ) );
		}
		$amount = wc_format_decimal( $input['amount'], wc_get_price_decimals() );
		if ( '' === $amount || ! is_numeric( $amount ) || Money::minor( $amount ) <= 0 ) {
			return $this->invalid( __( 'Payment amount must be positive.', 'woocommerce-pos' ) );
		}
		$amount   = Money::normalize( $amount );
		$currency = isset( $input['currency'] ) ? (string) $input['currency'] : $order->get_currency();
		if ( $currency !== $order->get_currency() ) {
			return $this->invalid( __( 'Payment currency must match the order.', 'woocommerce-pos' ) );
		}
		return array( $amount, $currency );
	}

	/**
	 * Shared record/intent method lookup and missing-method error.
	 *
	 * @param string $id Gateway ID.
	 * @return array|WP_Error
	 */
	private function validate_method( string $id ) {
		$descriptor = Descriptor_Builder::instance()->get( $id );
		return $descriptor ? $descriptor : new WP_Error( 'wcpos_payment_method_not_found', __( 'Payment method not found.', 'woocommerce-pos' ), array( 'status' => 404 ) );
	}

	/**
	 * Replay the stored row, rejecting conflicting immutable fields.
	 *
	 * @param WC_Order $order    Order object.
	 * @param array    $stored   Stored row.
	 * @param array    $input    Requested row.
	 * @param string   $amount   Normalized amount.
	 * @param string   $currency Order currency.
	 * @return array|WP_Error
	 */
	private function replay( WC_Order $order, array $stored, array $input, string $amount, string $currency ) {
		// routes.md §4.3 makes `amount` immutable "outside a tip adjustment": an on-reader
		// tip rewrites the row's amount at capture, so a replay of the original call is
		// compared against the leg the cashier actually sent, not the tipped total.
		$stored_amount = isset( $stored['amount'] ) ? (string) $stored['amount'] : null;
		if ( null !== $stored_amount && null !== ( $stored['tip'] ?? null ) ) {
			$stored_amount = Money::format( Money::minor( $stored_amount ) - Money::minor( $stored['tip'] ) );
		}
		$comparable = array(
			'method_id' => $stored['method_id'] ?? null,
			'amount'    => $stored_amount,
			'currency'  => $stored['currency'] ?? null,
		);
		$requested = array(
			'method_id' => (string) ( $input['method_id'] ?? '' ),
			'amount'    => $amount,
			'currency'  => $currency,
		);
		if ( Pos_Uuid::is_uuid( $input['register_id'] ?? null ) ) {
			$comparable['register_id'] = $stored['register_id'] ?? null;
			$requested['register_id'] = strtolower( $input['register_id'] );
		}
		foreach ( $requested as $field => $value ) {
			if ( $comparable[ $field ] !== $value ) {
				// Same id, another body: one code across the command family (spec §7 decision 12).
				return new WP_Error(
					'wcpos_command_conflict',
					__( 'Payment id conflicts with an existing payment.', 'woocommerce-pos' ),
					array(
						'status' => 422,
						'payment' => self::to_wire( $stored ),
					)
				);
			}
		}
		$refusal = $this->refusal_error( $stored, $order );
		return $refusal ? $refusal : $stored;
	}

	/**
	 * Rebuild a stored payment refusal, including provider amount mismatches.
	 *
	 * @param array    $row   Payment row.
	 * @param WC_Order $order Order object.
	 */
	public function refusal_error( array $row, WC_Order $order ): ?WP_Error {
		$reason = 'failed' === ( $row['status'] ?? '' ) ? ( $row['failure_reason'] ?? '' ) : '';
		$messages = array(
			'order_already_paid'     => __( 'The order is already paid.', 'woocommerce-pos' ),
			'amount_exceeds_balance' => __( 'Payment amount exceeds the order balance.', 'woocommerce-pos' ),
			'amount_mismatch'        => __( 'Provider-confirmed amount or currency does not match the payment.', 'woocommerce-pos' ),
			'payment_in_flight'      => __( 'Another payment is already in progress on this order.', 'woocommerce-pos' ),
		);
		if ( ! isset( $messages[ $reason ] ) ) {
			return null;
		}
		$data = array(
			'status' => 'amount_exceeds_balance' === $reason ? 400 : 409,
			'payment' => self::to_wire( $row ),
			'order' => $this->summary( $order ),
		);
		if ( 'payment_in_flight' === $reason ) {
			// Name the newest leg that is actually blocking: one not already being cancelled,
			// falling back to a cancelling one only when nothing else is live.
			$blocking = null;
			foreach ( $this->read( $order ) as $live ) {
				if ( ! in_array( $live['status'], array( 'pending', 'authorized' ), true ) ) {
					continue;
				}
				$live_cancelling     = ! empty( $live['void_requested_at'] );
				$blocking_cancelling = null !== $blocking && ! empty( $blocking['void_requested_at'] );
				if ( null === $blocking || ( $blocking_cancelling && ! $live_cancelling ) || ( $blocking_cancelling === $live_cancelling && strtotime( $live['created_at_gmt'] ) >= strtotime( $blocking['created_at_gmt'] ) ) ) {
					$blocking = $live;
				}
			}
			if ( $blocking ) {
				$data['payment_id'] = $blocking['id'];
			}
		}
		return new WP_Error( 'wcpos_' . $reason, $messages[ $reason ], $data );
	}

	/**
	 * What may happen to the sale now, and what money is in motion on it: one read of the order,
	 * valid until it is next saved. The push lane and the money-command routes translate it into
	 * their own refusals (ADR 0040 rules 3 and 4).
	 *
	 * @param WC_Order $order Order object, read under the caller's order lock.
	 */
	public function sale_state( WC_Order $order ): Sale_State {
		return new Sale_State( $order, $this->read( $order ) );
	}

	/**
	 * A closed sale takes no new tender (spec §4.2): a new row is accepted only while the sale is open
	 * (editable, in progress, or awaiting a sent submit). A completed sale whose signed balance went
	 * positive through a refund is reopened first, so the money lands on an open sale and completes it
	 * again. Replays and the commands on an existing row never ask.
	 *
	 * @param WC_Order $order Order object.
	 */
	public function accepts_tender( WC_Order $order ): ?WP_Error {
		$state = $this->sale_state( $order );
		if ( $state->takes_tender() ) {
			return null;
		}
		if ( $state->already_paid() ) {
			return new WP_Error(
				'wcpos_order_already_paid',
				__( 'The order is already paid.', 'woocommerce-pos' ),
				array(
					'status' => 409,
					'order'  => $this->summary( $order ),
				)
			);
		}
		return $this->invalid_transition();
	}

	/**
	 * Close a sale (ADR 0040 rule 1, D2): move no money, re-derive, and complete it when the signed
	 * balance covers the total, or the total is zero — the way a reopened sale is completed again
	 * (completion n+1). A sale already paid replays its last completion. Refused while money is in
	 * motion, with `wcpos_balance_outstanding` when uncovered or the total is negative, and
	 * `wcpos_insufficient_stock` when prevent-overselling cannot hold the sale's stock.
	 *
	 * @param WC_Order           $order   Order object, read under the route's order lock.
	 * @param Money_Command|null $command The till's command; its entry names the completion it answered.
	 * @return array|WP_Error `{ order: summary, completion: { n, id } }`.
	 * @throws Ledger_Persistence_Exception Retryable: the replay of the same command heals from storage.
	 */
	public function close( WC_Order $order, ?Money_Command $command = null ) {
		$rows  = $this->read( $order );
		$state = new Sale_State( $order, $rows );
		// A standing completion is replayed whatever its status (a merchant's POS status may be on-hold).
		// A sale paid before the history existed stands too: it replays with no completion to name.
		if ( $state->stands() ) {
			$standing = fn( WC_Order $read, array $held ): array => $this->closed( $read, $held, Completion_History::of( $read )->standing() ?? false );
			if ( null === $command ) {
				return $standing( $order, $rows );
			}
			// The answer, and the entry naming its completion, are what stands after the write's own heal; nothing moves.
			$answer = $this->write( $order, static fn( Ledger_Draft $draft ): array => $standing( $draft->order(), $draft->rows() ), self::MODE_HOLD, $command )->answer;
			$this->refresh( $order );
			return $answer;
		}
		if ( ! $state->open() ) {
			return $this->invalid_transition(); // Never completed, or its completion was reopened (a cancel).
		}
		$motion = $state->in_motion();
		if ( null !== $motion ) {
			return $this->in_flight( $order, null !== $motion['payment_id'] ? array( 'payment_id' => $motion['payment_id'] ) : array( 'attempt_id' => $motion['attempt_id'] ) );
		}
		if ( Money::minor( $order->get_total() ) < 0 || $this->signed_balance( $order, $rows ) > 0 ) {
			return new WP_Error(
				'wcpos_balance_outstanding',
				__( 'The order is not covered by its payments.', 'woocommerce-pos' ),
				array(
					'status' => 409,
					'order' => $this->summary( $order, $rows ),
				)
			);
		}
		// Prevent-overselling holds the sale's stock before it completes, as record and intent do (§4.8);
		// a paid or stock-reduced order (a reopened sale) is skipped by validate_checkout().
		$held = Stock_Validator::instance()->validate_checkout( $order );
		if ( is_wp_error( $held ) ) {
			return $held;
		}
		// The entry rides S1 owing the paid transition; S3 names the completion it answered (§5.2).
		$written = $this->write( $order, null === $command ? null : static fn(): bool => true, self::MODE_CLOSE, $command );
		$this->refresh( $order );
		return $this->closed( $written->order, $written->rows, $written->completion ?? false );
	}

	/**
	 * Re-read a caller's order object after a write, so it answers from storage as save() leaves it.
	 *
	 * @param WC_Order $order The caller's order.
	 */
	private function refresh( WC_Order $order ): void {
		Order_Meta_Store::forget_datastore_cache( $order->get_id() );
		$order->get_data_store()->read( $order );
		$order->read_meta_data( true );
		// Its items too (a tip fee the write added): WooCommerce reads them again on the next get_items().
		self::reflect_property( \WC_Abstract_Order::class, 'items' )->setValue( $order, array() );
	}

	/**
	 * Reflect a protected WooCommerce property so it can be read or written.
	 *
	 * PHP 7.4 needs setAccessible() for a protected member; it is a no-op since 8.1 and deprecated in 8.5.
	 *
	 * @param string $class Declaring class.
	 * @param string $name  Property name.
	 */
	private static function reflect_property( string $class, string $name ): \ReflectionProperty {
		$property = new \ReflectionProperty( $class, $name );
		if ( PHP_VERSION_ID < 80100 ) {
			$property->setAccessible( true );
		}
		return $property;
	}

	/**
	 * The row with the command's entry, when there is a command and the row does not hold it yet.
	 *
	 * @param array              $row     Payment row.
	 * @param Money_Command|null $command The till's command; null for callers without one.
	 * @param mixed              $ref     The refund id a refund allocated.
	 */
	private function with_command( array $row, ?Money_Command $command, $ref = null ): array {
		return null === $command ? $row : Command_Log::with_on_row( $row, $command->id(), Command_Log::entry( $command->fp(), $command->kind(), $ref ) );
	}

	/**
	 * The close answer: the order summary and the completion it stands on.
	 *
	 * @param WC_Order    $order Order object.
	 * @param array       $rows  Payment rows.
	 * @param array|false $entry Latest completion entry, if any.
	 */
	private function closed( WC_Order $order, array $rows, $entry ): array {
		return array(
			'order'      => $this->summary( $order, $rows ),
			'completion' => is_array( $entry ) ? array(
				'n'  => (int) $entry['n'],
				'id' => (string) $entry['id'],
			) : null,
		);
	}

	/**
	 * Money in motion refuses a close.
	 *
	 * @param WC_Order $order Order object.
	 * @param array    $named The payment or attempt in motion.
	 */
	private function in_flight( WC_Order $order, array $named ): WP_Error {
		return new WP_Error( 'wcpos_payment_in_flight', __( 'Another payment is already in progress on this order.', 'woocommerce-pos' ), array_merge( array( 'status' => 409 ), $named, array( 'order' => $this->summary( $order ) ) ) );
	}

	/**
	 * Refresh one row through its capture-mode handler.
	 *
	 * @param WC_Order $order Order object.
	 * @param string   $id    Payment ID.
	 *
	 * @return array|\WP_Error
	 */
	public function status( WC_Order $order, string $id ) {
		$rows = $this->read( $order );
		$row  = $this->find_in_rows( $rows, strtolower( $id ) );
		if ( ! $row ) {
			return $this->not_found();
		}
		$handler = Capture_Mode_Registry::instance()->resolve( (string) ( $row['capture_mode'] ?? '' ), isset( $row['provider'] ) ? (string) $row['provider'] : null );
		if ( ! $handler ) {
			return $this->unsupported();
		}
		$new = $handler->status( $row );
		if ( is_wp_error( $new ) ) {
			return $new;
		}
		$prompt = isset( $new['prompt'] ) && is_array( $new['prompt'] ) ? $new['prompt'] : null;
		unset( $new['prompt'] );
		$result = $this->apply_result( $order, $id, $new );
		if ( ! is_wp_error( $result ) && null !== $prompt ) {
			$result['prompt'] = $prompt;
		}
		return $result;
	}

	/**
	 * Void a pending or authorized row — or a captured manual row.
	 *
	 * A manual (cash, dummy card) row is captured the moment it is recorded, so
	 * cancelling a split mid-way has to void a captured row: the cashier hands the
	 * cash back and nothing at a provider needs reversing (wcpos/roadmap#107 rule 6).
	 * Provider-captured rows are never voided; they are refunded.
	 *
	 * @param WC_Order           $order   Order object.
	 * @param string             $id      Payment ID.
	 * @param string             $reason  Void reason.
	 * @param Money_Command|null $command The till's command; null (Pro's callers) stores no entry.
	 *
	 * @return array|\WP_Error
	 */
	public function void( WC_Order $order, string $id, string $reason, ?Money_Command $command = null ) {
		$rows = $this->read( $order );
		$row  = $this->find_in_rows( $rows, strtolower( $id ) );
		if ( ! $row ) {
			return $this->not_found();
		}
		if ( ! $this->is_voidable( $row, $order ) ) {
			return $this->invalid_transition();
		}
		$handler = Capture_Mode_Registry::instance()->resolve( (string) ( $row['capture_mode'] ?? '' ), isset( $row['provider'] ) ? (string) $row['provider'] : null );
		if ( ! $handler ) {
			return $this->unsupported();
		}
		$new = $handler->void( $row, $reason );
		if ( is_wp_error( $new ) ) {
			return $new;
		}
		// A server-mode cancel is a request: the handler may answer with the row still
		// pending (void_requested_at set), or captured if the reader finished first — so
		// the result takes the same verification and persistence as every other write.
		$applied = $this->apply_result( $order, $row['id'], $new, true, $command );
		if ( is_wp_error( $applied ) ) {
			return $applied;
		}
		if ( 'voided' === $applied['status'] ) {
			$order->add_order_note(
				'' === $reason
					/* translators: %s: payment row uuid. */
					? sprintf( __( 'WCPOS payment %s voided.', 'woocommerce-pos' ), $row['id'] )
					/* translators: 1: payment row uuid, 2: void reason given by the cashier. */
					: sprintf( __( 'WCPOS payment %1$s voided: %2$s', 'woocommerce-pos' ), $row['id'], $reason )
			);
			Logger::log( sprintf( 'WCPOS payment %s voided on order #%d: %s %s%s', $row['id'], $order->get_id(), $row['amount'], $row['currency'], '' === $reason ? '' : ': ' . $reason ) );
			do_action( 'wcpos_payment_voided', $order, $row, $applied, $reason );
			do_action_deprecated( 'woocommerce_pos_payment_voided', array( $order, $row, $applied, $reason ), '2.0.0', 'wcpos_payment_voided' );
		}
		return $applied;
	}

	/**
	 * Whether a tender may be corrected: never while a fiscal module is active, where a signed
	 * correction document is the regime's own job (#3647).
	 */
	public static function tender_correction_available(): bool {
		/**
		 * Filters whether a fiscal module is active. While it is, tender correction is refused and not advertised.
		 *
		 * @since 2.0.5
		 * @hook wcpos_fiscal_module_active
		 *
		 * @param bool $active Whether a fiscal module is active.
		 */
		return ! (bool) apply_filters( 'wcpos_fiscal_module_active', false );
	}

	/**
	 * Correct a captured manual row's tender (#3647): append R- (the row's money out of its method) and R+
	 * (the same money on the target method) in one write, never editing the row. The pair nets to zero, so
	 * paid, balance, status and completions do not move. The target is any POS-enabled method but stored value;
	 * R+ is always a manual, provider-free row, and on a target that is not a plain manual method it carries
	 * `unverified`: the money was recorded by hand and no provider confirmed it.
	 *
	 * @param WC_Order           $order     Order object.
	 * @param string             $id        Payment ID.
	 * @param string             $method_id Target payment method.
	 * @param Money_Command|null $command   The till's command; its entry rides the corrected row.
	 * @param string             $reference Optional reference the cashier gave (a slip or provider id), stored on R+.
	 * @return array|WP_Error R+, or the refusal.
	 */
	public function correct( WC_Order $order, string $id, string $method_id, ?Money_Command $command = null, string $reference = '' ) {
		if ( ! self::tender_correction_available() ) {
			return new WP_Error( 'wcpos_tender_correction_unavailable', __( 'Tender correction is not available while a fiscal module is active.', 'woocommerce-pos' ), array( 'status' => 403 ) );
		}
		$rows = $this->read( $order );
		$row  = $this->find_in_rows( $rows, strtolower( $id ) );
		if ( ! $row ) {
			return $this->not_found();
		}
		$target    = Descriptor_Builder::instance()->get( $method_id );
		$increment = $target['defaults']['rounding']['increment'] ?? null;
		$step      = Money::minor( $increment );
		// In this order; the voidable rule is the void path's own, so the two never both refuse a captured row.
		$checks = array(
			'not_captured'           => fn() => 'captured' !== $row['status'],
			'voidable'               => fn() => $this->is_voidable( $row, $order ),
			'is_reversal'            => fn() => ! empty( $row['reverses'] ),
			'already_corrected'      => fn() => in_array( $row['id'], self::reversed_ids( $rows ), true ),
			// Any refund on the order, allocated to a row or not: the app's refunds route never allocates.
			'refunded'               => fn() => ! empty( $row['refunds'] ) || $order->get_refunds(),
			'provider_row'           => fn() => 'manual' !== ( $row['capture_mode'] ?? '' ) || 'app' !== ( $row['source'] ?? '' ) || ! empty( $row['provider'] ),
			'method_invalid'         => fn() => null === $target || ! $target['pos_enabled'] || 'stored_value' === $target['kind'],
			'same_method'            => fn() => $target['id'] === $row['method_id'],
			// Never re-rounded: the money taken is the money moved. A step under one minor unit (0.05 on a 0-decimal store)
			// never refuses: every stored amount is whole minor units, so already a multiple of it.
			'off_rounding_increment' => fn() => null !== $increment && $step > 0 && 0 !== Money::minor( $row['amount'] ) % $step,
		);
		foreach ( $checks as $reason => $refused ) {
			if ( $refused() ) {
				$data = array(
					'status' => 422,
					'reason' => $reason,
				);
				if ( 'off_rounding_increment' === $reason ) {
					$data += array(
						'increment' => $increment,
						'amount'    => $row['amount'],
					);
				}
				return new WP_Error( 'wcpos_payment_not_correctable', __( 'This payment cannot be corrected.', 'woocommerce-pos' ), $data );
			}
		}
		$plain     = null === $target['capture']['provider'] && in_array( 'manual', array_column( $target['capture']['modes'], 'mode' ), true );
		$reference = mb_substr( sanitize_text_field( $reference ), 0, self::CORRECTION_REFERENCE_MAX );
		$now       = gmdate( 'c' );
		$leg       = array(
			'source'          => 'app',
			'order_id'        => $order->get_id(),
			'provider'        => null,
			'capture_mode'    => 'manual',
			'currency'        => $row['currency'],
			'status'          => 'captured',
			'entry'           => 'tender_correction',
			'register_id'     => $row['register_id'] ?? null,
			'session_id'      => $row['session_id'] ?? null,
			'store_id'        => $row['store_id'] ?? null,
			'cashier_id'      => get_current_user_id(),
			'created_at_gmt'  => $now,
			'captured_at_gmt' => $now,
		);
		$back  = Money::format( -Money::minor( $row['amount'] ) );
		$minus = array_merge(
			$leg,
			array(
				'id'        => wp_generate_uuid4(),
				'method_id' => $row['method_id'],
				'kind'      => $row['kind'],
				'amount'    => $back,
				'tendered'  => $back,
				'reverses'  => $row['id'],
			)
		);
		$plus  = array_merge(
			$leg,
			array(
				'id'        => wp_generate_uuid4(),
				'method_id' => $target['id'],
				'kind'      => $target['kind'],
				'amount'    => $row['amount'],
				'tendered'  => $row['amount'],
				'corrects'  => $row['id'],
			),
			// The money was recorded by hand and no provider confirmed it; the mark is permanent.
			$plain ? array() : array( 'unverified' => true ),
			'' === $reference ? array() : array( 'reference' => $reference )
		);
		// One draft: both legs and the corrected row's link to R+ land in the same S1 or none does. The answer is R+; the
		// entry stays on the target row. The link lets available_for_refund() answer 0 for the corrected row alone.
		$this->write(
			$order,
			static function ( Ledger_Draft $draft ) use ( $minus, $plus ): array {
				$draft->put( $minus );
				$draft->put( $plus );
				$draft->put( array_merge( (array) $draft->row( $minus['reverses'] ), array( 'corrected_by' => $plus['id'] ) ) );
				return $plus;
			},
			self::MODE_AUTO,
			$command
		);
		$this->refresh( $order );
		$old = Descriptor_Builder::instance()->get( (string) $row['method_id'] );
		$order->add_order_note(
			'' === $reference
				/* translators: 1: payment row uuid, 2: old payment method title, 3: new payment method title, 4: amount. */
				? sprintf( __( 'WCPOS payment %1$s corrected: %2$s to %3$s (%4$s)', 'woocommerce-pos' ), $row['id'], $old ? $old['title'] : $row['method_id'], $target['title'], $row['amount'] )
				/* translators: 1: payment row uuid, 2: old payment method title, 3: new payment method title, 4: amount, 5: reference the cashier gave. */
				: sprintf( __( 'WCPOS payment %1$s corrected: %2$s to %3$s (%4$s), reference %5$s', 'woocommerce-pos' ), $row['id'], $old ? $old['title'] : $row['method_id'], $target['title'], $row['amount'], $reference )
		);
		Logger::log( sprintf( 'WCPOS payment %s on order #%d corrected from %s to %s (%s %s) by cashier #%d', $row['id'], $order->get_id(), $row['method_id'], $target['id'], $row['amount'], $row['currency'], get_current_user_id() ) );
		/**
		 * Fires after a captured payment's tender was corrected (#3647).
		 *
		 * @since 2.0.5
		 * @hook wcpos_payment_corrected
		 *
		 * @param WC_Order $order The order.
		 * @param array    $row   The corrected row.
		 * @param array    $minus R-, the row's money out of its method.
		 * @param array    $plus  R+, the same money on the target method.
		 */
		do_action( 'wcpos_payment_corrected', $order, $row, $minus, $plus );
		return (array) $this->find( $order, $plus['id'] );
	}

	/**
	 * The rows that say where the money is: the counting rows minus every R- and every row an R- reverses.
	 *
	 * @param array $rows Payment rows.
	 */
	public static function effective_rows( array $rows ): array {
		$reversed = self::reversed_ids( $rows );
		return array_values(
			array_filter(
				$rows,
				static fn( $row ) => in_array( $row['status'] ?? '', self::COUNTING_STATUSES, true ) && empty( $row['reverses'] ) && ! in_array( (string) ( $row['id'] ?? '' ), $reversed, true )
			)
		);
	}

	/**
	 * The R+ a correction of this row wrote, which is a correct command's answer.
	 *
	 * @param array  $rows Payment rows.
	 * @param string $id   The corrected row's id.
	 */
	public static function correction_of( array $rows, string $id ): ?array {
		foreach ( $rows as $row ) {
			if ( 'captured' === ( $row['status'] ?? '' ) && (string) ( $row['corrects'] ?? '' ) === $id ) {
				return $row;
			}
		}
		return null;
	}

	/**
	 * The ids of rows a captured R- reverses.
	 *
	 * @param array $rows Payment rows.
	 * @return string[]
	 */
	private static function reversed_ids( array $rows ): array {
		$reversals = array_filter( $rows, static fn( $row ) => 'captured' === ( $row['status'] ?? '' ) && ! empty( $row['reverses'] ) );
		return array_map( static fn( $row ) => (string) $row['reverses'], array_values( $reversals ) );
	}

	/**
	 * Nothing is paying for the sale any more (no pending, authorized or captured row, and no money in motion:
	 * a sent gateway attempt or its awaiting-customer stamp) and its stock was never reduced: the
	 * prevent-overselling hold goes back to the shelf.
	 *
	 * @param WC_Order $order Order object.
	 */
	private function release_hold_if_idle( WC_Order $order ): void {
		if ( array_filter( $this->read( $order ), static fn( $live ) => in_array( $live['status'] ?? '', self::LIVE_STATUSES, true ) ) || null !== $this->sale_state( $order )->in_motion() ) {
			return;
		}
		if ( ! $order->get_data_store()->get_stock_reduced( $order->get_id() ) ) {
			Stock_Validator::instance()->release_checkout_stock( $order );
		}
	}

	/**
	 * Whether a row may be voided: pending or authorized always; captured only when it is a
	 * manual row on an order still in progress (cancelling a split mid-way) that no completion
	 * has counted. Once a completion counted it, a reopen does not make it voidable again: the
	 * money leaves only through a linked refund (ADR 0040 rule 3).
	 *
	 * @param array    $row   Payment row.
	 * @param WC_Order $order Order object.
	 */
	private function is_voidable( array $row, WC_Order $order ): bool {
		$status = $row['status'] ?? '';
		if ( in_array( $status, array( 'pending', 'authorized' ), true ) ) {
			return true;
		}
		// Voiding one leg of a tender correction, or the row it reversed, would unbalance the order.
		if ( 'tender_correction' === ( $row['entry'] ?? '' ) || in_array( (string) ( $row['id'] ?? '' ), self::reversed_ids( $this->read( $order ) ), true ) ) {
			return false;
		}
		return 'captured' === $status
			&& 'manual' === ( $row['capture_mode'] ?? '' )
			&& in_array( $order->get_status(), self::IN_PROGRESS_STATUSES, true )
			&& ! Completion_History::of( $order )->counted( (string) ( $row['id'] ?? '' ) );
	}

	/**
	 * Apply handler-owned fields while enforcing the one-way lifecycle.
	 *
	 * @param array $row Payment row.
	 * @param array $new Updated payment row.
	 *
	 * @return array|\WP_Error
	 */
	public function apply_transition( array $row, array $new ) {
		$from    = $row['status'] ?? '';
		$to      = $new['status'] ?? $from;
		$allowed = array(
			'pending' => array( 'authorized', 'captured', 'failed', 'voided' ),
			'authorized' => array( 'captured', 'voided' ),
			// captured → voided is gated by is_voidable() (manual row, order in progress).
			'captured' => 'manual' === ( $row['capture_mode'] ?? '' ) ? array( 'voided' ) : array(),
		);
		if ( $to !== $from && ! in_array( $to, $allowed[ $from ] ?? array(), true ) ) {
			return $this->invalid_transition();
		}
		foreach ( array( 'status', 'failure_reason', 'receipt', 'captured_at_gmt', 'transport', 'expires_at', 'refunds', 'events', 'void_requested_at' ) as $field ) {
			if ( array_key_exists( $field, $new ) ) {
				$row[ $field ] = $new[ $field ];
			}
		}
		// Provider references merge: keys the confirmation carries are written, keys it does
		// not carry are kept (a webhook's intent id must never erase the till's reader, action
		// or Pro's own intent), and a null is ignored so no provider has to filter its
		// observation before sending it.
		if ( is_array( $new['provider_refs'] ?? null ) ) {
			$row['provider_refs'] = is_array( $row['provider_refs'] ?? null ) ? $row['provider_refs'] : array();
			foreach ( $new['provider_refs'] as $key => $value ) {
				if ( null !== $value ) {
					$row['provider_refs'][ $key ] = $value;
				}
			}
		}
		// The approval time is write-once: a later capture, void or status answer that
		// carries none (or an invalid one) must not erase the stamp already on the row.
		if ( $this->valid_time( $new['authorized_at_gmt'] ?? null ) ) {
			$row['authorized_at_gmt'] = $this->valid_time( $new['authorized_at_gmt'] );
		}
		return $row;
	}

	/**
	 * The one write of payment rows: lock, fresh read, heal, the change, the rows (S1), the paid transition
	 * (S2), the completion (S3), deferred work, unlock. S2 and S3 are functions of storage, so a retry of the same command
	 * heals a crash between them (ADR 0040, amended). A change breaking a row's invariants (I5) is a LogicException.
	 *
	 * @param WC_Order|int       $order   Order or order id; the write reads its own.
	 * @param callable|null      $change  fn( Ledger_Draft $draft ): mixed. Pure: no provider call, no save, no hook; it
	 *                                    may run twice. Null is a replay: it completes a sale its rows cover only while
	 *                                    a command's entry still owes the paid transition (`Command_Log::OWED`).
	 *                                    A change answering `false` staged nothing.
	 * @param string             $mode    MODE_AUTO, MODE_HOLD (stage only) or MODE_CLOSE (may complete zero or on-hold).
	 * @param Money_Command|null $command The command the change runs for: its entry follows what the change answers
	 *                                    (`Command_Log::stage()`) and lands in S1 with the rows; its origin names the
	 *                                    completion the write makes (S3).
	 * @throws Ledger_Persistence_Exception Retryable; `stage` names the step that failed.
	 */
	public function write( $order, ?callable $change = null, string $mode = self::MODE_AUTO, ?Money_Command $command = null ): Ledger_Written {
		$id   = $order instanceof WC_Order ? $order->get_id() : (int) $order;
		$hook = self::order_hook();
		if ( null !== $hook ) {
			throw Ledger_Persistence_Exception::at( 'lock', esc_html( sprintf( 'WCPOS payment ledger write refused inside %s; defer it.', $hook ) ) );
		}
		$lock = Order_Lock::instance();
		if ( ! $lock->acquire( $id ) ) {
			throw Ledger_Persistence_Exception::at( 'lock', 'WCPOS payment ledger is locked.' );
		}
		$depth = ( self::$writing[ $id ] ?? 0 ) + 1;
		try {
			self::$writing[ $id ] = $depth;
			try {
				$written = $this->locked_write( $id, $change, $mode, $command );
			} finally {
				self::$writing[ $id ] = $depth - 1;
				if ( 1 === $depth ) {
					unset( self::$writing[ $id ] );
				}
			}
			// The outermost write is done, so its deferred work runs as any other caller would, still under the lock.
			if ( 1 === $depth && self::flush( $id ) ) {
				$fresh   = $this->fresh( $id );
				$written = new Ledger_Written( $fresh, $this->read( $fresh ), $written->answer, Completion_History::of( $fresh )->standing() );
			}
			if ( null !== $change ) {
				$this->release_hold_if_idle( $written->order );
			}
			return $written;
		} finally {
			$lock->release( $id );
		}
	}

	/**
	 * Whether a write on this order is running in this request.
	 *
	 * @param int $order_id Order id.
	 */
	public static function is_writing( int $order_id ): bool {
		return isset( self::$writing[ $order_id ] );
	}

	/**
	 * Run work for an order outside every hook: after the outermost write on it, at order-pay's
	 * successful result, or at shutdown. None of the three runs inside a save, transition or payment
	 * hook. For listeners that must write the ledger (I3). A failure is logged and noted on the order
	 * under its label; the flush never throws.
	 *
	 * @param int      $order_id   Order id.
	 * @param callable $work       The work.
	 * @param string   $label      What it is for, as a merchant reads it in the note.
	 * @param bool     $completion Whether it is the order's completion job: it runs after the rest (a mint it must
	 *                             name), and once per flush; a second one queued before it runs is dropped.
	 */
	public static function defer( int $order_id, callable $work, string $label, bool $completion = false ): void {
		if ( ! $completion ) {
			self::$deferred[ $order_id ][] = array( $work, $label );
		} elseif ( ! isset( self::$completions[ $order_id ] ) ) {
			self::$completions[ $order_id ] = array( $work, $label );
		}
		if ( ! has_action( 'shutdown', array( __CLASS__, 'flush_all' ) ) ) {
			add_action( 'shutdown', array( __CLASS__, 'flush_all' ), 10, 0 );
			// Priority 0: while the order-pay window is still open (the passthrough closes it at 1), so the
			// completion a deferred mint stamps reads the till as its origin, as it did inside the hook.
			add_filter( 'woocommerce_payment_successful_result', array( __CLASS__, 'flush_result' ), 0, 2 );
		}
	}

	/** Run every order's deferred work, including work a job defers for another order (shutdown). */
	public static function flush_all(): void {
		while ( self::$deferred || self::$completions ) {
			self::flush( (int) array_key_first( self::$deferred ? self::$deferred : self::$completions ) );
		}
	}

	/**
	 * Run an order's deferred work when order-pay hands back its result.
	 *
	 * @param mixed $result   Gateway result.
	 * @param mixed $order_id Order id.
	 * @return mixed The result, unchanged.
	 */
	public static function flush_result( $result, $order_id ) {
		self::flush( (int) $order_id );
		return $result;
	}

	/**
	 * Save only an order's meta (H2). On HPOS a meta change runs a full order save, and every save
	 * and transition listener with it, whenever date_modified is older than now and no prop changed.
	 *
	 * @param WC_Order $order Order whose staged meta to save.
	 */
	public static function save_meta( WC_Order $order ): void {
		if ( 0 === self::$meta_only++ ) {
			add_filter( 'woocommerce_orders_table_datastore_should_save_after_meta_change', array( __CLASS__, 'meta_only' ), PHP_INT_MAX );
		}
		try {
			$order->save_meta_data();
		} finally {
			if ( 0 === --self::$meta_only ) {
				remove_filter( 'woocommerce_orders_table_datastore_should_save_after_meta_change', array( __CLASS__, 'meta_only' ), PHP_INT_MAX );
			}
		}
	}

	/** The filter answer save_meta() owns: no full save after a meta change. */
	public static function meta_only(): bool {
		return false;
	}

	/**
	 * Steps 2 to 7 of a write, under the lock: S1 is retried once from a fresh read on a read-back miss.
	 *
	 * @param int                $id      Order id.
	 * @param callable|null      $change  The change.
	 * @param string             $mode    Write mode.
	 * @param Money_Command|null $command The write's command.
	 * @throws Ledger_Persistence_Exception When a step does not reach storage.
	 */
	private function locked_write( int $id, ?callable $change, string $mode, ?Money_Command $command ): Ledger_Written {
		// A held write never completes, but the command it stages owes the paid transition its rows cover.
		$covering = self::MODE_HOLD === $mode ? self::MODE_AUTO : $mode;
		$may      = null;
		// Where this write completes the sale, fixed before heal: the command's body, else the storage chain (and the
		// till tuple on any completion while order-pay pays the order).
		$origin = null !== $command ? $command->origin() : new Completion_Origin( array(), Webview_Passthrough::is_paying( $id ) );
		for ( $try = 0; ; ++$try ) {
			$order  = $this->fresh( $id );
			$ledger = $this->stored( $id, true );
			$stored = $ledger['payments'] ?? array();
			if ( 0 === $try && $this->heal( $order, $origin ) ) {
				$order  = $this->fresh( $id );
				$stored = $this->stored( $id, true )['payments'] ?? array(); // Heal may have advanced the rows' commands.
			}
			// A sale its rows already covered completes only on a close, a settle holding money no completion counted,
			// or a no-change write while a command owes it (rule 3: a reopened sale its counted rows still cover stays
			// open). Decided from the first read, never this write's own half-stored S1.
			$may    = $may ?? ( ! $this->project( $order, $stored, $covering )['completes'] || self::MODE_CLOSE === $mode || ( null === $change && $this->completion_due( $order, $stored ) ) );
			$draft  = new Ledger_Draft( $order, $stored );
			$answer = null === $change ? null : $change( $draft );
			if ( null !== $command ) {
				Command_Log::stage( $draft, $command, $answer );
			}
			$rows = $this->settle( $order, $stored, $draft->rows() );
			if ( $may && $this->project( $order, $rows, $covering )['completes'] ) {
				$rows = Command_Log::owe( $draft, $rows, $stored, $command );
			}
			// A change answering false staged nothing (the completion job with no attempt to resolve).
			if ( $this->store_rows( $order, $stored, $rows, $draft, $this->project( $order, $rows, $mode ), null !== $change && false !== $answer ) ) {
				break;
			}
			if ( 0 < $try ) {
				throw Ledger_Persistence_Exception::at( 'rows', 'WCPOS payment ledger was not persisted.' );
			}
		}
		// S2 is decided from storage: the rows and the order as S1 stored them (I4). The sweep's index follows them.
		$order = $this->index_live( $this->fresh( $id ) );
		if ( $may && $this->project( $order, $this->read( $order ), $mode )['completes'] ) {
			$order = $this->complete( $order, $rows, $draft->origin() ?? $origin );
		} elseif ( null !== $draft->origin() && Completion_Stamp::is_paid( $order ) && null === Completion_History::of( $order )->standing() ) {
			// The completion job vouches for a paid transition made outside the ledger: S3 at its origin, but only on the
			// evidence rule 1 decides from, captured money covering the sale. A tender whose row never landed waits.
			if ( $this->covered( $order, $this->read( $order ) ) ) {
				$order = $this->finish( $order, $draft->origin() );
			} else {
				Logger::warning( sprintf( 'WCPOS order #%d is paid but its payment rows do not cover it; its completion waits for the row.', $id ), array( 'order_id' => $id ) );
			}
		}
		return new Ledger_Written( $order, $this->read( $order ), $answer, Completion_History::of( $order )->standing() );
	}

	/**
	 * The rows to store, normalized, an untouched row keeping its stamp, every stored row's invariants held
	 * (I5): a captured row keeps id, amount, currency and method and moves only to voided, only when manual; one no
	 * completion counted may also fail on a provider's amount mismatch, or rise by a verified on-reader tip;
	 * a row carrying refunds or a closure, or not pending, never vanishes; a closure id is write-once.
	 *
	 * @param WC_Order $order  Fresh order.
	 * @param array    $stored Stored rows.
	 * @param array    $rows   The draft's rows.
	 * @throws \LogicException When the draft breaks an invariant: a programming error, never a merchant outcome.
	 */
	private function settle( WC_Order $order, array $stored, array $rows ): array {
		$counted = static fn( array $row ) => Completion_History::of( $order )->counted( (string) $row['id'] );
		$settled = array();
		foreach ( $rows as $row ) {
			$row                   = $this->normalize_row( $order, $row );
			$settled[ $row['id'] ] = $row;
		}
		foreach ( $stored as $old ) {
			$new  = $settled[ strtolower( (string) $old['id'] ) ] ?? null;
			$kept = null === $new
				? 'pending' === ( $old['status'] ?? '' ) && empty( $old['refunds'] ) && empty( $old['closure_id'] )
				: ( empty( $old['closure_id'] ) || ( $new['closure_id'] ?? null ) === $old['closure_id'] )
					&& ( 'captured' !== ( $old['status'] ?? '' ) || (
						( Money::minor( $old['amount'] ) === Money::minor( $new['amount'] ) || ( ! $counted( $old ) && $this->tipped( $old, $new ) ) ) && (string) $old['currency'] === $new['currency'] && (string) $old['method_id'] === $new['method_id']
						// A provider's amount mismatch fails it too, the confirmation refuting an arrival no completion counted.
						&& ( 'captured' === $new['status'] || ( 'voided' === $new['status'] && 'manual' === ( $old['capture_mode'] ?? '' ) ) || ( 'failed' === $new['status'] && 'amount_mismatch' === $new['failure_reason'] && ! $counted( $old ) ) )
					) );
			if ( ! $kept ) {
				throw new \LogicException( esc_html( sprintf( 'Payment row %s breaks the ledger invariants.', $old['id'] ) ) );
			}
			if ( $new && $this->valid_time( $old['updated_at_gmt'] ?? null ) && $this->same_content( $this->normalize_row( $order, $old ), $new ) ) {
				$settled[ $new['id'] ]['updated_at_gmt'] = $old['updated_at_gmt'];
			}
		}
		return array_values( $settled );
	}

	/**
	 * The one rule for a completion the ledger runs without a change of its own (S2 then S3, or S3-heal): storage
	 * shows no confirmation outstanding for its captured rows, and either uncounted captured money covering the
	 * sale or a command owed at the current completion count. A paid status, the ledger's existence, failed or
	 * refused rows, and money an earlier completion counted are never evidence.
	 *
	 * @param WC_Order $order Order as stored.
	 * @param array    $rows  Stored rows.
	 */
	public function completion_due( WC_Order $order, array $rows ): bool {
		$history  = Completion_History::of( $order );
		$captured = array_filter( $rows, static fn( $row ) => 'captured' === ( $row['status'] ?? '' ) );
		if ( $this->unconfirmed( $captured ) ) {
			return false;
		}
		// A correction's legs net to zero: they never complete a sale on their own.
		$uncounted = array_filter( $captured, static fn( $row ) => ! $history->counted( (string) $row['id'] ) && 'tender_correction' !== ( $row['entry'] ?? '' ) );
		return Command_Log::owing( $order, $rows ) || ( $uncounted && $this->signed_balance( $order, $rows ) <= 0 );
	}

	/**
	 * Whether captured rows cover the sale with no confirmation outstanding, counted ones included: a reopened sale
	 * they still cover is paid (rule 3). The evidence a paid transition seen outside the ledger completes on.
	 *
	 * @param WC_Order $order Order as stored.
	 * @param array    $rows  Stored rows.
	 */
	private function covered( WC_Order $order, array $rows ): bool {
		$captured = array_filter( $rows, static fn( $row ) => 'captured' === ( $row['status'] ?? '' ) );
		return $captured && ! $this->unconfirmed( $captured ) && $this->signed_balance( $order, $rows ) <= 0;
	}

	/**
	 * Whether a confirmation is parked for any of these rows.
	 *
	 * @param array $rows Rows.
	 */
	private function unconfirmed( array $rows ): bool {
		foreach ( $rows as $row ) {
			if ( null !== Settlement::instance()->parked( (string) $row['id'] ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The tips mode declared for the selected capture entry.
	 *
	 * @param array|null $descriptor Method descriptor.
	 * @param array|null $capture    Selected capture entry.
	 */
	private static function declared_tips( ?array $descriptor, ?array $capture ): string {
		return (string) ( ( $capture['capabilities'] ?? $descriptor['capabilities'] ?? array() )['tips'] ?? 'none' );
	}

	/**
	 * Whether this leg accepts an on-reader tip, consulting the method only without a valid stamp.
	 *
	 * @param array $row Payment row.
	 */
	private function tips_on_reader( array $row ): bool {
		$declared = $row[ self::TIPS_DECLARED_KEY ] ?? null;
		if ( in_array( $declared, array( 'on_reader', 'none' ), true ) ) {
			return 'on_reader' === $declared;
		}
		$descriptor = Descriptor_Builder::instance()->get( (string) $row['method_id'] );
		$capture    = $descriptor ? Descriptor_Builder::capture_entry( $descriptor, (string) $row['capture_mode'] ) : null;
		return 'on_reader' === self::declared_tips( $descriptor, $capture );
	}

	/**
	 * Whether a captured row's amount rose by exactly the verified on-reader tip now set on it, staying captured.
	 *
	 * @param array $old Stored row.
	 * @param array $new Settled row.
	 */
	private function tipped( array $old, array $new ): bool {
		$tip = Money::minor( $new['tip'] ?? 0 );
		return 'captured' === $new['status'] && null === ( $old['tip'] ?? null ) && $tip > 0 && Money::minor( $new['amount'] ) === Money::minor( $old['amount'] ) + $tip
			&& $this->tips_on_reader( $old );
	}

	/**
	 * S1: one save carrying the draft and the projection that does not complete; true once storage
	 * holds the rows and every staged server-owned key. A replay that changes nothing saves nothing.
	 *
	 * @param WC_Order     $order      Fresh order, with whatever the change staged on it.
	 * @param array        $stored     Stored rows.
	 * @param array        $rows       Settled rows.
	 * @param Ledger_Draft $draft      The draft.
	 * @param array        $projection Projection of the settled rows.
	 * @param bool         $changed    Whether a change ran.
	 */
	private function store_rows( WC_Order $order, array $stored, array $rows, Ledger_Draft $draft, array $projection, bool $changed ): bool {
		$id     = $order->get_id();
		$wire   = json_decode( (string) wp_json_encode( array_map( array( __CLASS__, 'to_wire' ), $rows ) ), true );
		// The rows settle the attempts' fates, staged with the change's own; they land in this save.
		Attempts::settle( $draft, $projection );
		$staged = $draft->attempts() || $wire !== $stored;
		if ( null !== $projection['method'] ) {
			$order->set_payment_method( $projection['method'] );
			$order->set_payment_method_title( (string) $projection['title'] );
			$order->set_transaction_id( (string) $projection['txn'] );
		}
		if ( null !== $projection['status'] ) {
			$order->set_status( $projection['status'] );
		}
		// A completing write always stores its ledger (empty rows too): heal's marker lands before the paid transition.
		if ( ! $changed && ! $staged && ! $projection['completes'] && ! $order->get_changes() ) {
			return true;
		}
		// The total is read back even when a change saved it (a drained tip's recalculation lands before S1).
		$props = $order->get_changes() + array( 'total' => $order->get_total( 'edit' ) );
		if ( $draft->attempts() ) {
			Attempts::store( $order, $draft->attempts() );
		}
		// An order with no ledger gets none from a write that holds no rows and does not complete (an attempt's held write).
		$ledgered = $rows || $projection['completes'] || '' !== $order->get_meta( self::META_KEY );
		if ( $ledgered ) {
			$this->stage( $order, $rows );
		}
		// An empty map on an order that had none moves the revision the till holds.
		if ( $draft->unledgers() && ! $rows && ! $projection['completes'] ) {
			if ( ! $ledgered ) {
				$this->stage( $order, array() );
			}
			$order->delete_meta_data( self::META_KEY );
			$ledgered = false;
		}
		// What storage must hold afterwards, as sets (HPOS reuses meta ids): taken now, as the save re-reads the meta.
		$values = static function ( WC_Order $read, string $key ): array {
			$list = array_map( static fn( $meta ) => $meta->value, $read->get_meta( $key, false ) );
			sort( $list );
			return $list;
		};
		$keys   = array( self::INDEX_META_KEY, self::PAYMENT_ID_META_KEY, self::SESSION_META_KEY, Attempts::META_KEY, Command_Log::META_KEY );
		$want   = array_map( static fn( $key ) => $values( $order, $key ), $keys );
		$order->save();
		// The rows, their four indexes, the attempt fates their coverage settled, and every order property staged.
		$check = $this->fresh( $id );
		$kept  = $this->stored( $id, true );
		return array_map( static fn( $key ) => $values( $check, $key ), $keys ) === $want && ( $ledgered ? null !== $kept && $kept['payments'] === $wire : null === $kept ) && self::holds( $check->get_data(), $props );
	}

	/**
	 * Whether stored data holds every staged change: a date by its time, a map key by key.
	 *
	 * @param mixed $stored Stored value.
	 * @param mixed $staged Staged value.
	 */
	private static function holds( $stored, $staged ): bool {
		if ( is_array( $staged ) ) {
			foreach ( $staged as $key => $value ) {
				if ( ! self::holds( is_array( $stored ) ? ( $stored[ $key ] ?? null ) : null, $value ) ) {
					return false;
				}
			}
			return true;
		}
		if ( $staged instanceof \DateTimeInterface ) {
			return $stored instanceof \DateTimeInterface && $stored->getTimestamp() === $staged->getTimestamp();
		}
		return (string) $staged === (string) $stored;
	}

	/**
	 * S2, the paid transition carrying no ledger meta (I1, I2), then S3. The rows S1 read back are read again
	 * before S3 counts them: a paid save that lost them (another writer's stale meta) has them restored, meta only.
	 *
	 * @param WC_Order          $order  Order as S1 stored it.
	 * @param array             $rows   The rows S1 stored.
	 * @param Completion_Origin $origin Where the sale completes.
	 * @throws Ledger_Persistence_Exception When the paid status, the rows or the completion does not reach storage.
	 */
	private function complete( WC_Order $order, array $rows, Completion_Origin $origin ): WC_Order {
		$id = $order->get_id();
		// A stamped sale a callback or wp-admin already moved to a paid status had its paid transition outside the ledger.
		if ( ! Completion_Stamp::is_paid( $order ) ) {
			$reached = array();
			$witness = static function ( $order_id, $from, $to ) use ( $id, &$reached ) {
				if ( (int) $order_id === $id ) {
					$reached[] = (string) $to;
				}
			};
			add_action( 'woocommerce_order_status_changed', $witness, 10, 3 );
			try {
				$order->payment_complete();
			} finally {
				remove_action( 'woocommerce_order_status_changed', $witness, 10 );
			}
			$order = $this->fresh( $id );
			if ( ! self::paid_now( $order ) ) {
				$error               = Ledger_Persistence_Exception::at( 'paid', 'WCPOS paid transition was not persisted.' );
				$error->transitioned = (bool) array_intersect( $reached, Completion_Stamp::completed_statuses( $order ) );
				throw $error;
			}
		}
		$wire = json_decode( (string) wp_json_encode( array_map( array( __CLASS__, 'to_wire' ), $rows ) ), true );
		if ( ( $this->stored( $id, true )['payments'] ?? null ) !== $wire ) {
			$this->stage( $order, $rows );
			self::save_meta( $order );
			$order = $this->fresh( $id );
			if ( ( $this->stored( $id, true )['payments'] ?? null ) !== $wire ) {
				throw Ledger_Persistence_Exception::at( 'rows', 'WCPOS payment ledger was not persisted.' );
			}
		}
		return $this->finish( $order, $origin );
	}

	/**
	 * S3-heal: a paid POS sale the ledger wrote (a zero-total close has no rows) whose completion never
	 * landed: a crash after or inside S2, whose hooks may never have run. It repairs in storage order: a paid
	 * status without its paid date gets the date, then stock (idempotent), then S3. A completion that stands
	 * with its cleanup undone (older code, or a save that did not land whole) gets the cleanup.
	 *
	 * @param WC_Order          $order  Fresh order.
	 * @param Completion_Origin $origin Where the healed completion happened.
	 * @return bool Whether it healed.
	 * @throws Ledger_Persistence_Exception When the paid date or the cleanup does not reach storage.
	 */
	private function heal( WC_Order $order, Completion_Origin $origin ): bool {
		if ( ! wcpos_is_pos_order( $order ) ) {
			return false;
		}
		$history  = Completion_History::of( $order );
		$standing = $history->standing();
		if ( null === $standing && null !== $history->latest() && Command_Log::stale( $order, $this->read( $order ) ) ) {
			$this->tidy( $order, $history->latest(), false ); // A reopen does not revive debts a completion settled.
			return true;
		}
		if ( null !== $standing ) {
			$log     = Attempts::of( $order );
			$stamped = null !== $log->awaiting() && null === $log->unresolved();
			if ( ! $stamped && ! Command_Log::stale( $order, $this->read( $order ) ) ) {
				return false;
			}
			$this->tidy( $order, $standing, $stamped );
			return true;
		}
		$paid = self::paid_now( $order ) || in_array( $order->get_status(), wc_get_is_paid_statuses(), true );
		if ( ! $paid || ! $this->completion_due( $order, $this->read( $order ) ) ) {
			return false; // A paid status is no evidence on its own (WCPOS 1.x, a refused tender's history).
		}
		if ( null === $order->get_date_paid( 'edit' ) ) {
			$order->set_date_paid( time() );
			$order->save();
			$order = $this->fresh( $order->get_id() );
			if ( ! self::paid_now( $order ) ) {
				throw Ledger_Persistence_Exception::at( 'paid', 'WCPOS paid date was not persisted.' );
			}
		}
		wc_maybe_reduce_stock_levels( $order->get_id() );
		$this->finish( $order, $origin );
		return true;
	}

	/**
	 * S3: the completion appended at its origin (idempotent), read back; then its cleanup,
	 * the awaiting-customer stamp cleared and every command that owed it advanced (a close naming it), in one
	 * meta save read back. Meta rows are written one by one, so the cleanup waits for the completion it names:
	 * a failure between them leaves a completion with its cleanup undone, which heal() resumes on any write.
	 *
	 * @param WC_Order          $order  Paid order.
	 * @param Completion_Origin $origin Where the sale completed.
	 * @throws Ledger_Persistence_Exception When any of it does not reach storage.
	 */
	private function finish( WC_Order $order, Completion_Origin $origin ): WC_Order {
		$id = $order->get_id();
		Completion_Stamp::append( $order, $origin );
		$order    = $this->fresh( $id );
		$standing = Completion_History::of( $order )->standing();
		if ( null === $standing ) {
			throw Ledger_Persistence_Exception::at( 'completion', 'WCPOS completion was not persisted.' );
		}
		return $this->tidy( $order, $standing, true );
	}

	/**
	 * S3's cleanup, saved and read back.
	 *
	 * @param WC_Order $order    Fresh order.
	 * @param array    $standing The standing completion.
	 * @param bool     $unstamp  Whether the awaiting-customer stamp goes.
	 * @throws Ledger_Persistence_Exception When it does not reach storage.
	 */
	private function tidy( WC_Order $order, array $standing, bool $unstamp ): WC_Order {
		if ( $this->cleanup( $order, $standing, $unstamp ) ) {
			self::save_meta( $order );
			$order = $this->fresh( $order->get_id() );
		}
		$order = $this->index_live( $order ); // The completion stands: the debt the index carried for it goes.
		if ( ( $unstamp && null !== Attempts::of( $order )->awaiting() ) || Command_Log::stale( $order, $this->read( $order ) ) ) {
			throw Ledger_Persistence_Exception::at( 'completion', 'WCPOS completion was not persisted.' );
		}
		return $order;
	}

	/**
	 * Stage S3's cleanup on an order: the commands that owed the completion advanced, the stamp cleared.
	 *
	 * @param WC_Order $order    Order the caller saves.
	 * @param array    $standing The completion.
	 * @param bool     $unstamp  Whether the awaiting-customer stamp goes.
	 * @return bool Whether anything was staged.
	 */
	private function cleanup( WC_Order $order, array $standing, bool $unstamp ): bool {
		$staged = $this->advance( $order, $this->stored( $order->get_id(), true )['payments'] ?? array(), $standing );
		return ( $unstamp && Attempts::unstamp( $order ) ) || $staged;
	}

	/**
	 * Advance the commands that owed the completion now standing; staged on the order, the caller saves.
	 *
	 * @param WC_Order   $order    Order object.
	 * @param array      $rows     The rows the caller will store.
	 * @param array|null $standing The standing completion; null advances nothing.
	 * @return bool Whether anything was staged.
	 */
	private function advance( WC_Order $order, array $rows, ?array $standing ): bool {
		$advanced = null === $standing ? null : Command_Log::advance( $order, $rows, (string) $standing['id'] );
		if ( null !== $advanced ) {
			$ledger = array(
				'schema'   => self::SCHEMA,
				'payments' => array_map( array( __CLASS__, 'to_wire' ), $advanced ),
			);
			$order->update_meta_data( self::META_KEY, wp_json_encode( $ledger ) ); // Advanced rows leave the index after the read-back.
		}
		return null !== $advanced;
	}

	/**
	 * Paid as the completion stamp reads it: a completed status and a paid date.
	 *
	 * @param WC_Order $order Order.
	 */
	private static function paid_now( WC_Order $order ): bool {
		return null !== $order->get_date_paid( 'edit' ) && in_array( $order->get_status(), Completion_Stamp::completed_statuses( $order ), true );
	}

	/**
	 * Project rows onto the order as it stands.
	 *
	 * @param WC_Order $order Order.
	 * @param array    $rows  Rows.
	 * @param string   $mode  Write mode.
	 */
	private function project( WC_Order $order, array $rows, string $mode ): array {
		$title = static function ( $method_id ) {
			$descriptor = Descriptor_Builder::instance()->get( (string) $method_id );
			return $descriptor ? $descriptor['title'] : $method_id;
		};
		return Projection::of( $rows, (string) $order->get_total(), $order->get_status(), null !== Attempts::of( $order )->awaiting(), $mode, $order->is_editable(), $title );
	}

	/**
	 * The order and its meta as storage holds them (`Order_Meta_Store::fresh()`), so a status another
	 * request committed since this one cached the order is the one read.
	 *
	 * @param int $id Order id.
	 * @throws Ledger_Persistence_Exception When the order cannot be read.
	 */
	public function fresh( int $id ): WC_Order {
		$order = Order_Meta_Store::fresh( $id );
		if ( ! $order instanceof WC_Order ) {
			throw Ledger_Persistence_Exception::at( 'rows', 'WCPOS order could not be read.' );
		}
		return $order;
	}

	/**
	 * The innermost order save, transition or payment hook really running (I3). A listener that threw
	 * out of a hook WooCommerce caught leaves the hook on `$wp_current_filter` (do_action() pops only
	 * on return), so a listed name there is confirmed against the dispatches on the call stack.
	 */
	private static function order_hook(): ?string {
		if ( ! array_filter( (array) ( $GLOBALS['wp_current_filter'] ?? array() ), array( Save_Hooks::class, 'contains' ) ) ) {
			return null;
		}
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- Only while an order hook name is on the stack: which dispatches are live.
		foreach ( debug_backtrace( 0 ) as $frame ) {
			$name = $frame['args'][0] ?? null;
			if ( ! isset( $frame['class'] ) && in_array( $frame['function'], array( 'do_action', 'do_action_ref_array', 'apply_filters', 'apply_filters_ref_array' ), true ) && Save_Hooks::contains( $name ) ) {
				return $name;
			}
		}
		return null;
	}

	/**
	 * Run an order's deferred work now, including work deferred while it runs. Besides the three flush
	 * points, a request entry point calls it after dispatching a gateway, so its answer reads storage
	 * with the payment recorded; never from inside a hook.
	 *
	 * @param int $order_id Order id.
	 * @return bool Whether any ran.
	 */
	public static function flush( int $order_id ): bool {
		$ran = false;
		while ( ! empty( self::$deferred[ $order_id ] ) || isset( self::$completions[ $order_id ] ) ) {
			if ( empty( self::$deferred[ $order_id ] ) ) {
				list( $work, $label ) = self::$completions[ $order_id ];
				unset( self::$completions[ $order_id ] );
			} else {
				list( $work, $label ) = array_shift( self::$deferred[ $order_id ] );
			}
			$ran = true;
			try {
				$work();
			} catch ( \Throwable $error ) {
				Logger::error( sprintf( 'WCPOS deferred "%s" failed on order #%d: %s', $label, $order_id, $error->getMessage() ), array( 'order_id' => $order_id ) );
				try {
					$order = wc_get_order( $order_id );
					if ( $order instanceof WC_Order ) {
						/* translators: %s: what the deferred work was for. */
						$order->add_order_note( sprintf( __( 'WCPOS: %s did not complete; reconcile manually.', 'woocommerce-pos' ), $label ) );
					}
				} catch ( \Throwable $note_error ) {
					Logger::error( sprintf( 'WCPOS could not note the failed "%s" on order #%d: %s', $label, $order_id, $note_error->getMessage() ) );
				}
			}
		}
		unset( self::$deferred[ $order_id ] );
		return $ran;
	}

	/**
	 * Stage the rows and their indexes on the order.
	 *
	 * @param WC_Order $order      Order object, saved by the caller.
	 * @param array    $normalized Normalized rows.
	 * @throws Ledger_Persistence_Exception When the rows cannot be encoded.
	 */
	private function stage( WC_Order $order, array $normalized ): void {
		$wire = array_map( array( __CLASS__, 'to_wire' ), $normalized );
		$json = wp_json_encode(
			array(
				'schema' => self::SCHEMA,
				'payments' => $wire,
			)
		);
		if ( false === $json || null === json_decode( $json, true ) ) {
			throw Ledger_Persistence_Exception::at( 'rows', 'WCPOS payment ledger could not be encoded or read back.' );
		}
		$order->update_meta_data( self::META_KEY, $json );
		$this->reindex( $order, $normalized );
		$order->delete_meta_data( self::PAYMENT_ID_META_KEY );
		$order->delete_meta_data( self::SESSION_META_KEY );
		$sessions = array();
		foreach ( $normalized as $row ) {
			$order->add_meta_data( self::PAYMENT_ID_META_KEY, $row['id'], false );
			// Normalized: a lowercase uuid or null. Only counting money is a session leg.
			if ( null !== $row['session_id'] && in_array( $row['status'], self::COUNTING_STATUSES, true ) && ! in_array( $row['session_id'], $sessions, true ) ) {
				$sessions[] = $row['session_id'];
				$order->add_meta_data( self::SESSION_META_KEY, $row['session_id'], false );
			}
		}
	}

	/**
	 * The sweep's index, `_wcpos_payment_live`, written last, from storage (the index never claims more than storage
	 * holds): the rows still live or owed, the uncounted captured rows of a completion that is due but not stored
	 * (`completion_due()`: the sweep's trailing write completes it), voided device rows awaiting a late check, and the attempts the resolver still has to ask about.
	 * Saved meta-only, and only when it differs, after a read-back confirmed what it is computed from; a write whose rows
	 * did not land never reaches here, so the index keeps listing what it listed before. The index is the sweep's only way
	 * back to this order, so a write that leaves something live must prove the index lists it: a read-back that does not
	 * hold a non-empty index fails the write closed, before anything is dispatched. One emptying the index only warns: a
	 * stale entry costs the sweep one look, and the next write recomputes it.
	 *
	 * @param WC_Order $order Order as storage holds it.
	 * @return WC_Order The order as storage holds it afterwards.
	 * @throws Ledger_Persistence_Exception When the order keeps something live and its index did not reach storage.
	 */
	private function index_live( WC_Order $order ): WC_Order {
		$want = Attempts::of( $order )->to_index();
		$rows = $this->read( $order );
		$due  = $rows && $this->completion_due( $order, $rows );
		foreach ( $rows as $row ) {
			$debt = $due && 'captured' === ( $row['status'] ?? '' ) && ! Completion_History::of( $order )->counted( (string) $row['id'] );
			if ( $debt || self::awaits_late_check( $row ) || in_array( $row['status'] ?? '', array( 'pending', 'authorized' ), true ) || in_array( Command_Log::OWED, array_column( $row['commands'] ?? array(), 'phase' ), true ) ) {
				$want[] = strtolower( (string) $row['id'] );
			}
		}
		$listed = static fn( WC_Order $read ): array => array_map( static fn( $meta ) => (string) $meta->value, $read->get_meta( self::LIVE_LEG_META_KEY, false ) );
		$want   = array_values( array_unique( $want ) );
		$have   = $listed( $order );
		sort( $want );
		sort( $have );
		if ( $want === $have ) {
			return $order;
		}
		$order->delete_meta_data( self::LIVE_LEG_META_KEY );
		foreach ( $want as $id ) {
			$order->add_meta_data( self::LIVE_LEG_META_KEY, $id, false );
		}
		self::save_meta( $order );
		$order = $this->fresh( $order->get_id() );
		$have  = $listed( $order );
		sort( $have );
		if ( $want !== $have && $want ) {
			throw Ledger_Persistence_Exception::at( 'rows', 'WCPOS payment index was not persisted.' );
		}
		if ( $want !== $have ) {
			Logger::warning( sprintf( 'WCPOS payment index on order #%d was not emptied; the next write rewrites it.', $order->get_id() ), array( 'order_id' => $order->get_id() ) );
		}
		return $order;
	}

	/**
	 * Rebuild the distinct live payment-method index from the ledger being persisted.
	 *
	 * @param WC_Order $order Order object.
	 * @param array    $rows Payment rows.
	 */
	private function reindex( WC_Order $order, array $rows ): void {
		$order->delete_meta_data( self::INDEX_META_KEY );
		$indexed = array();
		$reversed = self::reversed_ids( $rows ); // A tender correction's R- and the row it reverses are not where the money is.
		foreach ( $rows as $row ) {
			// A pushed row is client input: no method id, no index row — never a notice on the save hook.
			$method = is_array( $row ) ? ( $row['method_id'] ?? null ) : null;
			if ( ! is_string( $method ) || '' === $method || ! in_array( $row['status'] ?? '', self::LIVE_STATUSES, true ) || ! empty( $row['reverses'] ) || in_array( (string) ( $row['id'] ?? '' ), $reversed, true ) ) {
				continue;
			}
			if ( ! in_array( $method, $indexed, true ) ) {
				$indexed[] = $method;
				$order->add_meta_data( self::INDEX_META_KEY, $method, false );
			}
		}
	}

	/**
	 * Shape a row for JSON: the two open maps encode as `{}` when empty, never `[]`.
	 *
	 * @param array $row Normalized row.
	 *
	 * @return array
	 */
	public static function to_wire( array $row ): array {
		foreach ( array( 'provider_refs', 'receipt' ) as $field ) {
			if ( empty( $row[ $field ] ) ) {
				$row[ $field ] = new \stdClass();
			}
		}
		return $row;
	}

	/**
	 * A row as a route answers it: the wire shape without the command map, which only replay reads
	 * (`payment.commands` is never answered). `to_wire()` also shapes the stored rows, so it keeps it.
	 *
	 * @param array $row Payment row.
	 */
	public static function to_answer( array $row ): array {
		unset( $row['commands'] );
		return self::to_wire( $row );
	}

	/**
	 * Read the payment field values from the provider context.
	 *
	 * @param array $context Provider context.
	 * @return array|null|WP_Error The values array, null when absent or empty, or a 400 rest_invalid_param error for a non-array.
	 */
	private function context_values( array $context ) {
		$values = $context['values'] ?? null;
		if ( null === $values || array() === $values ) {
			return null;
		}
		return is_array( $values ) ? $values : $this->invalid( __( 'Payment field values must be an object.', 'woocommerce-pos' ) );
	}

	/**
	 * Select field values that are exactly true and sort them by key.
	 *
	 * @param array $values Payment field values.
	 * @return array Enabled field values in key order.
	 */
	private static function true_values( array $values ): array {
		$enabled = array_filter( $values, static fn( $value ) => true === $value );
		ksort( $enabled );
		return $enabled;
	}

	/**
	 * Validate the requested field values for the leg's server reader.
	 *
	 * @param array $values     Requested payment field values.
	 * @param array $descriptor Gateway descriptor.
	 * @param array $capture    Selected capture configuration.
	 * @param array $input      Payment input.
	 * @param array $context    Provider context.
	 * @return array|WP_Error The true entries, or a 400 wcpos_invalid_field_values error when invalid.
	 */
	private function validate_field_values( array $values, array $descriptor, array $capture, array $input, array $context ) {
		$invalid = static fn() => new WP_Error( 'wcpos_invalid_field_values', __( 'This reader cannot take the requested payment options.', 'woocommerce-pos' ), array( 'status' => 400 ) );
		if ( 'server' !== ( $capture['mode'] ?? null ) ) {
			return $invalid();
		}
		$components = array_filter( $descriptor['fields']['components'] ?? array(), static fn( $component ) => 'reader' === ( $component['scope'] ?? null ) );
		if ( array_diff( array_keys( $values ), array_column( $components, 'id' ) ) || array_filter( $values, 'is_bool' ) !== $values ) {
			return $invalid();
		}
		$reader = self::context_reader( $context );
		if ( null === $reader || ( isset( $input['provider_refs']['reader'] ) && $reader !== $input['provider_refs']['reader'] ) ) {
			return $invalid();
		}
		$enabled = self::true_values( $values );
		foreach ( $capture['hardware']['readers'] ?? array() as $item ) {
			if ( is_array( $item ) && ( $item['id'] ?? null ) === $reader && ! array_diff( array_keys( $enabled ), (array) ( $item['fields'] ?? array() ) ) ) {
				return $enabled;
			}
		}
		return $invalid();
	}

	/**
	 * The reader the app names in the handler context: the one the provider charges on.
	 *
	 * @param array $context Provider context.
	 * @return string|null The sanitized reader id, or null when absent or not a non-empty string.
	 */
	private static function context_reader( array $context ): ?string {
		$reader = is_string( $context['reader'] ?? null ) ? sanitize_text_field( $context['reader'] ) : '';
		return '' !== $reader ? $reader : null;
	}

	/**
	 * The reader a leg is minted for, from the payment input or the handler context the app
	 * sends — recorded before the provider is called so a re-dispatch after a lost answer
	 * goes to the same reader.
	 *
	 * @param array $input   Payment input.
	 * @param array $context Provider context.
	 */
	private function reader_ref( array $input, array $context ): array {
		$reader = $input['provider_refs']['reader'] ?? ( $context['reader'] ?? null );
		return is_string( $reader ) && '' !== $reader ? array( 'reader' => sanitize_text_field( $reader ) ) : array();
	}

	/**
	 * Unclamped sum of pending and succeeded allocations, in minor units.
	 *
	 * @param array $row Payment row.
	 */
	private static function reserved_total( array $row ): int {
		$total = 0;
		foreach ( $row['refunds'] ?? array() as $allocation ) {
			if ( in_array( $allocation['status'], array( 'pending', 'succeeded' ), true ) ) {
				$total += Money::minor( $allocation['amount'] );
			}
		}
		return $total;
	}

	/**
	 * Sum of succeeded allocations, in minor units.
	 *
	 * @param array $row Payment row.
	 */
	private static function refunded_total( array $row ): int {
		$total = 0;
		foreach ( $row['refunds'] ?? array() as $allocation ) {
			if ( 'succeeded' === $allocation['status'] ) {
				$total += Money::minor( $allocation['amount'] );
			}
		}
		return $total;
	}

	/**
	 * Minor units reserved by pending and authorized legs: money a provider may still confirm or capture.
	 *
	 * @param array $rows               Payment rows.
	 * @param bool  $include_cancelling Whether legs whose cancel is already requested still reserve.
	 */
	private function pending_reserved( array $rows, bool $include_cancelling = true ): int {
		$reserved = 0;
		foreach ( $rows as $row ) {
			if ( in_array( $row['status'] ?? '', array( 'pending', 'authorized' ), true ) && ( $include_cancelling || empty( $row['void_requested_at'] ) ) ) {
				$reserved += Money::minor( $row['amount'] ?? 0 );
			}
		}
		return $reserved;
	}

	/**
	 * A pending row the provider has never answered: no provider ref other than the reader
	 * the till chose. Such a row may be re-dispatched (idempotently) or ended locally.
	 *
	 * @param array $row Payment row.
	 */
	public static function is_unanswered( array $row ): bool {
		return 'pending' === ( $row['status'] ?? '' ) && empty( array_diff_key( (array) ( $row['provider_refs'] ?? array() ), array( 'reader' => true ) ) );
	}

	/**
	 * A voided device payment still awaiting the provider's answer to the sweep: the reader can take
	 * a late tap, and the provider may send no webhook.
	 *
	 * @param array $row Payment row.
	 */
	public static function awaits_late_check( array $row ): bool {
		return 'voided' === ( $row['status'] ?? '' ) && 'device' === ( $row['capture_mode'] ?? '' ) && empty( $row['provider_refs']['late_checked'] );
	}

	/**
	 * The stored capture refusal on a row, or null when absent or malformed.
	 *
	 * @param array $row Payment row.
	 */
	public static function capture_veto( array $row ): ?array {
		$mark = $row[ self::CAPTURE_VETO_KEY ] ?? null;
		return is_array( $mark ) && is_string( $mark['code'] ?? null ) && '' !== $mark['code'] && is_string( $mark['message'] ?? null ) ? $mark : null;
	}

	/**
	 * A stored row no order push can remove: a closure-stamped leg, or an open row whose capture the store refused (monorepo#3904).
	 *
	 * @param array $row Stored row.
	 */
	private static function push_keeps_row( array $row ): bool {
		return ! empty( $row['closure_id'] ) ||
			( in_array( $row['status'] ?? null, array( 'pending', 'authorized' ), true ) && null !== self::capture_veto( $row ) );
	}

	/**
	 * Normalize every required row field while preserving extras.
	 *
	 * @param WC_Order $order Order object.
	 * @param array    $row   Payment row.
	 */
	private function normalize_row( WC_Order $order, array $row ): array {
		$now      = gmdate( 'c' );
		$status   = in_array( $row['status'] ?? '', self::STATUSES, true ) ? $row['status'] : 'failed';
		$amount   = Money::normalize( $row['amount'] ?? 0 );
		$tendered = $this->nullable_money( $row['tendered'] ?? null );
		$defaults = array(
			'id' => '',
			'source' => 'app',
			'order_id' => $order->get_id(),
			'method_id' => '',
			'provider' => null,
			'kind' => 'other',
			'capture_mode' => '',
			'transport' => null,
			'recorded_offline' => false,
			'amount' => $amount,
			'currency' => $order->get_currency(),
			'tendered' => $tendered,
			'change' => null === $tendered ? null : Money::format( Money::minor( $tendered ) - Money::minor( $amount ) ),
			'tip' => $this->nullable_money( $row['tip'] ?? null ),
			'status' => $status,
			'failure_reason' => null,
			'refunded_amount' => Money::normalize( $row['refunded_amount'] ?? 0 ),
			'refunds' => array(),
			'expires_at' => null,
			'seen_events' => array(),
			// Server-mode handlers: cancel is a request, not a result — the stamp says one is
			// in flight so nobody asks the provider twice; events[] is the cashier log.
			'void_requested_at' => null,
			'events' => array(),
			// The commands answered on this row (ADR 0040 rule 5); never evicted, kept off the route wire.
			'commands' => array(),
			'provider_refs' => array(),
			'receipt' => array(),
			'cashier_id' => 0,
			'store_id' => null,
			'register_id' => null,
			'session_id' => null,
			'created_at_gmt' => $this->valid_time( $row['created_at_gmt'] ?? null ) ? $this->valid_time( $row['created_at_gmt'] ?? null ) : $now,
			// Keep a valid captured_at_gmt across later transitions (a voided authorized leg
			// keeps the time the reader approved it); default to now only when the row counts.
			'captured_at_gmt' => $this->valid_time( $row['captured_at_gmt'] ?? null ) ? $this->valid_time( $row['captured_at_gmt'] ?? null ) : ( in_array( $status, self::COUNTING_STATUSES, true ) ? $now : null ),
			// When the reader approved the hold. captured_at_gmt used to double as this and is
			// overwritten at capture, so a dispute could not tell approval from settlement.
			// Stamped once, on the first authorized normalization, and kept afterwards.
			'authorized_at_gmt' => $this->valid_time( $row['authorized_at_gmt'] ?? null ) ? $this->valid_time( $row['authorized_at_gmt'] ?? null ) : ( 'authorized' === $status ? $now : null ),
			'updated_at_gmt' => $now,
		);
		$row = array_merge( $defaults, $row );
		foreach ( array( 'register_id', 'session_id' ) as $key ) {
			$row[ $key ] = Pos_Uuid::is_uuid( $row[ $key ] ) ? strtolower( $row[ $key ] ) : null;
		}
		$row['id']               = strtolower( (string) $row['id'] );
		$row['order_id']         = $order->get_id();
		$row['amount']           = $amount;
		$row['tendered']         = $tendered;
		$row['change']           = $defaults['change'];
		$row['tip']              = $defaults['tip'];
		$row['status']           = $status;
		$row['created_at_gmt']   = $defaults['created_at_gmt'];
		$row['captured_at_gmt']  = $defaults['captured_at_gmt'];
		$row['authorized_at_gmt'] = $defaults['authorized_at_gmt'];
		$row['cashier_id']       = (int) $row['cashier_id'];
		$row['store_id']         = null === $row['store_id'] ? null : (int) $row['store_id'];
		$row['recorded_offline'] = (bool) $row['recorded_offline'];
		$row['provider_refs']    = is_array( $row['provider_refs'] ) ? $row['provider_refs'] : array();
		$row['receipt']          = is_array( $row['receipt'] ) ? $row['receipt'] : array();
		$row['refunds']          = is_array( $row['refunds'] ) ? $row['refunds'] : array();
		$row['expires_at']       = $this->valid_time( $row['expires_at'] );
		$row['seen_events']      = is_array( $row['seen_events'] ) ? array_values( array_filter( $row['seen_events'], 'is_string' ) ) : array();
		$row['void_requested_at'] = $this->valid_time( $row['void_requested_at'] );
		$row['events']           = is_array( $row['events'] ) ? array_slice( array_values( array_filter( $row['events'], 'is_array' ) ), -self::EVENTS_MAX ) : array();
		$row['commands']         = is_array( $row['commands'] ) ? array_filter( $row['commands'], 'is_array' ) : array();
		$row['updated_at_gmt']   = $now;
		return $row;
	}

	/**
	 * Whether a capture entry may be recorded through `POST orders/{id}/payments`.
	 *
	 * Record asserts money that was already taken, so it is only for methods that take
	 * it away from the server: `manual` methods handed over at the till, and `device`
	 * methods settling the offline (`queue`) rows and replays that ride the order write
	 * (routes.md §4.2). Everything else — a webview gateway, a server-mode provider —
	 * has to run its own leg through `intent`/`capture`, so a caller-asserted captured
	 * row here would mark the order paid with no provider transaction behind it.
	 *
	 * @param array $capture Selected capture entry.
	 */
	private function is_recordable( array $capture ): bool {
		if ( 'manual' === ( $capture['mode'] ?? '' ) ) {
			return true;
		}

		return in_array( (string) ( $capture['capabilities']['offline'] ?? 'none' ), array( 'record', 'queue' ), true );
	}

	/**
	 * Find a row without reading storage again.
	 *
	 * @param array  $rows Payment rows.
	 * @param string $id   Payment ID.
	 */
	private function find_in_rows( array $rows, string $id ): ?array {
		foreach ( $rows as $row ) {
			if ( ( $row['id'] ?? null ) === $id ) {
				return $row;
			}
		}
		return null;
	}

	/**
	 * Move the meta a caller staged on its order object (added, changed or deleted) onto the order a write saves.
	 *
	 * @param WC_Order $from The caller's order.
	 * @param WC_Order $to   The order read under the lock.
	 */
	private function carry_staged_meta( WC_Order $from, WC_Order $to ): void {
		$property = self::reflect_property( \WC_Data::class, 'meta_data' );
		foreach ( $property->getValue( $from ) ?? array() as $meta ) {
			if ( null === $meta->value ) {
				$to->delete_meta_data_by_mid( $meta->id );
			} elseif ( ! $meta->id ) {
				$to->add_meta_data( $meta->key, $meta->value, false );
			} elseif ( $meta->get_changes() ) {
				$to->update_meta_data( $meta->key, $meta->value, $meta->id );
			}
		}
	}

	/**
	 * Whether two normalized rows hold the same content, ignoring when they were written.
	 *
	 * @param array $a Normalized row.
	 * @param array $b Normalized row.
	 */
	private function same_content( array $a, array $b ): bool {
		unset( $a['updated_at_gmt'], $b['updated_at_gmt'] );
		return wp_json_encode( $a ) === wp_json_encode( $b );
	}

	/**
	 * Normalize optional money, dropping invalid values.
	 *
	 * @param mixed $value Money value.
	 */
	private function nullable_money( $value ): ?string {
		$value = null === $value ? '' : wc_format_decimal( $value, wc_get_price_decimals() );
		return '' !== $value && is_numeric( $value ) ? Money::normalize( $value ) : null;
	}

	/**
	 * Return an ISO time only when parseable.
	 *
	 * @param mixed $value Time value.
	 */
	private function valid_time( $value ): ?string {
		return is_string( $value ) && false !== strtotime( $value ) ? $value : null;
	}

	/**
	 * Standard invalid input response.
	 *
	 * @param string $message Error message.
	 */
	private function invalid( string $message ): WP_Error {
		return new WP_Error( 'rest_invalid_param', $message, array( 'status' => 400 ) );
	}

	/** Standard missing row response. */
	private function not_found(): WP_Error {
		return new WP_Error( 'wcpos_payment_not_found', __( 'Payment not found.', 'woocommerce-pos' ), array( 'status' => 404 ) );
	}

	/** Standard unsupported mode response. */
	private function unsupported(): WP_Error {
		return new WP_Error( 'wcpos_capture_mode_unsupported', __( 'Payment capture mode is unsupported.', 'woocommerce-pos' ), array( 'status' => 501 ) );
	}

	/** Standard invalid lifecycle response. */
	private function invalid_transition(): WP_Error {
		return new WP_Error( 'wcpos_invalid_transition', __( 'Payment transition is invalid.', 'woocommerce-pos' ), array( 'status' => 409 ) );
	}
}
