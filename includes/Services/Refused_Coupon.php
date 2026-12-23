<?php
/**
 * A coupon the till honoured with cash taken offline, refused by the store.
 *
 * @package WCPOS\WooCommercePOS\Services
 */

namespace WCPOS\WooCommercePOS\Services;

use WCPOS\WooCommercePOS\Sync\Meta_Entry;
use WCPOS\WooCommercePOS\Sync\Meta_Normalizer;
use WCPOS\WooCommercePOS\Sync\Order_Write_Payload;
use WCPOS\WooCommercePOS\Sync\Pos_Uuid;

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
		$payload = self::keep_names( $order, $payload );

		$lines  = isset( $payload['coupon_lines'] ) && is_array( $payload['coupon_lines'] ) ? $payload['coupon_lines'] : array();
		$stored = array();
		$named  = array();
		// A named discount the push deletes lends a new claim nothing: that claim is judged afresh.
		$deleted = array_map( 'intval', array_column( array_filter( $lines, array( Order_Write_Payload::class, 'is_coupon_deletion_marker' ) ), 'id' ) );
		foreach ( $order->get_coupons() as $item ) {
			$code            = Quick_Discount::normalize_code( $item->get_code() );
			$stored[ $code ] = true;
			$refused         = $item->get_meta( self::META_KEY, true );
			$intent          = Quick_Discount::intent_from_item( $item );
			if ( is_array( $refused ) && is_string( $refused['code'] ?? null ) && null !== $intent && ! in_array( $item->get_id(), $deleted, true ) ) {
				$named[ Quick_Discount::normalize_code( $refused['code'] ) ] = array( $item->get_code(), $intent, $refused );
			}
		}
		$taken   = $stored;
		$coupons = 0;
		foreach ( $lines as $line ) {
			if ( is_array( $line ) && is_string( $line['code'] ?? null ) ) {
				$taken[ Quick_Discount::normalize_code( $line['code'] ) ] = true;
				++$coupons;
			}
		}
		// The till's lines, as wc/v3 will judge the coupon on them; a deletion marker (product_id null) is removed.
		$posted = array_filter(
			is_array( $payload['line_items'] ?? null ) ? $payload['line_items'] : array(),
			static function ( $line ) {
				return is_array( $line ) && is_numeric( $line['subtotal'] ?? null ) && ! ( array_key_exists( 'product_id', $line ) && null === $line['product_id'] );
			}
		);
		// A line kept by id without its subtotal (not a deletion marker) is priced from storage: the basket cannot be judged.
		$unpriced = array_filter(
			is_array( $payload['line_items'] ?? null ) ? $payload['line_items'] : array(),
			static function ( $line ) {
				return is_array( $line ) && ! is_numeric( $line['subtotal'] ?? null ) && ! ( array_key_exists( 'product_id', $line ) && null === $line['product_id'] );
			}
		);
		$subtotal  = $posted ? array_sum( array_map( 'floatval', array_column( $posted, 'subtotal' ) ) ) : (float) $order->get_subtotal();
		$discounts = null;
		// Spend limits judge the till's lines as wc/v3 will after the write, gross on a tax-inclusive store: there only if each line carries its subtotal_tax, else wc/v3 judges spend.
		$taxes = array_filter( array_column( $posted, 'subtotal_tax' ), 'is_numeric' );
		$spend = $order->get_prices_include_tax() ? ( count( $taxes ) === count( $posted ) ? $subtotal + array_sum( array_map( 'floatval', $taxes ) ) : null ) : $subtotal;
		$below = static function ( $below, $coupon ) use ( $posted, $spend ) {
			return $posted ? null !== $spend && $coupon->get_minimum_amount() > $spend : $below;
		};
		$above = static function ( $above, $coupon ) use ( $posted, $spend ) {
			return $posted ? null !== $spend && $coupon->get_maximum_amount() < $spend : $above;
		};
		foreach ( $lines as $i => $line ) {
			$code = is_array( $line ) && is_string( $line['code'] ?? null ) ? Quick_Discount::normalize_code( $line['code'] ) : '';
			// A code already on the order is not re-validated by wc/v3: it stays the real coupon.
			if ( '' === $code || ! self::is_claimed( $line ) || isset( $stored[ $code ] ) || null !== Quick_Discount::intent_from_line( $line ) ) {
				continue;
			}
			// A claim converted before maps to its stored discount, whatever the coupon has become since.
			if ( isset( $named[ $code ] ) ) {
				$payload['coupon_lines'][ $i ] = self::named_line( $line, ...$named[ $code ] );
				continue;
			}
			if ( $unpriced ) {
				continue;
			}
			$discounts = $discounts ?? new \WC_Discounts( $order );
			$coupon    = new \WC_Coupon( $code );
			add_filter( 'woocommerce_coupon_validate_minimum_amount', $below, PHP_INT_MAX, 2 );
			add_filter( 'woocommerce_coupon_validate_maximum_amount', $above, PHP_INT_MAX, 2 );
			$valid = $discounts->is_coupon_valid( $coupon );
			remove_filter( 'woocommerce_coupon_validate_minimum_amount', $below, PHP_INT_MAX );
			remove_filter( 'woocommerce_coupon_validate_maximum_amount', $above, PHP_INT_MAX );
			// The till's amount, gross on a tax-inclusive store as a fixed_cart amount is there.
			$amount = (float) ( $line['discount'] ?? 0 ) + ( $order->get_prices_include_tax() ? (float) ( $line['discount_tax'] ?? 0 ) : 0 );
			if ( ! is_wp_error( $valid ) || $amount <= 0 || ! self::spreads_uniformly( $coupon ) ) {
				continue;
			}
			// A percent replays at the store's percent only if it reproduces the till's discount on the pushed
			// lines; WooCommerce rounds each line's discount, so allow a cent a line.
			$percent = 'percent' === $coupon->get_discount_type();
			$cent    = pow( 10, -wc_get_price_decimals() );
			$drift   = abs( (float) $coupon->get_amount() * $subtotal / 100 - (float) ( $line['discount'] ?? 0 ) );
			if ( $percent && $drift > count( $posted ? $posted : $order->get_items() ) * $cent ) {
				continue;
			}
			// On lines taxed differently, where the discount sits moves the tax: only a percent that matches the
			// till line by line, as the order's one coupon, converts. A deleted coupon reads as fixed_cart.
			if ( ! self::taxed_alike( $order, $posted, is_array( $payload['line_items'] ?? null ) ? $payload['line_items'] : array() ) && ! ( $percent && 1 === $coupons && self::matches_by_line( $posted, (float) $coupon->get_amount(), $cent ) ) ) {
				continue;
			}
			$minted           = self::mint( $taken );
			$taken[ $minted ] = true;
			// One refused code converts once a push: a second claim of it reaches wc/v3 as the coupon.
			$stored[ $code ] = true;
			$intent           = array(
				'discount_type' => $percent ? 'percent' : 'fixed_cart',
				'amount'        => $percent ? wc_format_decimal( $coupon->get_amount() ) : wc_format_decimal( $amount, wc_get_price_decimals() ),
			);
			$refusal          = array(
				'code'   => $code,
				'reason' => wp_strip_all_tags( html_entity_decode( $valid->get_error_message(), ENT_QUOTES ) ),
			);
			$payload['coupon_lines'][ $i ] = self::named_line( $line, $minted, $intent, $refusal );
		}
		return $payload;
	}

	/**
	 * Only the store names a refused coupon: a posted name is dropped, a line naming a stored named discount gets its stored one.
	 *
	 * @param \WC_Abstract_Order $order   The stored order.
	 * @param array              $payload Update payload about to be forwarded.
	 */
	public static function keep_names( \WC_Abstract_Order $order, array $payload ): array {
		$kept = array();
		foreach ( $order->get_coupons() as $item ) {
			$refused = $item->get_meta( self::META_KEY, true );
			if ( is_array( $refused ) && is_string( $refused['code'] ?? null ) && null !== Quick_Discount::intent_from_item( $item ) ) {
				$kept[ Quick_Discount::normalize_code( $item->get_code() ) ] = $refused;
			}
		}
		foreach ( is_array( $payload['coupon_lines'] ?? null ) ? $payload['coupon_lines'] : array() as $i => $line ) {
			$code = is_array( $line ) && is_string( $line['code'] ?? null ) ? Quick_Discount::normalize_code( $line['code'] ) : '';
			if ( '' === $code || ! is_array( $line['meta_data'] ?? array() ) || ! ( isset( $line['meta_data'] ) || isset( $kept[ $code ] ) ) ) {
				continue;
			}
			$meta = array_filter(
				$line['meta_data'] ?? array(),
				static function ( $entry ) {
					return self::META_KEY !== Meta_Entry::key( $entry );
				}
			);
			if ( isset( $kept[ $code ] ) ) {
				$meta[] = array(
					'key'   => self::META_KEY,
					'value' => $kept[ $code ],
				);
			}
			$payload['coupon_lines'][ $i ]['meta_data'] = array_values( $meta );
		}
		return $payload;
	}

	/**
	 * The quick-discount line that replaces a claimed line, keeping the till's POS uuid for pairing.
	 *
	 * @param array  $line    The claimed line as posted.
	 * @param string $code    The quick discount's code.
	 * @param array  $intent  Its quick-discount intent.
	 * @param array  $refused The refused code and reason.
	 */
	private static function named_line( array $line, string $code, array $intent, array $refused ): array {
		$meta = array(
			array(
				'key'   => Quick_Discount::META_KEY,
				'value' => $intent,
			),
			array(
				'key'   => self::META_KEY,
				'value' => $refused,
			),
		);
		$uuid = Pos_Uuid::read_valid_uuid_from_meta( is_array( $line['meta_data'] ?? null ) ? $line['meta_data'] : array() );
		if ( '' !== $uuid ) {
			$meta[] = array(
				'key'   => Pos_Uuid::META_KEY,
				'value' => $uuid,
			);
		}
		return array(
			'code'      => $code,
			'meta_data' => $meta,
		);
	}

	/**
	 * Whether each pushed line's discount (subtotal less total) is the percent of its subtotal, to a cent.
	 *
	 * @param array $posted  The till's lines that carry a subtotal.
	 * @param float $percent The store's percent.
	 * @param float $cent    The smallest price unit.
	 */
	private static function matches_by_line( array $posted, float $percent, float $cent ): bool {
		foreach ( $posted as $line ) {
			$subtotal = (float) $line['subtotal'];
			if ( ! is_numeric( $line['total'] ?? null ) || abs( $subtotal - (float) $line['total'] - $percent * $subtotal / 100 ) > $cent ) {
				return false;
			}
		}
		return true;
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
	 * Whether every line left after the write has one tax status and class (or tax is off), so any split of
	 * one amount over the lines records the same tax. A posted line's own tax_class and POS tax_status come
	 * first, as wc/v3 and Orders apply them; a stored item's status already carries its POS override, which
	 * an update by id keeps. A stored item the push deletes (product_id null) is not counted.
	 *
	 * @param \WC_Order $order  The stored order.
	 * @param array     $posted The till's lines that carry a subtotal.
	 * @param array     $lines  Every pushed line item, deletion markers included.
	 */
	private static function taxed_alike( \WC_Order $order, array $posted, array $lines ): bool {
		$kinds   = array();
		$deleted = array();
		foreach ( $lines as $line ) {
			if ( is_array( $line ) && array_key_exists( 'product_id', $line ) && null === $line['product_id'] ) {
				$deleted[] = (int) ( $line['id'] ?? 0 );
			}
		}
		foreach ( $order->get_items() as $item ) {
			if ( ! in_array( $item->get_id(), $deleted, true ) ) {
				$kinds[ $item->get_tax_status() . '|' . $item->get_tax_class() ] = true;
			}
		}
		foreach ( $posted as $line ) {
			$product = wc_get_product( (int) ( empty( $line['variation_id'] ) ? ( $line['product_id'] ?? 0 ) : $line['variation_id'] ) );
			$status  = $product ? $product->get_tax_status() : 'taxable';
			foreach ( is_array( $line['meta_data'] ?? null ) ? $line['meta_data'] : array() as $entry ) {
				$pos    = '_woocommerce_pos_data' === Meta_Entry::key( $entry ) ? Meta_Normalizer::decode_to_array( Meta_Entry::value( $entry ) ) : null;
				$status = is_string( $pos['tax_status'] ?? null ) ? $pos['tax_status'] : $status;
			}
			$class                         = is_string( $line['tax_class'] ?? null ) ? $line['tax_class'] : ( $product ? $product->get_tax_class() : '' );
			$kinds[ $status . '|' . $class ] = true;
		}
		return ! wc_tax_enabled() || count( $kinds ) < 2;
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
