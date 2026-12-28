<?php
/**
 * Tests for the Received order template.
 *
 * @package WCPOS\WooCommercePOS\Tests\Templates
 */

namespace WCPOS\WooCommercePOS\Tests\Templates;

require_once __DIR__ . '/../../Helpers/Withheld_Fields_Walk.php';

use Automattic\WooCommerce\RestApi\UnitTests\Helpers\OrderHelper;
use WCPOS\WooCommercePOS\Services\Tax_Id_Detector;
use WCPOS\WooCommercePOS\Sync\Pos_Uuid;
use WCPOS\WooCommercePOS\Templates\Received;
use WCPOS\WooCommercePOS\Tests\API\WCPOS_REST_Unit_Test_Case;
use WCPOS\WooCommercePOS\Tests\Helpers\Withheld_Fields_Walk;
use WP_Error;

/**
 * Received template tests.
 *
 * @internal
 *
 * @coversNothing
 */
class Test_Received extends WCPOS_REST_Unit_Test_Case {
	use Withheld_Fields_Walk;

	/**
	 * Tear down test fixtures.
	 */
	public function tearDown(): void {
		wp_set_current_user( 0 );
		delete_option( 'woocommerce_pos_settings_payment_gateways' );
		parent::tearDown();
	}

	/**
	 * Render the real received template without terminating PHPUnit.
	 *
	 * @param \WC_Order $order Order to render.
	 *
	 * @return string Rendered HTML.
	 */
	protected function render_received( \WC_Order $order ): string {
		$template_filter = static function ( $path, $template ) {
			return 'received.php' === $template ? __DIR__ . '/fixtures/received.php' : $path;
		};
		$original_get  = $_GET;
		$buffer_level = ob_get_level();

		add_filter( 'wcpos_locate_template', $template_filter, 10, 2 );
		$_GET['key'] = $order->get_order_key();
		ob_start();

		try {
			( new Received( $order->get_id() ) )->get_template();
			return (string) ob_get_clean();
		} finally {
			if ( ob_get_level() > $buffer_level ) {
				ob_end_clean();
			}
			$_GET = $original_get;
			remove_filter( 'wcpos_locate_template', $template_filter, 10 );
		}
	}

	/**
	 * Paid orders emit their actual REST representation.
	 */
	public function test_paid_order_renders_received_script_with_order_payload(): void {
		$order = OrderHelper::create_order( array( 'status' => 'processing' ) );

		$output = $this->render_received( $order );

		$this->assertStringContainsString( "action: 'wcpos-payment-received'", $output );
		$this->assertSame( 1, preg_match( '/var order = (.+);/', $output, $matches ) );
		$payload = json_decode( $matches[1], true );
		$this->assertSame( $order->get_id(), $payload['id'] );
		$this->assertSame( 'processing', $payload['status'] );
	}

	/** A visitor viewing an order with a known cashier cannot start the tax ID scan. */
	public function test_received_page_visitor_with_known_cashier_does_not_start_tax_id_scan(): void {
		Tax_Id_Detector::reset_request_state();

		// Arrange.
		$order = OrderHelper::create_order( array( 'status' => 'processing' ) );
		$order->update_meta_data( '_billing_eu_vat_number', 'DE123456789' );
		$order->update_meta_data( '_pos_user', self::factory()->user->create( array( 'role' => 'cashier' ) ) );
		$order->save();

		$this->assert_received_page_does_not_start_tax_id_scan( $order );
	}

	/** A visitor viewing an order without a cashier cannot start the tax ID scan. */
	public function test_received_page_visitor_without_cashier_does_not_start_tax_id_scan(): void {
		Tax_Id_Detector::reset_request_state();

		// Arrange.
		$order = OrderHelper::create_order( array( 'status' => 'processing' ) );
		$order->update_meta_data( '_billing_eu_vat_number', 'DE123456789' );
		$order->save();

		$this->assert_received_page_does_not_start_tax_id_scan( $order );
	}

