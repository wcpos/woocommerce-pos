<?php
/**
 * Stale payment reconciliation tests.
 *
 * @package WCPOS\WooCommercePOS\Tests\Payments\Contract
 */
namespace WCPOS\WooCommercePOS\Tests\Payments\Contract;

use WCPOS\WooCommercePOS\Payments\Contract\Attempts;
use WCPOS\WooCommercePOS\Payments\Contract\Capture_Mode_Registry;
use WCPOS\WooCommercePOS\Payments\Contract\Ledger;
use WCPOS\WooCommercePOS\Payments\Contract\Manual_Handler;
use WCPOS\WooCommercePOS\Payments\Contract\Order_Lock;
use WCPOS\WooCommercePOS\Payments\Contract\Payment_Index;
use WCPOS\WooCommercePOS\Payments\Contract\Payments_Sweeper;
use WCPOS\WooCommercePOS\Tests\Helpers\Ledger_Seed;

class Test_Payments_Sweeper extends \WP_UnitTestCase {
	public function setUp(): void {
		parent::setUp();
		Capture_Mode_Registry::instance()->register( 'sweep_test', Sweep_Test_Handler::class );
		Capture_Mode_Registry::instance()->register( 'device:sweep_test', Sweep_Test_Handler::class );
		Sweep_Test_Handler::$calls = array();
		Sweep_Test_Handler::$on_status = null;
		Sweep_Test_Handler::$intents = array();
		Sweep_Test_Handler::$intent_rows = array();
		Sweep_Test_Handler::$intent_patch = array( 'provider_refs' => array( 'reader' => 'sn-1', 'action' => 'action-1' ) );
		Sweep_Test_Handler::$voids = array();
		Sweep_Test_Handler::$preserve_authorized = false;
		Sweep_Test_Handler::$patch = array( 'status' => 'captured' );
		Sweep_Test_Handler::$captures = array();
		Sweep_Test_Handler::$capture_patch = array( 'status' => 'captured' );
	}

	public function test_sweeper_looks_once_at_a_stale_voided_device_row(): void {
		// Arrange.
		Sweep_Test_Handler::$patch = array( 'status' => 'voided' );
		list( $order, $id ) = $this->voided_device_leg( 600 );
		$this->assertContains( $order->get_id(), Payment_Index::order_ids_with_live_legs( 50 ) );

		// Act.
		$sweeper = new Payments_Sweeper();
		$sweeper->run();

		// Assert.
		$row = $this->row( $order, $id );
		$this->assertSame( array( $id ), Sweep_Test_Handler::$calls );
		$this->assertSame( 'voided', $row['status'] );
		$this->assertNotFalse( strtotime( $row['provider_refs']['late_checked'] ) );
		$this->assertNotContains( $order->get_id(), Payment_Index::order_ids_with_live_legs( 50 ) );
		$sweeper->run();
		$this->assertSame( array( $id ), Sweep_Test_Handler::$calls );
	}

	public function test_sweeper_late_check_lands_when_the_answer_repeats_a_seen_event(): void {
		// Arrange.
		list( $order, $id ) = $this->voided_device_leg( 600 );
		$row = $this->row( $order, $id );
		$row['seen_events'] = array( 'evt_seen' );
		$order->update_meta_data( Ledger::META_KEY, wp_json_encode( array( 'schema' => 1, 'payments' => array( $row ) ) ) );
		$order->save_meta_data();
		Sweep_Test_Handler::$patch = array( 'status' => 'voided', 'event_id' => 'evt_seen' );

		// Act.
		( new Payments_Sweeper() )->run();

		// Assert.
		$this->assertSame( array( $id ), Sweep_Test_Handler::$calls );
		$this->assertNotEmpty( $this->row( $order, $id )['provider_refs']['late_checked'] );
		$this->assertNotContains( $order->get_id(), Payment_Index::order_ids_with_live_legs( 50 ) );
	}

	public function test_sweeper_stores_a_late_charge_on_a_voided_device_row(): void {
		// Arrange.
		list( $order, $id ) = $this->voided_device_leg( 600 );
		$before = $this->row( $order, $id );
		Sweep_Test_Handler::$patch = array(
			'status' => 'voided',
			'provider_refs' => array( 'late_completion' => 'txn_1' ),
			'events' => array( array( 'type' => 'late_charge' ) ),
		);

		// Act.
		( new Payments_Sweeper() )->run();

		// Assert.
		$row = $this->row( $order, $id );
		$this->assertSame( 'txn_1', $row['provider_refs']['late_completion'] );
		$this->assertNotEmpty( $row['provider_refs']['late_checked'] );
		$this->assertSame( Sweep_Test_Handler::$patch['events'], $row['events'] );
		$this->assertSame( 'pi_1', $row['provider_refs']['payment_intent'] );
		foreach ( array( 'status', 'amount', 'currency' ) as $field ) {
			$this->assertSame( $before[ $field ], $row[ $field ] );
		}
	}

	public function test_sweeper_notes_a_captured_answer_on_a_voided_device_row(): void {
		// Arrange.
		list( $order, $id ) = $this->voided_device_leg( 600 );
		$row = $this->row( $order, $id );
		Sweep_Test_Handler::$patch = array( 'status' => 'captured', 'amount' => $row['amount'], 'currency' => $row['currency'], 'provider_refs' => array( 'charge' => 'ch_1' ) );
		$notes = static function () use ( $order ) {
			$content = wp_list_pluck( wc_get_order_notes( array( 'order_id' => $order->get_id() ) ), 'content' );
			return array_filter( $content, static fn( $note ) => false !== strpos( $note, 'was captured after this payment was voided' ) );
		};

		// Act.
		$sweeper = new Payments_Sweeper();
		$sweeper->run();

		// Assert.
		$row = $this->row( $order, $id );
		$this->assertSame( 'voided', $row['status'] );
		$this->assertSame( 'ch_1', $row['provider_refs']['charge'] );
		$this->assertNotEmpty( $row['provider_refs']['late_checked'] );
		$this->assertCount( 1, $notes() );
		$sweeper->run();
		$this->assertSame( array( $id ), Sweep_Test_Handler::$calls );
		$this->assertCount( 1, $notes() );
	}

	public function test_sweeper_waits_for_a_fresh_voided_device_row(): void {
		// Arrange.
		list( $order, $id ) = $this->voided_device_leg( 60 );

		// Act.
		( new Payments_Sweeper() )->run();

		// Assert.
		$this->assertSame( array(), Sweep_Test_Handler::$calls );
		$this->assertArrayNotHasKey( 'late_checked', $this->row( $order, $id )['provider_refs'] );
		$this->assertContains( $order->get_id(), Payment_Index::order_ids_with_live_legs( 50 ) );
	}

	public function test_sweeper_late_check_retries_after_an_error(): void {
		// Arrange.
		list( $order, $id ) = $this->voided_device_leg( 600 );
		Sweep_Test_Handler::$patch = new \WP_Error( 'test_down', 'Down' );

		// Act.
		$sweeper = new Payments_Sweeper();
		$sweeper->run();

		// Assert.
		$row = $this->row( $order, $id );
		$this->assertSame( array( $id ), Sweep_Test_Handler::$calls );
		$this->assertSame( 1, $row['provider_refs']['late_attempts'] );
		$this->assertArrayNotHasKey( 'late_checked', $row['provider_refs'] );
		$this->assertContains( $order->get_id(), Payment_Index::order_ids_with_live_legs( 50 ) );

		// Act: the next scheduled sweep is ten minutes after the failed call's write.
		$row['updated_at_gmt'] = gmdate( 'c', time() - 600 );
		$order = wc_get_order( $order->get_id() );
		$order->update_meta_data( Ledger::META_KEY, wp_json_encode( array( 'schema' => 1, 'payments' => array( $row ) ) ) );
		$order->save_meta_data();
		Sweep_Test_Handler::$patch = array( 'status' => 'voided' );
		$sweeper->run();

		// Assert.
		$checked = $this->row( $order, $id )['provider_refs']['late_checked'];
		$this->assertSame( array( $id, $id ), Sweep_Test_Handler::$calls );
		$this->assertNotEmpty( $checked );
		$this->assertNotSame( 'unanswered', $checked );
		$this->assertNotContains( $order->get_id(), Payment_Index::order_ids_with_live_legs( 50 ) );
	}

