<?php
/**
 * Test Logs Controller.
 *
 * @package WCPOS\WooCommercePOS\Tests\API
 */

namespace WCPOS\WooCommercePOS\Tests\API;

use WCPOS\WooCommercePOS\API\V1\Logs;

/**
 * Logs Controller test case.
 */
class Test_Logs_Controller extends WCPOS_REST_Unit_Test_Case {

	/**
	 * Set up test fixtures.
	 */
	public function setUp(): void {
		parent::setUp();
		$this->endpoint = new Logs();
		$this->clean_log_files();
	}

	/**
	 * Tear down test fixtures.
	 */
	public function tearDown(): void {
		global $wpdb;
		unset( $_SERVER['HTTP_AUTHORIZATION'] );
		$wpdb->query( "DELETE FROM {$wpdb->prefix}woocommerce_log WHERE source = 'woocommerce-pos'" );
		delete_user_meta( get_current_user_id(), '_wcpos_logs_last_viewed' );
		$this->clean_log_files();
		parent::tearDown();
	}

	/**
	 * Create a test log file in the WC logs directory.
	 *
	 * @param string $content Log file content.
	 *
	 * @return string File path.
	 */
	private function create_test_log_file( string $content ): string {
		$log_dir = trailingslashit( wp_upload_dir()['basedir'] ) . 'wc-logs/';
		if ( ! is_dir( $log_dir ) ) {
			mkdir( $log_dir, 0755, true );
		}
		$file = $log_dir . 'woocommerce-pos-2026-02-11-test.log';
		file_put_contents( $file, $content );

		return $file;
	}

	/**
	 * Remove test log files.
	 */
	private function clean_log_files(): void {
		$log_dir = trailingslashit( wp_upload_dir()['basedir'] ) . 'wc-logs/';
		$files   = glob( $log_dir . 'woocommerce-pos-*.log' );
		if ( $files ) {
			array_map( 'unlink', $files );
		}
	}

	/**
	 * Test that the routes are registered.
	 */
	public function test_register_routes(): void {
		$routes = $this->server->get_routes();
		$this->assertArrayHasKey( '/wcpos/v1/logs', $routes );
		$this->assertArrayHasKey( '/wcpos/v1/logs/mark-read', $routes );
	}

	/**
	 * Test the namespace property.
	 */
	public function test_namespace_property(): void {
		$namespace = $this->get_reflected_property_value( 'namespace' );
		$this->assertEquals( 'wcpos/v1', $namespace );
	}

	/**
	 * Test the rest_base property.
	 */
	public function test_rest_base_property(): void {
		$rest_base = $this->get_reflected_property_value( 'rest_base' );
		$this->assertEquals( 'logs', $rest_base );
	}

	/**
	 * Test GET logs requires auth.
	 */
	public function test_get_logs_requires_auth(): void {
		wp_set_current_user( 0 );

		$request  = $this->wp_rest_get_request( '/wcpos/v1/logs' );
		$response = $this->server->dispatch( $request );

		$this->assertEquals( 401, $response->get_status() );
	}

	/** The WP Admin Logs screen keeps its cookie-authenticated access. */
	public function test_get_logs_cookie_request_without_health_capability_still_allowed(): void {
		unset( $_SERVER['HTTP_AUTHORIZATION'] );
		$role = get_role( 'administrator' );
		$role->remove_cap( 'view_woocommerce_pos_health' );
		try {
			wp_get_current_user()->get_role_caps();
			$this->assertSame( false, current_user_can( 'view_woocommerce_pos_health' ) );

			$response = $this->server->dispatch( $this->wp_rest_get_request( '/wcpos/v2/logs' ) );

			$this->assertSame( 200, $response->get_status() );
		} finally {
			$role->add_cap( 'view_woocommerce_pos_health' );
			wp_get_current_user()->get_role_caps();
		}
	}