	/**
	 * Only the cashier control should run the scan's grouped order meta query.
	 *
	 * @param \WC_Order $order Order shown on the page.
	 */
	private function assert_received_page_does_not_start_tax_id_scan( \WC_Order $order ): void {
		wp_set_current_user( 0 );
		delete_transient( 'wcpos_tax_id_order_scan' );
		$queries = array();
		$record  = static function ( $sql ) use ( &$queries ) {
			$queries[] = $sql;
			return $sql;
		};
		add_filter( 'query', $record );
		try {
			// Act.
			$output = $this->render_received( $order );

			// Assert.
			$this->assertStringContainsString( "action: 'wcpos-payment-received'", $output );
			$this->assertSame( 1, preg_match( '/var order = (.+);/', $output, $matches ) );
			$payload = json_decode( $matches[1], true );
			$this->assertSame( $order->get_id(), $payload['id'] );
			$this->assertFalse( get_transient( 'wcpos_tax_id_order_scan' ) );
			$this->assertStringNotContainsString( 'AS populated', implode( "\n", $queries ) );

			// Control.
			wp_set_current_user( self::factory()->user->create( array( 'role' => 'cashier' ) ) );
			$queries = array();
			Tax_Id_Detector::cached_order_scan();
			$this->assertStringContainsString( 'AS populated', implode( "\n", $queries ) );
		} finally {
			remove_filter( 'query', $record );
			delete_transient( 'wcpos_tax_id_order_scan' );
			Tax_Id_Detector::reset_request_state();
		}
	}

	/**
	 * The success signal runs before wp_head(), so the till moves on without
	 * waiting for the theme's render-blocking head styles and scripts (a heavy
	 * theme such as Divi otherwise delays every sale's receipt).
	 */
	public function test_received_script_runs_before_theme_head_assets(): void {
		$order  = OrderHelper::create_order( array( 'status' => 'processing' ) );
		$marker = static function () {
			echo '<!-- wcpos-test-wp-head -->';
		};
		add_action( 'wp_head', $marker, 1 );

		try {
			$output = $this->render_received( $order );
		} finally {
			remove_action( 'wp_head', $marker, 1 );
		}

		$signal = strpos( $output, "action: 'wcpos-payment-received'" );
		$head   = strpos( $output, '<!-- wcpos-test-wp-head -->' );
		$this->assertNotFalse( $signal );
		$this->assertNotFalse( $head );
		$this->assertLessThan( $head, $signal );
	}

	/**
	 * An async gateway can redirect to the received page before the provider
	 * confirms — the order is still `pending`. Emitting here would let the app
	 * adopt an unpaid order as a successful payment.
	 */
	public function test_pending_order_does_not_render_received_script(): void {
		$order = OrderHelper::create_order( array( 'status' => 'pending', 'total' => '50' ) );

		$output = $this->render_received( $order );

		$this->assertStringNotContainsString( "action: 'wcpos-payment-received'", $output );
	}

	/**
	 * A failed payment that lands on the received page must not report success.
	 */
	public function test_failed_order_does_not_render_received_script(): void {
		$order = OrderHelper::create_order( array( 'status' => 'failed', 'total' => '50' ) );

		$output = $this->render_received( $order );

		$this->assertStringNotContainsString( "action: 'wcpos-payment-received'", $output );
	}

	/**
	 * A zero-total failed order is still unpaid even though it needs no payment.
	 */
	public function test_zero_total_failed_order_does_not_render_received_script(): void {
		$order = OrderHelper::create_order( array( 'status' => 'failed', 'total' => '0' ) );

		$output = $this->render_received( $order );

		$this->assertStringNotContainsString( "action: 'wcpos-payment-received'", $output );
	}

	/**
	 * Open POS orders must not use the gateway's configured completion status.
	 */
	public function test_pos_open_order_does_not_render_received_script_regardless_of_gateway_setting(): void {
		update_option(
			'woocommerce_pos_settings_payment_gateways',
			array(
				'gateways' => array(
					'pos_cash' => array( 'order_status' => 'wc-completed' ),
				),
			)
		);
		$order = OrderHelper::create_order(
			array(
				'payment_method' => 'pos_cash',
				'status'         => 'pos-open',
			)
		);

		$output = $this->render_received( $order );

		$this->assertStringNotContainsString( "action: 'wcpos-payment-received'", $output );
	}

