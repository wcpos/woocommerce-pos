<?php
/**
 * Tests for uninstall.php cleanup.
 *
 * The uninstall script must remove every derived/operational record the
 * plugin creates (sync tables, cron events, transients, print-job posts,
 * token user meta, sync-state options) while preserving user-authored
 * configuration (settings, receipt templates, receipt sequence, roles) and
 * NEVER touching WCPOS Pro's data. A full wipe of user-authored
 * configuration is opt-in via the WCPOS_REMOVE_ALL_DATA constant or the
 * wcpos_remove_all_data option.
 *
 * @package WCPOS\WooCommercePOS\Tests
 */

namespace WCPOS\WooCommercePOS\Tests;

use WP_UnitTestCase;
use WCPOS\WooCommercePOS\Activator;
use WCPOS\WooCommercePOS\Services\Analytics_Profile;
use WCPOS\WooCommercePOS\Services\Cashier_Pin;
use WCPOS\WooCommercePOS\Services\Font_Pack_Loader;
use WCPOS\WooCommercePOS\Sync\Health;

/**
 * Tests for uninstall.php behavior.
 *
 * @internal
 */
class Test_Uninstall extends WP_UnitTestCase {
	/**
	 * Cron hooks the uninstall script must clear that no longer have a class
	 * constant (legacy hooks). Current hooks are asserted via their constants.
	 *
	 * @var string[]
	 */
	private const LEGACY_CRON_HOOKS = array(
		'wcpos_change_log_purge',
	);

	/** Retired tables retained in uninstall for sites skipping old upgrades. */
	private const LEGACY_TABLES = array( 'wcpos_sync_change_log', 'wcpos_sync_order_index', 'wcpos_closures', 'wcpos_closures_folded', 'wcpos_cash_movements', 'wcpos_cash_movements_folded', 'wcpos_registers', 'wcpos_registers_folded' );

	/**
	 * User fixture committed by real DDL.
	 *
	 * @var int
	 */
	private $committed_user_id = 0;

	/**
	 * Snapshot of plugin option rows taken before each test.
	 *
	 * @var array<int, array{option_name: string, option_value: string, autoload: string}>
	 */
	private $options_snapshot = array();

	/**
	 * Load the uninstall script (defines functions; must not execute the sweep).
	 *
	 * These tests exercise the uninstall DROP TABLE path: they need REAL DDL,
	 * so the wp-phpunit filters that rewrite per-test CREATE/DROP TABLE into
	 * TEMPORARY variants (invisible to the SHOW TABLES health probe) are
	 * removed — the same pattern as Test_Sync_Install.
	 *
	 * Real DDL also commits the wp-phpunit transaction, which makes the
	 * option sweep durable — so plugin option rows are snapshotted here and
	 * restored post-rollback in tearDown, keeping the committed world stable
	 * for later test classes.
	 */
	public function setUp(): void {
		parent::setUp();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		require_once \dirname( __DIR__, 2 ) . '/uninstall.php';

		global $wpdb;
		$rows                   = $wpdb->get_results(
			"SELECT option_name, option_value, autoload FROM {$wpdb->options} WHERE option_name LIKE 'wcpos\_%' OR option_name LIKE 'woocommerce\_pos\_%'",
			ARRAY_A
		);
		$this->options_snapshot = $rows;
	}

	/**
	 * Post-rollback hygiene — real DDL implicitly commits the wp-phpunit
	 * transaction, so cleanup must run AFTER parent::tearDown()'s rollback
	 * and restore a sane committed world for later classes.
	 */
	public function tearDown(): void {
		parent::tearDown();

		( new Activator() )->install_sync_schema();
		// The sweep removes the bootstrap-installed font pack from the real
		// uploads directory; later suites need it for the raster support probe.
		( new Font_Pack_Loader() )->ensure_all();
		$this->restore_roles_and_caps();
		( new \WCPOS\WooCommercePOS\Templates() )->register_taxonomy();
		if ( 0 !== $this->committed_user_id ) {
			wp_delete_user( $this->committed_user_id );
			$this->committed_user_id = 0;
		}

		// Restore the pre-test plugin option rows the committed sweep deleted,
		// and remove any plugin options a test added.
		global $wpdb;
		$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE 'wcpos\_%' OR option_name LIKE 'woocommerce\_pos\_%'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Test hygiene for committed writes.
		foreach ( $this->options_snapshot as $row ) {
			$wpdb->insert( $wpdb->options, $row );
		}
		wp_cache_flush();

		$leftovers = get_posts(
			array(
				'post_type'      => array( 'wcpos_print_job', 'wcpos_template' ),
				'post_status'    => 'any',
				'posts_per_page' => -1,
				'fields'         => 'ids',
			)
		);
		foreach ( $leftovers as $post_id ) {
			wp_delete_post( $post_id, true );
		}
	}

	/**
	 * Run the uninstall exactly as the WP_UNINSTALL_PLUGIN block does:
	 * per-site sweep, then network-wide user meta, then a cache flush.
	 *
	 * @param bool $remove_all Full-wipe flag.
	 */
	private function run_uninstall( bool $remove_all ): void {
		woocommerce_pos_uninstall_site( $remove_all );
		woocommerce_pos_uninstall_user_meta();
		wp_cache_flush();
	}

	/**
	 * Pin Pro-presence detection to a fixed state via the uninstall filter, so
	 * tests behave identically whether or not the checkout has Pro on disk.
	 *
	 * @param bool $installed Desired detection result.
	 */
	private function pin_pro_installed( bool $installed ): void {
		remove_all_filters( 'wcpos_uninstall_pro_installed' );
		add_filter( 'wcpos_uninstall_pro_installed', $installed ? '__return_true' : '__return_false' );
	}

