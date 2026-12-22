<?php
/**
 * Register session and closure tests for payments taken by WooCommerce gateways.
 *
 * @package WCPOS\WooCommercePOS\Tests\Payments\Contract
 */

namespace WCPOS\WooCommercePOS\Tests\Payments\Contract;

use Automattic\WooCommerce\RestApi\UnitTests\Helpers\OrderHelper;
use WCPOS\WooCommercePOS\Payments\Contract\Completion_History;
use WCPOS\WooCommercePOS\Payments\Contract\Ledger;
use WCPOS\WooCommercePOS\Services\Auth;
use WCPOS\WooCommercePOS\Services\Closure_Store;
use WCPOS\WooCommercePOS\Services\Fiscal_Record_Store;
use WCPOS\WooCommercePOS\Services\Session_Figures;
use WCPOS\WooCommercePOS\Tests\API\WCPOS_REST_Unit_Test_Case;
use WCPOS\WooCommercePOS\Tests\Helpers\Money_Route_Envelope;
use WCPOS\WooCommercePOS\Tests\Services\Closure_Test_Fixture;

/** A gateway payment belongs to the session that took it. */
class Test_Minted_Payment_Session extends WCPOS_REST_Unit_Test_Case {
	use Closure_Test_Fixture {
		tearDown as private closure_tear_down;
	}
	use Money_Route_Envelope;

	/**
	 * Orders whose fiscal records need cleanup.
	 *
	 * @var int[]
	 */
	private $order_ids = array();

	/** Enable both test gateways before the REST routes are registered. */
	public function setUp(): void {
		add_filter( 'woocommerce_payment_gateways', array( $this, 'gateways' ) );
		add_filter( 'wcpos_payment_method_capture_mode', array( $this, 'mode' ), 10, 2 );
		$this->enable_for_pos();
		parent::setUp();
		\WC_Payment_Gateways::instance()->init();
		wc_clear_notices();
	}

	/** Remove the gateways before cleaning up the committed closure fixtures. */
	public function tearDown(): void {
		remove_filter( 'woocommerce_payment_gateways', array( $this, 'gateways' ) );
		remove_filter( 'wcpos_payment_method_capture_mode', array( $this, 'mode' ), 10 );
		delete_option( 'woocommerce_pos_settings_payment_gateways' );
		remove_filter( 'option_woocommerce_pos_settings_payment_gateways', array( $this, 'keep_fixtures_enabled' ), 20 );
		\WC_Payment_Gateways::instance()->init();
		wc_clear_notices();
		$this->closure_tear_down();

		global $wpdb;
		// A refund's record is written before the refund names a session, so the fixture's cleanup by register misses it.
		foreach ( $this->order_ids as $id ) {
			$wpdb->delete( ( new Fiscal_Record_Store() )->table_name(), array( 'order_id' => $id ) );
		}
		$wpdb->query( 'COMMIT' );
	}

	/**
	 * Register the test gateways.
	 *
	 * @param array $gateways WooCommerce gateways.
	 */
	public function gateways( array $gateways ): array {
		return array_merge( $gateways, array( Session_Paid_Test_Gateway::class, Session_Sent_Test_Gateway::class ) );
	}

	/**
	 * Opt the test gateways into gateway capture.
	 *
	 * @param string              $mode    Capture mode.
	 * @param \WC_Payment_Gateway $gateway Gateway.
	 */
	public function mode( $mode, $gateway ): string {
		return in_array( $gateway->id, array( 'wcpos_session_paid_test', 'wcpos_session_sent_test' ), true ) ? 'gateway' : $mode;
	}

