<?php
/**
 * Tests for sync store installation.
 *
 * @package WCPOS\WooCommercePOS\Tests\Sync
 */

namespace WCPOS\WooCommercePOS\Tests\Sync;

use Automattic\WooCommerce\RestApi\UnitTests\Helpers\ProductHelper;
use WCPOS\WooCommercePOS\Activator;
use WCPOS\WooCommercePOS\Sync\Api;
use WCPOS\WooCommercePOS\Sync\Digest_Index;
use WCPOS\WooCommercePOS\Sync\Health;
use WCPOS\WooCommercePOS\Sync\Integrity_Digest;
use WCPOS\WooCommercePOS\Sync\Sync_Journal;

/**
 * Sync schema installer tests.
 *
 * @covers \WCPOS\WooCommercePOS\Activator::install_sync_schema
 */
class Test_Sync_Install extends Sync_Store_Test_Case {
	/**
	 * User fixture committed by real DDL.
	 */
	private int $committed_user_id = 0;

	/**
	 * These tests exercise INSTALL mechanics: they need REAL DDL (see setUp),
	 * and real DDL implicitly commits the wp-phpunit transaction — so cleanup
	 * must run AFTER parent::tearDown()'s rollback, or the rollback resurrects
	 * committed rows and later classes inherit them.
	 */
	public function setUp(): void {
		parent::setUp();
		// wp-phpunit rewrites per-test CREATE/DROP TABLE into TEMPORARY variants,
		// which SHOW TABLES (the health probe) cannot see — install mechanics
		// need REAL DDL, so drop the rewrite filters for these tests.
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$this->drop_sync_tables();
	}

	/**
	 * Post-rollback hygiene — see the class comment.
	 */
	public function tearDown(): void {
		parent::tearDown();
		if ( 0 !== $this->committed_user_id ) {
			wp_delete_user( $this->committed_user_id );
		}
		// Post-rollback hygiene: restore a sane committed world for later classes.
		( new \WCPOS\WooCommercePOS\Activator() )->install_sync_schema();
		delete_option( Api::SCHEMA_OPTION );
		delete_option( 'woocommerce_pos_db_version' );
		delete_option( 'woocommerce_pos_db_upgrade_lock.lock' );
		remove_all_actions( 'woocommerce_init' );
	}

	/**
	 * The public activation path creates and latches the complete store.
	 */
	public function test_install_sync_schema_creates_all_tables_and_latches_version(): void {
		( new Activator() )->install_sync_schema();

		$this->assertTrue( Health::is_healthy() );
		$this->assertSame( array(), Health::missing_tables() );
		$this->assertSame( Api::SCHEMA_VERSION, get_option( Api::SCHEMA_OPTION, null ) );
	}

