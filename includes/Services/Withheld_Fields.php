<?php
/**
 * Fields a user's data permissions withhold from what WCPOS serves and accepts.
 *
 * @package WCPOS\WooCommercePOS\Services
 */

namespace WCPOS\WooCommercePOS\Services;

use stdClass;
use WP_REST_Request;

/**
 * Withholds the keys a user lacks the permission for: absent, never null.
 *
 * The response is stripped once, at the outermost serving seam, and the request once,
 * before the callbacks; read sites never strip. Revisions hash what the user is sent.
 */
final class Withheld_Fields {
	/**
	 * Permission => keys it guards. A key is removed wherever it appears as an object
	 * key, and a meta_data entry is removed when its `key` is one of them.
	 */
	private const MAP = array(
		'view_woocommerce_pos_costs' => array( 'cost_of_goods_sold', '_cogs_value', '_cogs_total_value', '_cogs_value_is_additive' ),
	);

	/**
	 * The permission that guards customer contact details (roadmap#633). Unlike cost, its keys
	 * are shape-scoped: `email`, `phone` and `address_1` also sit on cashier, store and settings
	 * records, which a flat MAP entry would strip.
	 */
	private const CUSTOMER_DETAILS = 'view_woocommerce_pos_customer_details';

	/**
	 * Objects whose contact keys the permission guards (roadmap#633): an order's or customer's
	 * addresses, and the receipt data's `customer.*_address`.
	 */
	private const ADDRESS_PARENTS = array( 'billing', 'shipping', 'billing_address', 'shipping_address' );

	/**
	 * Contact keys withheld inside an address parent (roadmap#633). The names and `city`, `state`,
	 * `postcode` and `country` stay: the till taxes a named sale by them (MAP §1.4). A front-desk
	 * ruling on the list changes this constant only.
	 */
	private const CUSTOMER_DETAIL_KEYS = array( 'email', 'phone', 'company', 'address_1', 'address_2' );

	/**
	 * Entry for a customer record's top-level `email`: an `email` in an object that also has a
	 * `billing` key, which only a customer record has (roadmap#633).
	 */
	private const CUSTOMER_EMAIL = 'billing+email';

	/**
	 * Order meta that copies the whole address, email and phone included (roadmap#633): HPOS
	 * serves the search indexes in `meta_data`, where the scoped entries do not reach.
	 */
	private const CUSTOMER_DETAIL_META = array( '_billing_address_index', '_shipping_address_index' );

	/**
	 * Keys withheld from a user. User 0 lacks every permission (fail closed).
	 *
	 * Flat entries name a key anywhere. Customer-detail entries are scoped: `parent.key` names a
	 * key inside an address parent, and `billing+email` a top-level customer email.
	 *
	 * @param int $user_id User id.
	 * @return string[]
	 */
	public static function withheld_for( int $user_id ): array {
		$withheld = array();
		foreach ( self::MAP as $permission => $keys ) {
			if ( $user_id <= 0 || ! user_can( $user_id, $permission ) ) {
				$withheld = array_merge( $withheld, $keys );
			}
		}
		if ( $user_id <= 0 || ! user_can( $user_id, self::CUSTOMER_DETAILS ) ) {
			foreach ( self::ADDRESS_PARENTS as $parent ) {
				foreach ( self::CUSTOMER_DETAIL_KEYS as $key ) {
					$withheld[] = $parent . '.' . $key;
				}
			}
			$withheld[] = self::CUSTOMER_EMAIL;
			$withheld   = array_merge( $withheld, self::CUSTOMER_DETAIL_META );
		}
		return $withheld;
	}

	/**
	 * Remove withheld keys, recursively. Returns $data itself when nothing was removed.
	 *
	 * @param mixed    $data     Response data.
	 * @param string[] $withheld Keys to remove.
	 * @return mixed
	 */
	public static function strip( $data, array $withheld ) {
		if ( array() === $withheld || ( ! \is_array( $data ) && ! \is_object( $data ) ) ) {
			return $data;
		}
		// Objects (WC_Meta_Data, JsonSerializable) are seen as they will be sent; an empty
		// object stays an object.
		$normalised = json_decode( (string) wp_json_encode( $data ) );
		$removed    = false;
		$stripped   = self::remove( $normalised, array_flip( $withheld ), $removed );
		return $removed ? $stripped : $data;
	}

	/**
	 * Whether the request is served under the permission contract: a WCPOS route, or
	 * any route when the current user was authenticated by a WCPOS token.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public static function applies_to( WP_REST_Request $request ): bool {
		if ( 1 === preg_match( '#^/wcpos/v[12](/|$)#i', (string) $request->get_route() ) ) {
			return true;
		}
		$token_user = Auth::instance()->token_user_id();
		return $token_user > 0 && get_current_user_id() === $token_user;
	}

	/**
	 * The form a revision hashes: what the current user is sent.
	 *
	 * @param array $data Record about to be hashed.
	 */
	public static function project_for_revision( array $data ): array {
		$stripped = self::strip( $data, self::withheld_for( get_current_user_id() ) );
		if ( $stripped === $data ) {
			return $data;
		}
		return (array) json_decode( (string) wp_json_encode( $stripped ), true );
	}

