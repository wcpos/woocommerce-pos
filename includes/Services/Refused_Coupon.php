<?php
/**
 * Records the discount a till applied offline with a coupon the store refuses on sync.
 *
 * @package WCPOS\WooCommercePOS\Services
 */

// phpcs:disable Squiz.Commenting, Generic.Commenting -- Request-scoped hook callbacks with concise docblocks.

namespace WCPOS\WooCommercePOS\Services;

use WCPOS\WooCommercePOS\Payments\Contract\Money;
use WCPOS\WooCommercePOS\Sync\Meta_Entry;
use WCPOS\WooCommercePOS\Sync\Pos_Uuid;

/**
 * Ruled 2026-12-11 ("Keep the discount, name it") and 2026-12-23 (record what the till applied, on a create too): a claimed
 * coupon WooCommerce refuses is stored as a manual discount naming it, the lines keep the till's totals, the coupon is never applied.
 */
final class Refused_Coupon {
	/** Coupon item meta naming the refused code and WooCommerce's reason; written only by the store. */
	public const META_KEY  = '_wcpos_refused_coupon';
	public const CLAIM_KEY = '_wcpos_taken_offline';

	private $route;
	private $posted;
	private $request = null;
	private $order   = null;
	private $records = array();

	/** Watch one wc/v3 order write; the caller must clear() in a finally block. */
	public function __construct( string $route, $coupon_lines ) {
		$this->route  = $route;
		$this->posted = is_array( $coupon_lines ) ? $coupon_lines : array();
		if ( array() !== array_filter( $this->posted, array( self::class, 'is_claim' ) ) ) {
			add_filter( 'woocommerce_rest_pre_insert_shop_order_object', array( $this, 'capture' ), 20, 2 );
		}
	}

	public static function is_claim( $line ): bool {
		$meta = is_array( $line ) && is_array( $line['meta_data'] ?? null ) ? $line['meta_data'] : array();
		return in_array( true, array_map( fn( $entry ) => self::CLAIM_KEY === Meta_Entry::key( $entry ) && rest_sanitize_boolean( Meta_Entry::value( $entry ) ), $meta ), true );
	}

	public function capture( $order, $request ) {
		if ( null === $this->request && $order instanceof \WC_Order && $request instanceof \WP_REST_Request && $request->get_route() === $this->route ) {
			$this->order   = $order;
			$this->request = $request;
			add_action( 'woocommerce_order_after_calculate_totals', array( $this, 'judge' ), 10, 2 );
		}
		return $order;
	}

	/** What makes a re-pushed claim an exact repeat of a recorded row: code, line uuid and discount; '' when not one. */
	public static function repeat_key( string $code, $uuid, $discount ): string {
		$minor = self::is_amount( $discount ) ? self::minor( $discount ) : null;
		return '' !== trim( $code ) && Pos_Uuid::is_uuid( $uuid ) && null !== $minor ? Quick_Discount::set_key( $code, null ) . '|' . $uuid . '|' . $minor : '';
	}

	/** Minor units, or null when the amount cannot be scaled without wrapping: Money::minor() past the integer range wraps, and a wrapped amount could match. */
	private static function minor( $amount ): ?int {
		return is_finite( (float) $amount ) && abs( (float) $amount ) * 10 ** wc_get_price_decimals() < PHP_INT_MAX ? Money::minor( $amount ) : null;
	}

	/** A plain non-negative decimal of bounded size, as the coupon setters store it: no sign, exponent or locale. */
	private static function is_amount( $value ): bool {
		return ( is_string( $value ) || is_int( $value ) || is_float( $value ) ) && (bool) preg_match( '/^(?:[0-9]{1,12}(?:\.[0-9]{0,8})?|\.[0-9]{1,8})$/D', (string) $value );
	}

	private static function uuid( $line ): string {
		return Pos_Uuid::read_valid_uuid_from_meta( is_array( $line ) && is_array( $line['meta_data'] ?? null ) ? $line['meta_data'] : array() );
	}

	/** First totals calculation: posted lines applied, coupons not yet; ask WooCommerce, as wc/v3 does next. */
	public function judge( $and_taxes, $order ): void {
		if ( $order !== $this->order ) {
			return;
		}
		remove_action( 'woocommerce_order_after_calculate_totals', array( $this, 'judge' ), 10 );
		// Refused claims only, on an order with no coupon: any other coupon's reduction is in the same lines, and the bound below could not tell it apart.
		if ( array() !== $order->get_coupons() ) {
			return;
		}
		$records = array();
		$uuids   = array_count_values( array_filter( array_map( array( self::class, 'uuid' ), $this->posted ) ) );
		foreach ( $this->posted as $line ) {
			$code  = is_array( $line ) && is_string( $line['code'] ?? null ) ? wc_strtolower( wc_format_coupon_code( wc_clean( $line['code'] ) ) ) : '';
			$valid = '' !== $code && self::is_claim( $line ) ? ( new \WC_Discounts( $order ) )->is_coupon_valid( new \WC_Coupon( $code ) ) : true;
			if ( ! is_wp_error( $valid ) || ! self::is_amount( $line['discount'] ?? null ) || (float) $line['discount'] <= 0 || ! self::is_amount( $line['discount_tax'] ?? '0' )
				|| 1 !== ( $uuids[ self::uuid( $line ) ] ?? 0 ) ) { // The row's identity: one uuid per claim, so a re-push finds it.
				return;
			}
			$records[] = array( $code, html_entity_decode( wp_strip_all_tags( $valid->get_error_message() ), ENT_QUOTES, 'UTF-8' ), $line );
		}
		if ( count( $records ) !== count( array_unique( array_column( $records, 0 ) ) ) ) {
			return;
		}
		// Bounds, not a replay: each line within its own price, and the claims carry exactly the lines' discount and its tax.
		$spread = 0.0;
		$taxed  = 0.0;
		$lines  = $order->get_items( 'line_item' );
		foreach ( $lines as $item ) {
			$spread += (float) $item->get_total() < 0 || (float) $item->get_total() > (float) $item->get_subtotal() ? INF : (float) $item->get_subtotal() - (float) $item->get_total();
			$taxed  += (float) $item->get_subtotal_tax() - (float) $item->get_total_tax();
		}
		$claimed = array_sum( array_map( fn( $record ) => (float) $record[2]['discount'], $records ) );
		$tax     = array_sum( array_map( fn( $record ) => (float) ( $record[2]['discount_tax'] ?? 0 ), $records ) );
		$minor = array_map( array( self::class, 'minor' ), array( $claimed, $spread, $tax, $taxed ) );
		if ( in_array( null, $minor, true ) || abs( $minor[0] - $minor[1] ) > max( 1, count( $lines ) ) || abs( $minor[2] - $minor[3] ) > max( 1, count( $lines ) ) ) {
			return;
		}
		$this->records = $records;
		$this->request->set_param( 'coupon_lines', null );
	}

