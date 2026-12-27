<?php
/**
 * A refused opening's money belongs to the session already on the register.
 *
 * @package WCPOS\WooCommercePOS\Tests\Services
 */

namespace WCPOS\WooCommercePOS\Tests\Services;

use WCPOS\WooCommercePOS\Payments\Contract\Completion_History;
use WCPOS\WooCommercePOS\Payments\Contract\Completion_Stamp;
use WCPOS\WooCommercePOS\Payments\Contract\Ledger;
use WCPOS\WooCommercePOS\Services\Cash_Movement_Store;
use WCPOS\WooCommercePOS\Services\Closure_Store;
use WCPOS\WooCommercePOS\Services\Fiscal_Record_Store;
use WCPOS\WooCommercePOS\Services\Fiscal_Record_Writers;
use WCPOS\WooCommercePOS\Services\Register_Session_Store;
use WCPOS\WooCommercePOS\Services\Session_Carry;
use WCPOS\WooCommercePOS\Services\Session_Figures;
use WCPOS\WooCommercePOS\Sync\Pos_Uuid;
use WCPOS\WooCommercePOS\Tests\API\WCPOS_REST_Unit_Test_Case;
use WCPOS\WooCommercePOS\Tests\Helpers\Ledger_Seed;
use WCPOS\WooCommercePOS\Tests\Helpers\Register_Sale;

/** Exercise the register, ledger, closure and correction writers together. */
class Test_Joined_Sessions extends WCPOS_REST_Unit_Test_Case {
	use Closure_Test_Fixture {
		tearDown as fixture_teardown;
	}

	/** Fiscal sequences committed by the fixtures.
	 *
	 * @var array
	 */
	private $sequences = array();

	/** Restore the writer hooks after WordPress has reset them between tests. */
	public function setUp(): void {
		parent::setUp();
		$writers = Fiscal_Record_Writers::instance();
		add_action( 'wcpos_sale_completed', array( $writers, 'handle_sale_completed' ), 10, 2 );
		add_action( 'wcpos_payment_corrected', array( $writers, 'handle_correction' ), 10, 4 );
		foreach ( array( 'sale', 'late_sale', 'late_movement' ) as $type ) {
			$key = 'wcpos_fiscal_sequence_' . $type;
			$this->sequences[ $key ] = get_option( $key, null );
		}
	}

	/** Undo the committed sequence increments along with the orders and register rows. */
	public function tearDown(): void {
		$this->fixture_teardown();
		foreach ( $this->sequences as $key => $value ) {
			if ( null === $value ) {
				delete_option( $key );
			} else {
				update_option( $key, $value, false );
			}
		}
	}

	/** A second till's opening, available before either upload.
	 *
	 * @param array $open Session on the register.
	 */
	private function opening( array $open ): array {
		return array(
			'id' => wp_generate_uuid4(),
			'register_id' => $open['register_id'],
			'store_id' => $open['store_id'],
			'opened_at_gmt' => '2026-09-11 08:30:00',
			'opened_by' => get_current_user_id(),
			'expected_float' => '45',
			'counted_float' => '50',
		);
	}

	/** Submit the refused opening and read the row it left.
	 *
	 * @param array $open Session on the register.
	 */
	private function join( array $open ): array {
		$fields = $this->opening( $open );
		$store = new Register_Session_Store();
		$error = $store->create( $fields );
		$this->assertWPError( $error );
		$this->assertSame( 'wcpos_session_already_open', $error->get_error_code() );
		$row = $store->get( $fields['id'] );
		$this->assertSame( $open['id'], $row['joined_session_id'] );
		return $row;
	}

	/** Count the drawer and submit its closure.
	 *
	 * @param array $open Session on the register.
	 */
	private function close_drawer( array $open ): array {
		if ( 'open' === $open['status'] ) {
			$open = ( new Register_Session_Store() )->transition(
				$open,
				array(
					'status' => 'counting',
					'counting_started_at_gmt' => '2026-09-11 11:00:00',
				)
			);
		}
		return ( new Closure_Store() )->create( $this->closure_fields( $open ) );
	}

	/** Complete a sale with the given tender amounts.
	 *
	 * @param array $session Opening fields or saved session.
	 * @param array $tenders Amounts by method.
	 */
	private function sale( array $session, array $tenders = array( 'pos_cash' => '1.09' ) ): \WC_Order {
		$order = wc_create_order();
		$order->set_created_via( 'woocommerce-pos' );
		$order->set_status( 'pos-open' );
		$order->set_total( '1.09' );
		$order->save();
		$origin = array(
			'register_id' => $session['register_id'],
			'session_id' => $session['id'],
		);
		foreach ( $tenders as $method => $amount ) {
			$row = Register_Sale::cash(
				$order,
				$origin + array(
					'method_id' => $method,
					'amount' => $amount,
				),
				$origin
			);
			$this->assertIsArray( $row );
		}
		$order = wc_get_order( $order->get_id() );
		$this->assertSame( 'completed', $order->get_status() );
		return $order;
	}

	/** Bind a full cash refund to the till that paid it out.
	 *
	 * @param \WC_Order $order Parent sale.
	 * @param array     $session Refunding session.
	 */
	private function refund( \WC_Order $order, array $session ): int {
		$refund = new \WC_Order_Refund();
		$refund->set_parent_id( $order->get_id() );
		$refund->set_amount( '1.09' );
		$refund->update_meta_data( '_wcpos_session', $session['id'] );
		$refund->update_meta_data( Session_Figures::REFUND_DESTINATION_META, 'cash' );
		return $refund->save();
	}

