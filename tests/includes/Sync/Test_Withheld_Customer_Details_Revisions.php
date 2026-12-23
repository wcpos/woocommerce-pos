<?php
/**
 * Revisions hash the customer and order the user is sent (roadmap 633).
 *
 * @package WCPOS\WooCommercePOS\Tests\Sync
 */

namespace WCPOS\WooCommercePOS\Tests\Sync;

require_once __DIR__ . '/../../Helpers/Withheld_Fields_Walk.php';

use WCPOS\WooCommercePOS\Sync\Revision;
use WCPOS\WooCommercePOS\Tests\Helpers\Withheld_Fields_Walk;

/**
 * Contact the user cannot see is outside their revision, so their writes are never stale for it.
 */
class Test_Withheld_Customer_Details_Revisions extends Sync_REST_Store_Test_Case {
	use Withheld_Fields_Walk;

	/**
	 * Restricted cashier id.
	 *
	 * @var int
	 */
	private $cashier = 0;

	/** Build the customer and their order. */
	public function setUp(): void {
		parent::setUp();
		$this->install_sync_pipeline();
		$this->create_cost_products( false );
		$this->create_contact_customer();
		$this->cashier = $this->contact_restricted_cashier();
	}

	/** Restore auth and roles. */
	public function tearDown(): void {
		$this->restore_withheld_state();
		parent::tearDown();
	}

	/** The revision on the restricted customer pull is the hash of the record served, not of the admin's. */
	public function test_customer_details_restricted_customer_revision_matches_served_record(): void {
		// Arrange.
		$this->sign_in_with_token( $this->user );
		$admin = $this->pulled_record( 'customers', $this->ids['customer'] );
		$this->sign_in_with_token( $this->cashier );
		// Act.
		$served = $this->pulled_record( 'customers', $this->ids['customer'] );
		// The stamp hashes the bare wc/v3 record before the augmenters add keys, so the bare
		// record this cashier is served is the one the push lane recomputes the revision from.
		list( $status, $bare ) = $this->serve( new \WP_REST_Request( 'GET', '/wc/v3/customers/' . $this->ids['customer'] ) );
		// Assert.
		$this->assertSame( 200, $status, wp_json_encode( $bare ) );
		$this->assertSame( array(), $this->contact_paths( $served ) );
		$this->assertSame( array(), $this->contact_paths( $bare ) );
		$this->assertSame( $served['_rxdb_revision'], Revision::compute( $bare ) );
		$this->assertNotSame( $admin['_rxdb_revision'], $served['_rxdb_revision'] );
	}

	/** The order revision the restricted cashier pulled is accepted as the base of their push. */
	public function test_customer_details_restricted_order_base_revision_accepts_push(): void {
		// Arrange.
		$this->sign_in_with_token( $this->cashier );
		$pulled = $this->pulled_order( $this->ids['order'] );
		// Act.
		list( $status, $body ) = $this->serve( $this->push_request( 'orders', 'update', $this->uuid_of( 'order' ), $pulled['sync']['revision'], array( 'customer_note' => 'Pushed' ) ) );
		// Assert.
		$this->assertSame( array(), $this->contact_paths( $pulled ) );
		$this->assertLessThan( 300, $status, wp_json_encode( $body ) );
		$this->assertSame( 'Pushed', wc_get_order( $this->ids['order'] )->get_customer_note() );
	}
}
