<?php
/**
 * Tax ID Writer.
 *
 * Persists a normalised TaxId[] list onto a WooCommerce order or user. Each
 * entry is dispatched to the meta key resolved by Tax_Id_Detector's write map
 * (settings overrides → active plugin → populated-key inference → defaults).
 *
 * Writer behaviour:
 *   - Per-type dispatch by write_map.
 *   - Aelia EU VAT Assistant detection: when the resolved key is `_eu_vat_data`,
 *     write the structured array form rather than a flat string.
 *   - Ownership tracking: meta keys WCPOS wrote on this object are recorded in
 *     `_wcpos_tax_ids_owned_keys`. Used to safely strip on uninstall without
 *     touching keys owned by other plugins.
 *   - A key whose number WCPOS did not write is never updated or deleted. It
 *     is named in the plan's `left` element and in the log.
 *   - Verification metadata: when present, mirrored into the
 *     `_wcpos_tax_ids_verified` sidecar.
 *
 * Pure-logic helpers are exposed as statics so dispatch behaviour is unit
 * testable without hitting the database.
 *
 * @package WCPOS\WooCommercePOS
 */

namespace WCPOS\WooCommercePOS\Services;

use WC_Abstract_Order;
use WCPOS\WooCommercePOS\Logger;
use WCPOS\WooCommercePOS\Sync\Meta_Entry;

/**
 * Tax_Id_Writer class.
 */
class Tax_Id_Writer {
	/**
	 * Sidecar meta key tracking which meta keys WCPOS wrote on this object.
	 *
	 * @var string
	 */
	const OWNED_KEYS_META_KEY = '_wcpos_tax_ids_owned_keys';

	/**
	 * Sidecar meta key for verification metadata.
	 *
	 * @var string
	 */
	const VERIFIED_META_KEY = '_wcpos_tax_ids_verified';

	/**
	 * Normalise a raw TaxId[] payload into the canonical shape, dropping invalid
	 * entries.
	 *
	 * @param array<int,mixed> $tax_ids Raw input.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public static function normalize_input( array $tax_ids ): array {
		$out = array();
		foreach ( $tax_ids as $entry ) {
			if ( ! \is_array( $entry ) ) {
				continue;
			}

			$type  = isset( $entry['type'] ) ? (string) $entry['type'] : '';
			$value = isset( $entry['value'] ) ? (string) $entry['value'] : '';

			if ( '' === $value ) {
				continue;
			}
			if ( ! Tax_Id_Types::is_valid_type( $type ) ) {
				$type = Tax_Id_Types::TYPE_OTHER;
			}

			$normalized = self::normalize_value( $value );
			if ( '' === $normalized ) {
				continue;
			}

			$row = array(
				'type'    => $type,
				'value'   => $normalized,
				'country' => isset( $entry['country'] ) && '' !== $entry['country']
					? strtoupper( (string) $entry['country'] )
					: Tax_Id_Types::country_for_type( $type ),
				'label'   => isset( $entry['label'] ) && '' !== $entry['label'] ? (string) $entry['label'] : null,
			);

			if ( isset( $entry['verified'] ) && \is_array( $entry['verified'] ) ) {
				$row['verified'] = $entry['verified'];
			}

			$out[] = $row;
		}

		return self::dedupe( $out );
	}

	/**
	 * Build the meta updates that should be applied for a given TaxId[] list.
	 *
	 * Returned shape:
	 *   array(
	 *       'updates'   => array<string,mixed>, // meta_key => meta_value to write
	 *       'owned'     => string[],            // keys WCPOS now owns on this object
	 *       'verified'  => array<int,array>,    // verification sidecar payload
	 *   )
	 *
	 * Pure logic — no I/O. The caller is responsible for applying `updates`
	 * (via `update_post_meta` / `update_user_meta`) and persisting `owned` /
	 * `verified` to the sidecar keys.
	 *
	 * @param array<int,array<string,mixed>> $tax_ids   Normalised TaxId[] list.
	 * @param array<string,string>           $write_map Per-type → meta-key map.
	 *
	 * @return array{updates:array<string,mixed>,owned:array<int,string>,verified:array<int,array<string,mixed>>}
	 */
	public static function build_updates( array $tax_ids, array $write_map ): array {
		$updates  = array();
		$owned    = array();
		$verified = array();

		// Group entries by resolved meta key — multiple types can share a key
		// (e.g. eu_vat + gb_vat → _billing_vat_number) but only one value can
		// be persisted there. First-seen wins.
		foreach ( $tax_ids as $entry ) {
			$type     = $entry['type'];
			$meta_key = $write_map[ $type ] ?? '';
			if ( '' === $meta_key ) {
				continue;
			}

			if ( '_eu_vat_data' === $meta_key ) {
				// Aelia structured array.
				if ( ! isset( $updates[ $meta_key ] ) ) {
					$updates[ $meta_key ] = array(
						'vat_number' => $entry['value'],
						'country'    => $entry['country'] ?? '',
						'is_valid'   => isset( $entry['verified']['status'] )
							? 'verified' === $entry['verified']['status']
							: false,
					);
				}
			} elseif ( ! isset( $updates[ $meta_key ] ) ) {
				$updates[ $meta_key ] = self::format_value_with_country( $entry );
			}

			if ( ! \in_array( $meta_key, $owned, true ) ) {
				$owned[] = $meta_key;
			}

			if ( isset( $entry['verified'] ) && \is_array( $entry['verified'] ) ) {
				$verified[] = array(
					'type'     => $type,
					'value'    => $entry['value'],
					'verified' => $entry['verified'],
				);
			}
		}

		return array(
			'updates'  => $updates,
			'owned'    => $owned,
			'verified' => $verified,
		);
	}

