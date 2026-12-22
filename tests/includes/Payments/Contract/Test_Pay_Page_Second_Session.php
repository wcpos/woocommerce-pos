<?php
/**
 * A sale part paid in one register session and finished on the pay page in the next (wcpos/monorepo#4259).
 *
 * @package WCPOS\WooCommercePOS\Tests\Payments\Contract
 */

namespace WCPOS\WooCommercePOS\Tests\Payments\Contract;

use WCPOS\WooCommercePOS\Payments\Contract\Abstract_Capture_Mode_Handler;
use WCPOS\WooCommercePOS\Payments\Contract\Capture_Mode_Registry;
use WCPOS\WooCommercePOS\Payments\Contract\Completion_History;
use WCPOS\WooCommercePOS\Payments\Contract\Ledger;
use WCPOS\WooCommercePOS\Payments\Contract\Webview_Passthrough;
use WCPOS\WooCommercePOS\Services\Auth;
use WCPOS\WooCommercePOS\Services\Closure_Store;
use WCPOS\WooCommercePOS\Services\Fiscal_Record_Store;
use WCPOS\WooCommercePOS\Services\Session_Figures;
use WCPOS\WooCommercePOS\Tests\API\WCPOS_REST_Unit_Test_Case;
use WCPOS\WooCommercePOS\Tests\Helpers\Ledger_Seed;
use WCPOS\WooCommercePOS\Tests\Helpers\Money_Route_Envelope;
use WCPOS\WooCommercePOS\Tests\Services\Closure_Test_Fixture;

/**
 * Session 1 takes 0.50 of 1.09 in cash and closes; the 0.59 is taken in session 2.
 *
 * Pro ships the `server` and `device` modes. Here a test gateway declares the mode and a test handler
 * stands in for the provider, so these tests cover Free's side only.
 */
class Test_Pay_Page_Second_Session extends WCPOS_REST_Unit_Test_Case {
	use Closure_Test_Fixture {
		tearDown as private closure_tear_down;
	}
	use Money_Route_Envelope;

	private const GATEWAY = 'wcpos_second_session_test';

	/**
	 * Capture mode the test gateway declares; `webview` is what an ordinary gateway resolves to.
	 *
	 * @var string
	 */
	private $mode = 'webview';

	/**
	 * Orders whose fiscal records need cleanup.
	 *
	 * @var int[]
	 */
	private $order_ids = array();

	/** Enable the test gateway before the REST routes are registered. */
	public function setUp(): void {
		add_filter( 'woocommerce_payment_gateways', array( $this, 'gateways' ) );
		add_filter( 'wcpos_payment_method_capture_mode', array( $this, 'mode' ), 10, 2 );
		add_filter( 'option_woocommerce_pos_settings_payment_gateways', array( $this, 'keep_fixture_enabled' ), 20 );
		update_option(
			'woocommerce_pos_settings_payment_gateways',
			array(
				'default_gateway' => 'pos_cash',
				'gateways'        => array(
					'pos_cash'    => array( 'enabled' => true ),
					self::GATEWAY => array( 'enabled' => true ),
				),
			)
		);
		parent::setUp();
		\WC_Payment_Gateways::instance()->init();
		wc_clear_notices();
		Second_Session_Test_Gateway::$calls       = 0;
		Second_Session_Test_Gateway::$transaction = 'second-session-transaction';
		Second_Session_Test_Gateway::$also        = null;
	}

	/** Remove the gateway and its handler, then clean up the committed closure fixtures. */
	public function tearDown(): void {
		remove_filter( 'woocommerce_payment_gateways', array( $this, 'gateways' ) );
		remove_filter( 'wcpos_payment_method_capture_mode', array( $this, 'mode' ), 10 );
		remove_filter( 'option_woocommerce_pos_settings_payment_gateways', array( $this, 'keep_fixture_enabled' ), 20 );
		delete_option( 'woocommerce_pos_settings_payment_gateways' );
		\WC_Payment_Gateways::instance()->init();
		wc_clear_notices();
		$instance = new \ReflectionProperty( Capture_Mode_Registry::class, 'instance' );
		wcpos_tests_reflection_access( $instance );
		$instance->setValue( null, null );
		$this->closure_tear_down();

		global $wpdb;
		foreach ( $this->order_ids as $id ) {
			$wpdb->delete( ( new Fiscal_Record_Store() )->table_name(), array( 'order_id' => $id ) );
		}
		$wpdb->query( 'COMMIT' );
	}

	/**
	 * Register the test gateway.
	 *
	 * @param array $gateways WooCommerce gateways.
	 */
	public function gateways( array $gateways ): array {
		return array_merge( $gateways, array( Second_Session_Test_Gateway::class ) );
	}

	/**
	 * Declare the test gateway's capture mode.
	 *
	 * @param string              $mode    Capture mode.
	 * @param \WC_Payment_Gateway $gateway Gateway.
	 */
	public function mode( $mode, $gateway ): string {
		return self::GATEWAY === $gateway->id ? $this->mode : $mode;
	}

	/**
	 * Re-enable the test gateway after Free's settings filter runs.
	 *
	 * @param mixed $options Gateway settings.
	 * @return mixed
	 */
	public function keep_fixture_enabled( $options ) {
		if ( isset( $options['gateways'][ self::GATEWAY ] ) ) {
			$options['gateways'][ self::GATEWAY ]['enabled'] = true;
		}
		return $options;
	}