	/**
	 * A failed internal REST dispatch leaves the page renderable without emitting.
	 */
	public function test_dispatch_error_does_not_render_received_script_or_fatal(): void {
		$order          = OrderHelper::create_order( array( 'status' => 'completed' ) );
		$dispatch_error = static function () {
			return new WP_Error( 'forced_dispatch_error', 'Forced dispatch error.', array( 'status' => 403 ) );
		};
		add_filter( 'rest_pre_dispatch', $dispatch_error );

		try {
			$output = $this->render_received( $order );
		} finally {
			remove_filter( 'rest_pre_dispatch', $dispatch_error );
		}

		$this->assertStringContainsString( '<!doctype html>', $output );
		$this->assertStringNotContainsString( "action: 'wcpos-payment-received'", $output );
	}

	/**
	 * Test that get_order_json returns valid JSON matching the REST API shape.
	 */
	public function test_get_order_json_returns_valid_json(): void {
		$order    = OrderHelper::create_order();
		$received = new Received( $order->get_id() );

		$json = $received->get_order_json( $order->get_id() );

		$this->assertIsString( $json );
		$data = json_decode( $json, true );
		$this->assertIsArray( $data );
		$this->assertArrayHasKey( 'id', $data );
		$this->assertEquals( $order->get_id(), $data['id'] );
		$this->assertArrayHasKey( 'status', $data );
		$this->assertArrayHasKey( 'total', $data );
	}

	/**
	 * The embedded order JSON hex-escapes markup characters and still decodes to the stored value.
	 */
	public function test_received_order_json_hex_escapes_markup(): void {
		// Arrange.
		$note  = 'Leave at door </script><b>bold</b>';
		$order = OrderHelper::create_order();
		$order->set_customer_note( $note );
		$order->save();
		$received = new Received( $order->get_id() );

		// Act.
		$json = $received->get_order_json( $order->get_id() );

		// Assert.
		$this->assertIsString( $json );
		$this->assertStringContainsString( '\u003C', $json );
		$this->assertStringNotContainsString( '</script>', $json );
		$this->assertStringNotContainsString( '<b>', $json );
		$this->assertSame( $note, json_decode( $json, true )['customer_note'] );
	}

	/**
	 * Test that the order JSON contains the _links with payment and receipt URLs.
	 */
	public function test_get_order_json_contains_pos_links(): void {
		$order    = OrderHelper::create_order();
		$received = new Received( $order->get_id() );

		$json = $received->get_order_json( $order->get_id() );
		$data = json_decode( $json, true );

		$this->assertArrayHasKey( '_links', $data, 'Response must contain _links' );

		$links = $data['_links'];

		// Payment link.
		$this->assertArrayHasKey( 'payment', $links, '_links must contain payment' );
		$this->assertNotEmpty( $links['payment'] );
		$payment_href = $links['payment'][0]['href'];
		$this->assertStringContainsString( '/wcpos-checkout/order-pay/' . $order->get_id(), $payment_href );
		$this->assertStringContainsString( 'pay_for_order=1', $payment_href );
		$this->assertStringContainsString( 'key=' . $order->get_order_key(), $payment_href );

		// Receipt link.
		$this->assertArrayHasKey( 'receipt', $links, '_links must contain receipt' );
		$this->assertNotEmpty( $links['receipt'] );
		$receipt_href = $links['receipt'][0]['href'];
		$this->assertStringContainsString( '/wcpos-checkout/wcpos-receipt/' . $order->get_id(), $receipt_href );
		$this->assertStringContainsString( 'key=' . $order->get_order_key(), $receipt_href );
	}

	/**
	 * Test that the order JSON contains self and collection links.
	 */
	public function test_get_order_json_contains_self_and_collection_links(): void {
		$order    = OrderHelper::create_order();
		$received = new Received( $order->get_id() );

		$json  = $received->get_order_json( $order->get_id() );
		$data  = json_decode( $json, true );

		$this->assertArrayHasKey( '_links', $data );
		$links = $data['_links'];

		// Self link pointing to the WCPOS endpoint.
		$this->assertArrayHasKey( 'self', $links, '_links must contain self' );
		$self_href = $links['self'][0]['href'];
		$this->assertStringContainsString( '/wcpos/v1/orders/' . $order->get_id(), $self_href );

		// Collection link.
		$this->assertArrayHasKey( 'collection', $links, '_links must contain collection' );
		$collection_href = $links['collection'][0]['href'];
		$this->assertStringContainsString( '/wcpos/v1/orders', $collection_href );
	}

