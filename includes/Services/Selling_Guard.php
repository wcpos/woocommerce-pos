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
use WCPOS\WooCommercePOS\Services\Selling\Line_Port;
use WCPOS\WooCommercePOS\Services\Selling\Tax_State;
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

	/**
	 * The smallest fractional quantity a line may be moved to or from without both DISCOUNTS and PRICES. Below it, rounding at six
	 * places no longer tells a moved line from an unmoved one; at 0.001 the largest per-unit gain is 0.000505 (hand check of
	 * 2026-12-10, #2986 R2).
	 */
	private const QTY_FLOOR = 0.001;

	/** The line meta holding the app's price, regular price and tax status. */
	private const POS_DATA = '_woocommerce_pos_data';

	/**
	 * Refuse money that is not a plain decimal, then judge in two phases: Phase 1 judges tax and builds one Tax_State;
	 * Phase 2 judges coupons, prices and custom lines at it, each on the forward the previous one returned.
	 *
	 * @param \WC_Order|null $stored  The order as stored before this push; null on create.
	 * @param array          $forward The shaped forward payload.
	 * @param bool           $paid    Whether the stored sale carries a payment.
	 * @param int            $create_store On a create, the till store the sale is stamped with (the forward's `_pos_store` is stripped).
	 * @return array{forward: array, refused: list<array{permission: string, code: string, message: string, kept: bool}>, corrections: list<array{item: string, quantity: string, permissions: list<string>, refused: string, kept: string}>}|\WP_Error
	 */
	public static function judge( ?\WC_Order $stored, array $forward, bool $paid, int $create_store = 0 ) {
		$invalid = self::invalid_money( $forward );
		if ( null !== $invalid ) {
			return $invalid;
		}
		$judged  = self::judge_taxes( $stored, $forward, $paid, $create_store );
		$state   = $judged['state'];
		$entries = array();
		$corrections = array();
		foreach ( array( 'judge_coupons', 'judge_prices', 'judge_custom_lines', null ) as $judge ) {
			$forward = $judged['forward'];
			$entries = array_column( $judged['refused'], null, 'permission' ) + $entries;
			$corrections = array_merge( $corrections, $judged['corrections'] ?? array() );
			$judged  = null === $judge ? null : self::$judge( $stored, $forward, $paid, $state, $create_store );
			if ( is_wp_error( $judged ) ) {
				return $judged;
			}
		}
		return array(
			'forward' => $forward,
			'refused' => array_values( array_filter( array_replace( array_fill_keys( self::REGISTRY_ORDER, null ), $entries ) ) ),
			'corrections' => $corrections,
		);
	}

	/**
	 * Judge the product lines' prices against the price and discount permissions; result as judge().
	 *
	 * @param \WC_Order|null $stored  The stored order; null on create.
	 * @param array          $forward The shaped forward payload.
	 * @param bool           $paid    Whether the stored sale carries a payment.
	 * @param Tax_State      $state   The sale's tax state (judge()).
	 * @param int            $create_store The till store on a create (judge()).
	 * @return array{forward: array, refused: list<array{permission: string, code: string, message: string, kept: bool}>, corrections: list<array{item: string, quantity: string, permissions: list<string>, refused: string, kept: string}>}|\WP_Error A line whose net would move with its quantity (line_model()) is a 422 on an open sale.
	 */
	public static function judge_prices( ?\WC_Order $stored, array $forward, bool $paid, Tax_State $state, int $create_store = 0 ) {
		$corrections = array();
		$refused = array();
		$store   = self::store_id( $stored, $create_store );
		$recalc  = self::recalc( $stored, $forward );
		// A stored coupon and no coupon_lines: a total within one unit of the stored one on an unchanged line is kept as stored.
		$penny   = null !== $stored && array() !== $stored->get_coupons() && array() === ( $forward['coupon_lines'] ?? array() );
		$lines   = current_user_can( self::PRICES ) && current_user_can( self::DISCOUNTS ) ? array() : (array) ( $forward['line_items'] ?? array() );
		foreach ( $lines as $i => $line ) {
			$view = self::line_view( $stored, $line, $store, $state );
			$ref  = null !== $view && $view['pid'] > 0 ? self::reference( $view ) : null;
			if ( null === $view || $view['pid'] <= 0 || ( null === $view['item'] && null === $ref ) ) {
				continue;
			}
			if ( $penny && null !== $view['item'] && is_numeric( $line['total'] ?? null ) && 1 === count( array_unique( self::quantities( $view, $line ), SORT_REGULAR ) )
				&& abs( (float) $line['total'] - (float) $view['item']->get_total() ) <= 10 ** -$state->dp() + 1e-9 ) {
				$forward['line_items'][ $i ]['total'] = (string) $view['item']->get_total();
				$line                                 = array_diff_key( $forward['line_items'][ $i ], array( 'total' => true ) );
			}
			$needs    = self::price_needs( $view, $line, $ref, false, $recalc );
			$missing  = array_filter( array_keys( $needs ), static fn( $cap ) => ! current_user_can( $cap ) );
			$refused += array_fill_keys( $missing, true );
			$error    = $missing && ! $paid ? self::net_changed( $line, array_intersect_key( $needs, array_flip( $missing ) ) ) : null;
			if ( null !== $error ) {
				return $error;
			}
			if ( $missing && ! $paid ) {
				$forward['line_items'][ $i ] = self::restore_line( $line, $view, $ref, array() );
				$amount = is_numeric( $lines[ $i ]['total'] ?? null ) ? $lines[ $i ]['total'] : ( $line['subtotal'] ?? null );
				if ( is_numeric( $amount ) && 0 !== self::cmp( $amount, $forward['line_items'][ $i ]['total'] ) ) {
					$item = $view['item'] ?? self::product( $view );
					$corrections[] = array(
						'item'        => $item ? $item->get_name() : '',
						'quantity'    => self::qty( $line['quantity'] ?? $view['qty'] ),
						'permissions' => array_values( $missing ),
						'refused'     => (string) $amount,
						'kept'        => (string) $forward['line_items'][ $i ]['total'],
					);
				}
				$forward                     = self::remove_rebound( $forward, $view );
			}
		}
		return self::result( $forward, $refused, $paid ) + array( 'corrections' => $corrections );
	}

	/**
	 * Judge custom items, fees and shipping against the custom lines permission; result as judge().
	 *
	 * @param \WC_Order|null $stored  The stored order; null on create.
	 * @param array          $forward The shaped forward payload.
	 * @param bool           $paid    Whether the stored sale carries a payment.
	 * @param Tax_State      $state   The sale's tax state (judge()).
	 * @param int            $create_store The till store on a create (judge()).
	 * @return array|\WP_Error As judge_prices().
	 */
	public static function judge_custom_lines( ?\WC_Order $stored, array $forward, bool $paid, Tax_State $state, int $create_store = 0 ) {
		$refused = false;
		$store   = self::store_id( $stored, $create_store );
		// The app writes one cash rounding fee per sale, on the leg that settles it: count the stored ones the push keeps.
		$gone    = array_map( 'intval', array_column( array_filter( (array) ( $forward['fee_lines'] ?? array() ), static fn( $line ) => is_array( $line ) && self::is_removal( 'fee_lines', $line ) ), 'id' ) );
		$rounds  = $stored ? count( array_filter( $stored->get_fees(), static fn( $fee ) => ! in_array( $fee->get_id(), $gone, true ) && is_array( ( (array) Meta_Normalizer::decode_to_array( $fee->get_meta( self::POS_DATA ) ) )['rounding'] ?? null ) ) ) : 0;
		foreach ( current_user_can( self::CUSTOM_LINES ) ? array() : array( 'line_items', 'fee_lines', 'shipping_lines' ) as $key ) {
			foreach ( (array) ( $forward[ $key ] ?? array() ) as $i => $line ) {
				if ( 'line_items' === $key ) {
					$view  = self::line_view( $stored, $line, $store, $state );
					$item  = $view['item'] ?? null;
					$ref   = null !== $item ? self::reference( $view ) : null;
					$needs = null !== $item && 0 === $view['pid'] ? self::price_needs( $view, $line, $ref, true ) : array();
					// A new line naming a product that does not resolve is stored by wc/v3 as a custom item.
					if ( null === $view || ( 0 !== $view['pid'] && ( null !== $item || null !== self::product( $view ) ) ) || ( null !== $item && ! $needs ) ) {
						continue;
					}
					$error = $paid ? null : self::net_changed( $line, $needs );
					if ( null !== $error ) {
						return $error;
					}
				} elseif ( ! is_array( $line ) || self::is_removal( $key, $line ) ) {
					continue;
				} else {
					$item = self::stored_item( $stored, $line, 'fee_lines' === $key ? \WC_Order_Item_Fee::class : \WC_Order_Item_Shipping::class );
					// The stored tip fee is the payment ledger's line, not a cashier's (decision Q5).
					if ( null !== $item && ( '' !== (string) $item->get_meta( Ledger::TIP_FEE_META_KEY )
						|| 0 === self::cmp( $line['total'] ?? $item->get_total(), $item->get_total() ) ) ) {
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
	 * @return array Result as judge(), with `state`: the sale's Tax_State, built once from the stored order and the judged forward.
	 */
	public static function judge_taxes( ?\WC_Order $stored, array $forward, bool $paid, int $create_store = 0 ): array {
		if ( current_user_can( self::TAXES ) ) {
			return array( 'state' => self::tax_state( $stored, $forward, $create_store ) ) + self::result( $forward, array(), $paid );
		}
		$refused = false;
		$store   = self::store_id( $stored, $create_store );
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
		$state = self::tax_state( $stored, $forward, $create_store );
		foreach ( (array) ( $forward['line_items'] ?? array() ) as $i => $line ) {
			$view = self::line_view( $stored, $line, $store, $state );
			// A new custom item's tax fields come with adding it.
			if ( null === $view || ( null === $view['item'] && 0 === $view['pid'] ) || ! self::tax_moved( $view, $line ) ) {
				continue;
			}
			$refused = true;
			if ( ! $paid ) {
				list( $class, $status ) = self::tax_refs( $view );
				// A new line, a rebound or a variation takes the reference class too: wc/v3 would set the global product's.
				$line['tax_class'] = $class;
				// The line goes back to its stored money, or a new line to the app's money at its reference (restore_line()).
				$forward['line_items'][ $i ] = self::restore_line( $line, $view, self::reference( $view ), array( 'tax_status' => $status ) );
				$forward                     = self::remove_rebound( $forward, $view );
			}
		}
		return array( 'state' => $state ) + self::result( $forward, $refused ? array( self::TAXES => true ) : array(), $paid );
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
	 * The product wc/v3 binds a pushed line item to (get_product_id(), then wc_get_product()), or null when
	 * none resolves. A forwarded `sku` takes precedence, including the non-resolving sentinel on misc lines.
	 * Without a sku, wc/v3 uses the integer variation id when nonzero, otherwise the integer product id.
	 *
	 * @param array $line Pushed line item.
	 */
	private static function bound_product( array $line ): ?\WC_Product {
		if ( ! empty( $line['sku'] ) && is_string( $line['sku'] ) ) {
			$id = wc_get_product_id_by_sku( $line['sku'] );
		} else {
			$product_id   = is_numeric( $line['product_id'] ?? null ) ? (int) $line['product_id'] : 0;
			$variation_id = is_numeric( $line['variation_id'] ?? null ) ? (int) $line['variation_id'] : 0;
			$id           = ! empty( $variation_id ) ? $variation_id : $product_id;
		}
		$product = $id ? wc_get_product( $id ) : null;
		return $product instanceof \WC_Product ? $product : null;
	}

	/**
	 * A pushed line item as the judges see it, or null for a removal marker or a line with no product id.
	 * A stored line rebound to another product that resolves is seen as a new line of that product; `rebound` keeps the stored id.
	 *
	 * @param \WC_Order|null $stored The stored order.
	 * @param mixed          $line   Pushed line item.
	 * @param int            $store  The store the sale is made at (store_id()).
	 * @param Tax_State|null $state  The sale's tax state.
	 * @return array{item: ?\WC_Order_Item_Product, pid: int, vid: int, rebound: int, qty: int|float|null, pos_at: array<int|string>, push: ?array, kept: ?array, store: int, state: ?Tax_State}|null
	 */
	private static function line_view( ?\WC_Order $stored, $line, int $store, ?Tax_State $state = null ): ?array {
		if ( ! is_array( $line ) || self::is_removal( 'line_items', $line ) ) {
			return null;
		}
		$item = self::stored_item( $stored, $line, \WC_Order_Item_Product::class );
		$item = $item instanceof \WC_Order_Item_Product ? $item : null;
		$qty  = $item ? $item->get_quantity() : null;
		$was  = $item ? $item->get_id() : 0;

		$product = self::bound_product( $line );
		if ( $product ) {
			$pid = $product->is_type( 'variation' ) ? (int) $product->get_parent_id() : (int) $product->get_id();
			$vid = $product->is_type( 'variation' ) ? (int) $product->get_id() : 0;
			if ( $item && ( $pid !== (int) $item->get_product_id() || $vid !== (int) $item->get_variation_id() ) ) {
				$item = null;
			}
		} elseif ( $item ) {
			// A deleted product does not resolve, so wc/v3 leaves the item as stored.
			$pid = (int) $item->get_product_id();
			$vid = (int) $item->get_variation_id();
		} else {
			$pid = is_numeric( $line['product_id'] ?? null ) ? (int) $line['product_id'] : null;
			$vid = is_numeric( $line['variation_id'] ?? null ) ? (int) $line['variation_id'] : 0;
		}
		$kept = $item ? current( array_filter( $item->get_meta_data(), static fn( $meta ) => self::POS_DATA === $meta->key ) ) : false;
		$view = array(
			'item'    => $item,
			'pid'     => $pid,
			'vid'     => $vid,
			'rebound' => $item ? 0 : $was,
			'qty'     => $qty,
			'pos_at'  => array(),
			'push'    => null,
			'kept'    => $kept ? Meta_Normalizer::decode_to_array( $kept->value ) : null,
			'store'   => $store,
			'state'   => $state,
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
	 * The money is judged against line_model(): a sign flip by its candidates; a stored line pushed at quantity 0 needs both
	 * permissions (`w1`) unless its subtotal and total are both 0, coupons or not; from stored quantity 0 only (ii) is open, and
	 * with no reference the line needs both (`w1`). On a stored line whose quantity changes, a field the push omits is judged
	 * as the stored value it keeps, and any need it raises is a `w1`: a 422, never a put-back.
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
		// A price or regular price the push does not carry, on a line with none stored, is the reference's: wc/v3 prices it so.
		$price   = $view['push']['price'] ?? $fall['price'] ?? $ref[0] ?? null;
		$regular = $view['push']['regular_price'] ?? $fall['regular_price'] ?? $ref[1] ?? null;
		$dropped = null !== $fall && $view['pos_at'] && array_diff_key( array_intersect_key( (array) $fall, array_flip( array( 'price', 'regular_price' ) ) ), (array) $view['push'] ); // A supplied pos_data that drops the stored price unmarks the sale.
		if ( null !== $ref ) {
			$top = 1 === self::cmp( $ref[1], $ref[0] ) ? $ref[1] : $ref[0];
			if ( $dropped || 0 !== self::cmp( $regular, $ref[1] ) || 1 === self::cmp( $price, $top ) || ( $any && 0 !== self::cmp( $price, $ref[0] ) ) ) {
				$needs[ self::PRICES ] = true;
			}
			if ( -1 === self::cmp( $price, $ref[0] ) ) {
				$needs[ $any ? self::PRICES : self::DISCOUNTS ] = true;
			}
		}
		// The money against line_model(); a coupon's share sits in the total, so then only the subtotal (not at quantity 0).
		$model = self::line_model( $view, $line, $price, $ref );
		if ( null !== $model && ( $model['floor'] || $model['refuse'] ) ) {
			return array_fill_keys( array( self::PRICES, self::DISCOUNTS ), $model['floor'] ? 'floor' : 'w1' );
		}
		list( $both, $pin, $passed ) = array( array( self::PRICES, self::DISCOUNTS ), array(), false );
		foreach ( null === $model ? array() : ( $coupons && ! $model['strict'] ? array( 'subtotal' ) : array( 'subtotal', 'total' ) ) as $field ) {
			list( $want, $unit, $anchored, $open ) = $model[ $field ];
			// A field the push omits on a quantity edit keeps its stored value (wc/v3 sets only what is sent): judged as that, refuse-only.
			$held  = ! isset( $line[ $field ] ) && isset( $model['held'][ $field ] );
			$value = $held ? $model['held'][ $field ] : ( $line[ $field ] ?? null );
			// A pushed total equal to its pushed subtotal, which passed, on a stored line is never a discount.
			if ( null === $value || ( 'total' === $field && $passed && null !== $view['item'] && ! $model['strict'] && isset( $line['subtotal'] ) && ! $held
				&& self::same( $value, $line['subtotal'], $model['rp'] ) ) ) {
				continue;
			}
			$fit   = null === $unit || self::same( (float) $value / $model['qty'], $unit, $model['rp'] );
			$mark  = $held || $model['strict'] || ( $anchored && null !== $ref ) ? 'w1' : true;
			$off   = (float) $value - ( $open ?? $want );
			$add   = array();
			$first = false;
			if ( $model['strict'] ) {
				$add = self::same( $value, $want, $model['rp'] ) ? array() : $both; // Quantity 0: no money.
			} elseif ( null !== $open && self::same( $value, $open, $model['rp'] ) ) {
				$add = array(); // The unmoved candidate (ii).
			} elseif ( $model['pick'] && self::same( $value, $want, $model['rp'] ) && ( $fit || null === $open ) ) {
				// The anchored candidate (i), always open: a fractional quantity at it must still keep the stored per-unit net; when
				// it does not and (ii) is open, a miss against (ii) (below).
				$add   = $fit ? array() : $both;
				$first = true;
			} elseif ( abs( $off ) * 10 ** $model['rp'] > $model['tol'] + ( $model['tol'] ? 1e-6 : 0 ) ) {
				// A miss is judged against (ii) when it is open, and put back to it; else against (i).
				$add  = array( $off > 0 || $any ? self::PRICES : self::DISCOUNTS );
				$mark = $held || null === $open ? $mark : true;
			}
			$passed = ! $add;
			foreach ( $add as $cap ) {
				// An omitted field's need stays a 422 whatever the other field adds.
				$pin[ $cap ]   = $held || ! empty( $pin[ $cap ] );
				$needs[ $cap ] = $pin[ $cap ] ? 'w1' : ( $first ? $needs[ $cap ] ?? $mark : $mark );
			}
		}
		return $needs;
	}

	/**
	 * What a line's money is judged against, per field [value, per-unit net to keep or null, anchored, unmoved candidate or
	 * null], rp = max(dp + 2, 6) the app's rounding precision. A stored line with no reference, or at its stored price and tax,
	 * with both quantities non-zero (a sign flip included): its stored money exactly; at another quantity the stored per-unit
	 * net scaled with the signed quantities (i, anchored; a fractional |q| must also keep that per-unit net), and P at the new
	 * quantity (ii) too when the stored money is P's at the stored one; below QTY_FLOOR on |q| a `floor`. A stored line pushed
	 * at quantity 0: `strict`, both fields 0. From stored quantity 0: with a reference at its stored price and tax only (ii),
	 * exactly; with no reference `refuse`. `held`: on a stored line whose quantity changes, the stored money wc/v3 keeps for a
	 * field the push omits. Any other line: Line_Port at its price, within one unit. Null with no price.
	 *
	 * @param array      $view  Line view.
	 * @param array      $line  Pushed line.
	 * @param mixed      $price The line's pushed price, else its stored or reference price.
	 * @param array|null $ref   Reference price and regular price.
	 */
	private static function line_model( array $view, array $line, $price, ?array $ref ): ?array {
		$state = $view['state'];
		$rp    = max( $state->dp() + 2, 6 );
		$item  = $view['item'];
		// wc/v3 keeps an omitted quantity on a stored line, including a rebound; on a new line it uses 1.
		$qty   = self::qty( $line['quantity'] ?? $view['qty'] );
		$model = array_combine( array( 'rp', 'tol', 'pick', 'floor', 'qty', 'strict', 'refuse', 'held' ), array( $rp, 1.0, false, false, (float) $qty, false, false, array() ) );
		if ( null !== $item ) {
			list( $q_s, $q_p ) = self::quantities( $view, $line );
			$kept_p            = self::num( $view['kept']['price'] ?? null );
			$unmoved           = null === $ref || ( ! self::tax_moved( $view, $line ) && self::num( $view['push']['price'] ?? $view['kept']['price'] ?? null ) === $kept_p );
			// On a quantity edit wc/v3 keeps a money field the push omits (prepare_line_items() sets only what is sent).
			$model['held'] = $q_s !== $q_p ? array_combine( array( 'subtotal', 'total' ), array( (float) $item->get_subtotal(), (float) $item->get_total() ) ) : array();
			if ( 0.0 === $q_p || ( 0.0 === $q_s && null === $ref ) ) {
				// Quantity 0: no money. From quantity 0 with no reference: no unit to carry and no price to port, refused.
				return array_merge( $model, array_fill_keys( array( 'subtotal', 'total' ), array( 0.0, null, false, null ) ), array_combine( array( 'strict', 'refuse' ), array( 0.0 === $q_p, 0.0 !== $q_p ) ) );
			}
			if ( 0.0 === $q_s && $unmoved && null !== $kept_p ) {
				// From quantity 0 at the stored price and tax: only (ii), P at the pushed quantity, exactly.
				$open = (float) Line_Port::money( $state, $kept_p, $q_p, ...self::line_tax( $view, $line ) );
				return array_merge( $model, array( 'tol' => 0.0 ), array_fill_keys( array( 'subtotal', 'total' ), array( $open, null, false, $open ) ) );
			}
			// Signed quantities, a flip included: a return line is judged as a sale line is, on |q|.
			if ( 0.0 !== $q_s && $unmoved ) {
				$min   = min( abs( $q_s ), abs( $q_p ) );
				$whole = floor( abs( $q_s ) ) === abs( $q_s ) && floor( abs( $q_p ) ) === abs( $q_p ) && $min >= 1;
				$model = array_merge( $model, array_combine( array( 'tol', 'pick', 'floor', 'qty' ), array( 0.0, $q_s !== $q_p, ! $whole && $q_s !== $q_p && $min < self::QTY_FLOOR, $q_p ) ) );
				$port  = null !== $ref && null !== $kept_p && $q_s !== $q_p ? static fn( $q ) => Line_Port::money( $state, $kept_p, $q, ...self::line_tax( $view, $line ) ) : null;
				foreach ( array( 'subtotal', 'total' ) as $field ) {
					$stored = (float) $item->{'get_' . $field}();
					$unit   = Line_Port::round_half_up( $stored / $q_s, $rp );
					// At another quantity (i), the stored per-unit net scaled, is always open; (ii), P at it, only when unmoved.
					$open            = null !== $port && self::same( $stored, $port( $q_s ), $rp ) ? (float) $port( $q_p ) : null;
					$model[ $field ] = $q_s === $q_p ? array( $stored, null, false, null ) : array( Line_Port::round_half_up( $unit * $q_p, $rp ), $whole ? null : $unit, true, $open );
				}
				return $model;
			}
		}
		if ( null === self::num( $price ) || ( null === $item && null === self::product( $view ) ) ) {
			return null;
		}
		$money = (float) Line_Port::money( $state, self::num( $price ), $qty, ...self::line_tax( $view, $line ) );
		return array_merge( $model, array_fill_keys( array( 'subtotal', 'total' ), array( $money, null, false, null ) ) );
	}

	/**
	 * Whether two money values are equal once rounded half up at $rp places, compared as fixed strings.
	 *
	 * @param mixed $a  A money value.
	 * @param mixed $b  A money value.
	 * @param int   $rp The rounding precision.
	 */
	private static function same( $a, $b, int $rp ): bool {
		return number_format( Line_Port::round_half_up( (float) $a, $rp ), $rp, '.', '' ) === number_format( Line_Port::round_half_up( (float) $b, $rp ), $rp, '.', '' );
	}

	/**
	 * The line's effective tax class and status, the ones calculate_taxes() will use: as pushed, else its reference.
	 *
	 * @param array       $view   Line view.
	 * @param array       $line   Pushed line.
	 * @param string|null $status The tax status the line is restored with, if any.
	 * @return array{0: string, 1: string}
	 */
	private static function line_tax( array $view, array $line, ?string $status = null ): array {
		list( $class, $ref ) = self::tax_refs( $view );
		$class               = isset( $line['tax_class'] ) && is_scalar( $line['tax_class'] ) ? (string) $line['tax_class'] : $class;
		return array( $class, $status ?? ( is_string( $view['push']['tax_status'] ?? null ) ? $view['push']['tax_status'] : $ref ) );
	}

	/**
	 * The sale's Tax_State at the location WooCommerce taxes the saved sale at (get_taxable_location(), so Orders::get_tax_location() and Pro's store
	 * address apply): the stored order, or on a create a POS order at the till store, with the push's addresses, tax basis and VAT exemption.
	 *
	 * @param \WC_Order|null $stored       The stored order; null on create.
	 * @param array          $forward      The forward payload.
	 * @param int            $create_store The till store on a create.
	 */
	private static function tax_state( ?\WC_Order $stored, array $forward, int $create_store ): Tax_State {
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
		$at = array_filter( (array) ( $forward['meta_data'] ?? array() ), static fn( $entry ) => in_array( Meta_Entry::key( $entry ), array( '_woocommerce_pos_tax_based_on', 'is_vat_exempt' ), true ) );
		foreach ( $at as $entry ) {
			$basis = Meta_Entry::value( $entry );
			$probe->update_meta_data( Meta_Entry::key( $entry ), is_scalar( $basis ) ? (string) $basis : '' );
		}
		$basis = (string) $probe->get_meta( '_woocommerce_pos_tax_based_on' );
		/** This filter is documented in WooCommerce's WC_Abstract_Order::calculate_taxes(). */
		$exempt = (bool) apply_filters( 'woocommerce_order_is_vat_exempt', 'yes' === $probe->get_meta( 'is_vat_exempt' ), $probe ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce's own hook.
		return new Tax_State( $probe->get_taxable_location(), '' === $basis && null === $stored ? self::store_basis( $create_store ) : $basis, $exempt, wc_prices_include_tax(), wc_get_price_decimals() );
	}

	/**
	 * A money value as a plain decimal string with no trailing zeros, or null when plain() refuses it.
	 *
	 * @param mixed $value A price or quantity.
	 */
	private static function num( $value ): ?string {
		$plain = self::plain( $value, true );
		return null === $plain ? null : wc_format_decimal( $plain, false, true );
	}

	/**
	 * A pushed line quantity as a signed plain decimal string (a return line is negative); '1' when missing or not plain(), -0 as 0.
	 *
	 * @param mixed $value The pushed quantity.
	 */
	private static function qty( $value ): string {
		$plain = self::plain( $value, true, true );
		$qty   = null === $plain ? '1' : wc_format_decimal( $plain, false, true );
		return 0.0 === (float) $qty ? '0' : $qty;
	}

	/**
	 * A money input as a plain decimal string, or null: an int (>= 0 unless $signed), a string of digits with an optional
	 * fraction (a leading minus when $signed), and with $floats a finite float (>= 0 unless $signed), written at ten
	 * decimals, trimmed; -0.0 reads as 0.
	 *
	 * @param mixed $value  The pushed value.
	 * @param bool  $floats Whether a float is read (a price or a quantity: the app may send a JSON number).
	 * @param bool  $signed Whether a negative value is allowed (a line's quantity, subtotal and total, a fee or shipping total).
	 */
	private static function plain( $value, bool $floats, bool $signed = false ): ?string {
		if ( is_float( $value ) && $floats && is_finite( $value ) && ( $signed || $value >= 0 ) ) {
			$value = rtrim( rtrim( sprintf( '%.10F', $value ), '0' ), '.' );
			$value = '-0' === $value ? '0' : $value; // -0.0, or a negative too small to write, reads as 0.
		} elseif ( is_int( $value ) && ( $signed || $value >= 0 ) ) {
			return (string) $value;
		}
		return is_string( $value ) && preg_match( $signed ? '/^-?\d+(\.\d+)?$/' : '/^\d+(\.\d+)?$/', $value ) ? $value : null;
	}

	/**
	 * A 422 for the first pushed money value that is not a plain decimal (plain()), for every caller: a line's subtotal
	 * and total and its quantity (signed: a return line), its pos_data price and regular price (>= 0; floats read with the
	 * quantity), a fee's or shipping line's total (signed).
	 *
	 * @param array $forward The forward payload.
	 */
	private static function invalid_money( array $forward ): ?\WP_Error {
		$checks = array();
		foreach ( array( 'line_items', 'fee_lines', 'shipping_lines' ) as $key ) {
			foreach ( (array) ( $forward[ $key ] ?? array() ) as $i => $line ) {
				if ( ! is_array( $line ) || self::is_removal( $key, $line ) ) {
					continue;
				}
				$fields = 'line_items' === $key ? array( 'subtotal', 'total' ) : array( 'total' );
				foreach ( array_intersect_key( $line, array_flip( $fields ) ) as $field => $value ) {
					$checks[ "{$key}[{$i}].{$field}" ] = array( $value, false, true );
				}
				if ( 'line_items' !== $key ) {
					continue;
				}
				$checks += array_key_exists( 'quantity', $line ) ? array( "{$key}[{$i}].quantity" => array( $line['quantity'], true, true ) ) : array();
				foreach ( (array) ( $line['meta_data'] ?? array() ) as $entry ) {
					$data = self::POS_DATA === Meta_Entry::key( $entry ) ? (array) Meta_Normalizer::decode_to_array( Meta_Entry::value( $entry ) ) : array();
					foreach ( array_intersect_key( $data, array_flip( array( 'price', 'regular_price' ) ) ) as $field => $value ) {
						$checks[ "{$key}[{$i}]." . self::POS_DATA . ".{$field}" ] = array( $value, true, false );
					}
				}
			}
		}
		foreach ( $checks as $field => $check ) {
			if ( null === self::plain( ...$check ) ) {
				/* translators: %s: the pushed field, e.g. line_items[0].subtotal */
				return new \WP_Error( 'wcpos_invalid_money', sprintf( __( 'The value of %s is not a plain decimal number.', 'woocommerce-pos' ), $field ), array( 'status' => 422 ) );
			}
		}
		return null;
	}

	/**
	 * The 422 on an open sale for a refused need marked by line_model(): `floor` (a quantity below QTY_FLOOR) or `w1` (a stored
	 * line's anchored per-unit net would change with its quantity); null when no refused need is marked.
	 *
	 * @param array $line  Pushed line.
	 * @param array $needs The refused needs, permission => mark.
	 */
	private static function net_changed( array $line, array $needs ): ?\WP_Error {
		$data = array_combine( array( 'status', 'line' ), array( 422, $line['id'] ?? null ) );
		if ( in_array( 'floor', $needs, true ) ) {
			return new \WP_Error( 'wcpos_line_quantity_floor', __( 'Quantities below 0.001 can only be changed by someone with the Discounts and Prices permissions.', 'woocommerce-pos' ), $data );
		}
		$message = __( 'The tax rate for this sale changed after this item was added, so its price would change with the quantity. Remove the item and add it again, or ask someone with the Discounts or Prices permission to make this change.', 'woocommerce-pos' );
		return in_array( 'w1', $needs, true ) ? new \WP_Error( 'wcpos_line_net_changed', $message, $data ) : null;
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
	 * Put a line's price back: pos_data to the reference with $set merged in (dropped on a stored line with no
	 * reference), the money to the stored line's at the pushed quantity, or on a new line to the reference price
	 * (ex tax, as wc/v3 prices the catalogue, so a per-store price is not lost to it; none without a reference);
	 * a rebound loses its id, so wc/v3 creates it as a line of the new product (remove_rebound() drops the stored one),
	 * with its stored quantity supplied when omitted so wc/v3 does not create it at 1.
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
			if ( ! isset( $line['quantity'] ) ) {
				$line['quantity'] = $view['qty'];
			}
		}
		list( $stored_qty, $qty ) = null !== $view['item'] ? self::quantities( $view, $line ) : array( null, self::qty( $line['quantity'] ?? $view['qty'] ) );
		if ( null !== $view['item'] && ( $qty === $stored_qty || null === $ref ) ) {
			// At another quantity with no reference to price it at, line_model()'s anchored candidate: the stored per-unit net × the quantity.
			$rp = max( $view['state']->dp() + 2, 6 );
			foreach ( array( 'subtotal', 'total' ) as $field ) {
				$stored         = $view['item']->{'get_' . $field}();
				$line[ $field ] = $qty === $stored_qty || 0.0 === $stored_qty * $qty ? (string) $stored : number_format( Line_Port::round_half_up( Line_Port::round_half_up( (float) $stored / $stored_qty, $rp ) * $qty, $rp ), $rp, '.', '' );
			}
		} elseif ( null !== $ref && ( null !== $view['item'] || null !== self::product( $view ) ) ) {
			$line['subtotal'] = Line_Port::money( $view['state'], $ref[0], $qty, ...self::line_tax( $view, $line, $set['tax_status'] ?? null ) );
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
	 * Compare two money values in minor units at the store's price decimals; a value that is not numeric is a change (1).
	 *
	 * @param mixed $a A money value.
	 * @param mixed $b A money value.
	 */
	private static function cmp( $a, $b ): int {
		return is_numeric( $a ) && is_numeric( $b ) ? Money::minor( $a ) <=> Money::minor( $b ) : 1;
	}

	/**
	 * Whether a pushed line is a removal marker: removing a line needs no permission. An int 0 quantity is one only while
	 * the quantity schema stays `integer` (wc/v3 removes the line); relaxed to `number` it is a float 0.0 and the line is kept.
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
		return ( array_key_exists( $field, $line ) && null === $line[ $field ] ) || ( 'line_items' === $key && 0 === ( $line['quantity'] ?? null ) && ! Decimal_Quantities::relaxes_this_request() );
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
	 * @param Tax_State      $state   Unused: coupons are judged without the tax state; the judges' signature is uniform for judge().
	 * @param int            $create_store Unused: coupons are judged without the store; keeps the judges' signature uniform for judge().
	 * @return array{forward: array, refused: list<array{permission: string, code: string, message: string, kept: bool}>}
	 */
	public static function judge_coupons( ?\WC_Order $stored, array $forward, bool $paid, Tax_State $state, int $create_store = 0 ): array {
		if ( ! isset( $forward['coupon_lines'] ) || ! is_array( $forward['coupon_lines'] ) ) {
			return array(
				'forward' => $forward,
				'refused' => array(),
			);
		}

		list( $stored_keys, $stored_codes, $stored_quick ) = self::stored_coupons( $stored );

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
	 * Stored set keys, stored codes, and each stored quick discount's code and intent by code.
	 *
	 * @param \WC_Order|null $stored The stored order.
	 */
	private static function stored_coupons( ?\WC_Order $stored ): array {
		$out = array( array(), array(), array() );
		foreach ( $stored ? $stored->get_coupons() : array() as $item ) {
			$intent   = Quick_Discount::intent_from_item( $item );
			$code_key = Quick_Discount::set_key( $item->get_code(), null );

			$out[0][]             = Quick_Discount::set_key( $item->get_code(), $intent );
			$out[1][ $code_key ] = true;
			if ( null !== $intent ) {
				$out[2][ $code_key ] = array( $item->get_code(), $intent );
			}
		}
		return $out;
	}

	/**
	 * Whether WooCommerce recalculates the line totals for coupons (then only a line's subtotal is judged): the push carries
	 * coupon_lines and every entry resolves, by a stored coupon item's id, by a store coupon's code, or as a quick discount
	 * judge_coupons() passes (the cashier gives discounts, or it is a stored one).
	 *
	 * @param \WC_Order|null $stored  The stored order.
	 * @param array          $forward The forward payload.
	 */
	private static function recalc( ?\WC_Order $stored, array $forward ): bool {
		$lines = $forward['coupon_lines'] ?? null;
		$ids   = array_map( static fn( $item ) => $item->get_id(), $stored ? array_values( $stored->get_coupons() ) : array() );
		$keys  = self::stored_coupons( $stored )[0];
		foreach ( is_array( $lines ) ? $lines : array() as $line ) {
			$id     = is_array( $line ) ? ( $line['id'] ?? null ) : null;
			$code   = is_array( $line ) ? ( $line['code'] ?? null ) : null;
			$named  = is_string( $code ) && '' !== trim( $code );
			$intent = $named ? Quick_Discount::intent_from_line( $line ) : null;
			if ( ! ( ( is_int( $id ) || ( is_string( $id ) && ctype_digit( $id ) ) ) && in_array( (int) $id, $ids, true ) )
				&& ! ( $named && wc_get_coupon_id_by_code( $code ) > 0 )
				&& ! ( is_array( $intent ) && ( current_user_can( self::DISCOUNTS ) || in_array( Quick_Discount::set_key( $code, $intent ), $keys, true ) ) ) ) {
				return false;
			}
		}
		return is_array( $lines ) && array() !== $lines;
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
