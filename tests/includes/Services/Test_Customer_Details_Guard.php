<?php
/**
 * A sale by a user without view_woocommerce_pos_customer_details gets the customer's
 * withheld contact details filled from the customer record (roadmap#633).
 *
 * @package WCPOS\WooCommercePOS\Tests\Services
 */

namespace WCPOS\WooCommercePOS\Tests\Services;

require_once __DIR__ . '/../../Helpers/Withheld_Fields_Walk.php';

use Automattic\WooCommerce\RestApi\UnitTests\Helpers\ProductHelper;
use ReflectionMethod;
use WC_Customer;
use WC_Order;
use WC_Tax;
use WCPOS\WooCommercePOS\Sync\Pos_Uuid;
use WCPOS\WooCommercePOS\Tests\Helpers\Withheld_Fields_Walk;
use WCPOS\WooCommercePOS\Tests\Sync\Sync_REST_Store_Test_Case;
use WP_REST_Request;

/**
 * The fill on create and on a customer change, on v1, the v2 push and wc/v3.
 */
class Test_Customer_Details_Guard extends Sync_REST_Store_Test_Case {
	use Withheld_Fields_Walk;

	/** The permission the fill stands in for. */
	const CUSTOMER_DETAILS_CAP = 'view_woocommerce_pos_customer_details';

	/**
	 * Customer A, as Spec A's walk fixture.
	 *
	 * @var array<string, mixed>
	 */
	const FILL_CUSTOMER_A = array(
		'username' => 'walk633',
		'email'    => 'walk633@example.test',
		'billing'  => array(
			'first_name' => 'Walk',
			'last_name'  => 'Sixthree',
			'company'    => 'Withheld633 Pty',
			'address_1'  => '633 Withheld St',
			'address_2'  => 'Unit 633',
			'city'       => 'Sydney',
			'state'      => 'NSW',
			'postcode'   => '2000',
			'country'    => 'AU',
			'email'      => 'walk633@example.test',
			'phone'      => '+61 400 633 633',
		),
		'shipping' => array(
			'first_name' => 'Walk',
			'last_name'  => 'Sixthree',
			'company'    => 'Withheld633 Pty',
			'address_1'  => '633 Withheld St',
			'address_2'  => 'Unit 633',
			'city'       => 'Sydney',
			'state'      => 'NSW',
			'postcode'   => '2000',
			'country'    => 'AU',
			'phone'      => '+61 400 633 634',
		),
	);

	/**
	 * Customer B, for a change of customer.
	 *
	 * @var array<string, mixed>
	 */
	const FILL_CUSTOMER_B = array(
		'username' => 'other633',
		'email'    => 'other633@example.test',
		'billing'  => array(
			'first_name' => 'Other',
			'last_name'  => 'Person',
			'company'    => 'Other633 Ltd',
			'address_1'  => '9 Other Rd',
			'address_2'  => 'Level 9',
			'city'       => 'Melbourne',
			'state'      => 'VIC',
			'postcode'   => '3000',
			'country'    => 'AU',
			'email'      => 'other633@example.test',
			'phone'      => '+61 400 999 999',
		),
		'shipping' => array(
			'first_name' => 'Other',
			'last_name'  => 'Person',
			'company'    => 'Other633 Ltd',
			'address_1'  => '9 Other Rd',
			'address_2'  => 'Level 9',
			'city'       => 'Melbourne',
			'state'      => 'VIC',
			'postcode'   => '3000',
			'country'    => 'AU',
			'phone'      => '+61 400 999 998',
		),
	);

	/**
	 * Withheld billing keys, and the shipping keys an order can store.
	 *
	 * @var array<string, string[]>
	 */
	const FILLED = array(
		'billing'  => array( 'email', 'phone', 'company', 'address_1', 'address_2' ),
		'shipping' => array( 'phone', 'company', 'address_1', 'address_2' ),
	);

