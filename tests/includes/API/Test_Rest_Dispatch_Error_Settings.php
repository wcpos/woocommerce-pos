<?php
/**
 * The test REST server hands error reporting back to the test after a WCPOS dispatch.
 *
 * @package WCPOS\WooCommercePOS\Tests
 */

namespace WCPOS\WooCommercePOS\Tests\API;

/**
 * A WCPOS route runs with error_reporting( 0 ); the assertions after it must not.
 *
 * @internal
 *
 * @coversNothing
 */
class Test_Rest_Dispatch_Error_Settings extends WCPOS_REST_Unit_Test_Case {
	/**
	 * After the dispatch returns, error reporting is the test's again and precision is the request's.
	 */
	public function test_wcpos_dispatch_restores_error_reporting_and_keeps_request_precision(): void {
		// Arrange.
		$error_reporting = error_reporting();
		$display_errors  = ini_get( 'display_errors' );
		$seen_in_request = null;
		add_filter(
			'rest_request_after_callbacks',
			static function ( $response ) use ( &$seen_in_request ) {
				$seen_in_request = error_reporting();
				return $response;
			}
		);

		// Act.
		$response = $this->server->dispatch( $this->wp_rest_get_request( '/wcpos/v2/products' ) );

		// Assert.
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 0, $seen_in_request );
		$this->assertSame( $error_reporting, error_reporting() );
		$this->assertSame( $display_errors, ini_get( 'display_errors' ) );
		$this->assertSame( '10', ini_get( 'precision' ) );
		$this->assertSame( '10', ini_get( 'serialize_precision' ) );
	}
}