	/** Send a movement at the till's clock time.
	 *
	 * @param array  $session Sending session.
	 * @param string $type Movement type.
	 * @param string $amount Cash amount.
	 * @param int    $offset Device offset in hours.
	 */
	private function move_cash( array $session, string $type, string $amount, int $offset = 0 ): array {
		$row = ( new Cash_Movement_Store() )->create(
			array(
				'id' => wp_generate_uuid4(),
				'session_id' => $session['id'],
				'type' => $type,
				'amount' => $amount,
				'reason' => 'Drawer change',
				'actor' => get_current_user_id(),
				'created_at_gmt' => gmdate( 'Y-m-d H:i:s', time() + $offset * HOUR_IN_SECONDS ),
			)
		);
		$this->assertNotWPError( $row );
		return $row;
	}

	/** A sale can reach the ledger before its opening reaches the register. */
	public function test_joined_sale_uploaded_before_the_refusal_counts_in_expected_cash(): void {
		$open = $this->closure_session( null, 'open' );
		$fields = $this->opening( $open );
		$this->sale( $fields );
		$this->assertWPError( ( new Register_Session_Store() )->create( $fields ) );
		$this->assertSame( '101.0900', Session_Figures::for_session( $open )->expected()['cash'] );
	}

	/** A joined sale adds only its payment to the drawer. */
	public function test_joined_sale_uploaded_after_the_refusal_counts_in_expected_cash(): void {
		$open = $this->closure_session( null, 'open' );
		$order = $this->sale( $this->join( $open ) );
		$figures = Session_Figures::for_session( $open );
		$this->assertSame( '101.0900', $figures->expected()['cash'] );
		$this->assertSame( '100.0000', $figures->terms()['float'] );
		$this->assertSame( 1, $figures->sales_count() );
		$this->assertSame( array( $order->get_id() ), $figures->sale_order_ids() );
	}

	/** A late sale corrects the numbered closure without changing it. */
	public function test_joined_sale_after_the_close_is_a_late_sale_on_the_open_sessions_closure(): void {
		$open = $this->closure_session( null, 'open' );
		$joined = $this->join( $open );
		$closure = $this->close_drawer( $open );
		$order = $this->sale( $joined );
		$records = ( new Fiscal_Record_Store() )->list(
			array(
				'type' => 'late_sale',
				'order_id' => $order->get_id(),
			)
		);
		$this->assertSame( '100.0000', $closure['expected']['cash'] );
		$this->assertSame( $closure, ( new Closure_Store() )->get( $closure['id'] ) );
		$this->assertCount( 1, $records );
		$this->assertSame( $closure['id'], $records[0]['closure_id'] );
		$this->assertSame( '1.0900', $records[0]['payload']['expected_delta']['cash'] );
	}

	/** Card takings stay out of cash. */
	public function test_joined_card_sale_counts_in_its_tender(): void {
		$open = $this->closure_session( null, 'open' );
		$this->sale( $this->join( $open ), array( 'pos_card' => '1.09' ) );
		$expected = Session_Figures::for_session( $open )->expected();
		$this->assertSame( '100.0000', $expected['cash'] );
		$this->assertSame( '1.0900', $expected['card'] );
	}

	/** Each part of a split lands in its own tender. */
	public function test_joined_split_sale_counts_each_part(): void {
		$open = $this->closure_session( null, 'open' );
		$this->sale(
			$this->join( $open ),
			array(
				'pos_cash' => '0.50',
				'pos_card' => '0.59',
			)
		);
		$expected = Session_Figures::for_session( $open )->expected();
		$this->assertSame( '100.5000', $expected['cash'] );
		$this->assertSame( '0.5900', $expected['card'] );
	}

	/** Two cash payments across the tills settle one sale. */
	public function test_order_paid_in_both_sessions_counts_once(): void {
		$open = $this->closure_session( null, 'open' );
		$joined = $this->join( $open );
		$order = wc_create_order();
		$order->set_created_via( 'woocommerce-pos' );
		$order->set_status( 'pos-open' );
		$order->set_total( '1.09' );
		$order->save();
		foreach ( array(
			$open['id'] => '0.50',
			$joined['id'] => '0.59',
		) as $session_id => $amount ) {
			$origin = array(
				'register_id' => $open['register_id'],
				'session_id' => $session_id,
			);
			$row = Register_Sale::cash(
				$order,
				$origin + array(
					'method_id' => 'pos_cash',
					'amount' => $amount,
				),
				$origin
			);
			$this->assertIsArray( $row );
		}
		$this->assertSame( 'completed', wc_get_order( $order->get_id() )->get_status() );

		$figures = Session_Figures::for_session( $open );
		$this->assertSame( '101.0900', $figures->expected()['cash'] );
		$this->assertSame( 1, $figures->sales_count() );
		$this->assertSame( array( $order->get_id() ), $figures->order_ids() );
		$this->assertSame( array( $order->get_id() ), $figures->sale_order_ids() );
		$this->assertCount( 2, $figures->ledger_row_ids() );
	}

	/** The joined till both took the payment and refunded it. */
	public function test_joined_refund_counts_in_expected_cash(): void {
		$open = $this->closure_session( null, 'open' );
		$joined = $this->join( $open );
		$id = $this->refund( $this->sale( $joined ), $joined );
		$figures = Session_Figures::for_session( $open );
		$this->assertSame( array( $id ), $figures->refund_ids() );
		$this->assertSame( '100.0000', $figures->expected()['cash'] );
		$closure = $this->close_drawer( $open );
		$this->assertSame( $closure['id'], wc_get_order( $id )->get_meta( '_wcpos_closure', true ) );
	}

	/** A different till on the register refunded the joined sale. */
	public function test_refund_of_a_joined_sale_in_the_open_session(): void {
		$open = $this->closure_session( null, 'open' );
		$this->refund( $this->sale( $this->join( $open ) ), $open );
		$this->assertSame( '100.0000', Session_Figures::for_session( $open )->expected()['cash'] );
	}