	/**
	 * Test that order JSON includes meta_data (parsed by WCPOS controller).
	 */
	public function test_get_order_json_includes_meta_data(): void {
		$order = OrderHelper::create_order();
		$order->update_meta_data( '_woocommerce_pos_uuid', 'test-uuid-1234' );
		$order->save();

		$received = new Received( $order->get_id() );
		$json     = $received->get_order_json( $order->get_id() );
		$data     = json_decode( $json, true );

		$this->assertArrayHasKey( 'meta_data', $data );
	}

	/**
	 * Test that get_order_json works without an authenticated user.
	 * The received template is viewed by unauthenticated users, so the
	 * internal REST request must bypass permission checks.
	 */
	public function test_get_order_json_works_without_authenticated_user(): void {
		$order = OrderHelper::create_order();

		// Clear the current user to simulate unauthenticated access.
		wp_set_current_user( 0 );

		$received = new Received( $order->get_id() );
		$json     = $received->get_order_json( $order->get_id() );

		$this->assertIsString( $json );
		$data = json_decode( $json, true );
		$this->assertIsArray( $data );
		$this->assertArrayHasKey( 'id', $data );
		$this->assertEquals( $order->get_id(), $data['id'] );

		// Links should still be present.
		$this->assertArrayHasKey( '_links', $data );
		$this->assertArrayHasKey( 'payment', $data['_links'] );
		$this->assertArrayHasKey( 'receipt', $data['_links'] );
	}

	/**
	 * A paid order with full billing contact, rung up by the given cashier id.
	 *
	 * @param int $cashier_id Value stored in `_pos_user`; 0 stores none.
	 */
	private function contact_order( int $cashier_id ): \WC_Order {
		$order = OrderHelper::create_order( array( 'status' => 'processing' ) );
		$order->set_billing_email( 'walk@example.org' );
		$order->set_billing_phone( '0400 000 000' );
		$order->set_billing_company( 'Walk Pty' );
		$order->set_billing_address_1( '1 Walk St' );
		$order->set_billing_address_2( 'Level 2' );
		if ( $cashier_id > 0 ) {
			$order->update_meta_data( '_pos_user', (string) $cashier_id );
		}
		$order->save();
		return $order;
	}

	/**
	 * A cashier, with or without the customer-details permission.
	 *
	 * @param bool $sees_contact Whether the cashier holds view_woocommerce_pos_customer_details.
	 */
	private function cashier( bool $sees_contact ): int {
		$user_id = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$user    = new \WP_User( $user_id );
		$user->add_cap( 'access_woocommerce_pos' );
		$user->add_cap( 'view_woocommerce_pos_customer_details', $sees_contact );
		return $user_id;
	}

	/**
	 * The billing block of the snapshot the page posts to the till.
	 *
	 * @param \WC_Order $order Order to render.
	 */
	private function received_billing( \WC_Order $order ): array {
		$this->assertSame( 1, preg_match( '/var order = (.+);/', $this->render_received( $order ), $matches ) );
		return json_decode( $matches[1], true )['billing'];
	}

	/**
	 * The page GET carries no credentials; the snapshot is served as the order's cashier, so a
	 * cashier who may see contact details gets them back and the till keeps its customer link.
	 */
	public function test_received_snapshot_cashier_with_customer_details_carries_contact(): void {
		// Arrange.
		$order = $this->contact_order( $this->cashier( true ) );
		wp_set_current_user( 0 );

		// Act.
		$billing = $this->received_billing( $order );

		// Assert.
		$this->assertSame( 'walk@example.org', $billing['email'] );
		$this->assertSame( '0400 000 000', $billing['phone'] );
		$this->assertSame( 'Walk Pty', $billing['company'] );
		$this->assertSame( '1 Walk St', $billing['address_1'] );
		$this->assertSame( 'Level 2', $billing['address_2'] );
		$this->assertSame( 0, get_current_user_id() );
	}