	/** An ordinary gateway is refused with nothing changed, and cash then finishes the sale in session 2. */
	public function test_ordinary_gateway_is_refused_and_cash_completes_the_sale_in_the_second_session(): void {
		// Arrange.
		list( $order, $first, $second ) = $this->part_paid_order();
		$part_paid                      = $this->facts( $order, $first, $second );

		// Act.
		$this->pay_on_pay_page( $order, $second );
		$errors = array_column( wc_get_notices( 'error' ), 'notice' );

		// Assert. Refused before the gateway is asked, and nothing moved.
		$this->assertSame(
			array(
				'This sale has a payment recorded at the till. Finish it at the till.',
				'Invalid payment method.', // WooCommerce's own: the gateway is not on this order's list.
			),
			$errors
		);
		$this->assertSame( 0, Second_Session_Test_Gateway::$calls );
		$this->assertSame( $part_paid, $this->facts( $order, $first, $second ) );
		$this->assertSame(
			array(
				'status'     => 'pos-partial',
				'rows'       => array( array( 'pos_cash', '0.50', 'captured', 'session 1' ) ),
				'completion' => null,
				'session 1'  => $this->figures_of( array( 'cash' => '0.5000' ), array( 'cash' => '100.5000' ), false ),
				'session 2'  => $this->figures_of( array(), array( 'cash' => '100.0000' ), false ),
			),
			$part_paid
		);

		// Act. The till takes the rest in cash.
		$response = $this->command(
			$order,
			'',
			array(
				'payment'    => array(
					'id'          => wp_generate_uuid4(),
					'method_id'   => 'pos_cash',
					'amount'      => '0.59',
					'register_id' => $second['register_id'],
					'session_id'  => $second['id'],
				),
				'provenance' => array(
					'register_id' => $second['register_id'],
					'session_id'  => $second['id'],
				),
			)
		);

		// Assert.
		$this->assertContains( $response->get_status(), array( 200, 201 ), (string) wp_json_encode( $response->get_data() ) );
		$this->assertSame( $this->completed_in_second_session( 'pos_cash', 'cash' ), $this->facts( $order, $first, $second ) );
	}

	/** Modes whose gateway may take the balance on the pay page. */
	public static function balance_modes(): array {
		return array(
			'server' => array( 'server' ),
			'device' => array( 'device' ),
		);
	}

	/**
	 * The pay form's gateway takes the balance and marks the sale paid through WooCommerce.
	 *
	 * @dataProvider balance_modes
	 *
	 * @param string $mode Capture mode.
	 */
	public function test_pay_form_balance_belongs_to_the_second_session( string $mode ): void {
		// Arrange.
		$this->use_mode( $mode );
		list( $order, $first, $second ) = $this->part_paid_order();

		// Act.
		$this->pay_on_pay_page( $order, $second );

		// Assert.
		$this->assertSame( array(), wc_get_notices( 'error' ) );
		$this->assertSame( 1, Second_Session_Test_Gateway::$calls );
		$this->assertSame( $this->completed_in_second_session( self::GATEWAY, self::GATEWAY ), $this->facts( $order, $first, $second ) );
	}

	/** How the provider settles the payment, and whether the order names the session that opened it. */
	public static function panel_payments(): array {
		return array(
			'captured on the status poll'                   => array( 'captured', true ),
			'authorized, then captured'                     => array( 'authorized', true ),
			'captured on the status poll, no till on order' => array( 'captured', false ),
		);
	}

	/**
	 * Pro's pay page panel sends the link's register and session on the payment, and no provenance
	 * (woocommerce-pos-pro assets/js/order-pay-panel.js).
	 *
	 * @dataProvider panel_payments
	 *
	 * @param string $poll    Status the provider answers the poll with.
	 * @param bool   $stamped Whether the order carries session 1's till meta.
	 */
	public function test_pay_page_panel_balance_belongs_to_the_second_session( string $poll, bool $stamped ): void {
		// Arrange.
		$this->use_mode( 'server' );
		Second_Session_Test_Handler::$poll = $poll;
		list( $order, $first, $second )    = $this->part_paid_order( $stamped );
		$id                                = wp_generate_uuid4();

		// Act.
		$intent = $this->command(
			$order,
			'/' . $id . '/intent',
			array(
				'payment' => array(
					'id'            => $id,
					'method_id'     => self::GATEWAY,
					'amount'        => '0.59',
					'register_id'   => $second['register_id'],
					'session_id'    => $second['id'],
					'currency'      => $order->get_currency(),
					'source'        => 'webview',
					'capture_mode'  => 'server',
					'provider_refs' => array( 'reader' => 'reader-1' ),
				),
				'context' => array( 'reader' => 'reader-1' ),
			)
		);
		$this->assertSame( 200, $intent->get_status(), (string) wp_json_encode( $intent->get_data() ) );
		$status = $this->server->dispatch( $this->wp_rest_get_request( '/wcpos/v2/orders/' . $order->get_id() . '/payments/' . $id . '/status' ) );
		$this->assertSame( 200, $status->get_status(), (string) wp_json_encode( $status->get_data() ) );
		if ( 'authorized' === $poll ) {
			$capture = $this->command( $order, '/' . $id . '/capture', array( 'context' => array() ) );
			$this->assertSame( 200, $capture->get_status(), (string) wp_json_encode( $capture->get_data() ) );
		}

		// Assert.
		$this->assertSame( $this->completed_in_second_session( self::GATEWAY, self::GATEWAY ), $this->facts( $order, $first, $second ) );
	}

