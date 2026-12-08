<?php
/**
 * Every WCPOS route withholds customer contact details from a role without
 * view_woocommerce_pos_customer_details (roadmap 633).
 *
 * @package WCPOS\WooCommercePOS\Tests\API
 */

namespace WCPOS\WooCommercePOS\Tests\API;

require_once __DIR__ . '/../../Helpers/Withheld_Fields_Walk.php';

use WCPOS\WooCommercePOS\Services\Store_Defaults;
use WCPOS\WooCommercePOS\Sync\Pos_Uuid;
use WCPOS\WooCommercePOS\Tests\Helpers\Withheld_Fields_Walk;
use WCPOS\WooCommercePOS\Tests\Sync\Sync_REST_Store_Test_Case;
use WP_REST_Request;

/**
 * Walks the registered wcpos/v1 and wcpos/v2 routes, and the wc/v3 customer and order
 * routes, as served to the client, and writes contact through every write lane.
 */
class Test_Withheld_Customer_Details_Walk extends Sync_REST_Store_Test_Case {
	use Withheld_Fields_Walk;

	/**
	 * GET routes the walk cannot serve as JSON, with the reason: each prints the order by design.
	 *
	 * @var array<string, string>
	 */
	private const UNWALKABLE = array(
		'#/receipts/\(\?P<order_id>[^/]+/pdf$#' => 'PDF bytes through Raw_Response, printed for the customer; the JSON receipt route is walked.',
		'#/print-jobs/cloudprnt#'               => 'Star CloudPRNT device poll: printer-token auth and raw job bytes through Raw_Response.',
		'#/closures/export$#'                   => 'Closure CSV through Raw_Response; closure rows carry no customer.',
	);

	/**
	 * Query parameters that make a GET route answer with its records.
	 *
	 * @var array<string, array>
	 */
	private const QUERY_HINTS = array(
		'#/receipts/\(\?P<order_id>[^/]+$#' => array( 'mode' => 'live' ),
		'#/orders/pull$#'                   => array(
			'limit'          => 100,
			'updated_at_gmt' => '1970-01-01T00:00:00.000Z',
			'order_id'       => 0,
			'sequence'       => 0,
		),
		'#/digests$#'                       => array( 'collection' => 'customers' ),
	);

	/** Build the customer, a product and the customer's paid order. */
	public function setUp(): void {
		parent::setUp();
		$this->arrange_storage();
		$this->install_sync_pipeline();
		$this->create_cost_products( false );
		$this->create_contact_customer();
	}

	/** Restore auth and roles. */
	public function tearDown(): void {
		$this->restore_withheld_state();
		parent::tearDown();
	}

	/** Storage seam for the HPOS subclass. */
	protected function arrange_storage(): void {
	}

	/** The admin is sent contact on the customer, order, receipt and both v2 pulls. */
	public function test_customer_details_admin_control_sees_contact_on_customer_and_order_paths(): void {
		// Arrange.
		$this->sign_in_with_token( $this->user );
		// Act.
		$walk = $this->walk();
		// Assert.
		$paths = array(
			'/wcpos/v1/customers/' . $this->ids['customer'],
			'/wcpos/v1/orders/' . $this->ids['order'],
			'/wcpos/v1/receipts/' . $this->ids['order'],
			'/wcpos/v2/customers',
			'/wcpos/v2/orders/pull',
		);
		foreach ( $paths as $path ) {
			$this->assertArrayHasKey( $path, $walk );
			$this->assertNotSame( array(), $walk[ $path ]['contact'], $path );
		}
	}

	/** A cashier without the permission gets no contact from any walked GET, and the same routes still answer. */
	public function test_customer_details_restricted_walk_serves_no_contact_on_any_get(): void {
		// Arrange.
		$this->sign_in_with_token( $this->user );
		$admin = $this->walk();
		$this->sign_in_with_token( $this->contact_restricted_cashier() );
		// Act.
		$walk = $this->walk();
		// Assert.
		$this->assertGreaterThan( 100, \count( $walk ) );
		foreach ( $walk as $path => $result ) {
			$this->assertSame( array(), $result['contact'], $path );
		}
		foreach ( $admin as $path => $result ) {
			if ( array() !== $result['contact'] ) {
				$this->assertSame( 200, $walk[ $path ]['status'], $path . ' must still answer the cashier' );
			}
		}
	}

