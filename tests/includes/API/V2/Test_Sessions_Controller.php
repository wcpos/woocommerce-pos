<?php
/**
 * Sessions REST tests.
 *
 * @package WCPOS\WooCommercePOS\Tests\API\V2
 */

namespace WCPOS\WooCommercePOS\Tests\API\V2;

use WCPOS\WooCommercePOS\Services\Auth;
use WCPOS\WooCommercePOS\Services\Register_Session_Store;
use WCPOS\WooCommercePOS\Services\Session_Figures;
use WCPOS\WooCommercePOS\Services\Cash_Movement_Store;
use WCPOS\WooCommercePOS\Services\Closure_Store;
use WCPOS\WooCommercePOS\Services\Fiscal_Record_Store;
use WCPOS\WooCommercePOS\Payments\Contract\Ledger;
use WCPOS\WooCommercePOS\Services\Store_Reach;
use WCPOS\WooCommercePOS\Tests\API\WCPOS_REST_Unit_Test_Case;
use WCPOS\WooCommercePOS\Tests\Helpers\Ledger_Seed;

/** Session and movement REST contracts. */
class Test_Sessions_Controller extends WCPOS_REST_Unit_Test_Case {
	use \WCPOS\WooCommercePOS\Tests\Services\Session_Expected_Tests;
	use \WCPOS\WooCommercePOS\Tests\Services\Register_Fixture;

	/** Registers created by this test, including rows committed by void transactions.
	 *
	 * @var array
	 */
	private $register_ids = array();

	/** The sale sequence option before the test; a carry's closure COMMITs the ledger's bump.
	 *
	 * @var string|null
	 */
	private $sale_sequence;

	/** Remove this test's committed bookkeeping after the framework rollback. */
	public function tearDown(): void {
		parent::tearDown();
		global $wpdb;
		foreach ( $this->register_ids as $id ) {
			// Movements live on the session rows, so they go with them; a carry commits the sale's fiscal row.
			foreach ( array( new Register_Session_Store(), new Fiscal_Record_Store() ) as $store ) {
				$wpdb->delete( $store->table_name(), array( 'register_id' => $id ) );
			}
		}
		$wpdb->query( 'COMMIT' );
		if ( null === $this->sale_sequence ) {
			delete_option( 'wcpos_fiscal_sequence_sale' );
		} else {
			update_option( 'wcpos_fiscal_sequence_sale', $this->sale_sequence, false );
		}
	}

	/** Install owners and grant cash management, the expected cash and the no-sale drawer. */
	public function setUp(): void {
		parent::setUp();
		$this->sale_sequence = get_option( 'wcpos_fiscal_sequence_sale', null );
		( new Register_Session_Store() )->install();
		wp_get_current_user()->add_cap( 'manage_woocommerce_pos_cash' );
		wp_get_current_user()->add_cap( 'view_woocommerce_pos_expected_cash' );
		wp_get_current_user()->add_cap( 'open_woocommerce_pos_drawer' );
	}

	/** Dispatch a v2 write.
	 *
	 * @param string $route Resource path.
	 * @param array  $fields Request fields.
	 * @param array  $query Query parameters.
	 */
	private function post( string $route, array $fields, array $query = array() ) {
		$request = $this->wp_rest_post_request( '/wcpos/v2/' . $route );
		$request->set_body_params( $fields );
		$request->set_query_params( $query );
		return $this->server->dispatch( $request );
	}

	/** A valid client opening on a new register in the in-memory repository.
	 *
	 * @param int|null $store_id Register's store, or null when unassigned.
	 */
	private function fields( ?int $store_id = null ): array {
		$this->use_multi_register_repository();
		$register_id = $this->create_register(
			array(
				'name' => 'Front',
				'store_id' => $store_id,
			)
		)['id'];
		$this->register_ids[] = $register_id;
		return array(
			'id' => wp_generate_uuid4(),
			'register_id' => $register_id,
			'opened_at' => '2026-09-11T10:00:00+02:00',
			'expected_float' => '95',
			'counted_float' => '100',
		);
	}

	/** Client fields for a carry onto a newly created, empty register. */
	private function carry_fields(): array {
		return array(
			'to_register_id' => $this->fields()['register_id'],
			'closure_id' => wp_generate_uuid4(),
			'session_id' => wp_generate_uuid4(),
			'at' => '2026-09-11T12:00:00Z',
		);
	}

	/** The route is discoverable and an identical act replays both rows. */
	public function test_carry_closes_the_source_and_opens_the_target(): void {
		$id = $this->counting_session_with_cash_sale();
		$this->post(
			'sessions/' . $id . '/status',
			array(
				'status' => 'open',
				'at' => '2026-09-11T11:30:00Z',
			)
		);
		$fields = $this->carry_fields();
		$route = 'sessions/' . $id . '/carry';
		$response = $this->post( $route, $fields );
		$this->assertSame( 201, $response->get_status() );
		$data = $response->get_data();
		$this->assertSame( 'store_switch', $data['closure']['reason'] );
		$this->assertSame( 'carried', $data['session']['float_source'] );
		$this->assertSame( '100.0000', $data['session']['counted_float'] );
		$this->assertSame( $fields['closure_id'], $data['closure']['id'] );
		$this->assertSame( $fields['session_id'], $data['session']['id'] );
		$replay = $this->post( $route, $fields );
		$this->assertSame( 201, $replay->get_status() );
		$this->assertSame( $data, $replay->get_data() );
	}

	/** Invalid or inaccessible targets cannot identify another store's register. */
	public function test_carry_refuses_the_same_register_an_unknown_target_and_a_target_out_of_reach(): void {
		$source = $this->fields( 789 );
		$this->post( 'sessions', $source );
		$fields = $this->carry_fields();
		$hidden = $this->fields( 456 );
		$reach = static function () {
			return array( 'store_id' => array( 789 ) );
		};
		add_filter( Store_Reach::FILTER, $reach );
		try {
			foreach ( array( $source['register_id'], wp_generate_uuid4(), $hidden['register_id'] ) as $target_id ) {
				$fields['to_register_id'] = $target_id;
				$response = $this->post( 'sessions/' . $source['id'] . '/carry', $fields );
				$this->assertSame( 400, $response->get_status() );
				$this->assertSame( 'rest_invalid_param', $response->get_data()['code'] );
				$this->assertArrayHasKey( 'to_register_id', $response->get_data()['data']['params'] );
			}
		} finally {
			remove_filter( Store_Reach::FILTER, $reach );
		}
		$this->assertSame( 'open', ( new Register_Session_Store() )->get( $source['id'] )['status'] );
	}

	/** Counts and occupied targets are refused without closing the source. */
	public function test_carry_refuses_a_counting_source_and_an_open_target(): void {
		$id = $this->counting_session_with_cash_sale();
		$fields = $this->carry_fields();
		$route = 'sessions/' . $id . '/carry';
		$response = $this->post( $route, $fields );
		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( 'wcpos_session_transition_refused', $response->get_data()['code'] );
		$this->post(
			'sessions/' . $id . '/status',
			array(
				'status' => 'open',
				'at' => '2026-09-11T11:30:00Z',
			)
		);
		$target = $this->fields();
		$this->post( 'sessions', $target );
		$fields['to_register_id'] = $target['register_id'];
		$response = $this->post( $route, $fields );
		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( 'wcpos_session_already_open', $response->get_data()['code'] );
		$this->assertSame( $target['id'], $response->get_data()['data']['session_id'] );
		$this->assertSame( 'open', ( new Register_Session_Store() )->get( $id )['status'] );
	}

	/** The server-supplied count is a hidden expectation, including on replay. */
	public function test_blind_carry_response_omits_figures(): void {
		$id = $this->counting_session_with_cash_sale();
		$this->post(
			'sessions/' . $id . '/status',
			array(
				'status' => 'open',
				'at' => '2026-09-11T11:30:00Z',
			)
		);
		$fields = $this->carry_fields();
		$user = self::factory()->user->create_and_get( array( 'role' => 'subscriber' ) );
		$user->add_cap( 'access_woocommerce_pos' );
		$user->add_cap( 'manage_woocommerce_pos_cash' );
		wp_set_current_user( $user->ID );
		foreach ( array( 1, 2 ) as $attempt ) {
			$response = $this->post( 'sessions/' . $id . '/carry', $fields );
			$this->assertSame( 201, $response->get_status() );
			$data = $response->get_data();
			foreach ( array( 'counted', 'expected', 'till_expected', 'variance', 'period_sales_total', 'period_refunds_total', 'perpetual_sales_total', 'perpetual_refunds_total', 'breakdowns', 'findings' ) as $key ) {
				$this->assertArrayNotHasKey( $key, $data['closure'] );
			}
			foreach ( array( 'counted_float', 'expected_float', 'opening_variance', 'approved_expected' ) as $key ) {
				$this->assertArrayNotHasKey( $key, $data['session'] );
			}
			$this->assertSame( 'store_switch', $data['closure']['reason'] );
		}
	}

	/** Persisted server counts remain hidden through the ordinary read/replay routes.
	 *
	 * @dataProvider carried_figure_routes
	 * @param string $route Route shape to read after carrying.
	 */
	public function test_blind_carried_count_stays_hidden_on_other_routes( string $route ): void {
		$source = $this->fields();
		$this->post( 'sessions', $source );
		$fields = $this->carry_fields();
		$this->assertSame( 201, $this->post( 'sessions/' . $source['id'] . '/carry', $fields )->get_status() );
		$user = self::factory()->user->create_and_get( array( 'role' => 'subscriber' ) );
		$user->add_cap( 'access_woocommerce_pos' );
		$user->add_cap( 'manage_woocommerce_pos_cash' );
		wp_set_current_user( $user->ID );
		if ( 'detail' === $route ) {
			$response = $this->server->dispatch( $this->wp_rest_get_request( '/wcpos/v2/sessions/' . $source['id'] ) );
		} else {
			$response = $this->post( $route, array( 'id' => 'closures' === $route ? $fields['closure_id'] : $source['id'] ) );
		}
		$this->assertSame( 200, $response->get_status() );
		$this->assertArrayNotHasKey( 'counted', $response->get_data() );
	}

	/** Paths that otherwise expose the immutable carried count. */
	public static function carried_figure_routes(): array {
		return array( array( 'closures' ), array( 'sessions' ), array( 'detail' ) );
	}

	/** A target in reach does not authorize closing a source in another store. */
	public function test_carry_refuses_an_out_of_reach_source(): void {
		$source = $this->fields( 456 );
		$this->post( 'sessions', $source );
		$fields = $this->carry_fields();
		$fields['to_register_id'] = $this->fields( 789 )['register_id'];
		$reach = static function () {
			return array( 'store_id' => array( 789 ) );
		};
		add_filter( Store_Reach::FILTER, $reach );
		try {
			$response = $this->post( 'sessions/' . $source['id'] . '/carry', $fields );
		} finally {
			remove_filter( Store_Reach::FILTER, $reach );
		}
		$this->assertSame( 404, $response->get_status() );
		$this->assertSame( 'wcpos_session_not_found', $response->get_data()['code'] );
		$this->assertSame( 'open', ( new Register_Session_Store() )->get( $source['id'] )['status'] );
		$this->assertNull( ( new Register_Session_Store() )->get( $fields['session_id'] ) );
	}

	/** Dispatch a v2 write under the given store reach answer.
	 *
	 * @param array  $answer Store reach filter answer.
	 * @param string $route Resource path.
	 * @param array  $fields Request fields.
	 */
	private function post_in_reach( array $answer, string $route, array $fields ) {
		$reach = static function () use ( $answer ) {
			return $answer;
		};
		add_filter( Store_Reach::FILTER, $reach );
		try {
			return $this->post( $route, $fields );
		} finally {
			remove_filter( Store_Reach::FILTER, $reach );
		}
	}

	/** A status change on another store's session reads as an unknown session and changes nothing. */
	public function test_session_status_other_store_session_returns_404(): void {
		// Arrange.
		$id = $this->post( 'sessions', $this->fields( 456 ) )->get_data()['id'];
		$route = 'sessions/' . $id . '/status';
		$counting = array(
			'status' => 'counting',
			'at' => '2026-09-11T11:00:00Z',
		);
		$closing = array(
			'status' => 'closed',
			'counted' => array( 'cash' => '0' ),
			'at' => '2026-09-11T11:00:00Z',
		);

		// Act.
		$response = $this->post_in_reach( array( 'store_id' => array( 789 ) ), $route, $counting );

		// Assert.
		$this->assertSame( 404, $response->get_status() );
		$this->assertSame( 'wcpos_session_not_found', $response->get_data()['code'] );
		$row = ( new Register_Session_Store() )->get( $id );
		$this->assertSame( 'open', $row['status'] );
		$this->assertNull( $row['counting_by'] );

		// Arrange.
		$this->assertSame( 200, $this->post( $route, $counting )->get_status() );

		// Act.
		$response = $this->post_in_reach( array( 'store_id' => array( 789 ) ), $route, $closing );

		// Assert.
		$this->assertSame( 404, $response->get_status() );
		$this->assertSame( 'wcpos_session_not_found', $response->get_data()['code'] );
		$this->assertSame( 'counting', ( new Register_Session_Store() )->get( $id )['status'] );
	}

	/** Approval on another store's session reads as an unknown session and records no approver. */
	public function test_session_approve_other_store_session_returns_404(): void {
		// Arrange.
		$id = $this->post( 'sessions', $this->fields( 456 ) )->get_data()['id'];
		$this->post(
			'sessions/' . $id . '/status',
			array(
				'status' => 'counting',
				'at' => '2026-09-11T11:00:00Z',
			)
		);
		$manager = self::factory()->user->create_and_get(
			array(
				'role' => 'subscriber',
				'user_pass' => 'approval-fixture',
			)
		);
		$manager->add_cap( 'manage_woocommerce_pos_closures' );
		$approved_by = ( new Register_Session_Store() )->get( $id )['approved_by'];

		// Act.
		$response = $this->post_in_reach(
			array( 'store_id' => array( 789 ) ),
			'sessions/' . $id . '/approve',
			array(
				'username' => $manager->user_login,
				'password' => 'approval-fixture',
				'counted'  => array( 'cash' => '0' ),
			)
		);

		// Assert.
		$this->assertSame( 404, $response->get_status() );
		$this->assertSame( 'wcpos_session_not_found', $response->get_data()['code'] );
		$this->assertSame( $approved_by, ( new Register_Session_Store() )->get( $id )['approved_by'] );
	}