	/**
	 * The per-type write map for a normalized list, or nothing for an empty one.
	 *
	 * An empty list resolves no keys, so it needs no map. Asking the detector
	 * for one ran its recent-order scan on every POS order push (the app always
	 * sends `tax_ids`, usually empty), and that scan was the straw that
	 * exhausted a 128 MB request on a 5,500-order store.
	 *
	 * @param array<int,array<string,mixed>> $normalized Normalized TaxId[] input.
	 * @param null|array<string,string>      $write_map  Caller-supplied map, if any.
	 *
	 * @return array<string,string>
	 */
	private static function resolve_write_map( array $normalized, $write_map ): array {
		if ( \is_array( $write_map ) ) {
			return $write_map;
		}
		if ( array() === $normalized ) {
			return array();
		}

		return ( new Tax_Id_Detector() )->summary()['write_map'];
	}

	/**
	 * Drop the `meta_data` rows of an update that `tax_ids` in the same request already decides.
	 *
	 * The till sends back the meta it last pulled, so such a row can be older than the stored number.
	 * WooCommerce saves the rows before plan_write() looks, and would replace another plugin's number unseen.
	 *
	 * @param array<int,mixed>         $rows        The request's `meta_data`: arrays or objects.
	 * @param array<int,mixed>         $tax_ids     The request's raw TaxId[].
	 * @param array<int,\WC_Meta_Data> $stored      The record's stored meta.
	 * @param bool                     $is_customer Customers hold both spellings of a key as one field.
	 *
	 * @return array<int,mixed> The rows to forward, in the same order.
	 */
	public static function without_tax_id_rows( array $rows, array $tax_ids, array $stored, bool $is_customer ): array {
		$incoming = self::normalize_input( $tax_ids );
		$keys     = array_merge(
			array( Tax_Id_Reader::CANONICAL_META_KEY, self::OWNED_KEYS_META_KEY, self::VERIFIED_META_KEY ),
			self::build_updates( $incoming, self::resolve_write_map( $incoming, null ) )['owned']
		);
		foreach ( $stored as $meta ) {
			if ( self::OWNED_KEYS_META_KEY === $meta->key ) {
				$keys = array_merge( $keys, array_diff( array_filter( (array) $meta->value, 'is_string' ), array( '' ) ) );
			}
		}

		$decided = static function ( $key ) use ( $keys, $is_customer ): bool {
			foreach ( \is_scalar( $key ) ? $keys : array() as $tax_key ) {
				if ( (string) $key === $tax_key || ( $is_customer && ltrim( (string) $key, '_' ) === ltrim( $tax_key, '_' ) ) ) {
					return true;
				}
			}
			return false;
		};

		// WooCommerce resolves a row by its id first, so a row with another key would rename the stored one.
		$ids = array();
		foreach ( $stored as $meta ) {
			if ( $decided( $meta->key ) ) {
				$ids[] = (int) $meta->id;
			}
		}

		return array_values(
			array_filter(
				$rows,
				static function ( $row ) use ( $decided, $ids ): bool {
					$id = \is_array( $row ) ? ( $row['id'] ?? null ) : ( \is_object( $row ) ? ( $row->id ?? null ) : null );
					return ! $decided( Meta_Entry::key( $row ) ) && ! ( is_numeric( $id ) && \in_array( (int) $id, $ids, true ) );
				}
			)
		);
	}