	/**
	 * Cashier without the customer-details permission.
	 *
	 * @var int
	 */
	private $restricted = 0;

	/**
	 * Customer ids: a, b.
	 *
	 * @var array<string, int>
	 */
	private $customers = array();

	/** Build both customers and the restricted cashier. */
	public function setUp(): void {
		parent::setUp();
		$this->arrange_storage();
		$this->install_sync_pipeline();
		$this->customers['a'] = $this->fill_customer( self::FILL_CUSTOMER_A );
		$this->customers['b'] = $this->fill_customer( self::FILL_CUSTOMER_B );
		$this->restricted     = $this->details_restricted_cashier();
	}

	/** Restore options, auth and roles. */
	public function tearDown(): void {
		update_option( 'woocommerce_tax_based_on', 'shipping' );
		update_option( 'woocommerce_calc_taxes', 'no' );
		$this->restore_withheld_state();
		parent::tearDown();
	}

	/** Storage seam for the HPOS subclass. */
	protected function arrange_storage(): void {
	}

	/** A restricted v1 create for a named customer gets every withheld key from the record. */
	public function test_customer_details_guard_restricted_v1_create_fills_full_billing_and_shipping(): void {
		// Arrange.
		$this->sign_in_with_token( $this->restricted );

		// Act.
		list( $status, $body ) = $this->serve( $this->json_post( '/wcpos/v1/orders', $this->sale_body( $this->customers['a'] ) ) );

		// Assert.
		$this->assertSame( 201, $status, (string) wp_json_encode( $body ) );
		$this->assert_filled_from( self::FILL_CUSTOMER_A, $this->stored( (int) $body['id'] ) );
	}

	/**
	 * Token and cookie sign-in, so the v2 forward is seen both through applies_to() and through is_v2_lane().
	 *
	 * @return array<string, array{bool}>
	 */
	public function provide_sign_ins(): array {
		return array(
			'token'  => array( true ),
			'cookie' => array( false ),
		);
	}

	/**
	 * A restricted v2 push create is filled; with a cookie only the v2 lane marks the inner wc/v3 forward.
	 *
	 * @dataProvider provide_sign_ins
	 *
	 * @param bool $token Whether the cashier signs in with a WCPOS token.
	 */
	public function test_customer_details_guard_restricted_v2_push_create_fills_full_billing( bool $token ): void {
		// Arrange.
		$token ? $this->sign_in_with_token( $this->restricted ) : $this->sign_in_with_cookie( $this->restricted );
		$uuid    = wp_generate_uuid4();
		$product = ProductHelper::create_simple_product( array( 'regular_price' => 10 ) );
		$payload = $this->sale_body( $this->customers['a'] ) + array(
			'status'     => 'pending',
			'line_items' => array(
				array(
					'product_id' => $product->get_id(),
					'quantity'   => 1,
				),
			),
			'meta_data'  => array(
				array(
					'key'   => Pos_Uuid::META_KEY,
					'value' => $uuid,
				),
			),
		);

		// Act.
		list( $status, $body ) = $this->serve( $this->push_request( 'orders', 'create', $uuid, null, $payload ) );

		// Assert.
		$this->assertSame( 201, $status, (string) wp_json_encode( $body ) );
		$this->assert_filled_from( self::FILL_CUSTOMER_A, $this->stored( (int) $body['document']['id'] ) );
	}

	/** A non-empty value the cashier typed is stored; the other keys come from the record. */
	public function test_customer_details_guard_typed_value_wins_over_customer_record(): void {
		// Arrange.
		$this->sign_in_with_token( $this->restricted );
		$body                     = $this->sale_body( $this->customers['a'] );
		$body['billing']['phone'] = '+61 499 000 000';

		// Act.
		list( $status, $response ) = $this->serve( $this->json_post( '/wcpos/v1/orders', $body ) );

		// Assert.
		$this->assertSame( 201, $status, (string) wp_json_encode( $response ) );
		$order = $this->stored( (int) $response['id'] );
		$this->assertSame( '+61 499 000 000', $order->get_billing_phone() );
		$this->assertSame( 'walk633@example.test', $order->get_billing_email() );
		$this->assertSame( '633 Withheld St', $order->get_billing_address_1() );
		$this->assertSame( 'Withheld633 Pty', $order->get_billing_company() );
		$this->assertSame( '+61 400 633 634', $order->get_shipping_phone() );
	}

