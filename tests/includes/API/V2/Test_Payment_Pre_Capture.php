<?php
/**
 * Pre-capture veto tests on the locked money routes.
 *
 * @package WCPOS\WooCommercePOS\Tests\API\V2
 */

namespace WCPOS\WooCommercePOS\Tests\API\V2;

use Automattic\WooCommerce\RestApi\UnitTests\Helpers\OrderHelper;
use WCPOS\WooCommercePOS\Logger;
use WCPOS\WooCommercePOS\Payments\Contract\Capture_Mode_Registry;
use WCPOS\WooCommercePOS\Payments\Contract\Command_Log;
use WCPOS\WooCommercePOS\Payments\Contract\Ledger;
use WCPOS\WooCommercePOS\Payments\Contract\Ledger_Persistence_Exception;
use WCPOS\WooCommercePOS\Payments\Contract\Payment_Veto;
use WCPOS\WooCommercePOS\Tests\API\WCPOS_REST_Unit_Test_Case;
use WCPOS\WooCommercePOS\Tests\Helpers\Ledger_Seed;
use WCPOS\WooCommercePOS\Tests\Helpers\Money_Route_Envelope;
use WP_Error;

/** Exercises the veto through real payment commands. */
class Test_Payment_Pre_Capture extends WCPOS_REST_Unit_Test_Case {
	use Money_Route_Envelope;

	/** @var array Filter calls, in order. */
	private array $calls = array();

	/** @var array Captured log messages. */
	private array $logged_messages = array();

	/** @var array Log levels indexed by message. */
	private array $logged_levels = array();

	/** @var \Closure Log capture removed in tearDown. */
	private $log_filter;

	/** Capture log attempts without writing to disk. */
	public function setUp(): void {
		parent::setUp();
		Veto_Route_Handler::$intents  = 0;
		Veto_Route_Handler::$captures = 0;
		Veto_Route_Handler::$status = null;
		Veto_Route_Handler::$status_calls = 0;
		Veto_Provider_Handler::$provider_status_calls = 0;
		Logger::reset_dedup_state();
		$this->logged_messages = array();
		$this->logged_levels   = array();
		$this->log_filter      = function ( $should_log, $message ) {
			$this->logged_messages[] = $message;
			$this->logged_levels[]   = Logger::$log_level;
			return false;
		};
		add_filter( 'wcpos_logging', $this->log_filter, 10, 2 );
	}

	/** Release the log capture. */
	public function tearDown(): void {
		remove_filter( 'wcpos_logging', $this->log_filter, 10 );
		Logger::reset_dedup_state();
		parent::tearDown();
	}

	/** A refused record returns the current order and the cashier-readable error. */
	public function test_pre_capture_record_refused_returns_current_state_without_writing(): void {
		$order  = $this->create_pos_order();
		$before = $this->snapshot( $order );
		$this->refuse( array( 'record' ) );

		$response = $this->record( $order, $this->payment( 'pos_cash', '50.00' ) );

		$this->assert_veto( $response );
		$answer = $response->get_data();
		$data   = $answer['data'];
		$this->assertSame( 'Refused for the test.', $answer['message'] );
		$this->assertSame( $this->current_revision( $order ), $data['currentRevision'] );
		$this->assertIsArray( $data['current'] );
		$this->assertSame( $order->get_id(), $data['current']['id'] );
		$this->assertSame( Ledger::instance()->summary( wc_get_order( $order->get_id() ) ), $data['order'] );
		$this->assertArrayNotHasKey( 'detail', $data );
		$this->assertSame( $before, $this->snapshot( $order ) );
		$this->assert_call( $order, 'record', 5000, 'pos_cash' );
	}

	/** A veto stops the intent before the provider sees it. */
	public function test_pre_capture_intent_refused_never_calls_provider(): void {
		$this->use_route_handler();
		$order   = $this->create_pos_order();
		$payment = $this->payment( 'pos_cash', '92.95' );
		$before  = $this->snapshot( $order );
		$this->refuse( array( 'intent' ) );

		$response = $this->command( $this->payment_path( $order, $payment['id'] ) . '/intent', $this->envelope( $order, array( 'payment' => $payment, 'context' => array( 'reader' => 'reader-1' ) ) ) );

		$this->assert_veto( $response );
		$this->assertSame( $before, $this->snapshot( $order ) );
		$this->assertSame( 0, Veto_Route_Handler::$intents );
		$this->assert_call( $order, 'intent', 9295, 'pos_cash' );
	}

	/** A veto stops a gateway submit without recording its attempt. */
	public function test_pre_capture_submit_refused_leaves_storage_unchanged(): void {
		$order  = $this->create_pos_order();
		$before = $this->snapshot( $order );
		$this->refuse( array( 'submit' ) );

		$response = $this->submit( $order, 'a3e555f4-a844-4418-819a-a5dd60fe334c', array(), 'pos_cash' );

		$this->assert_veto( $response );
		$this->assertSame( $before, $this->snapshot( $order ) );
		$this->assert_call( $order, 'submit', null, 'pos_cash' );
	}

	/** R7: a refused capture leaves the intent available to void. */
	public function test_pre_capture_pending_capture_refused_leaves_row_voidable(): void {
		$this->use_route_handler();
		$order   = $this->create_pos_order();
		$payment = $this->intended( $order, '92.95' );
		$before  = $this->snapshot_without_mark( $order );
		$this->refuse( array( 'capture' ) );

		$response = $this->command( $this->payment_path( $order, strtoupper( $payment['id'] ) ) . '/capture', $this->envelope( $order ) );

		$this->assert_veto( $response );
		$this->assertSame( $before, $this->snapshot_without_mark( $order ) );
		$this->assertSame( 'pending', $this->stored_row( $order->get_id(), $payment['id'] )['status'] );
		$this->assertSame( 0, Veto_Route_Handler::$captures );
		$this->assert_call( $order, 'capture', 9295, 'pos_cash' );
		remove_all_filters( 'wcpos_payment_pre_capture' );
		$this->assertSame( 200, $this->void( $order, $payment['id'] )->get_status() );
		$this->assertSame( 'voided', $this->stored_row( $order->get_id(), $payment['id'] )['status'] );
	}

	/** R7: a refused capture preserves an authorization too. */
	public function test_pre_capture_authorized_capture_refused_leaves_row_voidable(): void {
		$this->use_route_handler();
		$order = $this->create_pos_order();
		$row   = array(
			'id'           => 'a3e555f4-a844-4418-819a-a5dd60fe334c',
			'method_id'    => 'pos_cash',
			'kind'         => 'cash',
			'capture_mode' => 'veto_route',
			'amount'       => '92.95',
			'status'       => 'authorized',
		);
		Ledger_Seed::rows( $order, array( $row ), false );
		$before = $this->snapshot_without_mark( $order );
		$this->refuse( array( 'capture' ) );

		$response = $this->command( $this->payment_path( $order, $row['id'] ) . '/capture', $this->envelope( $order ) );

		$this->assert_veto( $response );
		$this->assertSame( $before, $this->snapshot_without_mark( $order ) );
		$this->assertSame( 'authorized', $this->stored_row( $order->get_id(), $row['id'] )['status'] );
		$this->assertSame( 0, Veto_Route_Handler::$captures );
		remove_all_filters( 'wcpos_payment_pre_capture' );
		$this->assertSame( 200, $this->void( $order, $row['id'] )->get_status() );
		$this->assertSame( 'voided', $this->stored_row( $order->get_id(), $row['id'] )['status'] );
	}

	public function test_pre_capture_refused_capture_marks_row(): void {
		// Arrange.
		$this->use_route_handler();
		$order   = $this->create_pos_order();
		$payment = $this->intended( $order, '92.95' );
		$this->refuse( array( 'capture' ), 'wcpos_test_refused', 'Refused for the test.', array( 'detail' => array( 'coupon' => 'SAVE10' ) ) );

		// Act.
		$response = $this->command( $this->payment_path( $order, $payment['id'] ) . '/capture', $this->envelope( $order ) );

		// Assert.
		$this->assert_veto( $response );
		$row  = $this->stored_row( $order->get_id(), $payment['id'] );
		$mark = $row['capture_veto'];
		$this->assertSame( 'wcpos_test_refused', $mark['code'] );
		$this->assertSame( 'Refused for the test.', $mark['message'] );
		$this->assertSame( array( 'coupon' => 'SAVE10' ), $mark['detail'] );
		$this->assertNotFalse( strtotime( $mark['at'] ) );
		$this->assertSame( 'pending', $row['status'] );
		$this->assertSame( 0, Veto_Route_Handler::$captures );
		remove_all_filters( 'wcpos_payment_pre_capture' );
	}