	/**
	 * Decide what a write changes, leaving every key whose number WCPOS did not write.
	 *
	 * @param array<int,mixed>          $tax_ids     Raw TaxId[] input.
	 * @param null|array<string,string> $write_map   Caller-supplied map, if any.
	 * @param mixed                     $raw_stored  Stored `_wcpos_tax_ids` value.
	 * @param mixed                     $raw_owned   Stored `_wcpos_tax_ids_owned_keys` value.
	 * @param callable                  $read        Reads the value a write to an order-style key would replace.
	 * @param null|callable             $read_shadow Customers only: reads the underscored variant of the key.
	 *
	 * @return array{plan:array{updates:array<string,mixed>,owned:array<int,string>,verified:array<int,array<string,mixed>>,left:array<string,string>},list:null|array<int,array<string,mixed>>,clear:array<int,string>}
	 *         list: the list to store, null to delete it. clear: owned keys to delete.
	 */
	private static function plan_write( array $tax_ids, $write_map, $raw_stored, $raw_owned, callable $read, $read_shadow = null ): array {
		$incoming = self::normalize_input( $tax_ids );
		$map      = self::resolve_write_map( $incoming, $write_map );
		$sent     = self::canonicalize_for_storage( $incoming );
		$stored   = Tax_Id_Reader::parse_canonical( $raw_stored );
		$owned    = array_filter(
			(array) $raw_owned,
			static function ( $meta_key ) {
				return \is_string( $meta_key ) && '' !== $meta_key;
			}
		);

		if ( null !== $read_shadow ) {
			// Both spellings are one customer field, so keep the owned one. Only the exact `_eu_vat_data` holds Aelia's array, so never change to or from it.
			foreach ( array_diff( $map, $owned, array( '_eu_vat_data' ) ) as $type => $mapped_key ) {
				foreach ( array_diff( $owned, array( '_eu_vat_data' ) ) as $meta_key ) {
					if ( ltrim( $meta_key, '_' ) === ltrim( $mapped_key, '_' ) ) {
						$map[ $type ] = $meta_key;
					}
				}
			}
		}

		$current = array();
		$changed = array();
		if ( null !== $stored ) {
			foreach ( $owned as $meta_key ) {
				$current[ $meta_key ] = $read( $meta_key );
				if ( '' === $current[ $meta_key ] && null !== $read_shadow ) {
					$current[ $meta_key ] = $read_shadow( $meta_key );
				}
			}
			$changed = Tax_Id_Reader::changed_keys( $stored, $current );
		}

		$left    = array();
		$records = array();
		foreach ( $changed as $meta_key => $change ) {
			if ( array() === Tax_Id_Reader::changed_keys( $sent, array( $meta_key => $current[ $meta_key ] ) ) ) {
				continue; // The till sent this number back, so the key counts as ours from now on.
			}
			$left[ $meta_key ] = $change['number'];
			if ( null !== $change['entry'] ) {
				$records[ $change['entry'] ] = $stored[ $change['entry'] ];
			}
		}

		// The till never saw what a key outside the reader's list held before the first write to it.
		$known = array_merge( $stored ?? array(), $sent );
		foreach ( array_keys( self::build_updates( $incoming, $map )['updates'] ) as $meta_key ) {
			// The reader looks up customer meta without the underscore, so there both spellings are the same key. It never shows a plain number in `eu_vat_data`.
			$reader_key = null === $read_shadow || 'eu_vat_data' === $meta_key ? $meta_key : '_' . ltrim( $meta_key, '_' );
			if ( \in_array( $meta_key, $owned, true ) || isset( Tax_Id_Reader::ORDER_FALLBACK_KEYS[ $reader_key ] ) ) {
				continue;
			}
			foreach ( Tax_Id_Reader::changed_keys( $known, array( $meta_key => $read( $meta_key ) ) ) as $change ) {
				$left[ $meta_key ] = $change['number'];
			}
		}

		// Drop the number the till sent for a changed key, the stale one if it is there. A number that only shared the key stays.
		foreach ( array_intersect_key( $changed, $left ) as $meta_key => $change ) {
			$others = array();
			$record = null === $change['entry'] ? '' : $stored[ $change['entry'] ]['type'] . '|' . $stored[ $change['entry'] ]['value'];
			$drop   = null;
			foreach ( $stored as $index => $entry ) {
				if ( $index !== $change['entry'] ) {
					$others[] = $entry['type'] . '|' . $entry['value'];
				}
			}
			foreach ( $incoming as $index => $entry ) {
				$number = $entry['type'] . '|' . $sent[ $index ]['value'];
				if ( ( $map[ $entry['type'] ] ?? '' ) === $meta_key && ( $number === $record || ( null === $drop && ! \in_array( $number, $others, true ) ) ) ) {
					$drop = $index;
				}
			}
			if ( null !== $drop ) {
				unset( $incoming[ $drop ] );
			}
		}

		$untouched       = $changed + $left;
		$plan            = self::build_updates( $incoming, $map );
		$plan['updates'] = array_diff_key( $plan['updates'], $untouched );
		$plan['owned']   = array_values( array_unique( array_merge( $plan['owned'], array_keys( $untouched ) ) ) );

		// Keep what WCPOS wrote to a changed key on record, so the same stale list gets the same answer again.
		krsort( $records );
		$list = self::canonicalize_for_storage( $incoming );
		foreach ( $records as $record ) {
			$same = array_filter(
				$list,
				static function ( $entry ) use ( $record ) {
					return $entry['type'] === $record['type'] && $entry['value'] === $record['value'];
				}
			);
			if ( array() === $same ) {
				array_unshift( $list, $record );
			}
		}

		$clear = array_values( array_diff( $owned, $plan['owned'] ) );
		if ( null !== $stored && null !== $read_shadow ) {
			foreach ( $clear as $meta_key ) {
				foreach ( Tax_Id_Reader::changed_keys( $stored, array( $meta_key => $read_shadow( $meta_key ) ) ) as $change ) {
					$left[ $meta_key ] = $change['number'];
				}
			}
		}
		$plan['left'] = $left;

		return array(
			'plan'  => $plan,
			// An empty list is stored too while a key is left, or the next write could not tell that it changed.
			'list'  => array() === $list && array() === $untouched ? null : $list,
			'clear' => $clear,
		);
	}

