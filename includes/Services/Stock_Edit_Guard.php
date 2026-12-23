<?php
/**
 * Refuses a stock change on a WCPOS lane without edit_woocommerce_pos_stock (roadmap#626).
 *
 * @package WCPOS\WooCommercePOS\Services
 */

namespace WCPOS\WooCommercePOS\Services;

use WC_Product;
use WCPOS\WooCommercePOS\Sync\Store_Scope;
use WP_Error;
use WP_REST_Request;

/**
 * Stock quantity, stock management and an unmanaged stock status are guarded.
 *
 * A sale's own stock reduction goes through neither seam, and WP Admin is never guarded.
 */
final class Stock_Edit_Guard {
	/** The capability that allows a stock change through the POS. */
	const CAPABILITY = 'edit_woocommerce_pos_stock';

	/**
	 * The object seam: woocommerce_rest_pre_insert_product(_variation)_object at 5.
	 *
	 * Applies on a WCPOS lane (Withheld_Fields::applies_to()), and inside a v2 operation,
	 * whose forward is an inner wc/v3 request the predicate cannot see as a POS write.
	 *
	 * @param WC_Product|WP_Error|mixed $product  Product about to be saved.
	 * @param WP_REST_Request|mixed     $request  The request being served.
	 * @param bool                      $creating Whether the product is being created.
	 *
	 * @return WC_Product|WP_Error|mixed
	 */
	public static function filter_object( $product, $request, $creating ) {
		if ( ! $product instanceof WC_Product || ! $request instanceof WP_REST_Request || current_user_can( self::CAPABILITY ) ) {
			return $product;
		}
		if ( ! Withheld_Fields::applies_to( $request ) && ! Store_Scope::is_v2_lane() ) {
			return $product;
		}

		return self::changes_stock( $product, $request, (bool) $creating ) ? self::refusal() : $product;
	}

	/**
	 * The v2 deferred-stock seam: Product_Writer::defer_stock() before it defers a quantity.
	 *
	 * The writer is reached only from a wcpos/v2 push route, so the lane always applies.
	 *
	 * @param mixed $stored The quantity the store holds.
	 * @param mixed $pushed The quantity the push carries.
	 */
	public static function check_quantity( $stored, $pushed ): ?WP_Error {
		if ( current_user_can( self::CAPABILITY ) || self::amount( $stored ) === self::amount( $pushed ) ) {
			return null;
		}

		return self::refusal();
	}

	/** The refusal for a stock change without the capability. */
	public static function refusal(): WP_Error {
		return new WP_Error( 'wcpos_cannot_edit_stock', __( 'You are not allowed to change stock levels.', 'woocommerce-pos' ), array( 'status' => 403 ) );
	}

	/**
	 * Whether the write carries a guarded field whose value differs from the stored one.
	 *
	 * WooCommerce resets stock fields on an unmanaged product on every write, so a field
	 * counts only when the request carries it.
	 *
	 * @param WC_Product      $product  Product about to be saved.
	 * @param WP_REST_Request $request  The request being served.
	 * @param bool            $creating Whether the product is being created.
	 */
	private static function changes_stock( WC_Product $product, WP_REST_Request $request, bool $creating ): bool {
		if ( $creating ) {
			$quantity = self::amount( $request->get_param( 'stock_quantity' ) );
			$delta    = self::amount( $request->get_param( 'inventory_delta' ) );
			return ( null !== $quantity && self::amount( 0 ) !== $quantity )
				|| ( null !== $delta && self::amount( 0 ) !== $delta );
		}
		$changes = $product->get_changes();
		$stored  = $product->get_data();
		$carried = static function ( string $key, array $params ) use ( $request, $changes ): bool {
			foreach ( $params as $param ) {
				if ( null !== $request->get_param( $param ) ) {
					return array_key_exists( $key, $changes );
				}
			}
			return false;
		};

		if ( $carried( 'stock_quantity', array( 'stock_quantity', 'inventory_delta' ) ) && self::amount( $changes['stock_quantity'] ) !== self::amount( $stored['stock_quantity'] ) ) {
			return true;
		}
		if ( $carried( 'manage_stock', array( 'manage_stock' ) ) && (bool) $changes['manage_stock'] !== (bool) $stored['manage_stock'] ) {
			return true;
		}
		$unmanaged = ! $stored['manage_stock'] && ! $product->get_manage_stock( 'edit' );

		return $unmanaged && $carried( 'stock_status', array( 'stock_status' ) ) && $changes['stock_status'] !== $stored['stock_status'];
	}

	/**
	 * A quantity as the store would keep it, so "5" and 5 compare equal.
	 *
	 * @param mixed $value Raw quantity.
	 *
	 * @return int|float|null
	 */
	private static function amount( $value ) {
		return ( null === $value || '' === $value ) ? null : wc_stock_amount( $value );
	}
}
