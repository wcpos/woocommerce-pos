<?php
/**
 * Self-test for the PHP settings restore registered as a PHPUnit extension.
 *
 * @package WCPOS\WooCommercePOS\Tests
 */

namespace WCPOS\WooCommercePOS\Tests;

use PHPUnit\Framework\Error\Deprecated;
use PHPUnit\Framework\Error\Notice;
use PHPUnit\Framework\TestCase;
use WCPOS\WooCommercePOS\Tests\Helpers\Php_Settings_Restore;

/**
 * A setting one test changes must be back for the next, or a POS REST dispatch
 * (`error_reporting( 0 )`) silences every later warning and notice in the process.
 *
 * @internal
 *
 * @coversNothing
 */
class Test_Php_Settings_Restore extends TestCase {
	/**
	 * Changes every restored setting the way a POS REST dispatch does.
	 *
	 * @return array<string, int|string|false> The values before the change.
	 */
	public function test_a_test_may_change_the_error_and_precision_settings(): array {
		// Arrange.
		$before = $this->settings();

		// Act.
		error_reporting( 0 );
		ini_set( 'display_errors', '0' ); // phpcs:ignore WordPress.PHP.IniSet -- the change under test.
		ini_set( 'precision', '10' ); // phpcs:ignore WordPress.PHP.IniSet -- the change under test.
		ini_set( 'serialize_precision', '10' ); // phpcs:ignore WordPress.PHP.IniSet -- the change under test.

		// Assert.
		$this->assertSame( 0, error_reporting() );
		$this->assertNotSame( $before, $this->settings() );

		return $before;
	}

	/**
	 * The next test starts with the settings the previous one found.
	 *
	 * @depends test_a_test_may_change_the_error_and_precision_settings
	 *
	 * @param array<string, int|string|false> $before Settings before the previous test changed them.
	 */
	public function test_the_next_test_starts_with_the_settings_restored( array $before ): void {
		$this->assertSame( $before, $this->settings() );
	}

	/**
	 * A deprecation raised by a file outside this plugin (WooCommerce, WordPress) does not fail the test.
	 */
	public function test_a_deprecation_raised_outside_the_plugin_does_not_fail_the_test(): void {
		$this->assertTrue( $this->raise_from_outside_the_plugin( E_USER_DEPRECATED ) );
	}

	/**
	 * A notice raised outside this plugin still fails the test: only deprecations are scoped.
	 */
	public function test_a_notice_raised_outside_the_plugin_still_fails_the_test(): void {
		$this->expectException( Notice::class );

		$this->raise_from_outside_the_plugin( E_USER_NOTICE );
	}

	/**
	 * A deprecation raised by this plugin's own code still fails the test.
	 */
	public function test_a_deprecation_raised_by_the_plugin_still_fails_the_test(): void {
		$this->expectException( Deprecated::class );

		trigger_error( 'Raised by plugin code.', E_USER_DEPRECATED ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_trigger_error -- the deprecation under test.
	}

	/**
	 * Only the plugin's own files count as its code; its bundled dependencies do not.
	 */
	public function test_plugin_code_excludes_vendor_and_vendor_prefixed(): void {
		$root = \dirname( __DIR__, 2 );

		$this->assertTrue( Php_Settings_Restore::is_plugin_code( $root . '/includes/Form_Handler.php' ) );
		$this->assertTrue( Php_Settings_Restore::is_plugin_code( __FILE__ ) );
		$this->assertFalse( Php_Settings_Restore::is_plugin_code( $root . '/vendor/autoload.php' ) );
		$this->assertFalse( Php_Settings_Restore::is_plugin_code( $root . '/vendor_prefixed/autoload.php' ) );
		$this->assertFalse( Php_Settings_Restore::is_plugin_code( \dirname( $root ) . '/woocommerce/includes/abstracts/abstract-wc-order.php' ) );
		$this->assertFalse( Php_Settings_Restore::is_plugin_code( $root . '-pro/includes/Init.php' ) );
	}

	/**
	 * Raises an error from a file outside the plugin directory.
	 *
	 * @param int $level The E_USER_* level to raise.
	 *
	 * @return bool True once the raising file returned.
	 */
	private function raise_from_outside_the_plugin( int $level ): bool {
		$file = tempnam( sys_get_temp_dir(), 'wcpos-raise-' );
		file_put_contents( $file, '<?php trigger_error( "Raised outside the plugin.", ' . $level . ' ); return true;' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- a throwaway fixture file.
		try {
			return include $file;
		} finally {
			unlink( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- removes the fixture file.
		}
	}

	/**
	 * The four settings the extension restores.
	 *
	 * @return array<string, int|string|false>
	 */
	private function settings(): array {
		return array(
			'error_reporting'     => error_reporting(),
			'display_errors'      => ini_get( 'display_errors' ),
			'precision'           => ini_get( 'precision' ),
			'serialize_precision' => ini_get( 'serialize_precision' ),
		);
	}
}
