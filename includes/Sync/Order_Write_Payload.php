<?php
/**
 * WCPOS order write payload shaping.
 *
 * @package WCPOS\WooCommercePOS\Sync
 */

namespace WCPOS\WooCommercePOS\Sync;

use WC_Order_Item_Product;
use WCPOS\WooCommercePOS\Payments\Contract\Ledger;
use WCPOS\WooCommercePOS\Services\Order_Notes;
use WCPOS\WooCommercePOS\Services\Pos_Order_Audit;
use WCPOS\WooCommercePOS\Services\Quick_Discount;
use WCPOS\WooCommercePOS\Services\Refused_Coupon;
use WCPOS\WooCommercePOS\Services\Tax_Id_Reader;
use WCPOS\WooCommercePOS\Services\Tax_Id_Writer;
use WP_Error;

/**
 * Shapes a POS order document into the body forwarded to the STOCK wc/v3 orders
 * controller.
 *
 * V1 = API\V1\Orders_Controller; V2 = API\V2\Writers\Order_Writer.
 * V1 shapes create_item/update_item through for_create/for_partial_update;
 * V2 shapes prepare_create/prepare_order_update_after_read through for_create/for_update.
 *
 * Shared through this class (both lanes):
 * - Product identity and misc SKU: V1 create_item/update_item shaping; V2 create/update shaping.
 * - "Any" attribute recovery: V1 create_item/update_item shaping; V2 create/update shaping; posted keys win.
 * - Unchanged identity dedupe: V1 update_item shaping; V2 update shaping skips set_product() for an unchanged binding (#1456 duplicate rows; catalog name/tax_class resets).
 * - Item-UUID ID reconciliation: V1 update_item shaping; V2 update shaping restores uniquely matched IDs.
 * - Stored identity for id-only update lines: both update shapes fill product/variation ids from the stored item before the rules above run.
 * - Display-field and image drops: V1 create_item/update_item shaping; V2 create/update shaping.
 * - Client date: V1 create_item filter and V2 prepare_create use validate_client_created_gmt.
 * - Tax-ID persistence: V1 create_item/update_item response refresh and V2 persist use persist_tax_ids.
 *
 * Deliberately lane-specific (ruled 2026-09-18):
 * - Empty coupon code: V1 calculate_coupons skips it so released 1.x clients do not strand orders; V2 forwards for WC's 400.
 * - Omitted items: V1 retains WC partial-document semantics; V2 adds deletion markers; not all 1.x clients post full documents.
 * - Incomplete tax IDs: V1 coerces, V2 rejects; parked until Paul's #1724 rework.
 *
 * Deliberately lane-specific (ruled 2026-10-14, #2250):
 * - Client date on UPDATE: V1 registers validate_client_created_gmt around create only and
 *   wc/v3 drops the readonly field on PUT, so a v1 update never moves date_created_gmt; V2
 *   carries it through Order_Write_Intent for the cart-restart case (Order_Writer::cart_restart_gmt).
 * - Sale provenance and cash on UPDATE: V1 strips the server keys, the provenance tuple and the
 *   cash amounts (Pos_Order_Audit::strip_audit_meta) and fills none of them; V2 takes them from the
 *   write intent: provenance is replaceable while the order still needs payment (a failed final leg
 *   re-stamps it) and frozen once paid, cash fills only what is missing. `main` does not yet protect
 *   the provenance tuple.
 * - Payment assertion marker: neither lane generates `_pos_payment_asserted` (V2's ADR 0035
 *   path 3 was removed under ADR 0040); both strip a client-supplied marker.
 *
 * v1's schema relaxations in get_item_schema() are the validation-time half of the
 * same tolerance this class expresses at the forward seam. V1 updates retain an
 * explicit empty billing email; V2 drops it here and its writer clears it explicitly.
 */
final class Order_Write_Payload {
	/** The item class whose data store's internal keys are a line type's own storage, per posted collection. */
	private const ITEM_CLASSES = array(
		'line_items'     => \WC_Order_Item_Product::class,
		'fee_lines'      => \WC_Order_Item_Fee::class,
		'shipping_lines' => \WC_Order_Item_Shipping::class,
		'coupon_lines'   => \WC_Order_Item_Coupon::class,
	);

	/** Plain item meta the stock helper reads as its baseline (wc_maybe_adjust_line_item_product_stock). */
	private const STOCK_BASELINE_ITEM_META = array( '_reduced_stock', '_restock_refunded_items' );

	/** Item meta only the server writes: the Tip fee's row mark (ADR 0040 rule 2), a refused coupon's name. */
	private const SERVER_ITEM_META = array( Ledger::TIP_FEE_META_KEY, Refused_Coupon::META_KEY );

	/**
	 * Shape a CREATE payload for the wc/v3 forward.
	 *
	 * @param array $payload Order payload about to be forwarded to wc/v3.
	 *
	 * @return array The forwardable payload.
	 */
	public function for_create( array $payload ): array {
		return $this->sanitize_order_wc_payload( $this->without_empty_billing_email( $this->without_internal_item_meta( false, $payload ) ) );
	}