	/** The restricted customer record keeps the names and the tax location, and drops the contact keys. */
	public function test_customer_details_restricted_customer_record_keeps_names_and_location(): void {
		// Arrange.
		$this->sign_in_with_token( $this->contact_restricted_cashier() );
		$pull = $this->wp_rest_get_request( '/wcpos/v2/customers' );
		$pull->set_query_params( array( 'include' => array( $this->ids['customer'] ) ) );
		// Act.
		list( $status, $body )       = $this->serve( $this->wp_rest_get_request( '/wcpos/v1/customers/' . $this->ids['customer'] ) );
		list( $v2_status, $v2_body ) = $this->serve( $pull );
		// Assert.
		$this->assertSame( 200, $status, wp_json_encode( $body ) );
		$this->assertArrayHasKey( 'billing', $body );
		$this->assertSame( 'Walk', $body['billing']['first_name'] );
		$this->assertSame( 'AU', $body['billing']['country'] );
		$this->assertSame( '2000', $body['billing']['postcode'] );
		$this->assertArrayNotHasKey( 'email', $body );
		foreach ( array( 'email', 'phone', 'address_1', 'company' ) as $key ) {
			$this->assertArrayNotHasKey( $key, $body['billing'], 'billing.' . $key );
		}
		// The lane the app pulls customers from.
		$this->assertSame( 200, $v2_status, wp_json_encode( $v2_body ) );
		$this->assertCount( 1, $v2_body );
		$this->assertSame( 'Walk', $v2_body[0]['first_name'] );
		$this->assertSame( 'Sixthree', $v2_body[0]['last_name'] );
		foreach ( array( 'first_name', 'last_name', 'city', 'state', 'postcode', 'country' ) as $key ) {
			$this->assertSame( self::$contact_billing[ $key ], $v2_body[0]['billing'][ $key ], 'v2 billing.' . $key );
		}
		$this->assertArrayNotHasKey( 'email', $v2_body[0] );
		foreach ( array( 'email', 'phone', 'company', 'address_1', 'address_2' ) as $key ) {
			$this->assertArrayNotHasKey( $key, $v2_body[0]['billing'], 'v2 billing.' . $key );
		}
	}

	/** A WCPOS token on plain wc/v3 customer and order routes serves the cashier no contact. */
	public function test_customer_details_wc_v3_with_token_serves_no_contact(): void {
		// Arrange.
		$this->sign_in_with_token( $this->contact_restricted_cashier() );
		foreach ( $this->wc_v3_paths() as $path => $query ) {
			$request = new WP_REST_Request( 'GET', $path );
			$request->set_query_params( $query );
			// Act.
			list( $status, $body ) = $this->serve( $request );
			// Assert.
			$this->assertSame( 200, $status, $path . ' ' . wp_json_encode( $body ) );
			$this->assertStringContainsString( 'Sixthree', (string) wp_json_encode( $body ), $path . ' must serve the fixture' );
			$this->assertSame( array(), $this->contact_paths( $body ), $path );
		}
	}

	/** A cookie-authenticated wc/v3 request is outside the contract and keeps contact. */
	public function test_customer_details_wc_v3_with_cookie_keeps_contact(): void {
		// Arrange.
		$this->sign_in_with_cookie( $this->contact_restricted_cashier() );
		foreach ( $this->wc_v3_paths() as $path => $query ) {
			$request = new WP_REST_Request( 'GET', $path );
			$request->set_query_params( $query );
			// Act.
			list( $status, $body ) = $this->serve( $request );
			// Assert.
			$this->assertSame( 200, $status, $path . ' ' . wp_json_encode( $body ) );
			$this->assertNotSame( array(), $this->contact_paths( $body ), $path );
		}
	}

