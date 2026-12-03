<?php
/**
 * Integration tests for the unified sync journal writer.
 *
 * @package WCPOS\WooCommercePOS\Tests\Sync
 */

namespace WCPOS\WooCommercePOS\Tests\Sync;

// phpcs:disable Squiz.Commenting, Generic.Commenting -- Compact coverage matrix documentation.

use Automattic\WooCommerce\RestApi\UnitTests\Helpers\HPOSToggleTrait;
use Automattic\WooCommerce\RestApi\UnitTests\Helpers\ProductHelper;
use WCPOS\WooCommercePOS\Sync\Health;
use WCPOS\WooCommercePOS\Sync\Sync_Journal;
use WCPOS\WooCommercePOS\Tests\Helpers\TaxHelper;

/**
 * One observer owns every collection's change rows.
 *
 * @covers \WCPOS\WooCommercePOS\Sync\Sync_Journal
 */
class Test_Sync_Journal_Observation extends Sync_Store_Test_Case {
	use HPOSToggleTrait;
	use Sync_Observer_Unhook_Trait;

	/** @var Sync_Journal */
	private $journal;

	public function setUp(): void {
		parent::setUp();
		$this->journal = new Sync_Journal();
		$this->journal->install();
		global $wpdb;
		$wpdb->query( 'DELETE FROM ' . $this->journal->table_name() ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Known internal table name.
		$this->journal->register_hooks();
	}

	public function tearDown(): void {
		$this->remove_observer_callbacks( array( $this->journal ) );
		parent::tearDown();
	}

	public function test_product_create_update_trash_and_untrash_rows_follow_revision_rules(): void {
		$cursor  = $this->journal->head_sequence();
		$product = ProductHelper::create_simple_product();
		$created = $this->latest_row( 'product', $product->get_id(), $cursor );
		$this->assert_present_hook_row( $created, 'product', $product->get_id(), $this->object_revision( $product ) );

		$cursor = $this->journal->head_sequence();
		$product->set_name( 'Journal update' );
		$product->save();
		$updated = $this->latest_row( 'product', $product->get_id(), $cursor );
		$this->assert_present_hook_row( $updated, 'product', $product->get_id(), $this->object_revision( $product ) );

		$cursor = $this->journal->head_sequence();
		$revision_before_trash = $this->object_revision( $product );
		wp_trash_post( $product->get_id() );
		$trashed = $this->latest_row( 'product', $product->get_id(), $cursor );
		$this->assertSame( 1, $trashed['deleted'] );
		$this->assertSame( 'hook', $trashed['origin'] );
		$this->assert_datetime_revision( $revision_before_trash, (string) $trashed['revision'] );

		$cursor = $this->journal->head_sequence();
		wp_untrash_post( $product->get_id() );
		$restored = $this->latest_row( 'product', $product->get_id(), $cursor );
		$this->assert_present_hook_row( $restored, 'product', $product->get_id(), $this->object_revision( wc_get_product( $product->get_id() ) ) );
	}

	public function test_public_invalidation_action_records_product_and_order_changes(): void {
		$product = ProductHelper::create_simple_product();
		$cursor  = $this->journal->head_sequence();

		do_action( 'wcpos_invalidate', 'product', $product->get_id() );

		$product_row = $this->latest_row( 'product', $product->get_id(), $cursor );
		$this->assertSame( 'product', $product_row['object_type'] );
		$this->assertSame( 'invalidate', $product_row['origin'], 'Invalidation rows must be distinguishable from hook rows on every type.' );
		$this->assert_datetime_revision( $this->object_revision( $product ), (string) $product_row['revision'] );

		$order   = wc_create_order();
		$cursor  = $this->journal->head_sequence();
		do_action( 'wcpos_invalidate', 'order', $order->get_id() );
		$this->assert_order_row( $this->latest_row( 'order', $order->get_id(), $cursor ), 'invalidate', false );
	}

	public function test_legacy_invalidation_action_name_still_records_the_change(): void {
		$this->setExpectedDeprecated( 'woocommerce_pos_invalidate' );
		$product = ProductHelper::create_simple_product();
		$cursor  = $this->journal->head_sequence();

		do_action( 'woocommerce_pos_invalidate', 'product', $product->get_id() );

		$product_row = $this->latest_row( 'product', $product->get_id(), $cursor );
		$this->assertSame( 'product', $product_row['object_type'] );
		$this->assertSame( 'invalidate', $product_row['origin'] );
	}

	public function test_customer_invalidation_is_not_deduplicated_with_a_profile_update(): void {
		$user_id = $this->factory->user->create( array( 'role' => 'customer' ) );
		wp_update_user(
			array(
				'ID'           => $user_id,
				'display_name' => 'Updated before invalidation',
			)
		);
		$cursor = $this->journal->head_sequence();

		do_action( 'wcpos_invalidate', 'customer', $user_id );

		$row = $this->latest_row( 'customer', $user_id, $cursor );
		$this->assertSame( 'invalidate', $row['origin'] );
	}

	/**
	 * Every native variation path pairs the parent row (the parent document
	 * carries the variable price range) — the public invalidation must too,
	 * or the relief valve half-works for the collection most likely to use it
	 * (store-pricing plugins changing filter-only variation output).
	 */
	public function test_public_invalidation_action_on_a_variation_also_touches_parent_product(): void {
		$product   = ProductHelper::create_simple_product();
		$variation = new \WC_Product_Variation();
		$variation->set_parent_id( $product->get_id() );
		$variation->set_regular_price( '5' );
		$variation->save();
		$cursor = $this->journal->head_sequence();

		do_action( 'wcpos_invalidate', 'variation', $variation->get_id() );

		$variation_row = $this->latest_row( 'variation', $variation->get_id(), $cursor );
		$this->assertSame( 'invalidate', $variation_row['origin'] );
		$parent_row = $this->latest_row( 'product', $product->get_id(), $cursor );
		$this->assertSame( $product->get_id(), $parent_row['object_id'] );
		$this->assertSame( 'invalidate', $parent_row['origin'], 'The paired parent row must carry the invalidate origin the contract promises.' );
	}

	public function test_public_invalidation_action_tolerates_missing_and_malformed_args(): void {
		$cursor = $this->journal->head_sequence();

		// A public action handler must never fatal the calling plugin's request:
		// one-arg, wrong-typed, and unknown-type calls are logged and ignored.
		do_action( 'wcpos_invalidate', 'product' );
		do_action( 'wcpos_invalidate', array( 'product' ), 'not-an-id' );

		$this->assertSame( array(), $this->journal->page( array(), $cursor, 20 )['rows'] );
	}

	public function test_public_invalidation_action_ignores_unknown_type(): void {
		$cursor = $this->journal->head_sequence();

		do_action( 'wcpos_invalidate', 'unknown_type', 123 );

		$this->assertSame( array(), $this->journal->page( array(), $cursor, 20 )['rows'] );
	}

	public function test_variation_lifecycle_also_touches_parent_product(): void {
		$product = ProductHelper::create_simple_product();
		$cursor  = $this->journal->head_sequence();
		$variation = new \WC_Product_Variation();
		$variation->set_parent_id( $product->get_id() );
		$variation->set_regular_price( '5' );
		$variation->save();

		$this->assert_present_hook_row( $this->latest_row( 'variation', $variation->get_id(), $cursor ), 'variation', $variation->get_id(), $this->object_revision( wc_get_product( $variation->get_id() ) ) );
		$this->assert_present_hook_row( $this->latest_row( 'product', $product->get_id(), $cursor ), 'product', $product->get_id(), $this->object_revision( wc_get_product( $product->get_id() ) ) );

		$cursor = $this->journal->head_sequence();
		$variation->set_regular_price( '7' );
		$variation->save();
		$this->assertSame( 0, $this->latest_row( 'variation', $variation->get_id(), $cursor )['deleted'] );
		$this->assertSame( $product->get_id(), $this->latest_row( 'product', $product->get_id(), $cursor )['object_id'] );

		$cursor = $this->journal->head_sequence();
		wp_trash_post( $variation->get_id() );
		$this->assertSame( 1, $this->latest_row( 'variation', $variation->get_id(), $cursor )['deleted'] );
		$this->assertSame( 0, $this->latest_row( 'product', $product->get_id(), $cursor )['deleted'] );

		$cursor = $this->journal->head_sequence();
		wp_untrash_post( $variation->get_id() );
		$this->assertSame( 0, $this->latest_row( 'variation', $variation->get_id(), $cursor )['deleted'] );
		$this->assertSame( 0, $this->latest_row( 'product', $product->get_id(), $cursor )['deleted'] );
	}

	public function test_coupon_create_update_trash_and_untrash_use_empty_revisions(): void {
		$cursor = $this->journal->head_sequence();
		$coupon = new \WC_Coupon();
		$coupon->set_code( 'journal-' . wp_generate_password( 8, false ) );
		$coupon->save();
		$this->assert_present_hook_row( $this->latest_row( 'coupon', $coupon->get_id(), $cursor ), 'coupon', $coupon->get_id(), '' );

		$cursor = $this->journal->head_sequence();
		$coupon->set_amount( '4.50' );
		$coupon->save();
		$this->assert_present_hook_row( $this->latest_row( 'coupon', $coupon->get_id(), $cursor ), 'coupon', $coupon->get_id(), '' );

		$cursor = $this->journal->head_sequence();
		wp_trash_post( $coupon->get_id() );
		$this->assertSame( array( 1, '', 'hook' ), $this->row_semantics( $this->latest_row( 'coupon', $coupon->get_id(), $cursor ) ) );

		$cursor = $this->journal->head_sequence();
		wp_untrash_post( $coupon->get_id() );
		$this->assertSame( array( 0, '', 'hook' ), $this->row_semantics( $this->latest_row( 'coupon', $coupon->get_id(), $cursor ) ) );
	}

	public function test_tax_rate_create_update_and_delete_use_empty_revisions(): void {
		$cursor = $this->journal->head_sequence();
		$tax_id = TaxHelper::create_tax_rate(
			array(
				'rate' => '10.0000',
				'name' => 'Journal tax',
			)
		);
		$this->assertSame( array( 0, '', 'hook' ), $this->row_semantics( $this->latest_row( 'tax_rate', $tax_id, $cursor ) ) );

		$cursor = $this->journal->head_sequence();
		\WC_Tax::_update_tax_rate(
			$tax_id,
			array(
				'tax_rate_country' => '',
				'tax_rate_state' => '',
				'tax_rate' => '12.0000',
				'tax_rate_name' => 'Journal tax updated',
				'tax_rate_priority' => 1,
				'tax_rate_compound' => 0,
				'tax_rate_shipping' => 0,
				'tax_rate_order' => 1,
				'tax_rate_class' => '',
			)
		);
		$this->assertSame( array( 0, '', 'hook' ), $this->row_semantics( $this->latest_row( 'tax_rate', $tax_id, $cursor ) ) );

		$cursor = $this->journal->head_sequence();
		TaxHelper::delete_tax_rate( $tax_id );
		$this->assertSame( array( 1, '', 'hook' ), $this->row_semantics( $this->latest_row( 'tax_rate', $tax_id, $cursor ) ) );
	}

	/**
	 * @dataProvider tracked_taxonomy_provider
	 */
	public function test_term_create_update_meta_and_delete_rows_follow_taxonomy_map( string $taxonomy, string $object_type ): void {
		$cursor = $this->journal->head_sequence();
		$term = wp_insert_term( 'Journal ' . $object_type . ' ' . wp_generate_password( 6, false ), $taxonomy );
		$term_id = (int) $term['term_id'];
		$this->assertSame( array( 0, '', 'hook' ), $this->row_semantics( $this->latest_row( $object_type, $term_id, $cursor ) ) );

		$cursor = $this->journal->head_sequence();
		wp_update_term( $term_id, $taxonomy, array( 'description' => 'updated' ) );
		$this->assertSame( array( 0, '', 'hook' ), $this->row_semantics( $this->latest_row( $object_type, $term_id, $cursor ) ) );

		$cursor = $this->journal->head_sequence();
		update_term_meta( $term_id, 'thumbnail_id', 10 );
		$this->assertSame( array( 0, '', 'hook' ), $this->row_semantics( $this->latest_row( $object_type, $term_id, $cursor ) ) );

		$cursor = $this->journal->head_sequence();
		delete_term_meta( $term_id, 'thumbnail_id' );
		$this->assertSame( array( 0, '', 'hook' ), $this->row_semantics( $this->latest_row( $object_type, $term_id, $cursor ) ) );

		$cursor = $this->journal->head_sequence();
		wp_delete_term( $term_id, $taxonomy );
		$this->assertSame( array( 1, '', 'hook' ), $this->row_semantics( $this->latest_row( $object_type, $term_id, $cursor ) ) );
	}

	public static function tracked_taxonomy_provider(): array {
		return array(
			'category' => array( 'product_cat', 'category' ),
			'brand' => array( 'product_brand', 'brand' ),
			'tag' => array( 'product_tag', 'tag' ),
		);
	}

	public function test_unknown_taxonomy_writes_no_row(): void {
		$cursor = $this->journal->head_sequence();
		wp_insert_term( 'Ignored journal term', 'post_tag' );
		$this->assertSame( array(), $this->journal->page( array(), $cursor, 20 )['rows'] );
	}

	public function test_customer_create_persisted_dedup_profile_role_and_delete_rows(): void {
		$cursor = $this->journal->head_sequence();
		$user_id = $this->factory->user->create( array( 'role' => 'customer' ) );
		$created = $this->latest_row( 'customer', $user_id, $cursor );
		$this->assert_present_hook_row( $created, 'customer', $user_id, $this->customer_revision( $user_id ) );

		$persisted_cursor = $this->journal->head_sequence();
		do_action( 'woocommerce_created_customer', $user_id, array(), false ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce hook under test.
		$first_persisted = $this->journal->head_sequence();
		do_action( 'woocommerce_new_customer', $user_id, new \WC_Customer( $user_id ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce hook under test.
		$persisted_rows = $this->rows_for( 'customer', $user_id, $persisted_cursor );
		$this->assertCount( 1, $persisted_rows, 'The two post-persist hooks must leave one last-write-wins row.' );
		$this->assertGreaterThan( $first_persisted, $persisted_rows[0]['sequence'] );

		$operations = array(
			'profile_update' => static function () use ( $user_id ): void {
				wp_update_user(
					array(
						'ID' => $user_id,
						'display_name' => 'Journal customer',
					)
				);
			},
			'add_user_role' => static function () use ( $user_id ): void {
				get_user_by( 'id', $user_id )->add_role( 'subscriber' );
			},
			'remove_user_role' => static function () use ( $user_id ): void {
				get_user_by( 'id', $user_id )->remove_role( 'subscriber' );
			},
			'set_user_role fanout dedup' => static function () use ( $user_id ): void {
				get_user_by( 'id', $user_id )->set_role( 'editor' );
			},
		);
		foreach ( $operations as $label => $operation ) {
			$rows = $this->customer_rows_from_fresh_request( $user_id, $operation );
			$this->assertCount( 1, $rows, $label );
			$this->assertSame( 0, $rows[0]['deleted'], $label );
			$this->assertSame( 'hook', $rows[0]['origin'], $label );
			$this->assert_datetime_revision( $this->customer_revision( $user_id ), (string) $rows[0]['revision'], $label );
		}

		$cursor = $this->journal->head_sequence();
		$revision_before_delete = $this->customer_revision( $user_id );
		wp_delete_user( $user_id );
		$deleted = $this->latest_row( 'customer', $user_id, $cursor );
		$this->assertSame( 1, $deleted['deleted'] );
		$this->assertSame( 'hook', $deleted['origin'] );
		$this->assert_datetime_revision( $revision_before_delete, (string) $deleted['revision'] );
	}

	public function test_non_positive_ids_write_no_journal_row(): void {
		global $wpdb;
		// Arrange: no logged-in user, so the current WP_User is the empty guest (ID 0).
		wp_set_current_user( 0 );

		// Act: customer 0 is the client's Guest sentinel, never a server record.
		wp_get_current_user()->set_role( 'customer' );
		do_action( 'woocommerce_update_customer', 0, new \WC_Customer() ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce hook under test.
		do_action( 'woocommerce_new_customer', 0, new \WC_Customer() ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce hook under test.
		$this->journal->record( 'product', 0, false );
		$this->journal->record( 'customer', -1, false );
		$this->journal->record_order_change( 0, 'hook:update', false );

		// Assert.
		$this->assertSame( '0', $wpdb->get_var( 'SELECT COUNT(*) FROM ' . $this->journal->table_name() . ' WHERE object_id <= 0' ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Known internal table name.
	}

	public function test_schema_upgrade_customer_backfill_skips_a_zero_user_id(): void {
		global $wpdb;
		// Arrange: a dump restored under NO_AUTO_VALUE_ON_ZERO can leave a wp_users row with ID 0.
		$sql_mode = $wpdb->get_var( 'SELECT @@SESSION.sql_mode' );
		$wpdb->query( "SET SESSION sql_mode = CONCAT(@@SESSION.sql_mode, ',NO_AUTO_VALUE_ON_ZERO')" );
		$wpdb->query( "INSERT INTO {$wpdb->users} (ID, user_login, user_pass, user_email, user_registered) VALUES (0, 'zero-id', '', 'zero@example.org', NOW())" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Core table name.
		$wpdb->query( $wpdb->prepare( 'SET SESSION sql_mode = %s', $sql_mode ) );
		$this->assertSame( '1', $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->users} WHERE ID = 0" ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Core table name.

		// Act.
		$this->journal->append_customer_updates_for_all_users();

		// Assert.
		$this->assertSame( '0', $wpdb->get_var( 'SELECT COUNT(*) FROM ' . $this->journal->table_name() . " WHERE object_type = 'customer' AND object_id <= 0" ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Known internal table name.
	}

	public function test_order_create_update_trash_untrash_and_delete_rows_keep_order_semantics(): void {
		$cursor   = $this->journal->head_sequence();
		$order    = wc_create_order();
		$order_id = $order->get_id();
		$this->assert_order_row( $this->latest_row( 'order', $order_id, $cursor ), 'hook:create', false );

		$cursor = $this->journal->head_sequence();
		$order->set_customer_note( 'journal update' );
		$order->save();
		// Update rows are coalesced per request and land at the request boundary
		// (Test_Sync_Journal_Order_Write_Coalescing pins that); flush stands in for shutdown here.
		$this->journal->flush_pending_order_updates();
		$this->assert_order_row( $this->latest_row( 'order', $order_id, $cursor ), 'hook:update', false );

		$cursor = $this->journal->head_sequence();
		$order->delete( false ); // trashing zeroes the object's id — use the captured one
		$this->assert_order_row( $this->latest_row( 'order', $order_id, $cursor ), 'hook:delete', true );

		$cursor = $this->journal->head_sequence();
		wp_untrash_post( $order_id );
		$this->assert_order_row( $this->latest_row( 'order', $order_id, $cursor ), 'hook:untrash', false );

		$cursor = $this->journal->head_sequence();
		wc_get_order( $order_id )->delete( true );
		$this->assert_order_row( $this->latest_row( 'order', $order_id, $cursor ), 'hook:delete', true );
	}

	/**
	 * Pins the WooCommerce fact that permanently closed date-based order
	 * revisions (ADR 0033, decided in #1737): on the supported CPT store, most
	 * order edits fire `woocommerce_update_order` WITHOUT moving
	 * `post_modified` — a `date_modified` revision would be silent for them. If
	 * a WooCommerce upgrade ever fails this test, that rejected design has
	 * become viable again; the fix is a verdict discussion, not a test tweak.
	 * The hook-based journal must catch the edit the date never records.
	 * WooCommerce 11.4 stamps `post_modified` on every CPT order save, so the
	 * date pin holds only below 11.4; date-based revisions stay rejected while
	 * WCPOS supports WooCommerce older than 11.4.
	 */
	public function test_cpt_order_edit_fires_update_hook_without_moving_post_modified(): void {
		global $wpdb;
		$order       = wc_create_order();
		$order_id    = $order->get_id();
		$fixed_past  = '2020-01-01 00:00:00';
		$hook_fires  = 0;
		$count_hook  = static function ( int $updated_order_id ) use ( $order_id, &$hook_fires ): void {
			if ( $order_id === $updated_order_id ) {
				++$hook_fires;
			}
		};
		// Precondition: the order is CPT-backed. Under HPOS the wp_posts row is a
		// placeholder and the post_modified assertion below would pass vacuously.
		$this->assertSame( 'shop_order', get_post_type( $order_id ), 'This pin requires CPT order storage.' );
		$wpdb->update(
			$wpdb->posts,
			array(
				'post_modified' => $fixed_past,
				'post_modified_gmt' => $fixed_past,
			),
			array( 'ID' => $order_id ),
			array( '%s', '%s' ),
			array( '%d' )
		);
		clean_post_cache( $order_id );
		$cursor = $this->journal->head_sequence();

		add_action( 'woocommerce_update_order', $count_hook, 10, 1 );
		try {
			$order = wc_get_order( $order_id );
			$order->update_meta_data( '_wcpos_pin_probe', 'x' );
			$order->set_total( '42.00' );
			$order->save();
		} finally {
			remove_action( 'woocommerce_update_order', $count_hook, 10 );
		}

		$this->assertGreaterThanOrEqual( 1, $hook_fires );
		// WooCommerce before 11.4 left post_modified alone on a CPT order save; 11.4 stamps it.
		// The journal must record the edit either way — that is the property this test pins.
		if ( version_compare( WC_VERSION, '11.4.0-beta.1', '<' ) ) {
			$this->assertSame(
				$fixed_past,
				$wpdb->get_var( $wpdb->prepare( "SELECT post_modified_gmt FROM {$wpdb->posts} WHERE ID = %d", $order_id ) ) // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			);
		}
		// Below 11.4 the date never moved, yet the hook-based journal recorded the
		// edit — the property date-based change detection cannot provide. (The row is
		// coalesced per request; flush stands in for shutdown.)
		$this->journal->flush_pending_order_updates();
		$this->assert_order_row( $this->latest_row( 'order', $order_id, $cursor ), 'hook:update', false );
	}

	public function test_hpos_order_trash_and_untrash_append_delete_then_present_row(): void {
		add_filter( 'wc_allow_changing_orders_storage_while_sync_is_pending', '__return_true' );
		$this->setup_cot();
		$this->toggle_cot_feature_and_usage( true );
		try {
			$order = wc_create_order();
			$order_id = $order->get_id();
			$this->assertSame( 'shop_order_placehold', get_post_type( $order_id ) );
			$cursor = $this->journal->head_sequence();
			$order->delete( false );
			$this->assert_order_row( $this->latest_row( 'order', $order_id, $cursor ), 'hook:delete', true );

			wp_cache_flush();
			$cursor = $this->journal->head_sequence();
			$intervening_save = static function ( int $order_id ): void {
				wc_get_order( $order_id )->save();
			};

			/*
			 * This assertion has failed intermittently in CI (one matrix cell,
			 * green on rerun with identical code) and the failure told us only
			 * the test name. The journal's HPOS untrash row is written by a
			 * one-shot armed on `woocommerce_untrash_order` that fires on the
			 * next `woocommerce_after_order_object_save` whose IN-MEMORY status
			 * is not `trash` — and the in-memory status runs ahead of the
			 * stored one during a restore (measured: at the first
			 * before-save the object reads `pending` while the row still
			 * reads `trash`). Whether a caller's `wc_get_order()` hands back an
			 * object ahead of or behind the row therefore decides when the
			 * one-shot is consumed. Record the sequence so the next failure
			 * says which interleaving produced it instead of just "no row".
			 */
			$trace = array();
			$probe = function ( string $label ) use ( &$trace, $order_id ): void {
				global $wpdb;
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$stored = $wpdb->get_var( $wpdb->prepare( "SELECT status FROM {$wpdb->prefix}wc_orders WHERE id = %d", $order_id ) );
				$trace[] = $label . ' stored=' . ( null === $stored ? '(none)' : $stored );
			};
			$trace_save = function ( $o ) use ( $probe, $order_id ): void {
				if ( ! \is_object( $o ) || ! method_exists( $o, 'get_id' ) || (int) $o->get_id() !== $order_id ) {
					return;
				}
				$probe( 'after_order_object_save object=' . $o->get_status() );
			};
			$trace_untrash = function ( $id ) use ( $probe, $order_id ): void {
				if ( (int) $id !== $order_id ) {
					return;
				}
				$probe( 'woocommerce_untrash_order' );
			};
			add_action( 'woocommerce_after_order_object_save', $trace_save, 1, 1 );
			add_action( 'woocommerce_untrash_order', $trace_untrash, 1, 1 );

			add_action( 'woocommerce_untrash_order', $intervening_save, 20, 1 );
			try {
				wc_get_order( $order_id )->untrash();
			} finally {
				remove_action( 'woocommerce_untrash_order', $intervening_save, 20 );
				remove_action( 'woocommerce_after_order_object_save', $trace_save, 1 );
				remove_action( 'woocommerce_untrash_order', $trace_untrash, 1 );
			}
			$probe( 'after untrash() returned' );

			$rows    = $this->rows_for( 'order', $order_id, $cursor );
			$origins = array_map(
				static function ( array $row ): string {
					return $row['origin'] . ( $row['deleted'] ? ' (deleted)' : '' );
				},
				$rows
			);
			$context = "\nHook sequence observed:\n  " . implode( "\n  ", $trace )
				. "\nJournal rows past the cursor: " . ( array() === $origins ? '(none)' : implode( ', ', $origins ) );

			/*
			 * Assert the untrash row EXISTS rather than that it is the last row.
			 * Two rows are legitimately appended here — `hook:update` from the
			 * intervening save and `hook:untrash` from the journal's one-shot —
			 * and nothing orders them: which lands last depends on whether the
			 * intervening save's `woocommerce_update_order` fires before or
			 * after the one-shot. Asserting on the last row made this test
			 * order-dependent, which is what made it fail intermittently in CI
			 * on one matrix cell while passing on rerun with identical code.
			 */
			$this->assertNotEmpty( $rows, "No journal row was appended for the HPOS untrash of order {$order_id}." . $context );
			$untrash_rows = array_values(
				array_filter(
					$rows,
					static function ( array $row ): bool {
						return 'hook:untrash' === $row['origin'];
					}
				)
			);
			$this->assertCount( 1, $untrash_rows, "Expected exactly one hook:untrash row for order {$order_id}." . $context );
			$this->assert_order_row( $untrash_rows[0], 'hook:untrash', false );
		} finally {
			$this->toggle_cot_feature_and_usage( false );
			$this->clean_up_cot_setup();
			remove_filter( 'wc_allow_changing_orders_storage_while_sync_is_pending', '__return_true' );
		}
	}

	public function test_hpos_untrash_row_reads_modified_gmt_from_the_settled_order(): void {
		global $wpdb;
		add_filter( 'wc_allow_changing_orders_storage_while_sync_is_pending', '__return_true' );
		$this->setup_cot();
		$this->toggle_cot_feature_and_usage( true );
		try {
			$order    = wc_create_order();
			$order_id = $order->get_id();
			$order->delete( false );
			wp_cache_flush();

			/*
			 * `record_cot_order_untrashed()` defers its row until the restore has
			 * settled. Revision capture no longer forces that deferral — order rows
			 * store no revision (computed at pull time, ADR 0033) — so the one-shot's
			 * remaining job is `modified_gmt`: a row recorded straight off
			 * `woocommerce_untrash_order` (which fires BEFORE the restore saves)
			 * would carry the pre-restore date and walk the pull checkpoint
			 * backwards. Freeze the trashed order's date to a fixed past value so
			 * that regression is distinguishable from the settled state.
			 */
			$frozen_past = '2020-01-01 00:00:00';
			$wpdb->update( "{$wpdb->prefix}wc_orders", array( 'date_updated_gmt' => $frozen_past ), array( 'id' => $order_id ), array( '%s' ), array( '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			wp_cache_flush();
			$cursor = $this->journal->head_sequence();

			wc_get_order( $order_id )->untrash();

			$rows = array_values(
				array_filter(
					$this->rows_for( 'order', $order_id, $cursor ),
					static function ( array $row ): bool {
						return 'hook:untrash' === $row['origin'];
					}
				)
			);
			$this->assertCount( 1, $rows, 'Expected exactly one hook:untrash row.' );
			$this->assertSame( '', $rows[0]['revision'], 'Order rows store no revision; the journal cannot advertise one captured part-way through the restore.' );
			$settled = gmdate( 'Y-m-d H:i:s', wc_get_order( $order_id )->get_date_modified()->getTimestamp() );
			$this->assertNotSame( $frozen_past, $settled, 'The restore saves must move the order modified date past the frozen pre-restore value.' );
			$this->assertSame( $settled, $rows[0]['modified_gmt'], 'The untrash row must read modified_gmt from the SETTLED order, not from pre-restore state.' );
		} finally {
			$this->toggle_cot_feature_and_usage( false );
			$this->clean_up_cot_setup();
			remove_filter( 'wc_allow_changing_orders_storage_while_sync_is_pending', '__return_true' );
		}
	}

	public function test_order_backfill_appends_order_rows_and_advances_the_id_cursor(): void {
		global $wpdb;
		wc_create_order();
		wc_create_order();
		$order_ids = array_map(
			'intval',
			wc_get_orders(
				array(
					'type' => 'shop_order',
					'limit' => -1,
					'orderby' => 'ID',
					'order' => 'ASC',
					'return' => 'ids',
				)
			)
		);
		$wpdb->query( 'DELETE FROM ' . $this->journal->table_name() ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Known internal table name.
		$this->journal->reset_backfill_state();

		$first = $this->journal->run_backfill_chunk( 1 );
		$second = $this->journal->run_backfill_chunk( 1 );
		$rows = $this->journal->rows_after_sequence( 0, 10 );

		$this->assertSame( $order_ids[0], $first['lastOrderId'] );
		$this->assertSame( $order_ids[1], $second['lastOrderId'] );
		$this->assertSame( array( $order_ids[0], $order_ids[1] ), array_column( $rows, 'order_id' ) );
		$this->assertSame( array( 'backfill', 'backfill' ), array_column( $rows, 'origin' ) );
		$this->assertSame( '', $rows[0]['revision'] );
	}

	public function test_order_backfill_does_not_advance_past_a_failed_journal_write(): void {
		global $wpdb;
		wc_create_order();
		wc_create_order();
		$order_ids = array_map(
			'intval',
			wc_get_orders(
				array(
					'type' => 'shop_order',
					'limit' => -1,
					'orderby' => 'ID',
					'order' => 'ASC',
					'return' => 'ids',
				)
			)
		);
		$wpdb->query( 'DELETE FROM ' . $this->journal->table_name() ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Known internal table name.
		$this->journal->reset_backfill_state();
		$writes = 0;
		$fail_second = static function ( string $query ) use ( $wpdb, &$writes ): string {
			$table = $wpdb->prefix . Health::SYNC_JOURNAL_TABLE;
			if ( false !== strpos( $query, $table ) && false !== strpos( $query, "'backfill'" ) && 2 === ++$writes ) {
				return str_replace( $table, $table . '_missing', $query );
			}
			return $query;
		};
		$previous_suppress_errors = $wpdb->suppress_errors();
		add_filter( 'query', $fail_second );
		try {
			$failed = $this->journal->run_backfill_chunk( 2 );
		} finally {
			remove_filter( 'query', $fail_second );
			$wpdb->suppress_errors( $previous_suppress_errors );
		}

		$this->assertSame( $order_ids[0], $failed['lastOrderId'] );
		$this->assertSame( 1, $failed['processedThisRun'] );
		$retried = $this->journal->run_backfill_chunk( 2 );
		$this->assertSame( $order_ids[1], $retried['lastOrderId'] );
	}

	private function assert_present_hook_row( array $row, string $object_type, int $object_id, string $revision ): void {
		$this->assertSame( $object_type, $row['object_type'] );
		$this->assertSame( $object_id, $row['object_id'] );
		$this->assertSame( 0, $row['deleted'] );
		$this->assertSame( 'hook', $row['origin'] );
		$this->assert_datetime_revision( $revision, (string) $row['revision'] );
	}

	/**
	 * Revision stamps are date_modified-style wall-clock strings read at HOOK
	 * time, while the expected value here is derived at ASSERT time; on a slow
	 * (coverage-instrumented) run the two reads can straddle a second boundary.
	 * Require the datetime shape and proximity, not exact equality — an empty
	 * expected revision stays exact, and a serializer hash still fails the
	 * format check.
	 */
	private function assert_datetime_revision( string $expected, string $actual, string $message = '' ): void {
		if ( '' === $expected ) {
			$this->assertSame( '', $actual, $message );
			return;
		}
		$this->assertMatchesRegularExpression( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $actual, $message );
		$this->assertEqualsWithDelta( (int) strtotime( $expected . ' UTC' ), (int) strtotime( $actual . ' UTC' ), 5, $message );
	}

	private function assert_order_row( array $row, string $origin, bool $deleted ): void {
		$this->assertSame( 'order', $row['object_type'] );
		$this->assertSame( $deleted ? 1 : 0, $row['deleted'] );
		$this->assertSame( $origin, $row['origin'] );
		// Order rows are change pointers: no revision value on live rows OR tombstones (#1757).
		$this->assertSame( '', $row['revision'] );
	}

	private function row_semantics( array $row ): array {
		return array( $row['deleted'], $row['revision'], $row['origin'] );
	}

	private function latest_row( string $object_type, int $object_id, int $since ): array {
		$rows = $this->rows_for( $object_type, $object_id, $since );
		$this->assertNotEmpty( $rows, "Expected {$object_type} {$object_id} past cursor {$since}." );
		return $rows[ count( $rows ) - 1 ];
	}

	private function rows_for( string $object_type, int $object_id, int $since ): array {
		global $wpdb;
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM ' . $this->journal->table_name() . ' WHERE object_type = %s AND object_id = %d AND sequence > %d ORDER BY sequence ASC LIMIT 250', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Known internal table with prepared placeholders.
				$object_type,
				$object_id,
				$since
			),
			ARRAY_A
		);

		return array_map(
			static function ( array $row ): array {
				$row['sequence']  = (int) $row['sequence'];
				$row['object_id'] = (int) $row['object_id'];
				$row['deleted']   = (int) $row['deleted'];
				return $row;
			},
			is_array( $rows ) ? $rows : array()
		);
	}

	private function object_revision( $object ): string {
		$date = is_object( $object ) && method_exists( $object, 'get_date_modified' ) ? $object->get_date_modified() : null;
		return $date ? gmdate( 'Y-m-d H:i:s', $date->getTimestamp() ) : '';
	}

	private function customer_revision( int $customer_id ): string {
		return $this->object_revision( new \WC_Customer( $customer_id ) );
	}

	private function customer_rows_from_fresh_request( int $customer_id, callable $operation ): array {
		$this->remove_observer_callbacks( array( $this->journal ) );
		$observer = new Sync_Journal();
		$observer->register_hooks();
		$cursor = $this->journal->head_sequence();
		try {
			$operation();
		} finally {
			$this->remove_observer_callbacks( array( $observer ) );
			$this->journal->register_hooks();
		}
		return $this->rows_for( 'customer', $customer_id, $cursor );
	}
}