	public function test_pre_capture_unencodable_detail_marks_row_without_detail(): void {
		// Arrange.
		$this->use_route_handler();
		$order    = $this->create_pos_order();
		$captured = array(
			'id'           => wp_generate_uuid4(),
			'method_id'    => 'pos_cash',
			'kind'         => 'cash',
			'capture_mode' => 'veto_route',
			'amount'       => '10.00',
			'status'       => 'captured',
		);
		Ledger_Seed::rows( $order, array( $captured ), false );
		$payment = $this->intended( $order, '82.95' );
		$before  = $this->stored_row( $order->get_id(), $captured['id'] );
		$this->refuse( array( 'capture' ), 'wcpos_test_refused', 'Refused for the test.', array( 'detail' => array( 'ratio' => NAN ) ) );

		// Act.
		$response = $this->command( $this->payment_path( $order, $payment['id'] ) . '/capture', $this->envelope( $order ) );

		// Assert.
		$this->assert_veto( $response );
		$this->assertSame( 'wcpos_test_refused', $response->get_data()['code'] );
		$row  = $this->stored_row( $order->get_id(), $payment['id'] );
		$mark = $row['capture_veto'];
		$this->assertSame( 'wcpos_test_refused', $mark['code'] );
		$this->assertSame( 'Refused for the test.', $mark['message'] );
		$this->assertNotFalse( strtotime( $mark['at'] ) );
		$this->assertArrayNotHasKey( 'detail', $mark );
		$this->assertSame( 'pending', $row['status'] );
		$other = $this->stored_row( $order->get_id(), $captured['id'] );
		$this->assertSame( 'captured', $other['status'] );
		$this->assertSame( $before, $other );
		$this->assertSame( 0, Veto_Route_Handler::$captures );
		remove_all_filters( 'wcpos_payment_pre_capture' );
	}

	public function test_pre_capture_ledger_refuses_rows_it_cannot_encode(): void {
		// Arrange.
		$this->use_route_handler();
		$order    = $this->create_pos_order();
		$captured = array(
			'id'           => wp_generate_uuid4(),
			'method_id'    => 'pos_cash',
			'kind'         => 'cash',
			'capture_mode' => 'veto_route',
			'amount'       => '10.00',
			'status'       => 'captured',
		);
		$pending  = array(
			'id'           => wp_generate_uuid4(),
			'method_id'    => 'pos_cash',
			'kind'         => 'cash',
			'capture_mode' => 'veto_route',
			'amount'       => '82.95',
			'status'       => 'pending',
		);
		Ledger_Seed::rows( $order, array( $captured, $pending ), false );
		$before = $this->stored_meta( $order->get_id(), Ledger::META_KEY );

		// Act.
		$thrown = null;
		try {
			Ledger::instance()->mark_capture_veto(
				wc_get_order( $order->get_id() ),
				$pending['id'],
				array(
					'code'    => 'wcpos_test_refused',
					'message' => 'Refused.',
					'at'      => gmdate( 'c' ),
					'detail'  => array( 'ratio' => NAN ),
				)
			);
		} catch ( Ledger_Persistence_Exception $e ) {
			$thrown = $e;
		}

		// Assert.
		$this->assertInstanceOf( Ledger_Persistence_Exception::class, $thrown );
		$this->assertSame( $before, $this->stored_meta( $order->get_id(), Ledger::META_KEY ) );
		$this->assertArrayNotHasKey( 'capture_veto', $this->stored_row( $order->get_id(), $pending['id'] ) );
	}

	/** @dataProvider later_capture_callbacks */
	public function test_pre_capture_marked_row_refuses_a_later_capture( bool $allowing_callback ): void {
		// Arrange.
		$this->use_route_handler();
		$order   = $this->create_pos_order();
		$payment = $this->intended( $order, '92.95' );
		$path    = $this->payment_path( $order, $payment['id'] ) . '/capture';
		$this->refuse( array( 'capture' ), 'wcpos_test_refused', 'Refused for the test.', array( 'detail' => array( 'coupon' => 'SAVE10' ) ) );
		$first = $this->command( $path, $this->envelope( $order ) );
		$this->assert_veto( $first );
		remove_all_filters( 'wcpos_payment_pre_capture' );
		$calls = array();
		if ( $allowing_callback ) {
			add_filter( 'wcpos_payment_pre_capture', static function ( $veto ) use ( &$calls ) {
				$calls[] = $veto;
				return $veto;
			} );
		}

		// Act.
		$second = $this->command( $path, $this->envelope( $order, array( 'revision' => $first->get_data()['data']['currentRevision'] ) ) );

		// Assert.
		$this->assert_veto( $second );
		$this->assertSame( $first->get_data()['message'], $second->get_data()['message'] );
		$this->assertSame( array( 'coupon' => 'SAVE10' ), $second->get_data()['data']['detail'] );
		$this->assertSame( array(), $calls );
		$this->assertSame( 0, Veto_Route_Handler::$captures );
		$this->assertSame( 'pending', $this->stored_row( $order->get_id(), $payment['id'] )['status'] );
		$this->assertSame( 2, Veto_Route_Handler::$status_calls );
		remove_all_filters( 'wcpos_payment_pre_capture' );
	}

	public static function later_capture_callbacks(): array {
		return array( 'no callback' => array( false ), 'allowing callback' => array( true ) );
	}

	public function test_pre_capture_marked_authorized_row_refuses_capture(): void {
		// Arrange.
		$this->use_route_handler();
		$order = $this->create_pos_order();
		$row   = array(
			'id'           => wp_generate_uuid4(),
			'method_id'    => 'pos_cash',
			'kind'         => 'cash',
			'capture_mode' => 'veto_route',
			'amount'       => '92.95',
			'status'       => 'authorized',
		);
		Ledger_Seed::rows( $order, array( $row ), false );
		$path = $this->payment_path( $order, $row['id'] ) . '/capture';
		$this->refuse( array( 'capture' ) );
		$this->assert_veto( $this->command( $path, $this->envelope( $order ) ) );
		remove_all_filters( 'wcpos_payment_pre_capture' );

		// Act.
		$response = $this->command( $path, $this->envelope( $order ) );

		// Assert.
		$this->assert_veto( $response );
		$this->assertSame( 0, Veto_Route_Handler::$captures );
		$this->assertSame( 'authorized', $this->stored_row( $order->get_id(), $row['id'] )['status'] );
		remove_all_filters( 'wcpos_payment_pre_capture' );
	}

	public function test_pre_capture_mark_writer_skips_closed_and_marked_rows(): void {
		// Arrange.
		$this->use_route_handler();
		$order  = $this->create_pos_order();
		$voided = array(
			'id'           => wp_generate_uuid4(),
			'method_id'    => 'pos_cash',
			'kind'         => 'cash',
			'capture_mode' => 'veto_route',
			'amount'       => '50.00',
			'status'       => 'voided',
		);
		$marked = array(
			'id'           => wp_generate_uuid4(),
			'method_id'    => 'pos_cash',
			'kind'         => 'cash',
			'capture_mode' => 'veto_route',
			'amount'       => '42.95',
			'status'       => 'authorized',
			'capture_veto' => array(
				'code'    => 'wcpos_first',
				'message' => 'First.',
				'at'      => '2026-11-29T00:00:00+00:00',
			),
		);
		Ledger_Seed::rows( $order, array( $voided, $marked ), false );

		// Act.
		$fresh  = wc_get_order( $order->get_id() );
		$second = array(
			'code'    => 'wcpos_second',
			'message' => 'Second.',
			'at'      => gmdate( 'c' ),
		);
		Ledger::instance()->mark_capture_veto( $fresh, $voided['id'], $second );
		Ledger::instance()->mark_capture_veto( $fresh, $marked['id'], $second );

		// Assert.
		$this->assertArrayNotHasKey( 'capture_veto', $this->stored_row( $order->get_id(), $voided['id'] ) );
		$stored = $this->stored_row( $order->get_id(), $marked['id'] );
		$this->assertSame( 'wcpos_first', $stored['capture_veto']['code'] );
		$this->assertSame( 'First.', $stored['capture_veto']['message'] );
	}