	/** Repeating the callback before the gateway returns counts the balance once. */
	public function test_pay_form_callback_repeated_in_the_request_records_one_payment(): void {
		// Arrange.
		$this->use_mode( 'server' );
		list( $order, $first, $second )    = $this->part_paid_order();
		Second_Session_Test_Gateway::$also = static function ( $order_id ): void {
			do_action( 'woocommerce_payment_complete', $order_id ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce's hook.
		};

		// Act.
		$this->pay_on_pay_page( $order, $second );

		// Assert.
		$this->assertSame( $this->completed_in_second_session( self::GATEWAY, self::GATEWAY ), $this->facts( $order, $first, $second ) );
		$this->assertCount( 1, Completion_History::of( wc_get_order( $order->get_id() ) )->entries() );
	}

	/** A callback after the pay page closes counts the balance once. */
	public function test_pay_form_callback_in_a_later_request_records_one_payment(): void {
		// Arrange.
		$this->use_mode( 'server' );
		list( $order, $first, $second ) = $this->part_paid_order();

		// Act.
		$this->pay_on_pay_page( $order, $second );
		do_action( 'woocommerce_before_pay_action', null ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce's hook.
		do_action( 'woocommerce_payment_complete', $order->get_id() ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce's hook.
		Ledger::flush_all();

		// Assert.
		$this->assertSame( $this->completed_in_second_session( self::GATEWAY, self::GATEWAY ), $this->facts( $order, $first, $second ) );
		$this->assertCount( 1, Completion_History::of( wc_get_order( $order->get_id() ) )->entries() );
	}

	/**
	 * The link must name both a register and a session to override the order's till.
	 *
	 * @dataProvider invalid_links
	 *
	 * @param string      $field Session field to replace.
	 * @param string|null $value Missing or invalid id.
	 */
	public function test_pay_form_balance_without_a_valid_link_falls_back_to_the_order_till( string $field, $value ): void {
		// Arrange.
		$this->use_mode( 'server' );
		list( $order, $first, $second ) = $this->part_paid_order();

		// Act.
		$this->pay_on_pay_page( $order, array_merge( $second, array( $field => $value ) ) );
		$facts = $this->facts( $order, $first, $second );

		// Assert.
		$this->assertSame(
			array(
				array( 'pos_cash', '0.50', 'captured', 'session 1' ),
				array( self::GATEWAY, '0.59', 'captured', 'session 1' ),
			),
			$facts['rows']
		);
		$this->assertSame( 'session 1', $facts['completion'] );
	}

	/** Links missing a valid register or session. */
	public static function invalid_links(): array {
		return array(
			'no session'       => array( 'id', null ),
			'invalid session'  => array( 'id', 'not-a-uuid' ),
			'no register'      => array( 'register_id', null ),
			'invalid register' => array( 'register_id', 'not-a-uuid' ),
		);
	}

	/**
	 * Without a valid cashier token the link cannot choose the session, also when it carries the wcpos marker (wcpos/monorepo#4259).
	 *
	 * @dataProvider links_without_a_cashier
	 *
	 * @param string $link   Session named by the link.
	 * @param int    $marker Value of the wcpos marker in the request; 0 sends none.
	 * @param string $token  Cashier token in the link, an empty string sends none.
	 */
	public function test_pay_form_without_a_valid_cashier_token_ignores_the_links_till( string $link, int $marker, string $token ): void {
		// Arrange.
		$this->use_mode( 'server' );
		list( $order, $first, $second ) = $this->part_paid_order();
		$links                          = array(
			'open'    => $second,
			'closed'  => $this->closure_session( null, 'closed' ),
			'unknown' => array(
				'register_id' => wp_generate_uuid4(),
				'id'          => wp_generate_uuid4(),
			),
		);

		// Act.
		$this->pay_on_pay_page( $order, $links[ $link ], $marker, $token );
		$facts = $this->facts( $order, $first, $second );

		// Assert.
		$this->assertSame( 1, Second_Session_Test_Gateway::$calls );
		$this->assertSame(
			array(
				array( 'pos_cash', '0.50', 'captured', 'session 1' ),
				array( self::GATEWAY, '0.59', 'captured', 'session 1' ),
			),
			$facts['rows']
		);
		$this->assertSame( 'session 1', $facts['completion'] );
		$this->assertSame( $this->figures_of( array(), array( 'cash' => '100.0000' ), false ), $facts['session 2'] );
	}

	/** Pay links without a valid cashier token. */
	public static function links_without_a_cashier(): array {
		return array(
			'ordinary link, open session'                       => array( 'open', 0, '' ),
			'ordinary link, closed session of another register' => array( 'closed', 0, '' ),
			'ordinary link, session that does not exist'        => array( 'unknown', 0, '' ),
			'marked link without a token'                       => array( 'open', 1, '' ),
			'link with another marker value, without a token'   => array( 'open', 2, '' ),
			'marked link with a token that is not valid'        => array( 'open', 1, 'not-a-token' ),
		);
	}

	/** A pending payment leaves no balance for the pay form to record. */
	public function test_pay_form_records_nothing_while_another_payment_is_pending(): void {
		// Arrange.
		$this->use_mode( 'server' );
		list( $order, $first, $second ) = $this->part_paid_order();
		$pending                        = array(
			'id'           => wp_generate_uuid4(),
			'method_id'    => self::GATEWAY,
			'kind'         => 'card',
			'capture_mode' => 'server',
			'source'       => 'webview',
			'amount'       => '0.59',
			'currency'     => $order->get_currency(),
			'status'       => 'pending',
			'register_id'  => $second['register_id'],
			'session_id'   => $second['id'],
		);
		Ledger_Seed::rows( $order, array( $pending ), false );

		// Act.
		$this->pay_on_pay_page( $order, $second );

		// Assert.
		$this->assertSame( array( 'captured', 'pending' ), array_column( Ledger::instance()->read( wc_get_order( $order->get_id() ) ), 'status' ) );
	}

	/** The gateway records the balance before the deferred callback runs. */
	public function test_pay_form_records_nothing_when_the_payment_is_already_in_the_ledger(): void {
		// Arrange.
		$this->use_mode( 'server' );
		list( $order, $first, $second )    = $this->part_paid_order();
		Second_Session_Test_Gateway::$also = static function ( $order_id ) use ( $second ): void {
			$paid = wc_get_order( $order_id );
			Ledger::instance()->adopt(
				$paid,
				Webview_Passthrough::row(
					$paid,
					array(
						'amount'        => '0.59',
						'register_id'   => $second['register_id'],
						'session_id'    => $second['id'],
						'provider_refs' => array( 'charge' => 'panel-charge' ),
					)
				)
			);
		};

		// Act.
		$this->pay_on_pay_page( $order, $second );

		// Assert.
		$this->assertSame( $this->completed_in_second_session( self::GATEWAY, self::GATEWAY )['rows'], $this->facts( $order, $first, $second )['rows'] );
	}

	/** The previous method's transaction id stays on the order when the gateway returns none. */
	public function test_pay_form_payment_is_recorded_when_another_method_holds_the_same_reference(): void {
		// Arrange.
		$this->use_mode( 'server' );
		$first    = $this->closure_session( null, 'open' );
		$order    = $this->unpaid_order( $first );
		$captured = array(
			'id'            => wp_generate_uuid4(),
			'method_id'     => 'other_card',
			'kind'          => 'card',
			'capture_mode'  => 'server',
			'source'        => 'server',
			'amount'        => '0.50',
			'currency'      => $order->get_currency(),
			'status'        => 'captured',
			'register_id'   => $first['register_id'],
			'session_id'    => $first['id'],
			'provider_refs' => array( 'transaction_id' => 'first-tx' ),
		);
		Ledger_Seed::rows( $order, array( $captured ), false );
		$order->set_transaction_id( 'first-tx' );
		$order->save();
		$second = $this->closure_session( null, 'open' );

		$transaction = Second_Session_Test_Gateway::$transaction;
		Second_Session_Test_Gateway::$transaction = '';
		try {
			// Act.
			$this->pay_on_pay_page( $order, $second );
		} finally {
			Second_Session_Test_Gateway::$transaction = $transaction;
		}

		// Assert.
		$rows = Ledger::instance()->read( wc_get_order( $order->get_id() ) );
		$this->assertSame(
			array( 'other_card 0.50', self::GATEWAY . ' 0.59' ),
			array_map( static fn( $row ) => $row['method_id'] . ' ' . $row['amount'], $rows )
		);
		$this->assertSame( $second['id'], $rows[1]['session_id'] );
	}

	/** A failed first attempt to build the row preserves the paying session. */
	public function test_pay_form_balance_whose_row_was_lost_is_recorded_in_the_second_session(): void {
		// Arrange.
		$this->use_mode( 'server' );
		list( $order, $first, $second ) = $this->part_paid_order();
		$reads                          = 0;
		$thrown                         = 0;
		$crash                          = static function ( $total, $paying ) use ( $order, &$reads, &$thrown ) {
			if ( $paying->get_id() !== $order->get_id() ) {
				return $total;
			}
			foreach ( debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS ) as $frame ) {
				if ( 'mint' === ( $frame['function'] ?? '' ) && 2 === ++$reads ) {
					++$thrown;
					throw new \RuntimeException( 'total unavailable' );
				}
			}
			return $total;
		};
		add_filter( 'wcpos_logging', '__return_false' );
		add_filter( 'woocommerce_order_get_total', $crash, 10, 2 );
		try {
			// Act.
			$this->pay_on_pay_page( $order, $second );
		} finally {
			remove_filter( 'woocommerce_order_get_total', $crash, 10 );
			remove_filter( 'wcpos_logging', '__return_false' );
		}

		// Assert.
		$this->assertSame( 1, $thrown );
		$this->assertSame( $this->completed_in_second_session( self::GATEWAY, self::GATEWAY ), $this->facts( $order, $first, $second ) );
	}

	/** Each completion names the session that took its last payment. */
	public function test_reopened_sale_paid_again_on_the_pay_page_belongs_to_the_later_session(): void {
		// Arrange.
		$this->use_mode( 'server' );
		list( $order, $first, $second ) = $this->part_paid_order();
		$this->pay_on_pay_page( $order, $second );
		$order                                    = $this->reopen_with_a_fee( $order );
		$third                                    = $this->closure_session( null, 'open' );
		Second_Session_Test_Gateway::$transaction = 'third-session-transaction';

		// Act.
		$this->pay_on_pay_page( $order, $third );
		$stored = wc_get_order( $order->get_id() );
		$rows   = Ledger::instance()->read( $stored );

		// Assert.
		$this->assertSame( array( '0.50', '0.59', '1.00' ), array_column( $rows, 'amount' ) );
		$this->assertSame( array( $first['id'], $second['id'], $third['id'] ), array_column( $rows, 'session_id' ) );
		$this->assertSame( array( $second['id'], $third['id'] ), array_column( Completion_History::of( $stored )->entries(), 'session' ) );
	}

	/** A payment without a session leaves the items with the session that completed the sale. */
	public function test_reopened_sale_paid_without_a_session_keeps_its_items_in_the_session_that_completed_it(): void {
		// Arrange.
		$this->use_mode( 'server' );
		$session = $this->closure_session( null, 'open' );

		// Act.
		$order = $this->completed_then_paid_without_a_session( $session );
		$rows  = Ledger::instance()->read( $order );

		// Assert.
		$this->assertSame( array( '1.09', '1.00' ), array_column( $rows, 'amount' ) );
		$this->assertSame( array( $session['id'], null ), array_column( $rows, 'session_id' ) );
		$this->assertSame( array( $session['id'], null ), array_column( Completion_History::of( $order )->entries(), 'session' ) );
		$this->assertSame(
			$this->figures_of( array( 'cash' => '1.0900' ), array( 'cash' => '101.0900' ), true ),
			$this->figures( $session )
		);
	}

	/** Completing the sale again in a later session moves the items there. */
	public function test_reopened_sale_completed_in_a_later_session_takes_its_items_there(): void {
		// Arrange.
		$this->use_mode( 'server' );
		$session = $this->closure_session( null, 'open' );
		$order   = $this->completed_then_paid_without_a_session( $session );
		$later   = $this->closure_session( null, 'open' );
		$order   = $this->reopen_with_a_fee( $order );
		$order->set_total( '3.09' );
		$order->save();

		// Act.
		$this->take_cash( $order, $later, '1.00' );
		$stored = wc_get_order( $order->get_id() );

		// Assert.
		$this->assertSame(
			array( $session['id'], null, $later['id'] ),
			array_column( Completion_History::of( $stored )->entries(), 'session' )
		);
		$this->assertSame(
			array_merge(
				$this->figures_of( array( 'cash' => '1.0900' ), array( 'cash' => '101.0900' ), false ),
				array( 'sales' => 1 )
			),
			$this->figures( $session )
		);
		$this->assertSame(
			$this->figures_of( array( 'cash' => '1.0000' ), array( 'cash' => '101.0000' ), true ),
			$this->figures( $later )
		);
	}

	/** Known limit, no completion names a session. */
	public function test_part_paid_sale_finished_without_a_session_gives_its_items_to_none(): void {
		// Arrange.
		$this->use_mode( 'server' );
		list( $order, $first, $second ) = $this->part_paid_order( false );

		// Act.
		$this->pay_on_pay_page( $order, $second, 1, '' );
		$stored = wc_get_order( $order->get_id() );

		// Assert.
		$this->assertSame( array( null ), array_column( Completion_History::of( $stored )->entries(), 'session' ) );
		$this->assertSame(
			$this->figures_of( array( 'cash' => '0.5000' ), array( 'cash' => '100.5000' ), false ),
			$this->figures( $first )
		);
		$this->assertSame(
			$this->figures_of( array(), array( 'cash' => '100.0000' ), false ),
			$this->figures( $second )
		);
	}

	/** Repeating the old transaction cannot pay the new fee. */
	public function test_reopened_sale_answered_with_a_recorded_transaction_records_nothing(): void {
		// Arrange.
		$this->use_mode( 'server' );
		list( $order, $first, $second ) = $this->part_paid_order();
		$this->pay_on_pay_page( $order, $second );
		$order = $this->reopen_with_a_fee( $order );
		$third = $this->closure_session( null, 'open' );

		// Act.
		$this->pay_on_pay_page( $order, $third );
		$rows = Ledger::instance()->read( wc_get_order( $order->get_id() ) );

		// Assert.
		$this->assertSame( array( '0.50', '0.59' ), array_column( $rows, 'amount' ) );
	}

	/** A fully covered sale has no balance to record. */
	public function test_pay_form_records_nothing_when_the_ledger_already_covers_the_sale(): void {
		// Arrange.
		$this->use_mode( 'server' );
		list( $order, $first, $second ) = $this->part_paid_order();
		$captured                       = array(
			'id'           => wp_generate_uuid4(),
			'method_id'    => self::GATEWAY,
			'kind'         => 'card',
			'capture_mode' => 'server',
			'source'       => 'webview',
			'amount'       => '0.59',
			'currency'     => $order->get_currency(),
			'status'       => 'captured',
			'register_id'  => $second['register_id'],
			'session_id'   => $second['id'],
		);
		Ledger_Seed::rows( $order, array( $captured ), false );

		// Act.
		$this->pay_on_pay_page( $order, $second );

		// Assert.
		$this->assertSame( array( '0.50', '0.59' ), array_column( Ledger::instance()->read( wc_get_order( $order->get_id() ) ), 'amount' ) );
	}

	/** A voided payment leaves the balance due in the second session. */
	public function test_pay_form_balance_is_recorded_next_to_a_voided_payment(): void {
		// Arrange.
		$this->use_mode( 'server' );
		list( $order, $first, $second ) = $this->part_paid_order();
		$voided                         = array(
			'id'           => wp_generate_uuid4(),
			'method_id'    => self::GATEWAY,
			'kind'         => 'card',
			'capture_mode' => 'server',
			'source'       => 'webview',
			'amount'       => '0.59',
			'currency'     => $order->get_currency(),
			'status'       => 'voided',
			'register_id'  => $second['register_id'],
			'session_id'   => $second['id'],
		);
		Ledger_Seed::rows( $order, array( $voided ), false );

		// Act.
		$this->pay_on_pay_page( $order, $second );
		$rows = Ledger::instance()->read( wc_get_order( $order->get_id() ) );

		// Assert.
		$this->assertSame( array( 'captured', 'voided', 'captured' ), array_column( $rows, 'status' ) );
		$this->assertSame( array( '0.50', '0.59', '0.59' ), array_column( $rows, 'amount' ) );
		$this->assertSame( $second['id'], $rows[2]['session_id'] );
	}

	/** A payment recorded while the pay form builds its row counts once. */
	public function test_pay_form_records_nothing_when_the_payment_lands_in_the_ledger_while_the_row_is_built(): void {
		// Arrange.
		$this->use_mode( 'server' );
		list( $order, $first, $second ) = $this->part_paid_order();
		$captured                       = array(
			'id'           => wp_generate_uuid4(),
			'method_id'    => self::GATEWAY,
			'kind'         => 'card',
			'capture_mode' => 'server',
			'source'       => 'webview',
			'amount'       => '0.59',
			'currency'     => $order->get_currency(),
			'status'       => 'captured',
			'register_id'  => $second['register_id'],
			'session_id'   => $second['id'],
		);
		$reads                          = 0;
		$seeded                         = 0;
		$seed                           = static function ( $total, $paying ) use ( $order, $captured, &$reads, &$seeded ) {
			if ( $seeded || $paying->get_id() !== $order->get_id() ) {
				return $total;
			}
			foreach ( debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS ) as $frame ) {
				if ( 'mint' === ( $frame['function'] ?? '' ) && 2 === ++$reads ) {
					++$seeded;
					Ledger_Seed::rows( wc_get_order( $order->get_id() ), array( $captured ), false );
					break;
				}
			}
			return $total;
		};
		add_filter( 'woocommerce_order_get_total', $seed, 10, 2 );
		try {
			// Act.
			$this->pay_on_pay_page( $order, $second );
		} finally {
			remove_filter( 'woocommerce_order_get_total', $seed, 10 );
		}

		// Assert.
		$this->assertSame( 1, $seeded );
		$this->assertSame( array( '0.50', '0.59' ), array_column( Ledger::instance()->read( wc_get_order( $order->get_id() ) ), 'amount' ) );
	}

	/** Another method's payment arrives after the gateway has charged the full order total. */
	public function test_pay_form_payment_is_recorded_when_another_methods_payment_lands_meanwhile(): void {
		// Arrange.
		$this->use_mode( 'server' );
		$session  = $this->closure_session( null, 'open' );
		$order    = $this->unpaid_order( $session );
		$captured = array(
			'id'            => wp_generate_uuid4(),
			'method_id'     => 'other_card',
			'kind'          => 'card',
			'capture_mode'  => 'webview',
			'source'        => 'webview',
			'amount'        => '0.50',
			'currency'      => $order->get_currency(),
			'status'        => 'captured',
			'register_id'   => $session['register_id'],
			'session_id'    => $session['id'],
			'provider_refs' => array( 'transaction_id' => 'other-tx' ),
		);
		$reads    = 0;
		$seeded   = 0;
		$seed     = static function ( $total, $paying ) use ( $order, $captured, &$reads, &$seeded ) {
			if ( $seeded || $paying->get_id() !== $order->get_id() ) {
				return $total;
			}
			foreach ( debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS ) as $frame ) {
				if ( 'mint' === ( $frame['function'] ?? '' ) && 2 === ++$reads ) {
					++$seeded;
					Ledger_Seed::rows( wc_get_order( $order->get_id() ), array( $captured ), false );
					break;
				}
			}
			return $total;
		};
		add_filter( 'woocommerce_order_get_total', $seed, 10, 2 );
		try {
			// Act.
			$this->pay_on_pay_page( $order, $session );
		} finally {
			remove_filter( 'woocommerce_order_get_total', $seed, 10 );
		}

		// Assert.
		$this->assertSame( 1, $seeded );
		$rows = Ledger::instance()->read( wc_get_order( $order->get_id() ) );
		$this->assertSame(
			array( 'other_card 0.50', self::GATEWAY . ' 1.09' ),
			array_map( static fn( $row ) => $row['method_id'] . ' ' . $row['amount'], $rows )
		);
	}

