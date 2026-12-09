<?php
/**
 * Tests for the `wcpos_product_digest_scope_sql` filter.
 *
 * @package WCPOS\WooCommercePOS\Tests\Sync
 */

namespace WCPOS\WooCommercePOS\Tests\Sync;

use Automattic\WooCommerce\RestApi\UnitTests\Helpers\ProductHelper;
use WCPOS\WooCommercePOS\Sync\Digest_Index;
use WCPOS\WooCommercePOS\Sync\Integrity_Digest;

/**
 * One filter narrows the products id-space of every digest read: the scan on both sides,
 * the drill-down, the listing and the `/digests` membership answers.
 *
 * @covers \WCPOS\WooCommercePOS\Sync\Digest_Index
 * @covers \WCPOS\WooCommercePOS\API\V2\Integrity_Controller
 */
class Test_Product_Digest_Scope extends Sync_REST_Store_Test_Case {
	use Seeds_Stored_Digests;

	/**
	 * Ids per bucket in every scan these tests run.
	 */
	private const BUCKET_SIZE = 1000;

	/**
	 * The product the scope keeps.
	 *
	 * @var int
	 */
	private $kept;

	/**
	 * The product the scope leaves out (a stand-in for an other-language translation).
	 *
	 * @var int
	 */
	private $translation;

	/**
	 * The scoping callback, kept so tearDown can remove it.
	 *
	 * @var callable
	 */
	private $scope;

	/**
	 * Two products in one bucket, the second marked for exclusion, both digested.
	 */
	public function setUp(): void {
		add_filter( 'wcpos_integrity_scan_cache_ttl', '__return_zero' );
		parent::setUp();
		delete_transient( Integrity_Digest::REBUILD_LOCK );
		wp_clear_scheduled_hook( Integrity_Digest::REBUILD_HOOK );

		$this->kept        = ProductHelper::create_simple_product()->get_id();
		$this->translation = ProductHelper::create_simple_product()->get_id();
		update_post_meta( $this->translation, '_wcpos_scope_marker', '1' );
		$this->seed_digests( 'products', $this->kept, $this->translation );

		$this->scope = static function ( $scope, $id_expr ) {
			global $wpdb;

			// `%s` inside the LIKE is deliberate: it must survive $wpdb->prepare as a literal.
			return "{$id_expr} NOT IN (SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key LIKE '%scope_marker')";
		};
	}

	/**
	 * Remove the callback and non-transactional state.
	 */
	public function tearDown(): void {
		remove_filter( 'wcpos_product_digest_scope_sql', $this->scope, 10 );
		remove_filter( 'wcpos_integrity_scan_cache_ttl', '__return_zero' );
		delete_transient( Integrity_Digest::REBUILD_LOCK );
		wp_clear_scheduled_hook( Integrity_Digest::REBUILD_HOOK );
		parent::tearDown();
	}

	/**
	 * Install the scoping callback.
	 */
	private function scope_on(): void {
		add_filter( 'wcpos_product_digest_scope_sql', $this->scope, 10, 2 );
	}

	/**
	 * The bucket both fixture products share.
	 */
	private function bucket(): int {
		$bucket = (int) floor( $this->kept / self::BUCKET_SIZE );
		$this->assertSame( $bucket, (int) floor( $this->translation / self::BUCKET_SIZE ), 'Both fixture products must share one bucket.' );

		return $bucket;
	}

	/**
	 * The id window of the shared bucket.
	 *
	 * @return array{bucket_size: int, start: int, end: int}
	 */
	private function window(): array {
		$bucket = $this->bucket();

		return array(
			'bucket_size' => self::BUCKET_SIZE,
			'start'       => $bucket * self::BUCKET_SIZE,
			'end'         => ( $bucket + 1 ) * self::BUCKET_SIZE,
		);
	}

