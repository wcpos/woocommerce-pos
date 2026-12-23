<?php
/**
 * Void, refund, reopen and order-status permissions on the v2 write paths.
 *
 * @package WCPOS\WooCommercePOS\Services
 */

namespace WCPOS\WooCommercePOS\Services;

use WCPOS\WooCommercePOS\Payments\Contract\Sale_State;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Judges a v2 order push, a push delete and a refund allocation against the void, refund, reopen
 * and order-status capabilities (roadmap#626). Each refusal is an outright 403: the mutation or
 * command is rejected and nothing is written, noted or logged.
 *
 * A push falls under exactly one case, decided in this order (the first match wins):
 * 1. A delete: an empty cart is exempt; anything else is a void.
 * 2. No status, or the stored status again: no change, exempt.
 * 3. `cancelled`: an empty cart is exempt; anything else is a void.
 * 4. A locked sale moved to another open status ({@see Sale_State::reopens()}): a reopen.
 * 5. `pos-open` on an unlocked sale or on create: the till flow, exempt.
 * 6. Anything else (`pending`, `on-hold`): an order-status change.
 *
 * A void of a sale that holds money or stored value gives money back, so it needs the refund capability too,
 * checked after the void capability.
 */
final class Sale_Action_Guard {
	/** Capability that lets a POS user void (cancel or delete) a sale. */
	public const VOID = 'void_woocommerce_pos_sales';

	/** Capability that lets a POS user refund a sale. */
	public const REFUND = 'refund_woocommerce_pos_sales';

	/** Capability that lets a POS user reopen a completed sale. */
	public const REOPEN = 'reopen_woocommerce_pos_sales';

	/** Capability that lets a POS user change an order's status by hand. */
	public const ORDER_STATUS = 'edit_woocommerce_pos_order_status';

	/** The till's open cart status: entering it from an unlocked sale is the ordinary till flow. */
	private const TILL_STATUS = 'pos-open';

	/** The status a void moves a sale to. */
	private const VOID_STATUS = 'cancelled';

	/** The item types that make a sale more than an empty cart. */
	private const SALE_ITEM_TYPES = array( 'line_item', 'fee', 'shipping' );

	/** The forward keys that carry those items. */
	private const SALE_LINE_KEYS = array( 'line_items', 'fee_lines', 'shipping_lines' );

	/**
	 * Refuse a refund the current user may not make: 403 `wcpos_refund_not_permitted`, or null.
	 * Pro's refund routes call this before they create or allocate a refund.
	 * The order is in the signature so a per-store scope (#631) can join without a change in Pro.
	 *
	 * @param \WC_Order $order The order the refund is for.
	 * @return \WP_Error|null The refusal, or null when the refund is allowed.
	 */
	public static function refund_refusal( \WC_Order $order ): ?\WP_Error {
		unset( $order ); // Unused until the per-store scope (#631) joins; kept so Pro's call does not change then.

		return current_user_can( self::REFUND ) ? null : self::refusal( self::REFUND );
	}

	/**
	 * The status/void judgement for a push update or create. Null = allowed.
	 *
	 * @internal Called only by Order_Writer, on the order read under the write lock.
	 *
	 * @param \WC_Order|null  $stored  The order as stored before this push; null on create.
	 * @param Sale_State|null $state   Its sale state from the same read; null on create.
	 * @param array           $forward The shaped forward payload (status without the `wc-` prefix).
	 * @return \WP_Error|null The refusal, or null when the push is allowed.
	 */
	public static function judge_push( ?\WC_Order $stored, ?Sale_State $state, array $forward ): ?\WP_Error {
		$target = isset( $forward['status'] ) && is_scalar( $forward['status'] ) ? (string) $forward['status'] : '';
		if ( '' === $target || ( $stored && $target === (string) $stored->get_status() ) ) {
			return null;
		}
		if ( self::VOID_STATUS === $target ) {
			return self::is_empty_cart( $stored, $state, $forward ) ? null : self::void_refusal( $stored, $state );
		}
		if ( $state && $state->reopens( $target ) ) {
			return current_user_can( self::REOPEN ) ? null : self::refusal( self::REOPEN );
		}
		if ( self::TILL_STATUS === $target ) {
			return null;
		}

		return current_user_can( self::ORDER_STATUS ) ? null : self::refusal( self::ORDER_STATUS );
	}

	/**
	 * The void judgement for a push delete (trash or force). Null = allowed.
	 * When WooCommerce refuses a delete, the app's void (`isCannotDelete` in `packages/query/src/mutations/void-order.ts`) turns the raw `woocommerce_rest_cannot_delete` into a cancel push, so a missing delete capability never gets a `*_not_permitted` code here.
	 *
	 * @internal Called only by Order_Writer, on the order read under the delete lock.
	 *
	 * @param \WC_Order  $stored The order about to be deleted.
	 * @param Sale_State $state  Its sale state from the same read.
	 * @return \WP_Error|null The refusal, or null when the delete is allowed.
	 */
	public static function judge_delete( \WC_Order $stored, Sale_State $state ): ?\WP_Error {
		return self::is_empty_cart( $stored, $state, null ) ? null : self::void_refusal( $stored, $state );
	}

	/**
	 * A void needs the void capability, and the refund capability as well when the stored sale
	 * holds money ({@see Sale_State::holds_money()}), checked in that order. A non-zero stored-value
	 * line counts as money held. A sale whose only payment facts are failed or voided rows, or
	 * cancelled attempts, needs the void capability alone.
	 *
	 * @param \WC_Order|null  $stored The stored order; null on create.
	 * @param Sale_State|null $state  Its sale state; null on create.
	 */
	private static function void_refusal( ?\WC_Order $stored, ?Sale_State $state ): ?\WP_Error {
		if ( ! current_user_can( self::VOID ) ) {
			return self::refusal( self::VOID );
		}
		if ( $stored && $state && ( $state->holds_money() || self::holds_stored_value( $stored ) ) ) {
			return self::refund_refusal( $stored );
		}

		return null;
	}

	/**
	 * An empty cart: no stored sale, or an open stored sale with no money and no line, fee or
	 * shipping item; and, for a push, no line, fee or shipping line in the forward. Removing or
	 * cancelling one is not a void. A sale with stored value still holds money.
	 *
	 * @param \WC_Order|null  $stored  The stored order; null on create.
	 * @param Sale_State|null $state   Its sale state; null on create.
	 * @param array|null      $forward The shaped forward payload; null for a delete.
	 */
	private static function is_empty_cart( ?\WC_Order $stored, ?Sale_State $state, ?array $forward ): bool {
		if ( $stored ) {
			if ( ! $state || ! $state->open() || $state->has_money() || array() !== $stored->get_items( self::SALE_ITEM_TYPES ) || self::holds_stored_value( $stored ) ) {
				return false;
			}
		}
		foreach ( null === $forward ? array() : self::SALE_LINE_KEYS as $key ) {
			if ( ! empty( $forward[ $key ] ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Read Pro's read-only `stored_value` REST field on `shop_order` for gift card and store
	 * credit lines from each plugin's own records. A non-zero line is money a void gives back.
	 * Returns false when no plugin registers the field.
	 *
	 * @param \WC_Order $order The stored order.
	 */
	private static function holds_stored_value( \WC_Order $order ): bool {
		$get_callback = $GLOBALS['wp_rest_additional_fields']['shop_order']['stored_value']['get_callback'] ?? null;
		if ( ! is_callable( $get_callback ) ) {
			return false;
		}

		$lines = call_user_func( $get_callback, array( 'id' => $order->get_id() ), 'stored_value', new \WP_REST_Request(), 'shop_order' );
		if ( ! is_array( $lines ) ) {
			return false;
		}
		foreach ( $lines as $line ) {
			if ( is_array( $line ) && is_numeric( $line['amount'] ?? null ) && 0.0 !== (float) $line['amount'] ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The 403 for a missing capability.
	 *
	 * @param string $capability One of this class's capability constants.
	 */
	private static function refusal( string $capability ): \WP_Error {
		switch ( $capability ) {
			case self::VOID:
				$code    = 'wcpos_void_not_permitted';
				$message = __( 'You are not allowed to void sales.', 'woocommerce-pos' );
				break;
			case self::REFUND:
				$code    = 'wcpos_refund_not_permitted';
				$message = __( 'You are not allowed to refund sales.', 'woocommerce-pos' );
				break;
			case self::REOPEN:
				$code    = 'wcpos_reopen_not_permitted';
				$message = __( 'You are not allowed to reopen or edit a completed sale.', 'woocommerce-pos' );
				break;
			default:
				$code    = 'wcpos_order_status_not_permitted';
				$message = __( "You are not allowed to change an order's status.", 'woocommerce-pos' );
		}

		return new \WP_Error( $code, $message, array( 'status' => 403 ) );
	}
}