	/** The pay form's till and balance apply only to the order being paid. */
	public function test_another_order_completed_while_the_pay_form_is_open_keeps_its_own_till_and_total(): void {
		// Arrange.
		$this->use_mode( 'server' );
		list( $order, $first, $second ) = $this->part_paid_order();
		$other                          = wc_create_order();
		$other->set_created_via( 'woocommerce-pos' );
		$other->set_status( 'pos-open' );
		$other->set_total( '5.00' );
		$other->set_payment_method( self::GATEWAY );
		$other->update_meta_data( '_wcpos_register', $first['register_id'] );
		$other->update_meta_data( '_wcpos_session', $first['id'] );
		$other->save();
		$this->order_ids[]                 = $other->get_id();
		Second_Session_Test_Gateway::$also = static function ( $order_id ) use ( $order, $other ): void {
			if ( $order->get_id() === $order_id ) {
				wc_get_order( $other->get_id() )->payment_complete( 'other-transaction' );
			}
		};

		// Act.
		$this->pay_on_pay_page( $order, $second );

		// Assert.
		$rows = Ledger::instance()->read( wc_get_order( $other->get_id() ) );
		$this->assertCount( 1, $rows );
		$this->assertSame(
			array( '5.00', $first['register_id'], $first['id'] ),
			array( $rows[0]['amount'], $rows[0]['register_id'], $rows[0]['session_id'] )
		);
		$this->assertSame( array( '0.50', '0.59' ), array_column( Ledger::instance()->read( wc_get_order( $order->get_id() ) ), 'amount' ) );
	}