	/**
	 * A cashier without the permission is sent the snapshot their own till holds: no contact.
	 */
	public function test_received_snapshot_cashier_without_customer_details_withholds_contact(): void {
		// Arrange.
		$order = $this->contact_order( $this->cashier( false ) );
		wp_set_current_user( 0 );

		// Act.
		$billing = $this->received_billing( $order );

		// Assert.
		foreach ( array( 'email', 'phone', 'company', 'address_1', 'address_2' ) as $key ) {
			$this->assertArrayNotHasKey( $key, $billing, $key );
		}
		$this->assertSame( $order->get_billing_first_name(), $billing['first_name'] );
	}

	/**
	 * A cashier who holds both the customer-details and the cost permission.
	 */
	private function cost_cashier(): int {
		$cashier = $this->cashier( true );
		( new \WP_User( $cashier ) )->add_cap( 'view_woocommerce_pos_costs' );
		$this->assertTrue( user_can( $cashier, 'view_woocommerce_pos_costs' ) );
		return $cashier;
	}

	/**
	 * A contact_order() with a costed product line, saved with Cost of Goods Sold on.
	 *
	 * @param int   $cashier_id Value stored in `_pos_user`.
	 * @param array $line_meta  Meta for the costed line, by key.
	 */
	private function costed_order( int $cashier_id, array $line_meta = array() ): \WC_Order {
		$this->enable_cogs();
		$this->create_cost_products();
		$order = $this->contact_order( $cashier_id );
		$line  = $order->get_item( $order->add_product( wc_get_product( $this->ids['simple'] ), 1 ), false );
		foreach ( $line_meta as $key => $value ) {
			$line->update_meta_data( $key, $value );
		}
		$order->calculate_totals();
		$order->save();
		return $order;
	}

	/**
	 * The order key is enough to read the page, so cost stays out of the snapshot even for a
	 * cashier who may see it; their contact details still come back.
	 */
	public function test_received_snapshot_permitted_cashier_withholds_cost_and_carries_contact(): void {
		try {
			// Arrange.
			$cashier = $this->cost_cashier();
			$order   = $this->costed_order( $cashier );
			Pos_Uuid::ensure_uuid( $order ); // The v2 pull stops at an order without one.

			// The same cashier's own till is sent the cost, so there is one to withhold.
			wp_set_current_user( $cashier );
			$paths = $this->cost_paths( $this->pulled_order( $order->get_id() )['payload'] );
			$this->assertContains( '/cost_of_goods_sold', $paths );
			$this->assertNotEmpty( preg_grep( '#^/line_items/\d+/cost_of_goods_sold$#', $paths ) );
			wp_set_current_user( 0 );

			// Act.
			$output = $this->render_received( $order );

			// Assert.
			$this->assertSame( 1, preg_match( '/var order = (.+);/', $output, $matches ) );
			$posted  = json_decode( $matches[1], true );
			$contact = array(
				'email'     => 'walk@example.org',
				'phone'     => '0400 000 000',
				'company'   => 'Walk Pty',
				'address_1' => '1 Walk St',
				'address_2' => 'Level 2',
			);
			foreach ( $contact as $key => $value ) {
				$this->assertSame( $value, $posted['billing'][ $key ] ?? null, $key );
			}
			$this->assert_no_cost( $posted, 'received page' );
		} finally {
			wp_set_current_user( 0 );
			$this->restore_withheld_state();
		}
	}

	/**
	 * An object cast to an array keeps NUL-prefixed keys for its protected properties, and PHP
	 * refuses to decode those as objects; the page still carries no cost.
	 */
	public function test_received_snapshot_undecodable_line_meta_withholds_cost(): void {
		try {
			// Arrange.
			$reply = new class() {
				/**
				 * A property the array cast names with NUL bytes.
				 *
				 * @var string
				 */
				protected $id = 'reply-1';
			};
			$order = $this->costed_order( $this->cost_cashier(), array( '_vendor_reply' => (array) $reply ) );
			wp_cache_flush();
			wp_set_current_user( 0 );

			// Act.
			$output = $this->render_received( $order );

			// Assert.
			$this->assertSame( 1, preg_match( '/var order = (.+);/', $output, $matches ) );
			$this->assertNull( json_decode( $matches[1] ), 'The order JSON must not decode as objects.' );
			$posted = json_decode( $matches[1], true );
			$this->assertIsArray( $posted );
			$this->assert_no_cost( $posted, 'received page' );
			$line_meta = array_merge( ...array_column( $posted['line_items'], 'meta_data' ) );
			$this->assertContains( '_vendor_reply', array_column( $line_meta, 'key' ) );
		} finally {
			wp_set_current_user( 0 );
			$this->restore_withheld_state();
		}
	}

