<?php
/**
 * Tests for the shared plugin bootstrap.
 *
 * @package WCPOS\WooCommercePOS\Tests
 */

namespace WCPOS\WooCommercePOS\Tests;

use ReflectionMethod;
use WCPOS\WooCommercePOS\Bootstrap;
use WP_UnitTestCase;

/**
 * Test what Bootstrap::boot() set up when the plugin loaded, and its .env parser.
 */
class Test_Bootstrap extends WP_UnitTestCase {
	/**
	 * Variable names the env tests write, unset again in tearDown.
	 */
	private const ENV_NAMES = array( 'WCPOS_TEST_ENV_NEW', 'WCPOS_TEST_ENV_EXISTING', 'WCPOS_TEST_ENV_IN_ENV', 'WCPOS_TEST_ENV_COMMENTED', 'WCPOS_TEST_ENV_BARE' );

	/**
	 * Temporary .env file, or null.
	 *
	 * @var string|null
	 */
	private $env_file;

	/**
	 * Remove the temporary file and every variable the test set.
	 */
	public function tearDown(): void {
		if ( null !== $this->env_file && file_exists( $this->env_file ) ) {
			unlink( $this->env_file );
		}
		foreach ( self::ENV_NAMES as $name ) {
			putenv( $name );
			unset( $_ENV[ $name ], $_SERVER[ $name ] );
		}
		parent::tearDown();
	}

	/**
	 * The page-cache kill is registered by name at plugins_loaded priority 0.
	 */
	public function test_boot_hooks_disable_page_cache_at_plugins_loaded_priority_zero(): void {
		// Act.
		$priority = has_action( 'plugins_loaded', array( Bootstrap::class, 'disable_page_cache' ) );

		// Assert.
		$this->assertSame( 0, $priority );
	}

	/**
	 * The shims for functions php-scoper prefixed by mistake are loaded with the prefixed autoloader.
	 */
	public function test_boot_loads_the_vendor_prefixed_polyfills(): void {
		// Arrange.
		$polyfills = realpath( \dirname( __DIR__, 2 ) . '/includes/Vendor_Prefixed_Polyfills.php' );

		// Act.
		$included = get_included_files();

		// Assert.
		$this->assertNotFalse( $polyfills );
		$this->assertContains( $polyfills, $included );
		$this->assertTrue( \function_exists( 'WCPOS\Vendor\http_get_last_response_headers' ) );
	}

	/**
	 * The .env parser skips comments and lines without `=`, and never overrides a name already in $_SERVER or $_ENV.
	 */
	public function test_load_env_skips_comments_and_bare_lines_and_keeps_existing_values(): void {
		// Arrange.
		$_SERVER['WCPOS_TEST_ENV_EXISTING'] = 'from-server';
		$_ENV['WCPOS_TEST_ENV_IN_ENV'] = 'from-env-array';
		$this->env_file                = (string) wp_tempnam( 'wcpos-env' );
		file_put_contents( // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- test fixture.
			$this->env_file,
			implode(
				"\n",
				array(
					'# WCPOS_TEST_ENV_COMMENTED=yes',
					'  # indented comment',
					'WCPOS_TEST_ENV_BARE',
					' WCPOS_TEST_ENV_NEW = a=b ',
					'WCPOS_TEST_ENV_EXISTING=from-file',
					'WCPOS_TEST_ENV_IN_ENV=from-file',
				)
			)
		);
		$method = new ReflectionMethod( Bootstrap::class, 'load_env' );
		if ( PHP_VERSION_ID < 80100 ) {
			$method->setAccessible( true );
		}

		// Act.
		$method->invoke( null, $this->env_file );

		// Assert.
		$this->assertSame( 'a=b', getenv( 'WCPOS_TEST_ENV_NEW' ) );
		$this->assertSame( 'a=b', $_ENV['WCPOS_TEST_ENV_NEW'] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- asserting what the parser wrote.
		$this->assertFalse( getenv( 'WCPOS_TEST_ENV_EXISTING' ) );
		$this->assertArrayNotHasKey( 'WCPOS_TEST_ENV_EXISTING', $_ENV );
		$this->assertSame( 'from-env-array', $_ENV['WCPOS_TEST_ENV_IN_ENV'] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- asserting what the parser wrote.
		$this->assertFalse( getenv( 'WCPOS_TEST_ENV_IN_ENV' ) );
		$this->assertFalse( getenv( 'WCPOS_TEST_ENV_COMMENTED' ) );
		$this->assertFalse( getenv( 'WCPOS_TEST_ENV_BARE' ) );
	}
}