	/** After the write, outside wc/v3's save hooks: store each refused claim as a named manual discount. */
	public function record( \WC_Order $order ): void {
		if ( array() === $this->records ) {
			return;
		}
		$taken = array_map( 'wc_strtolower', $order->get_coupon_codes() );
		$notes = array();
		foreach ( $this->records as list( $refused, $reason, $line ) ) {
			for ( $code = 'pos-discount', $n = 2; in_array( $code, $taken, true ) || wc_get_coupon_id_by_code( $code ); $n++ ) {
				$code = 'pos-discount-' . $n;
			}
			$taken[] = $code;
			$tax     = $line['discount_tax'] ?? 0;
			$amount  = $order->get_prices_include_tax() ? (float) $line['discount'] + (float) $tax : (float) $line['discount'];
			$item    = new \WC_Order_Item_Coupon();
			$item->set_props( array( 'code' => $code, 'discount' => $line['discount'], 'discount_tax' => $tax ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
			$item->add_meta_data( Quick_Discount::META_KEY, array( 'discount_type' => 'fixed_cart', 'amount' => wc_format_decimal( $amount ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
			$item->add_meta_data( self::META_KEY, array( 'code' => $refused, 'reason' => $reason ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
			$item->add_meta_data( Pos_Uuid::META_KEY, self::uuid( $line ) );
			$order->add_item( $item );
			/* translators: 1: refused coupon code, 2: WooCommerce's reason, 3: discount amount, 4: currency. */
			$notes[] = sprintf( __( 'WCPOS: the store refused coupon "%1$s" (%2$s); the till\'s discount of %3$s %4$s, taken offline, is recorded as a manual discount.', 'woocommerce-pos' ), $refused, $reason, Money::normalize( $line['discount'] ), $order->get_currency() );
		}
		$order->save();
		foreach ( $notes as $note ) { // Only once the rows are saved: a note must never claim a row that is not there.
			$order->add_order_note( $note );
		}
	}

	/** Each recorded row's name and uuid by its code, read before a write that may re-create it. */
	public static function names( \WC_Abstract_Order $order ): array {
		$names = array();
		foreach ( $order->get_coupons() as $item ) {
			$name = $item->get_meta( self::META_KEY, true );
			$uuid = $item->get_meta( Pos_Uuid::META_KEY, true );
			if ( is_array( $name ) && Pos_Uuid::is_uuid( $uuid ) ) {
				$names[ wc_strtolower( $item->get_code() ) ] = array( $name, $uuid );
			}
		}
		return $names;
	}

	/**
	 * After a write that re-applied the coupon set (wc/v3 removes every coupon item and adds new ones by code, without their meta):
	 * a recorded row's stored name and uuid go back on the manual discount re-created under its code from the one line posted with its
	 * uuid. A removed row is not re-created, a new discount under its code carries another uuid, a uuid posted on two lines names
	 * neither (as keep_posted_coupon_uuids() decides), a store coupon that took the code is not a manual discount, and a posted name
	 * is never read.
	 */
	public static function keep_names( \WC_Abstract_Order $order, array $names, $posted ): void {
		$uuids = array();
		foreach ( is_array( $posted ) ? $posted : array() as $line ) {
			if ( is_array( $line ) && is_string( $line['code'] ?? null ) ) {
				$uuids[ wc_strtolower( wc_format_coupon_code( $line['code'] ) ) ] = self::uuid( $line );
			}
		}
		$posted_count = array_count_values( array_filter( $uuids ) );
		foreach ( $order->get_coupons() as $item ) {
			$code = wc_strtolower( $item->get_code() );
			if ( isset( $names[ $code ], $uuids[ $code ] ) && $uuids[ $code ] === $names[ $code ][1] && 1 === $posted_count[ $uuids[ $code ] ]
				&& null !== Quick_Discount::intent_from_item( $item ) && '' === $item->get_meta( self::META_KEY, true ) ) {
				$item->update_meta_data( self::META_KEY, $names[ $code ][0] );
				$item->update_meta_data( Pos_Uuid::META_KEY, $names[ $code ][1] );
				$item->save();
			}
		}
	}

	public function clear(): void {
		remove_filter( 'woocommerce_rest_pre_insert_shop_order_object', array( $this, 'capture' ), 20 );
		remove_action( 'woocommerce_order_after_calculate_totals', array( $this, 'judge' ), 10 );
	}
}