	/**
	 * PHP refuses to assign a property whose name starts with NUL; line meta written straight
	 * into the database can hold an object with one, and the page still renders without cost,
	 * also when invalid UTF-8 makes WordPress rebuild the data before it encodes it.
	 *
	 * @testWith [true, false]
	 *           [false, false]
	 *           [true, true]
	 *
	 * @param bool $recorded     Whether the order has a recorded cashier.
	 * @param bool $invalid_utf8 Whether the order response holds invalid UTF-8.
	 */
	public function test_received_snapshot_object_meta_with_nul_key_renders_the_page( bool $recorded, bool $invalid_utf8 ): void {
		global $wpdb;
		$add_invalid = static function ( $response ) {
			$response->data['vendor_note'] = "bad \xB1\x31";
			return $response;
		};
		try {
			// Arrange.
			$reply = new class() {
				/**
				 * A property the array cast names with NUL bytes.
				 *
				 * @var array
				 */
				protected $cost_of_goods_sold = array( 'value' => 1.9175 );

				/**
				 * A private property; its NUL-led name holds the class name.
				 *
				 * @var float
				 */
				private $_cogs_total_value = 1.9175;

				/**
				 * A cost the page withholds.
				 *
				 * @var float
				 */
				public $_cogs_value = 1.9175;

				/**
				 * A property the page keeps.
				 *
				 * @var string
				 */
				public $label = 'kept';
			};
			$order = $this->costed_order( $recorded ? $this->cost_cashier() : 0, array( '_vendor_reply' => 'placeholder' ) );
			$value = serialize( (object) (array) $reply );
			$this->assertSame( 1, $wpdb->update( "{$wpdb->prefix}woocommerce_order_itemmeta", array( 'meta_value' => $value ), array( 'meta_key' => '_vendor_reply' ) ) );
			wp_cache_flush();
			$items  = wc_get_order( $order->get_id() )->get_items();
			$stored = end( $items )->get_meta( '_vendor_reply' );
			$this->assertInstanceOf( \stdClass::class, $stored );
			$this->assertNotEmpty( preg_grep( '/^\0/', array_keys( (array) $stored ) ) );
			wp_set_current_user( 0 );
			if ( $invalid_utf8 ) {
				add_filter( 'woocommerce_rest_prepare_shop_order_object', $add_invalid );
			}

			// Act.
			$output = $this->render_received( $order );

			// Assert.
			$this->assertSame( 1, preg_match( '/var order = (.+);/', $output, $matches ) );
			$posted = json_decode( $matches[1], true );
			$this->assertIsArray( $posted );
			$this->assertSame( $invalid_utf8, isset( $posted['vendor_note'] ), 'Only the invalid UTF-8 case runs the filter.' );
			$this->assert_no_cost( $posted, 'received page' );
			$line_meta = array_merge( ...array_column( $posted['line_items'], 'meta_data' ) );
			$this->assertSame( array( 'label' => 'kept' ), array_column( $line_meta, 'value', 'key' )['_vendor_reply'] ?? null );
		} finally {
			remove_filter( 'woocommerce_rest_prepare_shop_order_object', $add_invalid );
			wp_set_current_user( 0 );
			$this->restore_withheld_state();
		}
	}