	/** Both directions of cash movement affect the open drawer. */
	public function test_joined_movements_count_in_expected_cash(): void {
		$open = $this->closure_session( null, 'open' );
		$joined = $this->join( $open );
		$this->move_cash( $joined, 'paid_in', '10' );
		$this->move_cash( $joined, 'paid_out', '5' );
		$this->assertSame( '105.0000', Session_Figures::for_session( $open )->expected()['cash'] );
	}

	/** Voiding a paid-in movement on the joined till restores the open drawer's balance. */
	public function test_joined_movement_voided_under_its_own_session(): void {
		$open = $this->closure_session( null, 'open' );
		$joined = $this->join( $open );
		$movement = $this->move_cash( $joined, 'paid_in', '10' );
		$this->assertSame( '110.0000', Session_Figures::for_session( $open )->expected()['cash'] );

		$void = ( new Cash_Movement_Store() )->create(
			array(
				'id' => wp_generate_uuid4(),
				'session_id' => $joined['id'],
				'type' => 'void',
				'voids' => $movement['id'],
				'amount' => '0',
				'reason' => '',
				'actor' => get_current_user_id(),
				'created_at_gmt' => gmdate( 'Y-m-d H:i:s' ),
			)
		);
		$this->assertNotWPError( $void );
		$this->assertSame( '100.0000', Session_Figures::for_session( $open )->expected()['cash'] );
	}

	/** A till ahead or behind the store may still send movements. */
	public function test_joined_movements_ignore_the_till_clock(): void {
		foreach ( array( 2, -2 ) as $offset ) {
			$open = $this->closure_session( null, 'open' );
			$this->move_cash( $this->join( $open ), 'paid_in', '5', $offset );
			$this->assertSame( '105.0000', Session_Figures::for_session( $open )->expected()['cash'] );
		}
	}

	/** A movement arriving after the close has one correction on that closure. */
	public function test_joined_movement_after_the_close_is_a_late_movement(): void {
		$open = $this->closure_session( null, 'open' );
		$joined = $this->join( $open );
		$closure = $this->close_drawer( $open );
		$row = $this->move_cash( $joined, 'paid_in', '5' );
		$records = ( new Fiscal_Record_Store() )->list(
			array(
				'type' => 'late_movement',
				'closure_id' => $closure['id'],
			)
		);
		$this->assertCount( 1, $records );
		$this->assertSame( $row['id'], $records[0]['source_id'] );
	}

	/** The same id keeps its original refusal even after the register closes. */
	public function test_refused_opening_replay_answers_the_same_refusal(): void {
		$open = $this->closure_session( null, 'open' );
		$fields = $this->opening( $open );
		$store = new Register_Session_Store();
		$first = $store->create( $fields );
		$this->assertWPError( $first );
		$this->assertSame( 'wcpos_session_already_open', $first->get_error_code() );
		$this->assertSame( 409, $first->get_error_data()['status'] );
		$this->assertTrue( $first->get_error_data()['joined'] );
		$this->assertSame( $open['id'], $first->get_error_data()['session_id'] );
		$row = $store->get( $fields['id'] );
		$this->assertSame( 'closed', $row['status'] );
		$this->assertSame( $row['created_at_gmt'], $row['counting_started_at_gmt'] );
		$this->assertSame( $row['created_at_gmt'], $row['closed_at_gmt'] );
		$this->assertNull( $row['closed_by'] );
		$this->assertSame( '5.0000', $row['opening_variance'] );
		foreach ( array( 'open', 'closed' ) as $status ) {
			if ( 'closed' === $status ) {
				$this->close_drawer( $open );
			}
			$error = $store->create( $fields );
			$this->assertWPError( $error );
			$this->assertSame( $first->get_error_code(), $error->get_error_code() );
			$this->assertSame( $first->get_error_message(), $error->get_error_message() );
			$this->assertSame( $first->get_error_data(), $error->get_error_data() );
			$this->assertSame( array( $row ), $store->joined_to( $open['id'] ) );
		}
	}

	/** Moving a register must keep the new opening's sales out of the previous store's closure. */
	public function test_opening_for_another_store_is_not_joined(): void {
		global $wpdb;
		$store = new Register_Session_Store();
		$cases = array(
			array( 456, 123 ),
			array( 456, null ),
			array( null, 456 ),
		);
		foreach ( $cases as list( $open_store_id, $opening_store_id ) ) {
			$open = $this->closure_session( null, 'open' );
			if ( null === $open_store_id ) {
				$wpdb->update( $store->table_name(), array( 'store_id' => null ), array( 'id' => $open['id'] ) );
				$open = $store->get( $open['id'] );
			}
			$fields = $this->opening( $open );
			$fields['store_id'] = $opening_store_id;
			$error = $store->create( $fields );
			$this->assertWPError( $error );
			$this->assertSame( 'wcpos_session_already_open', $error->get_error_code() );
			$this->assertSame( 409, $error->get_error_data()['status'] );
			$this->assertSame( $open['id'], $error->get_error_data()['session_id'] );
			$this->assertArrayNotHasKey( 'joined', $error->get_error_data() );
			$this->assertNull( $store->get( $fields['id'] ) );
			$this->assertSame( array(), $store->joined_to( $open['id'] ) );

			$before = Session_Figures::for_session( $open );
			$snapshot = array();
			foreach ( array( 'expected', 'terms', 'sales_count', 'sale_order_ids', 'order_ids', 'ledger_row_ids', 'ledger_rows', 'refund_ids', 'refund_versions', 'movements' ) as $method ) {
				$snapshot[ $method ] = $before->$method();
			}
			$this->sale( $fields );
			$after = Session_Figures::for_session( $open );
			foreach ( $snapshot as $method => $value ) {
				$this->assertSame( $value, $after->$method(), $method );
			}
		}
	}

	/** Joining during the count still affects the close. */
	public function test_session_joined_while_counting_counts_in_the_closure(): void {
		$counting = $this->closure_session();
		$this->sale( $this->join( $counting ) );
		$this->assertSame( '101.0900', $this->close_drawer( $counting )['expected']['cash'] );
	}

