<?php
/**
 * Tests for the wcpos/v2 order-email service.
 *
 * @package WCPOS\WooCommercePOS\Tests\API
 */

namespace WCPOS\WooCommercePOS\Tests\API;

use Automattic\WooCommerce\RestApi\UnitTests\Helpers\OrderHelper;
use WCPOS\WooCommercePOS\Services\Auth;

/**
 * The wcpos/v2 order-email registration and route-boundary tests.
 */
class Test_V2_Order_Email_Controller extends WCPOS_REST_Unit_Test_Case {
	/**
	 * Enable the sync surface before REST routes are registered.
	 */
	public function setUp(): void {
		parent::setUp();
	}

	/**
	 * Clean up after each test.
	 */
	public function tearDown(): void {
		unset( $_SERVER['HTTP_AUTHORIZATION'] );
		Auth::instance()->authenticate_request();
		parent::tearDown();
	}

	/**
	 * The promoted email action registers and matches the authorized v1 gate.
	 */
	public function test_v2_order_email_route_matches_v1_authorized_status(): void {
		$route_pattern = 'orders/(?P<order_id>[\d]+)/email';
		$this->assertArrayHasKey( '/wcpos/v1/' . $route_pattern, $this->server->get_routes( 'wcpos/v1' ) );
		$this->assertArrayHasKey( '/wcpos/v2/' . $route_pattern, $this->server->get_routes( 'wcpos/v2' ) );

		$email_attempted = false;
		$email_callback  = function () use ( &$email_attempted ): void {
			$email_attempted = true;
		};
		add_action( 'woocommerce_before_resend_order_emails', $email_callback );

		$order       = OrderHelper::create_order();
		$v1_request  = $this->wp_rest_post_request( '/wcpos/v1/orders/' . $order->get_id() . '/email' );
		$v1_request->set_body_params( array( 'email' => 'v2-service-test@example.com' ) );
		$v1_response  = $this->server->dispatch( $v1_request );
		$v1_attempted = $email_attempted;

		$email_attempted = false;
		$v2_request      = $this->wp_rest_post_request( '/wcpos/v2/orders/' . $order->get_id() . '/email' );
		$v2_request->set_body_params( array( 'email' => 'v2-service-test@example.com' ) );
		$v2_response  = $this->server->dispatch( $v2_request );
		$v2_attempted = $email_attempted;

		remove_action( 'woocommerce_before_resend_order_emails', $email_callback );

		$this->assertSame( 200, $v1_response->get_status() );
		$this->assertSame( $v1_response->get_status(), $v2_response->get_status() );
		$this->assertTrue( $v1_attempted );
		$this->assertTrue( $v2_attempted );
	}