	/** Replaying another store's session id reads as an unknown session and returns no figures. */
	public function test_session_replay_other_store_returns_404(): void {
		// Arrange.
		$fields = $this->fields( 456 );
		$this->assertSame( 201, $this->post( 'sessions', $fields )->get_status() );

		// Act.
		$response = $this->post_in_reach( array( 'store_id' => array( 789 ) ), 'sessions', $fields );

		// Assert.
		$this->assertSame( 404, $response->get_status() );
		$this->assertSame( 'wcpos_session_not_found', $response->get_data()['code'] );
		$this->assertArrayNotHasKey( 'expected_float', $response->get_data() );
		$this->assertArrayNotHasKey( 'counted_float', $response->get_data() );
	}

	/** Status, approval and carry on another store's session answer exactly as on an unknown session. */
	public function test_session_routes_other_store_answers_as_unknown_session(): void {
		// Arrange.
		$id = $this->post( 'sessions', $this->fields( 456 ) )->get_data()['id'];
		$unknown_id = wp_generate_uuid4();
		$manager = self::factory()->user->create_and_get(
			array(
				'role' => 'subscriber',
				'user_pass' => 'approval-fixture',
			)
		);
		$manager->add_cap( 'manage_woocommerce_pos_closures' );
		$bodies = array(
			'status' => array(
				'status' => 'counting',
				'at' => '2026-09-11T11:00:00Z',
			),
			'approve' => array(
				'username' => $manager->user_login,
				'password' => 'approval-fixture',
				'counted'  => array( 'cash' => '0' ),
			),
			'carry' => $this->carry_fields(),
		);
		$reach = array( 'store_id' => array( 789 ) );

		foreach ( $bodies as $action => $body ) {
			// Act.
			$unknown = $this->post_in_reach( $reach, 'sessions/' . $unknown_id . '/' . $action, $body );
			$response = $this->post_in_reach( $reach, 'sessions/' . $id . '/' . $action, $body );

			// Assert.
			$this->assertSame( $unknown->get_status(), $response->get_status(), $action );
			$this->assertSame( $unknown->get_data(), $response->get_data(), $action );
		}
		$this->assertSame( 'open', ( new Register_Session_Store() )->get( $id )['status'] );
	}

	/** A session on an unassigned register is written only under the unassigned reach, which opens no other store. */
	public function test_session_status_unassigned_session_follows_unassigned_reach(): void {
		// Arrange.
		$id = $this->post( 'sessions', $this->fields( null ) )->get_data()['id'];
		$other = $this->post( 'sessions', $this->fields( 456 ) )->get_data()['id'];
		$counting = array(
			'status' => 'counting',
			'at' => '2026-09-11T11:00:00Z',
		);

		// Act.
		$refused = $this->post_in_reach( array( 'store_id' => array( 789 ) ), 'sessions/' . $id . '/status', $counting );
		$other_store = $this->post_in_reach(
			array(
				'store_id' => array( 789 ),
				'unassigned' => true,
			),
			'sessions/' . $other . '/status',
			$counting
		);
		$admitted = $this->post_in_reach(
			array(
				'store_id' => array( 789 ),
				'unassigned' => true,
			),
			'sessions/' . $id . '/status',
			$counting
		);

		// Assert.
		$this->assertSame( 404, $refused->get_status() );
		$this->assertSame( 'wcpos_session_not_found', $refused->get_data()['code'] );
		$this->assertSame( 404, $other_store->get_status() );
		$this->assertSame( 200, $admitted->get_status() );
		$this->assertSame( 'counting', $admitted->get_data()['status'] );
	}