	/**
	 * Log each key that was left as another plugin saved it. The number is never logged.
	 *
	 * @param string               $record Either `order` or `customer`.
	 * @param int                  $id     Record ID.
	 * @param array<string,string> $left   Order-style meta key => number left in place.
	 */
	private static function log_left( string $record, int $id, array $left ): void {
		foreach ( array_keys( $left ) as $meta_key ) {
			Logger::warning(
				sprintf( 'WCPOS %s #%d: the tax ID in %s was saved by another plugin, so it was left as it is.', $record, $id, $meta_key ),
				array( $record . '_id' => $id )
			);
		}
	}

	/**
	 * Persist the given TaxId[] list onto a WooCommerce order.
	 *
	 * @param WC_Abstract_Order         $order     Order.
	 * @param array<int,mixed>          $tax_ids   Raw TaxId[] input.
	 * @param null|array<string,string> $write_map Optional override; defaults to detector.
	 *
	 * @return array{updates:array<string,mixed>,owned:array<int,string>,verified:array<int,array<string,mixed>>,left:array<string,string>}
	 */
	public function write_for_order( WC_Abstract_Order $order, array $tax_ids, $write_map = null ): array {
		$write = self::plan_write(
			$tax_ids,
			$write_map,
			$order->get_meta( Tax_Id_Reader::CANONICAL_META_KEY, true ),
			$order->get_meta( self::OWNED_KEYS_META_KEY, true ),
			static function ( string $meta_key ) use ( $order ) {
				return $order->get_meta( $meta_key, true );
			}
		);
		$plan  = $write['plan'];

		// Wipe stale keys we previously owned but no longer need.
		foreach ( $write['clear'] as $stale_key ) {
			$order->delete_meta_data( $stale_key );
		}

		foreach ( $plan['updates'] as $meta_key => $meta_value ) {
			$order->update_meta_data( (string) $meta_key, $meta_value );
		}

		if ( null !== $write['list'] ) {
			$order->update_meta_data( Tax_Id_Reader::CANONICAL_META_KEY, wp_json_encode( $write['list'] ) );
		} else {
			$order->delete_meta_data( Tax_Id_Reader::CANONICAL_META_KEY );
		}

		if ( ! empty( $plan['owned'] ) ) {
			$order->update_meta_data( self::OWNED_KEYS_META_KEY, array_values( $plan['owned'] ) );
		} else {
			$order->delete_meta_data( self::OWNED_KEYS_META_KEY );
		}

		if ( ! empty( $plan['verified'] ) ) {
			$order->update_meta_data( self::VERIFIED_META_KEY, $plan['verified'] );
		} else {
			$order->delete_meta_data( self::VERIFIED_META_KEY );
		}

		// Posts storage adds a new row through add_metadata(), which unslashes, and WooCommerce
		// slashes strings only, so new arrays are slashed here for the save. Existing rows and
		// HPOS store the value as given.
		$slashed = array();
		if ( ! Order_Meta_Store::hpos() ) {
			foreach ( $order->get_meta_data() as $meta ) {
				if ( \in_array( $meta->key, array( '_eu_vat_data', self::VERIFIED_META_KEY ), true ) && empty( $meta->id ) && \is_array( $meta->value ) ) {
					$slashed[]   = array( $meta, $meta->value );
					$meta->value = wp_slash( $meta->value );
				}
			}
		}

		$order->save();

		foreach ( $slashed as list( $meta, $value ) ) {
			$meta->value = $value;
			$meta->apply_changes();
		}

		self::log_left( 'order', $order->get_id(), $plan['left'] );

		return $plan;
	}