	/**
	 * Dispatch a products scan of the shared bucket and return its one bucket row.
	 *
	 * @param string|null $status Optional servable-status filter.
	 *
	 * @return array<string, mixed>
	 */
	private function scan_bucket( ?string $status = null ): array {
		$bucket = $this->bucket();
		$params = array(
			'collection'    => 'products',
			'bucket_size'   => self::BUCKET_SIZE,
			'after_id'      => 0 === $bucket ? 0 : $bucket * self::BUCKET_SIZE - 1,
			'limit_buckets' => 1,
		);
		if ( null !== $status ) {
			$params['status'] = $status;
		}
		$request = $this->wp_rest_get_request( '/wcpos/v2/integrity/scan' );
		$request->set_query_params( $params );
		$response = $this->server->dispatch( $request );
		$this->assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$changes = $response->get_data()['changes'];
		$this->assertCount( 1, $changes );
		$this->assertSame( $bucket, $changes[0]['bucket'] );

		return $changes[0];
	}

	/**
	 * The scan cache key the controller derives for the shared bucket's window.
	 *
	 * @param string $scope Scope string appended to the key, '' for none.
	 */
	private function scan_cache_key( string $scope ): string {
		$window    = $this->window();
		$key_parts = array( 'products', self::BUCKET_SIZE, array( 'status' => '' ), $window['start'], $window['end'] );
		if ( '' !== $scope ) {
			$key_parts[] = $scope;
		}

		return 'wcpos_integrity_scan_' . md5( (string) wp_json_encode( $key_parts ) );
	}

	/**
	 * Edit the translation without any hook, so its stored digest goes stale.
	 */
	private function hookless_write_to_translation(): void {
		global $wpdb;
		$wpdb->update( $wpdb->posts, array( 'post_title' => 'Hookless title edit' ), array( 'ID' => $this->translation ) );
	}

	/**
	 * Ids of drill-down or listing rows.
	 *
	 * @param array<int, array<string, mixed>> $rows Rows carrying an `id`.
	 *
	 * @return int[]
	 */
	private static function ids( array $rows ): array {
		return array_map(
			static function ( array $row ): int {
				return $row['id'];
			},
			$rows
		);
	}

	/**
	 * Without a callback, a stale translation digest mismatches, drills as changed and is listed (today's behaviour).
	 */
	public function test_digest_scope_no_callback_reports_the_stale_translation(): void {
		$index = new Digest_Index();
		$this->hookless_write_to_translation();

		$row     = $this->scan_bucket();
		$drift   = $index->bucket_drift( $this->window() );
		$listing = self::ids( $index->bucket_listing( 'products', $this->window() ) );

		$this->assertFalse( $row['match'] );
		$this->assertSame( array( $this->translation ), self::ids( $drift ) );
		$this->assertSame( 'changed', $drift[0]['status'] );
		$this->assertContains( $this->kept, $listing );
		$this->assertContains( $this->translation, $listing );
	}

	/**
	 * With the callback, the stale translation is outside the scan, the drill-down and the listing.
	 */
	public function test_digest_scope_with_callback_excludes_the_translation_everywhere(): void {
		$index    = new Digest_Index();
		$baseline = $this->scan_bucket();
		$this->assertTrue( $baseline['match'] );
		$this->hookless_write_to_translation();
		$this->scope_on();

		$all       = $this->scan_bucket();
		$published = $this->scan_bucket( 'publish' );
		$drift     = $index->bucket_drift( $this->window() );
		$listing   = self::ids( $index->bucket_listing( 'products', $this->window() ) );
		$readable  = self::ids( $index->bucket_listing( 'products', $this->window(), array( 'status' => 'publish' ) ) );

		$this->assertTrue( $all['match'] );
		$this->assertTrue( $published['match'] );
		foreach ( array( $all, $published ) as $row ) {
			$this->assertSame( $baseline['stored_count'] - 1, $row['stored_count'] );
			$this->assertSame( $baseline['current_count'] - 1, $row['current_count'] );
		}
		$this->assertNotContains( $this->translation, self::ids( $drift ) );
		$this->assertContains( $this->kept, $listing );
		$this->assertNotContains( $this->translation, $listing );
		$this->assertContains( $this->kept, $readable );
		$this->assertNotContains( $this->translation, $readable );
	}