	/** A joined sale changes the expected cash after the manager approved the count. */
	public function test_session_joined_after_the_approval_needs_a_new_one(): void {
		$threshold = static function () {
			return '0.50';
		};
		add_filter( 'wcpos_session_variance_threshold', $threshold );
		try {
			$sessions = new Register_Session_Store();
			$manager = self::factory()->user->create();
			$counted = array( 'cash' => '100' );
			$counting = $sessions->approve( $this->closure_session(), $manager, $counted );
			$this->assertNotWPError( $counting );
			$this->assertSame( $manager, $counting['approved_by'] );
			$this->sale( $this->join( $counting ) );

			$counting = $sessions->get( $counting['id'] );
			$fields = $this->closure_fields( $counting );
			$fields['counted'] = $counted;
			$closures = new Closure_Store();
			$error = $closures->create( $fields );
			$this->assertWPError( $error );
			$this->assertSame( 'wcpos_override_refused', $error->get_error_code() );
			$this->assertSame( 'counting', $sessions->get( $counting['id'] )['status'] );
			$this->assertNull( $closures->for_session( $counting['id'] ) );
		} finally {
			remove_filter( 'wcpos_session_variance_threshold', $threshold );
		}
	}

	/** Both refused tills contribute once, newest sale first. */
	public function test_two_joined_sessions_count_once_each(): void {
		$open = $this->closure_session( null, 'open' );
		$first = $this->sale( $this->join( $open ) );
		$second = $this->sale( $this->join( $open ) );
		$figures = Session_Figures::for_session( $open );
		$this->assertSame( '102.1800', $figures->expected()['cash'] );
		$this->assertSame( 2, $figures->sales_count() );
		$this->assertSame( array( $second->get_id(), $first->get_id() ), $figures->order_ids() );
		$this->assertSame( $figures->order_ids(), $figures->sale_order_ids() );
		$this->assertCount( 2, $figures->ledger_row_ids() );
	}

	/** Joining elsewhere leaves the entire snapshot on this register alone. */
	public function test_figures_without_a_joined_session_are_unchanged(): void {
		$open = $this->closure_session( null, 'open' );
		$this->refund( $this->sale( $open ), $open );
		$this->move_cash( $open, 'paid_in', '5' );
		$before = Session_Figures::for_session( $open );
		$methods = array( 'expected', 'terms', 'sales_count', 'sale_order_ids', 'order_ids', 'ledger_row_ids', 'ledger_rows', 'refund_ids', 'refund_versions', 'movements' );
		$snapshot = array();
		foreach ( $methods as $method ) {
			$snapshot[ $method ] = $before->$method();
		}

		$other = $this->join( $this->closure_session( null, 'open' ) );
		$this->refund( $this->sale( $other ), $other );
		$this->move_cash( $other, 'paid_out', '10' );
		$after = Session_Figures::for_session( $open );
		foreach ( $snapshot as $method => $value ) {
			$this->assertSame( $value, $after->$method(), $method );
		}
	}

	/** The only numbered closure spans the joined receipt and stamps its payment. */
	public function test_close_counts_and_stamps_joined_sales(): void {
		global $wpdb;
		$open = $this->closure_session( null, 'open' );
		$joined = $this->join( $open );
		$order = $this->sale( $joined );
		$sale = ( new Fiscal_Record_Store() )->find_sale( $order->get_id() );
		$this->assertSame( $joined['id'], $sale['session_id'] );
		$closure = $this->close_drawer( $open );
		$store = new Closure_Store();
		$this->assertSame( array( $closure ), $store->list( array( 'register_id' => $open['register_id'] ) ) );
		$this->assertSame( '1.0900', $closure['period_sales_total'] );
		$this->assertSame( $sale['id'], $closure['first_receipt_id'] );
		$this->assertSame( $sale['id'], $closure['last_receipt_id'] );
		$this->assertSame( $closure['id'], Ledger::instance()->read( wc_get_order( $order->get_id() ) )[0]['closure_id'] );
		$table = ( new Register_Session_Store() )->table_name();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Test-owned table.
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT number, closure_id, closure FROM {$table} WHERE id = %s", $joined['id'] ), ARRAY_A );
		$this->assertSame( array( null, null, null ), array_values( $row ) );
	}

	/** A later opening on the same register starts with just its float. */
	public function test_next_session_does_not_count_the_joined_sale(): void {
		$open = $this->closure_session( null, 'open' );
		$this->sale( $this->join( $open ) );
		$this->close_drawer( $open );
		$next = $this->closure_session( $open['register_id'], 'open' );
		$figures = Session_Figures::for_session( $next );
		$this->assertSame( '100.0000', $figures->expected()['cash'] );
		$this->assertSame( array(), $figures->sale_order_ids() );
	}

	/** A joined session can neither close independently nor trigger a recount. */
	public function test_closure_for_a_joined_session_is_refused(): void {
		$open = $this->closure_session( null, 'open' );
		$joined = $this->join( $open );
		$store = new Closure_Store();
		$fields = $this->closure_fields( $joined );
		$error = $store->create( $fields );
		$this->assertWPError( $error );
		$this->assertSame( 'wcpos_closure_session_invalid', $error->get_error_code() );
		$this->assertSame( 409, $error->get_error_data()['status'] );
		$closure = $this->close_drawer( $open );
		$error = $store->create( $fields );
		$this->assertWPError( $error );
		$this->assertSame( 'wcpos_closure_session_invalid', $error->get_error_code() );
		$this->assertSame( 409, $error->get_error_data()['status'] );
		$records = ( new Fiscal_Record_Store() )->list(
			array(
				'type' => 'recount',
				'closure_id' => $closure['id'],
			)
		);
		$this->assertSame( array(), $records );
	}

	/** What can happen to the drawer a joined session belongs to before its closure arrives. */
	public static function provide_drawer_counting_or_gone(): array {
		return array(
			'counting' => array( 'counting' ),
			'gone' => array( 'gone' ),
		);
	}

