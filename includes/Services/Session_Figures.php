<?php
/**
 * Shared figures for one till session.
 *
 * @package WCPOS\WooCommercePOS\Services
 */

namespace WCPOS\WooCommercePOS\Services;

use WCPOS\WooCommercePOS\Gateways;
use WCPOS\WooCommercePOS\Payments\Contract\Completion_History;
use WCPOS\WooCommercePOS\Payments\Contract\Descriptor_Builder;
use WCPOS\WooCommercePOS\Payments\Contract\Ledger;
use WCPOS\WooCommercePOS\Payments\Contract\Money;
use WCPOS\WooCommercePOS\Payments\Contract\Order_Lock;

/**
 * One instance shares the session snapshot; movements and closure serialize on the register.
 * Captured session legs are counted by their closure_id and late without this closure's stamp.
 * Refunds are counted by _wcpos_closure and late without this closure's stamp, even with no ledger leg.
 * Movements are counted before the closure snapshot and late when the closure already exists at write.
 * Late rows correct, never edit, the closure.
 */
final class Session_Figures {
	/**
	 * The close holds the register lock here; it must never wait on an order, or a writer holding that
	 * order and waiting on the register deadlocks with it. A busy order fails the close into the outbox retry.
	 */
	private const STAMP_LOCK_WAIT_SECONDS = 0;

	/**
	 * A rate's collected operands fold into their exact sum at this many, so the buffer stays bounded
	 * however many sales the session holds. One Closure_Store::sum() chunk.
	 */
	private const TAX_PARTS_FOLD_AT = 100;

	/** Matches the app. A fully paid on-hold order can count as a sale. */
	private const OPEN_STATUSES = array( 'pos-open', 'pos-partial', 'pending', 'failed' );

	/** Every key a figure or the X report reads from a leg. */
	private const LEG_FIELDS = array( 'id', 'session_id', 'status', 'amount', 'refunded_amount', 'method', 'method_id', 'kind', 'entry', 'updated_at_gmt', 'cashier_id' );

	/** The payment row ids whose allocation of this refund the stamping close counted. */
	public const COUNTED_ALLOCATIONS_META = '_wcpos_closure_allocations';

	/** Pro's till-refund destination (cash, manual or original_method), written by its Refund_Audit_Meta. */
	public const REFUND_DESTINATION_META = '_pos_refund_destination';

	/** Session row.
	 *
	 * @var array
	 */
	private $session;
	/** Instance-local results, never shared across requests.
	 *
	 * @var array
	 */
	private $memo = array();

	/** Order locks held until the closure transaction ends.
	 *
	 * @var int[]
	 */
	private $locked_orders = array();

	/** Create a lazy view of a session.
	 *
	 * @param array $session Session row.
	 */
	public static function for_session( array $session ): self {
		$figures = new self();
		$figures->session = $session;
		return $figures;
	}

	/** Session ids sharing this drawer snapshot, with the opening session first.
	 *
	 * @return string[]
	 */
	private function session_ids(): array {
		return $this->memo['session_ids'] ??= ( new Register_Session_Store() )->member_ids( $this->session['id'] );
	}

	/** Read the movement log once. */
	public function movements(): array {
		if ( ! isset( $this->memo['movements'] ) ) {
			$store = new Cash_Movement_Store();
			$this->memo['movements'] = array_merge( ...array_map( array( $store, 'list' ), $this->session_ids() ) );
		}
		return $this->memo['movements'];
	}

	/** Derive four-place expected balances from the shared snapshot. */
	public function expected(): array {
		if ( isset( $this->memo['expected'] ) ) {
			return $this->memo['expected'];
		}
		$rows = array_merge( array(), ...array_values( $this->legs() ), ...array_values( array_column( $this->refunds(), 'rows' ) ) );
		$cash = array( $this->session['counted_float'] );
		foreach ( $this->movements() as $row ) {
			if ( null === $row['voided_by'] && in_array( $row['type'], array( 'paid_in', 'paid_out' ), true ) ) {
				$cash[] = ( 'paid_out' === $row['type'] ? '-' : '' ) . $row['amount'];
			}
		}
		$this->memo['expected'] = self::sum_rows( $rows, $cash );
		return $this->memo['expected'];
	}

