<?php
/**
 * WCPOS_REST_API.
 *
 * @package WCPOS\WooCommercePOS
 */

namespace WCPOS\WooCommercePOS\API\V1\Traits;

use WC_Data;
use WCPOS\WooCommercePOS\Logger;
use WCPOS\WooCommercePOS\Services\Barcode_Field;
use WCPOS\WooCommercePOS\Services\Cashier_Pin;
use WCPOS\WooCommercePOS\Services\Order_Meta_Store;
use WCPOS\WooCommercePOS\Services\Pos_Order_Audit;
use WCPOS\WooCommercePOS\Services\Settings;
use WCPOS\WooCommercePOS\Sync\Meta_Normalizer;
use WCPOS\WooCommercePOS\Sync\Pos_Uuid;
use WCPOS\WooCommercePOS\Sync\Response_Telemetry;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Shared helpers for all WCPOS REST API controllers.
 */
trait WCPOS_REST_API {
	/**
	 * Drop malformed meta_data entries from a create/update request.
	 *
	 * Batch requests bypass per-item schema validation (WC's batch_items() calls
	 * create_item()/update_item() directly), and WC core's meta_data writes read
	 * $meta['key'] / $meta['value'] unguarded (verified through WC 10.4) — a
	 * malformed entry throws a TypeError on PHP 8, which 500s the batch after
	 * earlier items already persisted, so a client retry risks duplicate
	 * records. A present-but-malformed '_woocommerce_pos_uuid' is rejected with
	 * a 400 instead of dropped: dropping the client's dedupe key would mint a
	 * fresh server uuid on every retry — the duplicate-record outcome this
	 * sanitization exists to prevent — while a rejected item creates nothing
	 * and surfaces a visible per-item error.
	 *
	 * LANE SCOPE — v1 ONLY, deliberately NOT ported to v2 (lane audit 2026-08-10).
	 * This tolerance exists because a v1 BATCH is many records in one request, so
	 * one malformed entry could 500 the batch after earlier items had already
	 * persisted. The v2 push lane is one mutation per request: there is no
	 * half-applied batch to protect, so it forwards the payload and lets wc/v3's
	 * schema validation reject it, which surfaces a precise per-mutation error
	 * instead of silently discarding metadata. That divergence is a TRANSPORT
	 * difference, not lost parity, and is pinned from the v2 side by
	 * Test_Write_Controller::test_malformed_order_meta_data_passes_through_to_woo_validation().
	 * The v1 tests naming `not-an-object` are legacy pins for THIS lane; do not
	 * "restore" this behaviour on v2.
	 *
	 * @param WP_REST_Request $request Full details about the request.
	 *
	 * @return WP_Error|null WP_Error for a malformed POS uuid entry, null otherwise.
	 */
	protected function wcpos_sanitize_meta_data_param( WP_REST_Request $request ) {
		if ( ! isset( $request['meta_data'] ) || ! \is_array( $request['meta_data'] ) ) {
			return null;
		}

		$sanitized = array();
		foreach ( $request['meta_data'] as $meta ) {
			$key = \is_array( $meta ) && isset( $meta['key'] ) && \is_scalar( $meta['key'] ) ? (string) $meta['key'] : null;
			if ( '_woocommerce_pos_uuid' === $key && ( ! isset( $meta['value'] ) || ! Pos_Uuid::is_uuid( $meta['value'] ) ) ) {
				return new WP_Error(
					'woocommerce_pos_rest_invalid_uuid',
					__( 'Invalid _woocommerce_pos_uuid meta_data value.', 'woocommerce-pos' ),
					array( 'status' => 400 )
				);
			}
			if ( null === $key || ! array_key_exists( 'value', $meta ) ) {
				continue;
			}
			// This strip covers wcpos/v1 writes keyed by the cashier PIN record, in any letter case
			// (MySQL matches meta keys case-insensitively). WooCommerce 11.3.1+ also refuses
			// protected keys itself. On older WooCommerce a user who can already edit the customer
			// could remove or invalidate the record through other paths, but never forge a working
			// PIN, because the record's mac is bound to the user id.
			if ( 0 === strcasecmp( $key, Cashier_Pin::META_KEY ) ) {
				continue;
			}
			$sanitized[] = $meta;
		}

		$request['meta_data'] = $sanitized;

		return null;
	}