	/** A restricted push of an emptied address keeps the stored contact and applies the rest. */
	public function test_customer_details_restricted_push_empty_billing_keeps_stored_address(): void {
		// Arrange.
		$this->sign_in_with_token( $this->contact_restricted_cashier() );
		$base    = $this->pulled_record( 'customers', $this->ids['customer'] )['_rxdb_revision'];
		$payload = array(
			'first_name' => 'Renamed',
			'billing'    => array(
				'email'     => '',
				'phone'     => '',
				'address_1' => '',
			),
		);
		// Act.
		list( $status, $body ) = $this->serve( $this->push_request( 'customers', 'update', $this->customer_uuid(), $base, $payload ) );
		// Assert.
		$this->assertSame( 200, $status, wp_json_encode( $body ) );
		$stored = new \WC_Customer( $this->ids['customer'] );
		$this->assertSame( 'Renamed', $stored->get_first_name() );
		$this->assertSame( 'walk633@example.test', $stored->get_billing_email() );
		$this->assertSame( '+61 400 633 633', $stored->get_billing_phone() );
		$this->assertSame( '633 Withheld St', $stored->get_billing_address_1() );
	}

	/** A restricted cashier's typed contact is stored, and the push response does not send it back. */
	public function test_customer_details_restricted_push_typed_values_are_stored_not_served(): void {
		// Arrange.
		$this->sign_in_with_token( $this->contact_restricted_cashier() );
		$typed   = array( 'typed633@example.test', '+61 400 633 999', '99 Typed Rd' );
		$payload = array(
			'username'   => 'typed633',
			'email'      => $typed[0],
			'first_name' => 'Typed',
			'billing'    => array(
				'first_name' => 'Typed',
				'email'      => $typed[0],
				'phone'      => $typed[1],
				'address_1'  => $typed[2],
			),
		);
		// Act.
		list( $status, $body ) = $this->serve( $this->push_request( 'customers', 'create', wp_generate_uuid4(), null, $payload ) );
		// Assert.
		$this->assertLessThan( 300, $status, wp_json_encode( $body ) );
		$user = get_user_by( 'email', $typed[0] );
		$this->assertInstanceOf( \WP_User::class, $user );
		$stored = new \WC_Customer( $user->ID );
		$this->assertSame( $typed[0], $stored->get_billing_email() );
		$this->assertSame( $typed[1], $stored->get_billing_phone() );
		$this->assertSame( $typed[2], $stored->get_billing_address_1() );
		$this->assertStringContainsString( 'Typed', (string) wp_json_encode( $body ) );
		foreach ( $typed as $value ) {
			$this->assertStringNotContainsString( $value, (string) wp_json_encode( $body ) );
		}
	}

	/** An empty billing email on a v1 order update, or a v2 order push, does not clear the stored one. */
	public function test_customer_details_restricted_v1_order_update_empty_billing_email_does_not_clear(): void {
		// Arrange.
		// WooCommerce refills an empty order billing email from the account email on save, so the
		// account email differs: a cleared billing email would come back as the account's.
		wp_update_user(
			array(
				'ID'         => $this->ids['customer'],
				'user_email' => 'account633@example.test',
			)
		);
		$this->sign_in_with_token( $this->contact_restricted_cashier() );
		$request = $this->json_post(
			'/wcpos/v1/orders/' . $this->ids['order'],
			array(
				'billing'       => array( 'email' => '' ),
				'customer_note' => 'Updated',
			)
		);
		$request->set_method( 'PUT' );
		// Act.
		list( $status, $body ) = $this->serve( $request );
		// Assert.
		$this->assertSame( 200, $status, wp_json_encode( $body ) );
		$order = wc_get_order( $this->ids['order'] );
		$this->assertSame( 'Updated', $order->get_customer_note() );
		$this->assertSame( 'walk633@example.test', $order->get_billing_email() );

		// Arrange: the same write on the lane the app pushes orders through.
		$mutation = wp_generate_uuid4();
		$push     = $this->json_post(
			'/wcpos/v2/push/orders',
			array(
				'mutationId'   => $mutation,
				'operation'    => 'update',
				'collection'   => 'orders',
				'recordId'     => $this->uuid_of( 'order' ),
				'baseRevision' => $this->pulled_order( $this->ids['order'] )['sync']['revision'],
				'payload'      => array(
					'billing'       => array( 'email' => '' ),
					'customer_note' => 'Pushed',
				),
			)
		);
		$push->set_header( 'Idempotency-Key', $mutation );
		// Act.
		list( $push_status, $push_body ) = $this->serve( $push );
		// Assert.
		$this->assertLessThan( 300, $push_status, wp_json_encode( $push_body ) );
		$order = wc_get_order( $this->ids['order'] );
		$this->assertSame( 'Pushed', $order->get_customer_note() );
		$this->assertSame( 'walk633@example.test', $order->get_billing_email() );
	}