	/**
	 * Reopen a paid sale and add 1.00 to its balance.
	 *
	 * @param \WC_Order $order Paid order.
	 */
	private function reopen_with_a_fee( \WC_Order $order ): \WC_Order {
		wc_get_order( $order->get_id() )->update_status( 'pos-open' );
		$order = wc_get_order( $order->get_id() );
		$fee   = new \WC_Order_Item_Fee();
		$fee->set_name( 'Late fee' );
		$fee->set_total( '1.00' );
		$order->add_item( $fee );
		$order->set_total( '2.09' );
		$order->save();
		return wc_get_order( $order->get_id() );
	}

	/**
	 * Take cash at the till.
	 *
	 * @param \WC_Order $order   Order to pay.
	 * @param array     $session Session taking the payment.
	 * @param string    $amount  Cash amount.
	 */
	private function take_cash( \WC_Order $order, array $session, string $amount ): void {
		$response = $this->command(
			$order,
			'',
			array(
				'payment'    => array(
					'id'          => wp_generate_uuid4(),
					'method_id'   => 'pos_cash',
					'amount'      => $amount,
					'register_id' => $session['register_id'],
					'session_id'  => $session['id'],
				),
				'provenance' => array(
					'register_id' => $session['register_id'],
					'session_id'  => $session['id'],
				),
			)
		);
		$this->assertContains( $response->get_status(), array( 200, 201 ), (string) wp_json_encode( $response->get_data() ) );
	}