	/**
	 * Persist the given TaxId[] list onto a WP user (customer record).
	 *
	 * User meta uses the un-prefixed key (WC convention) for billing_* fields,
	 * so we strip the leading underscore before writing.
	 *
	 * @param int                       $user_id   User ID.
	 * @param array<int,mixed>          $tax_ids   Raw TaxId[] input.
	 * @param null|array<string,string> $write_map Optional override.
	 *
	 * @return array{updates:array<string,mixed>,owned:array<int,string>,verified:array<int,array<string,mixed>>,left:array<string,string>}
	 */
	public function write_for_user( int $user_id, array $tax_ids, $write_map = null ): array {
		if ( $user_id <= 0 ) {
			return array(
				'updates'  => array(),
				'owned'    => array(),
				'verified' => array(),
				'left'     => array(),
			);
		}

		$write = self::plan_write(
			$tax_ids,
			$write_map,
			get_user_meta( $user_id, Tax_Id_Reader::CANONICAL_META_KEY, true ),
			get_user_meta( $user_id, self::OWNED_KEYS_META_KEY, true ),
			static function ( string $meta_key ) use ( $user_id ) {
				return get_user_meta( $user_id, ltrim( $meta_key, '_' ), true );
			},
			static function ( string $meta_key ) use ( $user_id ) {
				return get_user_meta( $user_id, $meta_key, true );
			}
		);
		$plan  = $write['plan'];

		// Wipe stale keys we previously owned but no longer need (user meta variant).
		foreach ( $write['clear'] as $stale_key ) {
			delete_user_meta( $user_id, ltrim( $stale_key, '_' ) );
			// Some plugins keep an underscore-prefixed shadow; clear it too, unless it holds their own number.
			if ( ! isset( $plan['left'][ $stale_key ] ) ) {
				delete_user_meta( $user_id, $stale_key );
			}
		}

		foreach ( $plan['updates'] as $meta_key => $meta_value ) {
			$user_key = ltrim( (string) $meta_key, '_' );
			// update_user_meta() unslashes the value it is given.
			update_user_meta( $user_id, $user_key, wp_slash( $meta_value ) );
		}

		if ( null !== $write['list'] ) {
			update_user_meta( $user_id, Tax_Id_Reader::CANONICAL_META_KEY, wp_slash( wp_json_encode( $write['list'] ) ) );
		} else {
			delete_user_meta( $user_id, Tax_Id_Reader::CANONICAL_META_KEY );
		}

		if ( ! empty( $plan['owned'] ) ) {
			update_user_meta( $user_id, self::OWNED_KEYS_META_KEY, array_values( $plan['owned'] ) );
		} else {
			delete_user_meta( $user_id, self::OWNED_KEYS_META_KEY );
		}

		if ( ! empty( $plan['verified'] ) ) {
			update_user_meta( $user_id, self::VERIFIED_META_KEY, wp_slash( $plan['verified'] ) );
		} else {
			delete_user_meta( $user_id, self::VERIFIED_META_KEY );
		}

		self::log_left( 'customer', $user_id, $plan['left'] );

		return $plan;
	}

