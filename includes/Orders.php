<?php
/**
 * WCPOS Orders Class
 * Extends WooCommerce Orders.
 *
 * @author   Paul Kilmurray <paul@kilbot.com>
 *
 * @see     http://wcpos.com
 * @package WCPOS\WooCommercePOS
 */

namespace WCPOS\WooCommercePOS;

use WC_Abstract_Order;
use WC_Coupon;
use WC_Order;
use WC_Order_Item;
use WC_Order_Item_Product;
use WC_Order_Item_Shipping;
use WC_Payment_Gateway;
use WC_Discounts;
use WC_Product;
use WC_Product_Simple;
use WC_Tax;
use WCPOS\WooCommercePOS\Payments\Gateway_Contract;
use WCPOS\WooCommercePOS\Payments\Paid_Date_Suppression;

/**
 * Orders Class
 * - runs for all life cycles.
 */
class Orders {
	/**
	 * Stack frames searched for a MyParcel caller — see is_myparcel_caller().
	 *
	 * MyParcel's own call reaches the helper at frame 5; ten keeps that and
	 * misses a MyParcel hook far down the stack, such as one a status
	 * transition (and its emails, which need the misc product) runs under.
	 */
	private const MYPARCEL_CALLER_FRAMES = 10;

	/**
	 * WCPOS's own two order statuses, without the wc- prefix: "is this one of ours?".
	 *
	 * @var string[]
	 */
	public const POS_STATUSES = array( 'pos-open', 'pos-partial' );

	/**
	 * Map of temporary product IDs to category IDs for coupon validation.
	 *
	 * Static because multiple Orders instances may register hooks on the same
	 * filter (plugin init + test setUp). All instances must recognize temp IDs
	 * assigned by any other instance to avoid invalid DB reads.
	 *
	 * @var array<int, int[]>
	 */
	private static $temp_product_categories = array();

	/**
	 * Counter for generating unique temporary product IDs.
	 *
	 * Initialized with a random offset per request to avoid collisions when
	 * a persistent object cache backend (Redis/Memcached) is active and
	 * concurrent requests prime the same cache groups.
	 *
	 * @var int
	 */
	private static $temp_id_counter = 0;