	/**
	 * Strip the response just before it is echoed.
	 *
	 * @param mixed           $result  Response data.
	 * @param mixed           $server  REST server.
	 * @param WP_REST_Request $request Request.
	 * @return mixed
	 */
	public static function filter_response( $result, $server, $request ) {
		if ( ! $request instanceof WP_REST_Request || ! self::applies_to( $request ) ) {
			return $result;
		}
		return self::strip( $result, self::withheld_for( get_current_user_id() ) );
	}

	/**
	 * Strip the callback's response before rest_post_dispatch, where _fields selects by index.
	 *
	 * @param mixed           $response Callback response.
	 * @param mixed           $handler  Route handler.
	 * @param WP_REST_Request $request  Request.
	 * @return mixed
	 */
	public static function filter_callback_response( $response, $handler, $request ) {
		if ( ! $request instanceof WP_REST_Request || ! self::applies_to( $request ) ) {
			return $response;
		}
		$withheld = array_flip( self::withheld_for( get_current_user_id() ) );
		if ( array() === $withheld || ( ! $response instanceof \WP_HTTP_Response && ! \is_array( $response ) ) ) {
			return $response;
		}
		$removed  = false;
		$stripped = self::remove( $response instanceof \WP_HTTP_Response ? $response->get_data() : $response, $withheld, $removed );
		if ( ! $removed ) {
			return $response;
		}
		if ( \is_array( $response ) ) {
			return $stripped;
		}
		$response->set_data( $stripped );
		return $response;
	}

	/**
	 * Drop withheld keys from a write before any callback reads it.
	 *
	 * @param mixed           $response Response so far.
	 * @param mixed           $handler  Route handler.
	 * @param WP_REST_Request $request  Request.
	 * @return mixed
	 */
	public static function filter_request( $response, $handler, $request ) {
		if ( ! $request instanceof WP_REST_Request || ! self::applies_to( $request ) ) {
			return $response;
		}
		$withheld = array_flip( self::withheld_for( get_current_user_id() ) );
		if ( array() === $withheld ) {
			return $response;
		}
		// A scoped (customer-detail) key is dropped only when empty, so it cannot wipe the stored
		// value; a typed value is kept, so the cashier can enter details they cannot read back.
		$json = $request->get_json_params();
		if ( \is_array( $json ) ) {
			$removed  = false;
			$stripped = self::remove( $json, $withheld, $removed, true );
			foreach ( $removed ? $json : array() as $key => $value ) {
				if ( ! array_key_exists( $key, $stripped ) ) {
					unset( $request[ $key ] );
				} elseif ( $stripped[ $key ] !== $value ) {
					$request->set_param( $key, $stripped[ $key ] );
				}
			}
		}
		// Last, so each source keeps its own stripped values.
		$sources = array(
			'get_body_params'  => 'set_body_params',
			'get_query_params' => 'set_query_params',
		);
		foreach ( $sources as $get => $set ) {
			$removed  = false;
			$stripped = self::remove( $request->$get(), $withheld, $removed, true );
			if ( $removed ) {
				$request->$set( $stripped );
			}
		}
		return $response;
	}

	/**
	 * Remove withheld keys from arrays and plain objects.
	 *
	 * @param mixed  $data       Node.
	 * @param array  $withheld   Withheld keys, flipped.
	 * @param bool   $removed    Set true when anything was removed.
	 * @param bool   $empty_only True on a request: a scoped key is removed only when '' or null.
	 * @param string $parent     Key the node sits under.
	 * @return mixed
	 */
	private static function remove( $data, array $withheld, bool &$removed, bool $empty_only = false, string $parent = '' ) {
		if ( ! \is_array( $data ) && ! $data instanceof stdClass ) {
			return $data;
		}
		$is_object = $data instanceof stdClass;
		$out       = $is_object ? new stdClass() : array();
		$nodes     = (array) $data;
		$customer  = isset( $withheld[ self::CUSTOMER_EMAIL ] ) && array_key_exists( 'billing', $nodes );
		foreach ( $nodes as $key => $value ) {
			if ( \is_string( $key ) && isset( $withheld[ $key ] ) ) {
				$removed = true;
				continue;
			}
			$scoped = isset( $withheld[ $parent . '.' . $key ] ) || ( $customer && 'email' === $key );
			if ( $scoped && ( ! $empty_only || '' === $value || null === $value ) ) {
				$removed = true;
				continue;
			}
			if ( 'meta_data' === $key && \is_array( $value ) ) {
				$value = self::remove_meta( $value, $withheld, $removed );
			}
			$value = self::remove( $value, $withheld, $removed, $empty_only, (string) $key );
			if ( $is_object ) {
				$out->$key = $value;
			} else {
				$out[ $key ] = $value;
			}
		}
		return $out;
	}

	/**
	 * Remove meta_data entries whose key is withheld.
	 *
	 * @param array $meta     Meta entries.
	 * @param array $withheld Withheld keys, flipped.
	 * @param bool  $removed  Set true when anything was removed.
	 */
	private static function remove_meta( array $meta, array $withheld, bool &$removed ): array {
		$kept = array();
		foreach ( $meta as $index => $entry ) {
			$key = \is_array( $entry ) ? ( $entry['key'] ?? null ) : ( \is_object( $entry ) ? ( $entry->key ?? null ) : null );
			if ( \is_string( $key ) && isset( $withheld[ $key ] ) ) {
				$removed = true;
				continue;
			}
			$kept[ $index ] = $entry;
		}
		return array_keys( $meta ) === range( 0, \count( $meta ) - 1 ) ? array_values( $kept ) : $kept;
	}
}
