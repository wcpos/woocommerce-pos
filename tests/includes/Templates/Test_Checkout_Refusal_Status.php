<?php
/**
 * The HTTP status of the pay and order-received pages' refusals.
 *
 * @package WCPOS\WooCommercePOS\Tests\Templates
 */

namespace WCPOS\WooCommercePOS\Tests\Templates;

use Automattic\WooCommerce\RestApi\UnitTests\Helpers\OrderHelper;
use WC_Unit_Test_Case;
use WCPOS\WooCommercePOS\Services\Auth;
use WCPOS\WooCommercePOS\Templates\Payment;
use WCPOS\WooCommercePOS\Templates\Received;

/**
 * Every refusal answers a 4xx, never wp_die()'s default 500: 404 for no such order (the
 * router's own missing-order answer), 409 for an order already paid (the payment contract's
 * `wcpos_order_already_paid`), 403 for a payer who may not pay it (the key and token gates).
 * Each runs in its own process: the pay page's get_template() defines WOOCOMMERCE_CHECKOUT.
 *
 * @internal
 *
 * @coversNothing
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class Test_Checkout_Refusal_Status extends WC_Unit_Test_Case {
	/**
	 * Tear down test fixtures.
	 */
	public function tearDown(): void {
		wp_set_current_user( 0 );
		parent::tearDown();
	}

	/** The pay page refuses a missing order with 404. */
	public function test_pay_page_missing_order_is_404(): void {
		$order = OrderHelper::create_order();

		$refusal = $this->refusal_of( new Payment( $order->get_id() + 1000 ), $order->get_order_key() );

		$this->assertSame( array( 'Sorry, this order is invalid and cannot be paid for.', 404 ), $refusal );
	}

	/** The pay page refuses an order already paid with 409. */
	public function test_pay_page_paid_order_is_409(): void {
		$order = OrderHelper::create_order();
		$order->payment_complete();

		$refusal = $this->refusal_of( new Payment( $order->get_id() ), $order->get_order_key() );

		$this->assertSame( array( 'Sorry, this order has already been paid for.', 409 ), $refusal );
	}

	/** The pay page refuses a customer who may not pay the order with 403. */
	public function test_pay_page_payer_without_pay_for_order_is_403(): void {
		$order = OrderHelper::create_order( array( 'customer_id' => $this->factory->user->create( array( 'role' => 'customer' ) ) ) );
		$admin = get_user_by( 'id', $this->factory->user->create( array( 'role' => 'administrator' ) ) );
		$deny  = static function ( $allcaps, $caps, $args ) {
			if ( 'pay_for_order' === ( $args[0] ?? '' ) ) {
				$allcaps['pay_for_order'] = false;
			}
			return $allcaps;
		};
		add_filter( 'user_has_cap', $deny, 99, 3 );

		try {
			$refusal = $this->refusal_of( new Payment( $order->get_id() ), $order->get_order_key(), Auth::instance()->generate_access_token( $admin ) );
		} finally {
			remove_filter( 'user_has_cap', $deny, 99 );
		}

		$this->assertSame( array( 'This order cannot be paid for. Please contact us if you need assistance.', 403 ), $refusal );
	}

	/** The order-received page refuses a missing order with 404. */
	public function test_received_page_missing_order_is_404(): void {
		$order = OrderHelper::create_order();

		$refusal = $this->refusal_of( new Received( $order->get_id() + 1000 ), $order->get_order_key() );

		$this->assertSame( array( 'Sorry, this order is invalid.', 404 ), $refusal );
	}

	/**
	 * Run the real get_template() and return the wp_die() message and status it refused with.
	 *
	 * @param Payment|Received $template The page.
	 * @param string           $key      The order key to send.
	 * @param string|null      $token    The cashier token to send, if any.
	 *
	 * @return array|null [ message, status ], or null when the page did not refuse.
	 *
	 * @throws \Error Any error other than the refusal stop.
	 */
	private function refusal_of( $template, string $key, ?string $token = null ): ?array {
		$refusal = null;
		$die     = static function () use ( &$refusal ) {
			return static function ( $message, $title, $args ) use ( &$refusal ) {
				$refusal = array( $message, $args['response'] ?? null );
				// An Error, not WPDieException: the templates catch Exception and would carry on.
				throw new \Error( 'Refused for test.' );
			};
		};
		$original_get = $_GET;
		$buffer_level = ob_get_level();
		add_filter( 'wp_die_handler', $die );
		$_GET = array( 'key' => $key );
		if ( null !== $token ) {
			$_GET['token'] = $token;
		}
		ob_start();

		try {
			$template->get_template();
		} catch ( \Error $e ) {
			if ( 'Refused for test.' !== $e->getMessage() ) {
				throw $e;
			}
		} finally {
			while ( ob_get_level() > $buffer_level ) {
				ob_end_clean();
			}
			$_GET = $original_get;
			remove_filter( 'wp_die_handler', $die );
		}

		return $refusal;
	}
}