	/**
	 * Shape an UPDATE payload for the wc/v3 forward.
	 *
	 * The step order is load-bearing (see the comment on the last step). The
	 * order is loaded ONCE here and handed to every step that needs it; each
	 * step still no-ops when the id does not resolve, exactly as it did when it
	 * loaded the order itself.
	 *
	 * @param int   $order_id Resolved order id.
	 * @param array $payload  Update payload about to be forwarded to wc/v3.
	 *
	 * @return array The forwardable payload.
	 */
	public function for_update( int $order_id, array $payload ): array {
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof \WC_Abstract_Order ) {
			$order = false;
		}
		$payload = $this->reconcile_order_item_ids( $order, $payload );
		$payload = $this->without_internal_item_meta( $order, $payload );
		$payload = $this->without_foreign_meta( $order, $payload );
		$payload = $this->hydrate_line_identity_from_stored( $order, $payload );
		$payload = $this->remove_omitted_order_items( $order, $payload );
		$payload = $this->reconcile_order_coupon_lines( $order, $payload );
		$payload = $this->without_empty_billing_email( $payload );
		$payload = $this->sanitize_order_wc_payload( $payload );
		// Runs last: it reads the FORWARDED line shape, after normalize_line_item_product_identity
		// has already resolved the posted sku (which outranks the ids in wc/v3's get_product_id).
		return $this->drop_unchanged_line_identity( $order, $payload );
	}

	/**
	 * Drop a line's meta entries that would write the item itself: WooCommerce routes an item data
	 * store's internal key to its setter or stores it as the plain row it reads back as the line's
	 * quantity, total, product or cost, and the stock helper reads `_reduced_stock` as its baseline.
	 * Dropped by key in any spelling the meta tables match to it and, on a stored line, by the meta id
	 * of such a row (ADR 0040 rules 2 and 4).
	 *
	 * @param \WC_Abstract_Order|false $order   Loaded order, or false on create.
	 * @param array                    $payload Order payload about to be forwarded.
	 * @return array Payload whose line meta carries no item storage keys.
	 */
	private function without_internal_item_meta( $order, array $payload ): array {
		foreach ( self::ITEM_CLASSES as $type => $class ) {
			if ( ! isset( $payload[ $type ] ) || ! is_array( $payload[ $type ] ) ) {
				continue;
			}
			try {
				$keys = ( new $class() )->get_data_store()->get_internal_meta_keys();
			} catch ( \Throwable $error ) {
				$keys = array();
			}
			$keys = array_merge( is_array( $keys ) ? $keys : array(), self::STOCK_BASELINE_ITEM_META, self::SERVER_ITEM_META );
			foreach ( $payload[ $type ] as $i => $line ) {
				if ( ! is_array( $line ) || ! isset( $line['meta_data'] ) || ! is_array( $line['meta_data'] ) ) {
					continue;
				}
				$item = $order && isset( $line['id'] ) && is_numeric( $line['id'] ) ? $order->get_item( (int) $line['id'] ) : false;
				$ids  = array();
				foreach ( $item ? $item->get_meta_data() : array() as $meta ) {
					if ( Pos_Order_Audit::is_one_of( (string) $meta->key, $keys ) ) {
						$ids[] = (int) $meta->id;
					}
				}
				$payload[ $type ][ $i ]['meta_data'] = array_values(
					array_filter(
						$line['meta_data'],
						static function ( $entry ) use ( $keys, $ids ) {
							$id  = is_array( $entry ) ? ( $entry['id'] ?? null ) : ( is_object( $entry ) ? ( $entry->id ?? null ) : null );
							$key = Meta_Entry::key( $entry );
							return ! ( is_scalar( $key ) && Pos_Order_Audit::is_one_of( (string) $key, $keys ) ) && ! ( is_numeric( $id ) && in_array( (int) $id, $ids, true ) );
						}
					)
				);
			}
		}
		return $payload;
	}

	/**
	 * Drop pushed order and line meta that would overwrite another plugin's hidden meta (POS-2VT).
	 *
	 * The app echoes the meta it last pulled. Hidden (`_`-prefixed) meta off the revision allow-list
	 * is outside CAS, so a stale echo would pass the compare and silently revert another plugin's
	 * newer write. The POS never owns such a key: the push may create it, never update or delete an
	 * existing row, by key or by meta id. `_woocommerce_pos_uuid` is the POS's identity and exempt.
	 *
	 * Visible order meta off the allow-list is outside CAS too, and is written as pushed: the till
	 * edits custom order fields, so the last writer wins. One exception, on the order and on stored
	 * lines: an entry off the allow-list with an explicit unsaved id is the echo of a row another
	 * plugin built at read time, and is dropped rather than stored.
	 *
	 * @param \WC_Abstract_Order|false $order   Loaded order, or false when the id did not resolve.
	 * @param array                    $payload Order payload about to be forwarded.
	 * @return array Payload whose meta never touches an existing foreign hidden row.
	 */
	private function without_foreign_meta( $order, array $payload ): array {
		if ( ! $order ) {
			return $payload;
		}
		$allowed = Order_Serializer::revision_meta_keys();
		$foreign = static function ( $key ) use ( $allowed ): bool {
			return is_string( $key ) && 0 === strpos( $key, '_' ) && Pos_Uuid::META_KEY !== $key && ! in_array( $key, $allowed, true );
		};
		$filter  = static function ( array $meta_data, array $stored ) use ( $foreign, $allowed ): array {
			$keys = array();
			$ids  = array();
			foreach ( $stored as $meta ) {
				if ( $foreign( $meta->key ) ) {
					$keys[] = $meta->key;
					$ids[]  = (int) $meta->id;
				}
			}
			return array_values(
				array_filter(
					$meta_data,
					static function ( $entry ) use ( $keys, $ids, $foreign, $allowed ): bool {
						$id  = is_array( $entry ) ? ( $entry['id'] ?? null ) : ( is_object( $entry ) ? ( $entry->id ?? null ) : null );
						$key = Meta_Entry::key( $entry );
						return ! ( $foreign( $key ) && in_array( $key, $keys, true ) ) && ! ( is_numeric( $id ) && in_array( (int) $id, $ids, true ) )
							&& ! ( Pos_Uuid::META_KEY !== $key && ! in_array( $key, $allowed, true ) && Order_Serializer::is_unsaved_row( $entry ) );
					}
				)
			);
		};
		if ( isset( $payload['meta_data'] ) && is_array( $payload['meta_data'] ) ) {
			$payload['meta_data'] = $filter( $payload['meta_data'], $order->get_meta_data() );
		}
		foreach ( array_keys( self::ITEM_CLASSES ) as $type ) {
			foreach ( isset( $payload[ $type ] ) && is_array( $payload[ $type ] ) ? $payload[ $type ] : array() as $i => $line ) {
				$item = is_array( $line ) && isset( $line['id'], $line['meta_data'] ) && is_numeric( $line['id'] ) && is_array( $line['meta_data'] ) ? $order->get_item( (int) $line['id'] ) : false;
				if ( $item ) {
					$payload[ $type ][ $i ]['meta_data'] = $filter( $line['meta_data'], $item->get_meta_data() );
				}
			}
		}
		return $payload;
	}

	/**
	 * Whether a FORWARDED update (the shape for_update() returns) changes the order's money lines:
	 * a new line, an id the order does not have, a wc/v3 removal (`item_is_null()` or quantity 0),
	 * or a posted money field that differs from the stored item. A full document whose lines equal
	 * storage is not a line change. `tax_lines` is readonly in wc/v3 and never read; coupon_lines
	 * survive for_update() only when the code set changed. Decimals compare at store precision.
	 *
	 * @param \WC_Abstract_Order $order     The order as read under the order lock.
	 * @param array              $forwarded The forwarded update payload.
	 */
	public function lines_changed( \WC_Abstract_Order $order, array $forwarded ): bool {
		if ( isset( $forwarded['coupon_lines'] ) && is_array( $forwarded['coupon_lines'] ) ) {
			return true;
		}
		// Money compares at store precision, quantity at six decimals, everything else as a string.
		$types = array(
			'line_items'     => array( 'line_item', array( 'quantity', 'subtotal', 'total', 'product_id', 'variation_id', 'tax_class' ) ),
			'fee_lines'      => array( 'fee', array( 'total', 'tax_class', 'tax_status', 'name' ) ),
			'shipping_lines' => array( 'shipping', array( 'total', 'method_id', 'instance_id' ) ),
		);
		foreach ( $types as $key => list( $type, $fields ) ) {
			foreach ( is_array( $forwarded[ $key ] ?? null ) ? $forwarded[ $key ] : array() as $line ) {
				if ( ! is_array( $line ) ) {
					continue;
				}
				$item = isset( $line['id'] ) && is_numeric( $line['id'] ) ? $order->get_item( (int) $line['id'] ) : false;
				if ( ! $item || $type !== $item->get_type() ) {
					return true;
				}
				foreach ( array( 'product_id', 'method_id', 'method_title', 'name', 'code' ) as $null_key ) {
					if ( array_key_exists( $null_key, $line ) && null === $line[ $null_key ] ) {
						return true;
					}
				}
				// wc/v3 removes any stored line posted with an integer 0 quantity, whatever it stores.
				if ( isset( $line['quantity'] ) && 0 === $line['quantity'] ) {
					return true;
				}
				foreach ( $fields as $field ) {
					if ( ! isset( $line[ $field ] ) || ! is_scalar( $line[ $field ] ) ) {
						continue;
					}
					$stored = $item->get_data()[ $field ] ?? '';
					$dp     = 'quantity' === $field ? 6 : ( in_array( $field, array( 'subtotal', 'total' ), true ) ? wc_get_price_decimals() : false );
					if ( false === $dp ? (string) $line[ $field ] !== (string) $stored
						: wc_format_decimal( $line[ $field ], $dp ) !== wc_format_decimal( $stored, $dp ) ) {
						return true;
					}
				}
				if ( 'line_item' === $type && $this->pos_data_changed( $item, $line ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * Whether a posted line changes its stored `_woocommerce_pos_data` (by key, or by that row's
	 * meta id). calculate_totals() reads it (`tax_status: none` zeroes the line's taxes, and the
	 * coupon path reads its prices), so on a paid order it is a line change. Values compare decoded
	 * with keys sorted; an omitted entry leaves the stored row alone and is not a change.
	 *
	 * @param \WC_Order_Item $item The stored line.
	 * @param array          $line The forwarded line.
	 */
	private function pos_data_changed( \WC_Order_Item $item, array $line ): bool {
		$stored_id = 0;
		$stored    = null;
		foreach ( $item->get_meta_data() as $meta ) {
			if ( '_woocommerce_pos_data' === $meta->key ) {
				$stored_id = (int) $meta->id;
				$stored    = self::sorted( Meta_Normalizer::decode_to_array( $meta->value ) );
				break;
			}
		}
		foreach ( is_array( $line['meta_data'] ?? null ) ? $line['meta_data'] : array() as $entry ) {
			$id = is_array( $entry ) ? ( $entry['id'] ?? null ) : ( is_object( $entry ) ? ( $entry->id ?? null ) : null );
			if ( ( '_woocommerce_pos_data' === Meta_Entry::key( $entry ) || ( $stored_id > 0 && is_numeric( $id ) && (int) $id === $stored_id ) )
				&& self::sorted( Meta_Normalizer::decode_to_array( Meta_Entry::value( $entry ) ) ) !== $stored ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The array with its keys sorted at every level, or null.
	 *
	 * @param array|null $value Decoded value.
	 */
	private static function sorted( ?array $value ): ?array {
		if ( null === $value ) {
			return null;
		}
		ksort( $value );
		foreach ( $value as $key => $child ) {
			$value[ $key ] = is_array( $child ) ? self::sorted( $child ) : $child;
		}
		return $value;
	}

	/**
	 * Shape the v1 lane's partial update; see for_update for the full-document shape.
	 *
	 * The 2026-09-18 rulings omit omission markers and coupon reconciliation here.
	 * Retain billing.email: '' so WooCommerce applies the deliberate clear directly.
	 *
	 * @param int   $order_id Resolved order ID.
	 * @param array $payload  Partial update payload.
	 * @return array The forwardable payload.
	 */
	public function for_partial_update( int $order_id, array $payload ): array {
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof \WC_Abstract_Order ) {
			$order = false;
		}
		$payload = $this->reconcile_order_item_ids( $order, $payload );
		$payload = $this->without_internal_item_meta( $order, $payload );
		if ( $order && is_array( $payload['tax_ids'] ?? null ) && is_array( $payload['meta_data'] ?? null ) ) {
			$payload['meta_data'] = Tax_Id_Writer::without_tax_id_rows( $payload['meta_data'], $payload['tax_ids'], $order->get_meta_data(), false );
		}
		$payload = $this->hydrate_line_identity_from_stored( $order, $payload );
		$payload = $this->sanitize_order_wc_payload( $payload );
		// Runs last for the same load-bearing reason as for_update: inspect the forwarded identity.
		return $this->drop_unchanged_line_identity( $order, $payload );
	}

	/**
	 * Fill an update line's product identity from the stored item it names.
	 *
	 * A line posted by `id` without `product_id` and/or `variation_id` is a
	 * partial-document edit of a stored line. The identity rules below read the
	 * POSTED identity (the "any" recovery needs BOTH the parent and the variation;
	 * the misc-sku rule needs to tell a misc line from a catalog one), so without it
	 * a display-only attribute choice or a retyped misc sku was silently dropped —
	 * the deleted v1 override read the stored item instead. Each ABSENT key is
	 * filled on its own, but only while every POSTED key still matches the stored
	 * binding: a posted id that differs is a re-bind (say, a variation line moved to
	 * a simple product by posting the new product_id alone), and wc/v3 ranks a
	 * variation id above a product id, so handing that line its old variation_id
	 * would silently keep the old binding. A posted `product_id: null` is wc/v3's
	 * remove-this-line marker, which leaves the whole line alone.
	 * drop_unchanged_line_identity removes the filled identity again when it matches
	 * the stored binding, so an id-only edit forwards id-only, as it always did.
	 * On WooCommerce with custom line items an existing misc line is forwarded with
	 * `product_id: 0` instead, which wc/v3 treats the same as id-only on update.
	 *
	 * @param \WC_Abstract_Order|false $order   Loaded order, or false when the id does not resolve.
	 * @param array                    $payload Update payload with ids reconciled.
	 * @return array Payload whose id-only product lines carry their stored identity.
	 */
	private function hydrate_line_identity_from_stored( $order, array $payload ): array {
		if ( ! $order || ! isset( $payload['line_items'] ) || ! is_array( $payload['line_items'] ) ) {
			return $payload;
		}
		foreach ( $payload['line_items'] as $i => $line ) {
			if ( ! is_array( $line ) || empty( $line['id'] ) || ! is_numeric( $line['id'] ) ) {
				continue;
			}
			if ( array_key_exists( 'product_id', $line ) && null === $line['product_id'] ) {
				continue;
			}
			$needs_product   = ! array_key_exists( 'product_id', $line );
			$needs_variation = ! array_key_exists( 'variation_id', $line );
			if ( ! $needs_product && ! $needs_variation ) {
				continue;
			}
			$item = $order->get_item( (int) $line['id'] );
			if ( ! $item instanceof WC_Order_Item_Product ) {
				continue;
			}
			// A posted key that differs from the stored binding is a re-bind: forward as posted.
			if ( ! $needs_product && ( ! is_numeric( $line['product_id'] ) || (int) $line['product_id'] !== $item->get_product_id() ) ) {
				continue;
			}
			if ( ! $needs_variation && ( ! is_numeric( $line['variation_id'] ) || (int) $line['variation_id'] !== $item->get_variation_id() ) ) {
				continue;
			}
			if ( $needs_product ) {
				$payload['line_items'][ $i ]['product_id'] = $item->get_product_id();
			}
			if ( $needs_variation ) {
				$payload['line_items'][ $i ]['variation_id'] = $item->get_variation_id();
			}
		}
		return $payload;
	}

	/**
	 * Validate the client creation time; bare GMT values are UTC, not store time.
	 *
	 * @param array $payload Original order document (raw JSON on v1).
	 * @return int|null|WP_Error UTC timestamp, null when absent/empty, or a 400 error.
	 */
	public function validate_client_created_gmt( array $payload ) {
		if ( ! isset( $payload['date_created_gmt'] ) ) {
			return null;
		}
		if ( ! is_scalar( $payload['date_created_gmt'] ) ) {
			return $this->invalid_created_gmt();
		}
		$value = wc_clean( wp_unslash( (string) $payload['date_created_gmt'] ) );
		if ( '' === $value ) {
			return null;
		}
		$timestamp = 1 === preg_match( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?Z?$/i', $value )
			? rest_parse_date( 'Z' === strtoupper( substr( $value, -1 ) ) ? $value : $value . 'Z', true ) : false;
		if ( false === $timestamp ) {
			return $this->invalid_created_gmt();
		}
		// PHP's parser normalises an impossible calendar date (2026-02-31 → March 3)
		// instead of refusing it; only a round trip through the timestamp proves the
		// client's date was the one that gets stored.
		$normalized = strtoupper( (string) preg_replace( '/(?:\.\d+)?Z?$/i', '', $value ) );
		if ( gmdate( 'Y-m-d\TH:i:s', $timestamp ) !== $normalized ) {
			return $this->invalid_created_gmt();
		}
		return $timestamp > time() + DAY_IN_SECONDS
			? new WP_Error( 'woocommerce_pos_rest_future_date_created_gmt', __( 'date_created_gmt cannot be more than 24 hours in the future.', 'woocommerce-pos' ), array( 'status' => 400 ) )
			: $timestamp;
	}

	/** Build the stable invalid create timestamp error. */
	private function invalid_created_gmt(): WP_Error {
		return new WP_Error( 'woocommerce_pos_rest_invalid_date_created_gmt', __( 'date_created_gmt must be a valid ISO 8601 UTC date.', 'woocommerce-pos' ), array( 'status' => 400 ) );
	}

	/**
	 * Persist explicit tax IDs, or snapshot the customer only on create.
	 *
	 * The v1 controller uses the read-back to refresh its already-built response.
	 *
	 * @param int   $id        Saved order ID.
	 * @param array $payload   Original order document; an empty tax_ids array clears IDs.
	 * @param bool  $is_create Whether to snapshot when tax_ids is absent.
	 * @param array $left      Receives the numbers left because another plugin saved them, by meta key.
	 * @return array|null Stored tax IDs, or null when the order does not exist.
	 */
	public function persist_tax_ids( int $id, array $payload, bool $is_create, array &$left = array() ): ?array {
		$left  = array();
		$order = wc_get_order( $id );
		if ( ! $order ) {
			return null;
		}
		if ( is_array( $payload['tax_ids'] ?? null ) ) {
			$left = ( new Tax_Id_Writer() )->write_for_order( $order, $payload['tax_ids'] )['left'];
		} elseif ( $is_create && $order->get_customer_id() > 0 ) {
			$left = ( new Tax_Id_Writer() )->snapshot_from_user_to_order( $order, $order->get_customer_id() )['left'];
		}
		if ( $order instanceof \WC_Order ) {
			foreach ( $left as $number ) {
				Order_Notes::add_tax_id_left_note( $order, $number );
			}
		}
		return ( new Tax_Id_Reader() )->read_for_order( $order );
	}

	/**
	 * WC-strict-schema tolerance for POS order payloads.
	 *
	 * The v1 surface relaxed the wc/v3 order schema for POS realities (walk-in
	 * sales have no email; client line items carry a nullable parent_name that
	 * WC recomputes anyway) by editing the POS controller's schema — see
	 * V1\Orders_Controller::get_item_schema(). The v2 write surface
	 * forwards to the STOCK wc/v3 controller, whose strict schema turns those
	 * POS-legit values into rest_invalid_param 400s (a rejected CREATE then
	 * strands the record client-side: every later update 404s). Express the same
	 * tolerance by dropping the values WC would reject:
	 * - line_items[n].parent_name null → dropped (schema wants string; the server recomputes it)
	 * - meta_data display fields → dropped (WC derives them and ignores them on write)
	 * - line_items[].image → dropped (server-derived display data; acks serialize
	 *   image.id as '' for imageless products, which wc/v3's integer schema rejects
	 *   when a client re-pushes its full document)
	 * The billing-email drop is not here: for_create and for_update apply it, the
	 * partial-update shape keeps '' so WooCommerce applies the deliberate clear.
	 *
	 * @param array $payload Order payload about to be forwarded to wc/v3.
	 *
	 * @return array The payload with WC-rejected POS values dropped.
	 */
	private function sanitize_order_wc_payload( array $payload ): array {
		$payload = $this->recover_any_variation_attributes( $payload );
		if ( isset( $payload['line_items'] ) && is_array( $payload['line_items'] ) ) {
			foreach ( $payload['line_items'] as $i => $line ) {
				if ( is_array( $line ) && array_key_exists( 'parent_name', $line ) && null === $line['parent_name'] ) {
					unset( $payload['line_items'][ $i ]['parent_name'] );
				}
				// image is a server-derived display field: acks serialize it with
				// image.id '' for imageless products, which fails wc/v3's integer
				// schema when the client re-pushes its full document.
				if ( is_array( $line ) && array_key_exists( 'image', $line ) ) {
					unset( $payload['line_items'][ $i ]['image'] );
				}
			}
			$payload['line_items'] = $this->normalize_line_item_product_identity( $payload['line_items'] );
		}
		if ( isset( $payload['meta_data'] ) && is_array( $payload['meta_data'] ) ) {
			foreach ( $payload['meta_data'] as $i => $entry ) {
				if ( is_array( $entry ) ) {
					unset( $payload['meta_data'][ $i ]['display_key'], $payload['meta_data'][ $i ]['display_value'] );
				}
			}
		}
		foreach ( array( 'line_items', 'shipping_lines', 'fee_lines', 'coupon_lines' ) as $line_type ) {
			if ( ! isset( $payload[ $line_type ] ) || ! is_array( $payload[ $line_type ] ) ) {
				continue;
			}
			foreach ( $payload[ $line_type ] as $i => $line ) {
				if ( ! is_array( $line ) || ! isset( $line['meta_data'] ) || ! is_array( $line['meta_data'] ) ) {
					continue;
				}
				foreach ( $line['meta_data'] as $j => $entry ) {
					if ( is_array( $entry ) ) {
						unset( $payload[ $line_type ][ $i ]['meta_data'][ $j ]['display_key'], $payload[ $line_type ][ $i ]['meta_data'][ $j ]['display_value'] );
					}
				}
			}
		}
		return $payload;
	}

	/**
	 * Drop a billing email value that wc/v3 rejects but POS treats as absent.
	 *
	 * Shared with customer writes so both lanes retain the v1 walk-in rule.
	 *
	 * @param array $payload Payload about to be forwarded to wc/v3.
	 *
	 * @return array Payload with an empty billing email removed.
	 */
	public function without_empty_billing_email( array $payload ): array {
		if ( isset( $payload['billing'] ) && is_array( $payload['billing'] )
			&& array_key_exists( 'email', $payload['billing'] )
			&& ( '' === $payload['billing']['email'] || null === $payload['billing']['email'] ) ) {
			unset( $payload['billing']['email'] );
		}
		return $payload;
	}

	/**
	 * Recover choices for variation attributes whose catalog value is "any".
	 *
	 * @param array $payload Order payload about to be forwarded to wc/v3.
	 * @return array Payload with recoverable real attribute meta appended.
	 */
	private function recover_any_variation_attributes( array $payload ): array {
		if ( empty( $payload['line_items'] ) || ! is_array( $payload['line_items'] ) ) {
			return $payload;
		}
		foreach ( $payload['line_items'] as $i => $line ) {
			if ( empty( $line['variation_id'] ) || empty( $line['meta_data'] ) || ! is_array( $line['meta_data'] ) ) {
				continue;
			}
			$product = wc_get_product( $line['product_id'] ?? 0 );
			if ( ! $product ) {
				continue;
			}
			$parent_attributes = $product->get_attributes();
			foreach ( wc_get_product_variation_attributes( $line['variation_id'] ) as $key => $value ) {
				if ( '' !== $value ) {
					continue;
				}
				$slug = str_replace( 'attribute_', '', $key );
				if ( ! isset( $parent_attributes[ $slug ] ) ) {
					continue;
				}
				foreach ( $line['meta_data'] as $meta ) {
					if ( is_array( $meta ) && isset( $meta['key'] ) && $slug === $meta['key'] ) {
						continue 2;
					}
				}
				$name = $parent_attributes[ $slug ]['name'] ?? $slug;
				if ( $name === $slug ) {
					$name = wc_attribute_label( $slug );
				}
				foreach ( $line['meta_data'] as $meta ) {
					if ( is_array( $meta ) && isset( $meta['display_key'], $meta['display_value'] )
						&& $meta['display_key'] === $name && $meta['display_value'] ) {
						$payload['line_items'][ $i ]['meta_data'][] = array(
							'key'   => $slug,
							'value' => $meta['display_value'],
						);
						break;
					}
				}
			}
		}
		return $payload;
	}

	/**
	 * Prefix for a collision-resistant payload-only sku, used only where WooCommerce
	 * lacks custom line items (before 11.4). There, stock wc/v3 requires a
	 * product_id OR a sku on line-item create, so a misc line (product_id 0) must
	 * carry one — but a real sku would resolve to a catalog product. The posted
	 * line sku is lookup-only in wc/v3 (never persisted), so the sentinel leaves
	 * no trace on the stored order. WooCommerce 11.4 rejects any posted sku that
	 * resolves to no product, so there the misc line is forwarded with no sku.
	 */
	private const MISC_LINE_SKU_SENTINEL = 'wcpos-misc-item-no-sku-lookup';

	/** WooCommerce 11.4 added this trait to the wc/v3 orders controller, which then accepts a line with no product reference as a custom line item. */
	private const CUSTOM_LINE_ITEM_TRAIT = 'Automattic\WooCommerce\Internal\RestApi\OrderLineItemValidationTrait';

	/**
	 * Memoised custom line item probe for this request.
	 *
	 * @var bool|null
	 */
	private static $custom_line_items_supported = null;

	/**
	 * Whether a REST orders controller accepts custom line items. Pure; never warns or throws.
	 *
	 * @param string $controller_class Controller class name.
	 */
	public static function controller_accepts_custom_line_items( string $controller_class ): bool {
		if ( ! class_exists( $controller_class ) ) {
			return false;
		}
		$traits = class_uses( $controller_class );
		return is_array( $traits ) && isset( $traits[ self::CUSTOM_LINE_ITEM_TRAIT ] );
	}

	/**
	 * Test tooling: force the custom line item capability either way on any
	 * WooCommerce, so tests can pin both forwarded shapes. `null` makes the next
	 * call probe the wc/v3 controller again.
	 *
	 * @param bool|null $supported Forced capability, or null to probe again.
	 */
	public static function override_custom_line_item_support( ?bool $supported ): void {
		self::$custom_line_items_supported = $supported;
	}

	/** Whether the wc/v3 orders controller both write paths reach accepts custom line items. */
	private static function accepts_custom_line_items(): bool {
		if ( null === self::$custom_line_items_supported ) {
			self::$custom_line_items_supported = self::controller_accepts_custom_line_items( 'WC_REST_Orders_Controller' );
		}
		return self::$custom_line_items_supported;
	}

	/**
	 * Restore the v1 line-item product-identity semantics on the forwarded payload
	 * (issue #1403 row 1). Stock `WC_REST_Orders_V2_Controller::get_product_id`
	 * prefers a posted `sku` over the posted `product_id` and throws when both are
	 * empty on create; v1 overrode it to trust the posted ids (duplicated-sku
	 * catalogs) and to pass misc/custom lines (product_id 0) straight through,
	 * stamping the typed sku as `_sku` item meta (`maybe_set_item_meta_data`).
	 * Express the same at the payload seam:
	 * - a line with a real product/variation id drops its `sku` (ids are authoritative);
	 * - a misc line (product_id === 0, NOT the null-as-delete marker) carries its
	 *   typed sku as `_sku` meta, which the synthetic-product read path
	 *   (Orders::order_item_product) serves back. Where WooCommerce accepts custom
	 *   line items (11.4+, which rejects any sku that resolves to no product) it is
	 *   forwarded with no sku and no `variation_id` (11.4 would bind the line to it),
	 *   and a new line with an empty name is named 'Product';
	 *   before 11.4 it forwards the non-colliding sentinel sku.
	 *
	 * @param array $line_items Posted line items.
	 *
	 * @return array The normalized line items.
	 */
	private function normalize_line_item_product_identity( array $line_items ): array {
		foreach ( $line_items as $i => $line ) {
			if ( ! is_array( $line ) ) {
				continue;
			}
			$product_id = array_key_exists( 'product_id', $line ) ? $line['product_id'] : null;
			$is_misc    = null !== $product_id && is_numeric( $product_id ) && 0.0 === (float) $product_id;
			if ( ! $is_misc ) {
				// v1 stripped the sku from EVERY non-misc line shape — partial update
				// lines without a product_id included: the posted ids (or, for partial
				// updates, the stored line) are authoritative, never a sku lookup. A
				// non-numeric product_id also lands here, so wc/v3's own schema
				// validation rejects it instead of a sku silently rebinding the line.
				unset( $line_items[ $i ]['sku'] );
				continue;
			}
			// Misc/custom product line (product_id exactly 0 — a null product_id is
			// wc/v3's remove-this-line marker and was excluded above). Mirror v1's
			// maybe_set_item_meta_data: when the line carries a sku key, its typed
			// value (including '' — an explicit clear) becomes the single `_sku`
			// item meta, replacing any stale `_sku` in a pulled order document.
			if ( array_key_exists( 'sku', $line ) ) {
				if ( ! is_string( $line['sku'] ) ) {
					continue;
				}
				if ( ! array_key_exists( 'meta_data', $line ) || is_array( $line['meta_data'] ) ) {
					$typed_sku    = trim( $line['sku'] );
					$meta         = $line['meta_data'] ?? array();
					$has_sku_meta = false;
					foreach ( $meta as $j => $entry ) {
						if ( is_array( $entry ) && '_sku' === Meta_Entry::key( $entry ) ) {
							$meta[ $j ]['value'] = $typed_sku;
							$has_sku_meta        = true;
						}
					}
					if ( ! $has_sku_meta ) {
						$meta[] = array(
							'key'   => '_sku',
							'value' => $typed_sku,
						);
					}
					$line_items[ $i ]['meta_data'] = $meta;
				}
			}
			if ( ! self::accepts_custom_line_items() ) {
				$line_items[ $i ]['sku'] = $this->misc_line_sentinel_sku();
				continue;
			}
			// On 11.4 a variation_id would bind the line to it; pre-11.4 the sentinel sku kept it misc.
			unset( $line_items[ $i ]['sku'], $line_items[ $i ]['variation_id'] );
			// WooCommerce 11.4 requires a non-empty name on a new custom line; use
			// WooCommerce's own default product name. A non-string name is left for
			// wc/v3's schema to reject; existing lines (with an id) are not checked.
			$name = $line['name'] ?? null;
			if ( empty( $line['id'] ) && ( null === $name || ( is_string( $name ) && '' === trim( $name ) ) ) ) {
				$line_items[ $i ]['name'] = __( 'Product', 'woocommerce' );
			}
		}

		return $line_items;
	}

	/**
	 * A fresh sentinel sku for the forwarded line. A catalog miss probe cannot
	 * make the later wc/v3 lookup atomic, so use a UUID suffix that makes an
	 * independently assigned catalog collision negligibly likely.
	 *
	 * @return string
	 */
	private function misc_line_sentinel_sku(): string {
		return self::MISC_LINE_SKU_SENTINEL . '-' . wp_generate_uuid4();
	}

	/**
	 * Restore missing order item ids from each line type's stable POS UUID.
	 *
	 * Ambiguous or absent UUID matches deliberately remain creates in wc/v3.
	 *
	 * @param \WC_Abstract_Order|false $order   Loaded order, or false when the id does not resolve.
	 * @param array                    $payload Update payload about to be forwarded.
	 * @return array Reconciled payload.
	 */
	private function reconcile_order_item_ids( $order, array $payload ): array {
		if ( ! $order ) {
			return $payload;
		}

		$types = array(
			'line_items'     => 'line_item',
			'fee_lines'      => 'fee',
			'shipping_lines' => 'shipping',
		);
		foreach ( $types as $payload_key => $item_type ) {
			if ( ! isset( $payload[ $payload_key ] ) || ! is_array( $payload[ $payload_key ] ) ) {
				continue;
			}
			$matches = array();
			foreach ( $order->get_items( $item_type ) as $item ) {
				$uuid = $item->get_meta( Pos_Uuid::META_KEY, true );
				if ( is_string( $uuid ) && '' !== $uuid ) {
					$matches[ $uuid ][] = $item->get_id();
				}
			}
			foreach ( $payload[ $payload_key ] as $index => $line ) {
				if ( ! is_array( $line ) || ! empty( $line['id'] ) || ! is_array( $line['meta_data'] ?? null ) ) {
					continue;
				}
				foreach ( $line['meta_data'] as $meta ) {
					if ( is_array( $meta ) && Pos_Uuid::META_KEY === Meta_Entry::key( $meta ) && is_string( Meta_Entry::value( $meta ) ) ) {
						$uuid = Meta_Entry::value( $meta );
						if ( 1 === count( $matches[ $uuid ] ?? array() ) ) {
							$payload[ $payload_key ][ $index ]['id'] = $matches[ $uuid ][0];
						}
						break;
					}
				}
			}
		}

		return $payload;
	}

	/**
	 * Drop the redundant product identity from update lines whose product binding
	 * is unchanged — the port of V1\Orders_Controller::prepare_line_items' dedupe.
	 *
	 * Stock `WC_REST_Orders_V2_Controller::prepare_line_items` compares products by
	 * OBJECT identity (`$product !== $item->get_product()`), which is always true, so
	 * every posted line re-runs `WC_Order_Item_Product::set_product()`. For EVERY
	 * product that copies the catalog's current `name` and `tax_class` onto the stored
	 * item, so an id-only quantity edit of a renamed line would silently reset the
	 * name the merchant sees on the order (posted `name`/`tax_class` are re-applied
	 * afterwards, but an id-only edit posts neither). For a variation it further
	 * calls `set_variation()` → `add_meta_data( 'pa_size', …, true )`, which NULLs
	 * the stored attribute row (marking it for deletion) and appends a fresh, id-less
	 * copy. `maybe_set_item_meta_data()` then runs `update_meta_data( 'pa_size', …, <id> )`
	 * for the posted meta entry, which finds the nulled row BY ID and restores its value —
	 * cancelling the delete while the appended copy is still inserted. Net effect: a
	 * full-document re-push of an acknowledged variation order grows one duplicate
	 * `pa_*` meta row per push (#1456).
	 *
	 * v1 previously pruned duplicates after the fact. At the shared payload seam the
	 * cause is cheaper to remove: when the posted line already resolves to the SAME
	 * product and variation the stored item is bound to, the product binding is a
	 * no-op, so drop `product_id`/`variation_id` from the forwarded line.
	 * `get_product_id()` then returns 0 on update, `wc_get_product( 0 )` is false and
	 * the whole `set_product()` branch is skipped — the stored name, tax class and
	 * attribute rows are updated in place, ids and all, so the acknowledgement is
	 * byte-stable across re-pushes. Lines that genuinely re-bind to a different
	 * product or variation still forward their identity and take WC's normal path.
	 * A simple line's binding is (product_id, 0); a hydrated id-only line always
	 * carries both keys, so it always qualifies.
	 *
	 * @param \WC_Abstract_Order|false $order   Loaded order, or false when the id does not resolve.
	 * @param array                    $payload Reconciled update payload.
	 * @return array Payload with no-op product identity removed from unchanged lines.
	 */
	private function drop_unchanged_line_identity( $order, array $payload ): array {
		if ( ! isset( $payload['line_items'] ) || ! is_array( $payload['line_items'] ) ) {
			return $payload;
		}
		if ( ! $order ) {
			return $payload;
		}
		foreach ( $payload['line_items'] as $i => $line ) {
			if ( ! is_array( $line ) || empty( $line['id'] ) || ! is_numeric( $line['id'] ) ) {
				continue;
			}
			$item = $order->get_item( (int) $line['id'] );
			if ( ! $item instanceof WC_Order_Item_Product ) {
				continue;
			}
			// A posted sku wins over the ids in wc/v3's get_product_id(), so a line
			// carrying one is not an unchanged binding as far as WC is concerned.
			if ( ! empty( $line['sku'] ) ) {
				continue;
			}
			// wc/v3's remove-this-line marker is `product_id: null` (item_is_null). The
			// WCPOS client posts it on the FULL settled line, acked variation_id and all, so a
			// removed variation line looks exactly like an unchanged binding from here.
			// `isset()` is false for null, so the check below would let it through and
			// unset the very key wc/v3 removes on — the line survived every save.
			if ( array_key_exists( 'product_id', $line ) && null === $line['product_id'] ) {
				continue;
			}
			if ( ! isset( $line['variation_id'] ) || ! is_numeric( $line['variation_id'] )
				|| (int) $line['variation_id'] !== $item->get_variation_id() ) {
				continue;
			}
			if ( isset( $line['product_id'] ) && ( ! is_numeric( $line['product_id'] ) || (int) $line['product_id'] !== $item->get_product_id() ) ) {
				continue;
			}
			unset( $payload['line_items'][ $i ]['product_id'], $payload['line_items'][ $i ]['variation_id'] );
		}
		return $payload;
	}

	/**
	 * Add wc/v3 deletion markers for stored items omitted from posted line collections.
	 *
	 * @param \WC_Abstract_Order|false $order   Loaded order, or false when the id does not resolve.
	 * @param array                    $payload Reconciled update payload.
	 * @return array Payload containing deletion markers for omitted items.
	 */
	private function remove_omitted_order_items( $order, array $payload ): array {
		if ( ! $order ) {
			return $payload;
		}
		$types = array(
			'line_items'     => array( 'line_item', 'product_id' ),
			'fee_lines'      => array( 'fee', 'name' ),
			'shipping_lines' => array( 'shipping', 'method_id' ),
		);
		foreach ( $types as $payload_key => $type ) {
			if ( ! array_key_exists( $payload_key, $payload ) || ! is_array( $payload[ $payload_key ] ) ) {
				continue;
			}
			$stored_items = $order->get_items( $type[0] );
			$posted_ids   = array();
			foreach ( $payload[ $payload_key ] as $line ) {
				if ( is_array( $line ) && ! empty( $line['id'] ) && is_numeric( $line['id'] ) ) {
					$posted_ids[] = (int) $line['id'];
					continue;
				}
				$uuid = is_array( $line ) && is_array( $line['meta_data'] ?? null )
					? Pos_Uuid::read_valid_uuid_from_meta( $line['meta_data'] )
					: '';
				foreach ( $stored_items as $item ) {
					if ( '' !== $uuid && $uuid === $item->get_meta( Pos_Uuid::META_KEY, true ) ) {
						$posted_ids[] = $item->get_id();
					}
				}
			}
			foreach ( $stored_items as $item ) {
				if ( ! in_array( $item->get_id(), $posted_ids, true ) ) {
					$payload[ $payload_key ][] = array(
						'id'      => $item->get_id(),
						$type[1]  => null,
					);
				}
			}
		}
		return $payload;
	}

	/**
	 * Reconcile a full-document order update's coupon_lines with the stored order —
	 * the v2 port of V1\Orders_Controller::calculate_coupons (issue #1403 row 3).
	 *
	 * Stock wc/v3 treats coupon_lines as remove-and-reapply and throws
	 * `woocommerce_rest_coupon_item_id_readonly` (400) on any line carrying an `id` —
	 * but the POS always pushes the complete order document, whose coupon_lines carry
	 * the ids from the previous ack, so every update of a couponed order would fail.
	 * Mirror the v1 semantics at the forward seam: when the requested coupon code-and-intent set
	 * equals the order's current coupons, drop coupon_lines from the forward entirely
	 * (skip the recalculation, preserving stable coupon line ids — v1 returned false);
	 * when the sets differ, strip the ids and let wc/v3 do its remove-and-reapply.
	 *
	 * @param \WC_Abstract_Order|false $order   Loaded order, or false when the id does not resolve.
	 * @param array                    $payload Update payload about to be forwarded.
	 *
	 * @return array The payload with coupon_lines reconciled.
	 */
	private function reconcile_order_coupon_lines( $order, array $payload ): array {
		if ( ! isset( $payload['coupon_lines'] ) || ! is_array( $payload['coupon_lines'] ) ) {
			return $payload;
		}
		if ( ! $order ) {
			return $payload;
		}

		// `{ id, code: null }` is the POS's deletion marker for a synced coupon line —
		// the `<key>: null` shape wc/v3's item_is_null() honours for every other line
		// collection, and the one remove_omitted_order_items() mints for them. wc/v3
		// keys coupon_lines by code instead, so the marker must be dropped here: the
		// remaining codes then differ from the stored set and the remove-and-reapply
		// below removes the coupon, or match it (a retried push) and nothing is sent.
		$deleted_coupon_ids = array();
		foreach ( $payload['coupon_lines'] as $line ) {
			if ( self::is_coupon_deletion_marker( $line ) ) {
				$deleted_coupon_ids[ (int) $line['id'] ] = true;
			}
		}
		$payload['coupon_lines'] = array_values(
			array_filter(
				$payload['coupon_lines'],
				static function ( $line ) {
					return ! self::is_coupon_deletion_marker( $line );
				}
			)
		);

		// POS-2RT: a re-pushed line naming a stored quick discount's code without its keyed
		// intent inherits the stored one, so an unchanged set matches and a changed one can be
		// registered. A line with its own intent, or showing another one (type fields or a
		// keyless value that differ: an edit, not a drop), is left to fail as before; a real
		// store coupon lends nothing; an item the payload deletes lends nothing. A keyless
		// value with another label is an edit too.
		$stored_intents = array();
		$recorded       = array();
		foreach ( $order->get_coupons() as $coupon ) {
			if ( isset( $deleted_coupon_ids[ $coupon->get_id() ] ) ) {
				continue;
			}
			// An exact repeat only: the refused code, the row's uuid and its discount.
			$recorded[ Refused_Coupon::repeat_key( (string) ( $coupon->get_meta( Refused_Coupon::META_KEY, true )['code'] ?? '' ), $coupon->get_meta( Pos_Uuid::META_KEY, true ), $coupon->get_discount() ) ] = $coupon->get_code();
			$intent = Quick_Discount::intent_from_item( $coupon );
			if ( null !== $intent ) {
				$stored_intents[ Quick_Discount::set_key( $coupon->get_code(), null ) ] = $intent;
			}
		}
		foreach ( $payload['coupon_lines'] as $i => $line ) {
			$code = is_array( $line ) ? ( $line['code'] ?? null ) : null;
			// A re-pushed offline claim the store recorded (Refused_Coupon) names the refused code: it is that item.
			$repeat = is_string( $code ) && Refused_Coupon::is_claim( $line ) ? Refused_Coupon::repeat_key( $code, Pos_Uuid::read_valid_uuid_from_meta( is_array( $line['meta_data'] ?? null ) ? $line['meta_data'] : array() ), $line['discount'] ?? '' ) : '';
			if ( '' !== $repeat && isset( $recorded[ $repeat ] ) ) {
				$code = $recorded[ $repeat ];
				$payload['coupon_lines'][ $i ]['code'] = $code;
			}
			$intent = is_string( $code ) ? ( $stored_intents[ Quick_Discount::set_key( $code, null ) ] ?? null ) : null;
			if ( null === $intent || ! is_array( $line['meta_data'] ?? array() ) || null !== Quick_Discount::intent_from_line( $line )
				|| ( isset( $line['discount_type'] ) && $intent['discount_type'] !== $line['discount_type'] )
				|| ( isset( $line['nominal_amount'] ) && (float) $intent['amount'] !== (float) $line['nominal_amount'] ) ) {
				continue;
			}
			foreach ( $line['meta_data'] ?? array() as $entry ) {
				$value = Meta_Entry::value( $entry );
				$value = is_string( $value ) ? json_decode( $value, true ) : $value;
				if ( is_array( $value ) && isset( $value['discount_type'] )
					&& ( $intent['discount_type'] !== $value['discount_type'] || (float) ( $value['amount'] ?? 0 ) !== (float) $intent['amount']
						|| ( isset( $value['label'] ) && ! is_string( $value['label'] ) )
						|| ( is_string( $value['label'] ?? null ) ? sanitize_text_field( $value['label'] ) : '' ) !== ( $intent['label'] ?? '' ) ) ) {
					continue 2;
				}
			}
			$payload['coupon_lines'][ $i ]['meta_data'][] = array(
				'key'   => Quick_Discount::META_KEY,
				'value' => $intent,
			);
		}

		$requested_codes = array();
		$all_lines_valid = true;
		foreach ( $payload['coupon_lines'] as $line ) {
			$code = is_array( $line ) ? ( $line['code'] ?? null ) : null;
			if ( ! is_string( $code ) || '' === trim( $code ) ) {
				// A malformed line must reach wc/v3 so its canonical "Coupon code is
				// required" validation fires — skipping here would silently ack it.
				$all_lines_valid = false;
				break;
			}
			$intent = Quick_Discount::intent_from_line( $line );
			if ( is_wp_error( $intent ) ) {
				// Keep invalid intent in the payload for the writer's pre-forward 400.
				$all_lines_valid = false;
				break;
			}
			$requested_codes[] = Quick_Discount::set_key( $code, $intent );
		}
		$existing_codes = array_map(
			static function ( $coupon ) {
				return Quick_Discount::set_key( $coupon->get_code(), Quick_Discount::intent_from_item( $coupon ) );
			},
			array_values( $order->get_coupons() )
		);
		sort( $requested_codes );
		sort( $existing_codes );

		// A deleted line re-added under the same code and intent is a new line, not an unchanged set: the removed row is not kept.
		if ( $all_lines_valid && $requested_codes === $existing_codes && array() === array_intersect_key( $deleted_coupon_ids, $order->get_coupons() ) ) {
			unset( $payload['coupon_lines'] );
			return $payload;
		}

		foreach ( $payload['coupon_lines'] as $i => $line ) {
			if ( is_array( $line ) ) {
				unset( $payload['coupon_lines'][ $i ]['id'] );
			}
		}
		$payload['coupon_lines'] = array_values( $payload['coupon_lines'] );

		return $payload;
	}

	/**
	 * Re-apply an unchanged coupon set when the update posts lines to an unpaid order.
	 *
	 * Without it, a line added under a saved coupon moves the totals but leaves each coupon
	 * line at its old discount. recalculate_coupons() matches coupon items by code, so their
	 * ids survive. It saves and reads the lines by id, so call it once the posted lines are
	 * saved and outside any save hook. A paid order is never re-priced.
	 *
	 * @param \WP_REST_Request|array $posted The v1 request, or the forwarded v2 payload.
	 * @param \WC_Abstract_Order     $order  The order the update wrote.
	 *
	 * @return bool True if coupons were recalculated.
	 */
	public static function reapply_unchanged_coupons( $posted, \WC_Abstract_Order $order ): bool {
		$posts_lines = isset( $posted['line_items'] ) || isset( $posted['fee_lines'] ) || isset( $posted['shipping_lines'] );
		if ( ! $posts_lines || array() === $order->get_coupons() || ! $order->needs_payment() ) {
			return false;
		}
		$order->recalculate_coupons();
		return true;
	}

	/**
	 * Whether a posted coupon line is a deletion marker: a synced line (a canonical
	 * positive integer id, as an int or a digit string) whose `code` key is present
	 * and null. Anything else — no `code` key, an empty code, a missing, zero,
	 * negative, fractional or exponent id — is malformed and still reaches wc/v3,
	 * whose own validation answers ("Coupon code is required" / "Coupon item ID is
	 * readonly").
	 *
	 * @param mixed $line A posted coupon line.
	 *
	 * @return bool
	 */
	public static function is_coupon_deletion_marker( $line ): bool {
		if ( ! is_array( $line ) || ! array_key_exists( 'code', $line ) || null !== $line['code'] ) {
			return false;
		}
		$id = $line['id'] ?? null;
		if ( is_int( $id ) ) {
			return $id > 0;
		}
		return is_string( $id ) && ctype_digit( $id ) && (int) $id > 0;
	}
}
