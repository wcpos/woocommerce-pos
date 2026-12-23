<?php
/**
 * Sync REST API registration.
 *
 * @package WCPOS\WooCommercePOS\Sync
 */

namespace WCPOS\WooCommercePOS\Sync;

use WCPOS\WooCommercePOS\API\V2\Catalog_Proxy_Controller;
use WCPOS\WooCommercePOS\API\V2\Changes_Controller;
use WCPOS\WooCommercePOS\API\V2\Digests_Controller;
use WCPOS\WooCommercePOS\API\V2\Integrity_Controller;
use WCPOS\WooCommercePOS\API\V2\Orders_Controller;
use WCPOS\WooCommercePOS\API\V2\Resolve_Controller;
use WCPOS\WooCommercePOS\API\V2\Status_Controller;
use WCPOS\WooCommercePOS\API\V2\Uuid_Backfill_Controller;
use WCPOS\WooCommercePOS\API\V2\Variations_Controller;
use WCPOS\WooCommercePOS\API\V2\Write_Controller;

/**
 * Sync REST API configuration and controller registration.
 */
final class Api {
	public const ROUTE_NAMESPACE = 'wcpos/v2';
	public const ADMIN_OP_PATHS  = array( 'uuid/backfill', 'orders/index/backfill', 'integrity/rebuild' );
	public const UUID_META_KEY   = '_woocommerce_pos_uuid';
	// 5: (status, created_at) index on the mutations table for retention pruning.
	// 6: order journal rows carry no revision value (#1757); the upgrade blanks pre-#1746 stored hashes and 'deleted' markers.
	// 7: device business-day stamps on sessions and closures, with a site-timezone backfill.
	// 8: fiscal corrections track the closure carrying their perpetual deltas.
	// 9: sessions bind manager approval to counted and expected snapshots.
	// 10: closures fold into their session rows; the legacy closures table is copied and dropped.
	// 11: cash movements fold into a JSON array on their session rows; the legacy movements table is copied and dropped.
	// 12: Free's one register moves into the wcpos_register option; the legacy registers table is copied and dropped.
	// 13: sessions record who started the count (counting_by) beside when.
	// 14: sessions record carried float provenance.
	// 15: adds the joined session link.
	public const SCHEMA_VERSION  = '15';
	public const SCHEMA_OPTION   = 'wcpos_sync_schema_version';

	/**
	 * Declare routes with special permission-gate handling.
	 *
	 * @return array<string, string[]> Route classifications.
	 */
	public static function route_classifications(): array {
		$admin_routes = array();

		foreach ( self::ADMIN_OP_PATHS as $path ) {
			$admin_routes[] = '/' . self::ROUTE_NAMESPACE . '/' . $path;
		}

		return array(
			'admin_op'       => $admin_routes,
			'rewrite_exempt' => array( '/' . self::ROUTE_NAMESPACE . '/' ),
		);
	}

	/**
	 * Register sync REST API controllers.
	 *
	 * @param array $controllers REST API controllers.
	 *
	 * @return array REST API controllers.
	 */
	public static function register_controllers( array $controllers ): array {
		// Reason: Init::hook_rows() retains these registrars here, not at plugins_loaded.
		// Moving them earlier changes hook visibility and same-priority extension ordering
		// before wcpos_rest_api_controllers runs (including unmarked requests).
		Response_Telemetry::register_hooks();
		Retry_After_Mirror::register_hooks();
		Response_Envelope::register_hooks();
		$controllers['sync-status']     = Status_Controller::class;
		$controllers['sync-catalog']    = Catalog_Proxy_Controller::class;
		$controllers['sync-orders']     = Orders_Controller::class;
		$controllers['sync-changes']    = Changes_Controller::class;
		$controllers['sync-digests']    = Digests_Controller::class;
		$controllers['sync-integrity']  = Integrity_Controller::class;
		$controllers['sync-uuid']       = Uuid_Backfill_Controller::class;
		$controllers['sync-variations'] = Variations_Controller::class;
		$controllers['sync-resolve']    = Resolve_Controller::class;
		$controllers['sync-write']      = Write_Controller::class;

		return $controllers;
	}
}