	/**
	 * Two scoped scans of the same window agree exactly.
	 */
	public function test_digest_scope_two_scans_of_one_window_are_identical(): void {
		$this->hookless_write_to_translation();
		$this->scope_on();

		$first  = $this->scan_bucket();
		$second = $this->scan_bucket();

		$this->assertSame( $first, $second );
	}

	/**
	 * A stored digest whose post is gone is not drilled as deleted once the scope excludes it.
	 */
	public function test_digest_scope_drift_deleted_branch_skips_excluded_ids(): void {
		global $wpdb;
		$index = new Digest_Index();
		// Delete the marked post behind every hook; its stored digest and marker meta stay.
		$wpdb->delete( $wpdb->posts, array( 'ID' => $this->translation ) );

		$unscoped = $index->bucket_drift( $this->window() );
		$this->scope_on();
		$scoped = $index->bucket_drift( $this->window() );

		$this->assertSame( array( $this->translation ), self::ids( $unscoped ) );
		$this->assertSame( 'deleted', $unscoped[0]['status'] );
		$this->assertSame( array(), $scoped );
	}

	/**
	 * An excluded id with no stored digest (a direct-`$wpdb` insert) is not drilled as missing once the scope excludes it.
	 */
	public function test_digest_scope_drift_skips_excluded_ids_with_no_stored_digest(): void {
		global $wpdb;
		$index = new Digest_Index();
		$wpdb->delete( $index->table_name(), array( 'object_id' => $this->translation ) );

		$unscoped = $index->bucket_drift( $this->window() );
		$this->scope_on();
		$scoped = $index->bucket_drift( $this->window() );

		$this->assertSame( array( $this->translation ), self::ids( $unscoped ) );
		$this->assertSame( 'missing_stored', $unscoped[0]['status'] );
		$this->assertSame( array(), $scoped );
	}

	/**
	 * The `/digests` membership answers drop excluded ids.
	 */
	public function test_digest_scope_membership_answers_drop_excluded_ids(): void {
		$index = new Digest_Index();
		$ids   = array( $this->kept, $this->translation );

		$this->assertSame( $ids, $index->servable_product_ids( $ids ) );
		$this->assertSame( $ids, $index->servable_product_ids( $ids, true ) );
		$this->assertSame( $ids, $index->published_product_ids( $ids ) );

		$this->scope_on();

		$this->assertSame( array( $this->kept ), $index->servable_product_ids( $ids ) );
		$this->assertSame( array( $this->kept ), $index->servable_product_ids( $ids, true ) );
		$this->assertSame( array( $this->kept ), $index->published_product_ids( $ids ) );
	}

	/**
	 * The app's `/digests?status=publish&absence=explicit` read answers the excluded id as deleted.
	 */
	public function test_digest_scope_publish_digests_answer_marks_the_translation_deleted(): void {
		$stored = ( new Digest_Index() )->read_digests( 'products', array( $this->kept ) );
		$this->assertArrayHasKey( $this->kept, $stored );
		$this->scope_on();

		$request = $this->wp_rest_get_request( '/wcpos/v2/digests' );
		$request->set_query_params(
			array(
				'include' => $this->kept . ',' . $this->translation,
				'status'  => 'publish',
				'absence' => 'explicit',
			)
		);
		$response = $this->server->dispatch( $request );

		$this->assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$this->assertSame(
			array(
				array(
					'id'     => $this->kept,
					'digest' => $stored[ $this->kept ],
				),
				array(
					'id'      => $this->translation,
					'deleted' => true,
				),
			),
			$response->get_data()['digests']
		);
	}

