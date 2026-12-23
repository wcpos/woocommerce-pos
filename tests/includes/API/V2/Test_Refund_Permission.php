<?php
/**
 * The refund permission on the v2 payments refund route (roadmap#626).
 *
 * @package WCPOS\WooCommercePOS\Tests\API\V2
 */

namespace WCPOS\WooCommercePOS\Tests\API\V2;

use Automattic\WooCommerce\RestApi\UnitTests\Helpers\HPOSToggleTrait;
use Automattic\WooCommerce\RestApi\UnitTests\Helpers\OrderHelper;
use WCPOS\WooCommercePOS\Payments\Contract\Ledger;
use WCPOS\WooCommercePOS\Services\Sale_Action_Guard;
use WCPOS\WooCommercePOS\Tests\API\WCPOS_REST_Unit_Test_Case;
use WCPOS\WooCommercePOS\Tests\Helpers\Ledger_Seed;
use WCPOS\WooCommercePOS\Tests\Helpers\Money_Route_Envelope;

/**
 * A cashier without `refund_woocommerce_pos_sales` cannot allocate a refund to a payment row; a
 * reprint and a payment void need no refund or void capability.
 *
 * @covers \WCPOS\WooCommercePOS\Services\Sale_Action_Guard
 * @covers \WCPOS\WooCommercePOS\API\V2\Payments_Controller
 */
class Test_Refund_Permission extends WCPOS_REST_Unit_Test_Case {
	use HPOSToggleTrait;
	use Money_Route_Envelope;

	/**
	 * Whether this case switched order storage to HPOS.
	 *
	 * @var bool
	 */
	private bool $hpos_enabled = false;

	/** Restore posts storage when the case switched to HPOS. */
	public function tearDown(): void {
		if ( $this->hpos_enabled ) {
			$this->toggle_cot_feature_and_usage( false );
			$this->clean_up_cot_setup();
			remove_filter( 'wc_allow_changing_orders_storage_while_sync_is_pending', '__return_true' );
			$this->hpos_enabled = false;
		}
		parent::tearDown();
	}

	/** Both order storages. */
	public function storage_modes(): array {
		return array(
			'posts' => array( false ),
			'hpos'  => array( true ),
		);
	}

	/**
	 * Switch order storage to HPOS when asked.
	 *
	 * @param bool $hpos Whether to use HPOS.
	 */
	private function use_storage( bool $hpos ): void {
		if ( ! $hpos ) {
			return;
		}
		add_filter( 'wc_allow_changing_orders_storage_while_sync_is_pending', '__return_true' );
		$this->hpos_enabled = true;
		$this->setup_cot();
		$this->toggle_cot_feature_and_usage( true );
	}

	/**
	 * Take a capability away from the test user.
	 *
	 * @param string $cap Capability.
	 */
	private function deny( string $cap ): void {
		wp_get_current_user()->add_cap( $cap, false );
	}

	/** An open POS sale of 92.95. */
	private function create_pos_order(): \WC_Order {
		$order = OrderHelper::create_order();
		$order->set_created_via( 'woocommerce-pos' );
		$order->set_status( 'pos-open' );
		$order->set_total( '92.95' );
		$order->save();

		return $order;
	}

	/**
	 * A cash payment row.
	 *
	 * @param string $amount Amount.
	 * @param array  $extra  Extra row fields.
	 */
	private function cash( string $amount, array $extra = array() ): array {
		return array_merge(
			array(
				'id'        => wp_generate_uuid4(),
				'method_id' => 'pos_cash',
				'amount'    => $amount,
				'currency'  => 'USD',
			),
			$extra
		);
	}

	/**
	 * Record a payment through the payments route.
	 *
	 * @param \WC_Order $order   Order.
	 * @param array     $payment Payment row.
	 */
	private function record( \WC_Order $order, array $payment ): \WP_REST_Response {
		$request = $this->wp_rest_post_request( '/wcpos/v2/orders/' . $order->get_id() . '/payments' );
		$request->set_body_params( $this->envelope( $order, array( 'payment' => $payment ) ) );

		return $this->server->dispatch( $request );
	}