	/** The refusal does not depend on the state of the session that was joined.
	 *
	 * @dataProvider provide_drawer_counting_or_gone
	 * @param string $state State of the session on the register.
	 */
	public function test_closure_for_a_joined_session_is_refused_with_its_drawer_counting_or_gone( string $state ): void {
		global $wpdb;
		$sessions = new Register_Session_Store();
		$open = $this->closure_session( null, 'open' );
		$joined = $this->join( $open );
		if ( 'gone' === $state ) {
			$wpdb->delete( $sessions->table_name(), array( 'id' => $open['id'] ) );
			$this->assertNull( $sessions->get( $open['id'] ) );
		} else {
			$counting = array(
				'status' => 'counting',
				'counting_started_at_gmt' => '2026-09-11 11:00:00',
			);
			$sessions->transition( $open, $counting );
			$this->assertSame( 'counting', $sessions->get( $open['id'] )['status'] );
		}

		$store = new Closure_Store();
		$fields = $this->closure_fields( $joined );
		$error = $store->create( $fields );
		$this->assertWPError( $error );
		$this->assertSame( 'wcpos_closure_session_invalid', $error->get_error_code() );
		$this->assertSame( 409, $error->get_error_data()['status'] );
		$this->assertNull( $store->get( $fields['id'] ) );
		$this->assertSame( array(), $store->list( array( 'register_id' => $open['register_id'] ) ) );
		$this->assertSame( $joined, $sessions->get( $joined['id'] ) );
	}

	/** Occupy the target after carry's preflight so the opening itself is refused. */
	public function test_carry_to_a_busy_register_saves_no_joined_session(): void {
		$source = $this->closure_session( null, 'open' );
		$target = $this->create_register( array( 'store_id' => 456 ) );
		$this->closure_registers[] = $target['id'];
		$ids = array(
			'closure_id' => wp_generate_uuid4(),
			'session_id' => wp_generate_uuid4(),
		);
		$occupied = null;
		$race = function ( $sql ) use ( $target, &$occupied ) {
			if ( null === $occupied && false !== strpos( $sql, "GET_LOCK( 'wcpos_register_" . $target['id'] ) ) {
				$occupied = true;
				$occupied = $this->closure_session( $target['id'], 'open' );
			}
			return $sql;
		};
		add_filter( 'query', $race );
		try {
			$error = ( new Session_Carry() )->carry( $source, $target, $ids, '2026-09-11 12:00:00' );
		} finally {
			remove_filter( 'query', $race );
		}
		$this->assertWPError( $error );
		$this->assertSame( 'wcpos_session_already_open', $error->get_error_code() );
		$this->assertSame( $occupied['id'], $error->get_error_data()['session_id'] );
		$this->assertArrayNotHasKey( 'joined', $error->get_error_data() );
		$this->assertNull( ( new Register_Session_Store() )->get( $ids['session_id'] ) );
	}

	/** A card payment corrected to cash after closing moves both tenders on the same closure. */
	public function test_joined_tender_correction_after_the_close(): void {
		$open = $this->closure_session( null, 'open' );
		$order = $this->sale( $this->join( $open ), array( 'pos_card' => '1.09' ) );
		$ledger = Ledger::instance();
		$card = $ledger->read( $order )[0];
		$closure = $this->close_drawer( $open );
		$this->assertIsArray( $ledger->correct( wc_get_order( $order->get_id() ), $card['id'], 'pos_cash' ) );
		$late = ( new Fiscal_Record_Store() )->list(
			array(
				'type' => 'late_sale',
				'order_id' => $order->get_id(),
			)
		);
		$this->assertCount( 1, $late );
		$this->assertSame( $closure['id'], $late[0]['closure_id'] );
		$this->assertSame( 'tender_correction', $late[0]['payload']['kind'] );
		$this->assertSame( '1.0900', $late[0]['payload']['expected_delta']['cash'] );
		$this->assertSame( '-1.0900', $late[0]['payload']['expected_delta']['card'] );
	}

	/** Open an unpaid order for one tea at 1.09. */
	private function tea_order(): \WC_Order {
		$order = wc_create_order();
		$order->set_created_via( 'woocommerce-pos' );
		$order->set_status( 'pos-open' );
		$order->update_meta_data( Pos_Uuid::META_KEY, wp_generate_uuid4() );
		$order->save();
		return $this->add_tea( $order );
	}

	/** Reopen the order and add one more tea at 1.09.
	 *
	 * @param \WC_Order $order Order.
	 */
	private function add_tea( \WC_Order $order ): \WC_Order {
		$order = $this->reopen( $order );
		$item = new \WC_Order_Item_Product();
		$item->set_name( 'Tea' );
		$item->set_quantity( 1 );
		$item->set_subtotal( '0.99' );
		$item->set_total( '0.99' );
		$item->set_taxes(
			array(
				'total' => array( 7 => '0.10' ),
				'subtotal' => array( 7 => '0.10' ),
			)
		);
		$order->add_item( $item );
		$teas = count( $order->get_items() );
		$order->remove_order_items( 'tax' );
		$tax = new \WC_Order_Item_Tax();
		$tax->set_rate_id( 7 );
		$tax->set_label( 'VAT 10%' );
		$tax->set_rate_percent( '10' );
		$tax->set_tax_total( $teas * 0.10 );
		$order->add_item( $tax );
		$order->set_cart_tax( $teas * 0.10 );
		$order->set_total( $teas * 1.09 );
		$order->save();
		return wc_get_order( $order->get_id() );
	}

	/** Reopen a completed order.
	 *
	 * @param \WC_Order $order Order.
	 */
	private function reopen( \WC_Order $order ): \WC_Order {
		$order = wc_get_order( $order->get_id() );
		$order->set_status( 'pos-open' );
		$order->save();
		return wc_get_order( $order->get_id() );
	}

