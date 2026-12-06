<?php
/**
 * Selling permissions on a pushed sale.
 *
 * @package WCPOS\WooCommercePOS\Services
 */

namespace WCPOS\WooCommercePOS\Services;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Judges the coupon lines of a v2 order push against the discount and coupon permissions
 * (roadmap#625, spec §6). On an open sale an unpermitted change is dropped and the rest of the
 * push stands; on a sale that already carries a payment it is kept as pushed and reported.
 */
final class Selling_Guard {
	/** Capability that lets a POS user give a quick discount. */
	public const DISCOUNTS = 'apply_woocommerce_pos_discounts';

	/** Capability that lets a POS user apply a store coupon. */
	public const COUPONS = 'apply_woocommerce_pos_coupons';

	/**
	 * Judge the requested coupon lines against the stored ones.
	 *
	 * @param \WC_Order|null $stored  The order as stored before this push; null on create.
	 * @param array          $forward The shaped forward payload.
	 * @param bool           $paid    Whether the stored sale carries a payment.
	 * @return array{forward: array, refused: list<array{permission: string, code: string, message: string, kept: bool}>}
	 */
	public static function judge_coupons( ?\WC_Order $stored, array $forward, bool $paid ): array {
		if ( ! isset( $forward['coupon_lines'] ) || ! is_array( $forward['coupon_lines'] ) ) {
			return array(
				'forward' => $forward,
				'refused' => array(),
			);
		}

		// Stored set keys, stored codes, and each stored quick discount's code and intent by code.
		$stored_keys  = array();
		$stored_codes = array();
		$stored_quick = array();
		foreach ( $stored ? $stored->get_coupons() : array() as $item ) {
			$intent   = Quick_Discount::intent_from_item( $item );
			$code_key = Quick_Discount::set_key( $item->get_code(), null );

			$stored_keys[]             = Quick_Discount::set_key( $item->get_code(), $intent );
			$stored_codes[ $code_key ] = true;
			if ( null !== $intent ) {
				$stored_quick[ $code_key ] = array( $item->get_code(), $intent );
			}
		}

		$refused = array();
		foreach ( $forward['coupon_lines'] as $i => $line ) {
			$code   = is_array( $line ) ? ( $line['code'] ?? null ) : null;
			$intent = is_array( $line ) ? Quick_Discount::intent_from_line( $line ) : null;
			if ( ! is_string( $code ) || '' === trim( $code ) || is_wp_error( $intent )
				|| in_array( Quick_Discount::set_key( $code, $intent ), $stored_keys, true ) ) {
				continue;
			}
			$code_key = Quick_Discount::set_key( $code, null );
			if ( null === $intent ) {
				// Only a stored store coupon is exempt; a quick discount's code does not represent a store coupon.
				if ( isset( $stored_codes[ $code_key ] ) && ! isset( $stored_quick[ $code_key ] ) ) {
					continue;
				}
				$cap     = self::COUPONS;
				$restore = null;
			} else {
				$restore = $stored_quick[ $code_key ] ?? null;
				if ( null !== $restore && $restore[1]['discount_type'] === $intent['discount_type']
					&& (float) $restore[1]['amount'] === (float) $intent['amount'] ) {
					// A label-only change gives no more discount than the stored one.
					continue;
				}
				$cap = self::DISCOUNTS;
			}
			if ( current_user_can( $cap ) ) {
				continue;
			}
			$refused[ $cap ] = true;
			if ( $paid ) {
				continue;
			}
			if ( null === $restore ) {
				unset( $forward['coupon_lines'][ $i ] );
			} else {
				$forward['coupon_lines'][ $i ] = array(
					'code'      => $restore[0],
					'meta_data' => array(
						array(
							'key'   => Quick_Discount::META_KEY,
							'value' => $restore[1],
						),
					),
				);
			}
		}

		if ( $refused && ! $paid ) {
			$forward['coupon_lines'] = array_values( $forward['coupon_lines'] );
			sort( $stored_keys );
			if ( self::remaining_keys( $forward['coupon_lines'] ) === $stored_keys ) {
				unset( $forward['coupon_lines'] );
			}
		}

		// One entry per permission, not per line, discounts first.
		$entries = array();
		foreach ( array(
			self::DISCOUNTS => array( 'wcpos_discount_not_permitted', __( 'You are not allowed to give discounts.', 'woocommerce-pos' ) ),
			self::COUPONS   => array( 'wcpos_coupon_not_permitted', __( 'You are not allowed to apply coupons.', 'woocommerce-pos' ) ),
		) as $cap => list( $code, $message ) ) {
			if ( isset( $refused[ $cap ] ) ) {
				$entries[] = array(
					'permission' => $cap,
					'code'       => $code,
					'message'    => $message,
					'kept'       => $paid,
				);
			}
		}
		return array(
			'forward' => $forward,
			'refused' => $entries,
		);
	}

	/**
	 * The set keys of the remaining lines, sorted as reconcile_order_coupon_lines() compares them,
	 * or null when one of them is not a valid line, so a malformed line still reaches the validation that answers it.
	 *
	 * @param array $lines Remaining coupon lines.
	 * @return string[]|null
	 */
	private static function remaining_keys( array $lines ): ?array {
		$keys = array();
		foreach ( $lines as $line ) {
			$code   = is_array( $line ) ? ( $line['code'] ?? null ) : null;
			$intent = is_array( $line ) ? Quick_Discount::intent_from_line( $line ) : null;
			if ( ! is_string( $code ) || '' === trim( $code ) || is_wp_error( $intent ) ) {
				return null;
			}
			$keys[] = Quick_Discount::set_key( $code, $intent );
		}
		sort( $keys );
		return $keys;
	}
}