	/** Managing the POS is not enough to read logs from the POS app. */
	public function test_get_logs_token_request_without_health_capability_returns_forbidden(): void {
		$user_id = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$user    = get_user_by( 'id', $user_id );
		$user->add_cap( 'access_woocommerce_pos' );
		$user->add_cap( 'manage_woocommerce_pos' );
		wp_set_current_user( $user_id );
		$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer aaa.bbb.ccc';

		$response = $this->server->dispatch( $this->wp_rest_get_request( '/wcpos/v2/logs' ) );

		$this->assertSame( 403, $response->get_status() );
		$this->assertSame( 'rest_forbidden', $response->get_data()['code'] );
	}

	/** The POS app can read logs with management and health permissions. */
	public function test_get_logs_token_request_with_health_capability_allowed(): void {
		$user_id = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$user    = get_user_by( 'id', $user_id );
		$user->add_cap( 'access_woocommerce_pos' );
		$user->add_cap( 'manage_woocommerce_pos' );
		$user->add_cap( 'view_woocommerce_pos_health' );
		wp_set_current_user( $user_id );
		$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer aaa.bbb.ccc';

		$response = $this->server->dispatch( $this->wp_rest_get_request( '/wcpos/v2/logs' ) );

		$this->assertSame( 200, $response->get_status() );
	}