	/**
	 * Break expected cash into the drawer equation's terms, from the same snapshot as expected().
	 *
	 * Identity, exact in DECIMAL(65,4): float + cash_sales.amount + cash_corrections + Σ paid_in.amount
	 * − paid_out.amount − cash_refunds.amount === expected()['cash'].
	 *
	 * - float: the counted opening float.
	 * - cash_sales: captured cash-kind session legs that are neither refund tenders nor tender
	 *   corrections; count is their distinct orders.
	 * - cash_corrections: the signed sum of cash-kind tender correction legs (#3647), money moved
	 *   into the drawer from another tender or out of it to another; never a sale or a refund.
	 * - paid_in: each non-voided paid-in, in movement order, with the movement id the detail's
	 *   movements list carries; an empty reason reads as null.
	 * - paid_out: the non-voided paid-outs; note is the reason only when there is exactly one.
	 * - cash_refunds: whatever expected() debits from cash for refunds, as a positive amount:
	 *   cash-kind refund-tender legs plus each bound refund's cash rows. A refund's cash rows are
	 *   its succeeded allocations on cash-kind parent rows and its unallocated remainder when
	 *   remainder_tender() books it to cash (it follows the refund's destination and the order's
	 *   payment method); its rows on card or other tenders stay out, as they stay out of
	 *   expected cash. count is the refund-tender legs plus the refunds with
	 *   at least one cash row, each refund once however its cash is split.
	 * - no_sales: non-voided no-sale movements; voids: void movements.
	 */
	public function terms(): array {
		if ( isset( $this->memo['terms'] ) ) {
			return $this->memo['terms'];
		}
		$sales = array();
		$sale_orders = array();
		$refunds = array();
		$corrections = array();
		$refund_count = 0;
		foreach ( $this->legs() as $order_id => $rows ) {
			foreach ( $rows as $row ) {
				if ( 'cash' !== self::tender_key( $row ) ) {
					continue;
				}
				if ( self::is_correction( $row ) ) {
					$corrections[] = $row['amount'];
				} elseif ( self::is_refund_tender( $row ) ) {
					$refunds[] = self::negate( $row['amount'] );
					++$refund_count;
				} else {
					$sales[] = $row['amount'];
					$sale_orders[ $order_id ] = true;
				}
			}
		}
		foreach ( $this->refunds() as $refund ) {
			$cash = false;
			foreach ( $refund['rows'] as $row ) {
				if ( 'cash' === self::tender_key( $row ) ) {
					$refunds[] = self::negate( $row['amount'] );
					$cash = true;
				}
			}
			$refund_count += $cash ? 1 : 0;
		}
		$paid_in = array();
		$paid_out = array();
		$no_sales = 0;
		$voids = 0;
		foreach ( $this->movements() as $row ) {
			if ( 'void' === $row['type'] ) {
				++$voids;
			}
			if ( null !== $row['voided_by'] ) {
				continue;
			}
			$reason = '' === trim( (string) $row['reason'] ) ? null : $row['reason'];
			if ( 'paid_in' === $row['type'] ) {
				$paid_in[] = array(
					'id' => $row['id'],
					'amount' => Closure_Store::sum( array( $row['amount'] ) ),
					'reason' => $reason,
				);
			} elseif ( 'paid_out' === $row['type'] ) {
				$paid_out[] = array( $row['amount'], $reason );
			} elseif ( 'no_sale' === $row['type'] ) {
				++$no_sales;
			}
		}
		$this->memo['terms'] = array(
			'float' => Closure_Store::sum( array( $this->session['counted_float'] ) ),
			'cash_sales' => array(
				'amount' => Closure_Store::sum( $sales ),
				'count' => count( $sale_orders ),
			),
			'paid_in' => $paid_in,
			'paid_out' => array(
				'amount' => Closure_Store::sum( array_column( $paid_out, 0 ) ),
				'count' => count( $paid_out ),
				'note' => 1 === count( $paid_out ) ? $paid_out[0][1] : null,
			),
			'cash_refunds' => array(
				'amount' => Closure_Store::sum( $refunds ),
				'count' => $refund_count,
			),
			'cash_corrections' => Closure_Store::sum( $corrections ),
			'no_sales' => $no_sales,
			'voids' => $voids,
		);
		return $this->memo['terms'];
	}

	/** Captured sales and unsigned refunds grouped by the same tender keys as expected(). */
	public function payment_methods(): array {
		if ( isset( $this->memo['payment_methods'] ) ) {
			return $this->memo['payment_methods'];
		}
		$rows = array_merge( array(), ...array_values( $this->legs() ), ...array_values( array_column( $this->refunds(), 'rows' ) ) );
		$methods = array();
		$gateways = Gateways::registered();
		foreach ( $rows as $row ) {
			$key = self::tender_key( $row );
			$methods[ $key ] = $methods[ $key ] ?? array(
				'method' => $key,
				'name' => isset( $gateways[ $key ] ) ? $gateways[ $key ]->get_title() : '',
				'sales' => array(),
				'refunds' => array(),
				'corrections' => array(),
			);
			if ( self::is_correction( $row ) ) {
				$methods[ $key ]['corrections'][] = $row['amount'];
			} else {
				$methods[ $key ][ self::is_refund_tender( $row ) ? 'refunds' : 'sales' ][] = ltrim( $row['amount'], '-' );
			}
		}
		foreach ( $methods as &$method ) {
			$method['sales'] = Closure_Store::sum( $method['sales'] );
			$method['refunds'] = Closure_Store::sum( $method['refunds'] );
			$method['corrections'] = Closure_Store::sum( $method['corrections'] );
		}
		$this->memo['payment_methods'] = $methods;
		return $methods;
	}

	/** Tax-line amounts include shipping; each applied rate gets the line's full net base.
	 *
	 * @throws \RuntimeException When a session refund cannot be read.
	 */
	public function tax_rates(): array {
		if ( isset( $this->memo['tax_rates'] ) ) {
			return $this->memo['tax_rates'];
		}
		$rates = $this->sale_facts()['tax_rates'];
		$this->refunds();
		foreach ( array_keys( $this->refund_records() ) as $id ) {
			$refund = wc_get_order( $id );
			try {
				if ( ! $refund instanceof \WC_Order_Refund ) {
					throw new \RuntimeException( 'Session refund could not be read.' );
				}
				$this->add_order_tax_rates( $refund, $rates );
			} finally {
				unset( $refund );
				Order_Meta_Store::forget( $id );
				Order_Meta_Store::forget( (int) $this->refund_records()[ $id ]['parent_id'] );
			}
		}
		// One sum per rate equals the old per-line running sums: sum() casts every part to
		// DECIMAL(65,4) before adding, and its chunked re-sum adds already-exact chunk totals.
		foreach ( $rates as $id => $rate ) {
			$net = Closure_Store::sum( $rate['net_parts'] );
			$tax = Closure_Store::sum( $rate['tax_parts'] );
			$rates[ $id ] = array(
				'rate' => $rate['rate'],
				'name' => $rate['name'],
				'net' => $net,
				'tax' => $tax,
				'gross' => Closure_Store::sum( array( $net, $tax ) ),
			);
		}
		$this->memo['tax_rates'] = $rates;
		return $rates;
	}

	/** Collect a sale's or refund's signed tax and net amounts per rate; tax_rates() sums them.
	 *
	 * @param \WC_Abstract_Order $order Sale or refund.
	 * @param array              $rates Accumulated rates.
	 */
	private function add_order_tax_rates( \WC_Abstract_Order $order, array &$rates ): void {
		$net_by_rate = array();
		foreach ( $order->get_items( array( 'line_item', 'fee', 'shipping' ) ) as $item ) {
			foreach ( array_keys( $item->get_taxes()['total'] ) as $id ) {
				$net_by_rate[ $id ][] = (string) $item->get_total();
			}
		}
		foreach ( $order->get_items( 'tax' ) as $line ) {
			$id = $line->get_rate_id();
			$rates[ $id ] = $rates[ $id ] ?? array(
				'rate' => $id,
				'name' => $line->get_label(),
				'net_parts' => array(),
				'tax_parts' => array(),
			);
			self::collect( $rates[ $id ]['tax_parts'], array( $line->get_tax_total(), $line->get_shipping_tax_total() ) );
			self::collect( $rates[ $id ]['net_parts'], $net_by_rate[ $id ] ?? array() );
		}
	}