	/**
	 * Formats the response for all fetched posts into associative arrays.
	 *
	 * @param array $results The raw results from the database query.
	 *
	 * @return array An array of associative arrays with post information.
	 */
	public function wcpos_format_all_posts_response( $results ) {
		/**
		 * Performance notes:
		 * - Using a generator is faster than array_map when dealing with large datasets.
		 * - If date is in the format 'Y-m-d H:i:s' we just do preg_replace to 'Y-m-d\TH:i:s', rather than using wc_rest_prepare_date_response
		 *
		 * This resulted in execution time of 10% of the original time.
		 */
		return iterator_to_array(
			( function () use ( $results ) {
				foreach ( $results as $result ) {
					$result['id'] = (int) $result['id'];

					if ( isset( $result['date_modified_gmt'] ) ) {
						if ( preg_match( '/\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}/', $result['date_modified_gmt'] ) ) {
							$result['date_modified_gmt'] = preg_replace( '/(\d{4}-\d{2}-\d{2}) (\d{2}:\d{2}:\d{2})/', '$1T$2', $result['date_modified_gmt'] );
						} else {
								$result['date_modified_gmt'] = wc_rest_prepare_date_response( $result['date_modified_gmt'] );
						}
					}

					yield $result;
				}
			} )()
		);
	}

	/**
	 * BUG FIX: some servers are not returning the correct meta_data if it is left as WC_Meta_Data objects
	 * NOTE: it only seems to effect some versions of PHP, or some plugins are adding weird meta_data types
	 * The result is mata_data: [{}, {}, {}] ie: empty objects, I think json_encode can't handle the WC_Meta_Data objects.
	 *
	 * @param WC_Data $object The WC_Data object to parse meta from.
	 *
	 * @return array
	 */
	public function wcpos_parse_meta_data( WC_Data $object ): array {
		$raw_meta  = $object->get_meta_data();
		$meta_data = array();
		$dropped   = false;

		foreach ( $raw_meta as $index => $meta ) {
			// One monstrous value is what kills the request, and the count monitor below
			// cannot see it: a record can hold a single meta entry that serializes to a
			// gigabyte, sail past every threshold on the NUMBER of entries, and then fatal
			// the response encoder. Measure the value and withhold it, same budget as the
			// v2 sync lane applies in Meta_Normalizer.
			if ( Meta_Normalizer::exceeds_value_budget( $meta->value ) ) {
				Meta_Normalizer::note_oversized_meta( (string) $meta->key, (int) $meta->id );
				$dropped = true;
				continue;
			}

			$meta_data[ $index ] = array_merge(
				$meta->get_data(),
				array(
					'key' => $meta->key,
					'value' => $meta->value,
				)
			);
		}

		if ( $dropped ) {
			// A list with a hole JSON-encodes as an object; the wire expects a list.
			$meta_data = array_values( $meta_data );
		}

		// Monitor meta count and log if thresholds exceeded.
		$this->wcpos_monitor_meta_count( $object, $raw_meta );

		return $meta_data;
	}

	/**
	 * Monitor meta_data count and log warnings/errors when thresholds are exceeded.
	 *
	 * Uses a static array to throttle logging: one log per object per request lifecycle.
	 *
	 * @param WC_Data $object   The WC_Data object.
	 * @param array   $raw_meta Array of WC_Meta_Data objects.
	 */
	private function wcpos_monitor_meta_count( WC_Data $object, array $raw_meta ): void {
		static $logged_ids = array();

		$count = \count( $raw_meta );
		$id    = $object->get_id();

		// Throttle: one log per object per request.
		$key = \get_class( $object ) . '_' . $id;
		if ( isset( $logged_ids[ $key ] ) ) {
			return;
		}

		$warning_threshold = apply_filters( 'wcpos_meta_data_warning_threshold', 50 );
		$warning_threshold = (int) apply_filters_deprecated( 'woocommerce_pos_meta_data_warning_threshold', array( $warning_threshold ), '2.0.0', 'wcpos_meta_data_warning_threshold' );
		$error_threshold = apply_filters( 'wcpos_meta_data_error_threshold', 500 );
		$error_threshold = (int) apply_filters_deprecated( 'woocommerce_pos_meta_data_error_threshold', array( $error_threshold ), '2.0.0', 'wcpos_meta_data_error_threshold' );
		$include_top_keys = apply_filters( 'wcpos_meta_data_log_top_keys', false, $object, $count );
		$include_top_keys = (bool) apply_filters_deprecated( 'woocommerce_pos_meta_data_log_top_keys', array( $include_top_keys, $object, $count ), '2.0.0', 'wcpos_meta_data_log_top_keys' );
		$context           = $include_top_keys ? 'Top meta keys: ' . $this->wcpos_get_top_meta_keys( $raw_meta ) : null;

		if ( $count >= $error_threshold ) {
			$logged_ids[ $key ] = true;
			$type               = $this->wcpos_get_object_type_label( $object );
			Logger::error(
				"{$type} #{$id} has {$count} meta_data entries (threshold: {$error_threshold}). This is likely causing performance issues.",
				$context
			);
		} elseif ( $count >= $warning_threshold ) {
			$logged_ids[ $key ] = true;
			$type               = $this->wcpos_get_object_type_label( $object );
			Logger::warning(
				"{$type} #{$id} has {$count} meta_data entries (threshold: {$warning_threshold}). This may indicate plugin meta bloat.",
				$context
			);
		}
	}

