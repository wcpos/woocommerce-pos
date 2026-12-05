<?php
/**
 * PHPUnit extension that puts the process-wide PHP error and precision settings back at every test boundary.
 *
 * @package WCPOS\WooCommercePOS\Tests\Helpers
 */

namespace WCPOS\WooCommercePOS\Tests\Helpers;

use PHPUnit\Runner\AfterTestHook;
use PHPUnit\Runner\BeforeTestHook;

/**
 * Restores `error_reporting`, `display_errors`, `precision` and `serialize_precision`.
 *
 * `API::rest_dispatch_request()` sets all four for a POS REST request, which in production
 * ends with the request. PHPUnit runs every test in one process, so after the first test
 * that dispatches a WCPOS route, `error_reporting` stays 0: PHPUnit's error handler skips
 * every warning, notice and deprecation, and later tests pass that should fail.
 *
 * The values are captured once, when PHPUnit builds its extensions (after the bootstrap),
 * and put back before and after every test. Restoring before a test as well covers a
 * `setUpBeforeClass()` that dispatches; a per-test capture would adopt such a leak as the
 * new baseline. Registered in `.phpunit.xml.dist` and `.phpunit.multisite.xml.dist`, so it
 * runs for every test class whichever base class it extends.
 */
final class Php_Settings_Restore implements BeforeTestHook, AfterTestHook {
	/**
	 * The ini settings restored, besides `error_reporting`.
	 */
	private const INI_KEYS = array( 'display_errors', 'precision', 'serialize_precision' );

	/**
	 * `error_reporting` level after the bootstrap.
	 *
	 * @var int
	 */
	private $error_reporting;

	/**
	 * Ini values after the bootstrap, keyed by setting name.
	 *
	 * @var array<string, string|false>
	 */
	private $ini = array();

	/**
	 * Captures the settings the bootstrap left.
	 */
	public function __construct() {
		$this->error_reporting = error_reporting();
		foreach ( self::INI_KEYS as $key ) {
			$this->ini[ $key ] = ini_get( $key );
		}
	}

	/**
	 * Called by PHPUnit before each test.
	 *
	 * @param string $test Test name.
	 */
	public function executeBeforeTest( string $test ): void {
		$this->restore();
	}

	/**
	 * Called by PHPUnit after each test.
	 *
	 * @param string $test Test name.
	 * @param float  $time Test duration.
	 */
	public function executeAfterTest( string $test, float $time ): void {
		$this->restore();
	}

	/**
	 * Puts every captured setting back.
	 */
	private function restore(): void {
		error_reporting( $this->error_reporting );
		foreach ( $this->ini as $key => $value ) {
			if ( false !== $value ) {
				ini_set( $key, $value ); // phpcs:ignore WordPress.PHP.IniSet -- test harness restores the bootstrap's own values.
			}
		}
	}
}