	/**
	 * Complete a sale in cash, then pay the new fee without a session.
	 *
	 * @param array $session Session taking the cash.
	 */
	private function completed_then_paid_without_a_session( array $session ): \WC_Order {
		$order = $this->unpaid_order( $session, false );
		// A till's order names its register from the start, its session only at the completing press.
		$order->update_meta_data( '_wcpos_register', $session['register_id'] );
		$order->save();
		$this->take_cash( $order, $session, '1.09' );
		$order = $this->reopen_with_a_fee( $order );
		$this->pay_on_pay_page( $order, $session, 1, '' );
		return wc_get_order( $order->get_id() );
	}

	/**
	 * Declare the gateway's mode and register the handler Pro would.
	 *
	 * @param string $mode Capture mode.
	 */
	private function use_mode( string $mode ): void {
		$this->mode = $mode;
		Capture_Mode_Registry::instance()->register( $mode, Second_Session_Test_Handler::class );
	}

	/**
	 * A 1.09 sale (0.10 tax, one item) before any payment.
	 *
	 * @param array $first   Session that opened the order.
	 * @param bool  $stamped Whether the order carries the opening till's meta.
	 */
	private function unpaid_order( array $first, bool $stamped = true ): \WC_Order {
		$order = wc_create_order();
		$order->set_created_via( 'woocommerce-pos' );
		$order->set_status( 'pos-open' );
		$item = new \WC_Order_Item_Product();
		$item->set_name( 'Split payment item' );
		$item->set_quantity( 1 );
		$item->set_subtotal( '0.99' );
		$item->set_total( '0.99' );
		$item->set_taxes(
			array(
				'subtotal' => array( 1 => '0.10' ),
				'total'    => array( 1 => '0.10' ),
			)
		);
		$order->add_item( $item );
		$tax = new \WC_Order_Item_Tax();
		$tax->set_rate_id( 1 );
		$tax->set_label( 'VAT 10%' );
		$tax->set_rate_percent( '10' );
		$tax->set_tax_total( '0.10' );
		$order->add_item( $tax );
		$order->set_cart_tax( '0.10' );
		$order->set_total( '1.09' );
		if ( $stamped ) {
			$order->update_meta_data( '_wcpos_register', $first['register_id'] );
			$order->update_meta_data( '_wcpos_session', $first['id'] );
		}
		$order->save();
		$this->order_ids[] = $order->get_id();

		return $order;
	}