	/**
	 * Post a refund allocation body to the row's refund route.
	 *
	 * @param \WC_Order $order Order.
	 * @param string    $id    Payment UUID.
	 * @param array     $body  The full body, envelope included.
	 */
	private function post_refund( \WC_Order $order, string $id, array $body ): \WP_REST_Response {
		$request = $this->wp_rest_post_request( '/wcpos/v2/orders/' . $order->get_id() . '/payments/' . $id . '/refund' );
		$request->set_body_params( $body );

		return $this->server->dispatch( $request );
	}

	/**
	 * A cash sale paid in full, reopened, with a 10.00 WooCommerce refund awaiting its allocation
	 * (as Test_Payments_Controller::test_refund_of_that_row_is_allowed).
	 *
	 * @return array{0: \WC_Order, 1: array, 2: array} The order, its cash row and the refund route body.
	 */
	private function refundable_sale(): array {
		$order = $this->create_pos_order();
		$row   = $this->record( $order, $this->cash( '92.95' ) )->get_data()['payment'];
		$order = wc_get_order( $order->get_id() );
		$order->set_status( 'pos-open' );
		$order->save();
		$order  = wc_get_order( $order->get_id() );
		$refund = wc_create_refund(
			array(
				'order_id'       => $order->get_id(),
				'amount'         => '10.00',
				'refund_payment' => false,
			)
		);
		$body   = $this->envelope(
			$order,
			array(
				'refund_id' => $refund->get_id(),
				'amount'    => '10.00',
			)
		);

		return array( $order, $row, $body );
	}

	/**
	 * T9: a payment void of a pending leg is not a sale void.
	 *
	 * @dataProvider storage_modes
	 * @param bool $hpos Whether to use HPOS.
	 */
	public function test_payment_void_pending_leg_without_void_capability_returns_200( bool $hpos ): void {
		// Arrange: one cash leg captured, the second leg pending.
		$this->use_storage( $hpos );
		$order    = $this->create_pos_order();
		$captured = $this->record( $order, $this->cash( '20.00' ) );
		$this->assertSame( 200, $captured->get_status(), wp_json_encode( $captured->get_data() ) );
		$pending = $this->cash(
			'10.00',
			array(
				'status'       => 'pending',
				'kind'         => 'cash',
				'capture_mode' => 'manual',
			)
		);
		Ledger_Seed::rows( $order, array( $pending ) );
		$this->deny( Sale_Action_Guard::VOID );

		// Act.
		$request = $this->wp_rest_post_request( '/wcpos/v2/orders/' . $order->get_id() . '/payments/' . $pending['id'] . '/void' );
		$request->set_body_params( $this->envelope( $order, array( 'reason' => 'Customer cancelled' ) ) );
		$response = $this->server->dispatch( $request );

		// Assert.
		$this->assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$this->assertSame( 'voided', $response->get_data()['payment']['status'] );
		$this->assertSame( 'voided', Ledger::instance()->find( wc_get_order( $order->get_id() ), $pending['id'] )['status'] );
	}