	/** Take cash at a till, which completes the order once it is covered.
	 *
	 * @param \WC_Order $order   Order.
	 * @param array     $session Session taking the money.
	 * @param string    $amount  Cash amount.
	 */
	private function pay( \WC_Order $order, array $session, string $amount = '1.09' ): void {
		$origin = array(
			'register_id' => $session['register_id'],
			'session_id' => $session['id'],
		);
		$row = Register_Sale::cash(
			$order,
			$origin + array(
				'method_id' => 'pos_cash',
				'amount' => $amount,
			),
			$origin
		);
		$this->assertIsArray( $row );
	}

	/** Reopen a paid order and complete it at a till with nothing left to pay.
	 *
	 * @param \WC_Order $order   Order.
	 * @param array     $session Completing session.
	 */
	private function complete_again( \WC_Order $order, array $session ): void {
		Register_Sale::complete(
			$this->reopen( $order ),
			array(
				'register_id' => $session['register_id'],
				'session_id' => $session['id'],
			)
		);
	}

	/** One entry of the app's list of counted sales.
	 *
	 * @param \WC_Order  $order Order.
	 * @param int        $count Completions counted.
	 * @param array|null $facts Figures the app held, or null when it sends none.
	 */
	private function listed( \WC_Order $order, int $count, ?array $facts = null ): array {
		$entry = array(
			'order_uuid' => $order->get_meta( Pos_Uuid::META_KEY ),
			'count' => $count,
		);
		return null === $facts ? $entry : $entry + array( 'counted_facts' => $facts );
	}

	/** Count the drawer and build a closure that lists the sales the app counted.
	 *
	 * @param array $open   Session on the register.
	 * @param array $listed Counted sales.
	 */
	private function listing_fields( array $open, array $listed ): array {
		$counting = ( new Register_Session_Store() )->transition(
			$open,
			array(
				'status' => 'counting',
				'counting_started_at_gmt' => '2026-09-11 11:00:00',
			)
		);
		$fields = $this->closure_fields( $counting );
		$fields['breakdowns']['counted_sales'] = $listed;
		return $fields;
	}

	/** Refuse late sales while the sale records still land.
	 *
	 * @param callable $work Work to run.
	 */
	private function with_late_sales_refused( callable $work ): void {
		$stuck = static fn( $value, $old ) => $old;
		add_filter( 'pre_update_option_wcpos_fiscal_sequence_late_sale', $stuck, 10, 2 );
		try {
			$work();
		} finally {
			remove_filter( 'pre_update_option_wcpos_fiscal_sequence_late_sale', $stuck, 10 );
		}
	}

	/** Sale figures for a signed number of teas and sales.
	 *
	 * @param int $teas  Teas.
	 * @param int $sales Sales.
	 */
	private function tea_facts( int $teas, int $sales ): array {
		return array(
			'transaction_count' => $sales,
			'items_sold' => (string) $teas,
			'discounts' => array(
				'count' => 0,
				'amount' => '0.0000',
			),
			'tax_rates' => array(
				7 => array(
					'rate' => 7,
					'name' => 'VAT 10%',
					'net' => wc_format_decimal( $teas * 0.99, 4 ),
					'tax' => wc_format_decimal( $teas * 0.10, 4 ),
					'gross' => wc_format_decimal( $teas * 1.09, 4 ),
				),
			),
		);
	}

	/** The order's late sales, oldest first.
	 *
	 * @param \WC_Order $order Order.
	 */
	private function late_sales( \WC_Order $order ): array {
		return array_reverse(
			( new Fiscal_Record_Store() )->list(
				array(
					'type' => 'late_sale',
					'order_id' => $order->get_id(),
				)
			)
		);
	}

	/** The sale figures of the order's late sales, oldest first.
	 *
	 * @param \WC_Order $order Order.
	 */
	private function late_facts( \WC_Order $order ): array {
		return array_column( array_column( $this->late_sales( $order ), 'payload' ), 'sale_facts' );
	}

	/** Which of the two tills sharing a drawer completes the order first. */
	public static function provide_completion_orders(): array {
		return array(
			'joined till first' => array( true ),
			'open till first' => array( false ),
		);
	}

	/** Each completion is a sale, but the drawer holds the order's items once.
	 *
	 * @dataProvider provide_completion_orders
	 * @param bool $joined_first Whether the joined till completes the order first.
	 */
	public function test_sale_completed_in_both_sessions_counts_twice_with_its_items_once( bool $joined_first ): void {
		$open = $this->closure_session( null, 'open' );
		$joined = $this->join( $open );
		list( $first, $second ) = $joined_first ? array( $joined, $open ) : array( $open, $joined );
		$order = $this->tea_order();
		$this->pay( $order, $first );
		$this->complete_again( $order, $second );

		$figures = Session_Figures::for_session( $open );
		$this->assertSame( array( $first['id'], $second['id'] ), array_column( Completion_History::of( wc_get_order( $order->get_id() ) )->entries(), 'session' ) );
		$this->assertSame( 2, $figures->sales_count() );
		$this->assertSame( array( $order->get_id() ), $figures->sale_order_ids() );
		$this->assertSame( '1', $figures->items_sold() );
		$this->assertSame( $this->tea_facts( 1, 2 )['tax_rates'], $figures->tax_rates() );
		$this->assertSame( '101.0900', $figures->expected()['cash'] );
	}