	/** A token that reaches the store only through Apache CGI's redirect header still counts as a POS app request. */
	public function test_get_logs_token_in_redirect_header_without_health_capability_returns_forbidden(): void {
		$user_id = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$user    = get_user_by( 'id', $user_id );
		$user->add_cap( 'access_woocommerce_pos' );
		$user->add_cap( 'manage_woocommerce_pos' );
		wp_set_current_user( $user_id );

		$had_redirect      = array_key_exists( 'REDIRECT_HTTP_AUTHORIZATION', $_SERVER );
		$previous_redirect = $had_redirect ? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] : null;
		unset( $_SERVER['HTTP_AUTHORIZATION'] );
		try {
			$_SERVER['REDIRECT_HTTP_AUTHORIZATION'] = 'Bearer aaa.bbb.ccc';
			$response = $this->server->dispatch( $this->wp_rest_get_request( '/wcpos/v2/logs' ) );

			$this->assertSame( 403, $response->get_status() );
			$this->assertSame( 'rest_forbidden', $response->get_data()['code'] );
		} finally {
			if ( $had_redirect ) {
				$_SERVER['REDIRECT_HTTP_AUTHORIZATION'] = $previous_redirect;
			} else {
				unset( $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] );
			}
		}
	}

	/**
	 * Test POST mark-read requires auth.
	 */
	public function test_mark_read_requires_auth(): void {
		wp_set_current_user( 0 );

		$request  = $this->wp_rest_post_request( '/wcpos/v1/logs/mark-read' );
		$response = $this->server->dispatch( $request );

		$this->assertEquals( 401, $response->get_status() );
	}

	/**
	 * Test GET logs returns 200 with empty entries when no logs exist.
	 */
	public function test_get_logs_returns_empty_when_no_logs(): void {
		$request  = $this->wp_rest_get_request( '/wcpos/v1/logs' );
		$response = $this->server->dispatch( $request );

		$this->assertEquals( 200, $response->get_status() );
		$data = $response->get_data();
		$this->assertArrayHasKey( 'entries', $data );
		$this->assertEmpty( $data['entries'] );
	}

	/**
	 * Test GET logs returns parsed file-based log entries.
	 */
	public function test_get_logs_parses_file_entries(): void {
		$this->create_test_log_file(
			"2026-02-11T10:00:00+00:00 ERROR Test error message\n" .
			"2026-02-11T09:00:00+00:00 WARNING Test warning | Context: some context\n" .
			"2026-02-11T08:00:00+00:00 INFO Test info message\n"
		);

		$request  = $this->wp_rest_get_request( '/wcpos/v1/logs' );
		$response = $this->server->dispatch( $request );

		$this->assertEquals( 200, $response->get_status() );
		$data = $response->get_data();
		$this->assertCount( 3, $data['entries'] );

		// Entries should be in reverse chronological order (newest first).
		$this->assertEquals( 'error', $data['entries'][0]['level'] );
		$this->assertEquals( 'Test error message', $data['entries'][0]['message'] );
		$this->assertEquals( 'warning', $data['entries'][1]['level'] );
		$this->assertEquals( 'Test warning', $data['entries'][1]['message'] );
		$this->assertEquals( 'some context', $data['entries'][1]['context'] );
		$this->assertEquals( 'info', $data['entries'][2]['level'] );
	}

	/**
	 * Test GET logs filters by level.
	 */
	public function test_get_logs_filters_by_level(): void {
		$this->create_test_log_file(
			"2026-02-11T10:00:00+00:00 ERROR Test error\n" .
			"2026-02-11T09:00:00+00:00 WARNING Test warning\n" .
			"2026-02-11T08:00:00+00:00 INFO Test info\n"
		);

		$request = $this->wp_rest_get_request( '/wcpos/v1/logs' );
		$request->set_param( 'level', 'error' );
		$response = $this->server->dispatch( $request );

		$data = $response->get_data();
		$this->assertCount( 1, $data['entries'] );
		$this->assertEquals( 'error', $data['entries'][0]['level'] );
	}

	/**
	 * Test GET logs returns has_fatal_errors flag.
	 */
	public function test_get_logs_returns_has_fatal_errors(): void {
		$request  = $this->wp_rest_get_request( '/wcpos/v1/logs' );
		$response = $this->server->dispatch( $request );

		$data = $response->get_data();
		$this->assertArrayHasKey( 'has_fatal_errors', $data );
		$this->assertIsBool( $data['has_fatal_errors'] );
	}

	/**
	 * Test GET logs supports pagination.
	 */
	public function test_get_logs_supports_pagination(): void {
		$lines = '';
		for ( $i = 0; $i < 30; $i++ ) {
			$lines .= sprintf( "2026-02-11T%02d:00:00+00:00 INFO Message %d\n", $i % 24, $i );
		}
		$this->create_test_log_file( $lines );

		$request = $this->wp_rest_get_request( '/wcpos/v1/logs' );
		$request->set_param( 'per_page', 10 );
		$request->set_param( 'page', 1 );
		$response = $this->server->dispatch( $request );

		$data = $response->get_data();
		$this->assertCount( 10, $data['entries'] );
		$this->assertEquals( '30', $response->get_headers()['X-WP-Total'] );
		$this->assertEquals( '3', $response->get_headers()['X-WP-TotalPages'] );
	}

	/**
	 * Test GET logs reads from database when DB handler is active.
	 */
	public function test_get_logs_reads_from_database(): void {
		if ( ! $this->ensure_log_table_exists() ) {
			$this->markTestSkipped( 'woocommerce_log table does not exist.' );
		}

		$this->insert_db_log_entry( 'error', 'DB error message', 'woocommerce-pos', '2026-02-11 10:00:00' );
		$this->insert_db_log_entry( 'warning', 'DB warning message', 'woocommerce-pos', '2026-02-11 09:00:00' );
		$this->insert_db_log_entry( 'info', 'Other source message', 'other-plugin', '2026-02-11 11:00:00' );

		// Force DB handler detection.
		add_filter(
			'wcpos_log_handler_type',
			function () {
				return 'database';
			}
		);

		$request  = $this->wp_rest_get_request( '/wcpos/v1/logs' );
		$response = $this->server->dispatch( $request );

		$data = $response->get_data();
		$this->assertCount( 2, $data['entries'] );
		$this->assertEquals( 'error', $data['entries'][0]['level'] );
		$this->assertEquals( 'DB error message', $data['entries'][0]['message'] );
		$this->assertEquals( 'warning', $data['entries'][1]['level'] );
		$this->assertEquals( 'DB warning message', $data['entries'][1]['message'] );

		remove_all_filters( 'wcpos_log_handler_type' );
	}

	/**
	 * Test POST mark-read stores timestamp in user meta.
	 */
	public function test_mark_read_stores_timestamp(): void {
		$request  = $this->wp_rest_post_request( '/wcpos/v1/logs/mark-read' );
		$response = $this->server->dispatch( $request );

		$this->assertEquals( 200, $response->get_status() );
		$data = $response->get_data();
		$this->assertTrue( $data['success'] );

		$timestamp = get_user_meta( get_current_user_id(), '_wcpos_logs_last_viewed', true );
		$this->assertNotEmpty( $timestamp );
	}

	/**
	 * Test unread counts returns error and warning counts since last viewed.
	 */
	public function test_get_unread_counts_since_last_viewed(): void {
		$this->create_test_log_file(
			"2026-02-11T10:00:00+00:00 ERROR New error\n" .
			"2026-02-11T09:00:00+00:00 WARNING New warning\n" .
			"2026-02-11T08:00:00+00:00 WARNING Another warning\n" .
			"2026-02-10T08:00:00+00:00 ERROR Old error\n"
		);

		// Set last viewed to between old and new entries.
		update_user_meta(
			get_current_user_id(),
			'_wcpos_logs_last_viewed',
			'2026-02-11T00:00:00+00:00'
		);

		$counts = \WCPOS\WooCommercePOS\API\V1\Logs::get_unread_counts( get_current_user_id() );
		$this->assertEquals( 1, $counts['error'] );
		$this->assertEquals( 2, $counts['warning'] );
	}

	/**
	 * Test unread counts with no last-viewed returns all errors and warnings.
	 */
	public function test_get_unread_counts_no_last_viewed(): void {
		$this->create_test_log_file(
			"2026-02-11T10:00:00+00:00 ERROR An error\n" .
			"2026-02-11T09:00:00+00:00 INFO Just info\n"
		);

		$counts = \WCPOS\WooCommercePOS\API\V1\Logs::get_unread_counts( get_current_user_id() );
		$this->assertEquals( 1, $counts['error'] );
		$this->assertEquals( 0, $counts['warning'] );
	}

	/**
	 * Test that the core source is surfaced with the WCPOS display name, not 'WooCommerce POS'.
	 */
	public function test_available_sources_uses_wcpos_display_name(): void {
		$request  = $this->wp_rest_get_request( '/wcpos/v1/logs' );
		$response = $this->server->dispatch( $request );

		$this->assertSame( 200, $response->get_status() );

		$data = $response->get_data();
		$this->assertIsArray( $data['sources'] );

		$core = null;
		foreach ( $data['sources'] as $src ) {
			if ( 'woocommerce-pos' === $src['source'] ) {
				$core = $src;
				break;
			}
		}

		$this->assertNotNull( $core, 'Core woocommerce-pos source missing from /logs response.' );
		$this->assertSame( 'WCPOS', $core['name'] );
		$this->assertTrue( $core['is_core'] );
		$this->assertFalse( $core['requires_pro'] );
	}

	/**
	 * Insert a log entry into the WC log database table.
	 *
	 * @param string      $level     Log level.
	 * @param string      $message   Log message.
	 * @param string      $source    Log source.
	 * @param string|null $timestamp Optional UTC timestamp in MySQL datetime format.
	 */
	private function insert_db_log_entry( string $level, string $message, string $source, ?string $timestamp = null ): void {
		global $wpdb;

		$wpdb->insert(
			$wpdb->prefix . 'woocommerce_log',
			array(
				'timestamp' => $timestamp ?? current_time( 'mysql', true ),
				'level'     => \WC_Log_Levels::get_level_severity( $level ),
				'message'   => $message,
				'source'    => $source,
			),
			array( '%s', '%d', '%s', '%s' )
		);
	}

	/**
	 * Ensure the woocommerce_log table exists.
	 *
	 * Creates the table if it does not exist in the test environment.
	 *
	 * @return bool True if the table exists or was created.
	 */
	private function ensure_log_table_exists(): bool {
		global $wpdb;

		$table = $wpdb->prefix . 'woocommerce_log';

		$table_exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );
		if ( $table_exists ) {
			return true;
		}

		$charset_collate = $wpdb->get_charset_collate();

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- DDL with safe prefix values.
		$sql = "CREATE TABLE {$table} (
			log_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			timestamp datetime NOT NULL,
			level smallint(4) NOT NULL,
			source varchar(200) NOT NULL,
			message longtext NOT NULL,
			context longtext NULL,
			PRIMARY KEY (log_id),
			KEY level (level),
			KEY source (source(191))
		) {$charset_collate}";
		$wpdb->query( $sql ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- DDL statement.

		return (bool) $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );
	}
}