	/** Append operands, folding a full list into its exact sum.
	 *
	 * @param array $parts Collected decimal strings.
	 * @param array $amounts Decimal strings to add.
	 */
	private static function collect( array &$parts, array $amounts ): void {
		foreach ( $amounts as $amount ) {
			$parts[] = $amount;
			if ( count( $parts ) >= self::TAX_PARTS_FOLD_AT ) {
				$parts = array( Closure_Store::sum( $parts ) );
			}
		}
	}

	/** Coupon-line count and gross order discounts, without subtracting refunds. */
	public function discounts(): array {
		if ( ! isset( $this->memo['discounts'] ) ) {
			$facts = $this->sale_facts();
			$this->memo['discounts'] = array(
				'count' => $facts['discount_count'],
				'amount' => Closure_Store::sum( $facts['discount_amounts'] ),
			);
		}
		return $this->memo['discounts'];
	}

	/** Sale quantities, without subtracting refund quantities. */
	public function items_sold(): string {
		if ( ! isset( $this->memo['items_sold'] ) ) {
			$sum = Closure_Store::sum( $this->sale_facts()['quantities'] );
			$this->memo['items_sold'] = self::trim_quantity( $sum );
		}
		return $this->memo['items_sold'];
	}

	/**
	 * The figures one stored sale adds to its session.
	 *
	 * @param array $payload Stored sale document.
	 * @return array Session figures for this completion.
	 */
	public static function recorded_sale_facts( array $payload ): array {
		$quantities = array();
		foreach ( $payload['lines'] ?? array() as $line ) {
			$quantities[] = wc_format_decimal( (float) ( $line['qty'] ?? 0 ), 4 );
		}

		$rates = array();
		foreach ( $payload['tax_summary'] ?? array() as $entry ) {
			$id  = (int) ( $entry['code'] ?? 0 );
			$net = wc_format_decimal( (float) ( $entry['taxable_amount_excl'] ?? 0 ), 4 );
			$tax = wc_format_decimal( (float) ( $entry['tax_amount'] ?? 0 ), 4 );
			if ( isset( $rates[ $id ] ) ) {
				$net = Closure_Store::sum( array( $rates[ $id ]['net'], $net ) );
				$tax = Closure_Store::sum( array( $rates[ $id ]['tax'], $tax ) );
			}
			$rates[ $id ] = array(
				'rate'  => $id,
				'name'  => $rates[ $id ]['name'] ?? (string) ( $entry['label'] ?? '' ),
				'net'   => $net,
				'tax'   => $tax,
				'gross' => Closure_Store::sum( array( $net, $tax ) ),
			);
		}

		return array(
			'transaction_count' => 1,
			'items_sold'        => self::trim_quantity( Closure_Store::sum( $quantities ) ),
			'discounts'         => array(
				'count'  => count( $payload['discounts'] ?? array() ),
				'amount' => wc_format_decimal( (float) ( $payload['totals']['discount_total_incl'] ?? 0 ), 4 ),
			),
			'tax_rates'         => $rates,
		);
	}

	/**
	 * Return the figures the till says its closure counted, or null if unusable
	 * so the caller falls back to the sale record.
	 *
	 * @param mixed $facts Sale figures from the till.
	 */
	public static function counted_sale_facts( $facts ): ?array {
		if ( ! is_array( $facts ) || ! is_numeric( $facts['items_sold'] ?? null ) || ! is_array( $facts['discounts'] ?? null ) || ! is_array( $facts['tax_rates'] ?? null ) ) {
			return null;
		}
		$rates = array();
		foreach ( array_filter( $facts['tax_rates'], 'is_array' ) as $id => $rate ) {
			$id                   = (int) $id;
			$rates[ $id ]         = array( 'rate' => $id );
			$rates[ $id ]['name'] = is_scalar( $rate['name'] ?? null ) ? (string) $rate['name'] : '';
			foreach ( array( 'net', 'tax', 'gross' ) as $field ) {
				$rates[ $id ][ $field ] = wc_format_decimal( (float) ( is_numeric( $rate[ $field ] ?? null ) ? $rate[ $field ] : 0 ), 4 );
			}
		}
		return array(
			'transaction_count' => 1,
			'items_sold'        => self::trim_quantity( Closure_Store::sum( array( wc_format_decimal( (float) $facts['items_sold'], 4 ) ) ) ),
			'discounts'         => array(
				'count'  => is_numeric( $facts['discounts']['count'] ?? null ) ? (int) $facts['discounts']['count'] : 0,
				'amount' => wc_format_decimal( (float) ( is_numeric( $facts['discounts']['amount'] ?? null ) ? $facts['discounts']['amount'] : 0 ), 4 ),
			),
			'tax_rates'         => $rates,
		);
	}

	/**
	 * Subtract the sale already counted so a reopened order contributes only the change.
	 * The sales count is not taken back because each completion has its own sale record (ADR 0040).
	 *
	 * @param array|null $facts   Sale figures to add, if any.
	 * @param array      $earlier Sale figures to take back.
	 */
	public static function sale_facts_less( ?array $facts, array $earlier ): array {
		$rates = ( $facts['tax_rates'] ?? array() ) + $earlier['tax_rates'];
		foreach ( array_keys( $rates ) as $id ) {
			foreach ( array( 'net', 'tax', 'gross' ) as $field ) {
				$rates[ $id ][ $field ] = Closure_Store::sum( array( $facts['tax_rates'][ $id ][ $field ] ?? '0', self::negate( $earlier['tax_rates'][ $id ][ $field ] ?? '0' ) ) );
			}
		}
		return array(
			'transaction_count' => $facts['transaction_count'] ?? 0,
			'items_sold'        => self::trim_quantity( Closure_Store::sum( array( $facts['items_sold'] ?? '0', self::negate( $earlier['items_sold'] ?? '0' ) ) ) ),
			'discounts'         => array(
				'count'  => ( $facts['discounts']['count'] ?? 0 ) - $earlier['discounts']['count'],
				'amount' => Closure_Store::sum( array( $facts['discounts']['amount'] ?? '0', self::negate( $earlier['discounts']['amount'] ?? '0' ) ) ),
			),
			'tax_rates'         => $rates,
		);
	}