	/**
	 * Get a human-readable label for a WC_Data object type.
	 *
	 * @param WC_Data $object The WC_Data object.
	 *
	 * @return string
	 */
	private function wcpos_get_object_type_label( WC_Data $object ): string {
		if ( $object instanceof \WC_Order ) {
			return 'Order';
		}
		if ( $object instanceof \WC_Product_Variation ) {
			return 'Variation';
		}
		if ( $object instanceof \WC_Product ) {
			return 'Product';
		}
		if ( $object instanceof \WC_Customer ) {
			return 'Customer';
		}

		return 'Object';
	}

	/**
	 * Get a string of the top 10 most common meta keys and their counts.
	 *
	 * @param array $raw_meta Array of WC_Meta_Data objects.
	 *
	 * @return string Formatted string like "_yoast_seo (12), _elementor_data (8), ..."
	 */
	private function wcpos_get_top_meta_keys( array $raw_meta ): string {
		$counts = array();
		foreach ( $raw_meta as $meta ) {
			$meta_key = $meta->key;
			if ( ! isset( $counts[ $meta_key ] ) ) {
				$counts[ $meta_key ] = 0;
			}
			++$counts[ $meta_key ];
		}
		arsort( $counts );
		$top = \array_slice( $counts, 0, 10, true );

		$parts = array();
		foreach ( $top as $meta_key => $cnt ) {
			$parts[] = "{$meta_key} ({$cnt})";
		}

		return implode( ', ', $parts );
	}

	/**
	 * Estimate the response size and log if it exceeds thresholds.
	 *
	 * Uses a lightweight calculation instead of serialize() to avoid doubling memory usage.
	 *
	 * @param array  $data The response data array.
	 * @param int    $id   The object ID.
	 * @param string $type The object type label (e.g. 'Product', 'Order').
	 */
	public function wcpos_estimate_response_size( array $data, int $id, string $type ): void {
		static $logged_ids = array();

		$key = $type . '_' . $id;
		if ( isset( $logged_ids[ $key ] ) ) {
			return;
		}

		// Estimate: meta_count * 200 bytes + string field lengths.
		$meta_count     = isset( $data['meta_data'] ) ? \count( $data['meta_data'] ) : 0;
		$estimated_size = $meta_count * 200;

		// Add string field sizes.
		$string_fields = array( 'description', 'short_description', 'content' );
		foreach ( $string_fields as $field ) {
			if ( isset( $data[ $field ] ) && \is_string( $data[ $field ] ) ) {
				$estimated_size += \strlen( $data[ $field ] );
			}
		}

		$warning_threshold = apply_filters( 'wcpos_response_size_warning_threshold', 100000 );
		$warning_threshold = (int) apply_filters_deprecated( 'woocommerce_pos_response_size_warning_threshold', array( $warning_threshold ), '2.0.0', 'wcpos_response_size_warning_threshold' );
		$error_threshold = apply_filters( 'wcpos_response_size_error_threshold', 500000 );
		$error_threshold = (int) apply_filters_deprecated( 'woocommerce_pos_response_size_error_threshold', array( $error_threshold ), '2.0.0', 'wcpos_response_size_error_threshold' );

		if ( $estimated_size >= $error_threshold ) {
			$logged_ids[ $key ] = true;
			$size_kb            = round( $estimated_size / 1024, 1 );
			$threshold_kb       = round( $error_threshold / 1024, 1 );
			Logger::error( "{$type} #{$id} estimated response size {$size_kb}KB exceeds {$threshold_kb}KB threshold." );
		} elseif ( $estimated_size >= $warning_threshold ) {
			$logged_ids[ $key ] = true;
			$size_kb            = round( $estimated_size / 1024, 1 );
			$threshold_kb       = round( $warning_threshold / 1024, 1 );
			Logger::warning( "{$type} #{$id} estimated response size {$size_kb}KB exceeds {$threshold_kb}KB threshold." );
		}
	}

	/**
	 * Pre-flight check: count meta entries for an object before WC loads it.
	 *
	 * Runs a cheap SELECT COUNT(*) query. Callers should check the return value
	 * and bypass WC's response pipeline if the count exceeds the error threshold.
	 *
	 * @param int    $object_id   The object ID.
	 * @param string $object_type One of 'post', 'order', 'user'.
	 *
	 * @return int The meta count.
	 */
	public function wcpos_preflight_meta_count( int $object_id, string $object_type = 'post' ): int {
		global $wpdb;

		switch ( $object_type ) {
			case 'order':
				$schema = Order_Meta_Store::schema();
				$table  = $schema['meta'];
				$column = $schema['owner'];
				break;

			case 'user':
				$table  = $wpdb->usermeta;
				$column = 'user_id';
				break;

			default:
				$table  = $wpdb->postmeta;
				$column = 'post_id';
				break;
		}

		$count = (int) $wpdb->get_var(
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table/column names are safe hardcoded values.
			$wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE {$column} = %d", $object_id )
		);

		return $count;
	}