	public function test_pre_capture_marked_row_capture_runs_when_provider_holds_money(): void {
		// Arrange.
		$this->use_route_handler();
		$order   = $this->create_pos_order();
		$payment = $this->intended( $order, '92.95' );
		$path    = $this->payment_path( $order, $payment['id'] ) . '/capture';
		$this->refuse( array( 'capture' ) );
		$this->assert_veto( $this->command( $path, $this->envelope( $order ) ) );
		remove_all_filters( 'wcpos_payment_pre_capture' );
		Veto_Route_Handler::$status = 'captured';

		// Act.
		$response = $this->command( $path, $this->envelope( $order ) );

		// Assert.
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 1, Veto_Route_Handler::$captures );
		$this->assertSame( 'captured', $this->stored_row( $order->get_id(), $payment['id'] )['status'] );
		remove_all_filters( 'wcpos_payment_pre_capture' );
	}

	public function test_pre_capture_marked_row_voids_then_capture_is_not_vetoed(): void {
		// Arrange.
		$this->use_route_handler();
		$order   = $this->create_pos_order();
		$payment = $this->intended( $order, '92.95' );
		$path    = $this->payment_path( $order, $payment['id'] ) . '/capture';
		$this->refuse( array( 'capture' ) );
		$this->assert_veto( $this->command( $path, $this->envelope( $order ) ) );
		remove_all_filters( 'wcpos_payment_pre_capture' );

		// Act.
		$void = $this->void( $order, $payment['id'] );
		$response = $this->command( $path, $this->envelope( $order ) );

		// Assert.
		$this->assertSame( 200, $void->get_status() );
		$this->assertSame( 'voided', $this->stored_row( $order->get_id(), $payment['id'] )['status'] );
		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( 'wcpos_invalid_transition', $response->get_data()['code'] );
		$this->assertSame( 0, Veto_Route_Handler::$captures );
		remove_all_filters( 'wcpos_payment_pre_capture' );
	}

	public function test_pre_capture_capture_without_refusal_leaves_no_mark(): void {
		$this->use_route_handler();
		foreach ( array( false, true ) as $with_callback ) {
			// Arrange.
			$order   = $this->create_pos_order();
			$payment = $this->intended( $order, '92.95' );
			if ( $with_callback ) {
				add_filter( 'wcpos_payment_pre_capture', static fn( $veto ) => $veto );
			}

			// Act.
			$response = $this->command( $this->payment_path( $order, $payment['id'] ) . '/capture', $this->envelope( $order ) );

			// Assert.
			$this->assertSame( 200, $response->get_status() );
			$this->assertArrayNotHasKey( 'capture_veto', $this->stored_row( $order->get_id(), $payment['id'] ) );
		}
		remove_all_filters( 'wcpos_payment_pre_capture' );
	}

	/** @dataProvider malformed_marks */
	public function test_pre_capture_malformed_mark_is_ignored( $mark ): void {
		// Arrange.
		$this->use_route_handler();
		$order = $this->create_pos_order();
		$row   = array(
			'id'           => wp_generate_uuid4(),
			'method_id'    => 'pos_cash',
			'kind'         => 'cash',
			'capture_mode' => 'veto_route',
			'amount'       => '92.95',
			'status'       => 'authorized',
			'capture_veto' => $mark,
		);
		Ledger_Seed::rows( $order, array( $row ), false );

		// Act.
		$response = $this->command( $this->payment_path( $order, $row['id'] ) . '/capture', $this->envelope( $order ) );

		// Assert.
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 1, Veto_Route_Handler::$captures );
		$this->assertSame( 'captured', $this->stored_row( $order->get_id(), $row['id'] )['status'] );
	}

	public static function malformed_marks(): array {
		return array(
			'string'       => array( 'yes' ),
			'empty array'  => array( array() ),
			'empty code'   => array( array( 'code' => '', 'message' => 'x' ) ),
			'numeric code' => array( array( 'code' => 5, 'message' => 'x' ) ),
			'no message'   => array( array( 'code' => 'wcpos_test_refused' ) ),
		);
	}

	public function test_pre_capture_other_kinds_never_mark(): void {
		// Arrange.
		$this->use_route_handler();
		$order   = $this->create_pos_order();
		$payment = $this->payment( 'pos_cash', '92.95' );
		$this->refuse( array( 'intent' ) );

		// Act.
		$intent = $this->command( $this->payment_path( $order, $payment['id'] ) . '/intent', $this->envelope( $order, array( 'payment' => $payment, 'context' => array( 'reader' => 'reader-1' ) ) ) );

		// Assert.
		$this->assert_veto( $intent );
		$this->assertArrayNotHasKey( 'capture_veto', $this->stored_row( $order->get_id(), $payment['id'] ) ?? array() );
		remove_all_filters( 'wcpos_payment_pre_capture' );

		// Arrange.
		$pending = $this->intended( $order, '92.95' );
		$this->refuse( array( 'record', 'submit', 'close' ) );

		// Act.
		$record = $this->record( $order, $payment );
		$submit = $this->submit( $order, wp_generate_uuid4(), array(), 'pos_cash' );
		$close  = $this->close( $order );

		// Assert.
		$this->assert_veto( $record );
		$this->assert_veto( $submit );
		$this->assert_veto( $close );
		$this->assertArrayNotHasKey( 'capture_veto', $this->stored_row( $order->get_id(), $pending['id'] ) );
		remove_all_filters( 'wcpos_payment_pre_capture' );
	}

	public function test_pre_capture_order_push_keeps_capture_veto(): void {
		// Arrange.
		$this->use_route_handler();
		$order   = $this->create_pos_order();
		$payment = $this->intended( $order, '92.95' );
		$this->refuse( array( 'capture' ) );
		$this->assert_veto( $this->command( $this->payment_path( $order, $payment['id'] ) . '/capture', $this->envelope( $order ) ) );
		remove_all_filters( 'wcpos_payment_pre_capture' );

		// Act.
		$pushed = wc_get_order( $order->get_id() );
		$raw    = $pushed->get_meta( Ledger::META_KEY, true );
		$value  = is_string( $raw ) ? json_decode( $raw, true ) : $raw;
		unset( $value['payments'][0]['capture_veto'] );
		$pushed->update_meta_data( Ledger::META_KEY, wp_json_encode( $value ) );
		$pushed->save();

		// Assert.
		$this->assertSame( 'wcpos_test_refused', $this->stored_row( $order->get_id(), $payment['id'] )['capture_veto']['code'] );
		remove_all_filters( 'wcpos_payment_pre_capture' );
	}

	public function test_pre_capture_order_push_cannot_add_capture_veto(): void {
		// Arrange.
		$this->use_route_handler();
		$order   = $this->create_pos_order();
		$payment = $this->intended( $order, '92.95' );
		$pushed  = wc_get_order( $order->get_id() );
		$raw     = $pushed->get_meta( Ledger::META_KEY, true );
		$value   = is_string( $raw ) ? json_decode( $raw, true ) : $raw;
		$value['payments'][0]['capture_veto'] = array( 'code' => 'wcpos_test_refused', 'message' => 'x', 'at' => gmdate( 'c' ) );

		// Act.
		$new = new \WC_Order();
		foreach ( array( $pushed, $new ) as $target ) {
			$target->update_meta_data( Ledger::META_KEY, wp_json_encode( $value ) );
			$target->save();
		}

		// Assert.
		$this->assertArrayNotHasKey( 'capture_veto', $this->stored_row( $new->get_id(), $payment['id'] ) );
		$this->assertArrayNotHasKey( 'capture_veto', $this->stored_row( $order->get_id(), $payment['id'] ) );
		$this->assertSame( 200, $this->command( $this->payment_path( $order, $payment['id'] ) . '/capture', $this->envelope( $order ) )->get_status() );
	}

	public function test_pre_capture_detail_too_deep_to_read_back_leaves_ledger_readable(): void {
		// Arrange.
		$this->use_route_handler();
		$order    = $this->create_pos_order();
		$captured = array(
			'id'           => wp_generate_uuid4(),
			'method_id'    => 'pos_cash',
			'kind'         => 'cash',
			'capture_mode' => 'veto_route',
			'amount'       => '10.00',
			'status'       => 'captured',
		);
		Ledger_Seed::rows( $order, array( $captured ), false );
		$payment = $this->intended( $order, '82.95' );
		$before  = $this->stored_meta( $order->get_id(), Ledger::META_KEY );
		$detail  = 'x';
		for ( $i = 0; $i < 508; $i++ ) {
			$detail = array( $detail );
		}
		$this->refuse( array( 'capture' ), 'wcpos_test_refused', 'Refused for the test.', array( 'detail' => $detail ) );

		// Act.
		$response = $this->command( $this->payment_path( $order, $payment['id'] ) . '/capture', $this->envelope( $order ) );

		// Assert.
		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( 'woo_rxdb_sync_record_locked', $response->get_data()['code'] );
		$this->assertSame( $before, $this->stored_meta( $order->get_id(), Ledger::META_KEY ) );
		$this->assertSame( 'captured', $this->stored_row( $order->get_id(), $captured['id'] )['status'] );
		$this->assertArrayNotHasKey( 'capture_veto', $this->stored_row( $order->get_id(), $payment['id'] ) );
		$this->assertSame( 0, Veto_Route_Handler::$captures );
		remove_all_filters( 'wcpos_payment_pre_capture' );
	}

	public function test_pre_capture_order_push_cannot_drop_a_marked_row(): void {
		// Arrange.
		$this->use_route_handler();
		$order   = $this->create_pos_order();
		$payment = $this->intended( $order, '92.95' );
		$path    = $this->payment_path( $order, $payment['id'] ) . '/capture';
		$this->refuse( array( 'capture' ) );
		$first = $this->command( $path, $this->envelope( $order ) );
		$this->assert_veto( $first );
		remove_all_filters( 'wcpos_payment_pre_capture' );

		// Act: omit the marked row.
		$pushed = wc_get_order( $order->get_id() );
		$raw    = $pushed->get_meta( Ledger::META_KEY, true );
		$value  = is_string( $raw ) ? json_decode( $raw, true ) : $raw;
		$marked = $value['payments'][0];
		unset( $value['payments'][0] );
		$value['payments'] = array_values( $value['payments'] );
		$pushed->update_meta_data( Ledger::META_KEY, wp_json_encode( $value ) );
		$pushed->save();

		// Assert.
		$this->assertSame( 'wcpos_test_refused', $this->stored_row( $order->get_id(), $payment['id'] )['capture_veto']['code'] );

		// Act: re-add the row without its mark.
		$pushed = wc_get_order( $order->get_id() );
		$raw    = $pushed->get_meta( Ledger::META_KEY, true );
		$value  = is_string( $raw ) ? json_decode( $raw, true ) : $raw;
		unset( $value['payments'][0], $marked['capture_veto'] );
		$value['payments'][] = $marked;
		$value['payments']   = array_values( $value['payments'] );
		$pushed->update_meta_data( Ledger::META_KEY, wp_json_encode( $value ) );
		$pushed->save();

		// Assert.
		$this->assertSame( 'wcpos_test_refused', $this->stored_row( $order->get_id(), $payment['id'] )['capture_veto']['code'] );
		$fresh = $this->command( $path, $this->envelope( $order ) );
		$this->assert_veto( $fresh );
		$response = $this->command( $path, $this->envelope( $order, array( 'revision' => $fresh->get_data()['data']['currentRevision'] ) ) );
		$this->assert_veto( $response );
		$this->assertSame( 0, Veto_Route_Handler::$captures );
		remove_all_filters( 'wcpos_payment_pre_capture' );
	}

	public function test_pre_capture_order_push_drops_an_unmarked_open_row(): void {
		// Arrange.
		$this->use_route_handler();
		$order   = $this->create_pos_order();
		$payment = $this->intended( $order, '92.95' );

		// Act.
		$pushed = wc_get_order( $order->get_id() );
		$raw    = $pushed->get_meta( Ledger::META_KEY, true );
		$value  = is_string( $raw ) ? json_decode( $raw, true ) : $raw;
		unset( $value['payments'][0] );
		$value['payments'] = array_values( $value['payments'] );
		$pushed->update_meta_data( Ledger::META_KEY, wp_json_encode( $value ) );
		$pushed->save();

		// Assert.
		$this->assertNull( $this->stored_row( $order->get_id(), $payment['id'] ) );
		remove_all_filters( 'wcpos_payment_pre_capture' );
	}

	public function test_pre_capture_order_push_drops_a_voided_marked_row(): void {
		// Arrange.
		$this->use_route_handler();
		$order   = $this->create_pos_order();
		$payment = $this->intended( $order, '92.95' );
		$path    = $this->payment_path( $order, $payment['id'] ) . '/capture';
		$this->refuse( array( 'capture' ) );
		$this->assert_veto( $this->command( $path, $this->envelope( $order ) ) );
		remove_all_filters( 'wcpos_payment_pre_capture' );
		$void = $this->void( $order, $payment['id'] );
		$this->assertSame( 200, $void->get_status() );
		$row = $this->stored_row( $order->get_id(), $payment['id'] );
		$this->assertSame( 'voided', $row['status'] );
		$this->assertSame( 'wcpos_test_refused', $row['capture_veto']['code'] );

		// Act.
		$pushed = wc_get_order( $order->get_id() );
		$raw    = $pushed->get_meta( Ledger::META_KEY, true );
		$value  = is_string( $raw ) ? json_decode( $raw, true ) : $raw;
		unset( $value['payments'][0] );
		$value['payments'] = array_values( $value['payments'] );
		$pushed->update_meta_data( Ledger::META_KEY, wp_json_encode( $value ) );
		$pushed->save();

		// Assert.
		$this->assertNull( $this->stored_row( $order->get_id(), $payment['id'] ) );
		remove_all_filters( 'wcpos_payment_pre_capture' );
	}

	/** @dataProvider marked_open_row_pushes */
	public function test_pre_capture_order_push_keeps_a_marked_open_row( string $status, string $push ): void {
		// Arrange.
		$this->use_route_handler();
		$order = $this->create_pos_order();
		$row   = array(
			'id'           => wp_generate_uuid4(),
			'method_id'    => 'pos_cash',
			'kind'         => 'cash',
			'capture_mode' => 'veto_route',
			'amount'       => '92.95',
			'status'       => $status,
		);
		Ledger_Seed::rows( $order, array( $row ), false );
		$path = $this->payment_path( $order, $row['id'] ) . '/capture';
		$this->refuse( array( 'capture' ) );
		$this->assert_veto( $this->command( $path, $this->envelope( $order ) ) );
		remove_all_filters( 'wcpos_payment_pre_capture' );
		$this->assertSame( 'wcpos_test_refused', $this->stored_row( $order->get_id(), $row['id'] )['capture_veto']['code'] );

		// Act.
		$this->push_ledger( $order, $push );

		// Assert.
		$stored = $this->stored_row( $order->get_id(), $row['id'] );
		$this->assertNotNull( $stored );
		$this->assertSame( $status, $stored['status'] );
		$this->assertSame( 'wcpos_test_refused', $stored['capture_veto']['code'] );
		$this->assertSame( array( 'pos_cash' ), array_values( wp_list_pluck( wc_get_order( $order->get_id() )->get_meta( Ledger::INDEX_META_KEY, false ), 'value' ) ) );
		$this->assert_veto( $this->command( $path, $this->envelope( $order ) ) );
		$this->assertSame( 0, Veto_Route_Handler::$captures );
		$this->assertSame( $status, $this->stored_row( $order->get_id(), $row['id'] )['status'] );
		remove_all_filters( 'wcpos_payment_pre_capture' );
	}

	public static function marked_open_row_pushes(): array {
		return array(
			'pending, omit'           => array( 'pending', 'omit' ),
			'pending, delete'         => array( 'pending', 'delete' ),
			'pending, undecodable'    => array( 'pending', 'undecodable' ),
			'authorized, omit'        => array( 'authorized', 'omit' ),
			'authorized, delete'      => array( 'authorized', 'delete' ),
			'authorized, undecodable' => array( 'authorized', 'undecodable' ),
		);
	}

	/** @dataProvider unkept_open_row_pushes */
	public function test_pre_capture_order_push_drops_an_open_row_without_a_valid_mark( $mark, string $push ): void {
		// Arrange.
		$this->use_route_handler();
		$order = $this->create_pos_order();
		$row   = array(
			'id'           => wp_generate_uuid4(),
			'method_id'    => 'pos_cash',
			'kind'         => 'cash',
			'capture_mode' => 'veto_route',
			'amount'       => '92.95',
			'status'       => 'authorized',
		);
		if ( null !== $mark ) {
			$row['capture_veto'] = $mark;
		}
		Ledger_Seed::rows( $order, array( $row ), false );
		if ( null !== $mark ) {
			$this->assertSame( $mark, $this->stored_row( $order->get_id(), $row['id'] )['capture_veto'] );
		}

		// Act.
		$this->push_ledger( $order, $push );

		// Assert.
		$this->assertNull( $this->stored_row( $order->get_id(), $row['id'] ) );
	}

	public static function unkept_open_row_pushes(): array {
		$malformed = array( 'code' => '', 'message' => 'Refused.' );
		return array(
			'no mark, omit'          => array( null, 'omit' ),
			'no mark, delete'        => array( null, 'delete' ),
			'no mark, undecodable'   => array( null, 'undecodable' ),
			'malformed mark, omit'   => array( $malformed, 'omit' ),
			'malformed mark, delete' => array( $malformed, 'delete' ),
		);
	}

	private function push_ledger( \WC_Order $order, string $push ): void {
		$pushed = wc_get_order( $order->get_id() );
		if ( 'omit' === $push ) {
			$raw   = $pushed->get_meta( Ledger::META_KEY, true );
			$value = is_string( $raw ) ? json_decode( $raw, true ) : $raw;
			unset( $value['payments'][0] );
			$value['payments'] = array_values( $value['payments'] );
			$pushed->update_meta_data( Ledger::META_KEY, wp_json_encode( $value ) );
		} elseif ( 'delete' === $push ) {
			$pushed->delete_meta_data( Ledger::META_KEY );
		} elseif ( 'undecodable' === $push ) {
			$pushed->update_meta_data( Ledger::META_KEY, '{"schema":2,"payments":[]}' );
		}
		$pushed->save();
	}

	public function test_pre_capture_mark_stores_the_mapped_code(): void {
		// Arrange.
		$this->use_route_handler();
		$order   = $this->create_pos_order();
		$payment = $this->intended( $order, '92.95' );
		$path    = $this->payment_path( $order, $payment['id'] ) . '/capture';
		$this->refuse( array( 'capture' ), 'wcpos_revision_stale', 'Refused for the test.' );

		// Act.
		$first = $this->command( $path, $this->envelope( $order ) );

		// Assert.
		$this->assert_veto( $first, 'wcpos_payment_vetoed' );
		$this->assertSame( 'wcpos_payment_vetoed', $this->stored_row( $order->get_id(), $payment['id'] )['capture_veto']['code'] );
		remove_all_filters( 'wcpos_payment_pre_capture' );
		$second = $this->command( $path, $this->envelope( $order, array( 'revision' => $first->get_data()['data']['currentRevision'] ) ) );
		$this->assert_veto( $second, 'wcpos_payment_vetoed' );
		remove_all_filters( 'wcpos_payment_pre_capture' );
	}

	/** R12: a reader charge is recorded despite the refusal, with a warning for the store. */
	public function test_pre_capture_settled_capture_ignores_refusal(): void {
		$this->use_route_handler();
		$order   = $this->create_pos_order();
		$payment = $this->intended( $order, '92.95' );
		Veto_Route_Handler::$status = 'captured';
		$this->refuse( array( 'capture' ) );
		$level = Logger::$log_level;

		$response = $this->command( $this->payment_path( $order, strtoupper( $payment['id'] ) ) . '/capture', $this->envelope( $order ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'captured', $this->stored_row( $order->get_id(), $payment['id'] )['status'] );
		$this->assertSame( 1, Veto_Route_Handler::$captures );
		$this->assertSame( 1, Veto_Route_Handler::$status_calls );
		$this->assert_call( $order, 'capture', 9295, 'pos_cash' );
		$levels = array();
		foreach ( $this->logged_messages as $index => $message ) {
			if ( false !== strpos( $message, 'already holds' ) && false !== strpos( $message, 'wcpos_test_refused' ) ) {
				$levels[] = $this->logged_levels[ $index ];
			}
		}
		$this->assertSame( array( 'warning' ), $levels );
		$this->assertSame( $level, Logger::$log_level );
		$this->assertArrayNotHasKey( 'capture_veto', $this->stored_row( $order->get_id(), $payment['id'] ) );
	}

	/** The settled-capture warning logs the callback's original refusal code. */
	public function test_pre_capture_settled_capture_logs_callback_code(): void {
		$this->use_route_handler();
		$order   = $this->create_pos_order();
		$payment = $this->intended( $order, '92.95' );
		Veto_Route_Handler::$status = 'captured';
		$this->refuse( array( 'capture' ), 'store_refused' );

		$response = $this->command( $this->payment_path( $order, $payment['id'] ) . '/capture', $this->envelope( $order ) );

		$this->assertSame( 200, $response->get_status() );
		$messages = array_filter(
			$this->logged_messages,
			static fn( $message ) => false !== strpos( $message, 'already holds' ) && false !== strpos( $message, '"code":"store_refused"' )
		);
		$this->assertSame( 1, count( $messages ) );
	}

	/** The row's provider reports settlement even when the mode-only handler still sees a pending row. */
	public function test_pre_capture_settled_capture_uses_provider_handler(): void {
		$this->use_route_handler();
		Capture_Mode_Registry::instance()->register( 'veto_route:acme', Veto_Provider_Handler::class );
		$order = $this->create_pos_order();
		$row   = array(
			'id'           => 'b4f666a5-b955-4529-92a6-b6ee71f4ad5d',
			'method_id'    => 'pos_cash',
			'kind'         => 'cash',
			'capture_mode' => 'veto_route',
			'provider'     => 'acme',
			'amount'       => '92.95',
			'status'       => 'pending',
		);
		Ledger_Seed::rows( $order, array( $row ), false );
		$this->refuse( array( 'capture' ) );

		$response = $this->command( $this->payment_path( $order, $row['id'] ) . '/capture', $this->envelope( $order ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'captured', $this->stored_row( $order->get_id(), $row['id'] )['status'] );
		$this->assertSame( 1, Veto_Provider_Handler::$provider_status_calls );
		$this->assertSame( 0, Veto_Route_Handler::$status_calls );
	}

	/**
	 * An unreadable status must not prevent recording the capture.
	 *
	 * @dataProvider status_failures
	 * @param WP_Error|\Throwable $failure Provider failure.
	 */
	public function test_pre_capture_status_failure_ignores_refusal( $failure ): void {
		$this->use_route_handler();
		$order   = $this->create_pos_order();
		$payment = $this->intended( $order, '92.95' );
		Veto_Route_Handler::$status = $failure;
		$this->refuse( array( 'capture' ) );

		$response = $this->command( $this->payment_path( $order, $payment['id'] ) . '/capture', $this->envelope( $order ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'captured', $this->stored_row( $order->get_id(), $payment['id'] )['status'] );
		$levels = array();
		foreach ( $this->logged_messages as $index => $message ) {
			if ( false !== strpos( $message, 'status_failed' ) ) {
				$levels[] = $this->logged_levels[ $index ];
			}
		}
		$this->assertSame( array( 'warning' ), $levels );
	}

	/** Provider status failures. */
	public static function status_failures(): array {
		return array(
			'wp_error' => array( new WP_Error( 'wcpos_test_status', 'down' ) ),
			'throws'   => array( new \RuntimeException( 'status down' ) ),
			'error'    => array( new \Error( 'status fatal' ) ),
		);
	}

	/**
	 * A provider that has not captured the payment leaves the refusal in force.
	 *
	 * @dataProvider unsettled_statuses
	 * @param string|null $status Provider status override.
	 */
	public function test_pre_capture_unsettled_capture_keeps_refusal( ?string $status ): void {
		$this->use_route_handler();
		$order   = $this->create_pos_order();
		$payment = $this->intended( $order, '92.95' );
		Veto_Route_Handler::$status = $status;
		$this->refuse( array( 'capture' ) );

		$response = $this->command( $this->payment_path( $order, $payment['id'] ) . '/capture', $this->envelope( $order ) );

		$this->assert_veto( $response );
		$this->assertSame( 'pending', $this->stored_row( $order->get_id(), $payment['id'] )['status'] );
		$this->assertSame( 0, Veto_Route_Handler::$captures );
		$this->assertSame( 1, Veto_Route_Handler::$status_calls );
	}

	/** Provider answers before capture. */
	public static function unsettled_statuses(): array {
		return array( 'authorized' => array( 'authorized' ), 'pending' => array( null ) );
	}

	/** Ordinary captures never ask for provider status. */
	public function test_pre_capture_capture_without_refusal_never_asks_status(): void {
		$this->use_route_handler();
		Veto_Route_Handler::$status = 'captured';
		foreach ( array( false, true ) as $with_callback ) {
			$order   = $this->create_pos_order();
			$payment = $this->intended( $order, '92.95' );
			if ( $with_callback ) {
				add_filter( 'wcpos_payment_pre_capture', static fn() => null );
			}
			$response = $this->command( $this->payment_path( $order, $payment['id'] ) . '/capture', $this->envelope( $order ) );
			$this->assertSame( 200, $response->get_status() );
		}
		$this->assertSame( 0, Veto_Route_Handler::$status_calls );
		remove_all_filters( 'wcpos_payment_pre_capture' );
	}

	/**
	 * Only capture can override the callback's refusal.
	 *
	 * @dataProvider non_capture_kinds
	 * @param string $kind Refused command kind.
	 */
	public function test_pre_capture_other_kinds_never_ask_status( string $kind ): void {
		$order = $this->create_pos_order();
		$this->refuse( array( $kind ) );
		$calls   = 0;
		$settled = static function () use ( &$calls ) {
			++$calls;
			return 'captured';
		};
		$result = Payment_Veto::check( $order, $kind, array( 'amount' => null, 'method' => null, 'cashier_id' => 0 ), $settled );
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'wcpos_test_refused', $result->get_error_code() );
		$this->assertSame( 0, $calls );
	}

	/** Vetoable commands other than capture. */
	public static function non_capture_kinds(): array {
		return array( 'record' => array( 'record' ), 'intent' => array( 'intent' ), 'submit' => array( 'submit' ), 'close' => array( 'close' ) );
	}

	/** Even a fully covered sale stays open on refusal. */
	public function test_pre_capture_close_refused_leaves_covered_sale_open(): void {
		$order = $this->create_pos_order();
		Ledger_Seed::rows( $order, array( $this->captured_row( '92.95' ) ), false );
		$before = $this->snapshot( $order );
		$this->refuse( array( 'close' ) );

		$response = $this->close( $order );

		$this->assert_veto( $response );
		$this->assertSame( $before, $this->snapshot( $order ) );
		$this->assertSame( 'pos-open', wc_get_order( $order->get_id() )->get_status() );
		$this->assertFalse( wc_get_order( $order->get_id() )->is_paid() );
		$this->assert_call( $order, 'close', null, null );
	}

	/** M16: both documents and the retry revision reflect the saved credit change. */
	public function test_pre_capture_credit_reduced_returns_new_balance_and_revision(): void {
		$order = $this->create_pos_order();
		$order->set_total( '42.95' );
		$order->save();
		$route = '/wcpos/v2/orders/' . $order->get_id() . '/payments';
		$body  = $this->envelope( $order, array( 'payment' => $this->payment( 'pos_cash', '42.95' ) ) );
		add_filter(
			'wcpos_payment_pre_capture',
			static function ( $veto, $order, $kind ) {
				if ( 'record' !== $kind ) {
					return $veto;
				}
				$order = wc_get_order( $order->get_id() );
				$order->set_total( '72.95' );
				$order->save();
				return new WP_Error( 'wcpos_test_credit_short', 'Store credit changed.' );
			},
			10,
			3
		);

		$response = $this->command( $route, $body );

		$this->assert_veto( $response, 'wcpos_test_credit_short' );
		$data = $response->get_data()['data'];
		$this->assertSame( '72.950000', $data['current']['total'] );
		$this->assertSame( '72.95', $data['order']['total'] );
		$this->assertSame( '72.95', $data['order']['balance'] );
		$this->assertNotSame( $body['revision'], $data['currentRevision'] );
		$this->assertSame( $this->current_revision( $order ), $data['currentRevision'] );
		$this->assertSame( array(), Ledger::instance()->read( wc_get_order( $order->get_id() ) ) );
		remove_all_filters( 'wcpos_payment_pre_capture' );
		$retry = $this->envelope( $order, array( 'payment' => $this->payment( 'pos_cash', '72.95' ), 'revision' => $data['currentRevision'] ) );
		$this->assertSame( 200, $this->command( $route, $retry )->get_status() );
	}

	/** If this ever answers `wcpos_order_already_paid`, that is woocommerce-pos#2858, not this veto. */
	public function test_pre_capture_zero_total_close_refused_leaves_new_balance_open(): void {
		$order = $this->zero_total_open_order();
		add_filter(
			'wcpos_payment_pre_capture',
			static function ( $veto, $order, $kind ) {
				if ( 'close' !== $kind ) {
					return $veto;
				}
				$order->set_total( '10.00' );
				$order->save();
				return new WP_Error( 'wcpos_test_refused', 'Store credit changed.' );
			},
			10,
			3
		);

		$response = $this->close( $order );

		$this->assert_veto( $response );
		$this->assertSame( '10.00', $response->get_data()['data']['order']['balance'] );
		$stored = wc_get_order( $order->get_id() );
		$this->assertSame( 'pos-open', $stored->get_status() );
		$this->assertFalse( $stored->is_paid() );
	}

	/** M24: refusal leaves the command id unused. */
	public function test_pre_capture_identical_refused_command_runs_again_then_records(): void {
		$order   = $this->create_pos_order();
		$payment = $this->payment( 'pos_cash', '50.00' );
		$route   = '/wcpos/v2/orders/' . $order->get_id() . '/payments';
		$body    = $this->envelope( $order, array( 'payment' => $payment ) );
		$this->refuse( array( 'record' ) );

		$first  = $this->command( $route, $body );
		$second = $this->command( $route, $body );

		$this->assert_veto( $first );
		$this->assert_veto( $second );
		$this->assertCount( 2, $this->calls );
		$this->assertNull( $this->stored_row( $order->get_id(), $payment['id'] ) );
		remove_all_filters( 'wcpos_payment_pre_capture' );
		$accepted = $this->command( $route, $body );
		$this->assertSame( 200, $accepted->get_status() );
		$this->assertSame( $payment['id'], $accepted->get_data()['payment']['id'] );
		$this->assertSame( 'captured', $this->stored_row( $order->get_id(), $payment['id'] )['status'] );
	}

	/** M24: a refusal which moved the revision makes the old request stale. */
	public function test_pre_capture_refusal_moves_revision_resend_is_stale(): void {
		$order = $this->create_pos_order();
		$route = '/wcpos/v2/orders/' . $order->get_id() . '/payments';
		$body  = $this->envelope( $order, array( 'payment' => $this->payment( 'pos_cash', '50.00' ) ) );
		add_filter(
			'wcpos_payment_pre_capture',
			static function ( $veto, $order, $kind ) {
				if ( 'record' !== $kind ) {
					return $veto;
				}
				$order->set_total( '100.00' );
				$order->save();
				return new WP_Error( 'wcpos_test_refused', 'Order changed.' );
			},
			10,
			3
		);

		$first = $this->command( $route, $body );
		remove_all_filters( 'wcpos_payment_pre_capture' );
		$second = $this->command( $route, $body );

		$this->assert_veto( $first );
		$this->assertSame( 409, $second->get_status() );
		$this->assertSame( 'wcpos_revision_stale', $second->get_data()['code'] );
	}

	/** Already answered commands replay even when a callback would now refuse. */
	public function test_pre_capture_record_replay_skips_veto(): void {
		$order = $this->create_pos_order();
		$route = '/wcpos/v2/orders/' . $order->get_id() . '/payments';
		$body  = $this->envelope( $order, array( 'payment' => $this->payment( 'pos_cash', '50.00' ) ) );
		$first = $this->command( $route, $body );
		$this->assertSame( 200, $first->get_status() );
		$this->refuse( array( 'record' ) );

		$replay = $this->command( $route, $body );

		$this->assertSame( 200, $replay->get_status() );
		// The wire form the till reads: the answer holds stdClass values, which assertSame compares by instance.
		$this->assertSame( wp_json_encode( $first->get_data() ), wp_json_encode( $replay->get_data() ) );
		$this->assertSame( array(), $this->calls );
	}

	/** A replayed close answers from the command log and never asks for a veto. */
	public function test_pre_capture_close_replay_skips_veto(): void {
		$order = $this->create_pos_order();
		Ledger_Seed::rows( $order, array( $this->captured_row( '92.95' ) ), false );
		$route = '/wcpos/v2/orders/' . $order->get_id() . '/close';
		$body  = $this->envelope( $order );
		$first = $this->command( $route, $body );
		$this->assertSame( 200, $first->get_status() );
		$this->refuse( array( 'close' ) );

		$replay = $this->command( $route, $body );

		$this->assertSame( 200, $replay->get_status() );
		// The wire form the till reads: the answer holds stdClass values, which assertSame compares by instance.
		$this->assertSame( wp_json_encode( $first->get_data() ), wp_json_encode( $replay->get_data() ) );
		$this->assertSame( array(), $this->calls );
	}

	/** The stale-revision check has precedence over the store. */
	public function test_pre_capture_stale_revision_skips_veto(): void {
		$order = $this->create_pos_order();
		$this->refuse( array( 'record' ) );
		$body = $this->envelope( $order, array( 'payment' => $this->payment( 'pos_cash', '50.00' ) ) );
		$order->set_total( '100.00' );
		$order->save();

		$response = $this->command( '/wcpos/v2/orders/' . $order->get_id() . '/payments', $body );

		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( 'wcpos_revision_stale', $response->get_data()['code'] );
		$this->assertSame( array(), $this->calls );
	}

	/** The status poll and the other money commands never ask for a veto. */
	public function test_pre_capture_other_routes_only_count_setup_intent(): void {
		$this->use_route_handler();
		$order = $this->create_pos_order();
		$this->refuse( array() );
		$payment = $this->intended( $order, '92.95' );
		$route   = $this->payment_path( $order, $payment['id'] );

		$this->void( $order, $payment['id'] );
		$this->server->dispatch( $this->wp_rest_get_request( $route . '/status' ) );
		$this->command( $route . '/correct', $this->envelope( $order, array( 'method_id' => 'pos_card' ) ) );
		$this->command( $route . '/refund', $this->envelope( $order, array( 'amount' => '1.00', 'refund_id' => 1 ) ) );
		$this->cancel( $order, 'a3e555f4-a844-4418-819a-a5dd60fe334c', 'pos_cash' );

		$this->assertSame( array( 'intent' ), array_column( $this->calls, 'kind' ) );
	}

	/** R5: a later filter can pass through the first refusal. */
	public function test_pre_capture_chained_callbacks_preserve_first_error(): void {
		$order    = $this->create_pos_order();
		$received = null;
		$this->refuse( array( 'record' ), 'wcpos_test_first' );
		add_filter(
			'wcpos_payment_pre_capture',
			static function ( $veto ) use ( &$received ) {
				$received = $veto;
				return $veto;
			},
			20
		);

		$response = $this->record( $order, $this->payment( 'pos_cash', '50.00' ) );

		$this->assert_veto( $response, 'wcpos_test_first' );
		$this->assertInstanceOf( WP_Error::class, $received );
		$this->assertSame( 'wcpos_test_first', $received->get_error_code() );
	}

	/** An extension cannot return an unrelated REST error code. */
	public function test_pre_capture_unprefixed_code_uses_default_code_and_keeps_message(): void {
		$order = $this->create_pos_order();
		$this->refuse( array( 'record' ), 'store_credit_short', 'Credit changed.' );

		$response = $this->record( $order, $this->payment( 'pos_cash', '50.00' ) );

		$this->assert_veto( $response, 'wcpos_payment_vetoed' );
		$this->assertSame( 'Credit changed.', $response->get_data()['message'] );
	}

	/**
	 * A reserved refusal code uses the default code and keeps the callback's message.
	 *
	 * @dataProvider reserved_codes
	 * @param string $code Refusal code.
	 */
	public function test_pre_capture_reserved_code_uses_default_code_and_keeps_message( string $code ): void {
		$order = $this->create_pos_order();
		$this->refuse( array( 'record' ), $code, 'Credit changed.' );

		$response = $this->record( $order, $this->payment( 'pos_cash', '50.00' ) );

		$this->assert_veto( $response, 'wcpos_payment_vetoed' );
		$this->assertSame( 'Credit changed.', $response->get_data()['message'] );
	}

	/** Refusal codes reserved by the till or core. */
	public static function reserved_codes(): array {
		return array(
			'resendable stale'        => array( 'wcpos_revision_stale' ),
			'resendable locked'       => array( 'wcpos_payment_locked' ),
			'resendable unprefixed'   => array( 'woo_rxdb_sync_record_locked' ),
			'core already paid'       => array( 'wcpos_order_already_paid' ),
			'core conflict'           => array( 'wcpos_payment_conflict' ),
			'core service stock'      => array( 'wcpos_insufficient_stock' ),
			'core service unreadable' => array( 'wcpos_order_unreadable' ),
		);
	}

	/** A refusal keeps the extension's own code and message. */
	public function test_pre_capture_free_wcpos_code_passes_through(): void {
		$order = $this->create_pos_order();
		$this->refuse( array( 'record' ), 'wcpos_store_credit_insufficient', 'Credit changed.' );

		$response = $this->record( $order, $this->payment( 'pos_cash', '50.00' ) );

		$this->assert_veto( $response, 'wcpos_store_credit_insufficient' );
		$this->assertSame( 'Credit changed.', $response->get_data()['message'] );
	}

	/** An empty callback message gets cashier-readable copy. */
	public function test_pre_capture_empty_message_uses_default_message(): void {
		$order = $this->create_pos_order();
		$this->refuse( array( 'record' ), 'wcpos_test_empty', '' );

		$response = $this->record( $order, $this->payment( 'pos_cash', '50.00' ) );

		$this->assert_veto( $response, 'wcpos_test_empty' );
		$this->assertSame( 'The store refused this payment. Check the order and try again.', $response->get_data()['message'] );
	}

	/** Detail passes through untouched; the callback cannot set the HTTP status. */
	public function test_pre_capture_extension_data_keeps_detail_and_core_status(): void {
		$order  = $this->create_pos_order();
		$detail = array( 'store_credit' => array( 'code' => 'X', 'applied_before' => '50.00', 'applied_now' => '20.00' ) );
		$this->refuse( array( 'record' ), 'wcpos_test_refused', 'Credit changed.', array( 'detail' => $detail, 'status' => 400 ) );

		$response = $this->record( $order, $this->payment( 'pos_cash', '50.00' ) );

		$this->assert_veto( $response );
		$this->assertSame( $detail, $response->get_data()['data']['detail'] );
		$this->assertSame( 409, $response->get_data()['data']['status'] );
	}

	/** R3: a throwing extension is logged, not treated as a refusal. */
	public function test_pre_capture_throwing_callback_logs_and_allows_record(): void {
		$order   = $this->create_pos_order();
		$payment = $this->payment( 'pos_cash', '50.00' );
		add_filter(
			'wcpos_payment_pre_capture',
			static function () {
				throw new \RuntimeException( 'boom' );
			}
		);

		$response = $this->record( $order, $payment );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'captured', $this->stored_row( $order->get_id(), $payment['id'] )['status'] );
		$this->assertNotEmpty( array_filter( $this->logged_messages, static fn( $line ) => false !== strpos( $line, 'WCPOS payment veto' ) && false !== strpos( $line, 'boom' ) ) );
	}

	/**
	 * Only a WP_Error refuses the command.
	 *
	 * @dataProvider non_error_values
	 * @param mixed $value Callback return value.
	 */
	public function test_pre_capture_non_error_value_allows_record( $value ): void {
		$order = $this->create_pos_order();
		add_filter( 'wcpos_payment_pre_capture', static fn() => $value );

		$response = $this->record( $order, $this->payment( 'pos_cash', '50.00' ) );

		$this->assertSame( 200, $response->get_status() );
	}

	/** Values that do not veto a command. */
	public static function non_error_values(): array {
		return array( array( true ), array( 'no' ), array( array( 'refuse' ) ) );
	}

	/** Without an extension the record route takes its ordinary path. */
	public function test_pre_capture_without_filter_allows_record(): void {
		$order = $this->create_pos_order();
		$this->assertFalse( has_filter( 'wcpos_payment_pre_capture' ) );

		$response = $this->record( $order, $this->payment( 'pos_cash', '50.00' ) );

		$this->assertSame( 200, $response->get_status() );
	}

	/**
	 * The record context carries the till's offline claim.
	 *
	 * @dataProvider offline_claims
	 * @param array $extra    Additional payment fields.
	 * @param bool  $expected Expected offline claim.
	 */
	public function test_pre_capture_record_context_carries_offline_claim( array $extra, bool $expected ): void {
		$order = $this->create_pos_order();
		$this->refuse( array() );

		$response = $this->record( $order, $this->payment( 'pos_cash', '50.00', $extra ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assert_call( $order, 'record', 5000, 'pos_cash', $expected );
	}

	/** Offline claims supplied or omitted by the till. */
	public static function offline_claims(): array {
		return array(
			'true'   => array( array( 'recorded_offline' => true ), true ),
			'false'  => array( array( 'recorded_offline' => false ), false ),
			'one'    => array( array( 'recorded_offline' => 1 ), true ),
			'absent' => array( array(), false ),
		);
	}

	/**
	 * Observe each call and refuse just the listed kinds.
	 *
	 * @param array  $kinds   Kinds to refuse.
	 * @param string $code    Error code.
	 * @param string $message Error message.
	 * @param mixed  $data    Error data.
	 */
	private function refuse( array $kinds, string $code = 'wcpos_test_refused', string $message = 'Refused for the test.', $data = array() ): void {
		add_filter(
			'wcpos_payment_pre_capture',
			function ( $veto, $order, $kind, $context ) use ( $kinds, $code, $message, $data ) {
				$this->calls[] = array( 'kind' => $kind, 'context' => $context, 'order_id' => $order->get_id() );
				if ( is_wp_error( $veto ) ) {
					return $veto;
				}
				return in_array( $kind, $kinds, true ) ? new WP_Error( $code, $message, $data ) : null;
			},
			10,
			4
		);
	}

	/**
	 * The stored money state and paid transition count that a veto must leave alone.
	 *
	 * @param \WC_Order $order Order object.
	 */
	private function snapshot( \WC_Order $order ): array {
		$stored = wc_get_order( $order->get_id() );
		return array(
			'ledger'   => $this->stored_meta( $order->get_id(), Ledger::META_KEY ),
			'commands' => $this->stored_meta( $order->get_id(), Command_Log::META_KEY ),
			'status'   => $stored->get_status(),
			'paid'     => $stored->is_paid(),
			'complete' => did_action( 'woocommerce_payment_complete' ),
		);
	}

	private function snapshot_without_mark( \WC_Order $order ): array {
		$snapshot = $this->snapshot( $order );
		foreach ( $snapshot['ledger']['payments'] as &$row ) {
			unset( $row['capture_veto'], $row['updated_at_gmt'] );
		}
		unset( $row );
		return $snapshot;
	}

	/**
	 * Check the common refusal envelope.
	 *
	 * @param \WP_REST_Response $response Command response.
	 * @param string            $code     Expected error code.
	 */
	private function assert_veto( \WP_REST_Response $response, string $code = 'wcpos_test_refused' ): void {
		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( $code, $response->get_data()['code'] );
		$this->assertSame( true, $response->get_data()['data']['vetoed'] );
	}

	/**
	 * Check exactly one call, including the full cashier context.
	 *
	 * @param \WC_Order   $order            Order object.
	 * @param string      $kind             Command kind.
	 * @param int|null    $amount           Amount in minor units.
	 * @param string|null $method           Method id.
	 * @param bool        $recorded_offline Expected offline claim for record.
	 */
	private function assert_call( \WC_Order $order, string $kind, ?int $amount, ?string $method, bool $recorded_offline = false ): void {
		$context = array( 'amount' => $amount, 'method' => $method, 'cashier_id' => get_current_user_id() );
		if ( 'record' === $kind ) {
			$context['recorded_offline'] = $recorded_offline;
		}
		$this->assertSame( array( array( 'kind' => $kind, 'context' => $context, 'order_id' => $order->get_id() ) ), $this->calls );
	}

	/** Register the local counting handler. */
	private function use_route_handler(): void {
		Capture_Mode_Registry::instance()->register( 'veto_route', Veto_Route_Handler::class );
		add_filter( 'wcpos_payment_method_capture_mode', static fn() => 'veto_route' );
	}

	/**
	 * An open POS order of one line at 0.00, no payment rows.
	 *
	 * @param \WC_Product|null $product The line's product; a new untaxed 0.00 product when null.
	 */
	private function zero_total_open_order( ?\WC_Product $product = null ): \WC_Order {
		if ( null === $product ) {
			$product = \Automattic\WooCommerce\RestApi\UnitTests\Helpers\ProductHelper::create_simple_product();
			$product->set_regular_price( '0.00' );
			$product->set_price( '0.00' );
			$product->set_tax_status( 'none' );
			$product->save();
		}
		$order = wc_create_order();
		$order->set_created_via( 'woocommerce-pos' );
		$order->set_status( 'pos-open' );
		$order->add_product( $product, 1 );
		$order->calculate_totals( false );
		$order->save();
		$this->assertSame( '0.00', wc_format_decimal( $order->get_total(), 2 ) );
		return wc_get_order( $order->get_id() );
	}

	/**
	 * POST a money command body.
	 *
	 * @param string $path Route path.
	 * @param array  $body Body.
	 */
	private function command( string $path, array $body ): \WP_REST_Response {
		$request = $this->wp_rest_post_request( $path );
		$request->set_body_params( $body );
		return $this->server->dispatch( $request );
	}

	/**
	 * An order meta value as storage holds it, JSON decoded; null when absent.
	 *
	 * @param int    $order_id Order id.
	 * @param string $key      Meta key.
	 * @return mixed
	 */
	private function stored_meta( int $order_id, string $key ) {
		$order = wc_get_order( $order_id );
		foreach ( $order->get_data_store()->read_meta( $order ) as $meta ) {
			if ( $key === $meta->meta_key ) {
				$value = maybe_unserialize( $meta->meta_value );
				return is_string( $value ) ? json_decode( $value, true ) : $value;
			}
		}
		return null;
	}

	/**
	 * A stored ledger row, read from storage.
	 *
	 * @param int    $order_id Order id.
	 * @param string $id       Payment id.
	 */
	private function stored_row( int $order_id, string $id ): ?array {
		foreach ( (array) ( $this->stored_meta( $order_id, Ledger::META_KEY )['payments'] ?? array() ) as $row ) {
			if ( $id === $row['id'] ) {
				return $row;
			}
		}
		return null;
	}

	/**
	 * A pending leg handled by the test handler, intended through the route.
	 *
	 * @param \WC_Order $order   Order.
	 * @param string    $amount  Amount.
	 */
	private function intended( \WC_Order $order, string $amount ): array {
		$payment = $this->payment( 'pos_cash', $amount );
		$this->assertSame( 200, $this->command( $this->payment_path( $order, $payment['id'] ) . '/intent', $this->envelope( $order, array( 'payment' => $payment, 'context' => array( 'reader' => 'reader-1' ) ) ) )->get_status() );
		return $payment;
	}

	/**
	 * A captured cash row, for seeding without deriving.
	 *
	 * @param string $amount Amount.
	 */
	private function captured_row( string $amount ): array {
		return array(
			'id' => wp_generate_uuid4(),
			'method_id' => 'pos_cash',
			'kind' => 'cash',
			'capture_mode' => 'manual',
			'amount' => $amount,
			'status' => 'captured',
		);
	}

	/**
	 * Close through the route.
	 *
	 * @param \WC_Order $order Order.
	 */
	private function close( \WC_Order $order ): \WP_REST_Response {
		$request = $this->wp_rest_post_request( '/wcpos/v2/orders/' . $order->get_id() . '/close' );
		$request->set_body_params( $this->envelope( $order ) );
		return $this->server->dispatch( $request );
	}

	/** Create an open POS order at the contract total. */
	private function create_pos_order(): \WC_Order {
		$order = OrderHelper::create_order();
		$order->set_created_via( 'woocommerce-pos' );
		$order->set_status( 'pos-open' );
		$order->set_total( '92.95' );
		$order->save();

		return $order;
	}

	/**
	 * Build a valid payment request row.
	 *
	 * @param string $method_id Payment method ID.
	 * @param string $amount    Payment amount.
	 * @param array  $extra     Extra row fields.
	 */
	private function payment( string $method_id, string $amount, array $extra = array() ): array {
		return array_merge(
			array(
				'id'        => wp_generate_uuid4(),
				'method_id' => $method_id,
				'amount'    => $amount,
				'currency'  => 'USD',
			),
			$extra
		);
	}

	/**
	 * Dispatch the payment record request.
	 *
	 * @param \WC_Order $order   Order object.
	 * @param array     $payment Payment row.
	 */
	private function record( \WC_Order $order, array $payment ): \WP_REST_Response {
		$request = $this->wp_rest_post_request( '/wcpos/v2/orders/' . $order->get_id() . '/payments' );
		$request->set_body_params( $this->envelope( $order, array( 'payment' => $payment ) ) );

		return $this->server->dispatch( $request );
	}

	/**
	 * Dispatch a payment void request.
	 *
	 * @param \WC_Order $order Order object.
	 * @param string    $id    Payment UUID.
	 */
	private function void( \WC_Order $order, string $id ): \WP_REST_Response {
		$request = $this->wp_rest_post_request( $this->payment_path( $order, $id ) . '/void' );
		$request->set_body_params( $this->envelope( $order, array( 'reason' => 'Customer cancelled' ) ) );

		return $this->server->dispatch( $request );
	}

	/**
	 * Build a payment-row route prefix.
	 *
	 * @param \WC_Order $order Order object.
	 * @param string    $id    Payment UUID.
	 */
	private function payment_path( \WC_Order $order, string $id ): string {
		return '/wcpos/v2/orders/' . $order->get_id() . '/payments/' . $id;
	}

	/**
	 * Submit an attempt through the locked route.
	 *
	 * @param \WC_Order $order   Order.
	 * @param string    $attempt Attempt UUID.
	 * @param mixed     $values  Submitted fields.
	 * @param string    $method  Gateway ID.
	 */
	private function submit( $order, $attempt, $values, $method = 'wcpos_sent_test' ): \WP_REST_Response {
		$request = $this->wp_rest_post_request( '/wcpos/v2/orders/' . $order->get_id() . '/payment-methods/' . $method . '/submit' );
		$request->set_body_params(
			$this->envelope(
				$order,
				array(
					'attempt_id' => $attempt,
					'values'     => $values,
				)
			)
		);
		return $this->server->dispatch( $request );
	}

	/**
	 * Cancel through the locked route.
	 *
	 * @param \WC_Order   $order   Order.
	 * @param string|null $attempt The attempt to cancel; null sends none.
	 * @param string      $method  Gateway ID.
	 */
	private function cancel( $order, $attempt, $method = 'wcpos_sent_test' ): \WP_REST_Response {
		$request = $this->wp_rest_post_request( '/wcpos/v2/orders/' . $order->get_id() . '/payment-methods/' . $method . '/cancel' );
		$body    = array( 'reason' => 'Customer changed mind' );
		if ( null !== $attempt ) {
			$body['attempt_id'] = $attempt;
		}
		$request->set_body_params( $this->envelope( $order, $body ) );
		return $this->server->dispatch( $request );
	}
}

// phpcs:disable Generic.Files.OneObjectStructurePerFile.MultipleFound -- Route fixtures stay with their tests.
/** Counts provider calls so a veto cannot accidentally take money. */
class Veto_Route_Handler extends \WCPOS\WooCommercePOS\Payments\Contract\Manual_Handler {
	/** @var int Provider intent calls. */
	public static $intents = 0;

	/** @var int Provider capture calls. */
	public static $captures = 0;

	/** @var string|WP_Error|\Throwable|null Provider status override. */
	public static $status = null;

	/** @var int Provider status calls. */
	public static $status_calls = 0;

	/**
	 * Return the provider status without changing the stored row.
	 *
	 * @param array $row Payment row.
	 */
	public function status( array $row ) {
		++self::$status_calls;
		if ( self::$status instanceof \Throwable ) {
			throw self::$status;
		}
		if ( is_wp_error( self::$status ) ) {
			return self::$status;
		}
		return is_string( self::$status ) ? array_merge( $row, array( 'status' => self::$status ) ) : $row;
	}

	/**
	 * Describe the local capture mode.
	 *
	 * @param \WC_Payment_Gateway $gateway Gateway instance.
	 */
	public function describe( \WC_Payment_Gateway $gateway ): array {
		$descriptor                    = parent::describe( $gateway );
		$descriptor['capture']['mode'] = 'veto_route';
		return $descriptor;
	}

	/**
	 * Return the reader handoff for a pending intent.
	 *
	 * @param array $row     Payment row.
	 * @param array $context Provider context.
	 */
	public function intent( array $row, array $context ) {
		++self::$intents;
		$row['handoff'] = array( 'reader' => $context['reader'] );
		return $row;
	}

	/**
	 * Confirm capture when called.
	 *
	 * @param array $row     Payment row.
	 * @param array $context Provider context.
	 */
	public function capture( array $row, array $context ) {
		++self::$captures;
		return array_merge( array( 'status' => 'captured' ), $context );
	}
}

/** Reports a settled payment for the provider registered on the row. */
class Veto_Provider_Handler extends Veto_Route_Handler {
	/** @var int Provider-specific status calls. */
	public static $provider_status_calls = 0;

	/**
	 * Return the provider's captured status without changing the stored row.
	 *
	 * @param array $row Payment row.
	 */
	public function status( array $row ) {
		++self::$provider_status_calls;
		return array_merge( $row, array( 'status' => 'captured' ) );
	}
}
// phpcs:enable Generic.Files.OneObjectStructurePerFile.MultipleFound