	/**
	 * Armed date_paid suppressions, keyed by order id — see arm_paid_date_suppression().
	 *
	 * Each entry: `filter` (the callback on woocommerce_payment_complete_order_status),
	 * `from` (the order's status when the suppression was armed) and `to` (the
	 * configured status the gateway is about to write).
	 *
	 * @var array<int, array{filter: callable, from: string, to: string}>
	 */
	private $paid_date_suppressions = array();

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->register_order_status();
		add_filter( 'wc_order_statuses', array( $this, 'wc_order_statuses' ), 10, 1 );
		add_filter( 'woocommerce_order_needs_payment', array( $this, 'order_needs_payment' ), 10, 3 );
		add_filter( 'wc_order_is_editable', array( $this, 'order_is_editable' ), 10, 2 );
		add_filter( 'woocommerce_valid_order_statuses_for_payment', array( $this, 'valid_order_statuses_for_payment' ), 10, 2 );
		add_filter( 'woocommerce_valid_order_statuses_for_payment_complete', array( $this, 'valid_order_statuses_for_payment_complete' ), 10, 2 );
		add_filter( 'woocommerce_order_is_pending_statuses', array( $this, 'order_is_pending_statuses' ), 10, 1 );
		add_filter( 'wc_stripe_allowed_payment_processing_statuses', array( $this, 'stripe_allowed_payment_processing_statuses' ), 10, 1 );
		add_filter( 'woocommerce_analytics_excluded_order_statuses', array( $this, 'analytics_excluded_order_statuses' ), 10, 1 );
		add_filter( 'woocommerce_payment_complete_order_status', array( $this, 'payment_complete_order_status' ), 10, 3 );
		add_filter( 'woocommerce_payment_complete_order_status', array( $this, 'cod_payment_complete_order_status' ), 11, 3 );
		add_filter( 'woocommerce_bacs_process_payment_order_status', array( $this, 'offline_process_payment_order_status' ), 10, 2 );
		add_filter( 'woocommerce_cheque_process_payment_order_status', array( $this, 'offline_process_payment_order_status' ), 10, 2 );
		add_filter( 'woocommerce_cod_process_payment_order_status', array( $this, 'offline_process_payment_order_status' ), 10, 2 );
		// PHP_INT_MAX: the redirect is the decision input and gateways rewrite it on
		// this same filter — Stripe swaps get_return_url() for a #confirm-pi hash at
		// 99999 when the intent needs 3DS. Reading it earlier closes a sale the
		// customer is still confirming.
		add_filter( 'woocommerce_payment_successful_result', array( $this, 'apply_unpaid_gateway_order_status' ), PHP_INT_MAX, 2 );
		add_filter( 'woocommerce_hidden_order_itemmeta', array( $this, 'hidden_order_itemmeta' ) );
		add_filter( 'woocommerce_order_item_product', array( $this, 'order_item_product' ), 10, 2 );
		add_filter( 'woocommerce_order_get_tax_location', array( $this, 'get_tax_location' ), 10, 2 );
		add_action( 'woocommerce_order_item_after_calculate_taxes', array( $this, 'order_item_after_calculate_taxes' ) );
		add_action( 'woocommerce_order_item_shipping_after_calculate_taxes', array( $this, 'order_item_after_calculate_taxes' ) );
		add_action( 'woocommerce_order_item_fee_after_calculate_taxes', array( __CLASS__, 'fee_after_calculate_taxes' ), 10, 2 );
		add_filter( 'woocommerce_order_recalculate_coupons_coupon_object', array( Services\Quick_Discount::class, 'recalculate_coupon_object' ), 10, 4 );
		add_filter( 'woocommerce_coupon_get_items_to_validate', array( $this, 'coupon_get_items_to_validate' ), 10, 2 );
		add_filter( 'woocommerce_coupon_is_valid_for_product', array( $this, 'coupon_is_valid_for_product' ), 10, 4 );
		add_action( 'woocommerce_order_after_calculate_totals', array( __CLASS__, 'cleanup_temp_caches' ), 999 );
	}

	/**
	 * Add custom POS order statuses.
	 *
	 * @param array $order_statuses Existing order statuses.
	 *
	 * @return array
	 */
	public function wc_order_statuses( array $order_statuses ): array {
		$order_statuses['wc-pos-open']    = /* translators: POS order status label. */ _x( 'POS - Open', 'Order status', 'woocommerce-pos' );
		$order_statuses['wc-pos-partial'] = _x( 'POS - Partial Payment', 'Order status', 'woocommerce-pos' );

		return $order_statuses;
	}

	/**
	 * WooCommerce order-pay form won't allow processing of orders with total = 0.
	 *
	 * NOTE: $needs_payment is meant to be a boolean, but I have seen it as null.
	 *
	 * @param bool              $needs_payment        Whether payment is needed.
	 * @param WC_Abstract_Order $order                The order object.
	 * @param array             $valid_order_statuses Valid order statuses for payment.
	 *
	 * @return bool
	 */
	public function order_needs_payment( $needs_payment, WC_Abstract_Order $order, array $valid_order_statuses ) {
		// If the order total is zero and status is a POS status, then allow payment to be taken, ie: Gift Card.
		if ( 0 == $order->get_total() && \in_array( $order->get_status(), self::POS_STATUSES, true ) ) {
			return true;
		}

		return $needs_payment;
	}

	/**
	 * Both POS open statuses are editable on every request, not only in wp-admin: the push
	 * lane's `reopen_required` gate reads is_editable() (ADR 0040 rule 4), and a layaway
	 * (`pos-partial`, derived from the ledger) takes a line edit without a status flip.
	 *
	 * @param bool              $is_editable Whether the order is editable.
	 * @param WC_Abstract_Order $order       The order object.
	 *
	 * @return bool
	 */
	public function order_is_editable( $is_editable, WC_Abstract_Order $order ) {
		return \in_array( $order->get_status(), self::POS_STATUSES, true ) ? true : $is_editable;
	}

	/**
	 * Note: the wc- prefix is not used here because it is added by WooCommerce.
	 *
	 * @param array             $order_statuses Valid order statuses.
	 * @param WC_Abstract_Order $order          The order object.
	 *
	 * @return array
	 */
	public function valid_order_statuses_for_payment( array $order_statuses, WC_Abstract_Order $order ): array {
		array_push( $order_statuses, ...self::POS_STATUSES );

		return $order_statuses;
	}

	/**
	 * Valid order statuses for payment complete.
	 *
	 * @param array             $order_statuses Valid order statuses.
	 * @param WC_Abstract_Order $order          The order object.
	 *
	 * @return array
	 */
	public function valid_order_statuses_for_payment_complete( array $order_statuses, WC_Abstract_Order $order ): array {
		array_push( $order_statuses, ...self::POS_STATUSES );

		return $order_statuses;
	}

	/**
	 * Treat the WCPOS statuses as "pending" wherever core asks.
	 *
	 * The wc_get_is_pending_statuses() function is what the order-pay page, the Store API and
	 * WooPayments' duplicate-prevention use to decide that stock is already held;
	 * a pos-open order failing that test is re-validated as if it were a failed order.
	 *
	 * @param array $statuses Pending statuses (without the wc- prefix).
	 *
	 * @return array
	 */
	public function order_is_pending_statuses( array $statuses ): array {
		return $this->add_pos_statuses( $statuses );
	}

	/**
	 * Let Stripe finish asynchronous payments on WCPOS orders.
	 *
	 * Stripe refuses 3DS returns, redirect methods and webhook completions for any
	 * order outside this list (default: pending, failed) — the money is taken and
	 * the order stays pos-open. Same extension point Stripe's own voucher methods use.
	 *
	 * @param array $statuses Statuses Stripe will process a payment for.
	 *
	 * @return array
	 */
	public function stripe_allowed_payment_processing_statuses( array $statuses ): array {
		return $this->add_pos_statuses( $statuses );
	}

	/**
	 * Keep open carts and half-paid orders out of WooCommerce Analytics.
	 *
	 * Analytics counts every status that is not excluded, and core excludes only
	 * pending/failed/cancelled, so without this an order still sitting in the till
	 * is reported as a full sale.
	 *
	 * @param array $statuses Statuses excluded from Analytics (without the wc- prefix).
	 *
	 * @return array
	 */
	public function analytics_excluded_order_statuses( array $statuses ): array {
		return $this->add_pos_statuses( $statuses );
	}

	/**
	 * Append the WCPOS statuses to a status list without duplicating them.
	 *
	 * @param array $statuses Statuses without the wc- prefix.
	 *
	 * @return array
	 */
	private function add_pos_statuses( array $statuses ): array {
		foreach ( self::POS_STATUSES as $status ) {
			if ( ! \in_array( $status, $statuses, true ) ) {
				$statuses[] = $status;
			}
		}

		return $statuses;
	}

	/**
	 * Payment complete order status.
	 * POS orders are also matched by order origin because gateway webhooks and
	 * reconciliation crons complete payment outside POS requests.
	 *
	 * Paid_Date_Suppression distinguishes unpaid status writes from real payments.
	 *
	 * @param string            $status Order status.
	 * @param int               $id     Order ID.
	 * @param WC_Abstract_Order $order  The order object.
	 *
	 * @return string
	 */
	public function payment_complete_order_status( string $status, int $id, WC_Abstract_Order $order ): string {
		if ( wcpos_request() || wcpos_is_pos_order( $order ) ) {
			$configured = $this->normalize_status( $this->get_gateway_order_status( $order->get_payment_method() ), $status );

			if (
				Paid_Date_Suppression::withholds( $order, $configured )
				&& ! \in_array( $configured, wc_get_is_paid_statuses(), true )
			) {
				return '';
			}

			return $configured;
		}

		return $status;
	}

	/**
	 * Keep the configured status on a paid POS order taken by cash on delivery.
	 *
	 * WooCommerce's COD gateway answers 'completed' on this filter at priority 10, after
	 * payment_complete_order_status(). Only a paid order is corrected: WooCommerce asks
	 * the same filter to decide the paid date of an unpaid one.
	 *
	 * @param mixed             $status Status answered so far; another plugin's callback may have returned nothing.
	 * @param int               $id     Order ID.
	 * @param WC_Abstract_Order $order  The order object.
	 *
	 * @return mixed
	 */
	public function cod_payment_complete_order_status( $status, int $id, WC_Abstract_Order $order ) {
		if ( ! $order instanceof WC_Order || 'cod' !== $order->get_payment_method() || ! $order->get_date_paid( 'edit' ) ) {
			return $status;
		}

		return $this->payment_complete_order_status( (string) $status, $id, $order );
	}

	/**
	 * Process payment order status for offline gateways (BACS, cheque, COD).
	 *
	 * @param string            $status Order status from gateway.
	 * @param WC_Abstract_Order $order  The order object.
	 *
	 * @return string
	 */
	public function offline_process_payment_order_status( string $status, WC_Abstract_Order $order ): string {
		if ( ! wcpos_request() || ! Gateways::is_cashier_request( $order->get_id() ) ) {
			return $status;
		}

		if ( ! $order->get_id() ) {
			return $status;
		}

		if ( ! wcpos_is_pos_order( $order ) ) {
			return $status;
		}

		$configured = $this->normalize_status( $this->get_gateway_order_status( $order->get_payment_method() ), $status );

		/*
		 * The gateway writes this status itself with update_status(), and no money
		 * has been taken at the till. payment_complete_order_status() reports the
		 * configured status as this order's paid status, so set_status() would
		 * stamp date_paid the moment the order lands on it — booking a pending
		 * "pay by invoice" or on-hold bank-transfer order as revenue. Suppress the
		 * stamp for that write when the configured status is one WooCommerce
		 * does not itself call paid; a paid status keeps WooCommerce's own
		 * behaviour (core stamps date_paid for COD landing on processing).
		 *
		 * This filter runs before the gateway's update_status(), so the
		 * suppression is armed here and released once the order object is saved
		 * — see release_paid_date_suppression_after_save().
		 */
		if ( $order instanceof WC_Order && ! \in_array( $configured, wc_get_is_paid_statuses(), true ) ) {
			$this->arm_paid_date_suppression( $order, $configured );
		}

		return $configured;
	}

	/**
	 * Suppress the date_paid stamp for one order until the gateway's status write.
	 *
	 * Scoped to the order id by Paid_Date_Suppression.
	 *
	 * Released on `woocommerce_after_order_object_save` for that order once the
	 * save is the status write it was armed for (see
	 * release_paid_date_suppression_after_save()), and on `shutdown` as a
	 * backstop so a write that never happens cannot leave it armed.
	 *
	 * @param WC_Order $order      The order the gateway is about to write.
	 * @param string   $configured The configured status it is about to write.
	 */
	private function arm_paid_date_suppression( WC_Order $order, string $configured ): void {
		$order_id = $order->get_id();
		if ( isset( $this->paid_date_suppressions[ $order_id ] ) ) {
			return;
		}

		// See Paid_Date_Suppression for the shared withholding rule.
		$suppress = Paid_Date_Suppression::filter_for( $order_id, $configured );

		$this->paid_date_suppressions[ $order_id ] = array(
			'filter' => $suppress,
			'from'   => $order->get_status(),
			'to'     => $configured,
		);

		add_filter( 'woocommerce_payment_complete_order_status', $suppress, PHP_INT_MAX, 3 );
		add_action( 'woocommerce_after_order_object_save', array( $this, 'release_paid_date_suppression_after_save' ), 10, 1 );
		add_action( 'shutdown', array( $this, 'release_all_paid_date_suppressions' ) );
	}

	/**
	 * Release the date_paid suppression once the order it was armed for has had
	 * its status written.
	 *
	 * A save that does not land the order on the configured status is not that
	 * write — a later callback on the same process-payment filter persisting
	 * gateway metadata, or an interim status, for instance — and releasing on
	 * it would let the gateway's own update_status() stamp date_paid after all.
	 * Such a save keeps the suppression; the shutdown backstop still clears it
	 * if the write never comes, and the filter itself only suppresses while the
	 * order reads as the configured status. An order already sitting on the
	 * configured status has nothing to transition, so any save releases it.
	 *
	 * @param WC_Abstract_Order $order The saved order.
	 */
	public function release_paid_date_suppression_after_save( $order ): void {
		if ( ! $order instanceof WC_Abstract_Order ) {
			return;
		}

		$entry = $this->paid_date_suppressions[ $order->get_id() ] ?? null;
		if ( null === $entry ) {
			return;
		}

		if ( $entry['from'] !== $entry['to'] && $order->get_status() !== $entry['to'] ) {
			return;
		}

		$this->release_paid_date_suppression( $order->get_id() );
	}

	/**
	 * Release every armed date_paid suppression.
	 */
	public function release_all_paid_date_suppressions(): void {
		foreach ( array_keys( $this->paid_date_suppressions ) as $order_id ) {
			$this->release_paid_date_suppression( (int) $order_id );
		}
	}

	/**
	 * Remove one order's date_paid suppression from the filter.
	 *
	 * @param int $order_id Order ID.
	 */
	private function release_paid_date_suppression( int $order_id ): void {
		if ( ! isset( $this->paid_date_suppressions[ $order_id ] ) ) {
			return;
		}

		remove_filter( 'woocommerce_payment_complete_order_status', $this->paid_date_suppressions[ $order_id ]['filter'], PHP_INT_MAX );
		unset( $this->paid_date_suppressions[ $order_id ] );

		if ( empty( $this->paid_date_suppressions ) ) {
			remove_action( 'woocommerce_after_order_object_save', array( $this, 'release_paid_date_suppression_after_save' ), 10 );
			remove_action( 'shutdown', array( $this, 'release_all_paid_date_suppressions' ) );
		}
	}

	/**
	 * Normalise a configured gateway order status for the WooCommerce status filters.
	 *
	 * Both `woocommerce_payment_complete_order_status` and the offline gateway
	 * `*_process_payment_order_status` filters expect a status *without* the `wc-`
	 * prefix, so the prefix is stripped and the result validated against the
	 * registered order statuses. Anything empty or unrecognised falls back.
	 *
	 * @param string $candidate The configured status, which may carry the `wc-` prefix.
	 * @param string $fallback  Status to return when the candidate is empty or unknown.
	 *
	 * @return string
	 */
	private function normalize_status( string $candidate, string $fallback ): string {
		$normalized_status = 0 === strpos( $candidate, 'wc-' )
			? substr( $candidate, 3 )
			: $candidate;

		if ( '' === $normalized_status ) {
			return $fallback;
		}

		$valid_statuses = array_map(
			function ( string $order_status ): string {
				return 0 === strpos( $order_status, 'wc-' )
					? substr( $order_status, 3 )
					: $order_status;
			},
			array_keys( wc_get_order_statuses() )
		);

		return \in_array( $normalized_status, $valid_statuses, true )
			? $normalized_status
			: $fallback;
	}

	/**
	 * Apply the configured POS order status when a gateway settles without payment.
	 *
	 * The generic form of offline_process_payment_order_status(). Those three
	 * gateways are hooked by name only because BACS, cheque and COD each expose a
	 * `woocommerce_{id}_process_payment_order_status` filter. A gateway that takes
	 * no money at the till and exposes no such filter — a quote, invoice or
	 * purchase-order gateway — returned success while leaving the order at
	 * pos-open, so the configured status was never applied and the till never
	 * finished the sale. `woocommerce_payment_successful_result` is the seam every
	 * gateway passes through: WooCommerce applies it after any successful
	 * process_payment(), including on the POS pay page.
	 *
	 * Deliberately narrow, because "returned success but left the order open" is
	 * also what a gateway awaiting an async confirmation looks like:
	 *
	 * - `pos-open` only, never `pos-partial` — a partial tender is still owed
	 *   money, and closing it would lose that.
	 * - no `date_paid` — money moving means the payment_complete path owns the
	 *   status.
	 * - the gateway must be enabled for POS *and* carry an explicitly stored
	 *   status. The settings view synthesizes `wc-completed` for every installed
	 *   gateway it has never seen, so trusting the computed value would mark an
	 *   unconfigured third-party gateway Completed with no money taken.
	 * - the gateway's redirect must be the order's own received page. That is
	 *   the gateway saying it is finished; any other target means it is still
	 *   collecting the money — see redirect_targets_order_received().
	 * - the gateway must not be one that moves money, read from the capability
	 *   WooCommerce has every gateway declare: refunds. A gateway that can give
	 *   money back takes money; if it hands the customer to the received page
	 *   without having taken it, the payment is pending (a bank transfer, an
	 *   async method) and its webhook owns the status. A quote, invoice or
	 *   purchase-order gateway cannot refund, because nothing was ever paid.
	 *
	 * @param array $result   Gateway result, passed through untouched.
	 * @param int   $order_id Order ID.
	 *
	 * @return array
	 */
	public function apply_unpaid_gateway_order_status( $result, $order_id ) {
		if ( ! wcpos_request() || ! Gateways::is_cashier_request( (int) $order_id ) ) {
			return $result;
		}

		$order = wc_get_order( $order_id );

		if ( ! $order instanceof WC_Order || ! wcpos_is_pos_order( $order ) ) {
			return $result;
		}

		if ( ! $order->has_status( 'pos-open' ) || $order->get_date_paid( 'edit' ) ) {
			return $result;
		}

		if ( ! \is_array( $result ) || ! $this->redirect_targets_order_received( $result, $order ) ) {
			return $result;
		}

		$gateway_id = $order->get_payment_method();

		if ( $this->gateway_moves_money( $gateway_id ) ) {
			return $result;
		}
		$configured = $this->get_stored_gateway_order_status( $gateway_id );

		if ( '' === $configured ) {
			return $result;
		}

		$status = $this->normalize_status( $configured, '' );

		if ( '' === $status || $order->has_status( $status ) ) {
			return $result;
		}

		/*
		 * See Paid_Date_Suppression for the shared withholding rule.
		 * A paid configured status is suppressed here too because no money was taken.
		 */
		$target_id          = $order->get_id();
		$suppress_paid_date = Paid_Date_Suppression::filter_for( $target_id, $status );

		add_filter( 'woocommerce_payment_complete_order_status', $suppress_paid_date, PHP_INT_MAX, 3 );

		try {
			/*
			 * update_status()'s return value is deliberately not checked. It reports
			 * false only when the order has no id — impossible here — because
			 * WC_Abstract_Order::save() and WC_Order::status_transition() each catch
			 * Exception themselves and handle_exception() does not rethrow, so a
			 * throwing hook never reaches update_status()'s own catch and it still
			 * returns true. Nor could the checkout be aborted from here:
			 * WC_Form_Handler::pay_action() applies this filter inside its
			 * `'success' === $result['result']` branch and redirects unconditionally
			 * on the next line.
			 */
			$order->update_status(
				$status,
				/* translators: %s: payment gateway title. */
				sprintf( __( 'Order status set by %s; no payment was taken at the till.', 'woocommerce-pos' ), $order->get_payment_method_title() )
			);
		} finally {
			// Must come off even if a status-change handler throws: left in place it
			// would suppress the configured status, and date_paid, for every later
			// payment in this request.
			remove_filter( 'woocommerce_payment_complete_order_status', $suppress_paid_date, PHP_INT_MAX );
		}

		return $result;
	}

	/**
	 * Whether a successful gateway result sends the customer to the order's received page.
	 *
	 * The redirect is the one thing every gateway declares about what happens
	 * next, and it separates the two shapes that both "return success and leave
	 * the order open":
	 *
	 * - A gateway that is finished sends the customer to the received page,
	 *   `get_return_url( $order )`. Quotes, invoices, purchase orders, BACS,
	 *   cheque and COD all do. No money will ever move through it, so the
	 *   configured POS status is the only thing that closes the sale.
	 * - A gateway that still has to collect the money sends them somewhere else:
	 *   a hosted checkout off-site (Dintero, Mollie, PayPal, Klarna), or an
	 *   on-site pay or receipt page that posts a form to one. It settles the
	 *   order later, from its callback, through payment_complete(). Acting on
	 *   this shape marked the order Completed while the cashier was still
	 *   looking at the hosted checkout (1.10.20–1.10.22): Dintero's capture
	 *   handler then found no transaction and bounced the order to on-hold, and
	 *   the till — which reads any status outside its open/unpaid set as a
	 *   finished sale — opened the receipt before a payment method was chosen.
	 *
	 * Compared without scheme or trailing slash: `get_return_url()` may upgrade to
	 * https, and a gateway may append its own arguments. Both the order's received
	 * URL and its `woocommerce_get_return_url`-filtered form are accepted, so a
	 * plugin that moves the thank-you page still matches — see is_same_page() for
	 * what "same page" means on plain permalinks, where the page is in the query.
	 *
	 * A redirect carrying a fragment never matches. A fragment on a thank-you URL
	 * is a gateway's instruction to its own script to do something before the sale
	 * is done (Stripe's and WooPayments' `#confirm-pi…` 3DS hand-off); a gateway
	 * that is finished has no reason to add one. Nor does a missing or relative
	 * redirect match: WooCommerce's pay handler would redirect to it unchanged,
	 * and nothing here can tell what it is.
	 *
	 * @param array    $result Gateway result from process_payment().
	 * @param WC_Order $order  The order being paid.
	 *
	 * @return bool
	 */
	private function redirect_targets_order_received( array $result, WC_Order $order ): bool {
		$redirect = isset( $result['redirect'] ) && \is_string( $result['redirect'] ) ? trim( $result['redirect'] ) : '';

		if ( '' === $redirect || false !== strpos( $redirect, '#' ) ) {
			return false;
		}

		$received_url = $order->get_checkout_order_received_url();

		/** This filter is documented in woocommerce/includes/abstracts/abstract-wc-payment-gateway.php */
		$return_url = apply_filters( 'woocommerce_get_return_url', $received_url, $order ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce core hook.

		foreach ( array_unique( array( $received_url, $return_url ) ) as $candidate ) {
			if ( \is_string( $candidate ) && '' !== $candidate && $this->is_same_page( $redirect, $candidate ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether a gateway's redirect lands on the given page.
	 *
	 * Host (case-insensitive), port and path (without a trailing slash) must
	 * match; the scheme is ignored, and a port is compared only when it is not
	 * the scheme's default, so http and https forms of one origin agree while
	 * two services on one host do not.
	 *
	 * The query is compared one way: every argument the page carries must be on
	 * the redirect with the same value, except `key`, which a gateway may drop.
	 * Extra arguments on the redirect are fine (`utm_nooverride`, a gateway's own
	 * tracking). This is what makes plain permalinks safe, where every
	 * WooCommerce page shares the path `/` and the page is its query: the
	 * received page carries `page_id` and the received endpoint (`order-received`,
	 * or whatever the store renamed it to, read from the URL itself rather than
	 * assumed), so the checkout page, the pay page and any other page of the same
	 * site fail to carry one of them.
	 *
	 * @param string $redirect The gateway's redirect.
	 * @param string $page     The page it must land on.
	 *
	 * @return bool
	 */
	private function is_same_page( string $redirect, string $page ): bool {
		$parts_r = wp_parse_url( $redirect );
		$parts_p = wp_parse_url( $page );

		if ( ! \is_array( $parts_r ) || ! \is_array( $parts_p ) ) {
			return false;
		}

		$host_r = strtolower( (string) ( $parts_r['host'] ?? '' ) );
		$host_p = strtolower( (string) ( $parts_p['host'] ?? '' ) );

		if ( '' === $host_r || $host_r !== $host_p ) {
			return false;
		}

		if ( $this->explicit_port( $parts_r ) !== $this->explicit_port( $parts_p ) ) {
			return false;
		}

		$path_r = untrailingslashit( (string) ( $parts_r['path'] ?? '/' ) );
		$path_p = untrailingslashit( (string) ( $parts_p['path'] ?? '/' ) );

		if ( $path_r !== $path_p ) {
			return false;
		}

		parse_str( (string) ( $parts_r['query'] ?? '' ), $query_r );
		parse_str( (string) ( $parts_p['query'] ?? '' ), $query_p );

		foreach ( $query_p as $name => $value ) {
			if ( 'key' === $name ) {
				continue;
			}

			if ( ! isset( $query_r[ $name ] ) || (string) $query_r[ $name ] !== (string) $value ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * The port of a parsed URL, or '' when it is the scheme's default.
	 *
	 * @param array $parts Output of wp_parse_url().
	 *
	 * @return string
	 */
	private function explicit_port( array $parts ): string {
		if ( ! isset( $parts['port'] ) ) {
			return '';
		}

		$port   = (int) $parts['port'];
		$scheme = strtolower( (string) ( $parts['scheme'] ?? '' ) );

		if ( ( 'http' === $scheme && 80 === $port ) || ( 'https' === $scheme && 443 === $port ) ) {
			return '';
		}

		return (string) $port;
	}

	/**
	 * Whether a gateway declares WooCommerce's refund capability.
	 *
	 * The declaration is the gateway's own (`$supports`, through
	 * `WC_Payment_Gateway::supports()` and its filter). A gateway WooCommerce
	 * does not know is taken as not moving money: the merchant stored a POS status
	 * for it, and that choice is the only thing left to act on.
	 *
	 * @param string $gateway_id The payment gateway ID.
	 *
	 * @return bool
	 */
	private function gateway_moves_money( string $gateway_id ): bool {
		if ( '' === $gateway_id ) {
			return false;
		}

		$gateways = Gateways::registered();
		$gateway  = $gateways[ $gateway_id ] ?? null;

		return $gateway instanceof WC_Payment_Gateway && $gateway->supports( 'refunds' );
	}

	/**
	 * Read the explicitly stored per-gateway order status.
	 *
	 * The received page and the POS gateway catalog read the same value, so the
	 * reader lives on Gateway_Contract — see get_stored_order_status() there for
	 * why the raw option, and not the settings view, is the source of intent.
	 *
	 * @param string $gateway_id The payment gateway ID.
	 *
	 * @return string The stored status (may include the wc- prefix), or '' when absent.
	 */
	private function get_stored_gateway_order_status( string $gateway_id ): string {
		return ( new Gateway_Contract() )->get_stored_order_status( $gateway_id );
	}

	/**
	 * Resolve the configured POS order status for a given payment gateway.
	 *
	 * Looks up the per-gateway order_status from payment_gateways settings.
	 * Falls back to 'wc-completed' if no setting is found.
	 *
	 * @param string $gateway_id The payment gateway ID.
	 *
	 * @return string The configured order status (may include wc- prefix).
	 */
	private function get_gateway_order_status( string $gateway_id ): string {
		$gateway_settings = wcpos_get_settings( 'payment_gateways' );

		if (
			is_array( $gateway_settings )
			&& isset( $gateway_settings['gateways'][ $gateway_id ]['order_status'] )
			&& is_string( $gateway_settings['gateways'][ $gateway_id ]['order_status'] )
			&& '' !== $gateway_settings['gateways'][ $gateway_id ]['order_status']
		) {
			return $gateway_settings['gateways'][ $gateway_id ]['order_status'];
		}

		return 'wc-completed';
	}

	/**
	 * Hides uuid from appearing on Order Edit page.
	 *
	 * @param array $meta_keys Hidden meta keys.
	 *
	 * @return array
	 */
	public function hidden_order_itemmeta( array $meta_keys ): array {
		return array_merge( $meta_keys, array( '_woocommerce_pos_uuid', '_woocommerce_pos_tax_status', '_woocommerce_pos_data' ) );
	}

	/**
	 * Filter the product object for an order item.
	 *
	 * @param bool|WC_Product       $product The product object or false if not found.
	 * @param WC_Order_Item_Product $item    The order item object.
	 *
	 * @return bool|WC_Product
	 */
	public function order_item_product( $product, $item ) {
		$pos_data_json = $item->get_meta( '_woocommerce_pos_data', true );

		// For misc products (product_id=0), create a synthetic WC_Product_Simple.
		// Requires _woocommerce_pos_data to distinguish POS items from other plugins.
		if ( 0 === $item->get_product_id() ) {
			if ( ! $pos_data_json ) {
				return $product;
			}

			if ( $this->is_myparcel_caller() ) {
				return $product;
			}

			$product = new WC_Product_Simple();
			$product->set_name( $item->get_name() );
			$sku = $item->get_meta( '_sku', true );
			if ( $sku ) {
				$this->set_synthetic_product_sku( $product, $sku );
			}

			// Misc products are synthetic and never persisted to DB, so we can
			// safely apply POS price context directly. Shape-tolerant read: the
			// storage may hold the historical JSON string or a native array
			// (after a typed sync push lands through wc/v3).
			$pos_data = \WCPOS\WooCommercePOS\Sync\Meta_Normalizer::decode_to_array( $pos_data_json );
			if ( \is_array( $pos_data ) ) {
				if ( isset( $pos_data['price'] ) ) {
					$product->set_price( $pos_data['price'] );
				}
				if ( isset( $pos_data['regular_price'] ) ) {
					$product->set_regular_price( $pos_data['regular_price'] );
				}
				if ( isset( $pos_data['tax_status'] ) ) {
					$product->set_tax_status( $pos_data['tax_status'] );
				}
				if ( ! empty( $pos_data['virtual'] ) ) {
					$product->set_virtual( true );
				}
				if ( ! empty( $pos_data['downloadable'] ) ) {
					$product->set_downloadable( true );
				}
				if ( ! empty( $pos_data['categories'] ) && is_array( $pos_data['categories'] ) ) {
					$category_ids = array_filter( array_map( 'intval', array_column( $pos_data['categories'], 'id' ) ) );
					$product->set_category_ids( $category_ids );
				}
				if ( $this->is_pos_discounted_item_on_sale( $item, $product ) && isset( $pos_data['price'] ) ) {
					$product->set_sale_price( $pos_data['price'] );
				}
			}

			return $product;
		}

		// For real products, only apply POS overrides when pos_data exists.
		if ( ! $product || empty( $pos_data_json ) ) {
			return $product;
		}

		$pos_data = \WCPOS\WooCommercePOS\Sync\Meta_Normalizer::decode_to_array( $pos_data_json );
		if ( ! \is_array( $pos_data ) ) {
			return $product;
		}

		// Use an isolated product instance for coupon-specific context.
		if ( $product->get_id() ) {
			$product = wc_get_product_object( $product->get_type(), $product->get_id() );
		}

		if ( isset( $pos_data['tax_status'] ) ) {
			$product->set_tax_status( $pos_data['tax_status'] );
		}

		return $product;
	}

	/**
	 * Provide coupon-validation products with POS context (sale state, tax status).
	 *
	 * This runs only inside WC_Discounts. We return per-line-item product objects
	 * so coupon rules (exclude_sale_items, tax-aware discount amounts) use POS data
	 * without mutating products used by stock update routines.
	 *
	 * @param array        $items     Discount items (stdClass objects).
	 * @param WC_Discounts $discounts Discounts context.
	 *
	 * @return array
	 */
	public function coupon_get_items_to_validate( array $items, WC_Discounts $discounts ): array {
		$object = $discounts->get_object();
		if ( ! $object instanceof WC_Order || ! wcpos_is_pos_order( $object ) ) {
			return $items;
		}

		foreach ( $items as $index => $discount_item ) {
			if ( ! isset( $discount_item->object ) || ! $discount_item->object instanceof WC_Order_Item_Product ) {
				continue;
			}

			$original_product = isset( $discount_item->product ) && $discount_item->product instanceof WC_Product
				? $discount_item->product
				: null;
			$coupon_product   = $this->build_coupon_product_context( $discount_item->object, $original_product );

			if ( $coupon_product instanceof WC_Product ) {
				$items[ $index ]->product = $coupon_product;
			}
		}

		return $items;
	}

	/**
	 * Build a product object used only for coupon validation/calculation.
	 *
	 * @param WC_Order_Item_Product $item    Order item.
	 * @param WC_Product|null       $product Current product object.
	 *
	 * @return WC_Product|null
	 */
	private function build_coupon_product_context( WC_Order_Item_Product $item, ?WC_Product $product = null ): ?WC_Product {
		$pos_data = $this->get_pos_item_data( $item );
		if ( null === $pos_data ) {
			return $product;
		}

		$is_temp_id = $product && isset( self::$temp_product_categories[ $product->get_id() ] );

		if ( $product && $product->get_id() && ! $is_temp_id ) {
			// Get a fresh product instance to apply POS overrides.
			$product = wc_get_product_object( $product->get_type(), $product->get_id() );
		} elseif ( 0 === $item->get_product_id() ) {
			$product = new WC_Product_Simple();
			$product->set_name( $item->get_name() );
			$sku = $item->get_meta( '_sku', true );
			if ( $sku ) {
				$this->set_synthetic_product_sku( $product, $sku );
			}
		}

		if ( ! $product ) {
			return null;
		}

		if ( isset( $pos_data['price'] ) ) {
			$product->set_price( $pos_data['price'] );
		}
		if ( isset( $pos_data['regular_price'] ) ) {
			$product->set_regular_price( $pos_data['regular_price'] );
		}
		if ( isset( $pos_data['tax_status'] ) ) {
			$product->set_tax_status( $pos_data['tax_status'] );
		}
		if ( ! empty( $pos_data['virtual'] ) ) {
			$product->set_virtual( true );
		}
		if ( ! empty( $pos_data['downloadable'] ) ) {
			$product->set_downloadable( true );
		}
		if ( ! empty( $pos_data['categories'] ) && is_array( $pos_data['categories'] ) ) {
			$category_ids = array_filter( array_map( 'intval', array_column( $pos_data['categories'], 'id' ) ) );
			$product->set_category_ids( $category_ids );

			// Assign a temporary non-zero ID and prime WP caches so that
			// WC's get_the_terms() (called via wc_get_product_cat_ids) finds
			// our categories. get_the_terms() requires get_post() to succeed
			// and checks the object term cache before querying the DB.
			if ( 0 === $product->get_id() && ! empty( $category_ids ) ) {
				if ( 0 === self::$temp_id_counter ) {
					// Use a random offset so concurrent requests don't collide
					// when a persistent object cache is active.
					self::$temp_id_counter = PHP_INT_MAX - wp_rand( 0, 999999 );
				}
				$temp_id = self::$temp_id_counter--;
				$product->set_id( $temp_id );
				self::$temp_product_categories[ $temp_id ] = $category_ids;

				// Prime post cache so get_post(temp_id) succeeds.
				$fake_post                = new \stdClass();
				$fake_post->ID            = $temp_id;
				$fake_post->post_type     = 'product';
				$fake_post->post_status   = 'publish';
				$fake_post->filter        = 'raw';
				$fake_post->post_parent   = 0;
				$fake_post->post_title    = '';
				$fake_post->post_content  = '';
				$fake_post->post_excerpt  = '';
				$fake_post->post_date     = '';
				$fake_post->post_date_gmt = '';
				wp_cache_set( $temp_id, $fake_post, 'posts' );

				// Prime term cache so get_object_term_cache() returns our IDs.
				// get_the_terms() checks this cache before querying the DB,
				// which is how validate_coupon_product_categories sees our categories.
				wp_cache_set( $temp_id, $category_ids, 'product_cat_relationships' );
			}
		}
		if ( $this->is_pos_discounted_item_on_sale( $item, $product ) && isset( $pos_data['price'] ) ) {
			$product->set_sale_price( $pos_data['price'] );
		}

		return $product;
	}

	/**
	 * Override coupon category validation for misc products.
	 *
	 * WooCommerce uses wc_get_product_cat_ids( $product->get_id() ) to check
	 * product_categories and excluded_product_categories coupon restrictions.
	 * Synthetic misc products use temporary non-zero IDs so WC's DB lookup
	 * doesn't short-circuit. This filter re-evaluates using per-item categories.
	 *
	 * @param bool       $valid   Whether the coupon is valid for the product.
	 * @param WC_Product $product Product being validated.
	 * @param WC_Coupon  $coupon  Coupon being applied.
	 * @param mixed      $values  Values (order item or cart item data).
	 *
	 * @return bool
	 */
	public function coupon_is_valid_for_product( bool $valid, $product, $coupon, $values ): bool {
		if ( ! $product instanceof WC_Product ) {
			return $valid;
		}

		// Only handle products with temp IDs assigned by build_coupon_product_context.
		$product_id = $product->get_id();
		if ( ! isset( self::$temp_product_categories[ $product_id ] ) ) {
			return $valid;
		}

		$product_cats = $product->get_category_ids();
		if ( empty( $product_cats ) ) {
			return $valid;
		}

		// Include parent categories for hierarchy matching (parity with wc_get_product_cat_ids).
		foreach ( $product_cats as $cat ) {
			$product_cats = array_merge( $product_cats, get_ancestors( $cat, 'product_cat' ) );
		}
		$product_cats = array_unique( $product_cats );

		// Re-evaluate product_categories restriction.
		$coupon_cats = $coupon->get_product_categories();
		if ( ! empty( $coupon_cats ) ) {
			$valid = $valid && count( array_intersect( $product_cats, $coupon_cats ) ) > 0;
		}

		// Re-evaluate excluded_product_categories restriction.
		$excluded_cats = $coupon->get_excluded_product_categories();
		if ( ! empty( $excluded_cats ) && count( array_intersect( $product_cats, $excluded_cats ) ) > 0 ) {
			$valid = false;
		}

		return $valid;
	}

	/**
	 * Remove temporary cache entries created by build_coupon_product_context().
	 *
	 * Hooked to woocommerce_order_after_calculate_totals (after all coupon
	 * validation is complete) so that persistent object cache backends
	 * (Redis/Memcached) don't accumulate stale entries across requests.
	 */
	public static function cleanup_temp_caches(): void {
		foreach ( array_keys( self::$temp_product_categories ) as $temp_id ) {
			wp_cache_delete( $temp_id, 'posts' );
			wp_cache_delete( $temp_id, 'product_cat_relationships' );
		}
		self::$temp_product_categories = array();
		self::$temp_id_counter         = 0;
	}

	/**
	 * Determine whether an order item should be treated as "on sale" in coupon checks.
	 *
	 * @param WC_Order_Item_Product $item    Order item.
	 * @param WC_Product|null       $product Product context (optional).
	 *
	 * @return bool
	 */
	private function is_pos_discounted_item_on_sale( WC_Order_Item_Product $item, ?WC_Product $product = null ): bool {
		$pos_data = $this->get_pos_item_data( $item );
		if ( null === $pos_data || ! isset( $pos_data['price'], $pos_data['regular_price'] ) ) {
			return false;
		}

		$is_on_sale = (float) $pos_data['price'] < (float) $pos_data['regular_price'];
		$product    = $product ? $product : $item->get_product();

		$filtered = apply_filters(
			'wcpos_item_is_on_sale',
			$is_on_sale,
			$product,
			$item,
			$pos_data
		);
		return (bool) apply_filters_deprecated( 'woocommerce_pos_item_is_on_sale', array( $filtered, $product, $item, $pos_data ), '2.0.0', 'wcpos_item_is_on_sale' );
	}

	/**
	 * Decode _woocommerce_pos_data from an order item.
	 *
	 * @param WC_Order_Item_Product $item Order item.
	 *
	 * @return array<string, mixed>|null
	 */
	private function get_pos_item_data( WC_Order_Item_Product $item ): ?array {
		$pos_data_json = $item->get_meta( '_woocommerce_pos_data', true );
		if ( empty( $pos_data_json ) ) {
			return null;
		}

		return \WCPOS\WooCommercePOS\Sync\Meta_Normalizer::decode_to_array( $pos_data_json );
	}

	/**
	 * Get tax location for this order.
	 *
	 * @param array             $args  Override the location.
	 * @param WC_Abstract_Order $order The order object.
	 *
	 * @return array
	 */
	public function get_tax_location( $args, WC_Abstract_Order $order ) {
		if ( ! wcpos_is_pos_order( $order ) ) {
			return $args;
		}

		$tax_based_on = $order->get_meta( '_woocommerce_pos_tax_based_on' );

		if ( $order instanceof WC_Order ) {
			// WooCommerce's own fallback: a till sale rarely carries a shipping address and often no
			// billing one, so an empty chosen address falls through to the next, ending at the store.
			if ( 'shipping' == $tax_based_on && ! $order->get_shipping_country() ) {
				$tax_based_on = 'billing';
			}
			if ( 'billing' == $tax_based_on && ! $order->get_billing_country() ) {
				$tax_based_on = 'base';
			}

			if ( 'billing' == $tax_based_on ) {
				$args['country']  = $order->get_billing_country();
				$args['state']    = $order->get_billing_state();
				$args['postcode'] = $order->get_billing_postcode();
				$args['city']     = $order->get_billing_city();
			} elseif ( 'shipping' == $tax_based_on ) {
				$args['country']  = $order->get_shipping_country();
				$args['state']    = $order->get_shipping_state();
				$args['postcode'] = $order->get_shipping_postcode();
				$args['city']     = $order->get_shipping_city();
			} else {
				$args['country']  = WC()->countries->get_base_country();
				$args['state']    = WC()->countries->get_base_state();
				$args['postcode'] = WC()->countries->get_base_postcode();
				$args['city']     = WC()->countries->get_base_city();
			}
		}

		return $args;
	}

	/**
	 * Respect a negative fee line's own tax_status and tax_class on POS-marked requests.
	 *
	 * WooCommerce routes negative fees through its discount tax path, disregarding the
	 * fee's tax_status and tax_class and allocating line-item tax rates proportionally
	 * instead. The v1 controller corrected this per-dispatch (issue #1403 row 2); this
	 * global, request-gated registration serves both the v1 routes and the v2 push's
	 * inner wc/v3 forward (which carries the X-WCPOS header) with one implementation.
	 * A negative fee carrying date_paid_gmt item meta is a 1.x partial payment and carries no tax.
	 * Static so V1\Orders_Controller can delegate without constructing the service.
	 *
	 * @param \WC_Order_Item_Fee $fee_item          The fee item.
	 * @param array              $calculate_tax_for The tax calculation location data.
	 *
	 * @return void
	 */
	public static function fee_after_calculate_taxes( $fee_item, $calculate_tax_for ): void {
		if ( $fee_item->get_total() >= 0 ) {
			return;
		}

		// Gate on the ORDER being a POS order (durable — survives wp-admin
		// Recalculate, bulk actions, and third-party recalculations), with the
		// POS request marker only as the supplement for the creation moment,
		// before the order is marked. A per-request-only gate silently flipped a
		// POS order's fee tax whenever a non-POS caller recalculated it.
		//
		// STOPGAP (2026-08-06 ruling): this preserves the existing POS fee-tax
		// semantics consistently, but the semantics themselves are slated for
		// replacement — negative fees are disowned by WooCommerce and the
		// override over-declares VAT on tax-inclusive stores. The plan of record
		// is migrating till discounts to virtual percent coupons; see
		// .claude/research/2026-08-06-wc-negative-fee-tax.md.
		// wcpos_is_pos_order() safely returns false for any non-order input.
		if ( ! wcpos_is_pos_order( $fee_item->get_order() ) && ! wcpos_request() ) {
			return;
		}

		// WCPOS 1.x Cash recorded a partial payment as a negative fee.
		if ( '' !== (string) $fee_item->get_meta( 'date_paid_gmt', true ) ) {
			$fee_item->set_tax_status( 'none' );
			$fee_item->set_taxes( array() );
			return;
		}

		if ( 'taxable' === $fee_item->get_tax_status() ) {
			// Use the fee's own tax_class if set, otherwise the default class.
			$tax_class                      = $fee_item->get_tax_class();
			$calculate_tax_for['tax_class'] = $tax_class ? $tax_class : '';

			$tax_rates      = WC_Tax::find_rates( $calculate_tax_for );
			$discount_taxes = WC_Tax::calc_tax( (float) $fee_item->get_total(), $tax_rates );

			$fee_item->set_taxes( array( 'total' => $discount_taxes ) );
		} else {
			// Clear taxes entirely when the fee's tax_status is 'none'.
			$fee_item->set_taxes( array() );
		}
	}

	/**
	 * Calculate taxes for an order item.
	 *
	 * @param WC_Order_Item|WC_Order_Item_Shipping $item Order item object.
	 *
	 * @return void
	 */
	public function order_item_after_calculate_taxes( $item ): void {
		$meta_data = $item->get_meta_data();

		foreach ( $meta_data as $meta ) {
			if ( '_woocommerce_pos_data' === $meta->key ) {
				$pos_data = \WCPOS\WooCommercePOS\Sync\Meta_Normalizer::decode_to_array( $meta->value );

				if ( null !== $pos_data ) {
					if ( isset( $pos_data['tax_status'] ) && 'none' == $pos_data['tax_status'] ) {
						$item->set_taxes( false );
					}
				} else {
					Logger::log( 'Unreadable _woocommerce_pos_data meta value on order item.' );
				}

				break;
			}
		}
	}

	/**
	 * Register the POS order statuses.
	 */
	private function register_order_status(): void {
		// Order status for open orders.
		register_post_status(
			'wc-pos-open',
			array(
				'label'                     => /* translators: POS order status label. */ _x( 'POS - Open', 'Order status', 'woocommerce-pos' ),
				'public'                    => true,
				'exclude_from_search'       => false,
				'show_in_admin_all_list'    => true,
				'show_in_admin_status_list' => true,
				// translators: %s is the number of orders with POS - Open status.
				'label_count'               => _n_noop(
					'POS - Open <span class="count">(%s)</span>',
					'POS - Open <span class="count">(%s)</span>',
					'woocommerce-pos'
				),
			)
		);

		// Order status for partial payment orders.
		register_post_status(
			'wc-pos-partial',
			array(
				'label'                     => _x( 'POS - Partial Payment', 'Order status', 'woocommerce-pos' ),
				'public'                    => true,
				'exclude_from_search'       => false,
				'show_in_admin_all_list'    => true,
				'show_in_admin_status_list' => true,
				// translators: %s is the number of orders with POS - Partial Payment status.
				'label_count'               => _n_noop(
					'POS - Partial Payment <span class="count">(%s)</span>',
					'POS - Partial Payment <span class="count">(%s)</span>',
					'woocommerce-pos'
				),
			)
		);
	}

	/**
	 * Set SKU on a synthetic product, bypassing WooCommerce's uniqueness check.
	 *
	 * Synthetic products (product_id=0) are never saved to the database, so
	 * SKU collisions with real products are irrelevant. Temporarily disabling
	 * object_read causes set_sku() to skip the wc_product_has_unique_sku() call.
	 *
	 * @param WC_Product_Simple $product Synthetic product instance.
	 * @param string            $sku     SKU value from order-item meta.
	 */
	private function set_synthetic_product_sku( WC_Product_Simple $product, string $sku ): void {
		$product->set_object_read( false );
		$product->set_sku( $sku );
		$product->set_object_read( true );
	}

	/**
	 * Whether MyParcel is asking for an order item's product.
	 *
	 * MyParcel's PDK caches products by id and treats the key "0" as "no key",
	 * so the ID-0 misc product fatals its order push. It handles `false`, and it
	 * exposes no filter around order lines, so MyParcel gets WooCommerce's own
	 * answer. Remove when the PDK fix ships (woocommerce-pos#2468).
	 *
	 * @return bool
	 */
	private function is_myparcel_caller(): bool {
		foreach ( debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS, self::MYPARCEL_CALLER_FRAMES ) as $frame ) {
			if ( isset( $frame['class'] ) && 0 === strpos( $frame['class'], 'MyParcelNL\\' ) ) {
				return true;
			}
		}

		return false;
	}
}
