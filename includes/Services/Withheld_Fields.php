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
	 * WP_User_Query var that marks a /wp/v2/users query run for a user whose email is withheld
	 * from the requester (#2980), so the search-column filter touches that query only.
	 */
	private const NO_EMAIL_QUERY = 'wcpos_withhold_user_email';

	/**
	 * Columns a /wp/v2/users search uses when withholding leaves none: core's REST columns
	 * without user_email (a term with `@` searches the email column alone).
	 */
	private const NON_EMAIL_SEARCH_COLUMNS = array( 'ID', 'user_login', 'user_nicename', 'display_name' );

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
	 * Remove cost whoever the user is, for output that someone other than the signed-in user
	 * can read.
	 *
	 * @param mixed $data Response data.
	 * @return mixed
	 */
	public static function without_costs( $data ) {
		$removed = false;
		// Works on the PHP data, not through strip(), which removes nothing when PHP cannot decode
		// the JSON again (a key starting with NUL).
		return self::remove( $data, array_flip( self::MAP['view_woocommerce_pos_costs'] ), $removed );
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
		// The /wp/v2/users hooks run inside the callback, so they are added here, before it; each
		// checks its own request or query.
		if ( self::withholds_user_email( $request ) && ! has_filter( 'rest_user_query', array( self::class, 'filter_user_query' ) ) ) {
			add_filter( 'rest_prepare_user', array( self::class, 'filter_user' ), 999, 3 );
			add_filter( 'rest_user_query', array( self::class, 'filter_user_query' ), 999, 2 );
			add_filter( 'user_search_columns', array( self::class, 'filter_user_search_columns' ), PHP_INT_MAX, 3 );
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
	 * Whether /wp/v2/users withholds other users' email from this request (#2980): a POS-token
	 * request from a user without the customer-details permission. Cookie, application-password
	 * and other auth keep core's behaviour.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	private static function withholds_user_email( WP_REST_Request $request ): bool {
		return self::applies_to( $request ) && ! user_can( get_current_user_id(), self::CUSTOMER_DETAILS );
	}

	/**
	 * Drop another user's `email` from a /wp/v2/users record, in every context. The user's own
	 * email stays.
	 *
	 * @param mixed $response Prepared user.
	 * @param mixed $user     User.
	 * @param mixed $request  Request.
	 * @return mixed
	 */
	public static function filter_user( $response, $user, $request ) {
		if ( ! $response instanceof \WP_REST_Response || ! $user instanceof \WP_User || ! $request instanceof WP_REST_Request
			|| get_current_user_id() === (int) $user->ID || ! self::withholds_user_email( $request ) ) {
			return $response;
		}
		$data = $response->get_data();
		if ( \is_array( $data ) && array_key_exists( 'email', $data ) ) {
			unset( $data['email'] );
			$response->set_data( $data );
		}
		return $response;
	}

	/**
	 * Mark a /wp/v2/users query whose email is withheld, and ignore `orderby=email`, an ordering
	 * oracle: the query falls back to the route's default order, by name.
	 *
	 * @param mixed $args    WP_User_Query args.
	 * @param mixed $request Request.
	 * @return mixed
	 */
	public static function filter_user_query( $args, $request ) {
		if ( ! \is_array( $args ) || ! $request instanceof WP_REST_Request || ! self::withholds_user_email( $request ) ) {
			return $args;
		}
		$args[ self::NO_EMAIL_QUERY ] = true;
		if ( \is_string( $args['orderby'] ?? null ) && \in_array( strtolower( $args['orderby'] ), array( 'email', 'user_email' ), true ) ) {
			$args['orderby'] = 'display_name';
		}
		return $args;
	}

	/**
	 * Take user_email out of a marked query's search, so a term cannot match by email.
	 *
	 * @param mixed  $columns Search columns.
	 * @param string $search  Search term.
	 * @param mixed  $query   WP_User_Query.
	 * @return mixed
	 */
	public static function filter_user_search_columns( $columns, $search, $query ) {
		if ( ! \is_array( $columns ) || ! $query instanceof \WP_User_Query || true !== $query->get( self::NO_EMAIL_QUERY ) ) {
			return $columns;
		}
		$columns = array_values( array_diff( $columns, array( 'user_email' ) ) );
		return array() === $columns ? self::NON_EMAIL_SEARCH_COLUMNS : $columns;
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
			// A protected or private property: PHP cannot assign its NUL-led name, and JSON leaves it out.
			if ( $is_object && 0 === strpos( (string) $key, "\0" ) ) {
				$removed = true;
				continue;
			}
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