	/**
	 * A store that turned Cost of Goods Sold off still has the cost in its line meta; it stays
	 * out of the page even when the viewer is the order's own cashier, who may see it.
	 */
	public function test_received_snapshot_cost_feature_off_after_use_withholds_cost_from_a_permitted_viewer(): void {
		try {
			// Arrange.
			$cashier = $this->cost_cashier();
			$order   = $this->costed_order( $cashier );
			update_option( 'woocommerce_feature_cost_of_goods_sold_enabled', 'no' );
			wp_cache_flush();
			$stored = array();
			foreach ( wc_get_order( $order->get_id() )->get_items() as $item ) {
				$stored = array_merge( $stored, wp_list_pluck( $item->get_meta_data(), 'key' ) );
			}
			$this->assertContains( '_cogs_value', $stored );
			wp_set_current_user( $cashier );

			// Act.
			$output = $this->render_received( $order );

			// Assert.
			$this->assertSame( $cashier, get_current_user_id() );
			$this->assertSame( 1, preg_match( '/var order = (.+);/', $output, $matches ) );
			$posted = json_decode( $matches[1], true );
			$this->assertIsArray( $posted );
			$this->assert_no_cost( $posted, 'received page' );
		} finally {
			wp_set_current_user( 0 );
			$this->restore_withheld_state();
		}
	}

	/**
	 * With no cashier on the order, or one that no longer exists, the snapshot fails closed.
	 */
	public function test_received_snapshot_without_a_known_cashier_withholds_contact(): void {
		// Arrange.
		$orders = array(
			'no _pos_user'    => $this->contact_order( 0 ),
			'unknown cashier' => $this->contact_order( 999999 ),
		);
		wp_set_current_user( 0 );

		foreach ( $orders as $case => $order ) {
			// Act.
			$billing = $this->received_billing( $order );

			// Assert.
			$this->assertArrayNotHasKey( 'email', $billing, $case );
			$this->assertArrayNotHasKey( 'phone', $billing, $case );
		}
	}

	/**
	 * The cashier is the current user for the dispatch only: the page's user is restored after
	 * it, also when the dispatch fails.
	 */
	public function test_get_order_json_restores_the_current_user_after_the_dispatch(): void {
		// Arrange.
		$cashier  = $this->cashier( true );
		$order    = $this->contact_order( $cashier );
		$received = new Received( $order->get_id() );
		$seen     = array();
		$spy      = static function ( $result ) use ( &$seen ) {
			$seen[] = get_current_user_id();
			return $result;
		};
		$fail     = static function () {
			return new WP_Error( 'forced_dispatch_error', 'Forced dispatch error.', array( 'status' => 500 ) );
		};
		wp_set_current_user( 0 );
		add_filter( 'rest_pre_dispatch', $spy, 1 );

		try {
			// Act.
			$json = $received->get_order_json( $order->get_id() );
			$after_success = get_current_user_id();
			add_filter( 'rest_pre_dispatch', $fail );
			$failed      = $received->get_order_json( $order->get_id() );
			$after_error = get_current_user_id();
		} finally {
			remove_filter( 'rest_pre_dispatch', $spy, 1 );
			remove_filter( 'rest_pre_dispatch', $fail );
		}

		// Assert.
		$this->assertIsString( $json );
		$this->assertFalse( $failed );
		$this->assertNotEmpty( $seen );
		$this->assertSame( array( $cashier ), array_values( array_unique( $seen ) ) );
		$this->assertSame( 0, $after_success );
		$this->assertSame( 0, $after_error );
	}

	/**
	 * The current user is restored when the dispatch throws.
	 */
	public function test_get_order_json_restores_the_current_user_when_the_dispatch_throws(): void {
		// Arrange.
		$order    = $this->contact_order( $this->cashier( true ) );
		$received = new Received( $order->get_id() );
		$throw    = static function () {
			throw new \RuntimeException( 'forced' );
		};
		wp_set_current_user( 0 );
		add_filter( 'rest_pre_dispatch', $throw );

		// Act.
		try {
			$received->get_order_json( $order->get_id() );
			$this->fail( 'The dispatch was expected to throw.' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'forced', $e->getMessage() );
		} finally {
			remove_filter( 'rest_pre_dispatch', $throw );
		}

		// Assert.
		$this->assertSame( 0, get_current_user_id() );
	}

	/**
	 * Test that the permissions filter is cleaned up after get_order_json.
	 */
	public function test_permissions_filter_removed_after_get_order_json(): void {
		$order    = OrderHelper::create_order();
		$received = new Received( $order->get_id() );

		$received->get_order_json( $order->get_id() );

		$this->assertFalse(
			has_filter( 'woocommerce_rest_check_permissions', '__return_true' ),
			'The permissions bypass filter must be removed after the internal request'
		);
	}
}