	/**
	 * With no callback, the drift WHERE and the non-publish aggregate's current side keep their pre-filter SQL.
	 */
	public function test_digest_scope_no_callback_default_sql_shape(): void {
		$queries = $this->capture_digest_queries();
		$current = array_values(
			array_filter(
				$queries,
				static function ( string $query ): bool {
					return false !== strpos( $query, 'SELECT FLOOR(t.id /' );
				}
			)
		);
		$drift   = array_values(
			array_filter(
				$queries,
				static function ( string $query ): bool {
					return false !== strpos( $query, "'deleted' AS status" );
				}
			)
		);

		$this->assertCount( 2, $current );
		$this->assertStringContainsString( ') t GROUP BY bucket ORDER BY bucket', $current[0] );
		$this->assertCount( 1, $drift );
		$this->assertStringContainsString( ' WHERE d.digest IS NULL OR d.digest <> cur.crc UNION ALL', $drift[0] );
	}

	/**
	 * A callback returning a non-string or a blank string puts no scope on the SQL.
	 */
	public function test_digest_scope_non_string_or_blank_callback_is_ignored(): void {
		$blank = static function (): string {
			return '  ';
		};

		add_filter( 'wcpos_product_digest_scope_sql', '__return_null' );
		try {
			$null_scope = Digest_Index::product_scope_sql( 't.id' );
		} finally {
			remove_filter( 'wcpos_product_digest_scope_sql', '__return_null' );
		}
		add_filter( 'wcpos_product_digest_scope_sql', $blank );
		try {
			$blank_scope = Digest_Index::product_scope_sql( 't.id' );
		} finally {
			remove_filter( 'wcpos_product_digest_scope_sql', $blank );
		}

		$this->assertSame( '', $null_scope );
		$this->assertSame( '', $blank_scope );
	}

	/**
	 * A scoped scan is never served the unscoped scan's cached aggregate.
	 */
	public function test_digest_scope_scan_cache_key_differs_with_the_scope(): void {
		$this->hookless_write_to_translation();
		remove_filter( 'wcpos_integrity_scan_cache_ttl', '__return_zero' );

		$digest_queries = 0;
		$count_digests  = static function ( string $query ) use ( &$digest_queries ): string {
			if ( false !== strpos( $query, 'SELECT FLOOR(t.id /' ) && false !== strpos( $query, 'BIT_XOR(t.crc)' ) ) {
				++$digest_queries;
			}
			return $query;
		};
		add_filter( 'query', $count_digests );
		$scoped_key = '';

		try {
			$unscoped = $this->scan_bucket();
			$this->scope_on();
			$scoped_key = $this->scan_cache_key( Digest_Index::product_scope_sql( 't.id' ) );
			$scoped     = $this->scan_bucket();
		} finally {
			remove_filter( 'query', $count_digests );
			add_filter( 'wcpos_integrity_scan_cache_ttl', '__return_zero' );
			delete_transient( $this->scan_cache_key( '' ) );
			if ( '' !== $scoped_key ) {
				delete_transient( $scoped_key );
			}
		}

		$this->assertSame( 2, $digest_queries );
		$this->assertFalse( $unscoped['match'] );
		$this->assertTrue( $scoped['match'] );
	}

	/**
	 * A callback returning '' leaves every digest read byte-for-byte as with no callback.
	 */
	public function test_digest_scope_empty_callback_leaves_the_sql_unchanged(): void {
		$without = $this->capture_digest_queries();
		add_filter( 'wcpos_product_digest_scope_sql', '__return_empty_string' );
		try {
			$with_empty = $this->capture_digest_queries();
		} finally {
			remove_filter( 'wcpos_product_digest_scope_sql', '__return_empty_string' );
		}

		$this->assertNotSame( array(), $without );
		$this->assertSame( $without, $with_empty );
		foreach ( $with_empty as $query ) {
			$this->assertStringNotContainsString( 'wcpos_product_digest_scope', $query );
			$this->assertStringNotContainsString( 'AND ()', $query );
		}
	}

