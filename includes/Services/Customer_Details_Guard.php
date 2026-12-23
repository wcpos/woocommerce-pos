<?php
/**
 * Fills a sale's withheld contact details from the customer record (roadmap#633).
 *
 * @package WCPOS\WooCommercePOS\Services
 */

namespace WCPOS\WooCommercePOS\Services;

use Exception;
use WC_Customer;
use WC_Order;
use WCPOS\WooCommercePOS\Sync\Store_Scope;
use WP_REST_Request;

/**
 * A user without view_woocommerce_pos_customer_details never holds a customer's contact
 * details, so the till cannot send them. The store copies them from the customer record
 * when a sale is created for a customer or moved to another one, and clears them when it
 * moves to a guest. A non-empty value the cashier typed wins.
 */
final class Customer_Details_Guard {
	/** The capability that lets a user see, and so send, customer contact details. */
	const CAPABILITY = 'view_woocommerce_pos_customer_details';

	/**
	 * The withheld address keys. Must equal Withheld_Fields CUSTOMER_DETAIL_KEYS (roadmap#633);
	 * names and the location fields stay with the till, which needs them for tax.
	 */
	const KEYS = array( 'email', 'phone', 'company', 'address_1', 'address_2' );

	/**
	 * The object seam: woocommerce_rest_pre_insert_shop_order_object at 5, before totals.
	 *
	 * Applies on a WCPOS lane (Withheld_Fields::applies_to()), and inside a v2 operation,
	 * whose forward is an inner wc/v3 request the predicate cannot see as a POS write.
	 *
	 * @param WC_Order|mixed        $order    Order about to be saved.
	 * @param WP_REST_Request|mixed $request  The request being served.
	 * @param bool                  $creating Whether the order is being created.
	 *
	 * @return WC_Order|mixed
	 */
	public static function filter_object( $order, $request, $creating ) {
		if ( ! $order instanceof WC_Order || ! $request instanceof WP_REST_Request || current_user_can( self::CAPABILITY ) ) {
			return $order;
		}
		if ( ! Withheld_Fields::applies_to( $request ) && ! Store_Scope::is_v2_lane() ) {
			return $order;
		}
		$customer_id = $order->get_customer_id();
		if ( $creating ? 0 === $customer_id : ! array_key_exists( 'customer_id', $order->get_changes() ) ) {
			return $order;
		}
		try {
			$customer = $customer_id > 0 ? new WC_Customer( $customer_id ) : null;
		} catch ( Exception $e ) {
			return $order; // WooCommerce refuses an unknown customer_id after this filter.
		}

		foreach ( array( 'billing', 'shipping' ) as $type ) {
			$posted = \is_array( $request[ $type ] ) ? $request[ $type ] : array();
			foreach ( self::KEYS as $key ) {
				$setter = "set_{$type}_{$key}";
				$getter = "get_{$type}_{$key}";
				if ( ! \is_callable( array( $order, $setter ) ) || ( \is_string( $posted[ $key ] ?? null ) && '' !== $posted[ $key ] ) ) {
					continue;
				}
				$order->{$setter}( $customer && \is_callable( array( $customer, $getter ) ) ? $customer->{$getter}() : '' );
			}
		}

		return $order;
	}
}