	/**
	 * Trim trailing decimal zeros from a quantity.
	 *
	 * @param string $sum Four-place quantity.
	 * @return string Quantity without trailing decimal zeros.
	 */
	private static function trim_quantity( string $sum ): string {
		$quantity = rtrim( rtrim( $sum, '0' ), '.' );
		return '' === $quantity ? '0' : $quantity;
	}

	/** Period sales per completion, rounded to four decimal places. */
	public function average_sale(): string {
		$this->memo['average_sale'] = $this->memo['average_sale'] ?? self::divide( Closure_Store::sum( $this->period_amounts()['sales'] ), (string) $this->sales_count() );
		return $this->memo['average_sale'];
	}

	/** Non-voided no-sale movements. */
	public function drawer_openings(): int {
		return $this->terms()['no_sales'];
	}

	/** Decimal division uses the same SQL precision as Closure_Store::sum, never floats.
	 *
	 * @param string $amount Decimal numerator.
	 * @param string $divisor Decimal divisor; zero produces zero.
	 * @throws \RuntimeException On calculation failure.
	 */
	private static function divide( string $amount, string $divisor ): string {
		global $wpdb;
		$result = $wpdb->get_var( $wpdb->prepare( 'SELECT CAST(COALESCE(CAST(%s AS DECIMAL(65,4)) / NULLIF(CAST(%s AS DECIMAL(65,4)), 0), 0) AS DECIMAL(65,4))', $amount, $divisor ) );
		if ( null === $result ) {
			throw new \RuntimeException( 'Session division failed.' );
		}
		return $result;
	}

	/**
	 * Whether an order without completion history has completed.
	 *
	 * @param \WC_Order $order   Session order.
	 * @param array     $amounts Captured amounts across all sessions.
	 */
	private static function completed( \WC_Order $order, array $amounts ): bool {
		$status = $order->get_status( 'edit' );
		if ( null !== $order->get_date_paid( 'edit' ) || in_array( $status, array( 'processing', 'completed' ), true ) ) {
			return true;
		}
		if ( '' === $status || in_array( $status, self::OPEN_STATUSES, true ) ) {
			return false;
		}
		$due = (int) round( (float) $order->get_total( 'edit' ) * 10000 );
		$captured = 0;
		foreach ( $amounts as $amount ) {
			$captured += (int) round( (float) $amount * 10000 );
		}
		return $due > 0 && $captured >= $due;
	}

	/** The ledger facts of the session in one streaming pass: legs, the sales count and which
	 * orders are this session's sales. Each order is loaded once, read for its meta only (no
	 * items), and forgotten before the next; nothing here keeps an order alive. This is the pass
	 * the polled sessions endpoint and every expected-balance read pay for.
	 *
	 * @throws \RuntimeException On read failure.
	 */
	private function facts(): array {
		if ( isset( $this->memo['facts'] ) ) {
			return $this->memo['facts'];
		}
		$session_ids = $this->session_ids();
		// Only this index supplies legs; completion-only candidates supply the sale membership.
		$indexed = array();
		$completions = array();
		foreach ( $session_ids as $session_id ) {
			$ids = Order_Meta_Store::order_ids(
				Ledger::SESSION_META_KEY,
				array(
					'value' => strtolower( $session_id ),
					'order' => 'newest',
				)
			);
			if ( null === $ids ) {
				throw new \RuntimeException( 'Session ledger read failed.' );
			}
			$indexed += array_flip( $ids );
			$completions += array_flip( Completion_History::orders_in_session( $session_id ) );
		}
		$ids = array_keys( $indexed + $completions );
		if ( count( $session_ids ) > 1 ) {
			rsort( $ids, SORT_NUMERIC );
		}
		$facts = array(
			'legs' => array(),
			'sales_count' => 0,
			'sale_order_ids' => array(),
			'sale_ids' => array(),
		);
		foreach ( $ids as $id ) {
			$order = wc_get_order( $id );
			try {
				if ( ! $order && isset( $indexed[ $id ] ) ) {
					throw new \RuntimeException( 'Session order could not be read.' );
				}
				if ( ! $order instanceof \WC_Order ) {
					continue;
				}
				$last = null;
				$last_time = null;
				$amounts = array();
				foreach ( Ledger::instance()->read( $order ) as $row ) {
					if ( 'captured' !== ( $row['status'] ?? null ) ) {
						continue;
					}
					$amounts[] = $row['amount'] ?? '0';
					if ( isset( $indexed[ $id ] ) && in_array( $row['session_id'] ?? null, $session_ids, true ) ) {
						$slim = array();
						foreach ( self::LEG_FIELDS as $key ) {
							if ( array_key_exists( $key, $row ) ) {
								$slim[ $key ] = $row[ $key ];
							}
						}
						$facts['legs'][ $id ][] = $slim;
					}
					// A tender correction moves money between tenders, it is not a payment.
					if ( self::is_correction( $row ) ) {
						continue;
					}
					// The later row in the ledger wins when the times are equal or either row has no time.
					$time = self::payment_time( $row );
					if ( null === $last || null === $time || null === $last_time || $time >= $last_time ) {
						$last = $row;
						$last_time = $time;
					}
				}
				$has_legs = isset( $facts['legs'][ $id ] );
				if ( ! $has_legs && ! isset( $completions[ $id ] ) ) {
					continue;
				}
				$history = Completion_History::of( $order );
				// Sale facts belong to the latest completion that names a session. Without history, a completed
				// order is one sale in the session of its last captured payment.
				if ( $history->is_empty() ) {
					$completed = self::completed( $order, $amounts );
					$session_id = $completed ? ( $last['session_id'] ?? null ) : null;
					$counted = in_array( $session_id, $session_ids, true ) ? 1 : 0;
				} else {
					$counted = array_sum( array_map( array( $history, 'in_session' ), $session_ids ) );
					// A completion without a session takes the sale from none: the last one that names a session keeps it.
					$session_id = null;
					foreach ( $history->entries() as $entry ) {
						$session_id = $entry['session'] ?? $session_id;
					}
				}
				$facts['sales_count'] += $counted;
				if ( $counted > 0 ) {
					$facts['sale_order_ids'][] = (int) $id;
				}
				if ( in_array( $session_id, $session_ids, true ) ) {
					$facts['sale_ids'][] = $id;
				}
			} finally {
				// Completion_History also holds the order; release it before loading the next one.
				unset( $order, $history );
				Order_Meta_Store::forget( $id );
			}
		}
		$this->memo['facts'] = $facts;
		return $facts;
	}