	/** Moving an order from customer A to customer B refills from B. */
	public function test_customer_details_guard_customer_change_refills_from_new_customer(): void {
		// Arrange.
		$order = $this->order_for( self::FILL_CUSTOMER_A, $this->customers['a'] );
		$this->sign_in_with_token( $this->restricted );

		// Act.
		list( $status, $body ) = $this->serve( $this->json_put( '/wcpos/v1/orders/' . $order->get_id(), $this->sale_body( $this->customers['b'] ) ) );

		// Assert.
		$this->assertSame( 200, $status, (string) wp_json_encode( $body ) );
		$stored = $this->stored( $order->get_id() );
		$this->assertSame( $this->customers['b'], $stored->get_customer_id() );
		$this->assertSame( 'other633@example.test', $stored->get_billing_email() );
		$this->assertSame( '9 Other Rd', $stored->get_billing_address_1() );
		$this->assert_filled_from( self::FILL_CUSTOMER_B, $stored );
	}

	/** Moving an order to a guest clears the previous customer's withheld keys and keeps what was posted. */
	public function test_customer_details_guard_change_to_guest_clears_withheld_keys(): void {
		// Arrange.
		$order = $this->order_for( self::FILL_CUSTOMER_A, $this->customers['a'] );
		$this->sign_in_with_token( $this->restricted );
		$body = array(
			'customer_id' => 0,
			'billing'     => array( 'first_name' => 'Guest' ),
		);

		// Act.
		list( $status, $response ) = $this->serve( $this->json_put( '/wcpos/v1/orders/' . $order->get_id(), $body ) );

		// Assert.
		$this->assertSame( 200, $status, (string) wp_json_encode( $response ) );
		$stored = $this->stored( $order->get_id() );
		$this->assertSame( 0, $stored->get_customer_id() );
		$this->assertSame( 'Guest', $stored->get_billing_first_name() );
		foreach ( self::FILLED as $type => $keys ) {
			foreach ( $keys as $key ) {
				$this->assertSame( '', $stored->{"get_{$type}_{$key}"}(), "{$type}.{$key}" );
			}
		}
	}

	/** A cashier who holds the permission gets today's behaviour: nothing is filled. */
	public function test_customer_details_guard_permitted_user_is_untouched(): void {
		// Arrange.
		$permitted = self::factory()->user->create( array( 'role' => 'cashier' ) );
		get_user_by( 'id', $permitted )->add_cap( self::CUSTOMER_DETAILS_CAP );
		$this->assertTrue( user_can( $permitted, self::CUSTOMER_DETAILS_CAP ) );
		$this->sign_in_with_token( $permitted );

		// Act.
		list( $status, $body ) = $this->serve( $this->json_post( '/wcpos/v1/orders', $this->sale_body( $this->customers['a'] ) ) );

		// Assert.
		$this->assertSame( 201, $status, (string) wp_json_encode( $body ) );
		$this->assert_not_filled( $this->stored( (int) $body['id'] ) );
	}