	/** A completion that names no till takes the sale from none. */
	public function test_completion_without_a_session_leaves_the_joined_sale_in_the_drawer(): void {
		$open = $this->closure_session( null, 'open' );
		$joined = $this->join( $open );
		$order = $this->tea_order();
		$this->pay( $order, $joined );
		$this->complete_again( $order, $joined );
		$order = wc_get_order( $order->get_id() );
		$history = json_decode( (string) $order->get_meta( Completion_Stamp::META_KEY ), true );
		$this->assertCount( 2, $history );
		$history[1]['session'] = null;
		$order->update_meta_data( Completion_Stamp::META_KEY, wp_json_encode( $history ) );
		$order->save();

		$figures = Session_Figures::for_session( $open );
		$this->assertSame( 1, $figures->sales_count() );
		$this->assertSame( array( $order->get_id() ), $figures->sale_order_ids() );
		$this->assertSame( '1', $figures->items_sold() );
		$this->assertSame( '101.0900', $figures->expected()['cash'] );
	}

	/** Without history the last payment decides: the drawer has the sale when a joined till took it. */
	public function test_order_without_history_paid_last_in_the_joined_session_counts(): void {
		$open = $this->closure_session( null, 'open' );
		$joined = $this->join( $open );
		$elsewhere = $this->closure_session( null, 'open' );
		$paid = function ( array $first, array $last ): \WC_Order {
			$order = $this->tea_order();
			$rows = array();
			foreach ( array(
				'2026-09-11T09:00:00Z' => array( $first['id'], '0.50' ),
				'2026-09-11T10:00:00Z' => array( $last['id'], '0.59' ),
			) as $time => list( $session_id, $amount ) ) {
				$rows[] = array(
					'id' => wp_generate_uuid4(),
					'method_id' => 'pos_cash',
					'kind' => 'cash',
					'status' => 'captured',
					'session_id' => $session_id,
					'amount' => $amount,
					'created_at_gmt' => $time,
				);
			}
			Ledger_Seed::rows( $order, $rows, false );
			remove_action( 'woocommerce_order_status_changed', array( Completion_Stamp::class, 'on_status_changed' ), 5 );
			try {
				$order->set_status( 'completed' );
				$order->save();
			} finally {
				add_action( 'woocommerce_order_status_changed', array( Completion_Stamp::class, 'on_status_changed' ), 5, 4 );
			}
			$saved = wc_get_order( $order->get_id() );
			$this->assertTrue( Completion_History::of( $saved )->is_empty() );
			return $saved;
		};

		$here = $paid( $elsewhere, $joined );
		$figures = Session_Figures::for_session( $open );
		$this->assertSame( 1, $figures->sales_count() );
		$this->assertSame( array( $here->get_id() ), $figures->sale_order_ids() );
		$this->assertSame( '1', $figures->items_sold() );
		$this->assertSame( '100.5900', $figures->expected()['cash'] );

		$paid( $joined, $elsewhere );
		$figures = Session_Figures::for_session( $open );
		$this->assertSame( 1, $figures->sales_count() );
		$this->assertSame( array( $here->get_id() ), $figures->sale_order_ids() );
		$this->assertSame( '1', $figures->items_sold() );
		$this->assertSame( '101.0900', $figures->expected()['cash'] );
	}

	/** The app at the open till may never have seen the joined till's sale. */
	public function test_unlisted_joined_sale_is_corrected_once_after_the_close(): void {
		$open = $this->closure_session( null, 'open' );
		$joined = $this->join( $open );
		$order = $this->tea_order();
		$this->pay( $order, $joined );
		$fields = $this->listing_fields( $open, array() );
		$closure = ( new Closure_Store() )->create( $fields );
		$this->assertSame( '101.0900', $closure['expected']['cash'] );

		$late = $this->late_sales( $order );
		$this->assertCount( 1, $late );
		$this->assertSame( $closure['id'], $late[0]['closure_id'] );
		$this->assertSame( $joined['id'], $late[0]['session_id'] );
		$this->assertSame( array(), $late[0]['payload']['tender_rows'] );
		$this->assertSame( $this->tea_facts( 1, 1 ), $late[0]['payload']['sale_facts'] );

		$this->assertSame( $closure['id'], ( new Closure_Store() )->create( $fields )['id'] );
		Fiscal_Record_Writers::instance()->correct_unlisted_sales( $closure );
		$this->assertSame( $late, $this->late_sales( $order ) );
	}

	/** A sale the app counted needs nothing more. */
	public function test_listed_joined_sale_gets_no_correction(): void {
		$open = $this->closure_session( null, 'open' );
		$order = $this->tea_order();
		$this->pay( $order, $this->join( $open ) );
		$closure = ( new Closure_Store() )->create( $this->listing_fields( $open, array( $this->listed( $order, 1 ) ) ) );
		$this->assertSame( '101.0900', $closure['expected']['cash'] );
		$this->assertSame( array(), $this->late_sales( $order ) );
	}

	/** The second completion adds its payment, one sale and only the added tea.
	 *
	 * @dataProvider provide_completion_orders
	 * @param bool $joined_first Whether the joined till completes the order first.
	 */
	public function test_reopened_joined_sale_after_the_close_writes_one_correction( bool $joined_first ): void {
		$open = $this->closure_session( null, 'open' );
		$joined = $this->join( $open );
		list( $first, $second ) = $joined_first ? array( $joined, $open ) : array( $open, $joined );
		$order = $this->tea_order();
		$this->pay( $order, $first );
		$closure = ( new Closure_Store() )->create( $this->listing_fields( $open, array( $this->listed( $order, 1 ) ) ) );
		$this->pay( $this->add_tea( $order ), $second );

		$late = $this->late_sales( $order );
		$this->assertCount( 1, $late );
		$this->assertSame( $closure['id'], $late[0]['closure_id'] );
		$this->assertSame( $second['id'], $late[0]['session_id'] );
		$this->assertCount( 1, $late[0]['payload']['tender_rows'] );
		$this->assertSame( array( 'cash' => '1.0900' ), $late[0]['payload']['expected_delta'] );
		$this->assertSame( $this->tea_facts( 1, 1 ), $late[0]['payload']['sale_facts'] );

		Fiscal_Record_Writers::instance()->correct_unlisted_sales( $closure );
		Fiscal_Record_Writers::instance()->retry( wc_get_order( $order->get_id() ) );
		$this->assertSame( $late, $this->late_sales( $order ) );
	}