	public function test_sweeper_late_check_ends_unanswered_after_three_errors(): void {
		// Arrange.
		list( $order, $id ) = $this->voided_device_leg( 600 );
		Sweep_Test_Handler::$patch = new \WP_Error( 'test_down', 'Down' );
		$sweeper = new Payments_Sweeper();

		// Act: each failed write is ten minutes old by the next scheduled run.
		$sweeper->run();
		for ( $run = 2; $run <= 3; ++$run ) {
			$row = $this->row( $order, $id );
			$row['updated_at_gmt'] = gmdate( 'c', time() - 600 );
			$order = wc_get_order( $order->get_id() );
			$order->update_meta_data( Ledger::META_KEY, wp_json_encode( array( 'schema' => 1, 'payments' => array( $row ) ) ) );
			$order->save_meta_data();
			$sweeper->run();
		}

		// Assert.
		$row = $this->row( $order, $id );
		$this->assertSame( array( $id, $id, $id ), Sweep_Test_Handler::$calls );
		$this->assertSame( 3, $row['provider_refs']['late_attempts'] );
		$this->assertSame( 'unanswered', $row['provider_refs']['late_checked'] );
		$this->assertSame( 'voided', $row['status'] );
		$this->assertNotContains( $order->get_id(), Payment_Index::order_ids_with_live_legs( 50 ) );
		$sweeper->run();
		$this->assertSame( array( $id, $id, $id ), Sweep_Test_Handler::$calls );
		$content = wp_list_pluck( wc_get_order_notes( array( 'order_id' => $order->get_id() ) ), 'content' );
		$this->assertCount( 1, array_filter( $content, static fn( $note ) => false !== strpos( $note, 'could not be completed' ) ) );
	}

	public function test_sweeper_spends_the_look_when_no_handler_resolves(): void {
		// Arrange.
		list( $order, $id ) = $this->leg( 600, array( 'status' => 'voided', 'capture_mode' => 'device', 'provider' => 'no_such_provider', 'provider_refs' => array( 'payment_intent' => 'pi_1' ) ) );

		// Act.
		( new Payments_Sweeper() )->run();

		// Assert.
		$refs = $this->row( $order, $id )['provider_refs'];
		$this->assertSame( array(), Sweep_Test_Handler::$calls );
		$this->assertSame( 'unanswered', $refs['late_checked'] );
		$this->assertArrayNotHasKey( 'late_attempts', $refs );
		$content = wp_list_pluck( wc_get_order_notes( array( 'order_id' => $order->get_id() ) ), 'content' );
		$this->assertCount( 1, array_filter( $content, static fn( $note ) => false !== strpos( $note, 'could not be completed' ) ) );
	}

	public function test_sweeper_late_checks_fewer_attempts_first(): void {
		// Arrange.
		for ( $count = 0; $count < 10; ++$count ) {
			list( $order ) = $this->voided_device_leg( 600, array( 'late_attempts' => 1 ) );
			$this->backdate_modified( $order, time() - 7200 );
		}
		list( $order, $fresh ) = $this->voided_device_leg( 600 );
		$this->backdate_modified( $order, time() - 60 );
		Sweep_Test_Handler::$patch = new \WP_Error( 'test_down', 'Down' );

		// Act.
		( new Payments_Sweeper() )->run();

		// Assert.
		$this->assertCount( 10, Sweep_Test_Handler::$calls );
		$this->assertContains( $fresh, Sweep_Test_Handler::$calls );
	}

	public function test_sweeper_late_checks_at_most_ten_rows_per_run(): void {
		// Arrange.
		for ( $count = 0; $count < 11; ++$count ) {
			$this->voided_device_leg( 600 );
		}
		Sweep_Test_Handler::$patch = array( 'status' => 'voided' );

		// Act.
		$sweeper = new Payments_Sweeper();
		$sweeper->run();

		// Assert.
		$this->assertCount( 10, Sweep_Test_Handler::$calls );
		$sweeper->run();
		$this->assertCount( 11, Sweep_Test_Handler::$calls );
	}

	public function test_sweeper_never_asks_about_a_voided_non_device_row(): void {
		// Arrange.
		list( $order ) = $this->leg( 600, array( 'status' => 'voided' ) );
		$this->assertNotContains( $order->get_id(), Payment_Index::order_ids_with_live_legs( 50 ) );

		// Act.
		( new Payments_Sweeper() )->run();

		// Assert.
		$this->assertSame( array(), Sweep_Test_Handler::$calls );
	}

	public function test_sweeper_never_late_checks_a_failed_device_row(): void {
		// Arrange.
		list( $order, $id ) = $this->leg(
			600,
			array(
				'status'         => 'failed',
				'failure_reason' => 'declined',
				'capture_mode'   => 'device',
				'provider'       => 'sweep_test',
				'provider_refs'  => array( 'payment_intent' => 'pi_1' ),
			)
		);
		$this->assertNotContains( $order->get_id(), Payment_Index::order_ids_with_live_legs( 50 ) );

		// Act.
		( new Payments_Sweeper() )->run();

		// Assert.
		$this->assertSame( array(), Sweep_Test_Handler::$calls );
		$this->assertArrayNotHasKey( 'late_checked', $this->row( $order, $id )['provider_refs'] );
	}