	/** The order-level breakdowns of this session's sales (tax rates, discounts, quantities) in a
	 * second streaming pass over the sale ids, loading each order's items once and forgetting the
	 * order before the next. Only the X-report and closure documents pay for this pass.
	 *
	 * @throws \RuntimeException On read failure.
	 */
	private function sale_facts(): array {
		if ( isset( $this->memo['sale_facts'] ) ) {
			return $this->memo['sale_facts'];
		}
		$facts = array(
			'tax_rates' => array(),
			'discount_count' => 0,
			'discount_amounts' => array(),
			'quantities' => array(),
		);
		foreach ( $this->facts()['sale_ids'] as $id ) {
			$order = wc_get_order( $id );
			try {
				if ( ! $order instanceof \WC_Order ) {
					throw new \RuntimeException( 'Session order could not be read.' );
				}
				$this->add_order_tax_rates( $order, $facts['tax_rates'] );
				$facts['discount_count'] += count( $order->get_items( 'coupon' ) );
				$facts['discount_amounts'][] = $order->get_discount_total();
				$facts['discount_amounts'][] = $order->get_discount_tax();
				foreach ( $order->get_items() as $item ) {
					$facts['quantities'][] = (string) $item->get_quantity();
				}
			} finally {
				unset( $order, $item );
				Order_Meta_Store::forget( $id );
			}
		}
		$this->memo['sale_facts'] = $facts;
		return $facts;
	}

	/** Flip a decimal string's sign without float arithmetic.
	 *
	 * @param string $amount Decimal string.
	 */
	private static function negate( string $amount ): string {
		return '-' === substr( $amount, 0, 1 ) ? substr( $amount, 1 ) : '-' . $amount;
	}

	/**
	 * Count the completions in this session (ADR 0040): each completion entry naming the session is
	 * one sale document, so a sale reopened and completed again in the same session counts twice.
	 * An order without completion history counts once, when it has completed, in the session
	 * that took its last payment. This keeps an open session's earlier sales in the count on deploy.
	 *
	 * @throws \RuntimeException On read failure.
	 */
	public function sales_count(): int {
		return $this->facts()['sales_count'];
	}

	/** The orders the sales count counted, from the same pass: the till merges its count by them. */
	public function sale_order_ids(): array {
		return $this->facts()['sale_order_ids'];
	}

	/** Order membership of the same captured-leg snapshot used by the figures. */
	public function order_ids(): array {
		return array_keys( $this->legs() );
	}

	/** Ledger row membership, including each tender of a split payment. */
	public function ledger_row_ids(): array {
		return array_column( array_merge( array(), ...array_values( $this->legs() ) ), 'id' );
	}

	/** Refund membership of the same memoised snapshot used by expected balances. */
	public function refund_ids(): array {
		return array_keys( $this->refund_records() );
	}

	/** Versions of the captured ledger rows used by the shared snapshot. */
	public function ledger_rows(): array {
		return array_map(
			static function ( $row ) {
				return array(
					'id' => $row['id'],
					'updated_at_gmt' => $row['updated_at_gmt'] ?? null,
					'status' => $row['status'],
					// Detect financial edits without exposing tender amounts to blind counters.
					'version' => hash_hmac(
						'sha256',
						wp_json_encode(
							array(
								$row['id'],
								$row['status'],
								$row['amount'] ?? null,
								$row['refunded_amount'] ?? null,
								self::tender_key( $row ),
								$row['updated_at_gmt'] ?? null,
							)
						),
						wp_salt( 'auth' )
					),
				);
			},
			array_merge( array(), ...array_values( $this->legs() ) )
		);
	}

	/** Refund versions from the same memoised records used by expected balances. */
	public function refund_versions(): array {
		return array_values(
			array_map(
				function ( $refund ) {
					$rows = $this->refund_parent_rows( $refund['parent_id'] );
					// Version only this refund's split; unrelated parent-ledger edits must not invalidate it.
					$allocation = null === $rows ? null : array(
						'amount' => $refund['amount'],
						'rows'   => self::tender_rows( $refund['id'], $refund['amount'], $rows, $this->refund_remainder( $refund ) ),
					);
					return array(
						'id'                 => $refund['id'],
						'updated_at_gmt'     => $refund['updated_at_gmt'],
						'allocation_version' => null === $allocation ? null : hash_hmac( 'sha256', wp_json_encode( $allocation ), wp_salt( 'auth' ) ),
					);
				},
				$this->refund_records()
			)
		);
	}

	/** Split unsigned amounts for closure period and perpetual totals. */
	public function period_amounts(): array {
		if ( isset( $this->memo['period_amounts'] ) ) {
			return $this->memo['period_amounts'];
		}
		$totals = array(
			'sales' => array(),
			'refunds' => array(),
		);
		foreach ( $this->legs() as $rows ) {
			foreach ( $rows as $row ) {
				// A correction pair nets to zero; unsigned, both legs would count as sales.
				if ( self::is_correction( $row ) ) {
					continue;
				}
				$totals[ self::is_refund_tender( $row ) ? 'refunds' : 'sales' ][] = ltrim( $row['amount'], '-' );
			}
		}
		foreach ( $this->refunds() as $refund ) {
			foreach ( $refund['rows'] as $row ) {
				$totals['refunds'][] = ltrim( $row['amount'], '-' );
			}
		}
		$this->memo['period_amounts'] = $totals;
		return $totals;
	}