	/** A cookie wc/v3 create is not a WCPOS lane, so nothing is filled. */
	public function test_customer_details_guard_wc_v3_cookie_is_untouched(): void {
		// Arrange.
		$this->sign_in_with_cookie( $this->restricted );
		$request = new WP_REST_Request( 'POST', '/wc/v3/orders' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( (string) wp_json_encode( $this->sale_body( $this->customers['a'] ) ) );

		// Act.
		list( $status, $body ) = $this->serve( $request );

		// Assert.
		$this->assertSame( 201, $status, (string) wp_json_encode( $body ) );
		$this->assert_not_filled( $this->stored( (int) $body['id'] ) );
	}

	/** An update that keeps the customer leaves an address an admin changed. */
	public function test_customer_details_guard_update_without_customer_change_does_not_refill(): void {
		// Arrange.
		$order = $this->order_for( self::FILL_CUSTOMER_A, $this->customers['a'] );
		$order->set_billing_address_1( '1 Admin Changed Ave' );
		$order->save();
		$this->sign_in_with_token( $this->restricted );

		// Act.
		list( $status, $body ) = $this->serve( $this->json_put( '/wcpos/v1/orders/' . $order->get_id(), array( 'customer_note' => 'Leave at door' ) ) );

		// Assert.
		$this->assertSame( 200, $status, (string) wp_json_encode( $body ) );
		$stored = $this->stored( $order->get_id() );
		$this->assertSame( 'Leave at door', $stored->get_customer_note() );
		$this->assertSame( '1 Admin Changed Ave', $stored->get_billing_address_1() );
	}

	/** With tax based on billing, the filled order is taxed at the customer's location. */
	public function test_customer_details_guard_fill_feeds_totals_tax_location(): void {
		// Arrange.
		update_option( 'woocommerce_calc_taxes', 'yes' );
		update_option( 'woocommerce_tax_based_on', 'billing' );
		WC_Tax::_insert_tax_rate(
			array(
				'tax_rate_country'  => 'AU',
				'tax_rate_state'    => 'NSW',
				'tax_rate'          => '10.0000',
				'tax_rate_name'     => 'GST',
				'tax_rate_priority' => '1',
				'tax_rate_compound' => '0',
				'tax_rate_shipping' => '1',
				'tax_rate_order'    => '1',
				'tax_rate_class'    => '',
			)
		);
		$product                = ProductHelper::create_simple_product( array( 'regular_price' => 10 ) );
		$body                   = $this->sale_body( $this->customers['a'] );
		$body['line_items']     = array(
			array(
				'product_id' => $product->get_id(),
				'quantity'   => 1,
			),
		);
		// A till sale carries its tax basis; Orders::get_tax_location() reads it before the option.
		$body['meta_data'] = array(
			array(
				'key'   => '_woocommerce_pos_tax_based_on',
				'value' => 'billing',
			),
		);
		$this->sign_in_with_token( $this->restricted );

		// Act.
		list( $status, $response ) = $this->serve( $this->json_post( '/wcpos/v1/orders', $body ) );

		// Assert.
		$this->assertSame( 201, $status, (string) wp_json_encode( $response ) );
		$stored   = $this->stored( (int) $response['id'] );
		$location = new ReflectionMethod( WC_Order::class, 'get_tax_location' );
		$location->setAccessible( true );
		$this->assertSame(
			array(
				'country'  => 'AU',
				'state'    => 'NSW',
				'postcode' => '2000',
				'city'     => 'Sydney',
			),
			array_intersect_key( $location->invoke( $stored ), array_flip( array( 'country', 'state', 'postcode', 'city' ) ) )
		);
		$this->assertSame( 1.0, (float) $stored->get_total_tax() );
		$this->assertSame( '633 Withheld St', $stored->get_billing_address_1() );
	}

	/** A cashier denied the customer-details permission on the user alone: a role edit would leak into later classes. */
	private function details_restricted_cashier(): int {
		$cashier = self::factory()->user->create_and_get( array( 'role' => 'cashier' ) );
		$cashier->add_cap( self::CUSTOMER_DETAILS_CAP, false );
		$user_id = $cashier->ID;
		$this->assertFalse( user_can( $user_id, self::CUSTOMER_DETAILS_CAP ) );
		$this->assertTrue( user_can( $user_id, 'access_woocommerce_pos' ) );
		return $user_id;
	}

	/**
	 * A customer record from a fixture.
	 *
	 * @param array $fixture FILL_CUSTOMER_A or FILL_CUSTOMER_B.
	 */
	private function fill_customer( array $fixture ): int {
		$customer = new WC_Customer();
		$customer->set_username( $fixture['username'] );
		$customer->set_password( wp_generate_password() );
		$customer->set_email( $fixture['email'] );
		foreach ( array( 'billing', 'shipping' ) as $type ) {
			foreach ( $fixture[ $type ] as $key => $value ) {
				$customer->{"set_{$type}_{$key}"}( $value );
			}
		}
		return $customer->save();
	}

	/**
	 * What the till sends for a named customer: names and location only.
	 *
	 * @param int $customer_id Customer.
	 */
	private function sale_body( int $customer_id ): array {
		$fixture = $this->customers['a'] === $customer_id ? self::FILL_CUSTOMER_A : self::FILL_CUSTOMER_B;
		$visible = array_flip( array( 'first_name', 'last_name', 'country', 'state', 'postcode', 'city' ) );
		return array(
			'customer_id' => $customer_id,
			'billing'     => array_intersect_key( $fixture['billing'], $visible ),
			'shipping'    => array_intersect_key( $fixture['shipping'], $visible ),
		);
	}

	/**
	 * A pending order already holding a customer's full address.
	 *
	 * @param array $fixture     Customer fixture.
	 * @param int   $customer_id Customer.
	 */
	private function order_for( array $fixture, int $customer_id ): WC_Order {
		$order = wc_create_order( array( 'customer_id' => $customer_id ) );
		$order->set_address( $fixture['billing'], 'billing' );
		$order->set_address( $fixture['shipping'], 'shipping' );
		$order->save();
		return wc_get_order( $order->get_id() );
	}

	/**
	 * A WCPOS PUT request with a JSON body.
	 *
	 * @param string $path Route.
	 * @param array  $body Body.
	 */
	private function json_put( string $path, array $body ): WP_REST_Request {
		$request = $this->json_post( $path, $body );
		$request->set_method( 'PUT' );
		return $request;
	}

	/**
	 * The stored order, read fresh.
	 *
	 * @param int $order_id Order.
	 */
	private function stored( int $order_id ): WC_Order {
		wp_cache_flush();
		$order = wc_get_order( $order_id );
		$this->assertInstanceOf( WC_Order::class, $order );
		return $order;
	}

	/**
	 * Assert no withheld key came from the customer record. billing.email is left out: WooCommerce
	 * itself copies the account email into an empty billing email on save (WC_Order::maybe_set_user_billing_email).
	 *
	 * @param WC_Order $order The stored order.
	 */
	private function assert_not_filled( WC_Order $order ): void {
		foreach ( self::FILLED as $type => $keys ) {
			foreach ( array_diff( $keys, 'billing' === $type ? array( 'email' ) : array() ) as $key ) {
				$this->assertSame( '', $order->{"get_{$type}_{$key}"}(), "{$type}.{$key}" );
			}
		}
	}

	/**
	 * Every withheld key on the order equals the customer fixture's.
	 *
	 * @param array    $fixture Customer fixture.
	 * @param WC_Order $order   Stored order.
	 */
	private function assert_filled_from( array $fixture, WC_Order $order ): void {
		foreach ( self::FILLED as $type => $keys ) {
			foreach ( $keys as $key ) {
				$this->assertSame( $fixture[ $type ][ $key ], $order->{"get_{$type}_{$key}"}(), "{$type}.{$key}" );
			}
		}
		$this->assertSame( $fixture['billing']['first_name'], $order->get_billing_first_name() );
		$this->assertSame( $fixture['billing']['postcode'], $order->get_billing_postcode() );
	}
}