	/**
	 * Snapshot the customer's tax IDs onto an order at create time. Reads from
	 * the customer record (via Tax_Id_Reader::read_for_user) and then writes the
	 * resulting list onto the order. No-op for guest customers (id <= 0).
	 *
	 * @param WC_Abstract_Order $order   Order being created.
	 * @param int               $user_id Customer ID.
	 *
	 * @return array{updates:array<string,mixed>,owned:array<int,string>,verified:array<int,array<string,mixed>>,left:array<string,string>}
	 */
	public function snapshot_from_user_to_order( WC_Abstract_Order $order, int $user_id ): array {
		if ( $user_id <= 0 ) {
			return array(
				'updates'  => array(),
				'owned'    => array(),
				'verified' => array(),
				'left'     => array(),
			);
		}

		$reader = new Tax_Id_Reader();
		$list   = $reader->read_for_user( $user_id, $order->get_billing_country() );
		if ( empty( $list ) ) {
			return array(
				'updates'  => array(),
				'owned'    => array(),
				'verified' => array(),
				'left'     => array(),
			);
		}

		return $this->write_for_order( $order, $list );
	}

	/**
	 * Format a tax ID value for storage. For VAT types we prefix the country
	 * (e.g. "DE123456789") if not already present, since most VAT-aware plugins
	 * expect that form.
	 *
	 * @param array<string,mixed> $entry Tax ID entry.
	 *
	 * @return string
	 */
	private static function format_value_with_country( array $entry ): string {
		$value   = (string) $entry['value'];
		$country = isset( $entry['country'] ) ? (string) $entry['country'] : '';
		$type    = (string) $entry['type'];

		$is_vat = \in_array(
			$type,
			array( Tax_Id_Types::TYPE_EU_VAT, Tax_Id_Types::TYPE_GB_VAT ),
			true
		);

		if ( $is_vat && '' !== $country && ! preg_match( '/^[A-Z]{2}/', $value ) ) {
			return $country . $value;
		}

		return $value;
	}

	/**
	 * Normalise a tax-ID value: trim, collapse whitespace, uppercase.
	 *
	 * @param string $value Raw value.
	 *
	 * @return string
	 */
	private static function normalize_value( string $value ): string {
		$value = trim( $value );
		if ( '' === $value ) {
			return '';
		}
		$value = (string) preg_replace( '/\s+/', '', $value );

		return strtoupper( $value );
	}

	/**
	 * Prepare the canonical WCPOS TaxId[] sidecar. This preserves the submitted
	 * type/country metadata while matching legacy VAT storage's country-prefixed
	 * value convention for round-trip compatibility.
	 *
	 * @param array<int,array<string,mixed>> $tax_ids Tax ID list.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	private static function canonicalize_for_storage( array $tax_ids ): array {
		$canonical = array();
		foreach ( $tax_ids as $tax_id ) {
			$tax_id['value'] = self::format_value_with_country( $tax_id );
			$canonical[]     = $tax_id;
		}

		return $canonical;
	}

	/**
	 * Dedupe a TaxId[] list by (type, value), keeping first occurrence.
	 *
	 * @param array<int,array<string,mixed>> $tax_ids Tax ID list.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	private static function dedupe( array $tax_ids ): array {
		$seen = array();
		$out  = array();
		foreach ( $tax_ids as $tax_id ) {
			$key = $tax_id['type'] . '|' . $tax_id['value'];
			if ( isset( $seen[ $key ] ) ) {
				continue;
			}
			$seen[ $key ] = true;
			$out[]        = $tax_id;
		}

		return $out;
	}
}