	/** A cashier whose role keeps the permission is sent contact: the strip follows the capability, not the role. */
	public function test_customer_details_permitted_cashier_sees_contact(): void {
		// Arrange.
		get_role( 'cashier' )->add_cap( 'view_woocommerce_pos_customer_details' );
		$cashier = self::factory()->user->create( array( 'role' => 'cashier' ) );
		$this->sign_in_with_token( $cashier );
		// Act.
		list( $status, $body )       = $this->serve( $this->wp_rest_get_request( '/wcpos/v1/customers/' . $this->ids['customer'] ) );
		$pulled                      = $this->pulled_record( 'customers', $this->ids['customer'] );
		list( $v3_status, $v3_body ) = $this->serve( new WP_REST_Request( 'GET', '/wc/v3/customers/' . $this->ids['customer'] ) );
		// Assert.
		$this->assertSame( 200, $status, wp_json_encode( $body ) );
		$this->assertSame( 'walk633@example.test', $body['email'] );
		$this->assertSame( '633 Withheld St', $body['billing']['address_1'] );
		$this->assertSame( '+61 400 633 633', $pulled['billing']['phone'] );
		$this->assertSame( 200, $v3_status, wp_json_encode( $v3_body ) );
		$this->assertSame( 'walk633@example.test', $v3_body['email'] );
		$this->assertSame( '+61 400 633 633', $v3_body['billing']['phone'] );
		$this->assertSame( '633 Withheld St', $v3_body['billing']['address_1'] );
	}

	/** The restricted cashier's own record and the store record keep their email: the rule is scoped to customer shapes. */
	public function test_customer_details_store_and_cashier_records_keep_email(): void {
		// Arrange.
		$cashier = $this->contact_restricted_cashier();
		$this->sign_in_with_token( $cashier );
		// Act.
		list( $status, $body )          = $this->serve( $this->wp_rest_get_request( '/wcpos/v1/cashier/' . $cashier ) );
		list( $v2_status, $v2_body )    = $this->serve( $this->wp_rest_get_request( '/wcpos/v2/cashier/' . $cashier ) );
		list( $stores_status, $stores ) = $this->serve( $this->wp_rest_get_request( '/wcpos/v2/stores' ) );
		// Assert.
		$this->assertSame( 200, $status, wp_json_encode( $body ) );
		$this->assertSame( get_userdata( $cashier )->user_email, $body['email'] );
		$this->assertSame( 200, $v2_status, wp_json_encode( $v2_body ) );
		$this->assertSame( get_userdata( $cashier )->user_email, $v2_body['email'] );
		$this->assertSame( 200, $stores_status, wp_json_encode( $stores ) );
		$this->assertNotSame( '', Store_Defaults::email() );
		$this->assertSame( Store_Defaults::email(), $stores[0]['email'] );
	}

	/** The customer's POS uuid. */
	private function customer_uuid(): string {
		return (string) get_user_meta( $this->ids['customer'], Pos_Uuid::META_KEY, true );
	}

	/**
	 * The wc/v3 reads that carry contact, with their query.
	 *
	 * @return array<string, array>
	 */
	private function wc_v3_paths(): array {
		return array(
			'/wc/v3/customers/' . $this->ids['customer'] => array(),
			'/wc/v3/customers'                           => array( 'search' => 'Walk' ),
			'/wc/v3/orders/' . $this->ids['order']       => array(),
			'/wc/v3/orders'                              => array(),
		);
	}