	/**
	 * Pre-release upgrades discard both superseded stores after installing the journal.
	 */
	public function test_schema_upgrade_drops_legacy_change_and_order_tables(): void {
		global $wpdb;

		$legacy_tables = array(
			$wpdb->prefix . 'wcpos_sync_change_log',
			$wpdb->prefix . 'wcpos_sync_order_index',
		);
		foreach ( $legacy_tables as $table ) {
			$wpdb->query( "CREATE TABLE {$table} (id BIGINT UNSIGNED NOT NULL)" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Test-owned legacy table names.
		}
		update_option( Api::SCHEMA_OPTION, '3', false );

		( new Activator() )->install_sync_schema();

		foreach ( $legacy_tables as $table ) {
			$this->assertFalse( Health::table_exists( $table ) );
		}
	}

	/**
	 * A failed replacement install preserves the legacy stores and purge job.
	 */
	public function test_failed_schema_upgrade_preserves_legacy_store_and_purge_cron(): void {
		global $wpdb;

		$legacy_tables = array(
			$wpdb->prefix . 'wcpos_sync_change_log',
			$wpdb->prefix . 'wcpos_sync_order_index',
		);
		foreach ( $legacy_tables as $table ) {
			$wpdb->query( "CREATE TABLE {$table} (id BIGINT UNSIGNED NOT NULL)" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Test-owned legacy table names.
		}
		wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'wcpos_change_log_purge' );
		$this->assertNotFalse( wp_next_scheduled( 'wcpos_change_log_purge' ) );
		update_option( Api::SCHEMA_OPTION, '3', false );

		$skip_mutation_table = static function ( array $queries ): array {
			return array_filter(
				$queries,
				static function ( string $query ): bool {
					return false === strpos( $query, Health::MUTATIONS_TABLE );
				}
			);
		};
		add_filter( 'dbdelta_create_queries', $skip_mutation_table );
		( new Activator() )->install_sync_schema();
		remove_filter( 'dbdelta_create_queries', $skip_mutation_table );

		$this->assertFalse( Health::is_healthy() );
		$this->assertSame( '3', get_option( Api::SCHEMA_OPTION, null ) );
		foreach ( $legacy_tables as $table ) {
			$this->assertTrue( Health::table_exists( $table ) );
		}
		$this->assertNotFalse( wp_next_scheduled( 'wcpos_change_log_purge' ) );
	}

	/**
	 * Recreating a missing journal starts a new sequence generation.
	 */
	public function test_install_sync_schema_recreating_journal_resets_prune_watermark(): void {
		global $wpdb;

		$activator  = new Activator();
		$journal = new Sync_Journal();
		$activator->install_sync_schema();
		$journal->advance_prune_watermark( 'product', 40 );

		$activator->install_sync_schema();
		$this->assertSame( 40, $journal->prune_watermark() );

		$wpdb->query( 'DROP TABLE IF EXISTS ' . $journal->table_name() ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Known internal table name.
		$activator->install_sync_schema();

		$this->assertSame( 0, $journal->head_sequence() );
		$this->assertSame( 0, $journal->prune_watermark() );
	}

	/**
	 * Schema 6 (#1757): order journal rows carry no revision value. An upgrading
	 * install still holds pre-#1746 stored hashes and `'deleted'` tombstone
	 * markers; the upgrade blanks them so the planner has one revision source,
	 * and leaves catalogue/customer stamps alone.
	 */
	public function test_schema_6_upgrade_blanks_legacy_order_revisions(): void {
		global $wpdb;
		( new Activator() )->install_sync_schema();
		update_option( Api::SCHEMA_OPTION, '5', false );
		$journal = new Sync_Journal();
		$journal->record( 'order', 41, false, 'sha256:legacy', 'hook:update', false );
		$journal->record( 'order', 42, true, 'deleted', 'hook:delete', false );
		$journal->record( 'product', 43, false, '2026-07-10 00:00:00', 'hook:update', false );

		( new Activator() )->install_sync_schema();

		$rows = $wpdb->get_results( 'SELECT object_type, revision FROM ' . $journal->table_name() . ' ORDER BY sequence', ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Known internal table name.
		$this->assertSame(
			array(
				array(
					'object_type' => 'order',
					'revision' => '',
				),
				array(
					'object_type' => 'order',
					'revision' => '',
				),
				array(
					'object_type' => 'product',
					'revision' => '2026-07-10 00:00:00',
				),
			),
			$rows
		);
		$this->assertSame( Api::SCHEMA_VERSION, get_option( Api::SCHEMA_OPTION, null ) );
	}

	/**
	 * A failed schema-6 blanking keeps the OLD latch (like the schema-3 step), so
	 * the next install retries instead of latching over rows that still carry a
	 * stored order revision the planner could never see again.
	 */
	public function test_schema_6_upgrade_keeps_old_latch_when_blanking_fails(): void {
		global $wpdb;
		( new Activator() )->install_sync_schema();
		update_option( Api::SCHEMA_OPTION, '5', false );
		$journal = new Sync_Journal();
		$journal->record( 'order', 51, false, 'sha256:legacy', 'hook:update', false );

		// Break only the blanking UPDATE: point it at a table that does not exist.
		$break_blanking = static function ( string $query ): string {
			return false !== strpos( $query, "SET revision = ''" ) ? "UPDATE wcpos_no_such_table SET revision = '' WHERE 1 = 0" : $query;
		};
		add_filter( 'query', $break_blanking );
		$suppress = $wpdb->suppress_errors();
		( new Activator() )->install_sync_schema();
		$wpdb->suppress_errors( $suppress );
		remove_filter( 'query', $break_blanking );

		// get_row, not get_var: get_var() maps an empty-string value to null by design.
		$revision_of_51 = static function () use ( $wpdb, $journal ): ?string {
			$row = $wpdb->get_row( 'SELECT revision FROM ' . $journal->table_name() . ' WHERE object_id = 51', ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Known internal table name.
			return \is_array( $row ) ? (string) $row['revision'] : null;
		};

		$this->assertSame( '5', get_option( Api::SCHEMA_OPTION, null ) );
		$this->assertSame( 'sha256:legacy', $revision_of_51() );

		( new Activator() )->install_sync_schema();

		$this->assertSame( '', $revision_of_51() );
		$this->assertSame( Api::SCHEMA_VERSION, get_option( Api::SCHEMA_OPTION, null ) );
	}

	/**
	 * A 1.11.10 site (latch '5', the journal, digest and mutation tables, no till tables) upgrades
	 * to the current latch with the session and fiscal tables at full schema: every column and
	 * index their schema_sql() declares, compared against a table built from that SQL.
	 */
	public function test_schema_five_install_upgrades_to_fourteen_with_full_till_tables(): void {
		// Arrange.
		global $wpdb;
		$this->install_sync_tables_directly();
		$stores = array( new \WCPOS\WooCommercePOS\Services\Register_Session_Store(), new \WCPOS\WooCommercePOS\Services\Fiscal_Record_Store() );
		foreach ( $stores as $store ) {
			$wpdb->query( 'DROP TABLE IF EXISTS ' . $store->table_name() ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Known internal table name.
		}
		update_option( Api::SCHEMA_OPTION, '5', false );
		$shape = static function ( string $table ) use ( $wpdb ): array {
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Owned or test-owned table.
			$columns = $wpdb->get_results( "SHOW COLUMNS FROM {$table}", ARRAY_A );
			$indexes = array_map(
				static fn( array $part ): array => array_intersect_key( $part, array_flip( array( 'Key_name', 'Seq_in_index', 'Column_name', 'Non_unique' ) ) ),
				$wpdb->get_results( "SHOW INDEX FROM {$table}", ARRAY_A )
			);
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			return array( $columns, $indexes );
		};

		// Act.
		( new Activator() )->install_sync_schema();

		// Assert.
		$this->assertSame( '14', get_option( Api::SCHEMA_OPTION, null ) );
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		foreach ( $stores as $store ) {
			$reference = $store->table_name() . '_reference';
			try {
				dbDelta( $store->schema_sql( $reference, $wpdb->get_charset_collate() ) );
				$this->assertNotEmpty( $shape( $reference )[0] );
				$this->assertSame( $shape( $reference ), $shape( $store->table_name() ), $store->table_name() );
			} finally {
				$wpdb->query( "DROP TABLE IF EXISTS {$reference}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Test-owned table.
			}
		}
	}

	/**
	 * A failed repair clears the current latch so a later install retries.
	 */
	public function test_failed_repair_clears_current_latch_and_next_install_repairs_schema(): void {
		update_option( Api::SCHEMA_OPTION, Api::SCHEMA_VERSION, false );

		$activator = new Activator();
		$skip_mutation_table = static function ( array $queries ): array {
			return array_filter(
				$queries,
				static function ( string $query ): bool {
					return false === strpos( $query, Health::MUTATIONS_TABLE );
				}
			);
		};
		add_filter( 'dbdelta_create_queries', $skip_mutation_table );
		$activator->install_sync_schema();
		remove_filter( 'dbdelta_create_queries', $skip_mutation_table );

		$this->assertFalse( Health::is_healthy() );
		$this->assertNull( get_option( Api::SCHEMA_OPTION, null ) );

		$activator->install_sync_schema();

		$this->assertTrue( Health::is_healthy() );
		$this->assertSame( Api::SCHEMA_VERSION, get_option( Api::SCHEMA_OPTION, null ) );
	}

	/**
	 * A failed health check preserves the old latch so the retry still compensates
	 * legacy customer tombstones before latching the new schema.
	 */
	public function test_unhealthy_schema_upgrade_preserves_compensation_for_retry(): void {
		global $wpdb;

		$this->install_sync_tables_directly();
		$user_id    = $this->factory->user->create( array( 'role' => 'subscriber' ) );
		$this->committed_user_id = $user_id;
		$journal = new Sync_Journal();
		$journal->record( 'customer', $user_id, true, '', 'legacy-role-removal', false );
		$old_head = (int) $wpdb->get_var( 'SELECT MAX(sequence) FROM ' . $journal->table_name() ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Known internal table name.
		update_option( Api::SCHEMA_OPTION, '2', false );

		$wpdb->query( 'DROP TABLE IF EXISTS ' . $wpdb->prefix . Health::MUTATIONS_TABLE ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Known internal table name.
		$skip_mutation_table = static function ( array $queries ): array {
			return array_filter(
				$queries,
				static function ( string $query ): bool {
					return false === strpos( $query, Health::MUTATIONS_TABLE );
				}
			);
		};
		add_filter( 'dbdelta_create_queries', $skip_mutation_table );

		$activator = new Activator();
		$activator->install_sync_schema();
		remove_filter( 'dbdelta_create_queries', $skip_mutation_table );

		$this->assertFalse( Health::is_healthy() );
		$this->assertSame( '2', get_option( Api::SCHEMA_OPTION, null ) );

		$activator->install_sync_schema();

		$compensating_updates = (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM ' . $journal->table_name() . " WHERE sequence > %d AND object_type = 'customer' AND object_id = %d AND deleted = 0 AND origin = 'schema-upgrade'", // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Known internal table name with prepared values.
				$old_head,
				$user_id
			)
		);

		$this->assertSame( 1, $compensating_updates );
		$this->assertTrue( Health::is_healthy() );
		$this->assertSame( Api::SCHEMA_VERSION, get_option( Api::SCHEMA_OPTION, null ) );
	}

	/**
	 * Upgrading from a pre-3 sync schema appends a compensating customer 'update' for
	 * every live user (past the old stream head), superseding role-departure tombstones
	 * from the customer-role-only era — and a current-schema latch appends nothing more.
	 */
	public function test_customer_scope_upgrade_appends_updates_for_all_live_users(): void {
		global $wpdb;

		$this->install_sync_tables_directly();
		$user_id    = $this->factory->user->create( array( 'role' => 'subscriber' ) );
		$this->committed_user_id = $user_id;
		$journal = new Sync_Journal();
		$journal->record( 'customer', $user_id, true, '', 'legacy-role-removal', false );
		$old_head = (int) $wpdb->get_var( 'SELECT MAX(sequence) FROM ' . $journal->table_name() ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Known internal table name.
		$live_ids = array_map( 'intval', get_users( array( 'fields' => 'ids' ) ) );
		sort( $live_ids );
		update_option( Api::SCHEMA_OPTION, '2', false );

		( new Activator() )->install_sync_schema();

		$appended = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT object_id, deleted FROM ' . $journal->table_name() . ' WHERE sequence > %d ORDER BY object_id ASC', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Known internal table name with prepared sequence.
				$old_head
			),
			ARRAY_A
		);

		$this->assertSame( $live_ids, array_map( 'intval', array_column( $appended, 'object_id' ) ) );
		$this->assertSame( array_fill( 0, count( $live_ids ), '0' ), array_column( $appended, 'deleted' ) );
		$this->assertSame( Api::SCHEMA_VERSION, get_option( Api::SCHEMA_OPTION, null ) );

		// Re-latching at the current schema is not an upgrade — no second compensation pass.
		$new_head = (int) $wpdb->get_var( 'SELECT MAX(sequence) FROM ' . $journal->table_name() ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Known internal table name.
		( new Activator() )->install_sync_schema();
		$this->assertSame(
			$new_head,
			(int) $wpdb->get_var( 'SELECT MAX(sequence) FROM ' . $journal->table_name() ), // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Known internal table name.
			'a same-version re-latch must not append compensating rows'
		);
	}

	/**
	 * An unlatched sync schema queues db_upgrade even when the plugin version matches.
	 */
	public function test_version_check_queues_upgrade_when_only_sync_schema_is_unlatched(): void {
		update_option( 'woocommerce_pos_db_version', \WCPOS\WooCommercePOS\VERSION );
		delete_option( Api::SCHEMA_OPTION );
		delete_option( 'woocommerce_pos_db_upgrade_lock.lock' );
		remove_all_actions( 'woocommerce_init' );

		$activator     = new Activator();
		$reflection    = new \ReflectionClass( $activator );
		$version_check = $reflection->getMethod( 'version_check' );
		wcpos_tests_reflection_access( $version_check );
		$version_check->invoke( $activator );

		$this->assertNotFalse(
			has_action( 'woocommerce_init' ),
			'db_upgrade should be queued when the sync schema is unlatched'
		);

		do_action( 'woocommerce_init' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce lifecycle hook under test.

		$this->assertTrue( Health::is_healthy() );
		$this->assertSame( Api::SCHEMA_VERSION, get_option( Api::SCHEMA_OPTION, null ) );
	}

	/**
	 * A failed sync schema upgrade preserves the latch and releases the lock without throwing.
	 */
	public function test_version_check_sync_schema_upgrade_failure_is_logged_not_thrown(): void {
		global $wpdb;

		update_option( 'woocommerce_pos_db_version', \WCPOS\WooCommercePOS\VERSION );
		update_option( Api::SCHEMA_OPTION, '6', false );
		delete_option( 'woocommerce_pos_db_upgrade_lock.lock' );
		remove_all_actions( 'woocommerce_init' );

		$fiscal_probe = "SHOW COLUMNS FROM {$wpdb->prefix}wcpos_fiscal_records LIKE 'closure_id'";
		$fail_upgrade = static function ( string $query ) use ( $fiscal_probe ): string {
			if ( $fiscal_probe === $query ) {
				throw new \RuntimeException( 'Simulated upgrade failure.' );
			}
			return $query;
		};
		add_filter( 'query', $fail_upgrade );
		$logged      = array();
		$capture_log = static function ( bool $enabled, string $message ) use ( &$logged ): bool {
			$logged[] = $message;
			return $enabled;
		};
		// The Logger suppresses a consecutive duplicate before the filter runs; the latch test
		// logs this same line, so start from clean dedup state whatever the test order.
		\WCPOS\WooCommercePOS\Logger::reset_dedup_state();
		add_filter( 'wcpos_logging', $capture_log, 10, 2 );
		$suppress = $wpdb->suppress_errors();

		try {
			$activator     = new Activator();
			$reflection    = new \ReflectionClass( $activator );
			$version_check = $reflection->getMethod( 'version_check' );
			wcpos_tests_reflection_access( $version_check );
			$version_check->invoke( $activator );

			do_action( 'woocommerce_init' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce lifecycle hook under test.
		} finally {
			remove_filter( 'query', $fail_upgrade );
			remove_filter( 'wcpos_logging', $capture_log, 10 );
			\WCPOS\WooCommercePOS\Logger::reset_dedup_state();
			$wpdb->suppress_errors( $suppress );
		}

		$this->assertSame( '6', get_option( Api::SCHEMA_OPTION, null ) );
		$this->assertFalse( get_option( 'woocommerce_pos_db_upgrade_lock.lock', false ) );
		$this->assertCount( 1, array_filter( $logged, static fn( string $m ): bool => false !== strpos( $m, 'WCPOS database upgrade failed: Simulated upgrade failure.' ) ) );
	}

	/** Till tables whose CREATE can fail on a schema-5 upgrade. */
	public static function till_tables(): array {
		return array(
			'fiscal'  => array( \WCPOS\WooCommercePOS\Services\Fiscal_Record_Store::TABLE ),
			'session' => array( \WCPOS\WooCommercePOS\Services\Register_Session_Store::TABLE ),
		);
	}

	/**
	 * A 1.11.x site whose till table CREATE fails keeps both latches and the 1.10 change-log
	 * table, logs the failure and releases the lock, so the next request retries the upgrade.
	 *
	 * @dataProvider till_tables
	 *
	 * @param string $table Till table suffix.
	 */
	public function test_version_check_schema_five_upgrade_with_failed_till_table_create_keeps_both_latches( string $table ): void {
		// Arrange.
		global $wpdb;
		$table      = $wpdb->prefix . $table;
		$change_log = $wpdb->prefix . 'wcpos_sync_change_log';
		$this->install_sync_tables_directly();
		$wpdb->query( "DROP TABLE IF EXISTS {$table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Known internal table name.
		$wpdb->query( "CREATE TABLE {$change_log} (id BIGINT UNSIGNED NOT NULL)" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Test-owned legacy table name.
		update_option( 'woocommerce_pos_db_version', '1.10.0' );
		update_option( Api::SCHEMA_OPTION, '5', false );
		delete_option( 'woocommerce_pos_db_upgrade_lock.lock' );
		remove_all_actions( 'woocommerce_init' );
		$fail_create = static function ( string $query ) use ( $table ): string {
			return 0 === strpos( ltrim( $query ), "CREATE TABLE {$table} " ) ? 'SELECT 1 FROM wcpos_no_such_table' : $query;
		};
		$logged      = array();
		$capture_log = static function ( bool $enabled, string $message ) use ( &$logged ): bool {
			$logged[] = $message;
			return $enabled;
		};
		\WCPOS\WooCommercePOS\Logger::reset_dedup_state();
		add_filter( 'wcpos_logging', $capture_log, 10, 2 );
		add_filter( 'query', $fail_create );
		$suppress = $wpdb->suppress_errors();

		try {
			// Act.
			$activator     = new Activator();
			$reflection    = new \ReflectionClass( $activator );
			$version_check = $reflection->getMethod( 'version_check' );
			wcpos_tests_reflection_access( $version_check );
			$version_check->invoke( $activator );
			do_action( 'woocommerce_init' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce lifecycle hook under test.
		} finally {
			remove_filter( 'query', $fail_create );
			remove_filter( 'wcpos_logging', $capture_log, 10 );
			\WCPOS\WooCommercePOS\Logger::reset_dedup_state();
			$wpdb->suppress_errors( $suppress );
		}

		// Assert.
		$this->assertSame( '5', get_option( Api::SCHEMA_OPTION, null ) );
		$this->assertSame( '1.10.0', get_option( 'woocommerce_pos_db_version' ) );
		$this->assertFalse( get_option( 'woocommerce_pos_db_upgrade_lock.lock', false ) );
		$this->assertFalse( Health::table_exists( $table ) );
		$this->assertTrue( Health::table_exists( $change_log ) );
		$this->assertCount( 1, array_filter( $logged, static fn( string $m ): bool => 0 === strpos( $m, 'WCPOS database upgrade failed: ' ) ) );
	}

	/**
	 * A failed upgrade puts the plugin-version latch back, so the next request re-detects it.
	 */
	public function test_version_check_failed_upgrade_restores_the_plugin_version_latch(): void {
		global $wpdb;

		update_option( 'woocommerce_pos_db_version', '1.10.0' );
		update_option( Api::SCHEMA_OPTION, '6', false );
		delete_option( 'woocommerce_pos_db_upgrade_lock.lock' );
		remove_all_actions( 'woocommerce_init' );

		$fiscal_probe = "SHOW COLUMNS FROM {$wpdb->prefix}wcpos_fiscal_records LIKE 'closure_id'";
		$fail_upgrade = static function ( string $query ) use ( $fiscal_probe ): string {
			if ( $fiscal_probe === $query ) {
				throw new \RuntimeException( 'Simulated upgrade failure.' );
			}
			return $query;
		};
		add_filter( 'query', $fail_upgrade );
		$suppress = $wpdb->suppress_errors();

		try {
			$activator     = new Activator();
			$reflection    = new \ReflectionClass( $activator );
			$version_check = $reflection->getMethod( 'version_check' );
			wcpos_tests_reflection_access( $version_check );
			$version_check->invoke( $activator );

			// bump_versions() has already advanced the latch at this point; the failure must undo it.
			$this->assertSame( \WCPOS\WooCommercePOS\VERSION, get_option( 'woocommerce_pos_db_version' ) );

			do_action( 'woocommerce_init' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce lifecycle hook under test.
		} finally {
			remove_filter( 'query', $fail_upgrade );
			$wpdb->suppress_errors( $suppress );
		}

		$this->assertSame( '1.10.0', get_option( 'woocommerce_pos_db_version' ) );
		$this->assertSame( '6', get_option( Api::SCHEMA_OPTION, null ) );
		$this->assertFalse( get_option( 'woocommerce_pos_db_upgrade_lock.lock', false ) );
	}

	/**
	 * A same-request write after schema migration reaches both sync observers.
	 */
	public function test_version_check_registers_observers_after_sync_schema_upgrade(): void {
		$original_observers = $this->detach_sync_observers();

		try {
			update_option( 'woocommerce_pos_db_version', \WCPOS\WooCommercePOS\VERSION );
			update_option( Api::SCHEMA_OPTION, '4', false );
			delete_option( 'woocommerce_pos_db_upgrade_lock.lock' );
			remove_all_actions( 'woocommerce_init' );

			$activator     = new Activator();
			$reflection    = new \ReflectionClass( $activator );
			$version_check = $reflection->getMethod( 'version_check' );
			wcpos_tests_reflection_access( $version_check );
			$version_check->invoke( $activator );

			do_action( 'woocommerce_init' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce lifecycle hook under test.
			$product_id = ProductHelper::create_simple_product()->get_id();

			$this->assertGreaterThan( 0, ( new Sync_Journal() )->head_sequence( array( 'product' ) ) );
			$this->assertArrayHasKey( $product_id, ( new Digest_Index() )->read_digests( 'products', array( $product_id ) ) );
		} finally {
			$this->detach_sync_observers();
			foreach ( $original_observers as $observer ) {
				add_filter( $observer['hook'], $observer['callback'], $observer['priority'], $observer['accepted_args'] );
			}
		}
	}

	/**
	 * An \Error after the schema latch is written still leaves the sync observers registered, so the rest
	 * of the request is journaled: Init read the old latch and skipped them.
	 */
	public function test_version_check_error_after_schema_latch_still_registers_observers(): void {
		$original_observers = $this->detach_sync_observers();
		$throw_error        = static function () {
			throw new \Error( 'Simulated third-party fatal' );
		};

		try {
			update_option( 'woocommerce_pos_db_version', \WCPOS\WooCommercePOS\VERSION );
			update_option( Api::SCHEMA_OPTION, '4', false );
			delete_option( 'woocommerce_pos_db_upgrade_lock.lock' );
			remove_all_actions( 'woocommerce_init' );
			// Read only after install_sync_schema() latched the schema, inside db_upgrade().
			add_filter( 'pre_option_' . \WCPOS\WooCommercePOS\Admin\Permalink::DB_KEY, $throw_error );

			$activator     = new Activator();
			$reflection    = new \ReflectionClass( $activator );
			$version_check = $reflection->getMethod( 'version_check' );
			wcpos_tests_reflection_access( $version_check );
			$version_check->invoke( $activator );

			do_action( 'woocommerce_init' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce lifecycle hook under test.
			remove_filter( 'pre_option_' . \WCPOS\WooCommercePOS\Admin\Permalink::DB_KEY, $throw_error );
			$product_id = ProductHelper::create_simple_product()->get_id();

			$this->assertSame( Api::SCHEMA_VERSION, get_option( Api::SCHEMA_OPTION, null ) );
			$this->assertFalse( get_option( 'woocommerce_pos_db_upgrade_lock.lock', false ) );
			$this->assertGreaterThan( 0, ( new Sync_Journal() )->head_sequence( array( 'product' ) ) );
			$this->assertArrayHasKey( $product_id, ( new Digest_Index() )->read_digests( 'products', array( $product_id ) ) );
		} finally {
			remove_filter( 'pre_option_' . \WCPOS\WooCommercePOS\Admin\Permalink::DB_KEY, $throw_error );
			$this->detach_sync_observers();
			foreach ( $original_observers as $observer ) {
				add_filter( $observer['hook'], $observer['callback'], $observer['priority'], $observer['accepted_args'] );
			}
		}
	}

	/**
	 * A schema-latch read that keeps throwing \Error fails the sync upgrade and the observer check after
	 * it; both are logged and the request carries on with the lock released.
	 */
	public function test_version_check_schema_read_that_keeps_throwing_is_logged_not_fatal(): void {
		update_option( 'woocommerce_pos_db_version', \WCPOS\WooCommercePOS\VERSION );
		update_option( Api::SCHEMA_OPTION, '4', false );
		delete_option( 'woocommerce_pos_db_upgrade_lock.lock' );
		remove_all_actions( 'woocommerce_init' );
		$throw_error = static function () {
			throw new \Error( 'Simulated third-party fatal' );
		};
		$arm         = static function () use ( $throw_error ): void {
			add_filter( 'pre_option_' . Api::SCHEMA_OPTION, $throw_error );
		};
		$logged      = array();
		$capture_log = static function ( bool $enabled, string $message ) use ( &$logged ): bool {
			$logged[] = $message;
			return $enabled;
		};
		\WCPOS\WooCommercePOS\Logger::reset_dedup_state();
		add_filter( 'wcpos_logging', $capture_log, 10, 2 );

		try {
			$activator     = new Activator();
			$reflection    = new \ReflectionClass( $activator );
			$version_check = $reflection->getMethod( 'version_check' );
			wcpos_tests_reflection_access( $version_check );
			$version_check->invoke( $activator );
			// Armed after version_check() read the latch, so every read inside the deferred upgrade throws.
			add_action( 'woocommerce_init', $arm, 9 ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce lifecycle hook under test.

			do_action( 'woocommerce_init' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce lifecycle hook under test.
		} finally {
			remove_filter( 'pre_option_' . Api::SCHEMA_OPTION, $throw_error );
			remove_filter( 'wcpos_logging', $capture_log, 10 );
			\WCPOS\WooCommercePOS\Logger::reset_dedup_state();
		}

		$this->assertSame( '4', get_option( Api::SCHEMA_OPTION, null ) );
		$this->assertFalse( get_option( 'woocommerce_pos_db_upgrade_lock.lock', false ) );
		$this->assertCount( 1, array_filter( $logged, static fn( string $m ): bool => 0 === strpos( $m, 'WCPOS database upgrade failed: Simulated third-party fatal' ) ) );
		$this->assertCount( 1, array_filter( $logged, static fn( string $m ): bool => 0 === strpos( $m, 'WCPOS sync observers not registered after the upgrade: Simulated third-party fatal' ) ) );
	}

	/**
	 * Hiding a record in the request that ran the schema upgrade still tombstones it: Init skipped the
	 * visibility observer on the old latch, so the upgrade registers it with the journal and digest.
	 */
	public function test_version_check_registers_visibility_observer_after_sync_schema_upgrade(): void {
		$original_observers = $this->detach_sync_observers();

		try {
			update_option( 'woocommerce_pos_db_version', \WCPOS\WooCommercePOS\VERSION );
			update_option( Api::SCHEMA_OPTION, '4', false );
			delete_option( 'woocommerce_pos_db_upgrade_lock.lock' );
			remove_all_actions( 'woocommerce_init' );

			$activator     = new Activator();
			$reflection    = new \ReflectionClass( $activator );
			$version_check = $reflection->getMethod( 'version_check' );
			wcpos_tests_reflection_access( $version_check );
			$version_check->invoke( $activator );
			do_action( 'woocommerce_init' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce lifecycle hook under test.
			// Written after the upgrade's DDL committed, so the test transaction rolls them back.
			$product_id = ProductHelper::create_simple_product()->get_id();
			update_option( 'woocommerce_pos_settings_general', array( 'pos_only_products' => true ), false );
			$journal = new Sync_Journal();
			$cursor  = $journal->head_sequence();

			\WCPOS\WooCommercePOS\Services\Settings::instance()->update_visibility_settings(
				array(
					'post_type'  => 'products',
					'visibility' => 'online_only',
					'ids'        => array( $product_id ),
				)
			);

			$rows = $journal->page( array( 'product' ), $cursor, 100 )['rows'];
			$this->assertSame( array( array( $product_id, 1 ) ), array_map( static fn( array $row ): array => array( (int) $row['object_id'], (int) $row['deleted'] ), $rows ) );
		} finally {
			$this->detach_sync_observers();
			delete_option( \WCPOS\WooCommercePOS\Sync\Pos_Visibility::OPTION );
			delete_option( 'woocommerce_pos_settings_general' );
			foreach ( $original_observers as $observer ) {
				add_filter( $observer['hook'], $observer['callback'], $observer['priority'], $observer['accepted_args'] );
			}
		}
	}

	/**
	 * The schema upgrade clears the retired legacy purge cron — its class is
	 * gone, so a surviving recurring event would fire an unhandled hook forever.
	 */
	public function test_schema_upgrade_clears_legacy_purge_cron(): void {
		wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'wcpos_change_log_purge' );
		$this->assertNotFalse( wp_next_scheduled( 'wcpos_change_log_purge' ) );
		update_option( Api::SCHEMA_OPTION, '3', false );

		( new Activator() )->install_sync_schema();

		$this->assertFalse( wp_next_scheduled( 'wcpos_change_log_purge' ) );
	}

	/**
	 * Detach journal and digest observers, returning their hook registrations.
	 *
	 * @return array<int, array{hook: string, callback: callable, priority: int, accepted_args: int}>
	 */
	private function detach_sync_observers(): array {
		global $wp_filter;

		$detached = array();
		foreach ( $wp_filter as $hook_name => $hook ) {
			foreach ( $hook->callbacks as $priority => $callbacks ) {
				foreach ( $callbacks as $callback ) {
					$function = $callback['function'];
					if ( ! \is_array( $function ) || ! isset( $function[0] ) || ( ! $function[0] instanceof Sync_Journal && ! $function[0] instanceof Integrity_Digest && ! $function[0] instanceof \WCPOS\WooCommercePOS\Sync\Visibility_Observer ) ) {
						continue;
					}

					$detached[] = array(
						'hook'          => $hook_name,
						'callback'      => $function,
						'priority'      => $priority,
						'accepted_args' => $callback['accepted_args'],
					);
					remove_filter( $hook_name, $function, $priority );
				}
			}
		}

		return $detached;
	}
}