	/**
	 * Get only the essential POS meta keys for an object when the full meta load would OOM.
	 *
	 * @param int    $object_id   The object ID.
	 * @param string $object_type One of 'post', 'order', 'user'.
	 * @param array  $extra_keys  Additional meta keys to include.
	 *
	 * @return array Array of meta entries in WC REST format [{id, key, value}, ...].
	 */
	public function wcpos_get_essential_meta( int $object_id, string $object_type = 'post', array $extra_keys = array() ): array {
		global $wpdb;

		// Base essential key present for all object types.
		$keys = array( '_woocommerce_pos_uuid' );
		$keys = array_merge( $keys, $extra_keys );

		// Build LIKE patterns for wildcard pro keys (products/variations only).
		$like_patterns = array();

		switch ( $object_type ) {
			case 'order':
				$schema  = Order_Meta_Store::schema();
				$table   = $schema['meta'];
				$id_col  = $schema['owner'];
				$meta_id = $schema['meta_id'];
				// The audit keys come from the shared authority so a new audit key
				// reaches this degraded-meta read path without a second edit. The
				// server-owned money keys are stripped from writes, not read here.
				$keys = array_merge(
					$keys,
					array_diff( Pos_Order_Audit::audit_meta_keys(), Pos_Order_Audit::SERVER_MONEY_META_KEYS ),
					array(
						'_woocommerce_pos_tax_based_on',
					)
				);
				break;

			case 'user':
				$table   = $wpdb->usermeta;
				$id_col  = 'user_id';
				$meta_id = 'umeta_id';
				break;

			default: // post (products, variations).
				$table   = $wpdb->postmeta;
				$id_col  = 'post_id';
				$meta_id = 'meta_id';

				// Add barcode field if it's a custom meta key. The two native keys
				// are product properties, not postmeta this allowlist can carry.
				// No empty check: Barcode_Field::meta_key() never returns ''.
				$barcode_field = Barcode_Field::meta_key();
				if ( '_sku' !== $barcode_field && Barcode_Field::DEFAULT_FIELD !== $barcode_field ) {
					$keys[] = $barcode_field;
				}
				$keys[] = '_woocommerce_pos_variable_prices';

				// Pro store-specific pricing keys use wildcard patterns.
				$like_patterns = array(
					'_pos_price%',
					'_pos_regular_price%',
					'_pos_sale_price%',
					'_pos_tax_status%',
					'_pos_tax_class%',
					'_pos_price_fields%',
					'_pos_tax_fields%',
				);
				break;
		}

		$keys = array_unique( $keys );

		// Build the WHERE clause.
		$placeholders = implode( ', ', array_fill( 0, \count( $keys ), '%s' ) );
		$prepare_args = array_merge( array( $object_id ), $keys );

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table/column names are safe hardcoded values.
		$where = $wpdb->prepare( "{$id_col} = %d AND meta_key IN ({$placeholders})", $prepare_args );

		// Add LIKE patterns for wildcard keys.
		foreach ( $like_patterns as $pattern ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table/column names are safe hardcoded values.
			$where .= $wpdb->prepare( " OR ({$id_col} = %d AND meta_key LIKE %s)", $object_id, $pattern );
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- built safely above.
		$results = $wpdb->get_results( "SELECT {$meta_id} as meta_id, meta_key, meta_value FROM {$table} WHERE {$where}" );

		if ( ! $results ) {
			return array();
		}

		return array_map(
			function ( $row ) {
				return array(
					'id'    => (int) $row->meta_id,
					'key'   => $row->meta_key,
					'value' => maybe_unserialize( $row->meta_value ),
				);
			},
			$results
		);
	}

	/**
	 * Whether decimal stock/cart quantities are enabled.
	 *
	 * @return bool
	 */
	public function wcpos_allow_decimal_quantities() {
		return Settings::instance()->decimal_qty_enabled();
	}

	/**
	 * Get server load average.
	 *
	 * Same source as the v2 lane's `X-Server-Load`. The former Windows branch
	 * tested `stristr( PHP_OS, 'win' )`, which also matches `Darwin`, so every
	 * macOS host shelled out to `wmic` on each bulk-ID request.
	 *
	 * @return array The load average.
	 */
	public function get_server_load() {
		return Response_Telemetry::server_load();
	}
}
