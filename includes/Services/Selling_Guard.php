<?php
/**
 * Selling permissions on a pushed sale.
 *
 * @package WCPOS\WooCommercePOS\Services
 */

namespace WCPOS\WooCommercePOS\Services;

use WCPOS\WooCommercePOS\Gateways;
use WCPOS\WooCommercePOS\Logger;
use WCPOS\WooCommercePOS\Payments\Contract\Descriptor_Builder;
use WCPOS\WooCommercePOS\Payments\Contract\Ledger;
use WCPOS\WooCommercePOS\Payments\Contract\Money;
use WCPOS\WooCommercePOS\Services\Settings\Payment_Gateways_Section;
use WCPOS\WooCommercePOS\Sync\Meta_Entry;
use WCPOS\WooCommercePOS\Sync\Meta_Normalizer;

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

	/** Capability that lets a POS user change a line's price. */
	public const PRICES = 'edit_woocommerce_pos_prices';

	/** Capability that lets a POS user add custom items, fees and shipping. */
	public const CUSTOM_LINES = 'add_woocommerce_pos_custom_lines';

	/** Capability that lets a POS user change tax. */
	public const TAXES = 'edit_woocommerce_pos_taxes';

	/** The selling permissions in the order Permission_Registry::entries() lists them; the ack's entries follow it. */
	private const REGISTRY_ORDER = array( self::DISCOUNTS, self::PRICES, self::COUPONS, self::CUSTOM_LINES, self::TAXES );

	/** The line meta holding the app's price, regular price and tax status. */
	private const POS_DATA = '_woocommerce_pos_data';

	/**
	 * Run every selling judge on the forward, in order (coupons, prices, custom lines, taxes),
	 * each on the forward the previous one returned.
	 *
	 * @param \WC_Order|null $stored  The order as stored before this push; null on create.
	 * @param array          $forward The shaped forward payload.
	 * @param bool           $paid    Whether the stored sale carries a payment.
	 * @param int            $create_store On a create, the till store the sale is stamped with (the forward's `_pos_store` is stripped).
	 * @return array{forward: array, refused: list<array{permission: string, code: string, message: string, kept: bool}>}
	 */
	public static function judge( ?\WC_Order $stored, array $forward, bool $paid, int $create_store = 0 ): array {
		$entries = array();
		foreach ( array( 'judge_coupons', 'judge_prices', 'judge_custom_lines', 'judge_taxes' ) as $judge ) {
			$judged  = self::$judge( $stored, $forward, $paid, $create_store );
			$forward = $judged['forward'];
			$entries = array_column( $judged['refused'], null, 'permission' ) + $entries;
		}
		return array(
			'forward' => $forward,
			'refused' => array_values( array_filter( array_replace( array_fill_keys( self::REGISTRY_ORDER, null ), $entries ) ) ),
		);
	}

	/**
	 * Judge the product lines' prices against the price and discount permissions; result as judge().
	 *
	 * @param \WC_Order|null $stored  The stored order; null on create.
	 * @param array          $forward The shaped forward payload.
	 * @param bool           $paid    Whether the stored sale carries a payment.
	 * @param int            $create_store The till store on a create (judge()).
	 */
	public static function judge_prices( ?\WC_Order $stored, array $forward, bool $paid, int $create_store = 0 ): array {
		$refused = array();
		$store   = self::store_id( $stored, $create_store );
		$coupons = ! empty( $forward['coupon_lines'] ) || ( null !== $stored && array() !== $stored->get_coupons() );
		$lines   = current_user_can( self::PRICES ) && current_user_can( self::DISCOUNTS ) ? array() : (array) ( $forward['line_items'] ?? array() );
		$loc     = $lines && wc_prices_include_tax() ? self::tax_location( $stored, $forward, $create_store ) : array();
		foreach ( $lines as $i => $line ) {
			$view = self::line_view( $stored, $line, $store, $loc, self::exempt( $stored, $forward ) );
			$ref  = null !== $view && $view['pid'] > 0 ? self::reference( $view ) : null;
			if ( null === $view || $view['pid'] <= 0 || ( null === $view['item'] && null === $ref ) ) {
				continue;
			}
			$missing  = array_filter( array_keys( self::price_needs( $view, $line, $ref, false, $coupons ) ), static fn( $cap ) => ! current_user_can( $cap ) );
			$refused += array_fill_keys( $missing, true );
			if ( $missing && ! $paid ) {
				$forward['line_items'][ $i ] = self::restore_line( $line, $view, $ref, array() );
				$forward                     = self::remove_rebound( $forward, $view );
			}
		}
		return self::result( $forward, $refused, $paid );
	}

	/**
	 * Judge custom items, fees and shipping against the custom lines permission; result as judge().
	 *
	 * @param \WC_Order|null $stored  The stored order; null on create.
	 * @param array          $forward The shaped forward payload.
	 * @param bool           $paid    Whether the stored sale carries a payment.
	 * @param int            $create_store The till store on a create (judge()).
	 */
	public static function judge_custom_lines( ?\WC_Order $stored, array $forward, bool $paid, int $create_store = 0 ): array {
		$refused = false;
		$store   = self::store_id( $stored, $create_store );
		// The app writes one cash rounding fee per sale, on the leg that settles it: count the stored ones the push keeps.
		$gone    = array_map( 'intval', array_column( array_filter( (array) ( $forward['fee_lines'] ?? array() ), static fn( $line ) => is_array( $line ) && self::is_removal( 'fee_lines', $line ) ), 'id' ) );
		$rounds  = $stored ? count( array_filter( $stored->get_fees(), static fn( $fee ) => ! in_array( $fee->get_id(), $gone, true ) && is_array( ( (array) Meta_Normalizer::decode_to_array( $fee->get_meta( self::POS_DATA ) ) )['rounding'] ?? null ) ) ) : 0;
		$loc     = wc_prices_include_tax() && ! empty( $forward['line_items'] ) && ! current_user_can( self::CUSTOM_LINES ) ? self::tax_location( $stored, $forward, $create_store ) : array();
		foreach ( current_user_can( self::CUSTOM_LINES ) ? array() : array( 'line_items', 'fee_lines', 'shipping_lines' ) as $key ) {
			foreach ( (array) ( $forward[ $key ] ?? array() ) as $i => $line ) {
				if ( 'line_items' === $key ) {
					$view = self::line_view( $stored, $line, $store, $loc, self::exempt( $stored, $forward ) );
					$item = $view['item'] ?? null;
					$ref  = null !== $item ? self::reference( $view ) : null;
					// A new line naming a product that does not resolve is stored by wc/v3 as a custom item.
					if ( null === $view || ( 0 !== $view['pid'] && ( null !== $item || null !== self::product( $view ) ) ) || ( null !== $item && ! self::price_needs( $view, $line, $ref, true ) ) ) {
						continue;
					}
				} elseif ( ! is_array( $line ) || self::is_removal( $key, $line ) ) {
					continue;
				} else {
					$item = self::stored_item( $stored, $line, 'fee_lines' === $key ? \WC_Order_Item_Fee::class : \WC_Order_Item_Shipping::class );
					// The stored tip fee is the payment ledger's line, not a cashier's (decision Q5).
					if ( null !== $item && ( '' !== (string) $item->get_meta( Ledger::TIP_FEE_META_KEY )
						|| 0 === ( self::cmp( $line['total'] ?? $item->get_total(), $item->get_total() ) ?? 0 ) ) ) {
						continue;
					}
					if ( null === $item && 'fee_lines' === $key && self::is_cash_rounding_fee( $line ) && 1 === ++$rounds ) {
						continue;
					}
				}
				$refused = true;
				if ( $paid ) {
					continue;
				}
				if ( null === $item ) {
					unset( $forward[ $key ][ $i ] );
				} elseif ( 'line_items' === $key ) {
					$forward[ $key ][ $i ] = self::restore_line( $line, $view, $ref, array() );
				} else {
					$forward[ $key ][ $i ]['total'] = (string) $item->get_total();
				}
			}
			if ( $refused && ! $paid && is_array( $forward[ $key ] ?? null ) ) {
				$forward[ $key ] = array_values( $forward[ $key ] );
			}
		}
		return self::result( $forward, $refused ? array( self::CUSTOM_LINES => true ) : array(), $paid );
	}

	/**
	 * Judge line and fee tax fields, the VAT exemption and the tax basis against the tax permission; result as judge().
	 *
	 * @param \WC_Order|null $stored  The stored order; null on create.
	 * @param array          $forward The shaped forward payload.
	 * @param bool           $paid    Whether the stored sale carries a payment.
	 * @param int            $create_store The till store on a create (judge()).
	 */
	public static function judge_taxes( ?\WC_Order $stored, array $forward, bool $paid, int $create_store = 0 ): array {
		if ( current_user_can( self::TAXES ) ) {
			return self::result( $forward, array(), $paid );
		}
		$refused = false;
		$store   = self::store_id( $stored, $create_store );
		$loc     = wc_prices_include_tax() ? self::tax_location( $stored, $forward, $create_store ) : array();
		foreach ( (array) ( $forward['line_items'] ?? array() ) as $i => $line ) {
			$view = self::line_view( $stored, $line, $store, $loc, self::exempt( $stored, $forward ) );
			// A new custom item's tax fields come with adding it.
			if ( null === $view || ( null === $view['item'] && 0 === $view['pid'] ) || ! self::tax_moved( $view, $line ) ) {
				continue;
			}
			$refused = true;
			if ( ! $paid ) {
				list( $class, $status ) = self::tax_refs( $view );
				// A new line, a rebound or a variation takes the reference class too: wc/v3 would set the global product's.
				$line['tax_class'] = $class;
				// In a tax-inclusive store the app recomputed the ex-tax money for the new status: it goes back with it.
				$forward['line_items'][ $i ] = self::restore_line( $line, $view, self::reference( $view ), array( 'tax_status' => $status ) );
				$forward                     = self::remove_rebound( $forward, $view );
			}
		}
		foreach ( array( 'fee_lines', 'shipping_lines' ) as $key ) {
			foreach ( (array) ( $forward[ $key ] ?? array() ) as $i => $line ) {
				$item = is_array( $line ) && ! self::is_removal( $key, $line ) ? self::stored_item( $stored, $line, 'fee_lines' === $key ? \WC_Order_Item_Fee::class : \WC_Order_Item_Shipping::class ) : null;
				// The stored tip fee is the payment ledger's line, not a cashier's (decision Q5).
				if ( null === $item || '' !== (string) $item->get_meta( Ledger::TIP_FEE_META_KEY ) ) {
					continue;
				}
				// A shipping line's own tax class and status are its method's: wc/v3 does not set them from the push.
				foreach ( 'fee_lines' === $key ? array( 'tax_class', 'tax_status' ) : array() as $field ) {
					$was = (string) $item->{'get_' . $field}();
					if ( isset( $line[ $field ] ) && ( ! is_scalar( $line[ $field ] ) || (string) $line[ $field ] !== $was ) ) {
						$refused = true;
						if ( ! $paid ) {
							$forward[ $key ][ $i ][ $field ] = $was;
						}
					}
				}
				$held = self::hold_pos_tax_status( $item, $line );
				if ( null !== $held ) {
					$refused = true;
					if ( ! $paid ) {
						$forward[ $key ][ $i ]['meta_data'] = $held;
					}
				}
			}
		}
		$meta = (array) ( $forward['meta_data'] ?? array() );
		foreach ( array(
			'is_vat_exempt'                 => $stored ? $stored->get_meta( 'is_vat_exempt' ) : '',
			'_woocommerce_pos_tax_based_on' => $stored ? $stored->get_meta( '_woocommerce_pos_tax_based_on' ) : self::store_basis( $create_store ),
		) as $key => $was ) {
			// The stored row is matched by its id too: wc/v3 updates a row by id, key and all.
			$ids   = $stored ? array_map( static fn( $row ) => (int) $row->id, array_filter( $stored->get_meta_data(), static fn( $row ) => $key === $row->key ) ) : array();
			$at    = array_keys( array_filter( $meta, static fn( $entry ) => Meta_Entry::key( $entry ) === $key || in_array( (int) ( is_array( $entry ) ? ( $entry['id'] ?? 0 ) : ( $entry->id ?? 0 ) ), $ids, true ) ) );
			$value = $at && array( $key ) === array_values( array_unique( array_map( array( Meta_Entry::class, 'key' ), array_intersect_key( $meta, array_flip( $at ) ) ) ) ) ? Meta_Entry::value( $meta[ end( $at ) ] ) : null;
			$same  = is_scalar( $value ) && ( 'is_vat_exempt' === $key ? wc_string_to_bool( $value ) === wc_string_to_bool( (string) $was ) : trim( (string) $value ) === trim( (string) $was ) );
			if ( ! $at || ( $same && (string) $value === (string) $was ) ) {
				continue;
			}
			// A value the same only once trimmed or read as a boolean goes on as stored: WooCommerce and Orders::get_tax_location() read it exactly.
			$refused = $refused || ! $same;
			foreach ( $paid && ! $same ? array() : $at as $k ) {
				if ( '' === (string) $was || ( null === $stored && 'is_vat_exempt' === $key ) ) {
					unset( $meta[ $k ] );
				} else {
					$meta[ $k ] = array_merge( (array) $meta[ $k ], array( 'key' => $key ), array( 'value' => $was ) );
				}
			}
			if ( ! $paid || $same ) {
				$forward['meta_data'] = array_values( $meta );
			}
		}
		// A refused basis goes back with the money: the app took the tax off at the pushed location, so each line keeps its gross at the stored one.
		$back = $loc && ! $paid ? self::tax_location( $stored, $forward, $create_store ) : $loc;
		foreach ( $back !== $loc ? (array) ( $forward['line_items'] ?? array() ) : array() as $i => $line ) {
			$view = self::line_view( $stored, $line, $store, $loc );
			foreach ( null === $view ? array() : array_intersect( array( 'subtotal', 'total' ), array_keys( array_filter( $line, 'is_numeric' ) ) ) as $field ) {
				$gross                                 = (float) $line[ $field ] + array_sum( \WC_Tax::calc_tax( (float) $line[ $field ], self::line_rates( $view, $line ), false ) );
				$forward['line_items'][ $i ][ $field ] = wc_format_decimal( $gross - array_sum( \WC_Tax::calc_tax( $gross, self::line_rates( array( 'loc' => $back ) + $view, $line ), true ) ) );
			}
		}
		return self::result( $forward, $refused ? array( self::TAXES => true ) : array(), $paid );
	}

	/**
	 * A stored fee or shipping line's pushed pos_data tax status (Orders::order_item_after_calculate_taxes() clears the tax on `none`),
	 * matched by key or by the stored meta row's id as line_view() does: null when it does not change the stored line's
	 * (its pos_data status, else its own), else the line's meta_data with the stored status put back (the key dropped when it had none).
	 *
	 * @param \WC_Order_Item $item The stored fee or shipping line.
	 * @param array          $line Pushed line.
	 */
	private static function hold_pos_tax_status( \WC_Order_Item $item, array $line ): ?array {
		$kept  = current( array_filter( $item->get_meta_data(), static fn( $meta ) => self::POS_DATA === $meta->key ) );
		$was   = $kept ? ( Meta_Normalizer::decode_to_array( $kept->value )['tax_status'] ?? null ) : null;
		$was   = is_string( $was ) ? $was : null;
		$meta  = (array) ( $line['meta_data'] ?? array() );
		$moved = false;
		foreach ( $meta as $k => $entry ) {
			$id = is_array( $entry ) ? ( $entry['id'] ?? null ) : ( is_object( $entry ) ? ( $entry->id ?? null ) : null );
			if ( self::POS_DATA !== Meta_Entry::key( $entry ) && ! ( $kept && is_numeric( $id ) && 0 < (int) $id && (int) $id === (int) $kept->id ) ) {
				continue;
			}
			// The stored row's id under another key renames it (wc/v3), so the line loses its pos_data: it is put back under its key.
			$named = self::POS_DATA === Meta_Entry::key( $entry );
			$raw   = Meta_Entry::value( $entry );
			$value = $named ? (array) Meta_Normalizer::decode_to_array( $raw ) : array();
			$now   = $value['tax_status'] ?? $item->get_tax_status();
			if ( is_scalar( $now ) && (string) ( $was ?? $item->get_tax_status() ) === (string) $now ) {
				continue;
			}
			$moved = true;
			$value = $named ? $value : (array) Meta_Normalizer::decode_to_array( $kept->value );
			unset( $value['tax_status'] );
			$value     += null === $was ? array() : array( 'tax_status' => $was );
			$meta[ $k ] = array_merge( (array) $entry, array( 'key' => self::POS_DATA ), array( 'value' => is_string( $raw ) ? wp_json_encode( $value ) : $value ) );
		}
		return $moved ? $meta : null;
	}

	/**
	 * The tax basis of the till store the caller passes on a create (the forward's `_pos_store` is stripped), or of the default store when it is 0
	 * or the id does not resolve (Pro's wcpos_get_store gives false for an unknown store).
	 *
	 * @param int $create_store The till store on a create.
	 */
	private static function store_basis( int $create_store ): string {
		$store = $create_store > 0 ? wcpos_get_store( $create_store ) : false;
		$store = is_object( $store ) && method_exists( $store, 'get_tax_based_on' ) ? $store : wcpos_get_store();
		return is_object( $store ) && method_exists( $store, 'get_tax_based_on' ) ? (string) $store->get_tax_based_on() : '';
	}

	/**
	 * The store the sale is made at: the stored order's `_pos_store`, on a create the till store the caller passes, else 0.
	 *
	 * @param \WC_Order|null $stored       The stored order; null on create.
	 * @param int            $create_store The till store on a create.
	 */
	private static function store_id( ?\WC_Order $stored, int $create_store ): int {
		return null !== $stored ? (int) $stored->get_meta( '_pos_store' ) : $create_store;
	}

	/**
	 * Whether a new fee is the app's cash rounding fee (monorepo `use-tender-flow.ts`, the rounding fee): tax status none,
	 * pos_data carrying `rounding`, and an amount strictly below the largest cash gateway's rounding increment, so it only rounds.
	 * Only a gateway of kind cash offers rounding (Descriptor_Builder::build()).
	 *
	 * @param array $line Pushed fee line.
	 */
	private static function is_cash_rounding_fee( array $line ): bool {
		$pos       = array_filter( (array) ( $line['meta_data'] ?? array() ), static fn( $entry ) => self::POS_DATA === Meta_Entry::key( $entry ) );
		$pos       = $pos ? Meta_Normalizer::decode_to_array( Meta_Entry::value( end( $pos ) ) ) : null;
		$top       = 0.0;
		$instances = WC()->payment_gateways() ? Gateways::registered() : array();
		foreach ( (array) ( ( (array) wcpos_get_settings( 'payment_gateways' ) )['gateways'] ?? array() ) as $id => $gateway ) {
			$increment = ( (array) $gateway )['rounding_increment'] ?? '';
			$cash      = ( $instances[ $id ] ?? null ) instanceof \WC_Payment_Gateway && 'cash' === Descriptor_Builder::resolve_kind( $instances[ $id ] );
			$top       = $cash && '' !== $increment && in_array( $increment, Payment_Gateways_Section::ROUNDING_INCREMENTS, true ) ? max( $top, (float) $increment ) : $top;
		}
		return 'none' === ( $line['tax_status'] ?? null ) && is_array( $pos['rounding'] ?? null ) && is_numeric( $line['total'] ?? null ) && abs( (float) $line['total'] ) < $top;
	}

	/**
	 * A pushed line item as the judges see it, or null for a removal marker or a line with no product id.
	 * A stored line rebound to another product that resolves is seen as a new line of that product; `rebound` keeps the stored id.
	 *
	 * @param \WC_Order|null $stored The stored order.
	 * @param mixed          $line   Pushed line item.
	 * @param int            $store  The store the sale is made at (store_id()).
	 * @param array          $loc    The sale's tax location in a tax-inclusive store (tax_location()), else empty.
	 * @param bool           $exempt Whether the sale is VAT exempt as stored or as pushed (exempt()).
	 * @return array{item: ?\WC_Order_Item_Product, pid: int, vid: int, rebound: int, pos_at: array<int|string>, push: ?array, kept: ?array, store: int, loc: array, exempt: bool}|null
	 */
	private static function line_view( ?\WC_Order $stored, $line, int $store, array $loc = array(), bool $exempt = false ): ?array {
		if ( ! is_array( $line ) || self::is_removal( 'line_items', $line ) ) {
			return null;
		}
		$item = self::stored_item( $stored, $line, \WC_Order_Item_Product::class );
		$item = $item instanceof \WC_Order_Item_Product ? $item : null;
		$pid  = is_numeric( $line['product_id'] ?? null ) ? (int) $line['product_id'] : ( $item ? (int) $item->get_product_id() : null );
		$vid  = is_numeric( $line['variation_id'] ?? null ) ? (int) $line['variation_id'] : ( $item ? (int) $item->get_variation_id() : 0 );
		// wc/v3 resolves a new line that names only a variation to the variation's parent product.
		$variation = null === $pid && $vid > 0 ? wc_get_product( $vid ) : null;
		$pid       = $variation instanceof \WC_Product_Variation ? (int) $variation->get_parent_id() : $pid;
		$was       = $item ? $item->get_id() : 0;
		if ( $item && ( $pid !== (int) $item->get_product_id() || $vid !== (int) $item->get_variation_id() ) ) {
			// wc/v3 rebinds a stored line only to a product that resolves (the variation, else the product), so a pushed
			// id of a deleted product leaves the item as stored: WooCommerce zeroes its `_product_id`, the app's copy does not.
			$named = $vid > 0 ? $vid : (int) $pid;
			if ( $named > 0 && wc_get_product( $named ) instanceof \WC_Product ) {
				$item = null;
			} else {
				list( $pid, $vid ) = array( (int) $item->get_product_id(), (int) $item->get_variation_id() );
			}
		}
		$kept = $item ? current( array_filter( $item->get_meta_data(), static fn( $meta ) => self::POS_DATA === $meta->key ) ) : false;
		$view = array(
			'item'    => $item,
			'pid'     => $pid,
			'vid'     => $vid,
			'rebound' => $item ? 0 : $was,
			'pos_at'  => array(),
			'push'    => null,
			'kept'    => $kept ? Meta_Normalizer::decode_to_array( $kept->value ) : null,
			'store'   => $store,
			'loc'     => $loc,
			'exempt'  => $exempt,
		);
		$gone = false;
		foreach ( (array) ( $line['meta_data'] ?? array() ) as $k => $entry ) {
			$id = is_array( $entry ) ? ( $entry['id'] ?? null ) : ( is_object( $entry ) ? ( $entry->id ?? null ) : null );
			$named = self::POS_DATA === Meta_Entry::key( $entry );
			if ( $named || ( $kept && is_numeric( $id ) && 0 < (int) $id && (int) $id === (int) $kept->id ) ) {
				$view['pos_at'][] = $k;
				// The stored row's id under another key renames it (wc/v3): the line keeps no pos_data, as if it were dropped, whatever other entries say.
				$view['push'] = $named ? Meta_Normalizer::decode_to_array( Meta_Entry::value( $entry ) ) : ( $view['push'] ?? array() );
				$gone         = $gone || ! $named;
			}
		}
		$view['push'] = $gone ? array() : $view['push'];
		return null === $view['pid'] ? null : $view;
	}

	/**
	 * The line's reference price and regular price: the stored pos_data on a stored line, the catalogue on a new one.
	 *
	 * @param array $view Line view.
	 */
	private static function reference( array $view ): ?array {
		if ( null !== $view['item'] ) {
			$ref = array( $view['kept']['price'] ?? null, $view['kept']['regular_price'] ?? null );
			return is_numeric( $ref[0] ) && is_numeric( $ref[1] ) ? array_map( 'strval', $ref ) : null;
		}
		$ref = self::catalogue( $view );
		return null === $ref ? null : array( (string) $ref['price'], (string) $ref['regular_price'] );
	}

	/**
	 * A new line's catalogue reference: price, regular price (the price when it has none), tax class and tax status,
	 * through `wcpos_selling_reference`; a filtered value that fails validation is logged and the unfiltered one used.
	 *
	 * @param array $view Line view.
	 * @return array{price: string, regular_price: string, tax_class: string, tax_status: string}|null
	 */
	private static function catalogue( array $view ): ?array {
		$product = self::product( $view );
		if ( null === $product ) {
			return null;
		}
		$price = (string) $product->get_price();
		$ref   = array_combine( array( 'price', 'regular_price', 'tax_class', 'tax_status' ), array( $price, '' === (string) $product->get_regular_price() ? $price : (string) $product->get_regular_price(), (string) $product->get_tax_class(), (string) $product->get_tax_status() ) );
		/**
		 * Filters the catalogue reference a pushed new line's price and tax are judged against.
		 *
		 * @internal For WCPOS Pro's per-store prices; not a public extension point.
		 * @since 2.1.0
		 * @param array       $ref      Keys price, regular_price, tax_class and tax_status.
		 * @param \WC_Product $product  The line's product or variation.
		 * @param int         $store_id The store the sale is made at, or 0.
		 */
		$filtered = apply_filters( 'wcpos_selling_reference', $ref, $product, $view['store'] );
		if ( $filtered === $ref || ( is_array( $filtered ) && 4 === count( $filtered ) && ! array_diff_key( $ref, $filtered ) && is_numeric( $filtered['price'] ) && is_numeric( $filtered['regular_price'] )
			&& ( '' === $filtered['tax_class'] || in_array( $filtered['tax_class'], \WC_Tax::get_tax_class_slugs(), true ) ) && in_array( $filtered['tax_status'], array( 'taxable', 'shipping', 'none' ), true ) ) ) {
			return array_map( 'strval', $filtered );
		}
		Logger::warning( 'wcpos_selling_reference returned an invalid reference; the catalogue reference is used.', array( 'product' => $product->get_id() ) );
		return $ref;
	}

	/**
	 * The money permissions a line's pushed price needs, as keys. With $any, a custom item's change in either direction needs prices.
	 *
	 * @param array      $view Line view.
	 * @param array      $line Pushed line.
	 * @param array|null $ref  Reference price and regular price.
	 * @param bool       $any  Whether any change counts.
	 * @param bool       $coupons Whether the sale carries coupons (then a new line's total holds their share).
	 */
	private static function price_needs( array $view, array $line, ?array $ref, bool $any, bool $coupons = true ): array {
		$needs   = array();
		$fall    = null !== $view['item'] ? $view['kept'] : null;
		$price   = $view['push']['price'] ?? $fall['price'] ?? null;
		$regular = $view['push']['regular_price'] ?? $fall['regular_price'] ?? null;
		$dropped = null !== $fall && $view['pos_at'] && array_diff_key( array_intersect_key( (array) $fall, array_flip( array( 'price', 'regular_price' ) ) ), (array) $view['push'] ); // A supplied pos_data that drops the stored price unmarks the sale.
		if ( null !== $ref ) {
			$top = 1 === self::cmp( $ref[1], $ref[0] ) ? $ref[1] : $ref[0];
			if ( $dropped || 0 !== ( self::cmp( $regular, $ref[1] ) ?? 0 ) || 1 === self::cmp( $price, $top ) || ( $any && 0 !== ( self::cmp( $price, $ref[0] ) ?? 0 ) ) ) {
				$needs[ self::PRICES ] = true;
			}
			if ( -1 === self::cmp( $price, $ref[0] ) ) {
				$needs[ $any ? self::PRICES : self::DISCOUNTS ] = true;
			}
		}
		// The subtotal check: a tax change moves the ex-tax subtotal in a tax-inclusive store, and that is judge_taxes' to judge.
		if ( null !== $view['item'] && ( null === $ref || 0 === self::cmp( $price, $ref[0] ) ) && isset( $line['subtotal'] ) && ! ( wc_prices_include_tax() && self::tax_moved( $view, $line ) ) ) {
			list( $stored_qty, $pushed_qty ) = self::quantities( $view, $line );
			$model                           = self::stored_money( $view, $line, 'subtotal' );
			$moved                           = $stored_qty > 0 && $pushed_qty > 0 ? self::cmp( $line['subtotal'], $model ) : null;
			// At a moved tax location the app takes the tax off the stored gross with its own float maths: the pushed money may be
			// the model rounded (self::rounds_to()). With no move it is compared as stored.
			$off   = null !== $moved && $view['loc'] && self::stored_location( $view ) !== $view['loc'] ? (float) $line['subtotal'] - (float) $model : null;
			$moved = null === $off ? $moved : ( self::rounds_to( $line['subtotal'], $model ) ? 0 : $off <=> 0 );
			if ( null !== $moved && 0 !== $moved ) {
				$needs[ 1 === $moved || $any ? self::PRICES : self::DISCOUNTS ] = true;
			}
		}
		// A new line's money against what wc/v3 sets at its pos_data price (else the reference); a coupon's share sits in the total, so then only the subtotal.
		$model = null === $view['item'] && null !== $ref && is_numeric( $price ?? $ref[0] ) && ! ( wc_prices_include_tax() && ! current_user_can( self::TAXES ) && self::tax_moved( $view, $line ) ) ? self::new_line_money( $view, $line, $price ?? $ref[0] ) : null;
		foreach ( null === $model ? array() : ( $coupons ? array( 'subtotal' ) : array( 'subtotal', 'total' ) ) as $field ) {
			$moved = self::cmp( $line[ $field ] ?? $model, $model );
			// The app derives a tax-inclusive line's ex-tax money with its own float maths at six decimals: it may be the model rounded (self::rounds_to()).
			if ( null !== $moved && 0 !== $moved && ! ( wc_prices_include_tax() && self::rounds_to( $line[ $field ], $model ) ) ) {
				$needs[ 1 === $moved || $any ? self::PRICES : self::DISCOUNTS ] = true;
			}
		}
		return $needs;
	}

	/**
	 * A new line's ex-tax money at $price and the pushed quantity (default 1): in a tax-exclusive store what wc/v3 sets
	 * (wc_get_price_excluding_tax()); in a tax-inclusive store the gross less its tax at the rates of the sale's tax location,
	 * as the app takes it off (order-math computeLineItem) and calculate_taxes() puts it back, so the gross stays price × qty;
	 * at the line's effective tax class and status (as pushed, else its reference), the ones calculate_taxes() will use.
	 *
	 * @param array       $view   Line view.
	 * @param array       $line   Pushed line.
	 * @param int|string  $price  Unit price.
	 * @param string|null $status The tax status the line is restored with, if any.
	 */
	private static function new_line_money( array $view, array $line, $price, ?string $status = null ): ?string {
		$product = self::product( $view );
		$args    = array_combine( array( 'qty', 'price' ), array( is_numeric( $line['quantity'] ?? null ) ? max( 0.0, (float) $line['quantity'] ) : 1.0, $price ) );
		if ( null === $product || ! wc_prices_include_tax() || ! $view['loc'] ) {
			return null === $product ? null : wc_format_decimal( wc_get_price_excluding_tax( $product, $args ) );
		}
		$gross = max( 0.0, (float) $price ) * $args['qty'];
		return wc_format_decimal( $gross - array_sum( \WC_Tax::calc_tax( $gross, self::line_rates( $view, $line, $status ), true ) ) );
	}

	/**
	 * The tax rates at the view's location for the line's effective tax class and status (as pushed, else its reference),
	 * the ones calculate_taxes() will use.
	 *
	 * @param array       $view   Line view.
	 * @param array       $line   Pushed line.
	 * @param string|null $status The tax status the line is restored with, if any.
	 */
	private static function line_rates( array $view, array $line, ?string $status = null ): array {
		list( $class, $ref ) = self::tax_refs( $view );
		$class               = isset( $line['tax_class'] ) && is_scalar( $line['tax_class'] ) ? (string) $line['tax_class'] : $class;
		$status              = $status ?? ( is_string( $view['push']['tax_status'] ?? null ) ? $view['push']['tax_status'] : $ref );
		return wc_tax_enabled() && 'taxable' === $status ? \WC_Tax::find_rates( array( 'tax_class' => $class ) + $view['loc'] ) : array();
	}

	/**
	 * The location WooCommerce taxes the saved sale at (get_taxable_location(), so Orders::get_tax_location() and Pro's store
	 * address apply): the stored order, or on a create a POS order at the till store, with the push's addresses and tax basis,
	 * where the app priced the sale (judge_taxes() moves the money back with a basis it refuses).
	 *
	 * @param \WC_Order|null $stored       The stored order; null on create.
	 * @param array          $forward      The forward payload.
	 * @param int            $create_store The till store on a create.
	 */
	private static function tax_location( ?\WC_Order $stored, array $forward, int $create_store ): array {
		$probe = null !== $stored ? clone $stored : new \WC_Order();
		$probe->read_meta_data( true ); // A clone shares its meta objects with the stored order: re-read so the probe's writes stay its own.
		if ( null === $stored ) {
			$probe->set_created_via( 'woocommerce-pos' );
			$probe->update_meta_data( '_pos_store', (string) $create_store );
		}
		foreach ( array( 'billing', 'shipping' ) as $type ) {
			foreach ( array_filter( array_intersect_key( (array) ( $forward[ $type ] ?? array() ), array_flip( array( 'country', 'state', 'postcode', 'city' ) ) ), 'is_scalar' ) as $key => $value ) {
				$probe->{"set_{$type}_{$key}"}( (string) $value );
			}
		}
		$at = array_filter( (array) ( $forward['meta_data'] ?? array() ), static fn( $entry ) => '_woocommerce_pos_tax_based_on' === Meta_Entry::key( $entry ) );
		if ( $at ) {
			$basis = Meta_Entry::value( end( $at ) );
			$probe->update_meta_data( '_woocommerce_pos_tax_based_on', is_scalar( $basis ) ? (string) $basis : '' );
		}
		return $probe->get_taxable_location();
	}

	/**
	 * Whether the push changes the line's tax class or pos_data tax status, including a supplied pos_data that drops a stored
	 * status (Orders::order_item_product() then gives the catalogue product's).
	 *
	 * @param array $view Line view.
	 * @param array $line Pushed line.
	 */
	private static function tax_moved( array $view, array $line ): bool {
		list( $class, $status ) = self::tax_refs( $view );
		$product                = $view['pos_at'] && ! isset( $view['push']['tax_status'] ) && is_string( $view['kept']['tax_status'] ?? null ) ? self::product( $view ) : false;
		return ( isset( $line['tax_class'] ) && is_scalar( $line['tax_class'] ) && (string) $line['tax_class'] !== $class )
			|| ( isset( $view['push']['tax_status'] ) && ( ! is_scalar( $view['push']['tax_status'] ) || (string) $view['push']['tax_status'] !== $status ) )
			|| ( false !== $product && ( $product ? $product->get_tax_status() : 'taxable' ) !== $status );
	}

	/**
	 * The line's reference tax class and tax status: the stored line's, else the product's, else standard and taxable.
	 *
	 * @param array $view Line view.
	 */
	private static function tax_refs( array $view ): array {
		$product = null === $view['item'] || ! is_string( $view['kept']['tax_status'] ?? null ) ? self::catalogue( $view ) : null;
		$class   = null !== $view['item'] ? $view['item']->get_tax_class() : ( $product ? $product['tax_class'] : '' );
		$status  = is_string( $view['kept']['tax_status'] ?? null ) ? $view['kept']['tax_status'] : ( $product ? $product['tax_status'] : 'taxable' );
		return array( (string) $class, (string) $status );
	}

	/**
	 * The stored and pushed quantities of a stored line.
	 *
	 * @param array $view Line view.
	 * @param array $line Pushed line.
	 */
	private static function quantities( array $view, array $line ): array {
		$stored_qty = (float) $view['item']->get_quantity();
		return array( $stored_qty, is_numeric( $line['quantity'] ?? null ) ? (float) $line['quantity'] : $stored_qty );
	}

	/**
	 * A stored line's money at the pushed quantity; with the sale's tax location (a tax-inclusive store), the gross the app
	 * priced it at (the money and its tax at the stored location) less the tax at the pushed location, so a moved location is
	 * not a price change; the stored money when within a minor unit of it, or when the sale is VAT exempt as stored or as
	 * pushed (no tax at either location, so a move does not take a rate off the money the sale was charged).
	 *
	 * @param array       $view   Line view.
	 * @param array       $line   Pushed line.
	 * @param string      $field  `subtotal` or `total`.
	 * @param string|null $status The tax status the line is restored with, if any.
	 */
	private static function stored_money( array $view, array $line, string $field, ?string $status = null ): string {
		list( $stored_qty, $pushed_qty ) = self::quantities( $view, $line );
		$scale                           = $pushed_qty === $stored_qty || $stored_qty <= 0 ? 1.0 : $pushed_qty / $stored_qty;
		$plain                           = 1.0 === $scale ? (string) $view['item']->{'get_' . $field}() : wc_format_decimal( (float) $view['item']->{'get_' . $field}() * $scale );
		$from                            = self::stored_location( $view );
		$gross                           = (float) $plain + array_sum( \WC_Tax::calc_tax( (float) $plain, self::line_rates( array( 'loc' => $from ) + $view, $line, $status ), false ) );
		$at                              = $view['loc'] && ! $view['exempt'] ? wc_format_decimal( $gross - array_sum( \WC_Tax::calc_tax( $gross, self::line_rates( $view, $line, $status ), true ) ) ) : $plain;
		return abs( Money::minor( $at ) - Money::minor( $plain ) ) <= 1 ? $plain : $at;
	}

	/**
	 * The location a stored line's money was taxed at (the stored order's, tax_location() with no push) in a tax-inclusive store, else empty.
	 *
	 * @param array $view Line view of a stored line.
	 */
	private static function stored_location( array $view ): array {
		return $view['loc'] ? self::tax_location( $view['item']->get_order() ? $view['item']->get_order() : null, array(), 0 ) : array();
	}

	/**
	 * Whether the sale is VAT exempt as stored or as pushed (the last `is_vat_exempt` entry), read as judge_taxes() reads it.
	 *
	 * @param \WC_Order|null $stored  The stored order; null on create.
	 * @param array          $forward The forward payload.
	 */
	private static function exempt( ?\WC_Order $stored, array $forward ): bool {
		$at = array_filter( (array) ( $forward['meta_data'] ?? array() ), static fn( $entry ) => 'is_vat_exempt' === Meta_Entry::key( $entry ) );
		$at = $at ? Meta_Entry::value( end( $at ) ) : '';
		return ( null !== $stored && wc_string_to_bool( (string) $stored->get_meta( 'is_vat_exempt' ) ) ) || ( is_scalar( $at ) && wc_string_to_bool( (string) $at ) );
	}

	/**
	 * Put a line's price back: pos_data to the reference with $set merged in (dropped on a stored line with no
	 * reference), the money to the stored line's at the pushed quantity, or on a new line to the reference price
	 * (ex tax, as wc/v3 prices the catalogue, so a per-store price is not lost to it; none without a reference);
	 * a rebound loses its id, so wc/v3 creates it as a line of the new product (remove_rebound() drops the stored one).
	 *
	 * @param array      $line Pushed line.
	 * @param array      $view Line view.
	 * @param array|null $ref  Reference price and regular price.
	 * @param array      $set  Further pos_data keys to write.
	 */
	private static function restore_line( array $line, array $view, ?array $ref, array $set ): array {
		unset( $line['subtotal'], $line['total'] );
		if ( $view['rebound'] ) {
			unset( $line['id'] );
		}
		if ( null !== $view['item'] ) {
			foreach ( array( 'subtotal', 'total' ) as $field ) {
				$line[ $field ] = self::stored_money( $view, $line, $field, $set['tax_status'] ?? null );
			}
		} elseif ( null !== $ref && null !== self::product( $view ) ) {
			$line['subtotal'] = self::new_line_money( $view, $line, $ref[0], $set['tax_status'] ?? null );
			$line['total']    = $line['subtotal'];
		}
		$set += null === $ref ? array() : array_combine( array( 'price', 'regular_price' ), $ref );
		foreach ( $view['pos_at'] as $k ) {
			$raw   = Meta_Entry::value( $line['meta_data'][ $k ] );
			$value = array_merge( (array) ( self::POS_DATA === Meta_Entry::key( $line['meta_data'][ $k ] ) ? Meta_Normalizer::decode_to_array( $raw ) : $view['kept'] ), $set );
			$line['meta_data'][ $k ] = array_merge( (array) $line['meta_data'][ $k ], array( 'key' => self::POS_DATA ), array( 'value' => is_string( $raw ) ? wp_json_encode( $value ) : $value ) );
			if ( null !== $view['item'] && null === $ref ) {
				unset( $line['meta_data'][ $k ] );
			}
		}
		if ( null !== $view['item'] && null === $ref && $view['pos_at'] ) {
			$line['meta_data'] = array_values( $line['meta_data'] );
		}
		return $line;
	}

	/**
	 * Append wc/v3's removal marker for a restored rebound's stored line, so the line is replaced, not kept beside the new one.
	 *
	 * @param array $forward The forward payload.
	 * @param array $view    Line view.
	 */
	private static function remove_rebound( array $forward, array $view ): array {
		$forward['line_items'] = array_merge( $forward['line_items'], $view['rebound'] ? array( array_combine( array( 'id', 'product_id' ), array( $view['rebound'], null ) ) ) : array() );
		return $forward;
	}

	/**
	 * Compare two money values in minor units at the store's price decimals; null (no signal) when either is not numeric.
	 *
	 * @param mixed $a A money value.
	 * @param mixed $b A money value.
	 */
	private static function cmp( $a, $b ): ?int {
		return is_numeric( $a ) && is_numeric( $b ) ? Money::minor( $a ) <=> Money::minor( $b ) : null;
	}

	/**
	 * Whether pushed money is its model rounded to whole minor units, compared unrounded (half a unit either way), and no further.
	 *
	 * @param int|string|float $pushed Pushed money.
	 * @param int|string|float $model  The money the line is judged against.
	 */
	private static function rounds_to( $pushed, $model ): bool {
		return abs( ( (float) $pushed - (float) $model ) * 10 ** wc_get_price_decimals() ) <= 0.5 + 1e-6;
	}

	/**
	 * Whether a pushed line is a removal marker: removing a line needs no permission.
	 *
	 * @param string $key  The forward's line collection.
	 * @param array  $line Pushed line.
	 */
	private static function is_removal( string $key, array $line ): bool {
		$field = array(
			'line_items'     => 'product_id',
			'fee_lines'      => 'name',
			'shipping_lines' => 'method_id',
		)[ $key ];
		return ( array_key_exists( $field, $line ) && null === $line[ $field ] ) || ( 'line_items' === $key && 0 === ( $line['quantity'] ?? null ) );
	}

	/**
	 * The stored item a pushed line names by id, when it is of the given class.
	 *
	 * @param \WC_Order|null $stored The stored order.
	 * @param array          $line   Pushed line.
	 * @param string         $class  Expected item class.
	 */
	private static function stored_item( ?\WC_Order $stored, array $line, string $class ): ?\WC_Order_Item {
		$item = null !== $stored && is_numeric( $line['id'] ?? null ) ? $stored->get_item( (int) $line['id'] ) : null;
		return $item instanceof $class ? $item : null;
	}

	/**
	 * The product a line view names, or null.
	 *
	 * @param array $view Line view.
	 */
	private static function product( array $view ): ?\WC_Product {
		$product = $view['pid'] > 0 ? wc_get_product( $view['vid'] > 0 ? $view['vid'] : $view['pid'] ) : null;
		return $product instanceof \WC_Product ? $product : null;
	}

	/**
	 * A judge's result: one entry per refused permission, in registry order.
	 *
	 * @param array $forward The forward payload.
	 * @param array $refused Refused permissions as keys.
	 * @param bool  $paid    Whether the stored sale carries a payment.
	 */
	private static function result( array $forward, array $refused, bool $paid ): array {
		$messages = array(
			self::DISCOUNTS    => array( 'wcpos_discount_not_permitted', __( 'You are not allowed to give discounts.', 'woocommerce-pos' ) ),
			self::PRICES       => array( 'wcpos_price_not_permitted', __( 'You are not allowed to change prices.', 'woocommerce-pos' ) ),
			self::CUSTOM_LINES => array( 'wcpos_custom_line_not_permitted', __( 'You are not allowed to add custom items, fees or shipping.', 'woocommerce-pos' ) ),
			self::TAXES        => array( 'wcpos_tax_not_permitted', __( 'You are not allowed to change tax.', 'woocommerce-pos' ) ),
		);
		$entries  = array();
		foreach ( array_intersect( self::REGISTRY_ORDER, array_keys( $refused ) ) as $cap ) {
			$entries[] = array(
				'permission' => $cap,
				'code'       => $messages[ $cap ][0],
				'message'    => $messages[ $cap ][1],
				'kept'       => $paid,
			);
		}
		return array(
			'forward' => $forward,
			'refused' => $entries,
		);
	}

	/**
	 * Judge the requested coupon lines against the stored ones.
	 *
	 * @param \WC_Order|null $stored  The order as stored before this push; null on create.
	 * @param array          $forward The shaped forward payload.
	 * @param bool           $paid    Whether the stored sale carries a payment.
	 * @param int            $create_store Unused: coupons are judged without the store; keeps the judges' signature uniform for judge().
	 * @return array{forward: array, refused: list<array{permission: string, code: string, message: string, kept: bool}>}
	 */
	public static function judge_coupons( ?\WC_Order $stored, array $forward, bool $paid, int $create_store = 0 ): array {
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