	/**
	 * An in-scope product with no stored digest still drills as missing_stored under a scope that is NULL on a NULL id.
	 */
	public function test_digest_scope_drift_keeps_in_scope_ids_with_no_stored_digest(): void {
		global $wpdb;
		$index = new Digest_Index();
		$wpdb->delete( $index->table_name(), array( 'object_id' => $this->kept ) );
		$this->scope_on();

		$drift = $index->bucket_drift( $this->window() );

		$this->assertSame( array( $this->kept ), self::ids( $drift ) );
		$this->assertSame( 'missing_stored', $drift[0]['status'] );
	}

	/**
	 * A scope predicate that errors in SQL makes the products listing answer 500, not an empty 200.
	 */
	public function test_digest_scope_broken_predicate_fails_the_bucket_listing(): void {
		$request = $this->wp_rest_get_request( '/wcpos/v2/integrity/bucket' );
		$request->set_query_params(
			array(
				'collection'  => 'products',
				'bucket_size' => self::BUCKET_SIZE,
				'bucket'      => $this->bucket(),
			)
		);

		$response = $this->dispatch_with_broken_scope( $request );

		$this->assertSame( 500, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$this->assertSame( 'woocommerce_pos_sync_digest_scope_failed', $response->get_data()['code'] );
	}

	/**
	 * A scope predicate that errors in SQL makes the scan answer 500 and caches nothing.
	 */
	public function test_digest_scope_broken_predicate_fails_the_scan_uncached(): void {
		$this->assert_scan_fails_uncached( array( $this, 'broken_scope' ) );
	}

	/**
	 * A predicate broken only on the stored side (`d.object_id`) still fails the scan, uncached.
	 */
	public function test_digest_scope_broken_stored_side_only_fails_the_scan_uncached(): void {
		$this->assert_scan_fails_uncached( self::broken_only_for( 'd.object_id', true ) );
	}

	/**
	 * A predicate broken only on the current side (`t.id`) still fails the scan, uncached.
	 */
	public function test_digest_scope_broken_current_side_only_fails_the_scan_uncached(): void {
		$this->assert_scan_fails_uncached( self::broken_only_for( 't.id', true ) );
	}

	/**
	 * A scope predicate that errors in SQL makes the scan drill-down answer 500.
	 */
	public function test_digest_scope_broken_predicate_fails_the_drill_down(): void {
		$request = $this->wp_rest_get_request( '/wcpos/v2/integrity/scan' );
		$request->set_query_params(
			array(
				'collection'  => 'products',
				'bucket_size' => self::BUCKET_SIZE,
				'bucket'      => $this->bucket(),
			)
		);

		$response = $this->dispatch_with_broken_scope( $request );

		$this->assertSame( 500, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$this->assertSame( 'woocommerce_pos_sync_digest_scope_failed', $response->get_data()['code'] );
	}

	/**
	 * No scope on `cur.id` but a broken one on `d.object_id` still makes the drill-down answer 500.
	 */
	public function test_digest_scope_broken_deleted_side_only_fails_the_drill_down(): void {
		$request = $this->wp_rest_get_request( '/wcpos/v2/integrity/scan' );
		$request->set_query_params(
			array(
				'collection'  => 'products',
				'bucket_size' => self::BUCKET_SIZE,
				'bucket'      => $this->bucket(),
			)
		);

		$response = $this->dispatch_with_broken_scope( $request, self::broken_only_for( 'd.object_id', false ) );

		$this->assertSame( 500, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$this->assertSame( 'woocommerce_pos_sync_digest_scope_failed', $response->get_data()['code'] );
	}

	/**
	 * A scope callback whose predicate names a table that does not exist.
	 *
	 * @param string $scope   Incoming scope.
	 * @param string $id_expr Id expression at the call site.
	 */
	public function broken_scope( $scope, $id_expr ): string {
		return "{$id_expr} NOT IN (SELECT element_id FROM no_such_table_xyz)";
	}

	/**
	 * A scope callback broken for one id expression only; every other expression gets a valid predicate or none.
	 *
	 * @param string $broken_expr The id expression whose predicate names a missing table.
	 * @param bool   $valid_else  True for a valid predicate elsewhere, false for no scope ('').
	 */
	private static function broken_only_for( string $broken_expr, bool $valid_else ): callable {
		return static function ( $scope, $id_expr ) use ( $broken_expr, $valid_else ): string {
			if ( $broken_expr === $id_expr ) {
				return "{$id_expr} NOT IN (SELECT element_id FROM no_such_table_xyz)";
			}

			return $valid_else ? "{$id_expr} IS NOT NULL" : '';
		};
	}

	/**
	 * Dispatch a products scan of the shared bucket under a broken scope; assert a 500 and no cached scan.
	 *
	 * @param callable $callback Broken scope callback.
	 */
	private function assert_scan_fails_uncached( callable $callback ): void {
		global $wpdb;
		$bucket  = $this->bucket();
		$request = $this->wp_rest_get_request( '/wcpos/v2/integrity/scan' );
		$request->set_query_params(
			array(
				'collection'    => 'products',
				'bucket_size'   => self::BUCKET_SIZE,
				'after_id'      => 0 === $bucket ? 0 : $bucket * self::BUCKET_SIZE - 1,
				'limit_buckets' => 1,
			)
		);
		remove_filter( 'wcpos_integrity_scan_cache_ttl', '__return_zero' );
		add_filter( 'wcpos_product_digest_scope_sql', $callback, 10, 2 );
		$scoped_key = $this->scan_cache_key( Digest_Index::product_scope_sql( 't.id' ) );
		remove_filter( 'wcpos_product_digest_scope_sql', $callback, 10 );

		try {
			$response = $this->dispatch_with_broken_scope( $request, $callback );
			$cached   = get_transient( $scoped_key );
			$stored   = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s",
					$wpdb->esc_like( '_transient_wcpos_integrity_scan_' ) . '%'
				)
			);
		} finally {
			add_filter( 'wcpos_integrity_scan_cache_ttl', '__return_zero' );
			delete_transient( $scoped_key );
		}

		$this->assertSame( 500, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$this->assertSame( 'woocommerce_pos_sync_digest_scope_failed', $response->get_data()['code'] );
		$this->assertFalse( $cached );
		$this->assertSame( array(), $stored );
	}

	/**
	 * Dispatch a request with a broken scope on and the expected database error kept quiet.
	 *
	 * @param \WP_REST_Request $request  Request to dispatch.
	 * @param callable|null    $callback Broken scope callback, default broken_scope().
	 */
	private function dispatch_with_broken_scope( \WP_REST_Request $request, ?callable $callback = null ): \WP_REST_Response {
		global $wpdb;
		$callback = $callback ?? array( $this, 'broken_scope' );
		add_filter( 'wcpos_product_digest_scope_sql', $callback, 10, 2 );
		$suppressed = $wpdb->suppress_errors( true );
		try {
			return $this->server->dispatch( $request );
		} finally {
			$wpdb->suppress_errors( $suppressed );
			remove_filter( 'wcpos_product_digest_scope_sql', $callback, 10 );
		}
	}

	/**
	 * Every query one call each of the scoped read sites issues.
	 *
	 * @return string[]
	 */
	private function capture_digest_queries(): array {
		$index    = new Digest_Index();
		$ids      = array( $this->kept, $this->translation );
		$captured = array();
		$capture  = static function ( string $query ) use ( &$captured ): string {
			$captured[] = $query;
			return $query;
		};
		add_filter( 'query', $capture );
		try {
			$index->bucket_aggregates( $this->window(), 'products' );
			$index->bucket_aggregates( $this->window(), 'products', array( 'status' => 'publish' ) );
			$index->bucket_drift( $this->window() );
			$index->bucket_listing( 'products', $this->window() );
			$index->bucket_listing( 'products', $this->window(), array( 'status' => 'publish' ) );
			$index->servable_product_ids( $ids );
			$index->published_product_ids( $ids );
		} finally {
			remove_filter( 'query', $capture );
		}

		return $captured;
	}
}