	/** Enable the test gateways at the till. */
	private function enable_for_pos(): void {
		update_option(
			'woocommerce_pos_settings_payment_gateways',
			array(
				'default_gateway' => 'pos_cash',
				'gateways'        => array(
					'pos_cash'                => array( 'enabled' => true ),
					'wcpos_session_paid_test' => array( 'enabled' => true ),
					'wcpos_session_sent_test' => array( 'enabled' => true ),
				),
			)
		);
		add_filter( 'option_woocommerce_pos_settings_payment_gateways', array( $this, 'keep_fixtures_enabled' ), 20 );
	}

	/**
	 * Re-enable the test gateways after Free's settings filter runs.
	 *
	 * @param mixed $options Gateway settings.
	 * @return mixed
	 */
	public function keep_fixtures_enabled( $options ) {
		foreach ( array( 'wcpos_session_paid_test', 'wcpos_session_sent_test' ) as $id ) {
			if ( isset( $options['gateways'][ $id ] ) ) {
				$options['gateways'][ $id ]['enabled'] = true;
			}
		}
		return $options;
	}

	/** The gateway form supplies the register and session for the closure. */
	public function test_gateway_form_payment_is_counted_by_its_session_closure(): void {
		// Arrange.
		$session = $this->closure_session();
		$order   = $this->create_pos_order();

		// Act.
		$response = $this->submit( $order, wp_generate_uuid4(), $session );
		$stored   = wc_get_order( $order->get_id() );
		$rows     = Ledger::instance()->read( $stored );
		$closure  = $this->close_session( $session );

		// Assert.
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'recorded', $response->get_data()['outcome'] );
		$this->assertCount( 1, $rows );
		$this->assertSame( 'app', $rows[0]['source'] );
		$this->assertSame( $session['register_id'], $rows[0]['register_id'] );
		$this->assertSame( $session['id'], $rows[0]['session_id'] );
		$this->assertSame( '92.9500', $closure['period_sales_total'] );
		$this->assertSame(
			array(
				'cash'                    => '100.0000',
				'wcpos_session_paid_test' => '92.9500',
			),
			$closure['expected']
		);
		$this->assertSame( array(), Session_Figures::late_legs( $stored, $closure ) );
	}

	/** Only the submitting session counts a payment taken on another till's order. */
	public function test_gateway_form_payment_takes_the_submit_session_not_the_till_tuple(): void {
		// Arrange.
		$till   = $this->closure_session();
		$submit = $this->closure_session();
		$order  = $this->create_pos_order( $till );

		// Act.
		$this->submit( $order, wp_generate_uuid4(), $submit );
		$rows           = Ledger::instance()->read( wc_get_order( $order->get_id() ) );
		$submit_closure = $this->close_session( $submit );
		$till_closure   = $this->close_session( $till );

		// Assert.
		$this->assertCount( 1, $rows );
		$this->assertSame( $submit['register_id'], $rows[0]['register_id'] );
		$this->assertSame( $submit['id'], $rows[0]['session_id'] );
		$this->assertSame( '92.9500', $submit_closure['period_sales_total'] );
		$this->assertSame( '0.0000', $till_closure['period_sales_total'] );
	}

	/** A gateway completing payment on the pay page uses the order's till tuple. */
	public function test_pay_page_payment_complete_is_counted_by_its_session_closure(): void {
		// Arrange.
		$session = $this->closure_session();
		$order   = $this->create_pos_order( $session );
		$order->set_payment_method( 'pos_card' );
		$order->set_transaction_id( 'ch_order_pay' );
		$order->save();

		// Act.
		$this->in_pos_request(
			static function () use ( $order ): void {
				do_action( 'woocommerce_before_pay_action', $order ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce's hook.
				wc_get_order( $order->get_id() )->payment_complete();
				apply_filters( 'woocommerce_payment_successful_result', array( 'result' => 'success' ), $order->get_id() ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce's filter.
			}
		);
		$stored  = wc_get_order( $order->get_id() );
		$rows    = Ledger::instance()->read( $stored );
		$closure = $this->close_session( $session );

		// Assert.
		$this->assertCount( 1, $rows );
		$this->assertSame( 'webview', $rows[0]['source'] );
		$this->assertSame( $session['register_id'], $rows[0]['register_id'] );
		$this->assertSame( $session['id'], $rows[0]['session_id'] );
		$this->assertSame( '92.9500', $closure['period_sales_total'] );
		$this->assertSame(
			array(
				'cash' => '100.0000',
				'card' => '92.9500',
			),
			$closure['expected']
		);
		$this->assertSame( array(), Session_Figures::late_legs( $stored, $closure ) );
	}

	/** An offline gateway landing a paid status counts in the same way. */
	public function test_pay_page_status_payment_is_counted_by_its_session_closure(): void {
		// Arrange.
		$session = $this->closure_session();
		$order   = $this->create_pos_order( $session );
		$order->set_payment_method( 'bacs' );
		$order->save();

		// Act.
		$this->in_pos_request(
			static function () use ( $order ): void {
				do_action( 'woocommerce_before_pay_action', $order ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce's hook.
				$order->set_status( 'processing' );
				$order->save();
				apply_filters( 'woocommerce_payment_successful_result', array( 'result' => 'success' ), $order->get_id() ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce's filter.
			}
		);
		$stored  = wc_get_order( $order->get_id() );
		$rows    = Ledger::instance()->read( $stored );
		$closure = $this->close_session( $session );

		// Assert.
		$this->assertCount( 1, $rows );
		$this->assertSame( 'webview', $rows[0]['source'] );
		$this->assertSame( $session['register_id'], $rows[0]['register_id'] );
		$this->assertSame( $session['id'], $rows[0]['session_id'] );
		$this->assertSame( '92.9500', $closure['period_sales_total'] );
		$this->assertSame(
			array(
				'cash' => '100.0000',
				'bacs' => '92.9500',
			),
			$closure['expected']
		);
		$this->assertSame( array(), Session_Figures::late_legs( $stored, $closure ) );
	}

	/** Paying at the opening till keeps its sale time and counter. */
	public function test_pay_page_payment_in_the_opening_session_keeps_the_till_entry(): void {
		// Arrange.
		$session = $this->closure_session();
		$order   = $this->create_pos_order( $session );
		$order->set_payment_method( 'pos_card' );
		$order->set_transaction_id( 'ch_opening' );
		$order->update_meta_data( '_wcpos_sale_time', '2026-10-19T08:00:00Z' );
		$order->update_meta_data( '_wcpos_sale_tz', 'UTC' );
		$order->update_meta_data( '_wcpos_sale_counter', '7' );
		$order->save();

		// Act.
		$this->pay_on_link( $order, $session );
		$stored  = wc_get_order( $order->get_id() );
		$rows    = Ledger::instance()->read( $stored );
		$entries = Completion_History::of( $stored )->entries();

		// Assert.
		$this->assertCount( 1, $rows );
		$this->assertSame( '92.95', $rows[0]['amount'] );
		$this->assertSame( $session['register_id'], $rows[0]['register_id'] );
		$this->assertSame( $session['id'], $rows[0]['session_id'] );
		$this->assertCount( 1, $entries );
		$entry = $entries[0];
		$this->assertSame(
			array( $session['register_id'], $session['id'], '2026-10-19T08:00:00Z', 'UTC', '7' ),
			array( $entry['register'], $entry['session'], $entry['sale_time'], $entry['sale_tz'], $entry['counter'] )
		);
	}

	/** A later session takes the sale without the opening till's time or counter. */
	public function test_pay_page_payment_in_a_later_session_names_that_session(): void {
		// Arrange.
		$opened = $this->closure_session();
		$later  = $this->closure_session();
		$order  = $this->create_pos_order( $opened );
		$order->set_payment_method( 'pos_card' );
		$order->set_transaction_id( 'ch_opening' );
		$order->update_meta_data( '_wcpos_sale_time', '2026-10-19T08:00:00Z' );
		$order->update_meta_data( '_wcpos_sale_tz', 'UTC' );
		$order->update_meta_data( '_wcpos_sale_counter', '7' );
		$order->save();

		// Act.
		$this->pay_on_link( $order, $later );
		$stored  = wc_get_order( $order->get_id() );
		$rows    = Ledger::instance()->read( $stored );
		$entries = Completion_History::of( $stored )->entries();

		// Assert.
		$this->assertCount( 1, $rows );
		$this->assertSame( '92.95', $rows[0]['amount'] );
		$this->assertSame( $later['register_id'], $rows[0]['register_id'] );
		$this->assertSame( $later['id'], $rows[0]['session_id'] );
		$this->assertCount( 1, $entries );
		$entry = $entries[0];
		$this->assertSame(
			array( $later['register_id'], $later['id'], null, null, null ),
			array( $entry['register'], $entry['session'], $entry['sale_time'], $entry['sale_tz'], $entry['counter'] )
		);
	}

	/** Paying an invoice on a later link answers the sending session's attempt. */
	public function test_pay_page_payment_of_a_sent_invoice_keeps_the_senders_session(): void {
		// Arrange.
		$till     = $this->closure_session();
		$sender   = $this->closure_session();
		$order    = $this->create_pos_order( $till );
		$attempt  = wp_generate_uuid4();
		$response = $this->submit( $order, $attempt, $sender, 'wcpos_session_sent_test' );
		$this->assertSame( 'sent', $response->get_data()['outcome'] );
		$later = $this->closure_session();

		// Act.
		$this->pay_on_link( wc_get_order( $order->get_id() ), $later );
		$stored = wc_get_order( $order->get_id() );
		$rows   = Ledger::instance()->read( $stored );

		// Assert.
		$this->assertCount( 1, $rows );
		$this->assertSame( $attempt, $rows[0]['id'] );
		$this->assertSame( $sender['register_id'], $rows[0]['register_id'] );
		$this->assertSame( $sender['id'], $rows[0]['session_id'] );
		$this->assertSame( $sender['id'], Completion_History::of( $stored )->latest()['session'] );
	}

	/** A later callback answers the attempt from the session that sent the invoice. */
	public function test_paid_invoice_takes_the_session_that_sent_it(): void {
		// Arrange.
		$till     = $this->closure_session();
		$sender   = $this->closure_session();
		$order    = $this->create_pos_order( $till );
		$attempt  = wp_generate_uuid4();
		$response = $this->submit( $order, $attempt, $sender, 'wcpos_session_sent_test' );
		$this->assertSame( 'sent', $response->get_data()['outcome'] );

		// Act.
		wc_get_order( $order->get_id() )->payment_complete( 'txn_callback' );
		Ledger::flush_all();
		$rows = Ledger::instance()->read( wc_get_order( $order->get_id() ) );

		// Assert.
		$this->assertCount( 1, $rows );
		$this->assertSame( $attempt, $rows[0]['id'] );
		$this->assertSame( $sender['register_id'], $rows[0]['register_id'] );
		$this->assertSame( $sender['id'], $rows[0]['session_id'] );
	}

	/** A refund in the same session leaves the full sale in the sales total. */
	public function test_refunded_gateway_payment_counts_sale_and_refund(): void {
		// Arrange.
		$session  = $this->closure_session();
		$order    = $this->create_pos_order();
		$response = $this->submit( $order, wp_generate_uuid4(), $session );
		$this->assertSame( 'recorded', $response->get_data()['outcome'] );

		// Act.
		$refund = wc_create_refund(
			array(
				'order_id' => $order->get_id(),
				'amount'   => '10.00',
			)
		);
		$this->assertInstanceOf( \WC_Order_Refund::class, $refund );
		$refund->update_meta_data( '_wcpos_session', $session['id'] );
		$refund->save();
		$closure = $this->close_session( $session );

		// Assert.
		$this->assertSame( '92.9500', $closure['period_sales_total'] );
		$this->assertSame( '10.0000', $closure['period_refunds_total'] );
	}

	/** A payment after closure stays visible as a late leg without changing the frozen total. */
	public function test_payment_after_the_session_closed_is_a_late_leg(): void {
		// Arrange.
		$session = $this->closure_session();
		$closure = $this->close_session( $session );
		$this->assertSame( '0.0000', $closure['period_sales_total'] );
		$order = $this->create_pos_order( $session );
		$order->set_payment_method( 'pos_card' );
		$order->save();

		// Act.
		$this->in_pos_request(
			static function () use ( $order ): void {
				do_action( 'woocommerce_before_pay_action', $order ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce's hook.
				wc_get_order( $order->get_id() )->payment_complete( 'ch_late' );
				apply_filters( 'woocommerce_payment_successful_result', array( 'result' => 'success' ), $order->get_id() ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce's filter.
			}
		);
		$stored  = wc_get_order( $order->get_id() );
		$rows    = Ledger::instance()->read( $stored );
		$closure = ( new Closure_Store() )->get( $closure['id'] );

		// Assert.
		$this->assertSame( '0.0000', $closure['period_sales_total'] );
		$this->assertCount( 1, $rows );
		$this->assertSame( $rows, Session_Figures::late_legs( $stored, $closure ) );
	}

	/** Without provenance or a till tuple the row names no register or session. */
	public function test_payment_without_provenance_names_no_session(): void {
		// Arrange.
		$order = $this->create_pos_order();

		// Act.
		$this->submit( $order, wp_generate_uuid4() );
		$rows = Ledger::instance()->read( wc_get_order( $order->get_id() ) );

		// Assert.
		$this->assertCount( 1, $rows );
		$this->assertNull( $rows[0]['register_id'] );
		$this->assertNull( $rows[0]['session_id'] );
	}

	/** The row keeps what the submit said, as the repair path does for it. */
	public function test_gateway_form_payment_without_provenance_ignores_the_till_tuple(): void {
		// Arrange.
		$till  = $this->closure_session();
		$order = $this->create_pos_order( $till );

		// Act.
		$response = $this->submit( $order, wp_generate_uuid4() );
		$rows     = Ledger::instance()->read( wc_get_order( $order->get_id() ) );
		$closure  = $this->close_session( $till );

		// Assert.
		$this->assertSame( 'recorded', $response->get_data()['outcome'] );
		$this->assertCount( 1, $rows );
		$this->assertNull( $rows[0]['register_id'] );
		$this->assertNull( $rows[0]['session_id'] );
		$this->assertSame( '0.0000', $closure['period_sales_total'] );
	}

	/**
	 * Create an open sale with an optional till tuple.
	 *
	 * @param array|null $session Session that opened the order.
	 */
	private function create_pos_order( ?array $session = null ): \WC_Order {
		$order = OrderHelper::create_order();
		$order->set_created_via( 'woocommerce-pos' );
		$order->set_status( 'pos-open' );
		$order->set_total( '92.95' );
		if ( null !== $session ) {
			$order->update_meta_data( '_wcpos_register', $session['register_id'] );
			$order->update_meta_data( '_wcpos_session', $session['id'] );
		}
		$order->save();
		$this->order_ids[] = $order->get_id();
		return $order;
	}

	/**
	 * Submit a gateway form with no fields through the payment route.
	 *
	 * @param \WC_Order  $order   Order being paid.
	 * @param string     $attempt Attempt UUID.
	 * @param array|null $session Session submitting the payment.
	 * @param string     $method  Gateway ID.
	 */
	private function submit( \WC_Order $order, string $attempt, ?array $session = null, string $method = 'wcpos_session_paid_test' ): \WP_REST_Response {
		$body = array(
			'attempt_id' => $attempt,
			'values'     => array(),
		);
		if ( null !== $session ) {
			$body['provenance'] = array(
				'register_id' => $session['register_id'],
				'session_id'  => $session['id'],
			);
		}
		$request = $this->wp_rest_post_request( '/wcpos/v2/orders/' . $order->get_id() . '/payment-methods/' . $method . '/submit' );
		$request->set_body_params( $this->envelope( $order, $body ) );
		return $this->server->dispatch( $request );
	}

	/**
	 * Pay through the link opened by the given session.
	 *
	 * @param \WC_Order $order   Order being paid.
	 * @param array     $session Session on the link.
	 */
	private function pay_on_link( \WC_Order $order, array $session ): void {
		$token = Auth::instance()->generate_access_token( get_user_by( 'id', get_current_user_id() ) );
		$this->assertIsString( $token );
		$get                    = $_GET;
		$_GET['wcpos_register'] = $session['register_id'];
		$_GET['wcpos_session']  = $session['id'];
		$_GET['wcpos_jwt']      = $token;
		try {
			$this->in_pos_request(
				static function () use ( $order ): void {
					do_action( 'woocommerce_before_pay_action', wc_get_order( $order->get_id() ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce's hook.
					wc_get_order( $order->get_id() )->payment_complete();
					apply_filters( 'woocommerce_payment_successful_result', array( 'result' => 'success' ), $order->get_id() ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce's filter.
				}
			);
			Ledger::flush_all();
		} finally {
			$_GET = $get; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- restoring the test environment.
		}
	}

	/**
	 * Run the pay page hooks in a POS request.
	 *
	 * @param callable $callback Gateway payment.
	 */
	private function in_pos_request( callable $callback ): void {
		$previous_query_vars                = $GLOBALS['wp']->query_vars;
		$GLOBALS['wp']->query_vars['wcpos'] = 1;
		try {
			$callback();
		} finally {
			$GLOBALS['wp']->query_vars = $previous_query_vars;
		}
	}

	/**
	 * Close a session with totals derived from stored payments and refunds.
	 *
	 * @param array $session Counting session.
	 */
	private function close_session( array $session ): array {
		$fields = $this->closure_fields( $session );
		unset( $fields['period_sales_total'], $fields['period_refunds_total'], $fields['perpetual_sales_total'], $fields['perpetual_refunds_total'] );
		$closure = ( new Closure_Store() )->create( $fields );
		$this->assertIsArray( $closure );
		return $closure;
	}
}

// phpcs:disable Generic.Files.OneObjectStructurePerFile.MultipleFound -- The fixtures stay with their tests.

/** A gateway that collects the payment at the till. */
class Session_Paid_Test_Gateway extends \WC_Payment_Gateway {
	/** Register the gateway. */
	public function __construct() {
		$this->description = '';
		$this->id          = 'wcpos_session_paid_test';
		$this->title       = 'Paid';
		$this->enabled     = 'yes';
	}

	/**
	 * Take payment through WooCommerce.
	 *
	 * @param int $order_id Order ID.
	 */
	public function process_payment( $order_id ) {
		wc_get_order( $order_id )->payment_complete( 'session-transaction' );
		return array( 'result' => 'success' );
	}
}

/** A gateway that sends an invoice for later payment. */
class Session_Sent_Test_Gateway extends \WC_Payment_Gateway {
	/** Register the gateway. */
	public function __construct() {
		$this->description = '';
		$this->id          = 'wcpos_session_sent_test';
		$this->title       = 'Invoice';
		$this->enabled     = 'yes';
	}

	/**
	 * Leave the order awaiting payment.
	 *
	 * @param int $order_id Order ID.
	 */
	public function process_payment( $order_id ) {
		wc_get_order( $order_id )->update_status( 'pending', 'Invoice sent by gateway' );
		return array( 'result' => 'success' );
	}
}
// phpcs:enable Generic.Files.OneObjectStructurePerFile.MultipleFound