	/** Two late completions are two sales of the same tea. */
	public function test_two_late_completions_in_one_drawer_hold_the_items_once(): void {
		$open = $this->closure_session( null, 'open' );
		$joined = $this->join( $open );
		$closure = ( new Closure_Store() )->create( $this->listing_fields( $open, array() ) );
		$order = $this->tea_order();
		$this->pay( $order, $joined );
		$this->complete_again( $order, $open );

		$late = $this->late_sales( $order );
		$this->assertCount( 2, $late );
		$this->assertSame( array( $closure['id'], $closure['id'] ), array_column( $late, 'closure_id' ) );
		$this->assertCount( 2, array_unique( array_column( $late, 'corrects_record_id' ) ) );
		$this->assertSame( array( '1.0900', '0.0000' ), array_column( array_column( array_column( $late, 'payload' ), 'expected_delta' ), 'cash' ) );
		$this->assertSame( array( $this->tea_facts( 1, 1 ), $this->tea_facts( 0, 1 ) ), $this->late_facts( $order ) );
	}

	/** The tea leaves the closed drawer when another register sells it again. */
	public function test_joined_sale_completed_again_on_another_register_gives_its_items_back(): void {
		$open = $this->closure_session( null, 'open' );
		$order = $this->tea_order();
		$this->pay( $order, $this->join( $open ) );
		$closure = ( new Closure_Store() )->create( $this->listing_fields( $open, array( $this->listed( $order, 1 ) ) ) );
		$elsewhere = $this->closure_session( null, 'open' );
		$this->complete_again( $order, $elsewhere );

		$late = $this->late_sales( $order );
		$this->assertCount( 1, $late );
		$this->assertSame( $closure['id'], $late[0]['closure_id'] );
		$this->assertSame( array(), $late[0]['payload']['tender_rows'] );
		$this->assertSame( array( $this->tea_facts( -1, 0 ) ), $this->late_facts( $order ) );
		$figures = Session_Figures::for_session( $elsewhere );
		$this->assertSame( 1, $figures->sales_count() );
		$this->assertSame( '1', $figures->items_sold() );
	}

	/** Both tills' late payments reach the closed drawer when another register completes the sale. */
	public function test_payments_from_both_sessions_share_one_correction(): void {
		$open = $this->closure_session( null, 'open' );
		$joined = $this->join( $open );
		$closure = ( new Closure_Store() )->create( $this->listing_fields( $open, array() ) );
		$order = $this->tea_order();
		$this->pay( $order, $joined, '0.30' );
		$this->pay( $order, $open, '0.20' );
		$this->assertSame( array(), $this->late_sales( $order ) );
		$this->pay( $order, $this->closure_session( null, 'open' ), '0.59' );

		$late = $this->late_sales( $order );
		$this->assertCount( 1, $late );
		$this->assertSame( $closure['id'], $late[0]['closure_id'] );
		$this->assertSame( array( '0.30', '0.20' ), array_column( $late[0]['payload']['tender_rows'], 'amount' ) );
		$this->assertSame( array( 'cash' => '0.5000' ), $late[0]['payload']['expected_delta'] );
		$this->assertSame( array(), $this->late_facts( $order ) );
	}

	/** A refused correction waits for the sweep, which writes it once. */
	public function test_parked_joined_late_sale_is_recovered_once(): void {
		$open = $this->closure_session( null, 'open' );
		$order = $this->tea_order();
		$this->pay( $order, $this->join( $open ) );
		$closure = null;
		$this->with_late_sales_refused(
			function () use ( $open, &$closure ): void {
				$closure = ( new Closure_Store() )->create( $this->listing_fields( $open, array() ) );
			}
		);
		$this->assertIsArray( $closure );
		$this->assertSame( array(), $this->late_sales( $order ) );
		$completion = Completion_History::of( wc_get_order( $order->get_id() ) )->latest();
		$parked = json_decode( (string) wc_get_order( $order->get_id() )->get_meta( Fiscal_Record_Writers::PENDING_META_KEY ), true );
		$this->assertSame( array( 'late_sale:' . $completion['id'] ), array_keys( $parked ) );

		Fiscal_Record_Writers::instance()->retry( wc_get_order( $order->get_id() ) );
		Fiscal_Record_Writers::instance()->retry( wc_get_order( $order->get_id() ) );
		$late = $this->late_sales( $order );
		$this->assertCount( 1, $late );
		$this->assertSame( $closure['id'], $late[0]['closure_id'] );
		$this->assertSame( array( $this->tea_facts( 1, 1 ) ), $this->late_facts( $order ) );
		$this->assertSame( '', (string) wc_get_order( $order->get_id() )->get_meta( Fiscal_Record_Writers::PENDING_META_KEY ) );
	}

	/** An older app at the open till lists only the completion it made itself. */
	public function test_list_naming_one_of_two_completions_ends_with_two_sales_and_one_set_of_items(): void {
		$open = $this->closure_session( null, 'open' );
		$order = $this->tea_order();
		$this->pay( $order, $this->join( $open ) );
		$this->pay( $this->add_tea( $order ), $open );
		$counted = $this->tea_facts( 2, 1 );
		$closure = ( new Closure_Store() )->create( $this->listing_fields( $open, array( $this->listed( $order, 1, $counted ) ) ) );

		// The app counted one sale of two teas, so the correction owes one more sale and no tea.
		$this->assertSame( '102.1800', $closure['expected']['cash'] );
		$late = $this->late_sales( $order );
		$this->assertCount( 1, $late );
		$this->assertSame( $closure['id'], $late[0]['closure_id'] );
		$this->assertSame( array(), $late[0]['payload']['tender_rows'] );
		$this->assertSame( array( $this->tea_facts( 0, 1 ) ), $this->late_facts( $order ) );
	}
}
