<?php
/**
 * Self-test for the PHP settings restore registered as a PHPUnit extension.
 *
 * @package WCPOS\WooCommercePOS\Tests
 */

namespace WCPOS\WooCommercePOS\Tests;

use PHPUnit\Framework\TestCase;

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
