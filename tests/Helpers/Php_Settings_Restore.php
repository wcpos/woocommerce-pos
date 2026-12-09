<?php
/**
 * PHPUnit extension that puts the process-wide PHP error and precision settings back at every test boundary.
 *
 * @package WCPOS\WooCommercePOS\Tests\Helpers
 */

namespace WCPOS\WooCommercePOS\Tests\Helpers;

use PHPUnit\Runner\AfterTestHook;
use PHPUnit\Runner\BeforeTestHook;
use PHPUnit\Util\ErrorHandler;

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
 *
 * Around each test it also stands in front of PHPUnit's error handler (PHPUnit registers its
 * own only when no other handler is set), so a deprecation fails the test only when this
 * plugin's code raised it. WooCommerce and WordPress raise PHP deprecations on new PHP
 * versions that are theirs to fix; every notice, warning and error still fails the test.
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
	 * PHPUnit's handler, with the convert*ToExceptions="true" both phpunit configs set.
	 *
	 * @var ErrorHandler
	 */
	private $phpunit_errors;

	/**
	 * Captures the settings the bootstrap left.
	 */
	public function __construct() {
		$this->error_reporting = error_reporting();
		foreach ( self::INI_KEYS as $key ) {
			$this->ini[ $key ] = ini_get( $key );
		}
		$this->phpunit_errors = new ErrorHandler( true, true, true, true );
	}

	/**
	 * Whether a file is this plugin's own code: inside the plugin, outside vendor/ and vendor_prefixed/.
	 *
	 * @param string $file Path of the file that raised the error.
	 */
	public static function is_plugin_code( string $file ): bool {
		$root = \dirname( __DIR__, 2 ) . '/';

		return 0 === strpos( $file, $root )
			&& 0 !== strpos( $file, $root . 'vendor/' )
			&& 0 !== strpos( $file, $root . 'vendor_prefixed/' );
	}

	/**
	 * Skips a deprecation another package raised; hands everything else to PHPUnit.
	 *
	 * @param int    $level   Error level.
	 * @param string $message Error message.
	 * @param string $file    File that raised it.
	 * @param int    $line    Line that raised it.
	 */
	public function handle_error( int $level, string $message, string $file, int $line ): bool {
		if ( ( E_DEPRECATED === $level || E_USER_DEPRECATED === $level ) && ! self::is_plugin_code( $file ) ) {
			return true;
		}

		return ( $this->phpunit_errors )( $level, $message, $file, $line );
	}

	/**
	 * Called by PHPUnit before each test.
	 *
	 * @param string $test Test name.
	 */
	public function executeBeforeTest( string $test ): void {
		$this->restore();
		set_error_handler( array( $this, 'handle_error' ) );
	}

	/**
	 * Called by PHPUnit after each test.
	 *
	 * @param string $test Test name.
	 * @param float  $time Test duration.
	 */
	public function executeAfterTest( string $test, float $time ): void {
		restore_error_handler();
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