	/**
	 * Ensure the WooCommerce database log table exists for uninstall fixtures.
	 */
	private function ensure_log_table_exists(): string {
		global $wpdb;

		$table           = $wpdb->prefix . 'woocommerce_log';
		$charset_collate = $wpdb->get_charset_collate();
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) ) {
			return $table;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Test fixture DDL.
		$wpdb->query(
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Test-owned WooCommerce log table name.
			"CREATE TABLE {$table} (
				log_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				timestamp datetime NOT NULL,
				level smallint(4) NOT NULL,
				message longtext NOT NULL,
				source varchar(200) NOT NULL,
				context longtext NULL,
				PRIMARY KEY (log_id),
				KEY source (source(191))
			) {$charset_collate}" // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Test DDL with a safe table prefix.
		); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Test fixture DDL.

		return $table;
	}

	/**
	 * Restore POS roles and capabilities via the activator (the full-wipe
	 * path removes them, and later test classes rely on activation state).
	 */
	private function restore_roles_and_caps(): void {
		( new Activator() )->single_activate( false );
	}

	/**
	 * Requiring uninstall.php without WP_UNINSTALL_PLUGIN must be a no-op.
	 */
	public function test_require_without_uninstall_constant_does_not_run_sweep(): void {
		$this->assertTrue(
			\function_exists( 'woocommerce_pos_uninstall_site' ),
			'uninstall.php should define woocommerce_pos_uninstall_site() when required'
		);
		$this->assertTrue(
			Health::is_healthy(),
			'Requiring uninstall.php must not drop the sync tables'
		);
	}

	/**
	 * Shared definitions and a repeated entrypoint load must not run cleanup.
	 */
	public function test_uninstall_functions_file_defines_the_cleanup_without_side_effects(): void {
		$this->assertTrue( Health::is_healthy(), 'Precondition: sync tables installed' );

		require_once \dirname( __DIR__, 2 ) . '/uninstall-functions.php';
		$this->assertTrue( \function_exists( 'woocommerce_pos_uninstall_network' ) );

		require \dirname( __DIR__, 2 ) . '/uninstall.php';
		$this->assertTrue( Health::is_healthy(), 'Loading definitions again must not drop sync tables' );
	}

	/**
	 * Network cleanup removes shared POS user meta and the integrity result.
	 */
	public function test_uninstall_network_removes_user_meta_and_the_integrity_result_once(): void {
		$user_id = $this->factory()->user->create();
		add_user_meta( $user_id, '_woocommerce_pos_refresh_tokens', array( 'token' ) );
		update_site_option( 'woocommerce_pos_file_integrity', array( 'x' ) );

		try {
			$this->pin_pro_installed( false );
			woocommerce_pos_uninstall_network();
			wp_cache_flush();

			$this->assertSame( '', get_user_meta( $user_id, '_woocommerce_pos_refresh_tokens', true ) );
			$this->assertFalse( get_site_option( 'woocommerce_pos_file_integrity' ) );
		} finally {
			remove_all_filters( 'wcpos_uninstall_pro_installed' );
		}
	}

	/**
	 * Pro's bundled core signs cashiers in with the refresh tokens, so they stay
	 * while Pro is installed; every other POS user meta key still goes.
	 */
	public function test_uninstall_network_pro_installed_keeps_refresh_tokens(): void {
		// Arrange.
		$user_id = $this->factory()->user->create();
		add_user_meta( $user_id, '_woocommerce_pos_refresh_tokens', array( 'token' ) );
		add_user_meta( $user_id, '_woocommerce_pos_last_access', '2026-08-14' );
		add_user_meta( $user_id, '_wcpos_logs_last_viewed', '2026-08-14' );
		add_user_meta( $user_id, 'wcpos_last_store_id', 123 );

		try {
			$this->pin_pro_installed( true );

			// Act.
			woocommerce_pos_uninstall_network();
			wp_cache_flush();

			// Assert.
			$this->assertSame( array( 'token' ), get_user_meta( $user_id, '_woocommerce_pos_refresh_tokens', true ), 'Refresh tokens stay while Pro is installed' );
			foreach ( array( '_woocommerce_pos_last_access', '_wcpos_logs_last_viewed', 'wcpos_last_store_id' ) as $key ) {
				$this->assertSame( '', get_user_meta( $user_id, $key, true ), "{$key} should still be deleted" );
			}
		} finally {
			remove_all_filters( 'wcpos_uninstall_pro_installed' );
		}
	}

	/**
	 * The cashier PIN record, its failure count and its disabled mark are POS user meta, so the
	 * network cleanup removes them whether or not Pro is installed.
	 */
	public function test_uninstall_network_removes_cashier_pin_meta_with_and_without_pro(): void {
		// Arrange.
		$user_id = $this->factory()->user->create();
		$keys    = array( Cashier_Pin::META_KEY, Cashier_Pin::FAILURES_META_KEY, Cashier_Pin::DISABLED_META_KEY );

		try {
			foreach ( array( false, true ) as $pro_installed ) {
				foreach ( $keys as $key ) {
					add_user_meta( $user_id, $key, 'x' );
				}
				$this->pin_pro_installed( $pro_installed );

				// Act.
				woocommerce_pos_uninstall_network();
				wp_cache_flush();

				// Assert.
				foreach ( $keys as $key ) {
					$this->assertSame( '', get_user_meta( $user_id, $key, true ), $key . ( $pro_installed ? ' with Pro' : ' without Pro' ) );
				}
			}
		} finally {
			remove_all_filters( 'wcpos_uninstall_pro_installed' );
		}
	}

	/**
	 * Pro must retain the shared wipe choice until it removes Free's data.
	 */
	public function test_uninstall_preserves_the_wipe_choice_while_pro_is_installed(): void {
		update_option( 'wcpos_remove_all_data', 'yes' );

		try {
			$this->pin_pro_installed( true );
			woocommerce_pos_uninstall_site();
			wp_cache_flush();
			$this->assertSame( 'yes', get_option( 'wcpos_remove_all_data' ) );

			$this->pin_pro_installed( false );
			woocommerce_pos_uninstall_site();
			wp_cache_flush();
			$this->assertFalse( get_option( 'wcpos_remove_all_data' ) );
		} finally {
			remove_all_filters( 'wcpos_uninstall_pro_installed' );
		}
	}

	/**
	 * A plugin-named symlink must never be traversed into external storage.
	 */
	public function test_uninstall_rmdir_refuses_top_level_symlink(): void {
		$root    = sys_get_temp_dir() . '/wcpos-uninstall-' . uniqid();
		$target  = $root . '/shared';
		$link    = $root . '/wcpos-templates';
		$payload = $target . '/payload.txt';
		wp_mkdir_p( $target );
		file_put_contents( $payload, 'outside' );

		if ( ! symlink( $target, $link ) ) {
			unlink( $payload );
			rmdir( $target );
			rmdir( $root );
			$this->markTestSkipped( 'Symlinks are not available in this test environment.' );
		}

		try {
			woocommerce_pos_uninstall_rmdir( $link );

			$this->assertFileExists( $payload, 'Top-level symlink targets must not be traversed' );
			$this->assertTrue( is_link( $link ), 'A refused symlink should remain untouched' );
		} finally {
			if ( is_link( $link ) ) {
				unlink( $link );
			}
			if ( file_exists( $payload ) ) {
				unlink( $payload );
			}
			rmdir( $target );
			rmdir( $root );
		}
	}

	/**
	 * Owned directories are removed without traversing nested symlink targets.
	 */
	public function test_uninstall_rmdir_removes_owned_directory_without_following_nested_symlink(): void {
		$root          = sys_get_temp_dir() . '/wcpos-uninstall-' . uniqid();
		$dir           = $root . '/wcpos-templates';
		$nested        = $dir . '/nested';
		$external      = $root . '/shared';
		$external_file = $external . '/payload.txt';
		$link          = $dir . '/shared-link';
		wp_mkdir_p( $nested );
		wp_mkdir_p( $external );
		file_put_contents( $nested . '/cache.txt', 'cache' );
		file_put_contents( $external_file, 'outside' );

		if ( ! symlink( $external, $link ) ) {
			unlink( $nested . '/cache.txt' );
			unlink( $external_file );
			rmdir( $nested );
			rmdir( $dir );
			rmdir( $external );
			rmdir( $root );
			$this->markTestSkipped( 'Symlinks are not available in this test environment.' );
		}

		try {
			woocommerce_pos_uninstall_rmdir( $dir );

			$this->assertDirectoryDoesNotExist( $dir );
			$this->assertFileExists( $external_file, 'Nested symlink targets must not be traversed' );
		} finally {
			if ( is_link( $link ) ) {
				unlink( $link );
			}
			if ( file_exists( $nested . '/cache.txt' ) ) {
				unlink( $nested . '/cache.txt' );
			}
			if ( file_exists( $external_file ) ) {
				unlink( $external_file );
			}
			if ( is_dir( $nested ) ) {
				rmdir( $nested );
			}
			if ( is_dir( $dir ) ) {
				rmdir( $dir );
			}
			rmdir( $external );
			rmdir( $root );
		}
	}

	/** Every schema owner must belong to exactly one uninstall table list. */
	public function test_uninstall_table_lists_cover_every_owned_table(): void {
		global $wpdb;

		// Arrange: discover owners rather than maintaining another table list.
		$root       = \dirname( __DIR__, 2 ) . '/includes';
		$files      = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $root ) );
		$discovered = array();
		foreach ( $files as $file ) {
			if ( 'php' !== $file->getExtension() || ! preg_match( '/function\s+schema_sql\s*\(/', file_get_contents( $file->getPathname() ) ) ) {
				continue;
			}
			$class = 'WCPOS\\WooCommercePOS\\' . str_replace( '/', '\\', substr( $file->getPathname(), \strlen( $root ) + 1, -4 ) );
			if ( ! class_exists( $class ) || ( new \ReflectionClass( $class ) )->isAbstract() ) {
				continue;
			}
			$store        = new $class();
			$discovered[] = substr( $store->table_name(), \strlen( $wpdb->prefix ) );
		}
		$derived       = woocommerce_pos_uninstall_table_suffixes();
		$configuration = woocommerce_pos_uninstall_configuration_table_suffixes();
		$listed        = array_values( array_diff( array_merge( $derived, $configuration ), self::LEGACY_TABLES ) );
		sort( $discovered );
		sort( $listed );

		// Assert: new tables cannot silently escape uninstall coverage.
		$message = 'a new Owned Table needs a line in uninstall.php';
		$this->assertNotEmpty( $discovered, $message );
		$this->assertSame( $discovered, $listed, $message );
		$this->assertSame( array(), array_intersect( $derived, $configuration ) );
		foreach ( Health::required_tables() as $table ) {
			$this->assertContains( substr( $table, \strlen( $wpdb->prefix ) ), $derived, $message );
		}
	}

	/** Every scheduled hook, plus retired hooks, must be cleared on uninstall. */
	public function test_uninstall_cron_list_covers_every_scheduled_hook(): void {
		$scheduled = $this->scheduled_cron_hooks();
		$hooks     = woocommerce_pos_uninstall_cron_hooks();
		$this->assertNotEmpty( $scheduled );
		foreach ( $scheduled as $hook => $location ) {
			$this->assertContains( $hook, $hooks, "uninstall.php must clear {$hook} (scheduled at {$location})" );
		}
		foreach ( self::LEGACY_CRON_HOOKS as $hook ) {
			$this->assertContains( $hook, $hooks );
		}
	}

	/** Fully qualified schedulers match, but namespaced lookalikes do not. */
	public function test_cron_scanner_accepts_fully_qualified_scheduler_calls(): void {
		// Arrange.
		$source = <<<'PHP'
<?php
namespace WCPOS\WooCommercePOS\Tests;
class Cron_Scanner_Fqn_Probe {
	const HOOK = 'wcpos_fqn_probe';
	public function schedule(): void {
		\wp_schedule_event( time(), 'hourly', self::HOOK );
	}
}
PHP;
		$qualified_source = <<<'PHP'
<?php
namespace WCPOS\WooCommercePOS\Tests;
Other\wp_schedule_event( time(), 'hourly', 'wcpos_not_a_hook' );
PHP;
		// phpcs:ignore Squiz.PHP.Eval.Discouraged -- Load the fixture constant without invoking its scheduling method.
		eval( substr( $source, 5 ) );

		// Act.
		$hooks           = $this->scheduled_cron_hooks_in_source( $source, 'fully-qualified.php' );
		$qualified_hooks = $this->scheduled_cron_hooks_in_source( $qualified_source, 'qualified.php' );

		// Assert.
		$this->assertArrayHasKey( 'wcpos_fqn_probe', $hooks );
		$this->assertSame( array( 'wcpos_fqn_probe' => 'fully-qualified.php:6' ), $hooks );
		$this->assertSame( array(), $qualified_hooks );
	}

	/**
	 * Discover scheduled hooks: hand-named lists drifted (wcpos_payments_sweep).
	 * Unresolved expressions fail loudly so new scheduling styles need coverage.
	 *
	 * @return array<string,string> Hook names mapped to file:line locations.
	 */
	private function scheduled_cron_hooks(): array {
		$hooks = array();
		$files = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( \dirname( __DIR__, 2 ) . '/includes' ) );
		foreach ( $files as $file ) {
			if ( 'php' !== $file->getExtension() ) {
				continue;
			}
			$hooks = array_replace( $hooks, $this->scheduled_cron_hooks_in_source( file_get_contents( $file->getPathname() ), $file->getPathname() ) );
		}
		return $hooks;
	}

	/**
	 * Discover scheduled hooks in PHP source.
	 *
	 * @param string $source   PHP source text.
	 * @param string $location Source file location.
	 * @return array<string,string> Hook names mapped to file:line locations.
	 */
	private function scheduled_cron_hooks_in_source( string $source, string $location ): array {
		$hooks      = array();
		$schedulers = array(
			'wp_schedule_event'         => 2,
			'wp_schedule_single_event'  => 1,
			'as_schedule_single_action' => 1,
		);
		$name_tokens = array( T_STRING, T_NS_SEPARATOR );
		if ( \defined( 'T_NAME_QUALIFIED' ) ) {
			$name_tokens[] = T_NAME_QUALIFIED;
			$name_tokens[] = T_NAME_FULLY_QUALIFIED;
		}
		$tokens = array();
		foreach ( token_get_all( $source ) as $token ) {
			if ( ! \is_array( $token ) ) {
				$token = array( 0, $token, 0 );
			}
			if ( ! \in_array( $token[0], array( T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ), true ) ) {
				$tokens[] = $token;
			}
		}
		$namespace = '';
		$class     = '';
		$imports   = array();
		$depth     = 0;
		$top_depth = 0;
		foreach ( $tokens as $i => $token ) {
			if ( '{' === $token[1] || T_CURLY_OPEN === $token[0] || T_DOLLAR_OPEN_CURLY_BRACES === $token[0] ) {
				++$depth;
			} elseif ( '}' === $token[1] ) {
				--$depth;
			}
			if ( T_NAMESPACE === $token[0] ) {
				$namespace = '';
				$imports   = array();
				$j         = $i + 1;
				while ( isset( $tokens[ $j ] ) && \in_array( $tokens[ $j ][0], $name_tokens, true ) ) {
					$namespace .= $tokens[ $j++ ][1];
				}
				$top_depth = '{' === $tokens[ $j ][1] ? $depth + 1 : $depth;
			}
			if ( T_USE === $token[0] && $depth === $top_depth && \in_array( $tokens[ $i + 1 ][0], $name_tokens, true ) ) {
				$name  = '';
				$alias = '';
				for ( $j = $i + 1; isset( $tokens[ $j ] ); ++$j ) {
					$part = $tokens[ $j ];
					if ( T_AS === $part[0] ) {
						$alias = $tokens[ ++$j ][1];
					} elseif ( \in_array( $part[0], $name_tokens, true ) ) {
						$name .= $part[1];
					} elseif ( ',' === $part[1] || ';' === $part[1] ) {
						$segments = explode( '\\', $name );
						$imports[ strtolower( $alias ? $alias : end( $segments ) ) ] = ltrim( $name, '\\' );
						$name  = '';
						$alias = '';
						if ( ';' === $part[1] ) {
							break;
						}
					}
				}
			}
			if ( T_CLASS === $token[0] && T_STRING === $tokens[ $i + 1 ][0] ) {
				$class = $namespace . '\\' . $tokens[ $i + 1 ][1];
			}
			$scheduler = '';
			if ( T_STRING === $token[0] ) {
				$scheduler = $token[1];
			} elseif ( \defined( 'T_NAME_FULLY_QUALIFIED' ) && T_NAME_FULLY_QUALIFIED === $token[0] ) {
				$scheduler = ltrim( $token[1], '\\' );
			}
			if ( ! isset( $schedulers[ $scheduler ] ) || '(' !== $tokens[ $i + 1 ][1] ) {
				continue;
			}
			if ( \in_array( $tokens[ $i - 1 ][0], array( T_FUNCTION, T_OBJECT_OPERATOR, T_DOUBLE_COLON ), true ) ) {
				continue;
			}
			// PHP 7.4 splits qualified names into namespace, separator, and name tokens.
			if ( T_NS_SEPARATOR === $tokens[ $i - 1 ][0] && \in_array( $tokens[ $i - 2 ][0], array( T_STRING, T_NAMESPACE ), true ) ) {
				continue;
			}
			$arguments = array( array() );
			$argument  = 0;
			$nesting   = 1;
			for ( $j = $i + 2; isset( $tokens[ $j ] ); ++$j ) {
				$part = $tokens[ $j ];
				if ( \in_array( $part[1], array( '(', '[', '{' ), true ) ) {
					++$nesting;
				} elseif ( \in_array( $part[1], array( ')', ']', '}' ), true ) ) {
					--$nesting;
				}
				if ( 0 === $nesting ) {
					break;
				}
				if ( 1 === $nesting && ',' === $part[1] ) {
					$arguments[ ++$argument ] = array();
				} else {
					$arguments[ $argument ][] = $part;
				}
			}
			$operand       = $arguments[ $schedulers[ $scheduler ] ] ?? array();
			$hook_location = $location . ':' . $token[2];
			$hook          = null;
			if ( 1 === count( $operand ) && T_CONSTANT_ENCAPSED_STRING === $operand[0][0] ) {
				$literal = $operand[0][1];
				$hook    = "'" === $literal[0] ? str_replace( array( "\\'", '\\\\' ), array( "'", '\\' ), substr( $literal, 1, -1 ) ) : stripcslashes( substr( $literal, 1, -1 ) );
			} elseif ( preg_match( '/^([\\\\\w]+)::(\w+)$/', implode( '', array_column( $operand, 1 ) ), $match ) ) {
				$owner = $match[1];
				if ( \in_array( strtolower( $owner ), array( 'self', 'static' ), true ) ) {
					$owner = $class;
				} elseif ( '\\' !== $owner[0] ) {
					$segments = explode( '\\', $owner, 2 );
					$owner    = isset( $imports[ strtolower( $segments[0] ) ] ) ? $imports[ strtolower( $segments[0] ) ] . ( isset( $segments[1] ) ? '\\' . $segments[1] : '' ) : $namespace . '\\' . $owner;
				}
				$constant = $owner . '::' . $match[2];
				if ( \defined( $constant ) ) {
					$hook = constant( $constant );
				}
			}
			if ( ! \is_string( $hook ) ) {
				$this->fail( "{$hook_location}: extend the resolver for the scheduled hook" );
			}
			$hooks[ $hook ] = $hook_location;
		}
		return $hooks;
	}

	/**
	 * Uninstall.php cannot load plugin code, so it mirrors the analytics count
	 * bands by hand. Pin the copy against the constant it mirrors.
	 */
	public function test_uninstall_count_bands_match_the_analytics_profile(): void {
		foreach ( Analytics_Profile::COUNT_BANDS as $label => $upper_bound ) {
			// PHP casts the numeric '0' key to an integer, so compare as strings —
			// both band functions declare a string return and coerce on the way out.
			$this->assertSame(
				(string) $label,
				woocommerce_pos_uninstall_count_band( $upper_bound ),
				"uninstall.php band table drifted from Analytics_Profile at {$label}"
			);
			$this->assertSame(
				Analytics_Profile::band( $upper_bound + 1 ),
				woocommerce_pos_uninstall_count_band( $upper_bound + 1 ),
				"uninstall.php band table drifted from Analytics_Profile above {$label}"
			);
		}

		$largest = max( Analytics_Profile::COUNT_BANDS );
		$this->assertSame( Analytics_Profile::OVERFLOW_BAND, woocommerce_pos_uninstall_count_band( $largest + 1 ) );
	}

	/**
	 * Uninstall reports the release being deleted, not a stale db version.
	 */
	public function test_uninstall_report_reads_installed_plugin_version_from_header(): void {
		update_option( 'woocommerce_pos_settings_general', array( 'tracking_consent' => 'allowed' ) );
		update_option( 'woocommerce_pos_uuid', 'aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee' );
		update_option( 'woocommerce_pos_db_version', '0.0.1' );
		wp_set_current_user( 0 );

		$requests  = array();
		$intercept = static function ( $preempt, $args, $url ) use ( &$requests ) {
			$requests[] = array(
				'args' => $args,
				'url'  => $url,
			);

			return array(
				'headers'  => array(),
				'body'     => '',
				'response' => array(
					'code'    => 200,
					'message' => 'OK',
				),
				'cookies'  => array(),
			);
		};

		add_filter( 'pre_http_request', $intercept, 10, 3 );
		try {
			woocommerce_pos_uninstall_report();
		} finally {
			remove_filter( 'pre_http_request', $intercept, 10 );
		}

		$this->assertCount( 1, $requests );
		$payload = json_decode( $requests[0]['args']['body'], true );
		$this->assertSame( \WCPOS\WooCommercePOS\VERSION, $payload['properties']['plugin_version'] );
	}

	/**
	 * Default uninstall drops the three sync tables and both legacy tables.
	 */
	public function test_uninstall_default_drops_sync_and_legacy_tables(): void {
		global $wpdb;

		// Arrange: current tables exist; create stand-in legacy tables too.
		$this->assertTrue( Health::is_healthy(), 'Precondition: sync tables installed' );
		$wpdb->query( "CREATE TABLE IF NOT EXISTS {$wpdb->prefix}wcpos_sync_change_log ( id BIGINT )" );
		$wpdb->query( "CREATE TABLE IF NOT EXISTS {$wpdb->prefix}wcpos_sync_order_index ( id BIGINT )" );

		try {
			$this->pin_pro_installed( false );

			// Act.
			$this->run_uninstall( false );

			// Assert.
			$this->assertCount( 3, Health::missing_tables(), 'All three sync tables should be dropped' );
			$this->assertFalse(
				Health::table_exists( $wpdb->prefix . 'wcpos_sync_change_log' ),
				'Legacy change-log table should be dropped'
			);
			$this->assertFalse(
				Health::table_exists( $wpdb->prefix . 'wcpos_sync_order_index' ),
				'Legacy order-index table should be dropped'
			);
		} finally {
			remove_all_filters( 'wcpos_uninstall_pro_installed' );
		}
	}

	/**
	 * Pro's bundled core syncs from the same tables, prints from the same queue
	 * and signs tokens with the same secrets, so a free uninstall keeps all three
	 * while Pro is installed.
	 */
	public function test_uninstall_site_pro_installed_keeps_sync_tables_print_jobs_and_secrets(): void {
		// Arrange.
		$this->assertTrue( Health::is_healthy(), 'Precondition: sync tables installed' );
		update_option( 'woocommerce_pos_secret_key', 'abc123' );
		update_option( 'woocommerce_pos_refresh_secret_key', 'def456' );
		$job_id = wp_insert_post(
			array(
				'post_type'   => 'wcpos_print_job',
				'post_status' => 'publish',
				'post_title'  => 'Job',
			)
		);
		add_post_meta( $job_id, '_wcpos_print_job_state', 'queued' );

		try {
			$this->pin_pro_installed( true );

			// Act.
			woocommerce_pos_uninstall_site( false );
			wp_cache_flush();

			// Assert.
			$this->assertSame( array(), Health::missing_tables(), 'Sync tables stay while Pro is installed' );
			$this->assertNotNull( get_post( $job_id ), 'Queued print jobs stay while Pro is installed' );
			$this->assertSame( 'queued', get_post_meta( $job_id, '_wcpos_print_job_state', true ) );
			$this->assertSame( 'abc123', get_option( 'woocommerce_pos_secret_key' ), 'JWT secret stays while Pro is installed' );
			$this->assertSame( 'def456', get_option( 'woocommerce_pos_refresh_secret_key' ), 'Refresh secret stays while Pro is installed' );
		} finally {
			remove_all_filters( 'wcpos_uninstall_pro_installed' );
		}
	}

	/**
	 * The register (the wcpos_register option) and its sessions are user-authored
	 * configuration: kept by a plain uninstall, removed only by a full wipe.
	 */
	public function test_register_option_and_sessions_survive_default_uninstall_and_go_with_remove_all(): void {
		// Arrange.
		$store = new \WCPOS\WooCommercePOS\Services\Register_Session_Store();
		$register = ( new \WCPOS\WooCommercePOS\Services\Register_Store() )->list( array() )[0];
		$option = \WCPOS\WooCommercePOS\Services\Option_Register_Repository::OPTION;
		try {
			// Act.
			$this->run_uninstall( false );

			// Assert.
			$this->assertSame( $register['id'], get_option( $option )['register']['id'], 'Default uninstall preserves the register.' );
			$this->assertTrue( Health::table_exists( $store->table_name() ), 'Default uninstall preserves bookkeeping.' );
			$this->run_uninstall( true );
			$this->assertFalse( get_option( $option ), 'Full wipe removes the register.' );
			$this->assertFalse( Health::table_exists( $store->table_name() ), 'Full wipe removes bookkeeping.' );
		} finally {
			$store->install();
		}
	}

	/**
	 * The kept sync tables keep their generation id while Pro is installed;
	 * a new epoch would make every till resync from zero anyway.
	 */
	public function test_uninstall_site_pro_installed_keeps_sync_journal_epoch(): void {
		// Arrange.
		update_option( \WCPOS\WooCommercePOS\Sync\Sync_Journal::EPOCH_OPTION, 'epoch-1' );

		try {
			$this->pin_pro_installed( true );

			// Act.
			woocommerce_pos_uninstall_site( false );
			wp_cache_flush();

			// Assert.
			$this->assertSame( 'epoch-1', get_option( \WCPOS\WooCommercePOS\Sync\Sync_Journal::EPOCH_OPTION ) );
		} finally {
			remove_all_filters( 'wcpos_uninstall_pro_installed' );
		}
	}

	/**
	 * The kept journal keeps its prune watermarks while Pro is installed, so a
	 * till reconnecting with an older cursor is still told history was pruned.
	 */
	public function test_uninstall_site_pro_installed_keeps_sync_prune_watermarks(): void {
		// Arrange.
		$option = \WCPOS\WooCommercePOS\Sync\Sync_Journal::prune_watermark_option( 'products' );
		update_option( $option, 17 );

		try {
			$this->pin_pro_installed( true );

			// Act.
			woocommerce_pos_uninstall_site( false );
			wp_cache_flush();

			// Assert.
			$this->assertSame( 17, (int) get_option( $option ) );
		} finally {
			remove_all_filters( 'wcpos_uninstall_pro_installed' );
		}
	}

	/**
	 * Kept print jobs are only submitted from their one-time cron events, so
	 * those stay while Pro is installed; every other plugin hook is cleared.
	 */
	public function test_uninstall_site_pro_installed_keeps_cloud_print_submit_events_only(): void {
		// Arrange.
		foreach ( woocommerce_pos_uninstall_cron_hooks() as $hook ) {
			wp_schedule_single_event( time() + HOUR_IN_SECONDS, $hook, array( 42 ) );
		}

		try {
			$this->pin_pro_installed( true );

			// Act.
			woocommerce_pos_uninstall_site( false );

			// Assert.
			foreach ( woocommerce_pos_uninstall_cron_hooks() as $hook ) {
				if ( 'wcpos_cloud_print_submit' === $hook ) {
					$this->assertNotFalse( wp_next_scheduled( $hook, array( 42 ) ), 'Print submit events stay while Pro is installed' );
				} else {
					$this->assertFalse( wp_next_scheduled( $hook, array( 42 ) ), "Scheduled event for {$hook} should be cleared" );
				}
			}
		} finally {
			wp_unschedule_hook( 'wcpos_cloud_print_submit' );
			remove_all_filters( 'wcpos_uninstall_pro_installed' );
		}
	}

	/**
	 * Default uninstall clears every scheduled event for every plugin hook.
	 */
	public function test_uninstall_default_clears_cron_events(): void {
		// Arrange.
		foreach ( woocommerce_pos_uninstall_cron_hooks() as $hook ) {
			wp_schedule_single_event( time() + HOUR_IN_SECONDS, $hook );
		}

		// Act.
		try {
			$this->pin_pro_installed( false );
			$this->run_uninstall( false );
		} finally {
			remove_all_filters( 'wcpos_uninstall_pro_installed' );
		}

		// Assert.
		foreach ( woocommerce_pos_uninstall_cron_hooks() as $hook ) {
			$this->assertFalse(
				wp_next_scheduled( $hook ),
				"Scheduled event for {$hook} should be cleared"
			);
		}
	}

	/**
	 * Default uninstall deletes operational options and transients but
	 * preserves user-authored configuration — including options that do not
	 * exist yet but match the preserved patterns (drift protection).
	 */
	public function test_uninstall_default_deletes_operational_state_preserves_user_config(): void {
		// Arrange: operational state.
		update_option( 'woocommerce_pos_uuid', 'existing-uuid-value' );
		update_option( 'woocommerce_pos_uuid_home', 'example.com' );
		update_option( 'woocommerce_pos_db_version', '1.10.0' );
		update_option( 'wcpos_sync_schema_version', '3' );
		update_option( 'woocommerce_pos_secret_key', 'abc123' );
		update_option( 'woocommerce_pos_refresh_secret_key', 'def456' );
		update_option( 'woocommerce_pos_sync_journal_epoch', 'epoch-1' );
		update_option( 'wcpos_change_log_prune_watermark_products', 17 );
		set_transient( 'wcpos_landing_profile', array( 'foo' => 'bar' ), HOUR_IN_SECONDS );
		set_transient( 'wcpos_tax_id_order_scan', array( 'eu_vat' => '_billing_eu_vat_number' ) );

		// Arrange: user-authored configuration, including a future settings
		// section that does not exist in today's code.
		update_option( 'woocommerce_pos_settings_general', array( 'pos_only_products' => true ) );
		update_option( 'woocommerce_pos_settings_some_future_section', array( 'x' => 1 ) );
		update_option( 'wcpos_active_template_receipt', 42 );
		update_option( 'wcpos_receipt_sequence_counter', 1234 );

		// Act.
		try {
			$this->pin_pro_installed( false );
			$this->run_uninstall( false );
		} finally {
			remove_all_filters( 'wcpos_uninstall_pro_installed' );
		}

		// Assert: operational state gone.
		$this->assertFalse( get_option( 'woocommerce_pos_uuid' ), 'site UUID should be deleted' );
		$this->assertFalse( get_option( 'woocommerce_pos_uuid_home' ), 'site UUID home should be deleted' );
		$this->assertFalse( get_option( 'woocommerce_pos_db_version' ), 'db_version should be deleted' );
		$this->assertFalse( get_option( 'wcpos_sync_schema_version' ), 'sync schema latch should be deleted' );
		$this->assertFalse( get_option( 'woocommerce_pos_secret_key' ), 'JWT secret should be deleted' );
		$this->assertFalse( get_option( 'woocommerce_pos_refresh_secret_key' ), 'Refresh secret should be deleted' );
		$this->assertFalse( get_option( 'woocommerce_pos_sync_journal_epoch' ), 'Sync journal epoch should be deleted' );
		$this->assertFalse( get_option( 'wcpos_change_log_prune_watermark_products' ), 'Sync prune watermarks should be deleted' );
		$this->assertFalse( get_transient( 'wcpos_landing_profile' ), 'wcpos transients should be deleted' );
		$this->assertFalse( get_transient( 'wcpos_tax_id_order_scan' ), 'The tax ID order scan should be deleted' );

		// Assert: user-authored configuration preserved.
		$this->assertNotFalse( get_option( 'woocommerce_pos_settings_general' ), 'settings should be preserved by default' );
		$this->assertNotFalse( get_option( 'woocommerce_pos_settings_some_future_section' ), 'future settings sections must be preserved by pattern, not by list' );
		$this->assertEquals( 42, get_option( 'wcpos_active_template_receipt' ), 'active template choice should be preserved by default' );
		$this->assertFalse( get_option( 'wcpos_receipt_sequence_counter' ), 'retired receipt sequence should be deleted' );
	}

	/**
	 * WooCommerce core's POS settings are not owned by WCPOS, even on full wipe.
	 */
	public function test_uninstall_never_deletes_woocommerce_core_pos_options(): void {
		$options = array(
			'woocommerce_pos_store_name',
			'woocommerce_pos_store_phone',
			'woocommerce_pos_store_email',
			'woocommerce_pos_refund_returns_policy',
		);
		foreach ( $options as $option ) {
			update_option( $option, 'WooCommerce-owned value' );
		}

		$this->run_uninstall( true );

		foreach ( $options as $option ) {
			$this->assertSame( 'WooCommerce-owned value', get_option( $option ), "{$option} must never be deleted by WCPOS" );
		}
	}

	/**
	 * WCPOS Pro's options and transients survive BOTH default and full-wipe
	 * uninstalls of the free plugin — they belong to a different plugin.
	 */
	public function test_uninstall_never_deletes_pro_plugin_data(): void {
		// Arrange.
		update_option( 'woocommerce_pos_pro_settings_license', array( 'key' => 'secret' ) );
		update_option( 'woocommerce_pos_pro_db_version', '1.8.11' );
		update_option( 'wcpos_stores_migrated', 'yes' );
		set_transient( 'woocommerce_pos_pro_license_status', 'active', HOUR_IN_SECONDS );
		set_transient( 'wcpos_i18n_woocommerce-pos-pro_de_DE', '1.8.7', HOUR_IN_SECONDS );

		// Act: the stronger of the two paths.
		$this->run_uninstall( true );

		// Assert.
		$this->assertNotFalse( get_option( 'woocommerce_pos_pro_settings_license' ), 'Pro license must never be deleted by the free plugin' );
		$this->assertNotFalse( get_option( 'woocommerce_pos_pro_db_version' ), 'Pro db_version must never be deleted' );
		$this->assertNotFalse( get_option( 'wcpos_stores_migrated' ), 'Pro migration latch must never be deleted' );
		$this->assertNotFalse( get_transient( 'woocommerce_pos_pro_license_status' ), 'Pro transients must never be deleted' );
		$this->assertNotFalse( get_transient( 'wcpos_i18n_woocommerce-pos-pro_de_DE' ), 'Pro i18n transients must never be deleted' );
		$this->assertNotFalse( get_option( '_transient_timeout_wcpos_i18n_woocommerce-pos-pro_de_DE' ), 'Pro i18n transient timeouts must never be deleted' );
	}

	/**
	 * Free database logs are operational data, while extension and active-Pro
	 * rows sharing the logging surface belong to other plugins.
	 */
	public function test_uninstall_database_logs_respects_source_ownership(): void {
		global $wpdb;

		$table      = $this->ensure_log_table_exists();
		$insert_log = function ( string $source ) use ( $wpdb, $table ): void {
			$wpdb->insert(
				$table,
				array(
					'timestamp' => current_time( 'mysql', true ),
					'level'     => 200,
					'message'   => 'fixture',
					'source'    => $source,
					'context'   => '{}',
				)
			);
		};

		try {
			$wpdb->query( "DELETE FROM {$table} WHERE source IN ('woocommerce-pos', 'woocommerce-pos-extension')" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Test-owned WooCommerce log table name.
			$this->pin_pro_installed( false );
			$insert_log( 'woocommerce-pos' );
			$insert_log( 'woocommerce-pos-extension' );

			$this->run_uninstall( false );

			$this->assertSame( '0', $wpdb->get_var( "SELECT COUNT(*) FROM {$table} WHERE source = 'woocommerce-pos'" ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Test-owned WooCommerce log table name.
			$this->assertSame( '1', $wpdb->get_var( "SELECT COUNT(*) FROM {$table} WHERE source = 'woocommerce-pos-extension'" ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Test-owned WooCommerce log table name.

			$insert_log( 'woocommerce-pos' );
			$this->pin_pro_installed( true );
			$this->run_uninstall( false );

			$this->assertSame( '1', $wpdb->get_var( "SELECT COUNT(*) FROM {$table} WHERE source = 'woocommerce-pos'" ), 'Installed Pro shares the core log source' ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Test-owned WooCommerce log table name.
		} finally {
			$wpdb->query( "DELETE FROM {$table} WHERE source IN ('woocommerce-pos', 'woocommerce-pos-extension')" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Test-owned WooCommerce log table name.
			remove_all_filters( 'wcpos_uninstall_pro_installed' );
		}
	}

	/**
	 * File cleanup deletes only an unshared, date-anchored free log source.
	 */
	public function test_uninstall_file_logs_respects_source_ownership(): void {
		$log_dir       = trailingslashit( wp_upload_dir()['basedir'] ) . 'wc-logs/';
		$free_log      = $log_dir . 'woocommerce-pos-2026-08-14-fixture.log';
		$extension_log = $log_dir . 'woocommerce-pos-extension-2026-08-14-fixture.log';
		wp_mkdir_p( $log_dir );

		try {
			$this->pin_pro_installed( false );
			file_put_contents( $free_log, 'free' );
			file_put_contents( $extension_log, 'extension' );

			$this->run_uninstall( false );

			$this->assertFileDoesNotExist( $free_log );
			$this->assertFileExists( $extension_log );

			file_put_contents( $free_log, 'shared with Pro' );
			$this->pin_pro_installed( true );
			$this->run_uninstall( false );

			$this->assertFileExists( $free_log, 'Installed Pro shares the core file-log source' );
		} finally {
			foreach ( array( $free_log, $extension_log ) as $file ) {
				if ( file_exists( $file ) ) {
					unlink( $file );
				}
			}
			remove_all_filters( 'wcpos_uninstall_pro_installed' );
		}
	}

	/**
	 * Primary-language cleanup deletes only free-plugin locale files.
	 */
	public function test_uninstall_primary_translations_preserve_other_plugins(): void {
		$language_dir   = trailingslashit( WP_LANG_DIR ) . 'plugins/';
		$free_file      = $language_dir . 'woocommerce-pos-zz_ZZ.l10n.php';
		$pro_file       = $language_dir . 'woocommerce-pos-pro-zz_ZZ.l10n.php';
		$extension_file = $language_dir . 'woocommerce-pos-extension-zz_ZZ.l10n.php';
		wp_mkdir_p( $language_dir );

		try {
			$this->pin_pro_installed( false );
			file_put_contents( $free_file, '<?php return array();' );
			file_put_contents( $pro_file, '<?php return array();' );
			file_put_contents( $extension_file, '<?php return array();' );

			$this->run_uninstall( false );

			$this->assertFileDoesNotExist( $free_file );
			$this->assertFileExists( $pro_file );
			$this->assertFileExists( $extension_file );
		} finally {
			foreach ( array( $free_file, $pro_file, $extension_file ) as $file ) {
				if ( file_exists( $file ) ) {
					unlink( $file );
				}
			}
			remove_all_filters( 'wcpos_uninstall_pro_installed' );
		}
	}

	/**
	 * Translations share the `woocommerce-pos` text domain with Pro's bundled
	 * core, so both the primary and fallback language locations survive a free
	 * uninstall while Pro remains installed.
	 */
	public function test_uninstall_translations_preserved_when_pro_installed(): void {
		$primary_file  = trailingslashit( WP_LANG_DIR ) . 'plugins/woocommerce-pos-zz_ZZ.l10n.php';
		$fallback_dir  = trailingslashit( wp_upload_dir()['basedir'] ) . 'wcpos-languages/';
		$fallback_file = $fallback_dir . 'woocommerce-pos-zz_ZZ.l10n.php';
		wp_mkdir_p( \dirname( $primary_file ) );
		wp_mkdir_p( $fallback_dir );

		try {
			$this->pin_pro_installed( true );
			file_put_contents( $primary_file, '<?php return array();' );
			file_put_contents( $fallback_file, '<?php return array();' );
			set_transient( 'wcpos_i18n_woocommerce-pos_zz_ZZ', '2026.7.8', WEEK_IN_SECONDS );
			set_transient( 'wcpos_i18n_woocommerce-pos-pro_zz_ZZ', '2026.8.0', WEEK_IN_SECONDS );

			$this->run_uninstall( false );

			$this->assertFileExists( $primary_file, 'Installed Pro shares the primary translation files' );
			$this->assertFileExists( $fallback_file, 'Installed Pro shares the fallback language directory' );
			$this->assertSame( '2026.7.8', get_transient( 'wcpos_i18n_woocommerce-pos_zz_ZZ' ), 'Kept files keep their version cache so Pro does not re-download' );
			$this->assertSame( '2026.8.0', get_transient( 'wcpos_i18n_woocommerce-pos-pro_zz_ZZ' ) );

			$this->pin_pro_installed( false );
			$this->run_uninstall( false );

			$this->assertFileDoesNotExist( $primary_file );
			$this->assertDirectoryDoesNotExist( $fallback_dir );
			$this->assertFalse( get_transient( 'wcpos_i18n_woocommerce-pos_zz_ZZ' ) );
			$this->assertSame( '2026.8.0', get_transient( 'wcpos_i18n_woocommerce-pos-pro_zz_ZZ' ), 'Pro transients are never ours to delete' );
		} finally {
			delete_transient( 'wcpos_i18n_woocommerce-pos_zz_ZZ' );
			delete_transient( 'wcpos_i18n_woocommerce-pos-pro_zz_ZZ' );
			foreach ( array( $primary_file, $fallback_file ) as $file ) {
				if ( file_exists( $file ) ) {
					unlink( $file );
				}
			}
			if ( is_dir( $fallback_dir ) ) {
				rmdir( $fallback_dir );
			}
			remove_all_filters( 'wcpos_uninstall_pro_installed' );
		}
	}

	/**
	 * Installed receipt fonts are removed on uninstall unless Pro is installed,
	 * whose bundled core shares the directory. The pending background install
	 * is cancelled either way: an inactive Pro would leave it without a callback
	 * and an active one re-queues on demand.
	 */
	public function test_uninstall_font_packs_removed_unless_pro_installed(): void {
		$uploads = get_temp_dir() . 'wcpos-uninstall-' . wp_generate_uuid4();
		$filter  = static function ( array $dirs ) use ( $uploads ): array {
			$dirs['basedir'] = $uploads;
			return $dirs;
		};
		add_filter( 'upload_dir', $filter );
		$fonts = $uploads . '/wcpos-fonts/';
		wp_mkdir_p( $fonts );
		file_put_contents( $fonts . 'DejaVuSans.ttf', 'ttf' );
		try {
			$this->pin_pro_installed( true );
			Font_Pack_Loader::schedule();
			$this->run_uninstall( false );

			$this->assertFileExists( $fonts . 'DejaVuSans.ttf', 'Installed Pro shares the font directory' );
			$this->assertFalse( as_next_scheduled_action( Font_Pack_Loader::ACTION ), 'The queued install is cancelled even with Pro installed' );

			$this->pin_pro_installed( false );
			Font_Pack_Loader::schedule();
			$this->run_uninstall( false );

			$this->assertDirectoryDoesNotExist( $fonts );
			$this->assertFalse( as_next_scheduled_action( Font_Pack_Loader::ACTION ) );
		} finally {
			remove_filter( 'upload_dir', $filter );
			as_unschedule_all_actions( Font_Pack_Loader::ACTION );
			remove_all_filters( 'wcpos_uninstall_pro_installed' );
			if ( is_dir( $uploads ) ) {
				$items = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $uploads, \FilesystemIterator::SKIP_DOTS ), \RecursiveIteratorIterator::CHILD_FIRST );
				foreach ( $items as $item ) {
					$item->isDir() ? rmdir( $item->getPathname() ) : unlink( $item->getPathname() );
				}
				rmdir( $uploads );
			}
		}
	}

	/**
	 * Default uninstall deletes print-job posts (and meta) but preserves
	 * user-authored receipt templates.
	 */
	public function test_uninstall_default_deletes_print_jobs_preserves_templates(): void {
		// Arrange.
		$job_id = wp_insert_post(
			array(
				'post_type'   => 'wcpos_print_job',
				'post_status' => 'publish',
				'post_title'  => 'Job',
			)
		);
		add_post_meta( $job_id, '_wcpos_print_job_state', 'queued' );

		$template_id = wp_insert_post(
			array(
				'post_type'   => 'wcpos_template',
				'post_status' => 'publish',
				'post_title'  => 'My custom receipt',
			)
		);

		// Act.
		try {
			$this->pin_pro_installed( false );
			$this->run_uninstall( false );
		} finally {
			remove_all_filters( 'wcpos_uninstall_pro_installed' );
		}

		// Assert.
		$this->assertNull( get_post( $job_id ), 'Print-job posts should be deleted' );
		$this->assertEmpty( get_post_meta( $job_id ), 'Print-job post meta should be deleted' );
		$this->assertNotNull( get_post( $template_id ), 'Receipt templates should be preserved by default' );
	}

	/**
	 * Uninstall deletes POS token/access user meta network-wide, covering
	 * every known key by prefix.
	 */
	public function test_uninstall_deletes_pos_user_meta(): void {
		// Arrange.
		$user_id                 = $this->factory()->user->create();
		$this->committed_user_id = $user_id;
		add_user_meta( $user_id, '_woocommerce_pos_refresh_tokens', array( 'token' ) );
		add_user_meta( $user_id, '_woocommerce_pos_last_access', '2026-08-14' );
		add_user_meta( $user_id, '_woocommerce_pos_uuid', 'abc-123' );
		add_user_meta( $user_id, '_wcpos_logs_last_viewed', '2026-08-14' );
		add_user_meta( $user_id, '_wcpos_consent_callout_hidden_until', '2026-09-01' );
		add_user_meta( $user_id, '_wcpos_tax_ids', array( 1 ) );
		add_user_meta( $user_id, 'wcpos_last_store_id', 123 );

		// Act.
		try {
			$this->pin_pro_installed( false );
			$this->run_uninstall( false );
		} finally {
			remove_all_filters( 'wcpos_uninstall_pro_installed' );
		}

		// Assert.
		foreach ( array( '_woocommerce_pos_refresh_tokens', '_woocommerce_pos_last_access', '_woocommerce_pos_uuid', '_wcpos_logs_last_viewed', '_wcpos_consent_callout_hidden_until', '_wcpos_tax_ids', 'wcpos_last_store_id' ) as $key ) {
			$this->assertEmpty( get_user_meta( $user_id, $key, true ), "{$key} should be deleted" );
		}
	}

	/**
	 * A remove-all uninstall additionally deletes settings, template
	 * configuration, template posts with their revisions and term
	 * relationships, and the template taxonomies.
	 */
	public function test_uninstall_remove_all_deletes_settings_templates_revisions_and_terms(): void {
		global $wpdb;

		// Arrange.
		update_option( 'woocommerce_pos_settings_general', array( 'pos_only_products' => true ) );
		update_option( 'wcpos_active_template_receipt', 42 );
		$template_id = wp_insert_post(
			array(
				'post_type'   => 'wcpos_template',
				'post_status' => 'publish',
				'post_title'  => 'My custom receipt',
			)
		);
		$revision_id = wp_insert_post(
			array(
				'post_type'   => 'revision',
				'post_status' => 'inherit',
				'post_parent' => $template_id,
				'post_title'  => 'My custom receipt (revision)',
			)
		);
		register_taxonomy( 'wcpos_template_type', 'wcpos_template' );
		$term    = wp_insert_term( 'receipt', 'wcpos_template_type' );
		$term_id = is_wp_error( $term ) ? (int) $term->get_error_data( 'term_exists' ) : (int) $term['term_id'];
		$this->assertGreaterThan( 0, $term_id, 'Precondition: template-type term available' );
		wp_set_object_terms( $template_id, array( $term_id ), 'wcpos_template_type' );

		// Act.
		$this->run_uninstall( true );

		// Assert.
		$this->assertFalse( get_option( 'woocommerce_pos_settings_general' ), 'settings should be deleted on full wipe' );
		$this->assertFalse( get_option( 'wcpos_active_template_receipt' ), 'template config should be deleted on full wipe' );
		$this->assertNull( get_post( $template_id ), 'template posts should be deleted on full wipe' );
		$this->assertNull( get_post( $revision_id ), 'template revisions should be deleted on full wipe' );
		$this->assertSame(
			'0',
			$wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->term_relationships} WHERE object_id = %d", $template_id ) ),
			'term relationships for deleted templates must not be orphaned'
		);
		$this->assertSame(
			'0',
			$wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->term_taxonomy} WHERE taxonomy = 'wcpos_template_type'" ),
			'template taxonomy terms should be deleted on full wipe'
		);
	}

	/**
	 * The cashier role survives a default uninstall (removing it would strand
	 * assigned users) and is removed, along with POS caps, on a full wipe.
	 */
	public function test_uninstall_role_handling(): void {
		// Arrange: activation created role + caps.
		$this->assertNotNull( get_role( 'cashier' ), 'Precondition: cashier role exists' );

		// Act + Assert: default keeps the role.
		$this->run_uninstall( false );
		$this->assertNotNull( get_role( 'cashier' ), 'Default uninstall must keep the cashier role' );

		// Act + Assert: full wipe removes role and POS caps everywhere.
		$this->run_uninstall( true );
		$this->assertNull( get_role( 'cashier' ), 'Full wipe should remove the cashier role' );
		$admin = get_role( 'administrator' );
		foreach ( array_keys( (array) $admin->capabilities ) as $cap ) {
			$this->assertStringNotContainsString( 'woocommerce_pos', $cap, 'Full wipe should strip POS caps from all roles' );
		}
	}

	/**
	 * The remove-all switch reads the wcpos_remove_all_data option and
	 * rejects boolean-ish "off" strings.
	 */
	public function test_remove_all_data_option_enables_full_wipe(): void {
		$this->assertFalse( woocommerce_pos_uninstall_remove_all_data(), 'Full wipe should be off by default' );

		update_option( 'wcpos_remove_all_data', 'yes' );
		$this->assertTrue( woocommerce_pos_uninstall_remove_all_data(), 'wcpos_remove_all_data=yes should enable full wipe' );

		update_option( 'wcpos_remove_all_data', 'no' );
		$this->assertFalse( woocommerce_pos_uninstall_remove_all_data(), 'wcpos_remove_all_data=no must NOT enable full wipe' );
	}
	/** Fiscal history and counters survive unless a full wipe is requested. */
	public function test_fiscal_records_survive_default_uninstall_and_drop_with_remove_all(): void {
		$store = new \WCPOS\WooCommercePOS\Services\Fiscal_Record_Store();
		$store->install();
		update_option( 'wcpos_fiscal_sequence_refund', 17, false );
		try {
			$this->assertTrue( Health::table_exists( $store->table_name() ) );
			$this->run_uninstall( false );
			$this->assertTrue( Health::table_exists( $store->table_name() ) );
			$this->assertSame( 17, (int) get_option( 'wcpos_fiscal_sequence_refund' ) );
			$this->run_uninstall( true );
			$this->assertFalse( Health::table_exists( $store->table_name() ) );
			$this->assertFalse( get_option( 'wcpos_fiscal_sequence_refund' ) );
		} finally {
			$store->install();
		}
	}
	/** Closure documents (on session rows) survive ordinary uninstall and disappear only behind the gate. */
	public function test_closures_survive_default_uninstall_and_drop_with_remove_all(): void {
		$store = new \WCPOS\WooCommercePOS\Services\Register_Session_Store();
		$store->install();
		try {
			$this->run_uninstall( false );
			$this->assertTrue( Health::table_exists( $store->table_name() ) );
			$this->run_uninstall( true );
			$this->assertFalse( Health::table_exists( $store->table_name() ) );
		} finally {
			$store->install();
		}
	}
}