	/**
	 * T10: no refund capability, no allocation; the refused command stores nothing.
	 *
	 * @dataProvider storage_modes
	 * @param bool $hpos Whether to use HPOS.
	 */
	public function test_refund_allocate_without_capability_returns_403( bool $hpos ): void {
		// Arrange.
		$this->use_storage( $hpos );
		list( $order, $row, $body ) = $this->refundable_sale();
		$this->deny( Sale_Action_Guard::REFUND );
		$before = Ledger::instance()->read( wc_get_order( $order->get_id() ) );

		// Act.
		$response = $this->post_refund( $order, $row['id'], $body );

		// Assert.
		$this->assertSame( 403, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$this->assertSame( 'wcpos_refund_not_permitted', $response->get_data()['code'] );
		$this->assertSame( 'You are not allowed to refund sales.', $response->get_data()['message'] );
		$this->assertSame( $before, Ledger::instance()->read( wc_get_order( $order->get_id() ) ) );

		// The same command, once the capability is back, runs: no stored entry answers it.
		wp_get_current_user()->add_cap( Sale_Action_Guard::REFUND, true );
		$retry = $this->post_refund( $order, $row['id'], $body );
		$this->assertSame( 200, $retry->get_status(), wp_json_encode( $retry->get_data() ) );
		$this->assertSame( 'succeeded', $retry->get_data()['payment']['refunds'][0]['status'] );
	}

	/**
	 * Added beyond the spec's table: kills M11, which T10 cannot (its sale is reopened, so not paid).
	 * A paid sale that was never reopened is refused the same way.
	 *
	 * @dataProvider storage_modes
	 * @param bool $hpos Whether to use HPOS.
	 */
	public function test_refund_allocate_paid_sale_without_capability_returns_403( bool $hpos ): void {
		// Arrange.
		$this->use_storage( $hpos );
		$order  = $this->create_pos_order();
		$row    = $this->record( $order, $this->cash( '92.95' ) )->get_data()['payment'];
		$order  = wc_get_order( $order->get_id() );
		$refund = wc_create_refund(
			array(
				'order_id'       => $order->get_id(),
				'amount'         => '10.00',
				'refund_payment' => false,
			)
		);
		$order  = wc_get_order( $order->get_id() );
		$this->assertTrue( $order->is_paid() );
		$this->deny( Sale_Action_Guard::REFUND );
		$before = Ledger::instance()->read( $order );

		// Act.
		$response = $this->post_refund(
			$order,
			$row['id'],
			$this->envelope(
				$order,
				array(
					'refund_id' => $refund->get_id(),
					'amount'    => '10.00',
				)
			)
		);

		// Assert.
		$this->assertSame( 403, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$this->assertSame( 'wcpos_refund_not_permitted', $response->get_data()['code'] );
		$this->assertSame( $before, Ledger::instance()->read( wc_get_order( $order->get_id() ) ) );
	}

	/**
	 * T11: with the refund capability the allocation runs as before.
	 *
	 * @dataProvider storage_modes
	 * @param bool $hpos Whether to use HPOS.
	 */
	public function test_refund_allocate_with_capability_returns_200( bool $hpos ): void {
		// Arrange.
		$this->use_storage( $hpos );
		$this->assertTrue( current_user_can( Sale_Action_Guard::REFUND ) );
		list( $order, $row, $body ) = $this->refundable_sale();

		// Act.
		$response = $this->post_refund( $order, $row['id'], $body );

		// Assert.
		$this->assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$this->assertSame( 'succeeded', $response->get_data()['payment']['refunds'][0]['status'] );
	}

	/**
	 * T12: a reprint is not a refund.
	 *
	 * @dataProvider storage_modes
	 * @param bool $hpos Whether to use HPOS.
	 */
	public function test_refund_then_reprint_without_refund_capability_returns_200( bool $hpos ): void {
		// Arrange.
		$this->use_storage( $hpos );
		list( $order, $row, $body ) = $this->refundable_sale();
		$refunded                   = $this->post_refund( $order, $row['id'], $body );
		$this->assertSame( 200, $refunded->get_status(), wp_json_encode( $refunded->get_data() ) );
		$this->deny( Sale_Action_Guard::REFUND );

		// Act.
		$response = $this->server->dispatch( $this->wp_rest_get_request( '/wcpos/v2/receipts/' . $order->get_id() ) );

		// Assert.
		$this->assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );
	}

	/**
	 * T27: a stale command answers 409 before the permission is asked.
	 *
	 * @dataProvider storage_modes
	 * @param bool $hpos Whether to use HPOS.
	 */
	public function test_refund_allocate_stale_without_capability_returns_409( bool $hpos ): void {
		// Arrange.
		$this->use_storage( $hpos );
		list( $order, $row, $body ) = $this->refundable_sale();
		$this->deny( Sale_Action_Guard::REFUND );
		$body['revision'] = 'sha256:stale';

		// Act.
		$response = $this->post_refund( $order, $row['id'], $body );

		// Assert.
		$this->assertSame( 409, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$this->assertSame( 'wcpos_revision_stale', $response->get_data()['code'] );
	}
}