	public function test_sweeper_locked_loop_reads_a_row_another_process_answered_after_the_run_began(): void {
		// Arrange.
		Sweep_Test_Handler::$patch = array();
		list( $a, $a_id ) = $this->leg( 600 );
		$this->backdate_modified( $a, time() - 7200 );
		list( $b, $b_id ) = $this->leg( 600, array( 'provider_refs' => array( 'reader' => 'sn-1' ) ) );
		$this->backdate_modified( $b, time() - 3600 );
		Sweep_Test_Handler::$on_status = static function ( $row ) use ( $a_id, $b ): void {
			global $wpdb;
			if ( $row['id'] !== $a_id ) {
				return;
			}
			$hpos  = \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
			$table = $hpos ? $wpdb->prefix . 'wc_orders_meta' : $wpdb->postmeta;
			$owner = $hpos ? 'order_id' : 'post_id';
			$value = $wpdb->get_var( $wpdb->prepare( "SELECT meta_value FROM {$table} WHERE {$owner} = %d AND meta_key = %s", $b->get_id(), Ledger::META_KEY ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fixture selects the active order table and owner column.
			$data  = json_decode( $value, true );
			$data['payments'][0]['provider_refs']['action'] = 'till-action';
			$update = array( 'meta_value' => wp_json_encode( $data ) ); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_query_meta_value -- Simulate a till writing directly to storage.
			$where  = array(
				$owner     => $b->get_id(),
				'meta_key' => Ledger::META_KEY, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_query_meta_key -- Test fixture.
			);
			$wpdb->update( $table, $update, $where );
			if ( $hpos && \Automattic\WooCommerce\Utilities\OrderUtil::is_custom_order_tables_in_sync() ) {
				unset( $where['order_id'] );
				$where['post_id'] = $b->get_id();
				$wpdb->update( $wpdb->postmeta, $update, $where );
			}
		};
		wp_cache_flush();

		// Act.
		( new Payments_Sweeper() )->run();

		// Assert.
		$this->assertContains( $a_id, Sweep_Test_Handler::$calls );
		$this->assertContains( $b_id, Sweep_Test_Handler::$calls );
		$this->assertNotContains( $b_id, array_column( Sweep_Test_Handler::$intents, 0 ), 'B was re-dispatched from a stale read' );
	}

	public function test_sweeper_late_check_counts_a_throwing_status_as_an_attempt(): void {
		// Arrange.
		list( $voided, $voided_id ) = $this->voided_device_leg( 600 );
		$this->backdate_modified( $voided, time() - 7200 );
		list( $later, $later_id ) = $this->leg( 600 );
		$this->backdate_modified( $later, time() - 3600 );
		Sweep_Test_Handler::$on_status = static function ( $row ) use ( $voided_id ): void {
			if ( $row['id'] === $voided_id ) {
				throw new \RuntimeException( 'reader offline' );
			}
		};

		// Act.
		( new Payments_Sweeper() )->run();

		// Assert.
		$refs = $this->row( $voided, $voided_id )['provider_refs'];
		$this->assertSame( 1, $refs['late_attempts'] );
		$this->assertEmpty( $refs['late_checked'] ?? null );
		$this->assertContains( $later_id, Sweep_Test_Handler::$calls );
	}

	public function test_sweeper_late_check_counts_a_malformed_answer_as_an_attempt(): void {
		// Arrange.
		list( $voided, $voided_id ) = $this->voided_device_leg( 600 );
		$this->backdate_modified( $voided, time() - 7200 );
		list( $later, $later_id ) = $this->leg( 600 );
		$this->backdate_modified( $later, time() - 3600 );
		Sweep_Test_Handler::$patch = 'not an answer';

		// Act.
		( new Payments_Sweeper() )->run();

		// Assert.
		$refs = $this->row( $voided, $voided_id )['provider_refs'];
		$this->assertSame( 1, $refs['late_attempts'] );
		$this->assertEmpty( $refs['late_checked'] ?? null );
		$this->assertContains( $later_id, Sweep_Test_Handler::$calls );
		$this->assertSame( 'pending', $this->row( $later, $later_id )['status'] );
	}

	public function test_sweeper_pending_dispatch_with_a_malformed_answer_stays_pending(): void {
		// Arrange.
		list( $order, $id ) = $this->leg( 600, array( 'provider_refs' => array( 'reader' => 'sn-1' ) ) );
		Sweep_Test_Handler::$intent_patch = 'not an answer';

		// Act.
		( new Payments_Sweeper() )->run();

		// Assert.
		$this->assertCount( 1, Sweep_Test_Handler::$intents );
		$this->assertSame( 'pending', $this->row( $order, $id )['status'] );
	}

	public function test_sweeper_late_check_counts_a_pending_answer_as_an_attempt(): void {
		// Arrange.
		list( $order, $id ) = $this->voided_device_leg( 600 );
		Sweep_Test_Handler::$patch = array( 'status' => 'pending' );

		// Act.
		( new Payments_Sweeper() )->run();

		// Assert.
		$row = $this->row( $order, $id );
		$this->assertSame( 1, $row['provider_refs']['late_attempts'] );
		$this->assertArrayNotHasKey( 'late_checked', $row['provider_refs'] );
		$this->assertSame( 'voided', $row['status'] );
		$this->assertContains( $order->get_id(), Payment_Index::order_ids_with_live_legs( 50 ) );
		$content = wp_list_pluck( wc_get_order_notes( array( 'order_id' => $order->get_id() ) ), 'content' );
		$this->assertCount( 0, array_filter( $content, static fn( $note ) => false !== strpos( $note, 'could not be completed' ) ) );
	}

	public function test_sweeper_late_check_ends_unanswered_after_three_pending_answers_with_one_note(): void {
		// Arrange.
		list( $order, $id ) = $this->voided_device_leg( 600 );
		Sweep_Test_Handler::$patch = array( 'status' => 'pending' );
		$sweeper = new Payments_Sweeper();
		$notes = static function () use ( $order ) {
			$content = wp_list_pluck( wc_get_order_notes( array( 'order_id' => $order->get_id() ) ), 'content' );
			return array_filter( $content, static fn( $note ) => false !== strpos( $note, 'could not be completed' ) );
		};

		// Act.
		$sweeper->run();
		for ( $run = 2; $run <= 3; ++$run ) {
			$row = $this->row( $order, $id );
			$row['updated_at_gmt'] = gmdate( 'c', time() - 600 );
			$order = wc_get_order( $order->get_id() );
			$order->update_meta_data( Ledger::META_KEY, wp_json_encode( array( 'schema' => 1, 'payments' => array( $row ) ) ) );
			$order->save_meta_data();
			$sweeper->run();
		}

		// Assert.
		$refs = $this->row( $order, $id )['provider_refs'];
		$this->assertSame( array( $id, $id, $id ), Sweep_Test_Handler::$calls );
		$this->assertSame( 3, $refs['late_attempts'] );
		$this->assertSame( 'unanswered', $refs['late_checked'] );
		$this->assertCount( 1, $notes() );
		$sweeper->run();
		$this->assertSame( array( $id, $id, $id ), Sweep_Test_Handler::$calls );
		$this->assertCount( 1, $notes() );
	}

	public function test_sweeper_late_check_asks_once_per_run_while_writes_fail(): void {
		// Arrange.
		list( $order, $id ) = $this->voided_device_leg( 600 );
		Sweep_Test_Handler::$patch = new \WP_Error( 'test_down', 'Down' );
		$sweeper = new Payments_Sweeper();
		$lose = static fn( $sql ) => is_string( $sql ) && false !== strpos( $sql, Ledger::META_KEY ) && preg_match( '/^\s*(INSERT|UPDATE)/i', $sql ) ? 'SELECT 0' : $sql;
		add_filter( 'query', $lose );

		// Act.
		try {
			$sweeper->run();
			$this->assertSame( array( $id ), Sweep_Test_Handler::$calls );
			$sweeper->run();
			$this->assertSame( array( $id, $id ), Sweep_Test_Handler::$calls );
		} finally {
			remove_filter( 'query', $lose );
		}

		// Assert.
		$this->assertArrayNotHasKey( 'late_attempts', $this->row( $order, $id )['provider_refs'] );
	}

	public function test_sweeper_late_check_ignores_a_non_array_provider_refs(): void {
		// Arrange.
		list( $order, $id ) = $this->voided_device_leg( 600 );
		Sweep_Test_Handler::$patch = array( 'status' => 'voided', 'provider_refs' => 'ch_1' );

		// Act.
		( new Payments_Sweeper() )->run();

		// Assert.
		$refs = $this->row( $order, $id )['provider_refs'];
		$this->assertSame( array( $id ), Sweep_Test_Handler::$calls );
		$this->assertNotFalse( strtotime( $refs['late_checked'] ) );
		$this->assertSame( 'pi_1', $refs['payment_intent'] );
		$this->assertNotContains( $order->get_id(), Payment_Index::order_ids_with_live_legs( 50 ) );
	}

	public function test_sweeper_late_check_write_failure_does_not_end_the_run(): void {
		// Arrange.
		Sweep_Test_Handler::$patch = array( 'status' => 'voided' );
		list( $voided, $voided_id ) = $this->voided_device_leg( 600 );
		$this->backdate_modified( $voided, time() - 7200 );
		list( $later, $later_id ) = $this->leg( 600 );
		$this->backdate_modified( $later, time() - 3600 );
		$losing = false;
		Sweep_Test_Handler::$on_status = static function ( $row ) use ( &$losing, $voided_id ): void {
			$losing = $row['id'] === $voided_id;
		};
		$lose = static function ( $sql ) use ( &$losing ) {
			return $losing && is_string( $sql ) && false !== strpos( $sql, Ledger::META_KEY ) && preg_match( '/^\s*(INSERT|UPDATE)/i', $sql ) ? 'SELECT 0' : $sql;
		};
		$logs = array();
		$capture_log = static function ( $enabled, $message ) use ( &$logs ) {
			$logs[] = $message;
			return false;
		};
		add_filter( 'query', $lose );
		add_filter( 'wcpos_logging', $capture_log, 10, 2 );

		// Act.
		try {
			( new Payments_Sweeper() )->run();
		} finally {
			remove_filter( 'query', $lose );
			remove_filter( 'wcpos_logging', $capture_log, 10 );
		}

		// Assert.
		$this->assertContains( $later_id, Sweep_Test_Handler::$calls );
		$this->assertNotEmpty( array_filter( $logs, static fn( $line ) => false !== strpos( (string) $line, $voided_id ) && false !== strpos( (string) $line, 'late check' ) ) );
	}

	public function test_sweeper_dispatch_passes_the_stored_field_values(): void {
		$this->leg( 600, array( 'provider_refs' => array( 'reader' => 'sn-1' ), 'field_values' => array( 'moto' => true ) ) );

		( new Payments_Sweeper() )->run();

		$this->assertSame( array( 'moto' => true ), Sweep_Test_Handler::$intent_rows[0]['field_values'] );
	}

	public function test_sweeper_actionless_pending_is_dispatched_then_polled(): void {
		list( $order, $id ) = $this->leg( 600, array( 'provider_refs' => array( 'reader' => 'sn-1' ) ) );
		( new Payments_Sweeper() )->run();
		$this->assertSame( array( array( $id, array( 'source' => 'sweep', 'reader' => 'sn-1' ) ) ), Sweep_Test_Handler::$intents );
		$this->assertSame( array(), Sweep_Test_Handler::$calls );
		$row = $this->row( $order, $id );
		$this->assertSame( 'action-1', $row['provider_refs']['action'] );
		$this->assertSame( 'pending', $row['status'] );
		// The next stale pass uses ordinary status, not another dispatch.
		$row['updated_at_gmt'] = gmdate( 'c', time() - 600 );
		$order = wc_get_order( $order->get_id() );
		$order->update_meta_data( Ledger::META_KEY, wp_json_encode( array( 'schema' => 1, 'payments' => array( $row ) ) ) );
		$order->save_meta_data(); // Seed server-owned stamps directly; an order save keeps the stored ones.
		( new Payments_Sweeper() )->run();
		$this->assertCount( 1, Sweep_Test_Handler::$intents );
		$this->assertSame( array( $id ), Sweep_Test_Handler::$calls );
		$this->assertSame( 'captured', $this->row( $order, $id )['status'] );
	}

	public function test_sweeper_indeterminate_intent_leaves_row_untouched(): void {
		Sweep_Test_Handler::$intent_patch = new \WP_Error( 'test_timeout', 'Timeout', array( 'indeterminate' => true ) );
		list( $order, $id ) = $this->leg( 600, array( 'provider_refs' => array() ) );
		$before = $this->row( $order, $id );
		( new Payments_Sweeper() )->run();
		$this->assertSame( $before, $this->row( $order, $id ) );
		$this->assertCount( 1, Sweep_Test_Handler::$intents );
		$this->assertSame( array(), Sweep_Test_Handler::$calls );
	}

	public function test_sweeper_determinate_intent_fails_row_with_error_code(): void {
		Sweep_Test_Handler::$intent_patch = new \WP_Error( 'test_declined', 'Declined' );
		list( $order, $id ) = $this->leg( 600, array( 'provider_refs' => array() ) );
		( new Payments_Sweeper() )->run();
		$row = $this->row( $order, $id );
		$this->assertSame( 'failed', $row['status'] );
		$this->assertSame( 'test_declined', $row['failure_reason'] );
		$this->assertSame( array(), Sweep_Test_Handler::$calls );
	}

	public function test_sweeper_device_row_with_payment_intent_is_polled_not_redispatched(): void {
		Sweep_Test_Handler::$intent_patch = new \WP_Error( 'test_declined', 'Declined' );
		Sweep_Test_Handler::$patch = array( 'status' => 'pending' );
		list( $order, $id ) = $this->leg( 600, array( 'provider_refs' => array( 'payment_intent' => 'pi_1' ) ) );
		( new Payments_Sweeper() )->run();
		$this->assertSame( array(), Sweep_Test_Handler::$intents );
		$this->assertSame( array( $id ), Sweep_Test_Handler::$calls );
		$this->assertSame( 'pending', Ledger::instance()->find( wc_get_order( $order->get_id() ), $id )['status'] );
	}

	public function test_sweeper_voids_an_unanswered_row_when_the_order_is_closed(): void {
		list( $order, $id ) = $this->leg( 600, array( 'provider_refs' => array( 'reader' => 'sn-1' ) ) );
		$order = wc_get_order( $order->get_id() );
		$order->set_status( 'cancelled' );
		$order->save();
		( new Payments_Sweeper() )->run();
		$this->assertSame( array(), Sweep_Test_Handler::$intents );
		// The row is closed through the handler's void (which may recover and cancel a live
		// provider action), never voided blind.
		$this->assertSame( array( array( $id, 'order_closed', 'pending' ) ), Sweep_Test_Handler::$voids );
		$row = Ledger::instance()->find( wc_get_order( $order->get_id() ), $id );
		$this->assertSame( 'voided', $row['status'] );
	}

	/** Trash is reversible, so a hold on a trashed order is released on the same expiry rule, never captured. */
	public function test_sweeper_voids_an_expired_authorization_on_a_trashed_order(): void {
		// Arrange.
		Sweep_Test_Handler::$patch = array( 'status' => 'authorized' );
		list( $order, $id ) = $this->leg(
			600,
			array(
				'status'     => 'authorized',
				'expires_at' => gmdate( 'c', time() - 60 ),
			)
		);
		wc_get_order( $order->get_id() )->delete( false );

		// Act.
		( new Payments_Sweeper() )->run();

		// Assert.
		$this->assertSame( array( $id ), Sweep_Test_Handler::$calls );
		$this->assertSame( array( array( $id, 'expired', 'authorized' ) ), Sweep_Test_Handler::$voids );
		$this->assertSame( 'voided', $this->row( $order, $id )['status'] );
		$this->assertSame( array(), Sweep_Test_Handler::$captures );
		$this->assertSame( 'trash', wc_get_order( $order->get_id() )->get_status() );
	}

	/** Trashing releases nothing by itself, and a trashed order is never captured. */
	public function test_sweeper_leaves_an_unexpired_authorization_on_a_trashed_order_standing(): void {
		// Arrange.
		Sweep_Test_Handler::$patch = array( 'status' => 'authorized' );
		list( $order, $id ) = $this->leg(
			600,
			array(
				'status'     => 'authorized',
				'expires_at' => gmdate( 'c', time() + 3600 ),
			)
		);
		wc_get_order( $order->get_id() )->delete( false );

		// Act.
		( new Payments_Sweeper() )->run();

		// Assert.
		$this->assertSame( array( $id ), Sweep_Test_Handler::$calls );
		$this->assertSame( array(), Sweep_Test_Handler::$voids );
		$this->assertSame( array(), Sweep_Test_Handler::$captures );
		$this->assertSame( 'authorized', $this->row( $order, $id )['status'] );
		$this->assertSame( 'trash', wc_get_order( $order->get_id() )->get_status() );
	}

	/** A paid order moved to the trash is never captured: trash is not a paid status. */
	public function test_sweeper_never_captures_an_unexpired_authorization_on_a_trashed_completed_order(): void {
		// Arrange.
		Sweep_Test_Handler::$patch = array( 'status' => 'authorized' );
		list( $order, $id ) = $this->leg(
			600,
			array(
				'status'     => 'authorized',
				'expires_at' => gmdate( 'c', time() + 3600 ),
			)
		);
		$order->set_status( 'completed' );
		$order->save();
		wc_get_order( $order->get_id() )->delete( false ); // Trashed after it was paid.

		// Act.
		( new Payments_Sweeper() )->run();

		// Assert.
		$this->assertSame( array( $id ), Sweep_Test_Handler::$calls );
		$this->assertSame( array(), Sweep_Test_Handler::$captures );
		$this->assertSame( array(), Sweep_Test_Handler::$voids );
		$this->assertSame( 'authorized', $this->row( $order, $id )['status'] );
		$this->assertSame( 'trash', wc_get_order( $order->get_id() )->get_status() );
	}

	/** An unanswered row on a trashed order is closed like one on a cancelled order. */
	public function test_sweeper_closes_an_unanswered_row_on_a_trashed_order(): void {
		// Arrange.
		list( $order, $id ) = $this->leg( 600, array( 'provider_refs' => array( 'reader' => 'sn-1' ) ) );
		wc_get_order( $order->get_id() )->delete( false );

		// Act.
		( new Payments_Sweeper() )->run();

		// Assert.
		$this->assertSame( array(), Sweep_Test_Handler::$intents );
		$this->assertSame( array( array( $id, 'order_closed', 'pending' ) ), Sweep_Test_Handler::$voids );
		$this->assertSame( 'voided', $this->row( $order, $id )['status'] );
		$this->assertSame( 'trash', wc_get_order( $order->get_id() )->get_status() );
	}

	public function test_sweeper_pending_with_action_is_not_redispatched(): void {
		list( $order, $id ) = $this->leg( 600 );
		( new Payments_Sweeper() )->run();
		$this->assertSame( array(), Sweep_Test_Handler::$intents );
		$this->assertSame( array( $id ), Sweep_Test_Handler::$calls );
		$this->assertSame( 'captured', $this->row( $order, $id )['status'] );
	}

	public function test_sweeper_stale_pending_is_polled_but_fresh_row_is_not(): void {
		list( $stale, $id ) = $this->leg( 600 );
		list( $fresh, $fresh_id ) = $this->leg( 0 );
		( new Payments_Sweeper() )->run();
		$this->assertSame( array( $id ), Sweep_Test_Handler::$calls );
		$this->assertSame( 'captured', $this->row( $stale, $id )['status'] );
		$this->assertSame( 'pending', $this->row( $fresh, $fresh_id )['status'] );
		$this->assertSame( 'pos-partial', wc_get_order( $stale->get_id() )->get_status() );
	}

	/**
	 * Writing another leg must not postpone polling a stale leg.
	 */
	public function test_sweeper_polls_a_stale_leg_after_another_leg_on_the_order_was_written(): void {
		list( $order, $id ) = $this->leg( 600 );
		$rows              = Ledger::instance()->read( $order );
		$rows[]            = array(
			'id'           => wp_generate_uuid4(),
			'method_id'    => 'pos_cash',
			'capture_mode' => 'manual',
			'amount'       => '1.00',
			'status'       => 'captured',
		);
		Ledger_Seed::rows( $order, $rows );

		( new Payments_Sweeper() )->run();

		$this->assertSame( array( $id ), Sweep_Test_Handler::$calls );
	}

	public function test_sweeper_expired_live_row_is_voided_after_status(): void {
		Sweep_Test_Handler::$patch = array( 'status' => 'authorized' );
		list( $order, $id ) = $this->leg( 600, array( 'expires_at' => gmdate( 'c', time() - 60 ) ) );
		( new Payments_Sweeper() )->run();
		$this->assertSame( array( $id ), Sweep_Test_Handler::$calls );
		$this->assertSame( array( array( $id, 'expired', 'authorized' ) ), Sweep_Test_Handler::$voids );
		$this->assertSame( 'voided', $this->row( $order, $id )['status'] );
	}

	public function test_sweeper_captured_or_extended_leg_is_not_voided(): void {
		list( $order, $id ) = $this->leg( 600, array( 'expires_at' => gmdate( 'c', time() - 60 ) ) );
		( new Payments_Sweeper() )->run();
		$this->assertSame( 'captured', $this->row( $order, $id )['status'] );
		Sweep_Test_Handler::$patch = array( 'status' => 'pending', 'expires_at' => gmdate( 'c', time() + 600 ) );
		$this->leg( 600, array( 'expires_at' => gmdate( 'c', time() - 60 ) ) );
		( new Payments_Sweeper() )->run();
		$this->assertSame( array(), Sweep_Test_Handler::$voids );
	}

	public function test_sweeper_missing_handler_and_busy_order_are_skipped(): void {
		list( $missing, $missing_id ) = $this->leg( 600, array( 'capture_mode' => 'unregistered_sweeper_test' ) );
		list( $busy, $busy_id ) = $this->leg( 600 );
		$lock = new Order_Lock();
		$this->assertTrue( $lock->acquire( $busy->get_id() ) );
		try {
			( new Payments_Sweeper() )->run();
			$this->assertSame( array(), Sweep_Test_Handler::$calls );
			$this->assertSame( 'pending', $this->row( $missing, $missing_id )['status'] );
			$this->assertSame( 'pending', $this->row( $busy, $busy_id )['status'] );
		} finally {
			$lock->release( $busy->get_id() );
		}
	}

	public function test_sweeper_does_not_request_a_cancel_twice(): void {
		// A handler that treats cancel as a request stamps void_requested_at and keeps the
		// row pending until the provider confirms; the sweep must not ask again.
		Sweep_Test_Handler::$patch = array( 'status' => 'pending' );
		list( $order, $id ) = $this->leg( 600, array( 'expires_at' => gmdate( 'c', time() - 60 ), 'void_requested_at' => gmdate( 'c', time() - 30 ) ) );
		( new Payments_Sweeper() )->run();
		$this->assertSame( array( $id ), Sweep_Test_Handler::$calls );
		$this->assertSame( array(), Sweep_Test_Handler::$voids );
		$this->assertSame( 'pending', $this->row( $order, $id )['status'] );
	}

	public function test_sweeper_status_error_leaves_expired_row_untouched(): void {
		Sweep_Test_Handler::$patch = new \WP_Error( 'test_provider_unavailable', 'Unavailable' );
		list( $order, $id ) = $this->leg( 600, array( 'expires_at' => gmdate( 'c', time() - 60 ) ) );
		$before = $this->row( $order, $id );
		( new Payments_Sweeper() )->run();
		$this->assertSame( $before, $this->row( $order, $id ) );
		$this->assertSame( array(), Sweep_Test_Handler::$voids );
	}

	public function test_sweeper_amount_mismatch_uses_capture_verification(): void {
		Sweep_Test_Handler::$patch = array( 'status' => 'captured', 'amount' => '999.00' );
		list( $order, $id ) = $this->leg( 600 );
		( new Payments_Sweeper() )->run();
		$this->assertSame( 'failed', $this->row( $order, $id )['status'] );
		$this->assertSame( 'amount_mismatch', $this->row( $order, $id )['failure_reason'] );
	}

	public function test_sweeper_batch_cap_selects_oldest_modified_first(): void {
		add_filter( 'wcpos_payments_sweep_batch_size', static function () { return 1; } );
		list( $newer, $newer_id ) = $this->leg( 600 );
		list( $older, $older_id ) = $this->leg( 1200 );
		// Written straight to the table: on the CPT datastore wp_insert_post() stamps
		// post_modified to now on every update, so set_date_modified() would not stick.
		$this->backdate_modified( $newer, time() - 600 );
		$this->backdate_modified( $older, time() - 1200 );
		( new Payments_Sweeper() )->run();
		$this->assertSame( array( $older_id ), Sweep_Test_Handler::$calls );
		$this->assertSame( 'pending', $this->row( $newer, $newer_id )['status'] );
	}

	public function test_sweeper_threshold_and_created_timestamp_fallback(): void {
		add_filter( 'wcpos_payments_sweep_threshold', static function () { return 1000; } );
		$this->leg( 600 );
		list( $order, $id ) = $this->leg( 1200 );
		$rows = Ledger::instance()->read( $order );
		unset( $rows[0]['updated_at_gmt'] );
		$order->update_meta_data( Ledger::META_KEY, wp_json_encode( array( 'schema' => 1, 'payments' => $rows ) ) );
		$order->save_meta_data(); // Seed server-owned stamps directly; an order save keeps the stored ones.
		( new Payments_Sweeper() )->run();
		$this->assertSame( array( $id ), Sweep_Test_Handler::$calls );
	}

	public function test_sweeper_reaches_a_paid_order_that_still_holds_an_authorization(): void {
		// A captured leg on a completed order has nothing to reconcile: no live index, not polled.
		list( $settled ) = $this->leg( 600, array( 'status' => 'captured' ) );
		$settled->set_status( 'completed' );
		$settled->save();
		// An authorization that completed the order and then lapsed is exactly what the
		// sweep exists for — a status filter would never see it (Codex review, #1904).
		Sweep_Test_Handler::$patch = array( 'status' => 'authorized' );
		list( $order, $id ) = $this->leg( 600, array( 'status' => 'authorized', 'expires_at' => gmdate( 'c', time() - 60 ) ) );
		$order->set_status( 'completed' );
		$order->save();
		( new Payments_Sweeper() )->run();
		$this->assertSame( array( $id ), Sweep_Test_Handler::$calls );
		$this->assertSame( 'voided', $this->row( $order, $id )['status'] );
		// Never unwound (§3.3); flagged where staff look instead.
		$this->assertSame( 'completed', wc_get_order( $order->get_id() )->get_status() );
		$notes = wp_list_pluck( wc_get_order_notes( array( 'order_id' => $order->get_id() ) ), 'content' );
		$this->assertNotEmpty( array_filter( $notes, static fn( $note ) => false !== strpos( $note, 'expired after the order was marked paid' ) ) );
		$this->assertEmpty( wc_get_order( $order->get_id() )->get_meta( Ledger::LIVE_LEG_META_KEY, false ) );
	}

	public function test_sweeper_registers_single_ten_minute_schedule(): void {
		wp_clear_scheduled_hook( Payments_Sweeper::HOOK );
		$sweeper = new Payments_Sweeper();
		$sweeper->register_hooks();
		$first = wp_next_scheduled( Payments_Sweeper::HOOK );
		$sweeper->register_hooks();
		$this->assertSame( $first, wp_next_scheduled( Payments_Sweeper::HOOK ) );
		$this->assertSame( 'wcpos_ten_minutes', wp_get_schedule( Payments_Sweeper::HOOK ) );
		$this->assertSame( 600, wp_get_schedules()['wcpos_ten_minutes']['interval'] );
		wp_clear_scheduled_hook( Payments_Sweeper::HOOK );
	}

	public function test_sweeper_full_balance_expired_authorization_never_completes_order(): void {
		Sweep_Test_Handler::$patch = array( 'status' => 'authorized' );
		list( $order, $id ) = $this->leg( 600, array( 'expires_at' => gmdate( 'c', time() - 60 ) ) );
		$order->set_total( '20.00' );
		$order->save();
		( new Payments_Sweeper() )->run();
		$this->assertSame( 'voided', $this->row( $order, $id )['status'] );
		$this->assertNull( wc_get_order( $order->get_id() )->get_date_paid() );
		$this->assertSame( 'pos-open', wc_get_order( $order->get_id() )->get_status() );
	}

	public function test_sweeper_split_capture_does_not_count_an_authorization_about_to_expire(): void {
		list( $order, $id ) = $this->leg( 600 );
		$rows = Ledger::instance()->read( $order );
		$expired = array_merge( $rows[0], array( 'id' => wp_generate_uuid4(), 'amount' => '80.00', 'status' => 'authorized', 'expires_at' => gmdate( 'c', time() - 60 ) ) );
		$order->set_total( '100.00' );
		$order->save(); // The ledger save reads core totals from storage.
		Ledger_Seed::rows( $order, array( $rows[0], $expired ) );
		$rows = Ledger::instance()->read( $order );
		foreach ( $rows as &$row ) { $row['updated_at_gmt'] = gmdate( 'c', time() - 600 ); }
		unset( $row );
		$order->update_meta_data( Ledger::META_KEY, wp_json_encode( array( 'schema' => 1, 'payments' => $rows ) ) );
		$order->save_meta_data(); // Seed server-owned stamps directly; an order save keeps the stored ones.
		Sweep_Test_Handler::$patch = array( 'status' => 'captured' );
		Sweep_Test_Handler::$preserve_authorized = true;
		( new Payments_Sweeper() )->run();
		$this->assertSame( 'captured', $this->row( $order, $id )['status'] );
		$this->assertSame( 'voided', $this->row( $order, $expired['id'] )['status'] );
		$this->assertNull( wc_get_order( $order->get_id() )->get_date_paid() );
		$this->assertSame( 'pos-partial', wc_get_order( $order->get_id() )->get_status() );
	}

	public function test_sweeper_captures_a_standing_authorization_on_a_completed_order(): void {
		// A full-balance authorization completes the order (§3.3), the order leaves the
		// open-orders set the app resumes from, and a manual-capture provider is never
		// asked to capture. The sweep owes that capture (wcpos/roadmap#169).
		Sweep_Test_Handler::$patch = array( 'status' => 'authorized' );
		list( $order, $id ) = $this->leg( 600, array( 'status' => 'authorized', 'expires_at' => gmdate( 'c', time() + 3600 ) ) );
		$order->set_status( 'completed' );
		$order->save();
		( new Payments_Sweeper() )->run();
		$this->assertSame( array( array( $id, 'authorized', 'sweep' ) ), Sweep_Test_Handler::$captures );
		$this->assertSame( array(), Sweep_Test_Handler::$voids );
		$this->assertSame( 'captured', $this->row( $order, $id )['status'] );
		$this->assertSame( 'completed', wc_get_order( $order->get_id() )->get_status() );
		$this->assertEmpty( wc_get_order( $order->get_id() )->get_meta( Ledger::LIVE_LEG_META_KEY, false ) );
	}

	/** D9: only captured money pays a sale (ADR 0040 rule 1); an authorization on an order already covered is never captured on top. */
	public function test_sweeper_never_captures_an_authorization_on_an_order_its_captured_tenders_cover(): void {
		// Arrange: a live authorization, and captured cash that covers the whole total.
		Sweep_Test_Handler::$patch = array( 'status' => 'authorized' );
		list( $order, $id ) = $this->leg(
			600,
			array(
				'status'     => 'authorized',
				'expires_at' => gmdate( 'c', time() + 3600 ),
			)
		);
		$rows   = Ledger::instance()->read( wc_get_order( $order->get_id() ) );
		$rows[] = array(
			'id'           => wp_generate_uuid4(),
			'method_id'    => 'pos_cash',
			'capture_mode' => 'manual',
			'amount'       => '92.95',
			'status'       => 'captured',
		);
		Ledger_Seed::rows( wc_get_order( $order->get_id() ), $rows, false );
		$order = wc_get_order( $order->get_id() );
		$order->set_status( 'processing' );
		$order->save();

		// Act.
		( new Payments_Sweeper() )->run();

		// Assert.
		$this->assertSame( array( $id ), Sweep_Test_Handler::$calls );
		$this->assertSame( array(), Sweep_Test_Handler::$captures );
		$this->assertSame( 'authorized', $this->row( $order, $id )['status'] );
	}

	public function test_sweeper_leaves_an_authorization_on_an_in_progress_order_to_its_till(): void {
		// A partial authorization keeps the order open; the till that owns the leg resumes
		// it on reload and may still cancel it, so the sweep does not pre-empt that.
		Sweep_Test_Handler::$patch = array( 'status' => 'authorized' );
		list( $order, $id ) = $this->leg( 600, array( 'status' => 'authorized', 'expires_at' => gmdate( 'c', time() + 3600 ) ) );
		( new Payments_Sweeper() )->run();
		$this->assertSame( array(), Sweep_Test_Handler::$captures );
		$this->assertSame( 'authorized', $this->row( $order, $id )['status'] );
		// An authorization pays nothing (ADR 0040 D6), so the order stays open, not partial.
		$this->assertSame( 'pos-open', wc_get_order( $order->get_id() )->get_status() );
	}

	public function test_sweeper_does_not_capture_an_authorization_being_cancelled(): void {
		Sweep_Test_Handler::$patch = array( 'status' => 'authorized' );
		list( $order, $id ) = $this->leg( 600, array( 'status' => 'authorized', 'void_requested_at' => gmdate( 'c', time() - 30 ) ) );
		$order->set_status( 'completed' );
		$order->save();
		( new Payments_Sweeper() )->run();
		$this->assertSame( array(), Sweep_Test_Handler::$captures );
		$this->assertSame( 'authorized', $this->row( $order, $id )['status'] );
	}

	public static function capture_veto_marks(): array {
		return array(
			'valid mark'     => array( array( 'code' => 'wcpos_test_refused', 'message' => 'Refused.', 'at' => '2026-11-29T00:00:00+00:00' ), false ),
			'malformed mark' => array( array( 'code' => '', 'message' => 'Refused.' ), true ),
		);
	}

	/**
	 * @dataProvider capture_veto_marks
	 */
	public function test_sweeper_never_captures_a_row_whose_capture_was_refused( $mark, bool $captured ): void {
		Sweep_Test_Handler::$patch = array( 'status' => 'authorized' );
		list( $order, $id ) = $this->leg( 600, array( 'status' => 'authorized', 'expires_at' => gmdate( 'c', time() + 3600 ) ) );
		$rows = Ledger::instance()->read( $order );
		$rows[0][ Ledger::CAPTURE_VETO_KEY ] = $mark;
		$order->update_meta_data( Ledger::META_KEY, wp_json_encode( array( 'schema' => 1, 'payments' => $rows ) ) );
		$order->save_meta_data();
		$order->set_status( 'completed' );
		$order->save();

		( new Payments_Sweeper() )->run();

		if ( $captured ) {
			$this->assertSame( array( array( $id, 'authorized', 'sweep' ) ), Sweep_Test_Handler::$captures );
			$this->assertSame( 'captured', $this->row( $order, $id )['status'] );
		} else {
			$this->assertSame( array(), Sweep_Test_Handler::$captures );
			$this->assertSame( 'authorized', $this->row( $order, $id )['status'] );
			$this->assertSame( 'wcpos_test_refused', $this->row( $order, $id )[ Ledger::CAPTURE_VETO_KEY ]['code'] );
		}
		$this->assertSame( array(), Sweep_Test_Handler::$voids );
		$this->assertSame( 'completed', wc_get_order( $order->get_id() )->get_status() );
	}

	public function test_sweeper_voids_an_expired_authorization_whose_capture_was_refused(): void {
		// Arrange.
		Sweep_Test_Handler::$patch = array( 'status' => 'authorized' );
		list( $order, $id ) = $this->leg( 600, array( 'status' => 'authorized', 'expires_at' => gmdate( 'c', time() - 60 ) ) );
		$rows = Ledger::instance()->read( $order );
		$rows[0][ Ledger::CAPTURE_VETO_KEY ] = array( 'code' => 'wcpos_test_refused', 'message' => 'Refused.', 'at' => '2026-11-29T00:00:00+00:00' );
		$order->update_meta_data( Ledger::META_KEY, wp_json_encode( array( 'schema' => 1, 'payments' => $rows ) ) );
		$order->save_meta_data();
		$order->set_status( 'completed' );
		$order->save();

		// Act.
		( new Payments_Sweeper() )->run();

		// Assert.
		$this->assertSame( array(), Sweep_Test_Handler::$captures );
		$this->assertSame( array( array( $id, 'expired', 'authorized' ) ), Sweep_Test_Handler::$voids );
		$row = $this->row( $order, $id );
		$this->assertSame( 'voided', $row['status'] );
		$this->assertSame( 'wcpos_test_refused', $row[ Ledger::CAPTURE_VETO_KEY ]['code'] );
		$order = wc_get_order( $order->get_id() );
		$this->assertSame( 'completed', $order->get_status() );

		// Arrange.
		$rows = Ledger::instance()->read( $order );
		$rows[0]['updated_at_gmt'] = gmdate( 'c', time() - 600 );
		$order->update_meta_data( Ledger::META_KEY, wp_json_encode( array( 'schema' => 1, 'payments' => $rows ) ) );
		$order->save_meta_data();

		// Act.
		( new Payments_Sweeper() )->run();

		// Assert.
		$this->assertSame( 1, count( Sweep_Test_Handler::$voids ) );
		$this->assertSame( array(), Sweep_Test_Handler::$captures );
	}

	public function test_sweeper_never_captures_on_a_cancelled_or_refunded_order(): void {
		// Cancelled and refunded are outside the in-progress set too, but they are not paid:
		// charging a customer for an order staff cancelled is the one thing the sweep must
		// never do (Greptile/Codex on #1926). The hold lapses at expires_at instead.
		Sweep_Test_Handler::$patch = array( 'status' => 'authorized' );
		foreach ( array( 'cancelled', 'refunded', 'on-hold' ) as $status ) {
			list( $order, $id ) = $this->leg( 600, array( 'status' => 'authorized', 'expires_at' => gmdate( 'c', time() + 3600 ) ) );
			$order->set_status( $status );
			$order->save();
			( new Payments_Sweeper() )->run();
			$this->assertSame( array(), Sweep_Test_Handler::$captures, $status );
			$this->assertSame( 'authorized', $this->row( $order, $id )['status'], $status );
		}
	}

	public function test_sweeper_leaves_an_authorize_only_provider_alone(): void {
		// A handler without capture() answers unsupported: authorized is that provider's
		// settled state, so the sweep asks once per run and records nothing.
		$logs = array();
		$capture_log = static function ( $enabled, $message ) use ( &$logs ) {
			$logs[] = $message;
			return false;
		};
		add_filter( 'wcpos_logging', $capture_log, 10, 2 );
		Sweep_Test_Handler::$patch = array( 'status' => 'authorized' );
		Sweep_Test_Handler::$capture_patch = new \WP_Error( 'wcpos_capture_mode_unsupported', 'Unsupported', array( 'status' => 501 ) );
		list( $order, $id ) = $this->leg( 600, array( 'status' => 'authorized' ) );
		$order->set_status( 'completed' );
		$order->save();
		try {
			( new Payments_Sweeper() )->run();
		} finally {
			remove_filter( 'wcpos_logging', $capture_log, 10 );
		}
		$this->assertCount( 1, Sweep_Test_Handler::$captures );
		$this->assertSame( 'authorized', $this->row( $order, $id )['status'] );
		$this->assertSame( array(), Sweep_Test_Handler::$voids );
		// Only our line matters: the Logger's dedup flush can emit an earlier test's
		// "repeated N times" through the same filter, so a bare count is order-fragile.
		$this->assertSame( array(), $this->refusal_logs( $logs ) );
	}

	public function test_sweeper_refused_capture_leaves_the_authorization_standing(): void {
		$logs = array();
		$capture_log = static function ( $enabled, $message ) use ( &$logs ) {
			$logs[] = $message;
			return false;
		};
		add_filter( 'wcpos_logging', $capture_log, 10, 2 );
		Sweep_Test_Handler::$patch = array( 'status' => 'authorized' );
		Sweep_Test_Handler::$capture_patch = new \WP_Error( 'wcpos_provider_error', 'Declined by the provider' );
		list( $order, $id ) = $this->leg( 600, array( 'status' => 'authorized', 'expires_at' => gmdate( 'c', time() + 3600 ) ) );
		$order->set_status( 'completed' );
		$order->save();
		try {
			( new Payments_Sweeper() )->run();
		} finally {
			remove_filter( 'wcpos_logging', $capture_log, 10 );
		}
		$this->assertCount( 1, Sweep_Test_Handler::$captures );
		$this->assertSame( 'authorized', $this->row( $order, $id )['status'] );
		$this->assertSame( array(), Sweep_Test_Handler::$voids );
		$this->assertCount( 1, $this->refusal_logs( $logs ) );
		$this->assertStringContainsString( 'capture refused: Declined by the provider', $this->refusal_logs( $logs )[0] );
		// Still live: the next run asks again, and expiry still voids it.
		$this->assertNotEmpty( wc_get_order( $order->get_id() )->get_meta( Ledger::LIVE_LEG_META_KEY, false ) );
	}

	public function test_sweeper_capture_uses_capture_verification(): void {
		Sweep_Test_Handler::$patch = array( 'status' => 'authorized' );
		Sweep_Test_Handler::$capture_patch = array( 'status' => 'captured', 'amount' => '999.00' );
		list( $order, $id ) = $this->leg( 600, array( 'status' => 'authorized' ) );
		$order->set_status( 'completed' );
		$order->save();
		( new Payments_Sweeper() )->run();
		$this->assertSame( 'failed', $this->row( $order, $id )['status'] );
		$this->assertSame( 'amount_mismatch', $this->row( $order, $id )['failure_reason'] );
	}

	/** The sweep's capture-refusal lines out of everything the logging filter saw. */
	/** The sweep asks about an attempt only once it is older than the threshold, and never about one awaiting the customer. */
	public function test_sweeper_asks_only_about_an_indexed_attempt_older_than_the_threshold(): void {
		// Arrange: a stranded attempt and an invoice awaiting the customer, both just sent; neither order is paid.
		$stranded = $this->pos_order();
		$invoiced = $this->pos_order();
		$attempt  = wp_generate_uuid4();
		$awaiting = wp_generate_uuid4();
		Ledger_Seed::attempt( $stranded, $attempt, 'wcpos_paid_test', 'sent' );
		Ledger_Seed::attempt( $invoiced, $awaiting, 'wcpos_sent_test' );

		// Act: a sweep inside the threshold, then one past it.
		( new Payments_Sweeper() )->run();
		$young = Attempts::of( wc_get_order( $stranded->get_id() ) )->get( $attempt );
		add_filter( 'wcpos_payments_sweep_threshold', '__return_zero' );
		try {
			( new Payments_Sweeper() )->run();
		} finally {
			remove_filter( 'wcpos_payments_sweep_threshold', '__return_zero' );
		}

		// Assert: the unanswered attempt is handed to a human, never cancelled; the invoice is not asked.
		$this->assertNull( $young['attention_at_gmt'] );
		$swept = Attempts::of( wc_get_order( $stranded->get_id() ) )->get( $attempt );
		$this->assertSame( 'sent', $swept['fate'] );
		$this->assertNotNull( $swept['attention_at_gmt'] );
		$waiting = Attempts::of( wc_get_order( $invoiced->get_id() ) )->get( $awaiting );
		$this->assertSame( array( 'sent', null ), array( $waiting['fate'], $waiting['attention_at_gmt'] ) );
		$this->assertNotNull( $waiting['awaiting'] );
	}

	/** An open POS order with nothing on it. */
	private function pos_order(): \WC_Order {
		$order = wc_create_order();
		$order->set_created_via( 'woocommerce-pos' );
		$order->set_status( 'pos-open' );
		$order->set_total( '92.95' );
		$order->save();
		return $order;
	}

	private function refusal_logs( array $logs ): array {
		return array_values( array_filter( $logs, static fn( $line ) => false !== strpos( (string) $line, 'capture refused' ) ) );
	}

	/** Backdate an order's modified stamp in whichever order table is active. */
	private function backdate_modified( \WC_Order $order, int $timestamp ): void {
		global $wpdb;
		$stamp = gmdate( 'Y-m-d H:i:s', $timestamp );
		if ( \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled() ) {
			$wpdb->update( $wpdb->prefix . 'wc_orders', array( 'date_updated_gmt' => $stamp ), array( 'id' => $order->get_id() ) );
		} else {
			$wpdb->update( $wpdb->posts, array( 'post_modified_gmt' => $stamp, 'post_modified' => $stamp ), array( 'ID' => $order->get_id() ) );
			clean_post_cache( $order->get_id() );
		}
	}

	private function row( \WC_Order $order, string $id ): array {
		return Ledger::instance()->find( wc_get_order( $order->get_id() ), $id );
	}

	private function voided_device_leg( int $age, array $refs = array() ): array {
		return $this->leg( $age, array( 'status' => 'voided', 'capture_mode' => 'device', 'provider' => 'sweep_test', 'provider_refs' => array( 'payment_intent' => 'pi_1' ) + $refs ) );
	}

	private function leg( int $age, array $extra = array() ): array {
		// Existing polling fixtures represent already-dispatched provider legs.
		$extra = array_merge( array( 'provider_refs' => array( 'action' => 'existing-action' ) ), $extra );
		$order = wc_create_order();
		$order->set_created_via( 'woocommerce-pos' );
		$order->set_status( 'pos-open' );
		$order->set_total( '92.95' );
		$order->save(); // The ledger save reads core totals from storage.
		$row = array_merge( array( 'id' => wp_generate_uuid4(), 'method_id' => 'pos_card', 'capture_mode' => 'sweep_test', 'amount' => '20.00', 'status' => 'pending' ), $extra );
		Ledger_Seed::rows( $order, array( $row ) );
		$rows = Ledger::instance()->read( $order );
		$rows[0]['updated_at_gmt'] = gmdate( 'c', time() - $age );
		$rows[0]['created_at_gmt'] = gmdate( 'c', time() - $age );
		$order->update_meta_data( Ledger::META_KEY, wp_json_encode( array( 'schema' => 1, 'payments' => $rows ) ) );
		$order->save_meta_data(); // Seed server-owned stamps directly; an order save keeps the stored ones.
		return array( $order, $row['id'] );
	}
}

class Sweep_Test_Handler extends Manual_Handler {
	public static $intents = array();
	public static $intent_rows = array();
	public static $intent_patch = array();
	public function intent( array $row, array $context ) {
		self::$intents[] = array( $row['id'], $context );
		self::$intent_rows[] = $row;
		return self::$intent_patch;
	}
	public static $calls = array();
	public static $on_status = null;
	public static $voids = array();
	public static $patch = array();
	public static $preserve_authorized = false;
	public static $captures = array();
	public static $capture_patch = array();
	public function status( array $row ) {
		self::$calls[] = $row['id'];
		if ( self::$on_status ) {
			( self::$on_status )( $row );
		}
		return self::$preserve_authorized && 'authorized' === $row['status'] ? $row : self::$patch;
	}
	public function void( array $row, string $reason ) {
		self::$voids[] = array( $row['id'], $reason, $row['status'] );
		return array( 'status' => 'voided' );
	}
	public function capture( array $row, array $context ) {
		self::$captures[] = array( $row['id'], $row['status'], $context['source'] ?? null );
		return self::$capture_patch;
	}
}