	/** Count refund records and the raw refund leg forms used by X-reports. */
	public function refund_count(): int {
		$count = count( $this->refunds() );
		foreach ( $this->legs() as $rows ) {
			foreach ( $rows as $row ) {
				if ( self::is_refund_tender( $row ) ) {
					++$count;
				}
			}
		}
		return $count;
	}

	/** Record the legs and refunds counted by this closure.
	 *
	 * @param string $closure_id Closure UUID.
	 * @throws \RuntimeException When a lock, order read or stamp fails.
	 */
	public function stamp( string $closure_id ): void {
		global $wpdb;
		$orders = $this->legs();
		ksort( $orders, SORT_NUMERIC );
		foreach ( $orders as $order_id => $legs ) {
			if ( ! Order_Lock::instance()->acquire( $order_id, self::STAMP_LOCK_WAIT_SECONDS ) ) {
				throw new \RuntimeException( 'Closure stamp lock failed.' );
			}
			$this->locked_orders[] = $order_id;
			$order = wc_get_order( $order_id );
			if ( ! $order instanceof \WC_Order ) {
				throw new \RuntimeException( 'Closure stamp: order could not be read.' );
			}
			Ledger::instance()->stamp_closure( $order, array_column( $legs, 'id' ), $closure_id );
			unset( $order );
			Order_Meta_Store::forget( $order_id );
		}
		// The refund writers ask this stamp, not the clock, whether a refund was inside the closure.
		foreach ( array_keys( $this->refunds() ) as $id ) {
			$record = $this->refund_records()[ $id ];
			$refund = wc_get_order( $id );
			if ( ! $refund instanceof \WC_Order_Refund ) {
				throw new \RuntimeException( 'Closure refund stamp failed.' );
			}
			$refund->update_meta_data( '_wcpos_closure', $closure_id );
			// The stamp says the refund was counted; this says which of its allocations were, read from the same ledger.
			$counted = array();
			foreach ( self::attributed_allocations( $id, $record['amount'], $this->refund_parent_rows( $record['parent_id'] ) ?? array() ) as $allocation ) {
				$counted[] = (string) $allocation['row']['id'];
			}
			if ( $counted ) {
				$refund->update_meta_data( self::COUNTED_ALLOCATIONS_META, array_values( array_unique( $counted ) ) );
			}
			$refund->save_meta_data();
			// An unstamped counted refund would later read as a late arrival: fail the closure instead.
			$stored = wc_get_order( $refund->get_id() );
			if ( $stored instanceof \WC_Order_Refund ) {
				$stored->read_meta_data( true );
			}
			if ( '' !== $wpdb->last_error || ! $stored instanceof \WC_Order_Refund || (string) $stored->get_meta( '_wcpos_closure', true ) !== (string) $closure_id ) {
				throw new \RuntimeException( 'Closure refund stamp failed.' );
			}
			unset( $refund, $stored );
			Order_Meta_Store::forget( $id );
			Order_Meta_Store::forget( (int) $record['parent_id'] );
		}
	}

	/** Release only after the caller has committed or rolled back; safe to repeat.
	 *
	 * @param bool $rolled_back Whether the caller rolled the stamp back. The database forgets
	 *                          a rolled-back stamp but WooCommerce's order cache does not: a
	 *                          later closure would then read the stamped copy, write nothing
	 *                          and fail its own verification, so the stamped orders and refunds
	 *                          are evicted here.
	 */
	public function release( bool $rolled_back = false ): void {
		if ( $rolled_back ) {
			$ids = array_merge( $this->locked_orders, array_keys( $this->memo['refunds'] ?? array() ) );
			foreach ( array_unique( array_map( 'intval', $ids ) ) as $id ) {
				Order_Meta_Store::forget( $id );
			}
		}
		foreach ( $this->locked_orders as $order_id ) {
			Order_Lock::instance()->release( $order_id );
		}
		$this->locked_orders = array();
	}

	/** Whether this closure counted the row, never inferred from clocks.
	 *
	 * @param mixed $stamp Row's closure stamp.
	 * @param array $closure Closure row.
	 */
	public static function counted( $stamp, array $closure ): bool {
		return is_string( $stamp ) && '' !== $stamp && $stamp === (string) $closure['id'];
	}

	/** Whether the close that stamped this refund counted its allocation to the payment row.
	 *
	 * @param \WC_Order_Refund $refund Refund, read after the close.
	 * @param string           $row_id Payment row id.
	 */
	public static function allocation_counted( \WC_Order_Refund $refund, string $row_id ): bool {
		$counted = $refund->get_meta( self::COUNTED_ALLOCATIONS_META, true );
		return is_array( $counted ) && in_array( $row_id, array_map( 'strval', $counted ), true );
	}

	/** Captured session legs that this closure did not count.
	 *
	 * @param \WC_Order $order Order object.
	 * @param array     $closure Closure row.
	 */
	public static function late_legs( \WC_Order $order, array $closure ): array {
		$session_ids = ( new Register_Session_Store() )->member_ids( $closure['session_id'] );
		// A caller can still hold the object loaded before the closure stamped it.
		$order = clone $order;
		Order_Meta_Store::reread_meta( $order );
		return array_values(
			array_filter(
				Ledger::instance()->read( $order ),
				static function ( $leg ) use ( $closure, $session_ids ) {
					return 'captured' === ( $leg['status'] ?? null ) && in_array( $leg['session_id'] ?? null, $session_ids, true ) && ! self::counted( $leg['closure_id'] ?? null, $closure );
				}
			)
		);
	}