	/**
	 * The v2 email route accepts only an email address.
	 */
	public function test_send_email_invalid_address_returns_400(): void {
		// Arrange.
		$order   = OrderHelper::create_order();
		$request = $this->wp_rest_post_request( '/wcpos/v2/orders/' . $order->get_id() . '/email' );
		$request->set_body_params( array( 'email' => 'not-an-email' ) );

		// Act.
		$response = $this->server->dispatch( $request );

		// Assert.
		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'rest_invalid_param', $response->get_data()['code'] );
	}

	/**
	 * Saving the address to another cashier's order needs edit_others_shop_orders.
	 */
	public function test_send_email_save_to_billing_non_owner_returns_403(): void {
		// Arrange.
		$order = OrderHelper::create_order();
		$order->update_meta_data( '_pos_user', (string) get_current_user_id() );
		$order->save();
		$billing_before = $order->get_billing_email();
		$staff          = $this->factory->user->create_and_get( array( 'role' => 'subscriber' ) );
		foreach ( array( 'access_woocommerce_pos', 'publish_shop_orders', 'edit_shop_orders' ) as $cap ) {
			$staff->add_cap( $cap );
		}
		wp_set_current_user( $staff->ID );
		$request = $this->wp_rest_post_request( '/wcpos/v2/orders/' . $order->get_id() . '/email' );
		$request->set_body_params(
			array(
				'email'   => 'someone-else@example.com',
				'save_to' => 'billing',
			)
		);

		// Act.
		$response = $this->server->dispatch( $request );

		// Assert.
		$this->assertSame( 403, $response->get_status() );
		$this->assertSame( 'wcpos_rest_cannot_edit_order', $response->get_data()['code'] );
		$this->assertSame( $billing_before, wc_get_order( $order->get_id() )->get_billing_email() );
	}

	/**
	 * The email routes declare a callable route schema, so the `help` index renders.
	 *
	 * WordPress calls `call_user_func( $options['schema'] )` for every registered
	 * route whenever a namespace index is requested with `context=help`. A route
	 * registered with `'schema' => array()` passes `isset()` and then fatals with a
	 * TypeError, taking the whole `/wcpos/v2` (and `/wcpos/v1`) index down.
	 */
	public function test_order_email_routes_render_help_index_with_route_schema(): void {
		// The help index is keyed by the raw registered pattern, not the `{order_id}` form.
		$route_pattern = '/orders/(?P<order_id>[\d]+)/email';

		foreach ( array( 'wcpos/v2', 'wcpos/v1' ) as $namespace ) {
			$request = $this->wp_rest_get_request( '/' . $namespace );
			$request->set_query_params( array( 'context' => 'help' ) );

			$response = $this->server->dispatch( $request );
			$data     = $response->get_data();

			$this->assertSame( 200, $response->get_status(), $namespace . ' help index' );
			$this->assertArrayHasKey( '/' . $namespace . $route_pattern, $data['routes'], $namespace . ' email route' );

			$schema = $data['routes'][ '/' . $namespace . $route_pattern ]['schema'];
			$this->assertSame( 'object', $schema['type'], $namespace . ' schema type' );
			$this->assertSame( 'boolean', $schema['properties']['success']['type'], $namespace . ' success property' );
		}
	}

	/**
	 * Both email route namespaces.
	 *
	 * @return array<string, array{string}>
	 */
	public function provide_email_namespaces(): array {
		return array(
			'wcpos/v1' => array( 'wcpos/v1' ),
			'wcpos/v2' => array( 'wcpos/v2' ),
		);
	}

	/**
	 * Without an address the store sends to the order's billing email, and the note names no address.
	 *
	 * @dataProvider provide_email_namespaces
	 *
	 * @param string $namespace REST namespace.
	 */
	public function test_send_email_without_address_sends_to_order_billing_email( string $namespace ): void {
		// Arrange.
		$order = OrderHelper::create_order();
		$order->set_billing_email( 'billing633@example.test' );
		$order->save();
		$sent = $this->capture_mail();

		// Act.
		$response = $this->send_email( $namespace, $order->get_id(), array() );

		// Assert.
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$this->assertSame( array( 'success' => true ), $response->get_data() );
		$this->assertSame( array( 'billing633@example.test' ), $sent->to );
		$this->assertSame( array(), $this->notes_containing( $order->get_id(), '@' ) );
		$this->assertCount( 1, $this->notes_containing( $order->get_id(), "Order details manually sent to the customer's email address from WCPOS." ) );
	}

	/** Without an address and an empty billing email, the store sends to the customer record's email. */
	public function test_send_email_without_address_falls_back_to_customer_email(): void {
		// Arrange.
		$customer_id = $this->factory->user->create(
			array(
				'role'       => 'customer',
				'user_email' => 'record633@example.test',
			)
		);
		$order = OrderHelper::create_order( array( 'customer_id' => $customer_id ) );
		// WC_Order::save() copies the account email into an empty billing email first; clear it
		// after that copy, as an order written outside save() would hold it.
		$clear = static function ( $saving ) {
			$saving->set_billing_email( '' );
		};
		add_action( 'woocommerce_before_order_object_save', $clear );
		$order->save();
		remove_action( 'woocommerce_before_order_object_save', $clear );
		$this->assertSame( '', wc_get_order( $order->get_id() )->get_billing_email() );
		$sent = $this->capture_mail();

		// Act.
		$response = $this->send_email( 'wcpos/v2', $order->get_id(), array() );

		// Assert.
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$this->assertSame( array( 'record633@example.test' ), $sent->to );
		$this->assertSame( array(), $this->notes_containing( $order->get_id(), '@' ) );
	}

	/** Without an address on the request, the order or a customer, the store refuses with 422 and sends nothing. */
	public function test_send_email_without_address_and_no_email_returns_422(): void {
		// Arrange.
		$order = OrderHelper::create_order( array( 'customer_id' => 0 ) );
		$order->set_billing_email( '' );
		$order->save();
		$notes_before = \count( wc_get_order_notes( array( 'order_id' => $order->get_id() ) ) );
		$sent         = $this->capture_mail();

		// Act.
		$response = $this->send_email( 'wcpos/v2', $order->get_id(), array() );

		// Assert.
		$this->assertSame( 422, $response->get_status() );
		$this->assertSame( 'wcpos_order_email_no_recipient', $response->get_data()['code'] );
		$this->assertSame( array(), $sent->to );
		$this->assertCount( $notes_before, wc_get_order_notes( array( 'order_id' => $order->get_id() ) ) );
	}

	/** A typed address is the recipient, and the note names it as before. */
	public function test_send_email_with_address_keeps_existing_behaviour(): void {
		// Arrange.
		$order = OrderHelper::create_order();
		$order->set_billing_email( 'billing633@example.test' );
		$order->save();
		$sent = $this->capture_mail();

		// Act.
		$response = $this->send_email( 'wcpos/v2', $order->get_id(), array( 'email' => 'typed633@example.test' ) );

		// Assert.
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$this->assertSame( array( 'typed633@example.test' ), $sent->to );
		$this->assertCount( 1, $this->notes_containing( $order->get_id(), 'Order details manually sent to typed633@example.test from WCPOS.' ) );
		$this->assertSame( 'billing633@example.test', wc_get_order( $order->get_id() )->get_billing_email() );
	}

	/** Saving to billing needs a typed address. */
	public function test_send_email_save_to_billing_without_address_returns_400(): void {
		// Arrange.
		$order = OrderHelper::create_order();
		$order->set_billing_email( 'billing633@example.test' );
		$order->save();
		$sent = $this->capture_mail();

		// Act.
		$response = $this->send_email( 'wcpos/v2', $order->get_id(), array( 'save_to' => 'billing' ) );

		// Assert.
		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'wcpos_order_email_missing_address', $response->get_data()['code'] );
		$this->assertSame( array(), $sent->to );
		$this->assertSame( 'billing633@example.test', wc_get_order( $order->get_id() )->get_billing_email() );
	}

	/** A cashier without the customer-details permission emails the customer without ever holding the address. */
	public function test_send_email_restricted_cashier_without_address_reaches_customer(): void {
		// Arrange.
		$order = OrderHelper::create_order();
		$order->set_billing_email( 'billing633@example.test' );
		$order->save();
		$cashier = $this->factory->user->create_and_get( array( 'role' => 'cashier' ) );
		$cashier->add_cap( 'view_woocommerce_pos_customer_details', false );
		$this->assertFalse( user_can( $cashier->ID, 'view_woocommerce_pos_customer_details' ) );
		$sent                          = $this->capture_mail();
		$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . Auth::instance()->generate_access_token( $cashier );
		global $current_user;
		$current_user = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Force determine_current_user to run.
		$this->assertSame( $cashier->ID, get_current_user_id() );

		// Act.
		$response = $this->send_email( 'wcpos/v2', $order->get_id(), array() );
		unset( $_SERVER['HTTP_AUTHORIZATION'] );

		// Assert.
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$this->assertSame( array( 'billing633@example.test' ), $sent->to );
		$this->assertStringNotContainsString( '@', (string) wp_json_encode( $response->get_data() ) );
	}

	/**
	 * Record each wp_mail recipient instead of sending.
	 *
	 * @return \stdClass Object whose `to` lists the recipients.
	 */
	private function capture_mail(): \stdClass {
		$sent     = new \stdClass();
		$sent->to = array();
		add_filter(
			'pre_wp_mail',
			static function ( $short_circuit, $atts ) use ( $sent ) {
				$sent->to[] = \is_array( $atts['to'] ) ? implode( ',', $atts['to'] ) : $atts['to'];
				return true;
			},
			10,
			2
		);
		return $sent;
	}

	/**
	 * POST the email action.
	 *
	 * @param string $namespace REST namespace.
	 * @param int    $order_id  Order.
	 * @param array  $body      Body params.
	 */
	private function send_email( string $namespace, int $order_id, array $body ): \WP_REST_Response {
		$request = $this->wp_rest_post_request( '/' . $namespace . '/orders/' . $order_id . '/email' );
		$request->set_body_params( $body );
		return $this->server->dispatch( $request );
	}

	/**
	 * Order notes whose content contains $needle.
	 *
	 * @param int    $order_id Order.
	 * @param string $needle   Text to find.
	 *
	 * @return string[]
	 */
	private function notes_containing( int $order_id, string $needle ): array {
		$found = array();
		foreach ( wc_get_order_notes( array( 'order_id' => $order_id ) ) as $note ) {
			if ( false !== strpos( $note->content, $needle ) ) {
				$found[] = $note->content;
			}
		}
		return $found;
	}

	/**
	 * The v2 orders collection stays on sync; legacy data routes stay absent.
	 */
	public function test_v2_orders_keeps_sync_routes_without_legacy_data_pattern(): void {
		$routes = $this->server->get_routes( 'wcpos/v2' );

		$this->assertArrayHasKey( '/wcpos/v2/orders', $routes );
		$this->assertArrayNotHasKey( '/wcpos/v2/orders/(?P<id>[\d]+)', $routes );
		$this->assertArrayHasKey( '/wcpos/v2/orders/(?P<order_id>[\d]+)/email', $routes );
	}
}