	/**
	 * A 1.09 sale opened in session 1 with 0.50 cash taken there. Session 1 is closed.
	 *
	 * @param bool $stamped Whether the order carries session 1's till meta, as a till's order does.
	 * @return array Order, session 1, session 2.
	 */
	private function part_paid_order( bool $stamped = true ): array {
		$first = $this->closure_session();
		$order = $this->unpaid_order( $first, $stamped );

		$row = Ledger::instance()->record(
			$order,
			array(
				'id'          => wp_generate_uuid4(),
				'method_id'   => 'pos_cash',
				'amount'      => '0.50',
				'register_id' => $first['register_id'],
				'session_id'  => $first['id'],
			)
		);
		$this->assertIsArray( $row );

		$fields = $this->closure_fields( $first );
		unset( $fields['period_sales_total'], $fields['period_refunds_total'], $fields['perpetual_sales_total'], $fields['perpetual_refunds_total'] );
		$closure = ( new Closure_Store() )->create( $fields );
		$this->assertIsArray( $closure );
		$this->assertSame( '0.5000', $closure['period_sales_total'] );

		return array( wc_get_order( $order->get_id() ), $first, $this->closure_session( null, 'open' ) );
	}

	/**
	 * POST WooCommerce's pay form at the link the till opens in session 2.
	 *
	 * @param \WC_Order $order  Order.
	 * @param array     $second Session the till is in.
	 * @param int       $marker Value of the wcpos marker in the request; 0 sends none.
	 * @param ?string   $token  Cashier token in the link; null mints a valid one for the current user, an empty string sends none.
	 */
	private function pay_on_pay_page( \WC_Order $order, array $second, int $marker = 1, ?string $token = null ): void {
		$user       = get_current_user_id();
		$query_vars = $GLOBALS['wp']->query_vars;
		$get        = $_GET;
		$post       = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Test fixture; the form carries its nonce.
		$request    = $_REQUEST;
		$level      = ob_get_level();
		if ( null === $token ) {
			$token = Auth::instance()->generate_access_token( get_user_by( 'id', $user ) );
			$this->assertIsString( $token );
		}
		wp_set_current_user( $order->get_customer_id() );
		if ( $marker ) {
			$GLOBALS['wp']->query_vars['wcpos'] = $marker;
		} else {
			unset( $GLOBALS['wp']->query_vars['wcpos'] );
		}
		$GLOBALS['wp']->query_vars['order-pay'] = $order->get_id();
		$link                                   = array(
			'pay_for_order'  => 'true',
			'key'            => $order->get_order_key(),
			'wcpos_register' => $second['register_id'],
			'wcpos_session'  => $second['id'],
		);
		if ( '' !== $token ) {
			$link['wcpos_jwt'] = $token;
		}
		$form                                   = array(
			'woocommerce_pay'       => '1',
			'payment_method'        => self::GATEWAY,
			'woocommerce-pay-nonce' => wp_create_nonce( 'woocommerce-pay' ),
		);
		$_GET                                   = array_merge( $_GET, $link );
		$_POST                                  = array_merge( $_POST, $form ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Test fixture; the form carries its nonce.
		$_REQUEST                               = array_merge( $_REQUEST, $link, $form );

		try {
			\WC_Form_Handler::pay_action();
			Ledger::flush_all(); // Production's shutdown: the deferred row and completion are written here.
		} finally {
			while ( ob_get_level() > $level ) {
				ob_end_clean();
			}
			$GLOBALS['wp']->query_vars = $query_vars;
			$_GET                      = $get;
			$_POST                     = $post;
			$_REQUEST                  = $request;
			wp_set_current_user( $user );
		}
	}

	/**
	 * POST a money command under the order's payments route.
	 *
	 * @param \WC_Order $order Order.
	 * @param string    $path  Path below `/payments`.
	 * @param array     $body  Command body.
	 */
	private function command( \WC_Order $order, string $path, array $body ): \WP_REST_Response {
		$request = $this->wp_rest_post_request( '/wcpos/v2/orders/' . $order->get_id() . '/payments' . $path );
		$request->set_body_params( $this->envelope( $order, $body ) );
		return $this->server->dispatch( $request );
	}

	/**
	 * What the order and both sessions hold, with session ids named.
	 *
	 * @param \WC_Order $order  Order.
	 * @param array     $first  Session 1.
	 * @param array     $second Session 2.
	 */
	private function facts( \WC_Order $order, array $first, array $second ): array {
		$stored = wc_get_order( $order->get_id() );
		$names  = array(
			$first['id']  => 'session 1',
			$second['id'] => 'session 2',
		);
		$latest = Completion_History::of( $stored )->latest();
		return array(
			'status'     => $stored->get_status(),
			'rows'       => array_map(
				static fn( $row ) => array( $row['method_id'], $row['amount'], $row['status'], $names[ $row['session_id'] ] ?? $row['session_id'] ),
				Ledger::instance()->read( $stored )
			),
			'completion' => null === $latest ? null : ( $names[ $latest['session'] ] ?? $latest['session'] ),
			'session 1'  => $this->figures( $first ),
			'session 2'  => $this->figures( $second ),
		);
	}

	/**
	 * A session's figures.
	 *
	 * @param array $session Session row.
	 */
	private function figures( array $session ): array {
		$figures = Session_Figures::for_session( $session );
		return array(
			'takings'  => array_map( static fn( $method ) => $method['sales'], $figures->payment_methods() ),
			'expected' => $figures->expected(),
			'tax'      => array_column( $figures->tax_rates(), 'tax' ),
			'items'    => $figures->items_sold(),
			'sales'    => $figures->sales_count(),
		);
	}

	/**
	 * Expected figures; the tax, the item and the sale go together.
	 *
	 * @param array $takings  Sales by payment method.
	 * @param array $expected Expected balances; each drawer starts with a float of 100.
	 * @param bool  $sale     Whether the session completed the sale.
	 */
	private function figures_of( array $takings, array $expected, bool $sale ): array {
		return array(
			'takings'  => $takings,
			'expected' => $expected,
			'tax'      => $sale ? array( '0.1000' ) : array(),
			'items'    => $sale ? '1' : '0',
			'sales'    => $sale ? 1 : 0,
		);
	}

	/**
	 * Session 1 keeps its 0.50; session 2 has the 0.59 and the sale.
	 *
	 * @param string $method_id Method that took the 0.59.
	 * @param string $key       Its key in the figures.
	 */
	private function completed_in_second_session( string $method_id, string $key ): array {
		return array(
			'status'     => 'completed',
			'rows'       => array(
				array( 'pos_cash', '0.50', 'captured', 'session 1' ),
				array( $method_id, '0.59', 'captured', 'session 2' ),
			),
			'completion' => 'session 2',
			'session 1'  => $this->figures_of( array( 'cash' => '0.5000' ), array( 'cash' => '100.5000' ), false ),
			'session 2'  => $this->figures_of(
				array( $key => '0.5900' ),
				'cash' === $key ? array( 'cash' => '100.5900' ) : array(
					'cash' => '100.0000',
					$key   => '0.5900',
				),
				true
			),
		);
	}
}

// phpcs:disable Generic.Files.OneObjectStructurePerFile.MultipleFound -- The fixtures stay with their tests.

/** A gateway that charges on the pay form and marks the order paid through WooCommerce. */
class Second_Session_Test_Gateway extends \WC_Payment_Gateway {
	/**
	 * Calls to process_payment().
	 *
	 * @var int
	 */
	public static $calls = 0;