	/** Map a tender to its drawer/report key.
	 *
	 * @param array $row Tender row.
	 */
	public static function tender_key( array $row ): string {
		// Every cash-kind gateway (pos_cash, cod, an extension's cash tender) is the drawer.
		$method = $row['method'] ?? $row['method_id'];
		return 'cash' === ( $row['kind'] ?? '' ) ? 'cash' : ( array( 'pos_card' => 'card' )[ $method ] ?? $method );
	}

	/** Raw stored rows can carry refund kind or negative amounts, unlike validated legs.
	 *
	 * @param array $row Tender row.
	 */
	public static function is_refund_tender( array $row ): bool {
		if ( self::is_correction( $row ) ) {
			return false;
		}
		return 'refund' === ( $row['kind'] ?? '' ) || '-' === substr( (string) $row['amount'], 0, 1 );
	}

	/** A tender correction leg (#3647): R- or R+, money moved between tenders, never a sale or a refund.
	 *
	 * @param array $row Tender row.
	 */
	public static function is_correction( array $row ): bool {
		return 'tender_correction' === ( $row['entry'] ?? '' );
	}

	/** Payment time in milliseconds since the epoch, or null if missing or unreadable.
	 *
	 * @param array $row Payment row.
	 */
	private static function payment_time( array $row ): ?int {
		$value = $row['created_at_gmt'] ?? null;
		if ( ! is_string( $value ) || false === strtotime( $value ) ) {
			return null;
		}
		return (int) ( new \DateTimeImmutable( $value, new \DateTimeZone( 'UTC' ) ) )->format( 'Uv' );
	}

	/** Derive correction deltas without a session, float or movements.
	 *
	 * @param array $rows Tender rows in appearance order.
	 */
	public static function tender_totals( array $rows ): array {
		return self::sum_rows( $rows, array( '0' ) );
	}

	/** Group tenders with cash first and sum exactly through SQL DECIMAL(65,4).
	 *
	 * @param array $rows Tender rows in appearance order.
	 * @param array $cash Opening float and signed movements, or zero.
	 */
	private static function sum_rows( array $rows, array $cash ): array {
		$totals = array( 'cash' => $cash );
		foreach ( $rows as $row ) {
			$totals[ self::tender_key( $row ) ][] = $row['amount'];
		}
		return array_map( array( Closure_Store::class, 'sum' ), $totals );
	}

	/** Attribute a refund to succeeded ledger allocations, with the remainder booked by remainder_tender().
	 *
	 * @param \WC_Order_Refund $refund Refund to attribute.
	 * @param array|null       $ledger_rows Already-read parent ledger, or null to read it here.
	 * @throws \RuntimeException When the parent order cannot be read.
	 */
	public static function refund_tender_rows( \WC_Order_Refund $refund, ?array $ledger_rows = null ): array {
		$order = wc_get_order( $refund->get_parent_id() );
		if ( null === $ledger_rows ) {
			if ( ! $order ) {
				// Silently attributing nothing would let a closure count a zero refund and stamp it.
				throw new \RuntimeException( 'Refund parent order could not be read.' );
			}
			$ledger_rows = Ledger::instance()->read( $order );
		}
		// With the rows passed in, the parent is read only for its payment method: missing reads as none.
		$method = $order instanceof \WC_Order ? (string) $order->get_payment_method() : '';
		return self::tender_rows( $refund->get_id(), $refund->get_amount(), $ledger_rows, self::remainder_tender( (string) $refund->get_meta( self::REFUND_DESTINATION_META, true ), $method ) );
	}

	/** The tender a refund's unallocated remainder is booked to.
	 *
	 * A manual or original-method refund of an order paid by a non-cash method books it to that
	 * method; anything else (a cash refund, no destination, no method, a cash-kind method) to cash.
	 *
	 * @param string $destination The refund's REFUND_DESTINATION_META, '' when missing.
	 * @param string $payment_method The parent order's payment method, '' when none.
	 * @return array{method_id:string,kind:string}
	 */
	public static function remainder_tender( string $destination, string $payment_method ): array {
		$cash = array(
			'method_id' => 'pos_cash',
			'kind' => 'cash',
		);
		if ( '' === $payment_method || ! in_array( $destination, array( 'manual', 'original_method' ), true ) ) {
			return $cash;
		}
		$gateway = Descriptor_Builder::instance()->gateway( $payment_method );
		$kind = null === $gateway ? 'other' : Descriptor_Builder::resolve_kind( $gateway );
		return 'cash' === $kind ? $cash : array(
			'method_id' => $payment_method,
			'kind' => $kind,
		);
	}

	/** Attribute the refund amount to tenders in ledger order.
	 *
	 * @param int   $refund_id Refund ID.
	 * @param mixed $amount Refund amount as read from WooCommerce.
	 * @param array $ledger_rows Parent ledger rows.
	 * @param array $remainder The remainder's tender, from remainder_tender().
	 */
	private static function tender_rows( int $refund_id, $amount, array $ledger_rows, array $remainder ): array {
		$rows = array();
		$remaining = Money::minor( $amount );
		foreach ( self::attributed_allocations( $refund_id, $amount, $ledger_rows ) as $allocation ) {
			$remaining -= $allocation['minor'];
			$rows[] = array(
				'method_id' => $allocation['row']['method_id'],
				'kind' => $allocation['row']['kind'],
				'amount' => Money::format( -$allocation['minor'] ),
				'refund_id' => $refund_id,
			);
		}
		if ( $remaining > 0 ) {
			$rows[] = array(
				'method_id' => $remainder['method_id'],
				'kind' => $remainder['kind'],
				'amount' => Money::format( -$remaining ),
				'refund_id' => $refund_id,
			);
		}
		return $rows;
	}

