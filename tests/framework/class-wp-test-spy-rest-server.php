<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * @version 2.0-beta13.1
 */
class WP_Test_Spy_REST_Server extends WP_REST_Server {
	/**
	 * Get the raw $endpoints data from the server
	 *
	 * @return array
	 */
	public function get_raw_endpoint_data() {
		return $this->endpoints;
	}

	/**
	 * Allow calling protected methods from tests
	 *
	 * @param string $method Method to call
	 * @param array $args Arguments to pass to the method
	 * @return mixed
	 */
	public function __call( $method, $args ) {
		return call_user_func_array( array( $this, $method ), $args );
	}

	/**
	 * Nesting depth of dispatch(): production code dispatches inner requests with rest_do_request().
	 *
	 * @var int
	 */
	private $dispatch_depth = 0;

	/**
	 * Call dispatch() with the rest_post_dispatch filter
	 *
	 * A WCPOS route sets error_reporting( 0 ) and display_errors off for the rest of the
	 * request (API::rest_dispatch_request()). In a test the request returns to the test
	 * method, so the outermost dispatch puts both back once every listener has run;
	 * precision and serialize_precision stay as the request left them, so assertions see
	 * the same floats.
	 */
	public function dispatch( $request ) {
		$error_reporting = error_reporting();
		$display_errors  = ini_get( 'display_errors' );
		++$this->dispatch_depth;

		try {
			$result = parent::dispatch( $request );
			$result = rest_ensure_response( $result );
			if ( is_wp_error( $result ) ) {
				$result = $this->error_to_response( $result );
			}
			return apply_filters( 'rest_post_dispatch', rest_ensure_response( $result ), $this, $request );
		} finally {
			--$this->dispatch_depth;
			if ( 0 === $this->dispatch_depth ) {
				error_reporting( $error_reporting );
				ini_set( 'display_errors', $display_errors ); // phpcs:ignore WordPress.PHP.IniSet -- test harness restores the value the test had.
			}
		}
	}
}