	/**
	 * Transaction the gateway answers with.
	 *
	 * @var string
	 */
	public static $transaction = 'second-session-transaction';

	/**
	 * Runs with the order id after the payment, inside process_payment().
	 *
	 * @var callable|null
	 */
	public static $also = null;

	/** Register the gateway. */
	public function __construct() {
		$this->description  = '';
		$this->id           = 'wcpos_second_session_test';
		$this->method_title = 'Second session';
		$this->title        = 'Second session';
		$this->enabled      = 'yes';
	}

	/**
	 * Take payment through WooCommerce.
	 *
	 * @param int $order_id Order ID.
	 */
	public function process_payment( $order_id ) {
		++self::$calls;
		wc_get_order( $order_id )->payment_complete( self::$transaction );
		if ( self::$also ) {
			( self::$also )( $order_id );
		}
		return array( 'result' => 'failure' ); // WooCommerce's success branch redirects and exits.
	}
}

/** Stands in for Pro's server and device handlers. */
class Second_Session_Test_Handler extends Abstract_Capture_Mode_Handler {
	/**
	 * Status the provider answers a poll with.
	 *
	 * @var string
	 */
	public static $poll = 'captured';

	/**
	 * Describe only the pay page flag.
	 *
	 * @param \WC_Payment_Gateway $gateway Gateway.
	 */
	public function describe( \WC_Payment_Gateway $gateway ): array {
		return array( 'capture' => array( 'webview_available' => true ) );
	}

	/**
	 * Leave the payment pending at the reader.
	 *
	 * @param array $row     Payment row.
	 * @param array $context Provider context.
	 */
	public function intent( array $row, array $context ) {
		return $row;
	}

	/**
	 * Answer the poll.
	 *
	 * @param array $row Payment row.
	 */
	public function status( array $row ) {
		return array( 'status' => self::$poll );
	}

	/**
	 * Confirm the capture.
	 *
	 * @param array $row     Payment row.
	 * @param array $context Provider context.
	 */
	public function capture( array $row, array $context ) {
		return array( 'status' => 'captured' );
	}
}
// phpcs:enable Generic.Files.OneObjectStructurePerFile.MultipleFound