	/** The succeeded allocations a refund is attributed to, in ledger order, together at most the refund.
	 *
	 * @param int   $refund_id Refund ID.
	 * @param mixed $amount Refund amount as read from WooCommerce.
	 * @param array $ledger_rows Parent ledger rows.
	 * @return array[] Each `row` (the ledger row) and `minor` (the attributed amount in minor units).
	 */
	private static function attributed_allocations( int $refund_id, $amount, array $ledger_rows ): array {
		$attributed = array();
		$remaining  = Money::minor( $amount );
		// A succeeded allocation is a fact about the refund, kept even if its row was voided later.
		foreach ( $ledger_rows as $row ) {
			foreach ( $row['refunds'] ?? array() as $allocation ) {
				if ( 'succeeded' === $allocation['status'] && (int) $allocation['id'] === $refund_id && $remaining > 0 && Money::minor( $allocation['amount'] ) > 0 ) {
					// Rows written before the handler-result checks may over- or mis-allocate: attribute at most the refund, never a negative.
					$minor        = min( Money::minor( $allocation['amount'] ), $remaining );
					$remaining   -= $minor;
					$attributed[] = array(
						'row' => $row,
						'minor' => $minor,
					);
				}
			}
		}
		return $attributed;
	}

	/** Resolve tenders only for callers consuming financial figures.
	 *
	 * @throws \RuntimeException On read failure.
	 */
	public function refunds(): array {
		if ( isset( $this->memo['refunds'] ) ) {
			return $this->memo['refunds'];
		}
		$result = array();
		foreach ( $this->refund_records() as $id => $refund ) {
			$rows = $this->refund_parent_rows( $refund['parent_id'] );
			if ( null === $rows ) {
				throw new \RuntimeException( 'Refund parent order could not be read.' );
			}
			$result[ $id ] = array(
				'id'          => $refund['id'],
				'refunded_by' => $refund['refunded_by'],
				'rows'        => self::tender_rows( $refund['id'], $refund['amount'], $rows, $this->refund_remainder( $refund ) ),
			);
		}
		$this->memo['refunds'] = $result;
		return $result;
	}

	/** The remainder tender of a refund record, once refund_parent_rows() has read its parent.
	 *
	 * @param array $record Refund record from refund_records().
	 */
	private function refund_remainder( array $record ): array {
		return self::remainder_tender( $record['destination'], $this->memo['refund_parent_methods'][ $record['parent_id'] ] ?? '' );
	}

	/** Freeze the parent ledger shared by allocation versions and tender attribution.
	 *
	 * @param int $parent_id Order supplying the allocations.
	 */
	private function refund_parent_rows( int $parent_id ): ?array {
		if ( array_key_exists( $parent_id, $this->memo['refund_parents'] ?? array() ) ) {
			return $this->memo['refund_parents'][ $parent_id ];
		}
		$order = wc_get_order( $parent_id );
		try {
			$this->memo['refund_parent_methods'][ $parent_id ] = $order instanceof \WC_Order ? (string) $order->get_payment_method() : '';
			$rows = null;
			if ( $order instanceof \WC_Order ) {
				$rows = array();
				foreach ( Ledger::instance()->read( $order ) as $row ) {
					if ( empty( $row['refunds'] ) || ! is_array( $row['refunds'] ) ) {
						continue;
					}
					$slim = array();
					foreach ( array( 'id', 'method_id', 'kind' ) as $key ) {
						if ( array_key_exists( $key, $row ) ) {
							$slim[ $key ] = $row[ $key ];
						}
					}
					foreach ( $row['refunds'] as $index => $allocation ) {
						// Skip corrupt entries: a non-array never counts as a succeeded allocation.
						if ( ! is_array( $allocation ) ) {
							continue;
						}
						$slim['refunds'][ $index ] = array();
						foreach ( array( 'id', 'status', 'amount' ) as $key ) {
							if ( array_key_exists( $key, $allocation ) ) {
								$slim['refunds'][ $index ][ $key ] = $allocation[ $key ];
							}
						}
					}
					$rows[] = $slim;
				}
			}
			$this->memo['refund_parents'][ $parent_id ] = $rows;
		} finally {
			unset( $order );
			Order_Meta_Store::forget( $parent_id );
		}
		return $rows;
	}

	/** Read refund identities and versions without resolving their tenders.
	 *
	 * @throws \RuntimeException On read failure.
	 */
	private function refund_records(): array {
		if ( isset( $this->memo['refund_records'] ) ) {
			return $this->memo['refund_records'];
		}
		$refunds = array();
		foreach ( $this->session_ids() as $session_id ) {
			$ids = Order_Meta_Store::order_ids(
				'_wcpos_session',
				array(
					'value_ci' => $session_id,
					'type'     => 'shop_order_refund',
					'order'    => 'newest',
				)
			);
			if ( null === $ids ) {
				throw new \RuntimeException( 'Session refunds read failed.' );
			}
			$refunds += array_flip( $ids );
		}
		$ids = array_keys( $refunds );
		rsort( $ids, SORT_NUMERIC );
		$result = array();
		foreach ( $ids as $id ) {
			$refund = wc_get_order( $id );
			// Loading a refund also caches its parent's meta, which holds the parent's whole ledger.
			$parent_id = $refund instanceof \WC_Order_Refund ? $refund->get_parent_id() : 0;
			try {
				if ( ! $refund instanceof \WC_Order_Refund ) {
					throw new \RuntimeException( 'Session refund could not be read.' );
				}
				$modified      = $refund->get_date_modified( 'edit' );
				$result[ $id ] = array(
					'id'             => $refund->get_id(),
					'parent_id'      => $refund->get_parent_id(),
					'amount'         => $refund->get_amount(),
					'updated_at_gmt' => $modified ? gmdate( 'Y-m-d H:i:s', $modified->getTimestamp() ) : null,
					'refunded_by'    => $refund->get_refunded_by(),
					'destination'    => (string) $refund->get_meta( self::REFUND_DESTINATION_META, true ),
				);
			} finally {
				unset( $refund );
				Order_Meta_Store::forget( $id );
				if ( $parent_id > 0 ) {
					Order_Meta_Store::forget( $parent_id );
				}
			}
		}
		$this->memo['refund_records'] = $result;
		return $result;
	}

	/** Read all captured session rows in either storage mode; fiscal totals cannot truncate.
	 *
	 * @throws \RuntimeException On read failure.
	 */
	public function legs(): array {
		return $this->facts()['legs'];
	}
}