	/** A session in reach keeps its write routes. */
	public function test_session_status_session_in_reach_succeeds(): void {
		// Arrange.
		$id = $this->post( 'sessions', $this->fields( 789 ) )->get_data()['id'];

		// Act.
		$response = $this->post_in_reach(
			array( 'store_id' => array( 789 ) ),
			'sessions/' . $id . '/status',
			array(
				'status' => 'counting',
				'at' => '2026-09-11T11:00:00Z',
			)
		);

		// Assert.
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'counting', $response->get_data()['status'] );
	}

	/** Open a store-456 session and start counting while the reach still includes that store. */
	private function counting_session_in_store_456(): string {
		$both = array( 'store_id' => array( 456, 789 ) );
		$response = $this->post_in_reach( $both, 'sessions', $this->fields( 456 ) );
		$this->assertSame( 201, $response->get_status() );
		$id = $response->get_data()['id'];
		$counting = $this->post_in_reach(
			$both,
			'sessions/' . $id . '/status',
			array(
				'status' => 'counting',
				'at' => '2026-09-11T11:00:00Z',
			)
		);
		$this->assertSame( 200, $counting->get_status() );
		return $id;
	}

	/** A close after the user's reach lost the session's store reads as an unknown session. */
	public function test_session_status_close_after_store_lost_returns_404(): void {
		// Arrange.
		$id = $this->counting_session_in_store_456();

		// Act.
		$response = $this->post_in_reach(
			array( 'store_id' => array( 789 ) ),
			'sessions/' . $id . '/status',
			array(
				'status' => 'closed',
				'counted' => array( 'cash' => '100' ),
				'at' => '2026-09-11T12:00:00Z',
			)
		);

		// Assert.
		$this->assertSame( 404, $response->get_status() );
		$this->assertSame( 'wcpos_session_not_found', $response->get_data()['code'] );
		$this->assertSame( 'counting', ( new Register_Session_Store() )->get( $id )['status'] );
	}

	/** An approval after the user's reach lost the session's store reads as an unknown session. */
	public function test_session_approve_after_store_lost_returns_404(): void {
		// Arrange.
		$id = $this->counting_session_in_store_456();
		$manager = self::factory()->user->create_and_get(
			array(
				'role' => 'subscriber',
				'user_pass' => 'approval-fixture',
			)
		);
		$manager->add_cap( 'manage_woocommerce_pos_closures' );

		// Act.
		$response = $this->post_in_reach(
			array( 'store_id' => array( 789 ) ),
			'sessions/' . $id . '/approve',
			array(
				'username' => $manager->user_login,
				'password' => 'approval-fixture',
				'counted'  => array( 'cash' => '0' ),
			)
		);

		// Assert.
		$this->assertSame( 404, $response->get_status() );
		$this->assertSame( 'wcpos_session_not_found', $response->get_data()['code'] );
		$this->assertNull( ( new Register_Session_Store() )->get( $id )['approved_by'] );
	}

	/** Replaying an opening after the user's reach lost the session's store reads as an unknown session. */
	public function test_session_opening_replay_after_store_lost_returns_404(): void {
		// Arrange.
		$fields = $this->fields( 456 );
		$this->assertSame( 201, $this->post_in_reach( array( 'store_id' => array( 456, 789 ) ), 'sessions', $fields )->get_status() );

		// Act.
		$response = $this->post_in_reach( array( 'store_id' => array( 789 ) ), 'sessions', $fields );

		// Assert.
		$this->assertSame( 404, $response->get_status() );
		$this->assertSame( 'wcpos_session_not_found', $response->get_data()['code'] );
		$this->assertArrayNotHasKey( 'counted_float', $response->get_data() );
	}

	/** An unassigned session is written when the reach names no stores at all. */
	public function test_session_status_unassigned_session_admitted_when_reach_unrestricted(): void {
		// Arrange.
		$id = $this->post( 'sessions', $this->fields( null ) )->get_data()['id'];
		$route = 'sessions/' . $id . '/status';
		$counting = $this->post_in_reach(
			array(),
			$route,
			array(
				'status' => 'counting',
				'at' => '2026-09-11T11:00:00Z',
			)
		);
		$this->assertSame( 200, $counting->get_status() );

		// Act.
		$response = $this->post_in_reach(
			array(),
			$route,
			array(
				'status' => 'closed',
				'counted' => array( 'cash' => '100' ),
				'at' => '2026-09-11T12:00:00Z',
			)
		);

		// Assert.
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'closed', $response->get_data()['status'] );
	}

	/** A backdated movement into a closed session outside the reach answers as an unknown session and writes nothing. */
	public function test_movement_late_into_other_store_closed_session_answers_as_unknown_session(): void {
		// Arrange.
		$id = $this->counting_session_in_store_456();
		$session = ( new Register_Session_Store() )->get( $id );
		( new Closure_Store() )->create(
			array(
				'id' => wp_generate_uuid4(),
				'session_id' => $id,
				'number' => 1,
				'opened_at_gmt' => $session['opened_at_gmt'],
				'closed_at_gmt' => '2026-09-11 12:00:00',
				'till_expected' => array( 'cash' => '100.0000' ),
				'counted' => array( 'cash' => '100.0000' ),
				'period_sales_total' => '0.0000',
				'period_refunds_total' => '0.0000',
				'perpetual_sales_total' => '0.0000',
				'perpetual_refunds_total' => '0.0000',
				'unsynced_count' => 0,
				'unsynced_total' => '0.0000',
				'first_sale_counter' => null,
				'last_sale_counter' => null,
				'software_version' => 'fixture',
				'printed_at_gmt' => null,
				'breakdowns' => array( 'transaction_count' => 0 ),
			)
		);
		$this->assertSame( 'closed', ( new Register_Session_Store() )->get( $id )['status'] );
		$late = array( 'type' => 'late_movement' );
		$before = ( new Fiscal_Record_Store() )->count( $late );
		$movement = array(
			'id' => wp_generate_uuid4(),
			'type' => 'paid_out',
			'amount' => '40',
			'reason' => 'Backdated',
			'created_at' => '2026-09-11T10:59:59Z',
		);

		// Act.
		$unknown = $this->movement_in_reach_789( array( 'session_id' => wp_generate_uuid4() ) + $movement );
		$response = $this->movement_in_reach_789( array( 'session_id' => $id ) + $movement );

		// Assert.
		$this->assertSame( $unknown->get_status(), $response->get_status() );
		$this->assertSame( $unknown->get_data(), $response->get_data() );
		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( 'wcpos_session_not_open', $response->get_data()['code'] );
		$this->assertNull( ( new Cash_Movement_Store() )->get( $id, $movement['id'] ) );
		$this->assertSame( $before, ( new Fiscal_Record_Store() )->count( $late ) );
	}

	/** Ids that name another store's rows are refused by identity, before any row is read or returned. */
	public function test_carry_replay_checks_the_returned_rows_store_reach(): void {
		$hidden = $this->fields( 456 );
		$this->post( 'sessions', $hidden );
		$fields = $this->carry_fields();
		$fields['to_register_id'] = $this->fields( 456 )['register_id'];
		$this->assertSame( 201, $this->post( 'sessions/' . $hidden['id'] . '/carry', $fields )->get_status() );
		$source = $this->fields( 789 );
		$this->post( 'sessions', $source );
		$fields['to_register_id'] = $this->fields( 789 )['register_id'];
		$reach = static function () {
			return array( 'store_id' => array( 789 ) );
		};
		add_filter( Store_Reach::FILTER, $reach );
		try {
			$response = $this->post( 'sessions/' . $source['id'] . '/carry', $fields );
		} finally {
			remove_filter( Store_Reach::FILTER, $reach );
		}
		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( 'wcpos_closure_session_invalid', $response->get_data()['code'] );
		$this->assertArrayNotHasKey( 'closure', $response->get_data() );
		$this->assertSame( 'open', ( new Register_Session_Store() )->get( $source['id'] )['status'] );
	}

	/** Every client field is validated before the drawer changes. */
	public function test_carry_validates_uuids_and_timestamp(): void {
		$source = $this->fields();
		$this->post( 'sessions', $source );
		$fields = $this->carry_fields();
		foreach ( array( 'to_register_id', 'closure_id', 'session_id', 'at' ) as $key ) {
			foreach ( array( null, 'invalid', array() ) as $invalid ) {
				$response = $this->post( 'sessions/' . $source['id'] . '/carry', array_merge( $fields, array( $key => $invalid ) ) );
				$this->assertSame( 400, $response->get_status() );
				$this->assertArrayHasKey( $key, $response->get_data()['data']['params'] );
			}
		}
		$this->assertSame( 'open', ( new Register_Session_Store() )->get( $source['id'] )['status'] );
	}

	/** A write requires cash management even when the requester can view reports. */
	public function test_carry_requires_cash_management(): void {
		$source = $this->fields();
		$this->post( 'sessions', $source );
		$fields = $this->carry_fields();
		$user = self::factory()->user->create_and_get( array( 'role' => 'subscriber' ) );
		$user->add_cap( 'access_woocommerce_pos' );
		$user->add_cap( 'view_woocommerce_pos_reports' );
		wp_set_current_user( $user->ID );
		$response = $this->post( 'sessions/' . $source['id'] . '/carry', $fields );
		$this->assertSame( 403, $response->get_status() );
		$this->assertSame( 'open', ( new Register_Session_Store() )->get( $source['id'] )['status'] );
	}

	/** A carried closure in a failed opening is just as blind as a success. */
	public function test_blind_carry_open_race_omits_figures_from_error_closure(): void {
		$source = $this->fields();
		$this->post( 'sessions', $source );
		$fields = $this->carry_fields();
		$user = self::factory()->user->create_and_get( array( 'role' => 'subscriber' ) );
		$user->add_cap( 'access_woocommerce_pos' );
		$user->add_cap( 'manage_woocommerce_pos_cash' );
		wp_set_current_user( $user->ID );
		$occupied = null;
		$race = static function ( $sql ) use ( $fields, &$occupied ) {
			if ( null === $occupied && false !== strpos( $sql, "GET_LOCK( 'wcpos_register_" . $fields['to_register_id'] ) ) {
				$occupied = true;
				$occupied = ( new Register_Session_Store() )->create(
					array(
						'id' => wp_generate_uuid4(),
						'register_id' => $fields['to_register_id'],
						'opened_at_gmt' => '2026-09-11 12:00:00',
						'opened_by' => get_current_user_id(),
						'counted_float' => '0',
						'expected_float' => null,
					)
				);
			}
			return $sql;
		};
		add_filter( 'query', $race );
		try {
			$response = $this->post( 'sessions/' . $source['id'] . '/carry', $fields );
		} finally {
			remove_filter( 'query', $race );
		}
		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( 'wcpos_session_already_open', $response->get_data()['code'] );
		$this->assertStringNotContainsString( '"counted"', wp_json_encode( $response->get_data() ) );
		$closure = $response->get_data()['data']['closure'];
		$this->assertSame( $fields['closure_id'], $closure['id'] );
		foreach ( array( 'counted', 'expected', 'variance', 'till_expected', 'period_sales_total', 'breakdowns', 'findings' ) as $key ) {
			$this->assertArrayNotHasKey( $key, $closure );
		}
		$this->assertSame( 'closed', ( new Register_Session_Store() )->get( $source['id'] )['status'] );
		$this->assertNull( ( new Register_Session_Store() )->get( $fields['session_id'] ) );
	}

	/** The register owns both the returned and persisted session store. */
	public function test_session_opening_takes_the_store_from_its_register(): void {
		// Arrange.
		$fields = $this->fields( 456 );
		$fields['store_id'] = 999;

		// Act.
		$response = $this->post( 'sessions', $fields );

		// Assert.
		$this->assertSame( 201, $response->get_status() );
		$data = $response->get_data();
		$this->assertSame( 456, $data['store_id'] );
		$stored = ( new Register_Session_Store() )->get( $data['id'] );
		$this->assertSame( 456, $stored['store_id'] );
	}

	/** Moving the register while opening waits must use the new store. */
	public function test_session_opening_register_moved_at_lock_stores_fresh_store(): void {
		// Arrange.
		$fields = $this->fields( 456 );
		$repository = $this->use_multi_register_repository();
		$race = static function ( $sql ) use ( $repository, $fields ) {
			if ( false !== strpos( $sql, "GET_LOCK( 'wcpos_register_" . $fields['register_id'] ) ) {
				$repository->update( $fields['register_id'], array( 'store_id' => 789 ) );
			}
			return $sql;
		};
		add_filter( 'query', $race );
		try {
			// Act.
			$response = $this->post( 'sessions', $fields );
		} finally {
			remove_filter( 'query', $race );
		}
		// Assert.
		$this->assertSame( 201, $response->get_status() );
		$this->assertSame( 789, ( new Register_Session_Store() )->get( $fields['id'] )['store_id'] );
	}

	/** The client preamble's query store cannot override the register's store. */
	public function test_session_opening_ignores_the_query_store(): void {
		// Arrange.
		$fields = $this->fields( 456 );
		$query = array(
			'store_id' => 999,
		);

		// Act.
		$response = $this->post( 'sessions', $fields, $query );

		// Assert.
		$this->assertSame( 201, $response->get_status() );
		$this->assertSame( 456, $response->get_data()['store_id'] );
	}

	/** An unassigned register keeps its session unassigned despite the body store. */
	public function test_session_opening_on_an_unassigned_register_stores_null(): void {
		// Arrange.
		$fields = $this->fields();
		$fields['store_id'] = 999;

		// Act.
		$response = $this->post( 'sessions', $fields );

		// Assert.
		$this->assertSame( 201, $response->get_status() );
		$this->assertSame( null, $response->get_data()['store_id'] );
	}

	/** Unreachable registers answer as unknown without persisting an opening. */
	public function test_session_opening_on_a_register_out_of_reach_is_refused_as_unknown(): void {
		// Arrange.
		$fields = $this->fields( 456 );
		$unknown = $fields;
		$unknown['register_id'] = wp_generate_uuid4();
		$allowed = $this->fields( 789 );
		$filter = static function () {
			return array(
				'store_id' => array( 789 ),
			);
		};
		add_filter( Store_Reach::FILTER, $filter );
		try {
			// Act.
			$absent = $this->post( 'sessions', $unknown );
			$response = $this->post( 'sessions', $fields );

			// Assert.
			$this->assertSame( 400, $absent->get_status() );
			$this->assertSame( 'rest_invalid_param', $absent->get_data()['code'] );
			$this->assertSame( $absent->get_status(), $response->get_status() );
			$this->assertSame( $absent->get_data()['code'], $response->get_data()['code'] );
			$this->assertSame( null, ( new Register_Session_Store() )->get( $fields['id'] ) );
			$this->assertSame( 201, $this->post( 'sessions', $allowed )->get_status() );
		} finally {
			remove_filter( Store_Reach::FILTER, $filter );
		}
	}

	/** Restricted reach must explicitly admit an unassigned register. */
	public function test_session_opening_on_an_unassigned_register_follows_the_unassigned_reach(): void {
		// Arrange.
		$fields = $this->fields();
		$unknown = $fields;
		$unknown['register_id'] = wp_generate_uuid4();
		foreach ( array( false, true ) as $unassigned ) {
			$filter = static function () use ( $unassigned ) {
				$reach = array(
					'store_id' => array( 789 ),
				);
				if ( $unassigned ) {
					$reach['unassigned'] = true;
				}
				return $reach;
			};
			add_filter( Store_Reach::FILTER, $filter );
			try {
				// Act.
				$absent = $this->post( 'sessions', $unknown );
				$response = $this->post( 'sessions', $fields );

				// Assert.
				$this->assertSame( 400, $absent->get_status() );
				$this->assertSame( 'rest_invalid_param', $absent->get_data()['code'] );
				if ( $unassigned ) {
					$this->assertSame( 201, $response->get_status() );
					$this->assertSame( null, $response->get_data()['store_id'] );
				} else {
					$this->assertSame( $absent->get_status(), $response->get_status() );
					$this->assertSame( $absent->get_data()['code'], $response->get_data()['code'] );
					$this->assertSame( null, ( new Register_Session_Store() )->get( $fields['id'] ) );
				}
			} finally {
				remove_filter( Store_Reach::FILTER, $filter );
			}
		}
	}

	/** Session detail shares its ledger, refund and movement reads across report figures. */
	public function test_session_detail_reads_ledger_and_movements_once(): void {
		wp_get_current_user()->add_cap( 'view_woocommerce_pos_reports' );
		$id = $this->counting_session_with_cash_sale();
		$reads = array(
			'orders' => 0,
			'refunds' => 0,
			'movements' => 0,
		);
		$observe = static function ( $sql ) use ( &$reads ) {
			if ( false !== strpos( $sql, 'SELECT DISTINCT' ) && false !== strpos( $sql, Ledger::SESSION_META_KEY ) ) {
				++$reads['orders'];
			}
			if ( false !== strpos( $sql, 'SELECT DISTINCT' ) && false !== strpos( $sql, 'shop_order_refund' ) ) {
				++$reads['refunds'];
			}
			if ( 0 === strpos( $sql, 'SELECT movements FROM ' . ( new Register_Session_Store() )->table_name() ) ) {
				++$reads['movements'];
			}
			return $sql;
		};
		add_filter( 'query', $observe );
		try {
			$response = $this->server->dispatch( $this->wp_rest_get_request( '/wcpos/v2/sessions/' . $id ) );
		} finally {
			remove_filter( 'query', $observe );
		}
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array( 'cash' => '100.0000' ), $response->get_data()['expected'] );
		$this->assertSame(
			array(
				'orders' => 1,
				'refunds' => 1,
				'movements' => 1,
			),
			$reads
		);
	}

	/** Snapshot membership includes split tenders and remains available when counting blind. */
	public function test_session_detail_returns_counted_ids_including_when_blind(): void {
		// Arrange.
		$id = $this->post( 'sessions', $this->fields() )->get_data()['id'];
		$order_ids = array();
		$ledger_row_ids = array();
		$ledger_rows = array();
		foreach ( array( array( 'pos_cash', 'pos_card' ), array( 'pos_cash' ) ) as $methods ) {
			$order = new \WC_Order();
			$order->set_date_paid( time() );
			$order->save();
			$order_ids[] = $order->get_id();
			$rows = array();
			foreach ( $methods as $method ) {
				$row_id = wp_generate_uuid4();
				$ledger_row_ids[] = $row_id;
				$rows[] = array(
					'id' => $row_id,
					'method_id' => $method,
					'kind' => 'pos_cash' === $method ? 'cash' : 'card',
					'amount' => '10',
					'status' => 'captured',
					'session_id' => $id,
				);
			}
			Ledger_Seed::rows( $order, $rows, false );
			// Seed an older stored version without the ledger writer restamping it.
			$stored = Ledger::instance()->read( $order );
			foreach ( $stored as &$row ) {
				$row['updated_at_gmt'] = '2026-09-11 09:30:00';
				$ledger_rows[] = array(
					'id' => $row['id'],
					'updated_at_gmt' => '2026-09-11 09:30:00',
					'status' => 'captured',
				);
			}
			unset( $row );
			$order->update_meta_data(
				Ledger::META_KEY,
				wp_json_encode(
					array(
						'schema' => Ledger::SCHEMA,
						'payments' => $stored,
					)
				)
			);
			$order->save_meta_data();
		}
		$refund = new \WC_Order_Refund();
		$refund->set_parent_id( $order_ids[0] );
		$refund->set_amount( '2' );
		$refund->update_meta_data( '_wcpos_session', $id );
		$refund->save();
		// WooCommerce restamps date_modified on every save; the version reported must be the stored one.
		$refund_modified = gmdate( 'Y-m-d H:i:s', wc_get_order( $refund->get_id() )->get_date_modified( 'edit' )->getTimestamp() );
		$movement_id = wp_generate_uuid4();
		$movement = $this->post(
			'movements',
			array(
				'id' => $movement_id,
				'session_id' => $id,
				'type' => 'paid_in',
				'amount' => '5',
				'reason' => 'Change',
				'created_at' => '2026-09-11T10:00:00Z',
			)
		);
		$this->assertSame( 201, $movement->get_status() );
		$reader = self::factory()->user->create_and_get( array( 'role' => 'subscriber' ) );
		$reader->add_cap( 'access_woocommerce_pos' );
		wp_set_current_user( $reader->ID );
		foreach ( array( false, true ) as $can_report ) {
			wp_get_current_user()->add_cap( 'view_woocommerce_pos_expected_cash', $can_report );
			// Act.
			$response = $this->server->dispatch( $this->wp_rest_get_request( '/wcpos/v2/sessions/' . $id ) );
			// Assert.
			$this->assertSame( 200, $response->get_status() );
			$data = $response->get_data();
			$this->assertEqualsCanonicalizing( $order_ids, $data['order_ids'] );
			$this->assertEqualsCanonicalizing( $ledger_row_ids, $data['ledger_row_ids'] );
			$this->assertSame( array( $refund->get_id() ), $data['refund_ids'] );
			foreach ( $data['ledger_rows'] as &$row ) {
				foreach ( array( 'amount', 'refunded_amount', 'method_id', 'kind' ) as $field ) {
					$this->assertArrayNotHasKey( $field, $row );
				}
				$this->assertMatchesRegularExpression( '/^[a-f0-9]{64}$/', $row['version'] );
				unset( $row['version'] );
			}
			unset( $row );
			$this->assertEqualsCanonicalizing( $ledger_rows, $data['ledger_rows'] );
			$this->assertCount( 1, $data['refunds'] );
			$this->assertSame( $refund->get_id(), $data['refunds'][0]['id'] );
			$this->assertSame( $refund_modified, $data['refunds'][0]['updated_at_gmt'] );
			$this->assertNotEmpty( $data['refunds'][0]['allocation_version'] );
			$this->assertSame( array( $movement_id ), array_column( $data['movements'], 'id' ) );
			$this->assertSame( 2, $data['sales_count'] );
			$this->assertEqualsCanonicalizing( $order_ids, $data['sale_order_ids'] );
			if ( $can_report ) {
				$this->assertSame(
					array(
						'cash' => '123.0000',
						'card' => '10.0000',
					),
					$data['expected']
				);
			} else {
				$this->assertArrayNotHasKey( 'expected', $data );
			}
		}
	}

	/** Only this refund's tender split changes its allocation version, not unrelated ledger edits. */
	public function test_refund_allocation_version_ignores_unrelated_changes_but_tracks_settlement(): void {
		// Arrange.
		$session = $this->post( 'sessions', $this->fields() )->get_data();
		$order = new \WC_Order();
		$order->save();
		$refund = new \WC_Order_Refund();
		$refund->set_parent_id( $order->get_id() );
		$refund->set_amount( '5' );
		$refund->update_meta_data( '_wcpos_session', $session['id'] );
		$refund->save();
		$rows = array(
			array(
				'id' => wp_generate_uuid4(),
				'method_id' => 'pos_card',
				'kind' => 'card',
				'amount' => '5',
				'status' => 'captured',
				'session_id' => wp_generate_uuid4(),
				'updated_at_gmt' => '2026-09-11 09:30:00',
				'refunds' => array(
					array(
						'id' => $refund->get_id(),
						'amount' => '5',
						'status' => 'pending',
					),
				),
			),
		);
		$order->update_meta_data(
			Ledger::META_KEY,
			wp_json_encode(
				array(
					'schema' => Ledger::SCHEMA,
					'payments' => $rows,
				)
			)
		);
		$order->save_meta_data();
		wp_get_current_user()->add_cap( 'view_woocommerce_pos_reports' );
		$before = $this->server->dispatch( $this->wp_rest_get_request( '/wcpos/v2/sessions/' . $session['id'] ) );
		$this->assertSame( 200, $before->get_status() );
		$before = $before->get_data();
		$figures = Session_Figures::for_session( $session );
		$memoised = $figures->refund_versions();

		// Act. Add an unrelated payment and settle another refund on the same parent.
		$other_refund = new \WC_Order_Refund();
		$other_refund->set_parent_id( $order->get_id() );
		$other_refund->set_amount( '1' );
		$other_refund->save();
		$rows[] = array(
			'id' => wp_generate_uuid4(),
			'method_id' => 'pos_cash',
			'kind' => 'cash',
			'amount' => '10',
			'status' => 'captured',
			'session_id' => $rows[0]['session_id'],
		);
		$rows[0]['updated_at_gmt'] = '2026-09-11 09:31:00';
		$rows[0]['refunds'][] = array(
			'id' => $other_refund->get_id(),
			'amount' => '1',
			'status' => 'succeeded',
		);
		$order->update_meta_data(
			Ledger::META_KEY,
			wp_json_encode(
				array(
					'schema' => Ledger::SCHEMA,
					'payments' => $rows,
				)
			)
		);
		$order->save_meta_data();
		$unrelated = $this->server->dispatch( $this->wp_rest_get_request( '/wcpos/v2/sessions/' . $session['id'] ) );

		// Assert. Neither this refund's version nor its expected balance changed.
		$this->assertSame( 200, $unrelated->get_status() );
		$this->assertSame( $before['refunds'], $unrelated->get_data()['refunds'] );
		$this->assertSame( $before['expected'], $unrelated->get_data()['expected'] );

		// Act. Settle within the same clock second; neither timestamp changes.
		$rows[0]['refunds'][0]['status'] = 'succeeded';
		$order->update_meta_data(
			Ledger::META_KEY,
			wp_json_encode(
				array(
					'schema' => Ledger::SCHEMA,
					'payments' => $rows,
				)
			)
		);
		$order->save_meta_data();
		$after = $this->server->dispatch( $this->wp_rest_get_request( '/wcpos/v2/sessions/' . $session['id'] ) );

		// Assert. The old instance still attributes using the inputs it versioned.
		$this->assertSame( 200, $after->get_status() );
		$after = $after->get_data();
		$this->assertSame( array(), $after['ledger_rows'] );
		$this->assertSame( $before['refunds'][0]['updated_at_gmt'], $after['refunds'][0]['updated_at_gmt'] );
		$this->assertNotEmpty( $before['refunds'][0]['allocation_version'] );
		$this->assertNotEmpty( $after['refunds'][0]['allocation_version'] );
		$this->assertNotSame( $before['refunds'][0]['allocation_version'], $after['refunds'][0]['allocation_version'] );
		$this->assertSame( $memoised, $figures->refund_versions() );
		$this->assertSame( array( 'cash' => '95.0000' ), $figures->expected() );
		$this->assertSame( array( 'cash' => '95.0000' ), $before['expected'] );
		$this->assertSame(
			array(
				'cash' => '100.0000',
				'card' => '-5.0000',
			),
			$after['expected']
		);
	}

	/** Missing parents must not prevent blind counts, but reports must not silently lose refunds. */
	public function test_blind_detail_deleted_refund_parent_returns_membership(): void {
		// Arrange. WooCommerce refuses a refund whose parent is already gone and cascades a
		// parent delete onto its refunds, so orphan the refund at the storage level, under
		// both storages (one of the two deletes is a no-op).
		global $wpdb;
		$id = $this->post( 'sessions', $this->fields() )->get_data()['id'];
		$order = new \WC_Order();
		$parent_id = $order->save();
		$refund = new \WC_Order_Refund();
		$refund->set_parent_id( $parent_id );
		$refund->set_amount( '5' );
		$refund->update_meta_data( '_wcpos_session', $id );
		$refund->save();
		$wpdb->delete( $wpdb->posts, array( 'ID' => $parent_id ) );
		$wpdb->delete( $wpdb->prefix . 'wc_orders', array( 'id' => $parent_id ) );
		clean_post_cache( $parent_id );
		wp_cache_flush();
		$this->assertFalse( wc_get_order( $parent_id ) );
		$reader = self::factory()->user->create_and_get( array( 'role' => 'subscriber' ) );
		$reader->add_cap( 'access_woocommerce_pos' );
		wp_set_current_user( $reader->ID );

		// Act.
		$response = $this->server->dispatch( $this->wp_rest_get_request( '/wcpos/v2/sessions/' . $id ) );

		// Assert.
		$this->assertSame( 200, $response->get_status() );
		$data = $response->get_data();
		$this->assertSame( array( $refund->get_id() ), $data['refund_ids'] );
		$this->assertSame( $refund->get_id(), $data['refunds'][0]['id'] );
		$this->assertNull( $data['refunds'][0]['allocation_version'] );
		$this->assertArrayNotHasKey( 'expected', $data );
		wp_get_current_user()->add_cap( 'view_woocommerce_pos_expected_cash' );
		$response = $this->server->dispatch( $this->wp_rest_get_request( '/wcpos/v2/sessions/' . $id ) );
		$this->assertSame( 500, $response->get_status() );
		$this->assertSame( 'wcpos_session_read_failed', $response->get_data()['code'] );
	}

	/** The device's business day is optional, but supplied values must be date strings. */
	public function test_session_business_day_validates_and_preserves_stamp(): void {
		$fields = $this->fields();
		foreach ( array( '2026-9-11', 'yesterday', array(), 20260911, null, "2026-09-11\n", '2026-02-31', '0000-00-00', '2026-02-29' ) as $bad ) {
			$this->assertSame( 400, $this->post( 'sessions', $fields + array( 'business_day' => $bad ) )->get_status() );
		}
		$response = $this->post( 'sessions', $fields + array( 'business_day' => '2026-09-10' ) );
		$this->assertSame( 201, $response->get_status() );
		$this->assertSame( '2026-09-10', $response->get_data()['business_day'] );
		$this->assertNull( $this->post( 'sessions', $this->fields() )->get_data()['business_day'] );
	}

	/** Create preserves identity, computes variance and refuses unknown or busy registers. */
	public function test_create_replay_conflict_and_unknown_register(): void {
		$fields = $this->fields();
		$first = $this->post( 'sessions', $fields );
		$this->assertSame( 201, $first->get_status() );
		$row = $first->get_data();
		$this->assertSame( '5.0000', $row['opening_variance'] );
		$this->assertSame( '2026-09-11 08:00:00', $row['opened_at_gmt'] );
		$this->assertSame( get_current_user_id(), $row['opened_by'] );
		$replay = $this->post(
			'sessions',
			array(
				'id' => $fields['id'],
				'counted_float' => 'bad',
			)
		);
		$this->assertSame( 200, $replay->get_status() );
		$this->assertSame( $row, $replay->get_data() );
		$fields['id'] = wp_generate_uuid4();
		$conflict = $this->post( 'sessions', $fields );
		$this->assertSame( 409, $conflict->get_status() );
		$this->assertSame( 'wcpos_session_already_open', $conflict->get_data()['code'] );
		$this->assertSame( $row['id'], $conflict->get_data()['data']['session_id'] );
		$fields['register_id'] = wp_generate_uuid4();
		$fields['id'] = wp_generate_uuid4();
		$this->assertSame( 400, $this->post( 'sessions', $fields )->get_status() );
	}

	/** A refused opening replays the conflict, stays addressable and cannot change state. */
	public function test_joined_session_refusal_replay_lists_and_transitions(): void {
		$fields = $this->fields();
		$open = $this->post( 'sessions', $fields )->get_data();
		$fields['id'] = wp_generate_uuid4();
		$fields['counted_float'] = '50';
		$first = $this->post( 'sessions', $fields );
		$this->assertSame( 409, $first->get_status() );
		$this->assertSame( 'wcpos_session_already_open', $first->get_data()['code'] );
		$this->assertTrue( $first->get_data()['data']['joined'] );
		$this->assertSame( $open['id'], $first->get_data()['data']['session_id'] );
		$replay = $this->post( 'sessions', $fields );
		$this->assertSame( 409, $replay->get_status() );
		$this->assertSame( $first->get_data(), $replay->get_data() );
		$rows = ( new Register_Session_Store() )->joined_to( $open['id'] );
		$this->assertCount( 1, $rows );
		$this->assertSame( $fields['id'], $rows[0]['id'] );
		$this->assertSame( 'closed', $rows[0]['status'] );

		foreach ( array( 'all', 'closed' ) as $status ) {
			$request = $this->wp_rest_get_request( '/wcpos/v2/sessions' );
			$request->set_query_params(
				array(
					'status' => $status,
					'register_id' => $fields['register_id'],
				)
			);
			$list = $this->server->dispatch( $request );
			$this->assertSame( 200, $list->get_status() );
			$this->assertSame( 'all' === $status ? array( $open['id'] ) : array(), array_column( $list->get_data(), 'id' ) );
		}
		$route = 'sessions/' . $fields['id'];
		$detail = $this->server->dispatch( $this->wp_rest_get_request( '/wcpos/v2/' . $route ) );
		$this->assertSame( 200, $detail->get_status() );
		$this->assertSame( $fields['id'], $detail->get_data()['id'] );
		$this->assertSame( $open['id'], $detail->get_data()['joined_session_id'] );
		$this->assertSame( array(), $detail->get_data()['joined_sessions'] );
		foreach ( array( 'status', 'approve', 'carry' ) as $action ) {
			$refused = $this->post( $route . '/' . $action, array() );
			$this->assertSame( 409, $refused->get_status() );
			$this->assertSame( 'wcpos_session_transition_refused', $refused->get_data()['code'] );
		}
	}

	/** The open session lists joined tills and withholds their floats during a blind count. */
	public function test_joined_session_detail_respects_expected_cash_permission(): void {
		$fields = $this->fields();
		$open = $this->post( 'sessions', $fields )->get_data();
		$fields['id'] = wp_generate_uuid4();
		$fields['counted_float'] = '50';
		$this->assertSame( 409, $this->post( 'sessions', $fields )->get_status() );
		$route = '/wcpos/v2/sessions/' . $open['id'];
		$entry = array(
			'id' => $fields['id'],
			'opened_at_gmt' => '2026-09-11 08:00:00',
			'opened_by' => get_current_user_id(),
			'counted_float' => '50.0000',
		);
		$detail = $this->server->dispatch( $this->wp_rest_get_request( $route ) )->get_data();
		$this->assertSame( array( $entry ), $detail['joined_sessions'] );
		$blind = self::factory()->user->create_and_get( array( 'role' => 'subscriber' ) );
		$blind->add_cap( 'access_woocommerce_pos' );
		wp_set_current_user( $blind->ID );
		unset( $entry['counted_float'] );
		$detail = $this->server->dispatch( $this->wp_rest_get_request( $route ) )->get_data();
		$this->assertSame( array( $entry ), $detail['joined_sessions'] );
	}

	/** Reads require POS access and writes require cash management. */
	public function test_access_only_can_read_but_cannot_write(): void {
		$fields = $this->fields();
		$this->post( 'sessions', $fields );
		$user = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		get_user_by( 'id', $user )->add_cap( 'access_woocommerce_pos' );
		wp_set_current_user( $user );
		foreach ( array( 'sessions', 'sessions/' . $fields['id'] . '/status', 'sessions/' . $fields['id'] . '/approve', 'movements' ) as $route ) {
			$this->assertSame( 403, $this->post( $route, $fields )->get_status() );
		}
		foreach ( array( 'sessions', 'sessions/' . $fields['id'], 'sessions/' . $fields['id'] . '/movements' ) as $route ) {
			$this->assertSame( 200, $this->server->dispatch( $this->wp_rest_get_request( '/wcpos/v2/' . $route ) )->get_status() );
		}
	}

	/** Closure columns and the raw movements array on the session row never reach a session route, list or detail. */
	public function test_session_routes_after_closure_write_return_only_session_keys(): void {
		// Arrange: give the session row a closure document the way a closure write does.
		global $wpdb;
		$fields = $this->fields();
		$this->post( 'sessions', $fields );
		wp_get_current_user()->add_cap( 'view_woocommerce_pos_reports' );
		$closure = array( 'number', 'printed_number', 'print_count', 'last_printed_at_gmt', 'closure', 'movements' );
		// Every session column a read returned before closures folded into the session row.
		$session_keys = array( 'id', 'register_id', 'store_id', 'status', 'opened_at_gmt', 'business_day', 'opened_by', 'expected_float', 'counted_float', 'opening_variance', 'counting_started_at_gmt', 'counting_by', 'float_source', 'carried_from_closure_id', 'joined_session_id', 'closed_at_gmt', 'closed_by', 'approved_by', 'approved_counted', 'approved_expected', 'counted', 'closure_id', 'created_at_gmt' );
		$this->assertSame(
			1,
			$wpdb->update(
				( new Register_Session_Store() )->table_name(),
				array(
					'closure_id' => wp_generate_uuid4(),
					'number' => 7,
					'printed_number' => 6,
					'print_count' => 2,
					'last_printed_at_gmt' => '2026-09-11 13:00:00',
					'closure' => wp_json_encode( array( 'expected' => array( 'cash' => '150.0000' ) ) ),
					'movements' => wp_json_encode(
						array(
							Cash_Movement_Store::entry(
								array(
									'id' => wp_generate_uuid4(),
									'type' => 'paid_in',
									'amount' => '5.0000',
									'reason' => 'Float top-up',
									'actor' => get_current_user_id(),
									'created_at_gmt' => '2026-09-11 10:00:00',
								)
							),
						)
					),
				),
				array( 'id' => $fields['id'] )
			)
		);

		// Act.
		$list = $this->server->dispatch( $this->wp_rest_get_request( '/wcpos/v2/sessions' ) )->get_data();
		$detail = $this->server->dispatch( $this->wp_rest_get_request( '/wcpos/v2/sessions/' . $fields['id'] ) )->get_data();

		// Assert.
		$listed = array_values(
			array_filter(
				$list,
				static function ( $row ) use ( $fields ) {
					return $fields['id'] === $row['id'];
				}
			)
		);
		$this->assertCount( 1, $listed );
		$this->assertSame( $session_keys, array_keys( $listed[0] ) );
		$this->assertSame( array( 'movements' ), array_values( array_intersect( $closure, array_keys( $detail ) ) ) );
		$this->assertSame( $session_keys, array_slice( array_keys( $detail ), 0, count( $session_keys ) ) );
		// The detail's movements key is the decoded log the movement route serves, never the stored column.
		$this->assertSame( ( new Cash_Movement_Store() )->list( $fields['id'] ), $detail['movements'] );
	}

	/** The expected figure is a report: a cashier counting blind never receives it. */
	public function test_blind_cashier_session_read_omits_expected(): void {
		$fields = $this->fields();
		$this->post( 'sessions', $fields );
		$route = '/wcpos/v2/sessions/' . $fields['id'];
		wp_get_current_user()->add_cap( 'view_woocommerce_pos_reports' );
		$sighted = $this->server->dispatch( $this->wp_rest_get_request( $route ) )->get_data();
		$this->assertArrayHasKey( 'expected', $sighted );
		$this->assertSame( Session_Figures::for_session( $sighted )->terms(), $sighted['terms'] );
		$this->assertSame( array(), $sighted['refund_ids'] );
		$this->assertSame( array(), $sighted['ledger_rows'] );
		$this->assertSame( array(), $sighted['refunds'] );
		$blind = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		get_user_by( 'id', $blind )->add_cap( 'access_woocommerce_pos' );
		wp_set_current_user( $blind );
		$response = $this->server->dispatch( $this->wp_rest_get_request( $route ) );
		$this->assertSame( 200, $response->get_status() );
		$data = $response->get_data();
		$this->assertArrayNotHasKey( 'expected', $data );
		$this->assertArrayNotHasKey( 'terms', $data );
		$this->assertArrayHasKey( 'sales_count', $data );
		$this->assertSame( array(), $data['order_ids'] );
		$this->assertSame( array(), $data['ledger_row_ids'] );
		$this->assertSame( array(), $data['refund_ids'] );
		$this->assertSame( array(), $data['ledger_rows'] );
		$this->assertSame( array(), $data['refunds'] );
		$this->assertMatchesRegularExpression( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $data['as_of_gmt'] );
		$this->assertLessThanOrEqual( time() + 1, strtotime( $data['as_of_gmt'] . ' UTC' ) );
		$this->assertArrayHasKey( 'movements', $data );
	}

	/** Keys of a stored session row, as the store reads it. */
	private const SESSION_KEYS = array( 'id', 'register_id', 'store_id', 'status', 'opened_at_gmt', 'business_day', 'opened_by', 'expected_float', 'counted_float', 'opening_variance', 'counting_started_at_gmt', 'counting_by', 'float_source', 'carried_from_closure_id', 'joined_session_id', 'closed_at_gmt', 'closed_by', 'approved_by', 'approved_counted', 'approved_expected', 'counted', 'closure_id', 'created_at_gmt' );

	/** Keys of a stored movement row, as the store reads it. */
	private const MOVEMENT_KEYS = array( 'id', 'session_id', 'type', 'amount', 'reason', 'actor', 'voids', 'voided_by', 'created_at_gmt' );

	/** Keys the detail adds to its session row for every caller. */
	private const DETAIL_KEYS = array( 'joined_sessions', 'movements', 'sales_count', 'sale_order_ids', 'order_ids', 'ledger_row_ids', 'ledger_rows', 'refund_ids', 'refunds', 'as_of_gmt' );

	/** Figures a blind count withholds from a session or movement row. */
	private const BLIND_KEYS = array( 'counted_float', 'expected_float', 'opening_variance', 'approved_expected', 'amount', 'reason' );

	/** Open a session holding a paid out and its void; the void commits, so the transaction restarts.
	 *
	 * @return array Session id, paid-out id and void id.
	 */
	private function session_with_committed_void(): array {
		$id = $this->post( 'sessions', $this->fields() )->get_data()['id'];
		$paid_out = $this->movement( $id, 'paid_out', '3', 'Milk' );
		$void = $this->movement( $id, 'void', '0', '', $paid_out );
		$this->start_transaction();
		return array( $id, $paid_out, $void );
	}

	/** Every session and movement response a till reads, as the current user, grouped by row shape.
	 *
	 * @param string $session_id Session to post a movement on and read back.
	 */
	private function till_responses( string $session_id ): array {
		$opening = $this->fields();
		$movement = array(
			'id' => wp_generate_uuid4(),
			'session_id' => $session_id,
			'type' => 'paid_in',
			'amount' => '20',
			'reason' => 'Change',
			'created_at' => '2026-09-11T10:00:00Z',
		);
		$responses = array(
			'open' => $this->post( 'sessions', $opening ),
			'open replay' => $this->post( 'sessions', array( 'id' => $opening['id'] ) ),
			'movement' => $this->post( 'movements', $movement ),
			'movement replay' => $this->post(
				'movements',
				array(
					'id' => $movement['id'],
					'session_id' => $session_id,
				)
			),
			'list' => $this->server->dispatch( $this->wp_rest_get_request( '/wcpos/v2/sessions' ) ),
			'detail' => $this->server->dispatch( $this->wp_rest_get_request( '/wcpos/v2/sessions/' . $session_id ) ),
			'movements' => $this->server->dispatch( $this->wp_rest_get_request( '/wcpos/v2/sessions/' . $session_id . '/movements' ) ),
		);
		foreach ( $responses as $name => $response ) {
			$this->assertSame( in_array( $name, array( 'open', 'movement' ), true ) ? 201 : 200, $response->get_status(), $name );
			$responses[ $name ] = $response->get_data();
		}
		$this->assertCount( 2, $responses['list'] );
		$this->assertCount( 3, $responses['movements'] );
		return array(
			'sessions' => array_merge( array( $responses['open'], $responses['open replay'], array_diff_key( $responses['detail'], array_flip( array_merge( self::DETAIL_KEYS, array( 'expected', 'terms' ) ) ) ) ), $responses['list'] ),
			'movements' => array_merge( array( $responses['movement'], $responses['movement replay'] ), $responses['detail']['movements'], $responses['movements'] ),
			'detail' => $responses['detail'],
		);
	}

	/** Assert a row carries exactly these keys, in any order.
	 *
	 * @param array $expected Keys.
	 * @param array $row Response row.
	 */
	private function assert_keys( array $expected, array $row ): void {
		sort( $expected );
		$actual = array_keys( $row );
		sort( $actual );
		$this->assertSame( array_values( $expected ), $actual );
	}

	/** A blind cashier's session and movement responses omit every float, variance, amount and reason. */
	public function test_blind_count_cashier_responses_omit_figures(): void {
		// Arrange.
		list( $session_id, $paid_out, $void ) = $this->session_with_committed_void();
		$cashier = self::factory()->user->create_and_get( array( 'role' => 'subscriber' ) );
		$cashier->add_cap( 'access_woocommerce_pos' );
		$cashier->add_cap( 'manage_woocommerce_pos_cash' );
		$cashier->add_cap( 'view_woocommerce_pos_reports', false );
		wp_set_current_user( $cashier->ID );

		// Act.
		$seen = $this->till_responses( $session_id );

		// Assert.
		foreach ( $seen['sessions'] as $row ) {
			$this->assert_keys( array_diff( self::SESSION_KEYS, self::BLIND_KEYS ), $row );
		}
		foreach ( $seen['movements'] as $row ) {
			$this->assert_keys( array_diff( self::MOVEMENT_KEYS, self::BLIND_KEYS ), $row );
		}
		$detail = $seen['detail'];
		$this->assert_keys( array_merge( array_diff( self::SESSION_KEYS, self::BLIND_KEYS ), self::DETAIL_KEYS ), $detail );
		$movements = array_column( $detail['movements'], null, 'id' );
		$this->assertSame( $paid_out, $movements[ $void ]['voids'] );
		$this->assertSame( $void, $movements[ $paid_out ]['voided_by'] );
		$this->assertSame( $cashier->ID, $seen['movements'][0]['actor'] );
		$this->assertSame( 0, $detail['sales_count'] );
		$this->assertSame( array(), $detail['order_ids'] );
		$this->assertSame( array(), $detail['ledger_rows'] );
		$this->assertSame( array(), $detail['refunds'] );
		$this->assertMatchesRegularExpression( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $detail['as_of_gmt'] );
	}

	/** A manager's session and movement responses are the stored rows, every figure included. */
	public function test_blind_count_manager_responses_carry_every_figure(): void {
		// Arrange.
		list( $session_id ) = $this->session_with_committed_void();
		wp_get_current_user()->add_cap( 'view_woocommerce_pos_reports' );

		// Act.
		$seen = $this->till_responses( $session_id );

		// Assert.
		foreach ( $seen['sessions'] as $row ) {
			$this->assert_keys( self::SESSION_KEYS, $row );
			$this->assertSame( ( new Register_Session_Store() )->get( $row['id'] ), $row );
		}
		foreach ( $seen['movements'] as $row ) {
			$this->assert_keys( self::MOVEMENT_KEYS, $row );
			$this->assertSame( ( new Cash_Movement_Store() )->get( $row['session_id'], $row['id'] ), $row );
		}
		$this->assert_keys( array_merge( self::SESSION_KEYS, self::DETAIL_KEYS, array( 'expected', 'terms' ) ), $seen['detail'] );
		$opened = $seen['sessions'][0];
		$this->assertSame( array( '100.0000', '95.0000', '5.0000' ), array( $opened['counted_float'], $opened['expected_float'], $opened['opening_variance'] ) );
		$this->assertSame( array( '20.0000', 'Change' ), array( $seen['movements'][0]['amount'], $seen['movements'][0]['reason'] ) );
		$this->assertSame( array( 'cash' => '120.0000' ), $seen['detail']['expected'] );
	}

	/** A cashier who may read reports but not the expected cash still counts blind. */
	public function test_blind_count_reports_without_expected_cash_omit_figures(): void {
		// Arrange.
		list( $session_id ) = $this->session_with_committed_void();
		$cashier = self::factory()->user->create_and_get( array( 'role' => 'subscriber' ) );
		$cashier->add_cap( 'access_woocommerce_pos' );
		$cashier->add_cap( 'manage_woocommerce_pos_cash' );
		$cashier->add_cap( 'view_woocommerce_pos_reports' );
		wp_set_current_user( $cashier->ID );

		// Act.
		$seen = $this->till_responses( $session_id );

		// Assert.
		foreach ( $seen['sessions'] as $row ) {
			$this->assert_keys( array_diff( self::SESSION_KEYS, self::BLIND_KEYS ), $row );
		}
		foreach ( $seen['movements'] as $row ) {
			$this->assert_keys( array_diff( self::MOVEMENT_KEYS, self::BLIND_KEYS ), $row );
		}
		$this->assert_keys( array_merge( array_diff( self::SESSION_KEYS, self::BLIND_KEYS ), self::DETAIL_KEYS ), $seen['detail'] );
	}

	/** The expected cash permission alone shows every figure, the detail's expected drawer and terms included. */
	public function test_blind_count_expected_cash_without_reports_carries_every_figure(): void {
		// Arrange.
		list( $session_id ) = $this->session_with_committed_void();
		$cashier = self::factory()->user->create_and_get( array( 'role' => 'subscriber' ) );
		$cashier->add_cap( 'access_woocommerce_pos' );
		$cashier->add_cap( 'manage_woocommerce_pos_cash' );
		$cashier->add_cap( 'view_woocommerce_pos_expected_cash' );
		wp_set_current_user( $cashier->ID );

		// Act.
		$seen = $this->till_responses( $session_id );

		// Assert.
		foreach ( $seen['sessions'] as $row ) {
			$this->assert_keys( self::SESSION_KEYS, $row );
		}
		foreach ( $seen['movements'] as $row ) {
			$this->assert_keys( self::MOVEMENT_KEYS, $row );
		}
		$this->assert_keys( array_merge( self::SESSION_KEYS, self::DETAIL_KEYS, array( 'expected', 'terms' ) ), $seen['detail'] );
		$this->assertSame( array( 'cash' => '120.0000' ), $seen['detail']['expected'] );
		$this->assertSame( array( '20.0000', 'Change' ), array( $seen['movements'][0]['amount'], $seen['movements'][0]['reason'] ) );
	}

	/** Opening the drawer without a sale needs its own permission; paid in and paid out do not. */
	public function test_no_sale_without_drawer_capability_is_refused_and_stores_nothing(): void {
		// Arrange.
		$session_id = $this->post( 'sessions', $this->fields() )->get_data()['id'];
		$cashier = self::factory()->user->create_and_get( array( 'role' => 'subscriber' ) );
		$cashier->add_cap( 'access_woocommerce_pos' );
		$cashier->add_cap( 'manage_woocommerce_pos_cash' );
		wp_set_current_user( $cashier->ID );

		// Act.
		$refused = $this->post(
			'movements',
			array(
				'id' => wp_generate_uuid4(),
				'session_id' => $session_id,
				'type' => 'no_sale',
				'amount' => '0',
				'reason' => 'Change for a customer',
				'created_at' => '2026-09-11T10:00:00Z',
			)
		);

		// Assert.
		$this->assertSame( 403, $refused->get_status() );
		$this->assertSame( 'wcpos_cannot_open_drawer', $refused->get_data()['code'] );
		$this->assertSame( array(), ( new Cash_Movement_Store() )->list( $session_id ) );
		$this->movement( $session_id, 'paid_in', '20', 'Float top-up' );
		$this->movement( $session_id, 'paid_out', '5', 'Milk' );
		$types = array_column( ( new Cash_Movement_Store() )->list( $session_id ), 'type' );
		sort( $types );
		$this->assertSame( array( 'paid_in', 'paid_out' ), $types );
	}

	/** With the cash and drawer permissions a no-sale is recorded. */
	public function test_no_sale_with_drawer_capability_is_recorded(): void {
		// Arrange.
		$session_id = $this->post( 'sessions', $this->fields() )->get_data()['id'];
		$cashier = self::factory()->user->create_and_get( array( 'role' => 'subscriber' ) );
		$cashier->add_cap( 'access_woocommerce_pos' );
		$cashier->add_cap( 'manage_woocommerce_pos_cash' );
		$cashier->add_cap( 'open_woocommerce_pos_drawer' );
		wp_set_current_user( $cashier->ID );

		// Act.
		$response = $this->post(
			'movements',
			array(
				'id' => wp_generate_uuid4(),
				'session_id' => $session_id,
				'type' => 'no_sale',
				'amount' => '0',
				'reason' => 'Change for a customer',
				'created_at' => '2026-09-11T10:00:00Z',
			)
		);

		// Assert.
		$this->assertSame( 201, $response->get_status() );
		$this->assertSame( array( 'no_sale' ), array_column( ( new Cash_Movement_Store() )->list( $session_id ), 'type' ) );
	}

	/** Post one movement on a session and return its id.
	 *
	 * @param string      $session_id Session UUID.
	 * @param string      $type Movement type.
	 * @param string      $amount Amount.
	 * @param string      $reason Reason.
	 * @param string|null $voids Voided movement, for a void.
	 */
	private function movement( string $session_id, string $type, string $amount, string $reason, ?string $voids = null ): string {
		$fields = array(
			'id' => wp_generate_uuid4(),
			'session_id' => $session_id,
			'type' => $type,
			'amount' => $amount,
			'reason' => $reason,
			'created_at' => '2026-09-11T10:00:00Z',
		);
		if ( null !== $voids ) {
			$fields['voids'] = $voids;
		}
		$this->assertSame( 201, $this->post( 'movements', $fields )->get_status() );
		return $fields['id'];
	}

	/** The drawer terms add up exactly to expected cash, from the snapshot expected() reads. */
	public function test_session_detail_terms_sum_to_expected_cash(): void {
		// Arrange. Movements first: the void's transaction commits the test transaction.
		$session = $this->post( 'sessions', $this->fields() )->get_data();
		$paid_in = $this->movement( $session['id'], 'paid_in', '20', 'Float top-up' );
		$this->movement( $session['id'], 'paid_out', '5', 'Bank run' );
		$voided = $this->movement( $session['id'], 'paid_in', '7', 'Mistake' );
		$this->movement( $session['id'], 'void', '0', '', $voided );
		$this->start_transaction();
		wp_get_current_user()->add_cap( 'view_woocommerce_pos_reports' );
		$leg = static function ( array $fields ) use ( $session ) {
			return array_merge(
				array(
					'id' => wp_generate_uuid4(),
					'method_id' => 'pos_cash',
					'kind' => 'cash',
					'status' => 'captured',
					'session_id' => $session['id'],
				),
				$fields
			);
		};
		$first = new \WC_Order();
		$first->set_total( '1000' );
		$first->save();
		// A raw negative cash leg is a refund tender: expected() debits it from cash.
		$pending = $leg(
			array(
				'amount' => '999',
				'status' => 'pending',
			)
		);
		Ledger_Seed::rows( $first, array( $leg( array( 'amount' => '50' ) ), $leg( array( 'amount' => '-4' ) ), $pending ), false );
		$second = new \WC_Order();
		$second->set_total( '1000' );
		$second->save();
		$refund = new \WC_Order_Refund();
		$refund->set_parent_id( $second->get_id() );
		$refund->set_amount( '40' );
		$refund->update_meta_data( '_wcpos_session', $session['id'] );
		$refund->save();
		// 30 of the refund settles on the card; the 10 remainder is attributed to cash.
		$card = $leg(
			array(
				'method_id' => 'pos_card',
				'kind' => 'card',
				'amount' => '30',
				'refunds' => array(
					array(
						'id' => $refund->get_id(),
						'amount' => '30',
						'status' => 'succeeded',
					),
				),
			)
		);
		$cod = $leg(
			array(
				'method_id' => 'cod',
				'amount' => '25',
			)
		);
		Ledger_Seed::rows( $second, array( $cod, $card ), false );

		// Act.
		$response = $this->server->dispatch( $this->wp_rest_get_request( '/wcpos/v2/sessions/' . $session['id'] ) );

		// Assert.
		$this->assertSame( 200, $response->get_status() );
		$data = $response->get_data();
		$this->assertSame(
			array(
				'cash' => '176.0000',
				'card' => '0.0000',
			),
			$data['expected']
		);
		$this->assertSame(
			array(
				'float' => '100.0000',
				'cash_sales' => array(
					'amount' => '75.0000',
					'count' => 2,
				),
				'paid_in' => array(
					array(
						'id' => $paid_in,
						'amount' => '20.0000',
						'reason' => 'Float top-up',
					),
				),
				'paid_out' => array(
					'amount' => '5.0000',
					'count' => 1,
					'note' => 'Bank run',
				),
				'cash_refunds' => array(
					'amount' => '14.0000',
					'count' => 2,
				),
				'cash_corrections' => '0.0000',
				'no_sales' => 0,
				'voids' => 1,
			),
			$data['terms']
		);
		$terms = $data['terms'];
		$this->assertSame(
			$data['expected']['cash'],
			Closure_Store::sum(
				array_merge(
					array( $terms['float'], $terms['cash_sales']['amount'] ),
					array_column( $terms['paid_in'], 'amount' ),
					array( '-' . $terms['paid_out']['amount'], '-' . $terms['cash_refunds']['amount'] )
				)
			)
		);
		$this->assertSame( Session_Figures::for_session( $session )->terms(), $terms );
	}

	/** A no-sale counts until voided; every void marker counts. */
	public function test_session_terms_count_no_sales_and_voids(): void {
		$session = $this->post( 'sessions', $this->fields() )->get_data();
		$this->movement( $session['id'], 'no_sale', '0', 'Change for the float' );
		$voided = $this->movement( $session['id'], 'no_sale', '0', 'Opened by mistake' );
		$this->movement( $session['id'], 'void', '0', '', $voided );
		$paid_out = $this->movement( $session['id'], 'paid_out', '3', 'Milk' );
		$this->movement( $session['id'], 'void', '0', '', $paid_out );
		$this->start_transaction();
		wp_get_current_user()->add_cap( 'view_woocommerce_pos_reports' );

		$terms = $this->server->dispatch( $this->wp_rest_get_request( '/wcpos/v2/sessions/' . $session['id'] ) )->get_data()['terms'];

		$this->assertSame( 1, $terms['no_sales'] );
		$this->assertSame( 2, $terms['voids'] );
		$this->assertSame(
			array(
				'amount' => '0.0000',
				'count' => 0,
				'note' => null,
			),
			$terms['paid_out']
		);
	}

	/** Malformed opening fields are refused and an unknown float has no variance. */
	public function test_validation_and_null_expected_float(): void {
		$fields = $this->fields();
		foreach ( array(
			'id' => 'bad',
			'register_id' => 'bad',
			'opened_at' => '2026-02-30T10:00:00Z',
			'counted_float' => '-1',
			'expected_float' => '1e2',
		) as $key => $value ) {
			$this->assertSame( 400, $this->post( 'sessions', array_merge( $fields, array( $key => $value ) ) )->get_status(), $key );
		}
		$fields['expected_float'] = null;
		$this->assertNull( $this->post( 'sessions', $fields )->get_data()['opening_variance'] );
	}

	/** Name the offending field, so the till can say which one and the log can record it.
	 *
	 * Without this the client gets a bare 400 with a status and nothing else, and a refused
	 * cash movement — money that has physically moved — leaves the cashier no way to tell
	 * whether the amount, the reason or the timestamp was wrong.
	 */
	public function test_invalid_param_names_the_offending_field(): void {
		$opening = $this->fields();
		foreach ( array(
			'register_id' => 'bad',
			'opened_at' => '2026-02-30T10:00:00Z',
			'counted_float' => '-1',
			'expected_float' => '1e2',
		) as $key => $value ) {
			$response = $this->post( 'sessions', array_merge( $opening, array( $key => $value ) ) );
			$this->assertSame( 400, $response->get_status(), $key );
			$this->assertSame( 'rest_invalid_param', $response->get_data()['code'], $key );
			$this->assertArrayHasKey( $key, $response->get_data()['data']['params'], $key );
		}

		$id = $this->post( 'sessions', $this->fields() )->get_data()['id'];
		$movement = array(
			'id' => wp_generate_uuid4(),
			'session_id' => $id,
			'type' => 'paid_in',
			'amount' => '20',
			'reason' => 'Change',
			'created_at' => '2026-09-11T10:00:00Z',
		);
		foreach ( array(
			// Every shape the POS used to let through: Number('10.') and Number('.5') are both
			// positive, so the confirm button was happy and the server was not.
			'amount' => array( '10.', '.5', '1e2', ' 10', '10,50', '0', '-5' ),
			'reason' => array( '', '   ', str_repeat( 'x', 501 ) ),
			'created_at' => array( 'bad' ),
			'type' => array( 'refund' ),
			'session_id' => array( 'bad' ),
		) as $key => $values ) {
			foreach ( $values as $value ) {
				$response = $this->post(
					'movements',
					array_merge(
						$movement,
						array(
							$key => $value,
							'id' => wp_generate_uuid4(),
						)
					)
				);
				$this->assertSame( 400, $response->get_status(), $key . '=' . var_export( $value, true ) );
				$this->assertArrayHasKey( $key, $response->get_data()['data']['params'], $key . '=' . var_export( $value, true ) );
			}
		}

		// A no sale carries no amount but still needs a reason, and used to 400 every single time.
		$response = $this->post(
			'movements',
			array_merge(
				$movement,
				array(
					'id' => wp_generate_uuid4(),
					'type' => 'no_sale',
					'amount' => '0',
					'reason' => '',
				)
			)
		);
		$this->assertSame( 400, $response->get_status() );
		$this->assertArrayHasKey( 'reason', $response->get_data()['data']['params'] );

		$this->post(
			'sessions/' . $id . '/status',
			array(
				'status' => 'counting',
				'at' => '2026-09-11T11:00:00Z',
			)
		);
		foreach ( array(
			'at' => 'bad',
			'counted' => array( 'cash' => '10.' ),
		) as $key => $value ) {
			$response = $this->post(
				'sessions/' . $id . '/status',
				array_merge(
					array(
						'status' => 'closed',
						'at' => '2026-09-11T12:00:00Z',
						'counted' => array( 'cash' => '100' ),
					),
					array( $key => $value )
				)
			);
			$this->assertSame( 400, $response->get_status(), $key );
			$this->assertArrayHasKey( $key, $response->get_data()['data']['params'], $key );
		}

		// A malformed replay id never reaches a field validator, so it names `id` itself.
		$bad_id = $this->post( 'movements', array_merge( $movement, array( 'id' => 'bad' ) ) );
		$this->assertSame( 400, $bad_id->get_status() );
		$this->assertArrayHasKey( 'id', $bad_id->get_data()['data']['params'] );

		// Collection reads name their offending query parameter too.
		foreach ( array(
			'status' => 'bad',
			'page' => '0',
			'per_page' => '101',
			'register_id' => 'bad',
		) as $key => $value ) {
			$request = $this->wp_rest_get_request( '/wcpos/v2/sessions' );
			$request->set_param( $key, $value );
			$response = $this->server->dispatch( $request );
			$this->assertSame( 400, $response->get_status(), $key );
			$this->assertSame( 'rest_invalid_param', $response->get_data()['code'], $key );
			$this->assertArrayHasKey( $key, $response->get_data()['data']['params'], $key );
		}
	}

	/** Only specified transitions succeed; close requires counted cash. */
	public function test_transitions_close_counts_and_noop(): void {
		$id = $this->post( 'sessions', $this->fields() )->get_data()['id'];
		$route = 'sessions/' . $id . '/status';
		$fields = array(
			'status' => 'closed',
			'at' => '2026-09-11T11:00:00Z',
		);
		$this->assertSame( 409, $this->post( $route, $fields )->get_status() );
		foreach ( array( 'counting', 'open', 'counting' ) as $status ) {
			$fields['status'] = $status;
			$result = $this->post( $route, $fields );
			$this->assertSame( 200, $result->get_status() );
			$this->assertSame( 'open' === $status ? null : '2026-09-11 11:00:00', $result->get_data()['counting_started_at_gmt'] );
			$this->assertArrayHasKey( 'counting_by', $result->get_data() );
			$this->assertSame( 'counting' === $status ? get_current_user_id() : null, $result->get_data()['counting_by'] );
			$this->assertSame( $result->get_data(), $this->post( $route, array( 'status' => $status ) )->get_data() );
		}
		$fields['status'] = 'closed';
		$this->assertSame( 400, $this->post( $route, $fields )->get_status() );
		$fields['counted'] = array(
			'cash' => '100',
			'card' => '-1',
		);
		$this->assertSame( 400, $this->post( $route, $fields )->get_status() );
		$fields['counted'] = array( 'cash' => '100' );
		$result = $this->post( $route, $fields );
		$this->assertSame( 200, $result->get_status() );
		$this->assertSame( get_current_user_id(), $result->get_data()['closed_by'] );
		$this->assertSame( get_current_user_id(), $result->get_data()['counting_by'] );
		$this->assertSame( '2026-09-11 11:00:00', $result->get_data()['closed_at_gmt'] );
		$this->assertSame( array( 'cash' => '100.0000' ), $result->get_data()['counted'] );
		$this->assertSame( $result->get_data(), $this->post( $route, array( 'status' => 'closed' ) )->get_data() );
		foreach ( array( 'open', 'counting' ) as $status ) {
			$fields['status'] = $status;
			$this->assertSame( 409, $this->post( $route, $fields )->get_status() );
		}
	}

	/** Status closes must accept only counts that a later closure can store.
	 *
	 * @dataProvider invalid_closing_counts
	 * @param string $method Tender name.
	 * @param string $amount Tender amount.
	 */
	public function test_status_close_rejects_invalid_tenders( string $method, string $amount ): void {
		$id = $this->counting_session_with_cash_sale();
		$response = $this->post(
			'sessions/' . $id . '/status',
			array(
				'status' => 'closed',
				'at' => '2026-09-11T12:00:00Z',
				'counted' => array( $method => $amount ) + array( 'cash' => '100' ),
			)
		);
		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'rest_invalid_param', $response->get_data()['code'] );
		$this->assertSame( 'counting', ( new Register_Session_Store() )->get( $id )['status'] );
	}

	/** Invalid names and precision previously accepted by the status route. */
	public function invalid_closing_counts(): array {
		return array(
			'key' => array( 'gift.card', '1' ),
			'precision' => array( 'cash', '100.00001' ),
		);
	}

	/** Approval requires a different user with closure management. */
	public function test_approver_requires_another_closure_manager(): void {
		$id = $this->post( 'sessions', $this->fields() )->get_data()['id'];
		$route = 'sessions/' . $id . '/status';
		$fields = array(
			'status' => 'counting',
			'at' => '2026-09-11T11:00:00Z',
		);
		$this->post( $route, $fields );
		$fields['status'] = 'closed';
		$fields['counted'] = array( 'cash' => '100' );
		$cashier = get_user_by( 'id', self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$fields['approver_token'] = Auth::instance()->generate_access_token( $cashier );
		$this->assertSame( 403, $this->post( $route, $fields )->get_status() );
		$fields['approver_token'] = Auth::instance()->generate_access_token( wp_get_current_user() );
		$this->assertSame( 403, $this->post( $route, $fields )->get_status() );
		$cashier->add_cap( 'manage_woocommerce_pos_closures' );
		$fields['approver_token'] = Auth::instance()->generate_access_token( $cashier );
		$result = $this->post( $route, $fields );
		$this->assertSame( 200, $result->get_status() );
		$this->assertSame( $cashier->ID, $result->get_data()['approved_by'] );
	}

	/** Credentials must identify another closure manager, without changing the cashier. */
	public function test_approve_credentials_require_another_manager(): void {
		$id = $this->post( 'sessions', $this->fields() )->get_data()['id'];
		$this->post(
			'sessions/' . $id . '/status',
			array(
				'status' => 'counting',
				'at' => '2026-09-11T11:00:00Z',
			)
		);
		$cashier = wp_get_current_user();
		$cashier->add_cap( 'view_woocommerce_pos_expected_cash', false );
		$manager = self::factory()->user->create_and_get(
			array(
				'role' => 'subscriber',
				'user_pass' => 'approval-fixture',
			)
		);
		$credentials = array(
			'username' => $manager->user_login,
			'password' => 'approval-fixture',
		);
		$route = 'sessions/' . $id . '/approve';
		$refused = $this->post( $route, $credentials );
		$this->assertSame( 403, $refused->get_status() );
		$this->assertSame( 'wcpos_override_refused', $refused->get_data()['code'] );
		$manager->add_cap( 'manage_woocommerce_pos_closures' );
		wp_set_password( 'cashier-fixture', $cashier->ID );
		$cashier->add_cap( 'manage_woocommerce_pos_closures' );
		foreach ( array(
			array(
				'username' => $manager->user_login,
				'password' => 'wrong',
			),
			array(
				'username' => $cashier->user_login,
				'password' => 'cashier-fixture',
			),
			array(
				'username' => array(),
				'password' => 'approval-fixture',
			),
			array(
				'username' => $manager->user_login,
				'password' => array(),
			),
		) as $invalid ) {
			$refused = $this->post( $route, $invalid );
			$this->assertSame( 403, $refused->get_status() );
			$this->assertSame( 'wcpos_override_refused', $refused->get_data()['code'] );
			$this->assertNull( ( new Register_Session_Store() )->get( $id )['approved_by'] );
		}
		$this->assertSame( 400, $this->post( $route, $credentials )->get_status() );
		$credentials['counted'] = array( 'cash' => '100' );
		$response = $this->post( $route, $credentials );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( $manager->ID, $response->get_data()['approved_by'] );
		$this->assertSame( $manager->ID, ( new Register_Session_Store() )->get( $id )['approved_by'] );
		$this->assertSame( array( 'cash' => '100.0000' ), $response->get_data()['approved_counted'] );
		$this->assertArrayNotHasKey( 'approved_expected', $response->get_data() );
		$this->assertSame( array( 'cash' => '100.0000' ), ( new Register_Session_Store() )->get( $id )['approved_expected'] );
		foreach ( array( false, true ) as $reports ) {
			$cashier->add_cap( 'view_woocommerce_pos_expected_cash', $reports );
			$responses = array( $this->post( 'sessions', array( 'id' => $id ) ) );
			foreach ( array( 'sessions/' . $id, 'sessions' ) as $resource ) {
				$responses[] = $this->server->dispatch( $this->wp_rest_get_request( '/wcpos/v2/' . $resource ) );
			}
			$responses[] = $this->post( 'sessions/' . $id . '/status', array( 'status' => 'counting' ) );
			foreach ( $responses as $read ) {
				$this->assertSame( 200, $read->get_status() );
				$row = $read->get_data();
				$row = isset( $row['id'] ) ? $row : array_column( $row, null, 'id' )[ $id ];
				$this->assertSame( $reports, array_key_exists( 'approved_expected', $row ) );
				if ( $reports ) {
					$this->assertSame( array( 'cash' => '100.0000' ), $row['approved_expected'] );
				}
			}
		}
		$this->assertSame( $cashier->ID, get_current_user_id() );
		$this->assertArrayNotHasKey( 'password', $response->get_data() );
		$unchanged = $this->post( $route, $credentials );
		$this->assertSame( 409, $unchanged->get_status() );
		$this->assertSame( 'wcpos_session_transition_refused', $unchanged->get_data()['code'] );
	}

	/** The cashier who opened the drawer cannot approve its variance after a user switch. */
	public function test_approval_refuses_the_cashier_who_opened_the_session(): void {
		$opener = wp_get_current_user();
		$opener->add_cap( 'manage_woocommerce_pos_closures' );
		wp_set_password( 'opener-fixture', $opener->ID );
		$id = $this->post( 'sessions', $this->fields() )->get_data()['id'];
		$this->assertSame( $opener->ID, ( new Register_Session_Store() )->get( $id )['opened_by'] );
		// The till switches to a second cashier, who counts the drawer the opener filled.
		$second = self::factory()->user->create_and_get( array( 'role' => 'subscriber' ) );
		$second->add_cap( 'access_woocommerce_pos' );
		$second->add_cap( 'manage_woocommerce_pos_cash' );
		wp_set_current_user( $second->ID );
		$counting = $this->post(
			'sessions/' . $id . '/status',
			array(
				'status' => 'counting',
				'at' => '2026-09-11T11:00:00Z',
			)
		);
		$this->assertSame( 200, $counting->get_status() );
		// The opener is not the current user, so the requester check passes; the
		// session's own cashier must still be refused as its approver.
		$refused = $this->post(
			'sessions/' . $id . '/approve',
			array(
				'username' => $opener->user_login,
				'password' => 'opener-fixture',
				'counted' => array( 'cash' => '100' ),
			)
		);
		$this->assertSame( 403, $refused->get_status() );
		$this->assertSame( 'wcpos_override_refused', $refused->get_data()['code'] );
		$this->assertNull( ( new Register_Session_Store() )->get( $id )['approved_by'] );
		$close = array(
			'status' => 'closed',
			'at' => '2026-09-11T12:00:00Z',
			'counted' => array( 'cash' => '100' ),
			'approver_token' => Auth::instance()->generate_access_token( $opener ),
		);
		$refused = $this->post( 'sessions/' . $id . '/status', $close );
		$this->assertSame( 403, $refused->get_status() );
		$this->assertSame( 'wcpos_override_refused', $refused->get_data()['code'] );
		$this->assertSame( 'counting', ( new Register_Session_Store() )->get( $id )['status'] );
		// A third person with closure management still can.
		$manager = self::factory()->user->create_and_get( array( 'role' => 'subscriber' ) );
		$manager->add_cap( 'manage_woocommerce_pos_closures' );
		$close['approver_token'] = Auth::instance()->generate_access_token( $manager );
		$response = $this->post( 'sessions/' . $id . '/status', $close );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( $manager->ID, $response->get_data()['approved_by'] );
	}

	/** Open and closed sessions cannot receive credential approval. */
	public function test_approve_non_counting_session_returns_conflict(): void {
		$id = $this->post( 'sessions', $this->fields() )->get_data()['id'];
		$manager = self::factory()->user->create_and_get(
			array(
				'role' => 'subscriber',
				'user_pass' => 'approval-fixture',
			)
		);
		$manager->add_cap( 'manage_woocommerce_pos_closures' );
		foreach ( array( 'open', 'counting', 'closed' ) as $status ) {
			$this->post(
				'sessions/' . $id . '/status',
				array(
					'status' => $status,
					'at' => '2026-09-11T11:00:00Z',
					'counted' => array( 'cash' => '100' ),
				)
			);
			if ( 'counting' === $status ) {
				continue;
			}
			$response = $this->post(
				'sessions/' . $id . '/approve',
				array(
					'username' => $manager->user_login,
					'password' => 'approval-fixture',
				)
			);
			$this->assertSame( 409, $response->get_status() );
			$this->assertSame( 'wcpos_session_transition_refused', $response->get_data()['code'] );
		}
	}

	/** A close fixture derives expected cash from a captured ledger row, not the float. */
	private function counting_session_with_cash_sale(): string {
		$fields = array_merge( $this->fields(), array( 'counted_float' => '0' ) );
		$id = $this->post( 'sessions', $fields )->get_data()['id'];
		$order = new \WC_Order();
		$order->set_total( '100' );
		// The register keys the sale's fiscal row for tearDown; a carry's closure commits it.
		$order->update_meta_data( '_wcpos_register', $fields['register_id'] );
		$order->save();
		$payment = Ledger::instance()->record(
			$order,
			array(
				'id' => wp_generate_uuid4(),
				'method_id' => 'pos_cash',
				'amount' => '100',
				'session_id' => $id,
			)
		);
		$this->assertSame( 'captured', $payment['status'] );
		$this->assertSame( array( 'cash' => '100.0000' ), Session_Figures::for_session( ( new Register_Session_Store() )->get( $id ) )->expected() );
		$this->assertSame(
			200,
			$this->post(
				'sessions/' . $id . '/status',
				array(
					'status' => 'counting',
					'at' => '2026-09-11T11:00:00Z',
				)
			)->get_status()
		);
		return $id;
	}

	/** Over-threshold cash requires persisted approval or the existing manager token. */
	public function test_close_over_threshold_requires_approval(): void {
		$settings = static function ( $values ) {
			$values['variance_threshold'] = '5.00';
			return $values;
		};
		add_filter( 'wcpos_general_settings', $settings );
		try {
			$id = $this->counting_session_with_cash_sale();
			$route = 'sessions/' . $id . '/status';
			$close = array(
				'status' => 'closed',
				'at' => '2026-09-11T12:00:00Z',
				'counted' => array( 'cash' => '80' ),
			);
			$response = $this->post( $route, $close );
			$this->assertSame( 403, $response->get_status() );
			$this->assertSame( 'wcpos_override_refused', $response->get_data()['code'] );
			$this->assertSame( '-20.0000', $response->get_data()['data']['variance'] );
			$this->assertSame( '5.00', $response->get_data()['data']['threshold'] );
			$this->assertSame( 'counting', ( new Register_Session_Store() )->get( $id )['status'] );
			$manager = self::factory()->user->create_and_get(
				array(
					'role' => 'subscriber',
					'user_pass' => 'approval-fixture',
				)
			);
			$manager->add_cap( 'manage_woocommerce_pos_closures' );
			$this->assertSame(
				200,
				$this->post(
					'sessions/' . $id . '/approve',
					array(
						'username' => $manager->user_login,
						'password' => 'approval-fixture',
						'counted' => $close['counted'],
					)
				)->get_status()
			);
			$response = $this->post( $route, $close );
			$this->assertSame( 200, $response->get_status() );
			$this->assertSame( $manager->ID, $response->get_data()['approved_by'] );
			$id = $this->counting_session_with_cash_sale();
			$close['approver_token'] = Auth::instance()->generate_access_token( $manager );
			$response = $this->post( 'sessions/' . $id . '/status', $close );
			$this->assertSame( 200, $response->get_status() );
			$this->assertSame( $manager->ID, $response->get_data()['approved_by'] );
		} finally {
			remove_filter( 'wcpos_general_settings', $settings );
		}
	}

	/** Blank thresholds and exact decimal boundaries determine whether approval is needed. */
	public function test_close_threshold_boundaries_are_enforced(): void {
		foreach ( array( array( '', '80', 200 ), array( '5.00', '96', 200 ), array( '5.00', '95', 200 ), array( '5.00', '105', 200 ), array( '4.99999', '95', 403 ) ) as list( $threshold, $cash, $status ) ) {
			$settings = static function ( $values ) use ( $threshold ) {
				$values['variance_threshold'] = $threshold;
				return $values;
			};
			add_filter( 'wcpos_general_settings', $settings );
			try {
				$id = $this->counting_session_with_cash_sale();
				$response = $this->post(
					'sessions/' . $id . '/status',
					array(
						'status' => 'closed',
						'at' => '2026-09-11T12:00:00Z',
						'counted' => array( 'cash' => $cash ),
					)
				);
				$this->assertSame( $status, $response->get_status() );
				if ( 200 === $status ) {
					$this->assertNull( $response->get_data()['approved_by'] );
				} else {
					$this->assertSame( 'wcpos_override_refused', $response->get_data()['code'] );
					$this->assertSame( '-5.0000', $response->get_data()['data']['variance'] );
					$this->assertSame( '4.99999', $response->get_data()['data']['threshold'] );
				}
			} finally {
				remove_filter( 'wcpos_general_settings', $settings );
			}
		}
	}

	/** Movements enforce amounts, append once, and refuse invalid void targets. */
	public function test_movements_validation_voids_and_replays(): void {
		$id = $this->post( 'sessions', $this->fields() )->get_data()['id'];
		$fields = array(
			'id' => wp_generate_uuid4(),
			'session_id' => $id,
			'type' => 'paid_in',
			'amount' => '20',
			'reason' => 'Change',
			'created_at' => '2026-09-11T10:00:00Z',
		);
		foreach ( array(
			'paid_in' => '20',
			'paid_out' => '5',
			'no_sale' => '0',
		) as $type => $amount ) {
			$fields = array_merge(
				$fields,
				array(
					'id' => wp_generate_uuid4(),
					'type' => $type,
					'amount' => $amount,
				)
			);
			$result = $this->post( 'movements', $fields );
			$this->assertSame( 201, $result->get_status() );
			$this->assertSame( get_current_user_id(), $result->get_data()['actor'] );
			// A till's retry carries the same body, so the (session, uuid) key is always present.
			$replay = $this->post(
				'movements',
				array(
					'id' => $fields['id'],
					'session_id' => $fields['session_id'],
				)
			);
			$this->assertSame( 200, $replay->get_status() );
			$this->assertSame( $result->get_data(), $replay->get_data() );
			if ( 'paid_in' === $type ) {
				$unvoided = $fields['id'];
			}
			if ( 'paid_out' === $type ) {
				$target = $fields['id'];
			}
		}
		$fields['id'] = wp_generate_uuid4();
		foreach ( array(
			'paid_in' => '0',
			'no_sale' => '3',
		) as $type => $amount ) {
			$this->assertSame(
				400,
				$this->post(
					'movements',
					array_merge(
						$fields,
						array(
							'type' => $type,
							'amount' => $amount,
						)
					)
				)->get_status()
			);
		}
		foreach ( array( array( 'amount' => '0.00001' ), array( 'reason' => str_repeat( 'x', 501 ) ), array( 'reason' => '' ), array( 'reason' => array() ), array( 'created_at' => 'bad' ) ) as $invalid ) {
			$this->assertSame( 400, $this->post( 'movements', array_merge( $fields, $invalid ) )->get_status() );
		}
		$fields = array_merge(
			$fields,
			array(
				'type' => 'void',
				'amount' => '0',
				'voids' => $target,
				'reason' => '',
			)
		);
		$this->assertSame( 201, $this->post( 'movements', $fields )->get_status() );
		$this->assertSame( $fields['id'], ( new Cash_Movement_Store() )->get( $id, $target )['voided_by'] );
		$this->assertSame( 200, $this->post( 'movements', $fields )->get_status() );
		$void = $fields['id'];
		$fields['id'] = wp_generate_uuid4();
		foreach ( array( $target, $void, wp_generate_uuid4() ) as $target_id ) {
			$fields['voids'] = $target_id;
			$this->assertSame( 409, $this->post( 'movements', $fields )->get_status() );
		}
		$this->assertCount( 4, ( new Cash_Movement_Store() )->list( $id ) );
		$other = $this->post( 'sessions', $this->fields() )->get_data();
		$fields['voids'] = $unvoided;
		$fields['session_id'] = $other['id'];
		$this->assertSame( 409, $this->post( 'movements', $fields )->get_status() );
		$fields['session_id'] = $id;
		$get = $this->server->dispatch( $this->wp_rest_get_request( '/wcpos/v2/sessions/' . $id . '/movements' ) );
		$this->assertSame( ( new Cash_Movement_Store() )->list( $id ), $get->get_data() );
		$fields['created_at'] = '2026-09-11T12:00:00Z';
		foreach ( array( 'counting', 'closed' ) as $status ) {
			$this->post(
				'sessions/' . $id . '/status',
				array(
					'status' => $status,
					'at' => '2026-09-11T12:00:00Z',
					'counted' => array( 'cash' => '100' ),
				)
			);
			$this->assertSame( 409, $this->post( 'movements', $fields )->get_status() );
		}
	}

	/** Post a cash movement while the request's store reach is store 789 only.
	 *
	 * @param array $fields Request fields.
	 */
	private function movement_in_reach_789( array $fields ) {
		$reach = static function () {
			return array( 'store_id' => array( 789 ) );
		};
		add_filter( Store_Reach::FILTER, $reach );
		try {
			return $this->post( 'movements', $fields );
		} finally {
			remove_filter( Store_Reach::FILTER, $reach );
		}
	}

	/** A movement on a session outside the store reach answers exactly as one on an unknown session. */
	public function test_movement_create_other_store_session_answers_as_unknown_session(): void {
		// Arrange.
		$session_id = $this->post( 'sessions', $this->fields( 456 ) )->get_data()['id'];
		$movement = array(
			'id' => wp_generate_uuid4(),
			'type' => 'paid_out',
			'amount' => '200',
			'reason' => 'Supplies',
			'created_at' => '2026-09-11T10:00:00Z',
		);

		// Act.
		$unknown = $this->movement_in_reach_789( array( 'session_id' => wp_generate_uuid4() ) + $movement );
		$response = $this->movement_in_reach_789( array( 'session_id' => $session_id ) + $movement );

		// Assert.
		$this->assertSame( $unknown->get_status(), $response->get_status() );
		$this->assertSame( $unknown->get_data(), $response->get_data() );
		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( 'wcpos_session_not_open', $response->get_data()['code'] );
		$this->assertSame( array(), ( new Cash_Movement_Store() )->list( $session_id ) );
	}

	/** A reversal on a session outside the store reach answers as an unknown session and leaves its target unvoided. */
	public function test_movement_void_other_store_session_answers_as_unknown_session(): void {
		// Arrange.
		$session_id = $this->post( 'sessions', $this->fields( 456 ) )->get_data()['id'];
		$target = $this->movement( $session_id, 'paid_in', '20', 'Change' );
		$movement = array(
			'id' => wp_generate_uuid4(),
			'type' => 'void',
			'amount' => '0',
			'voids' => $target,
			'reason' => '',
			'created_at' => '2026-09-11T10:00:00Z',
		);

		// Act.
		$unknown = $this->movement_in_reach_789( array( 'session_id' => wp_generate_uuid4() ) + $movement );
		$response = $this->movement_in_reach_789( array( 'session_id' => $session_id ) + $movement );

		// Assert.
		$this->assertSame( $unknown->get_status(), $response->get_status() );
		$this->assertSame( $unknown->get_data(), $response->get_data() );
		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( 'wcpos_session_not_open', $response->get_data()['code'] );
		$this->assertNull( ( new Cash_Movement_Store() )->get( $session_id, $target )['voided_by'] );
	}

	/** A replay naming a movement outside the store reach answers as an unknown session and returns no movement. */
	public function test_movement_replay_other_store_answers_as_unknown_session(): void {
		// Arrange.
		$session_id = $this->post( 'sessions', $this->fields( 456 ) )->get_data()['id'];
		$movement_id = $this->movement( $session_id, 'paid_in', '20', 'Change' );

		// Act.
		$unknown = $this->movement_in_reach_789(
			array(
				'id' => $movement_id,
				'session_id' => wp_generate_uuid4(),
			)
		);
		$response = $this->movement_in_reach_789(
			array(
				'id' => $movement_id,
				'session_id' => $session_id,
			)
		);

		// Assert.
		$this->assertSame( $unknown->get_status(), $response->get_status() );
		$this->assertSame( $unknown->get_data(), $response->get_data() );
		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'rest_invalid_param', $response->get_data()['code'] );
		$this->assertArrayNotHasKey( 'amount', $response->get_data() );
		$this->assertArrayNotHasKey( 'reason', $response->get_data() );

		// Arrange.
		$movement = array(
			'id' => $movement_id,
			'type' => 'paid_in',
			'amount' => '20',
			'reason' => 'Change',
			'created_at' => '2026-09-11T10:00:00Z',
		);

		// Act.
		$unknown = $this->movement_in_reach_789( array( 'session_id' => wp_generate_uuid4() ) + $movement );
		$response = $this->movement_in_reach_789( array( 'session_id' => $session_id ) + $movement );

		// Assert.
		$this->assertSame( $unknown->get_status(), $response->get_status() );
		$this->assertSame( $unknown->get_data(), $response->get_data() );
		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( 'wcpos_session_not_open', $response->get_data()['code'] );
		$this->assertArrayNotHasKey( 'amount', $response->get_data() );
		$this->assertArrayNotHasKey( 'reason', $response->get_data() );
	}

	/** A movement on a session inside the store reach is recorded. */
	public function test_movement_session_in_reach_succeeds(): void {
		// Arrange.
		$session_id = $this->post( 'sessions', $this->fields( 789 ) )->get_data()['id'];

		// Act.
		$response = $this->movement_in_reach_789(
			array(
				'id' => wp_generate_uuid4(),
				'session_id' => $session_id,
				'type' => 'paid_in',
				'amount' => '20',
				'reason' => 'Change',
				'created_at' => '2026-09-11T10:00:00Z',
			)
		);

		// Assert.
		$this->assertSame( 201, $response->get_status() );
		$this->assertCount( 1, ( new Cash_Movement_Store() )->list( $session_id ) );
	}

	/** Lists are newest first, paginated, validated and extension-scoped. */
	public function test_list_pagination_and_extension_filters(): void {
		$a = $this->post( 'sessions', $this->fields( 765 ) )->get_data();
		$b = $this->post(
			'sessions',
			array_merge(
				$this->fields( 765 ),
				array(
					'opened_at' => '2026-09-12T10:00:00Z',
				)
			)
		)->get_data();
		$this->assertSame( 765, $a['store_id'] );
		$list_scope = static function ( $args ) {
			$args['store_id'] = 765;
			return $args;
		};
		add_filter( 'wcpos_sessions_list_args', $list_scope );
		try {
			foreach ( array(
				1 => $b['id'],
				2 => $a['id'],
			) as $page => $id ) {
				$request = $this->wp_rest_get_request( '/wcpos/v2/sessions' );
				$request->set_query_params(
					array(
						'page' => $page,
						'per_page' => 1,
					)
				);
				$this->assertSame( array( $id ), array_column( $this->server->dispatch( $request )->get_data(), 'id' ) );
			}
			$request->set_query_params(
				array(
					'register_id' => $a['register_id'],
					'status' => 'open',
				)
			);
			$this->assertSame( array( $a['id'] ), array_column( $this->server->dispatch( $request )->get_data(), 'id' ) );
			foreach ( array( array( 'status' => 'invalid' ), array( 'per_page' => 101 ), array( 'page' => 0 ), array( 'register_id' => 'bad' ) ) as $params ) {
				$request->set_query_params( $params );
				$this->assertSame( 400, $this->server->dispatch( $request )->get_status() );
			}
		} finally {
			remove_filter( 'wcpos_sessions_list_args', $list_scope );
		}
	}

	/** A target voided while the void waited for the register lock is a conflict, not a persisted orphan or 500. */
	public function test_void_stamp_zero_rows_rolls_back_and_returns_409(): void {
		$session = $this->post( 'sessions', $this->fields() )->get_data();
		$fields = array(
			'id' => wp_generate_uuid4(),
			'session_id' => $session['id'],
			'type' => 'paid_out',
			'amount' => '5',
			'reason' => 'Change',
			'created_at' => '2026-09-11T10:00:00Z',
		);
		$target = $this->post( 'movements', $fields )->get_data();
		$fields = array_merge(
			$fields,
			array(
				'id' => wp_generate_uuid4(),
				'type' => 'void',
				'amount' => '0',
				'voids' => $target['id'],
			)
		);
		$store = new Cash_Movement_Store();
		$stamped = array_merge( $store->get( $session['id'], $target['id'] ), array( 'voided_by' => wp_generate_uuid4() ) );
		$sessions = ( new Register_Session_Store() )->table_name();
		$raced = false;
		$refuse = static function ( $sql ) use ( $sessions, $session, $stamped, &$raced ) {
			if ( ! $raced && false !== strpos( $sql, "GET_LOCK( 'wcpos_register_" . $session['register_id'] ) ) {
				$raced = true;
				$GLOBALS['wpdb']->update( $sessions, array( 'movements' => wp_json_encode( array( Cash_Movement_Store::entry( $stamped ) ) ) ), array( 'id' => $session['id'] ) );
			}
			return $sql;
		};
		add_filter( 'query', $refuse );
		try {
			$response = $this->post( 'movements', $fields );
		} finally {
			remove_filter( 'query', $refuse );
		}
		$this->assertTrue( $raced );
		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( 'wcpos_movement_void_refused', $response->get_data()['code'] );
		$this->assertNull( $store->get( $session['id'], $fields['id'] ) );
		$this->assertSame( $stamped, $store->get( $session['id'], $target['id'] ) );
		$this->assertCount( 1, $store->list( $session['id'] ) );
	}

	/** A revoked session's access token cannot approve a close once its cached revocation is gone. */
	public function test_close_with_revoked_session_approver_token_is_refused(): void {
		// Arrange.
		$id = $this->post( 'sessions', $this->fields() )->get_data()['id'];
		$route = 'sessions/' . $id . '/status';
		$close = array(
			'status' => 'counting',
			'at' => '2026-09-11T11:00:00Z',
		);
		$this->post( $route, $close );
		$close['status'] = 'closed';
		$close['counted'] = array( 'cash' => '100' );
		$manager = self::factory()->user->create_and_get( array( 'role' => 'subscriber' ) );
		$manager->add_cap( 'manage_woocommerce_pos_closures' );
		$tokens = Auth::instance()->generate_token_pair( $manager );
		$jti = Auth::instance()->validate_token( $tokens['refresh_token'], 'refresh' )->jti;
		Auth::instance()->revoke_session_with_blacklist( $manager->ID, $jti );
		delete_transient( 'wcpos_blacklist_' . $jti );
		$close['approver_token'] = $tokens['access_token'];

		// Act.
		$refused = $this->post( $route, $close );

		// Assert.
		$this->assertSame( 403, $refused->get_status() );
		$this->assertSame( 'wcpos_override_refused', $refused->get_data()['code'] );
		$stored = ( new Register_Session_Store() )->get( $id );
		$this->assertSame( 'counting', $stored['status'] );
		$this->assertNull( $stored['approved_by'] );
		// Control: a fresh session-linked token for the same manager approves the close.
		$close['approver_token'] = Auth::instance()->generate_token_pair( $manager )['access_token'];
		$response = $this->post( $route, $close );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( $manager->ID, $response->get_data()['approved_by'] );
	}
	/** Session details, movements and lists all honor the same reach. */
	public function test_session_read_outside_store_reach_reads_as_absent(): void {
		// Arrange: create directly; POST store sourcing is not under test.
		$fields = $this->fields();
		$row = ( new Register_Session_Store() )->create(
			array(
				'id' => $fields['id'],
				'register_id' => $fields['register_id'],
				'store_id' => 456,
				'opened_at_gmt' => '2026-09-11 08:00:00',
				'opened_by' => get_current_user_id(),
				'expected_float' => null,
				'counted_float' => '100',
			)
		);
		$filter = static function () {
			return array( 'store_id' => array( 789 ) );
		};
		add_filter( Store_Reach::FILTER, $filter );
		try {
			foreach ( array( '', '/movements' ) as $suffix ) {
				// Act.
				$absent = $this->server->dispatch( $this->wp_rest_get_request( '/wcpos/v2/sessions/' . wp_generate_uuid4() . $suffix ) );
				$response = $this->server->dispatch( $this->wp_rest_get_request( '/wcpos/v2/sessions/' . $row['id'] . $suffix ) );
				// Assert.
				$this->assertSame( $absent->get_status(), $response->get_status() );
				$this->assertSame( $absent->get_data()['code'], $response->get_data()['code'] );
			}
			$list = $this->server->dispatch( $this->wp_rest_get_request( '/wcpos/v2/sessions' ) );
			$this->assertSame( 200, $list->get_status() );
			$this->assertNotContains( $row['id'], array_column( $list->get_data(), 'id' ) );
		} finally {
			remove_filter( Store_Reach::FILTER, $filter );
		}
	}
	/** Both NULL and zero sessions use the same item and list reach. */
	public function test_unassigned_session_is_reachable_only_with_the_unassigned_key(): void {
		// Arrange.
		$ids = array();
		foreach ( array( null, 0 ) as $store_id ) {
			$fields = $this->fields();
			$ids[] = ( new Register_Session_Store() )->create(
				array(
					'id' => $fields['id'],
					'register_id' => $fields['register_id'],
					'store_id' => $store_id,
					'opened_at_gmt' => '2026-09-11 08:00:00',
					'opened_by' => get_current_user_id(),
					'expected_float' => null,
					'counted_float' => '100',
				)
			)['id'];
		}
		foreach ( array( true, false ) as $unassigned ) {
			$filter = static function () use ( $unassigned ) {
				return array( 'store_id' => array( 789 ) ) + ( $unassigned ? array( 'unassigned' => true ) : array() );
			};
			add_filter( Store_Reach::FILTER, $filter );
			try {
				foreach ( $ids as $id ) {
					foreach ( array( '', '/movements' ) as $suffix ) {
						// Act.
						$response = $this->server->dispatch( $this->wp_rest_get_request( '/wcpos/v2/sessions/' . $id . $suffix ) );
						// Assert.
						$this->assertSame( $unassigned ? 200 : 404, $response->get_status() );
						if ( ! $unassigned ) {
							$absent = $this->server->dispatch( $this->wp_rest_get_request( '/wcpos/v2/sessions/' . wp_generate_uuid4() . $suffix ) );
							$this->assertSame( $absent->get_status(), $response->get_status() );
							$this->assertSame( $absent->get_data()['code'], $response->get_data()['code'] );
						}
					}
				}
				$list = $this->server->dispatch( $this->wp_rest_get_request( '/wcpos/v2/sessions' ) );
				$this->assertSame( 200, $list->get_status() );
				$actual = array_column( $list->get_data(), 'id' );
				sort( $actual );
				sort( $ids );
				$this->assertSame( $unassigned ? $ids : array(), $actual );
			} finally {
				remove_filter( Store_Reach::FILTER, $filter );
			}
		}
	}
	/** A read the table cannot answer is a 500 with the read code, never a 404 for a session that exists. */
	public function test_failed_read_is_a_read_error_not_a_missing_session(): void {
		global $wpdb;
		$id = $this->post( 'sessions', $this->fields() )->get_data()['id'];
		$store = new \WCPOS\WooCommercePOS\Services\Register_Session_Store();
		$table = $store->table_name();
		$wpdb->query( "ALTER TABLE {$table} DROP COLUMN counting_by" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Owned table, test setup.
		try {
			$response = $this->server->dispatch( $this->wp_rest_get_request( '/wcpos/v2/sessions/' . $id ) );
			$this->assertSame( 500, $response->get_status() );
			$this->assertSame( 'wcpos_session_read_failed', $response->get_data()['code'] );
		} finally {
			$wpdb->query( "ALTER TABLE {$table} ADD COLUMN counting_by BIGINT NULL AFTER counting_started_at_gmt" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Owned table, test teardown.
		}
	}
}
