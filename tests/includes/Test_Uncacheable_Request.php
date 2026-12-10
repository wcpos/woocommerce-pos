<?php
/**
 * Tests for the bootstrap page-cache request check.
 *
 * @package WCPOS\WooCommercePOS\Tests
 */

namespace WCPOS\WooCommercePOS\Tests;

use ReflectionMethod;
use WCPOS\WooCommercePOS\Bootstrap;
use WP_UnitTestCase;

/**
 * Test the paths that must bypass page caching.
 */
class Test_Uncacheable_Request extends WP_UnitTestCase {

	/**
	 * REQUEST_URI before the test, or null when it was unset.
	 *
	 * @var string|null
	 */
	private $original_request_uri;

	/**
	 * Remember the request URI the test overrides.
	 */
	public function setUp(): void {
		parent::setUp();
		$this->original_request_uri = $_SERVER['REQUEST_URI'] ?? null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- saved verbatim to restore in tearDown.
	}

	/**
	 * Restore the request URI and the home URL.
	 */
	public function tearDown(): void {
		if ( null === $this->original_request_uri ) {
			unset( $_SERVER['REQUEST_URI'] );
		} else {
			$_SERVER['REQUEST_URI'] = $this->original_request_uri;
		}
		remove_filter( 'option_home', array( $this, 'encoded_home_url' ) );
		parent::tearDown();
	}

	/**
	 * Home URL of a subdirectory install with a percent-encoded path.
	 *
	 * @return string
	 */
	public function encoded_home_url(): string {
		return 'http://example.org/caf%C3%A9';
	}

	/**
	 * The hook reads the raw request URI, so an encoded request under an encoded home path bypasses caching.
	 */
	public function test_current_request_under_encoded_home_path_is_uncacheable(): void {
		// Arrange.
		$_SERVER['REQUEST_URI'] = '/caf%C3%A9/wcpos-auth/';
		add_filter( 'option_home', array( $this, 'encoded_home_url' ) );

		// Act.
		$method = new ReflectionMethod( Bootstrap::class, 'current_request_is_uncacheable' );
		if ( PHP_VERSION_ID < 80100 ) {
			$method->setAccessible( true );
		}
		$actual = $method->invoke( null );

		// Assert.
		$this->assertTrue( $actual );
	}

	/**
	 * Request paths determine whether page caching must be disabled.
	 *
	 * @dataProvider uncacheable_request_provider
	 *
	 * @param string $request_uri Raw request URI.
	 * @param string $home_path   Site home path.
	 * @param bool   $expected    Whether caching must be disabled.
	 */
	public function test_uncacheable_request_path_returns_expected_result( string $request_uri, string $home_path, bool $expected ): void {
		// Arrange: the data provider supplies the request URI and home path.

		// Act.
		$actual = Bootstrap::is_uncacheable_request( $request_uri, $home_path );

		// Assert.
		if ( $expected ) {
			$this->assertTrue( $actual );
		} else {
			$this->assertFalse( $actual );
		}
	}

	/**
	 * Provide cache-sensitive paths and unrelated requests.
	 *
	 * @return array
	 */
	public static function uncacheable_request_provider(): array {
		return array(
			'auth trailing slash'     => array( '/wcpos-auth/', '', true ),
			'auth no trailing slash'  => array( '/wcpos-auth', '', true ),
			'auth query string'       => array( '/wcpos-auth?state=x&redirect_uri=y', '', true ),
			'auth uppercase'          => array( '/WCPOS-AUTH/', '', true ),
			'checkout child path'     => array( '/wcpos-checkout/order-pay/12/', '', true ),
			'subdirectory auth'       => array( '/shop/wcpos-auth/', '/shop', true ),
			'subdirectory auth query' => array( '/shop/wcpos-auth?state=x', 'shop', true ),
			'encoded home, auth'      => array( '/caf%C3%A9/wcpos-auth/', '/caf%C3%A9', true ),
			'encoded home, checkout'  => array( '/caf%C3%A9/wcpos-checkout/order-pay/12/', '/caf%C3%A9', true ),
			'raw home, auth'          => array( '/caf%C3%A9/wcpos-auth/', '/café', true ),
			'raw home, checkout'      => array( '/caf%C3%A9/wcpos-checkout/order-pay/12/', '/café', true ),
			'encoded home mismatch'   => array( '/caf%C3%A8/wcpos-auth/', '/caf%C3%A9', false ),
			'root'                    => array( '/', '', false ),
			'auth lookalike'          => array( '/wcpos-authx/', '', false ),
			'pos'                     => array( '/pos/', '', false ),
			'rest status'             => array( '/wp-json/wcpos/v2/status', '', false ),
			'auth only in query'      => array( '/?s=/wcpos-auth/', '', false ),
			'home prefix mismatch'    => array( '/blog/wcpos-auth/', '/shop', false ),
			'home root'               => array( '/shop/', '/shop', false ),
		);
	}
}
