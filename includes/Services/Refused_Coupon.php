<?php
/**
 * A coupon the till honoured with cash taken offline, refused by the store.
 *
 * @package WCPOS\WooCommercePOS\Services
 */

namespace WCPOS\WooCommercePOS\Services;

use WCPOS\WooCommercePOS\Sync\Meta_Entry;

/**
 * Owner ruling 2026-12-11: "Keep the discount, name it." On UPDATE, a claimed coupon line the store
 * refuses (judged on the stored order, before wc/v3 writes) becomes a quick discount whose item names
 * the refused code. A valid or scoped coupon, a claim on create and an unclaimed line are untouched.
 */
final class Refused_Coupon {
	/** Coupon-line meta the till sets on a coupon it took cash for offline. wc/v3 never stores it. */
	public const CLAIM_KEY = '_wcpos_taken_offline';

	/** Item meta on the quick discount that replaced a refused coupon: { code, reason }. */
	public const META_KEY = '_wcpos_refused_coupon';

	/** The code prefix of a quick discount minted for a refused coupon. */
	private const CODE = 'pos-discount';

	/**
	 * Rewrite each claimed, refused coupon line of an UPDATE into a named quick discount.
	 *
	 * @param \WC_Order $order   The order as read under the order lock.
	 * @param array     $payload Update payload about to be forwarded.
	 * @return array The payload, unchanged unless a claimed line was refused.
	 */
	public static function convert_claims( \WC_Order $order, array $payload ): array {
		$lines = isset( $payload['coupon_lines'] ) && is_array( $payload['coupon_lines'] ) ? $payload['coupon_lines'] : array();
		if ( array() === array_filter( $lines, array( self::class, 'is_claimed' ) ) ) {
			return $payload;
		}
		$stored = array();
		$named  = array();
		foreach ( $order->get_coupons() as $item ) {
			$stored[ Quick_Discount::normalize_code( $item->get_code() ) ] = true;
			$refused = $item->get_meta( self::META_KEY, true );
			if ( is_array( $refused ) && is_string( $refused['code'] ?? null ) ) {
				$named[ Quick_Discount::normalize_code( $refused['code'] ) ] = $item->get_code();
			}
		}
		$taken = $stored;
		foreach ( $lines as $line ) {
			if ( is_array( $line ) && is_string( $line['code'] ?? null ) ) {
				$taken[ Quick_Discount::normalize_code( $line['code'] ) ] = true;
			}
		}
		$discounts = null;
		foreach ( $lines as $i => $line ) {
			$code = self::is_claimed( $line ) && is_string( $line['code'] ?? null ) ? Quick_Discount::normalize_code( $line['code'] ) : '';
			// A code already on the order is not re-validated by wc/v3: it stays the real coupon.
			if ( '' === $code || isset( $stored[ $code ] ) || null !== Quick_Discount::intent_from_line( $line ) ) {
				continue;
			}
			$discounts = $discounts ?? new \WC_Discounts( $order );
			$coupon    = new \WC_Coupon( $code );
			$valid     = $discounts->is_coupon_valid( $coupon );
			// The till's amount, gross on a tax-inclusive store as a fixed_cart amount is there.
			$amount = (float) ( $line['discount'] ?? 0 ) + ( $order->get_prices_include_tax() ? (float) ( $line['discount_tax'] ?? 0 ) : 0 );
			if ( ! is_wp_error( $valid ) || $amount <= 0 || ! self::spreads_uniformly( $coupon ) ) {
				continue;
			}
			// A percent replays at the store's percent only if it reproduces the till's discount; WooCommerce
			// rounds each line's discount, so allow a cent a line. Further off, the percent changed since sync.
			$percent = 'percent' === $coupon->get_discount_type();
			$drift   = abs( (float) $coupon->get_amount() * (float) $order->get_subtotal() / 100 - (float) ( $line['discount'] ?? 0 ) );
			if ( $percent && $drift > count( $order->get_items() ) * pow( 10, -wc_get_price_decimals() ) ) {
				continue;
			}
			$minted = $named[ $code ] ?? self::mint( $taken );
			$taken[ Quick_Discount::normalize_code( $minted ) ] = true;
			$payload['coupon_lines'][ $i ] = array(
				'code'      => $minted,
				'meta_data' => array(
					array(
						'key'   => Quick_Discount::META_KEY,
						'value' => array(
							'discount_type' => $percent ? 'percent' : 'fixed_cart',
							'amount'        => $percent ? wc_format_decimal( $coupon->get_amount() ) : wc_format_decimal( $amount, wc_get_price_decimals() ),
						),
					),
					array(
						'key'   => self::META_KEY,
						'value' => array(
							'code'   => $code,
							'reason' => wp_strip_all_tags( html_entity_decode( $valid->get_error_message(), ENT_QUOTES ) ),
						),
					),
				),
			);
		}
		return $payload;
	}

	/**
	 * Whether a posted coupon line carries the till's offline-cash claim.
	 *
	 * @param mixed $line A posted coupon line.
	 */
	private static function is_claimed( $line ): bool {
		foreach ( is_array( $line ) && is_array( $line['meta_data'] ?? null ) ? $line['meta_data'] : array() as $entry ) {
			$value = Meta_Entry::value( $entry );
			if ( self::CLAIM_KEY === Meta_Entry::key( $entry ) && is_scalar( $value ) && wc_string_to_bool( $value ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether the replay spreads over lines as the coupon did. A scoped coupon (products, categories, sale
	 * items, an item limit) or another type would move discount, so tax, between lines: it still 400s.
	 *
	 * @param \WC_Coupon $coupon The refused coupon (a deleted one reads as unscoped fixed_cart).
	 */
	private static function spreads_uniformly( \WC_Coupon $coupon ): bool {
		$scope = array( $coupon->get_product_ids(), $coupon->get_excluded_product_ids(), $coupon->get_product_categories(), $coupon->get_excluded_product_categories() );
		return in_array( $coupon->get_discount_type(), array( 'percent', 'fixed_cart' ), true ) && array() === array_filter( $scope )
			&& ! $coupon->get_exclude_sale_items() && ! $coupon->get_limit_usage_to_x_items();
	}

	/**
	 * The first free `pos-discount[-n]`: on neither the order, the push, nor a store coupon.
	 *
	 * @param array $taken Normalized codes in use.
	 */
	private static function mint( array $taken ): string {
		for ( $n = 1; ; ++$n ) {
			$code = 1 === $n ? self::CODE : self::CODE . '-' . $n;
			if ( ! isset( $taken[ $code ] ) && ! wc_get_coupon_id_by_code( $code ) ) {
				return $code;
			}
		}
	}
}