	/**
	 * Serve every walkable GET path as the current user.
	 *
	 * @return array<string, array{status: int, contact: string[]}>
	 */
	private function walk(): array {
		$walk = array();
		foreach ( $this->get_paths() as $pattern => $paths ) {
			foreach ( $paths as $path ) {
				$request = $this->wp_rest_get_request( $path );
				foreach ( self::QUERY_HINTS as $hint => $query ) {
					if ( 1 === preg_match( $hint, $pattern ) ) {
						$request->set_query_params( $query );
					}
				}
				ob_start();
				list( $status, $body ) = $this->serve( $request );
				ob_end_clean();
				$walk[ $path ] = array(
					'status'  => $status,
					'contact' => $this->contact_paths( $body ),
				);
			}
		}
		return $walk;
	}

	/**
	 * Concrete GET paths for every walkable wcpos GET handler, by route pattern.
	 *
	 * @return array<string, string[]>
	 */
	private function get_paths(): array {
		$paths = array();
		foreach ( rest_get_server()->get_routes() as $pattern => $handlers ) {
			if ( 1 !== preg_match( '#^/wcpos/v[12](/|$)#', $pattern ) ) {
				continue;
			}
			$gets = array_filter(
				$handlers,
				static function ( $handler ) {
					return ! empty( $handler['methods']['GET'] );
				}
			);
			if ( array() === $gets ) {
				continue;
			}
			foreach ( array_keys( self::UNWALKABLE ) as $unwalkable ) {
				if ( 1 === preg_match( $unwalkable, $pattern ) ) {
					continue 2;
				}
			}
			$paths[ $pattern ] = $this->expand( $pattern );
		}
		return $paths;
	}

	/**
	 * Substitute each (?P<name>regex) group with fixture values that match it.
	 * An alternation group (a|b|c) is walked once per alternative.
	 *
	 * @param string $pattern Route pattern.
	 * @return string[]
	 */
	private function expand( string $pattern ): array {
		$start = strpos( $pattern, '(?P<' );
		if ( false === $start ) {
			return array( $pattern );
		}
		$close = strpos( $pattern, '>', $start );
		$name  = substr( $pattern, $start + 4, $close - $start - 4 );
		$depth = 1;
		$end   = $close + 1;
		for ( $length = \strlen( $pattern ); $end < $length && $depth > 0; $end++ ) {
			if ( '\\' === $pattern[ $end ] ) {
				++$end;
				continue;
			}
			$depth += '(' === $pattern[ $end ] ? 1 : ( ')' === $pattern[ $end ] ? -1 : 0 );
		}
		$regex       = substr( $pattern, $close + 1, $end - $close - 2 );
		$before      = substr( $pattern, 0, $start );
		$after       = substr( $pattern, $end );
		$alternation = 1 === preg_match( '#^[\w-]+(\|[\w-]+)+$#', $regex );
		$out         = array();
		foreach ( $alternation ? explode( '|', $regex ) : $this->candidates( $name, $before ) as $value ) {
			if ( 1 !== preg_match( '#^(?:' . $regex . ')$#', (string) $value ) ) {
				continue;
			}
			foreach ( $this->expand( $after ) as $rest ) {
				$out[] = $before . $value . $rest;
			}
			if ( ! $alternation ) {
				break;
			}
		}
		return $out;
	}

	/**
	 * Fixture values for a path parameter, most fitting first.
	 *
	 * @param string $name   Parameter name.
	 * @param string $before Path before the parameter.
	 */
	private function candidates( string $name, string $before ): array {
		$by_name    = array(
			'product_id'  => array( $this->ids['variable'] ),
			'parent_id'   => array( $this->ids['variable'] ),
			'order_id'    => array( $this->ids['order'] ),
			'customer_id' => array( $this->ids['customer'] ),
		);
		$by_segment = array(
			'customers'  => array( $this->ids['customer'], $this->customer_uuid() ),
			'variations' => array( $this->ids['variation'], $this->uuid_of( 'variation' ) ),
			'orders'     => array( $this->ids['order'], $this->uuid_of( 'order' ) ),
			'products'   => array( $this->ids['simple'] ),
		);
		return array_merge(
			$by_name[ $name ] ?? array(),
			$by_segment[ basename( rtrim( $before, '/' ) ) ] ?? array(),
			array( $this->ids['order'], $this->ids['simple'], $this->uuid_of( 'order' ), 'customers', 'orders', '1', 'default', 'a' )
		);
	}
}
