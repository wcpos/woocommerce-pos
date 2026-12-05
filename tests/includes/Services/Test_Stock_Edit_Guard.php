<?php
/**
 * The stock permission on wcpos/v1 and on wc/v3 under a WCPOS token, and on the order lane (roadmap#626).
 *
 * The v2 push cases live in tests/includes/Sync/Test_Rest_Dispatch_Stock_Delta.php.
 *
 * @package WCPOS\WooCommercePOS\Tests\Services
 */

namespace WCPOS\WooCommercePOS\Tests\Services;

use Automattic\WooCommerce\RestApi\UnitTests\Helpers\ProductHelper;
use WC_Product;
use WCPOS\WooCommercePOS\Services\Auth;
use WCPOS\WooCommercePOS\Services\Stock_Edit_Guard;
use WCPOS\WooCommercePOS\Tests\API\WCPOS_REST_Unit_Test_Case;
use WP_REST_Request;
use WP_REST_Response;

/** A POS user without edit_woocommerce_pos_stock cannot change stock; a sale and WP Admin still can. */
class Test_Stock_Edit_Guard extends WCPOS_REST_Unit_Test_Case {
	/** @var string Original site stock setting. */
	private $previous_manage_stock;

	/** Manage stock site-wide and withhold the stock permission from the administrator. */
	public function setUp(): void {
		parent::setUp();
		$this->previous_manage_stock = get_option( 'woocommerce_manage_stock', 'no' );
		update_option( 'woocommerce_manage_stock', 'yes' );
		$this->deny_stock_permission();
	}

	/** Restore the site stock setting. */
	public function tearDown(): void {
		update_option( 'woocommerce_manage_stock', $this->previous_manage_stock );
		unset( $_SERVER['HTTP_AUTHORIZATION'] );
		parent::tearDown();
	}

	/** @return array<string, array{string}> */
	public function provide_kinds(): array {
		return array(
			'product'   => array( 'product' ),
			'variation' => array( 'variation' ),
		);
	}

	/** @return array<string, array{string, string}> */
	public function provide_kinds_and_lanes(): array {
		return array(
			'product on wcpos/v1'   => array( 'product', '/wcpos/v1' ),
			'variation on wcpos/v1' => array( 'variation', '/wcpos/v1' ),
			'product on wc/v3'      => array( 'product', '/wc/v3' ),
			'variation on wc/v3'    => array( 'variation', '/wc/v3' ),
		);
	}

	/**
	 * @dataProvider provide_kinds_and_lanes
	 *
	 * @param string $kind Product or variation.
	 * @param string $prefix Namespace prefix.
	 */
	public function test_stock_permission_put_changing_quantity_is_refused( string $kind, string $prefix ): void {
		// Arrange.
		$product = $this->stocked( $kind );

		// Act.
		$response = $this->put( $this->route( $prefix, $product ), array( 'stock_quantity' => 12 ) );

		// Assert.
		$this->assert_refused( $response );
		$this->assertSame( 10, $this->stock( $product ) );
	}

	/**
	 * @dataProvider provide_kinds_and_lanes
	 *
	 * @param string $kind Product or variation.
	 * @param string $prefix Namespace prefix.
	 */
	public function test_stock_permission_put_with_inventory_delta_is_refused( string $kind, string $prefix ): void {
		// Arrange.
		$product = $this->stocked( $kind );

		// Act.
		$response = $this->put( $this->route( $prefix, $product ), array( 'inventory_delta' => 3 ) );

		// Assert.
		$this->assert_refused( $response );
		$this->assertSame( 10, $this->stock( $product ) );
	}

	/**
	 * @dataProvider provide_kinds_and_lanes
	 *
	 * @param string $kind Product or variation.
	 * @param string $prefix Namespace prefix.
	 */
	public function test_stock_permission_holder_may_change_quantity( string $kind, string $prefix ): void {
		// Arrange.
		$product = $this->stocked( $kind );
		wp_get_current_user()->add_cap( Stock_Edit_Guard::CAPABILITY );

		// Act.
		$response = $this->put( $this->route( $prefix, $product ), array( 'stock_quantity' => 12 ) );

		// Assert.
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$this->assertSame( 12, $this->stock( $product ) );
	}

	/**
	 * @dataProvider provide_kinds_and_lanes
	 *
	 * @param string $kind Product or variation.
	 * @param string $prefix Namespace prefix.
	 */
	public function test_stock_permission_put_changing_manage_stock_is_refused( string $kind, string $prefix ): void {
		// Arrange.
		$product = $this->stocked( $kind );

		// Act.
		$response = $this->put( $this->route( $prefix, $product ), array( 'manage_stock' => false ) );

		// Assert.
		$this->assert_refused( $response );
		$this->assertTrue( wc_get_product( $product->get_id() )->get_manage_stock( 'edit' ) );
		$this->assertSame( 10, $this->stock( $product ) );
	}

	/**
	 * The till sends a bearer token, and WooCommerce's variation batch drops the route.
	 * @dataProvider provide_kinds_and_lanes
	 *
	 * @param string $kind Product or variation.
	 * @param string $prefix Namespace prefix.
	 */
	public function test_stock_permission_batch_update_refuses_the_stock_item( string $kind, string $prefix ): void {
		// Arrange.
		$product = $this->stocked( $kind );
		$request = $this->wp_rest_post_request( $this->route( $prefix, $product, false ) . '/batch' );
		$request->set_body_params( array( 'update' => array( array( 'id' => $product->get_id(), 'stock_quantity' => 12 ) ) ) );

		// Act.
		$response = $this->dispatch_with_token( $request );

		// Assert.
		$item = $response->get_data()['update'][0];
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( $product->get_id(), $item['id'] );
		$this->assertSame( 'wcpos_cannot_edit_stock', $item['error']['code'] );
		$this->assertSame( array( 'status' => 403 ), $item['error']['data'] );
		$this->assertSame( 10, $this->stock( $product ) );
	}

	/**
	 * @dataProvider provide_kinds_and_lanes
	 *
	 * @param string $kind Product or variation.
	 * @param string $prefix Namespace prefix.
	 */
	public function test_stock_permission_unmanaged_stock_status_change_is_refused( string $kind, string $prefix ): void {
		// Arrange.
		$product = $this->stocked( $kind, array( 'manage_stock' => false, 'stock_status' => 'instock' ) );

		// Act.
		$response = $this->put( $this->route( $prefix, $product ), array( 'stock_status' => 'outofstock' ) );

		// Assert.
		$this->assert_refused( $response );
		$this->assertSame( 'instock', wc_get_product( $product->get_id() )->get_stock_status( 'edit' ) );
	}

	/**
	 * @dataProvider provide_kinds_and_lanes
	 *
	 * @param string $kind Product or variation.
	 * @param string $prefix Namespace prefix.
	 */
	public function test_stock_permission_create_with_quantity_is_refused( string $kind, string $prefix ): void {
		// Arrange.
		$route  = $this->create_route( $kind, $prefix );
		$before = $this->record_ids();

		// Act.
		$response = $this->post( $route, $this->create_body( $kind, array( 'manage_stock' => true, 'stock_quantity' => 12 ) ) );

		// Assert.
		$this->assert_refused( $response );
		$this->assertSame( $before, $this->record_ids() );
	}

	/**
	 * @dataProvider provide_kinds_and_lanes
	 *
	 * @param string $kind Product or variation.
	 * @param string $prefix Namespace prefix.
	 */
	public function test_stock_permission_create_with_inventory_delta_is_refused( string $kind, string $prefix ): void {
		// Arrange.
		$route  = $this->create_route( $kind, $prefix );
		$before = $this->record_ids();

		// Act.
		$response = $this->post( $route, $this->create_body( $kind, array( 'manage_stock' => true, 'inventory_delta' => 12 ) ) );

		// Assert.
		$this->assert_refused( $response );
		$this->assertSame( $before, $this->record_ids() );
	}

	/**
	 * @dataProvider provide_kinds_and_lanes
	 *
	 * @param string $kind Product or variation.
	 * @param string $prefix Namespace prefix.
	 */
	public function test_stock_permission_create_without_quantity_is_allowed( string $kind, string $prefix ): void {
		// Arrange.
		$route = $this->create_route( $kind, $prefix );

		// Act.
		$response = $this->post( $route, $this->create_body( $kind, array() ) );

		// Assert.
		$this->assertSame( 201, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
	}

	/**
	 * @dataProvider provide_kinds
	 *
	 * @param string $kind Product or variation.
	 */
	public function test_stock_permission_wc_v3_put_under_pos_token_is_refused( string $kind ): void {
		$product = $this->stocked( $kind );
		$request = new WP_REST_Request( 'PUT', $this->route( '/wc/v3', $product ) );
		$request->set_body_params( array( 'stock_quantity' => 12 ) );

		$response = $this->dispatch_with_token( $request );

		$this->assert_refused( $response );
		$this->assertSame( 10, $this->stock( $product ) );
	}

	/**
	 * WP Admin writes through wc/v3 with a cookie, never a WCPOS token: never guarded.
	 *
	 * @dataProvider provide_kinds
	 *
	 * @param string $kind Product or variation.
	 */
	public function test_stock_permission_admin_cookie_request_on_wc_v3_is_allowed( string $kind ): void {
		// Arrange.
		$product = $this->stocked( $kind );
		$request = new WP_REST_Request( 'PUT', $this->route( '/wc/v3', $product ) );
		$request->set_body_params( array( 'stock_quantity' => 12 ) );

		// Act.
		$response = $this->server->dispatch( $request );

		// Assert.
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$this->assertSame( 12, $this->stock( $product ) );
	}

	/**
	 * A sale's own stock reduction goes through neither seam.
	 *
	 * @dataProvider provide_kinds_and_lanes
	 *
	 * @param string $kind Product or variation.
	 * @param string $prefix Namespace prefix.
	 */
	public function test_stock_permission_paid_order_by_cashier_still_reduces_stock( string $kind, string $prefix ): void {
		// Arrange.
		$product = $this->stocked( $kind );
		$line    = $product->get_parent_id()
			? array( 'product_id' => $product->get_parent_id(), 'variation_id' => $product->get_id(), 'quantity' => 2 )
			: array( 'product_id' => $product->get_id(), 'quantity' => 2 );
		wp_set_current_user( $this->factory->user->create( array( 'role' => 'cashier' ) ) );
		$this->deny_stock_permission();

		// Act.
		$response = $this->post(
			$prefix . '/orders',
			array(
				'set_paid'       => true,
				'payment_method' => 'pos_cash',
				'line_items'     => array( $line ),
			)
		);

		// Assert.
		$this->assertSame( 201, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$this->assertSame( 8, $this->stock( $product ) );
	}

	/** Deny the permission on the current user, even where a role grants it. */
	private function deny_stock_permission(): void {
		wp_get_current_user()->add_cap( Stock_Edit_Guard::CAPABILITY, false );
	}

	/**
	 * A product or variation with stock, managed with 10 unless $props says otherwise.
	 *
	 * @param string $kind  Product or variation.
	 * @param array  $props Stock props to set instead.
	 */
	private function stocked( string $kind, array $props = array( 'manage_stock' => true, 'stock_quantity' => 10 ) ): WC_Product {
		$product = 'variation' === $kind
			? wc_get_product( ProductHelper::create_variation_product()->get_children()[0] )
			: ProductHelper::create_simple_product( array( 'regular_price' => 10 ) );
		$product->set_props( $props );
		$product->save();

		return wc_get_product( $product->get_id() );
	}

	/**
	 * The item route, or with $item false the collection route, under $prefix.
	 *
	 * @param string     $prefix  Namespace prefix.
	 * @param WC_Product $product Product or variation.
	 * @param bool       $item    Whether to address the item.
	 */
	private function route( string $prefix, WC_Product $product, bool $item = true ): string {
		$base = $product->get_parent_id() ? $prefix . '/products/' . $product->get_parent_id() . '/variations' : $prefix . '/products';

		return $item ? $base . '/' . $product->get_id() : $base;
	}

	/**
	 * The create route for $kind under $prefix.
	 *
	 * @param string $kind Product or variation.
	 * @param string $prefix Namespace prefix.
	 */
	private function create_route( string $kind, string $prefix ): string {
		return 'variation' === $kind ? $prefix . '/products/' . ProductHelper::create_variation_product()->get_id() . '/variations' : $prefix . '/products';
	}

	/**
	 * A create body for $kind with $stock merged in.
	 *
	 * @param string $kind  Product or variation.
	 * @param array  $stock Stock fields.
	 */
	private function create_body( string $kind, array $stock ): array {
		$body = 'variation' === $kind ? array( 'regular_price' => '10' ) : array( 'name' => 'Stock guard', 'type' => 'simple', 'regular_price' => '10' );

		return array_merge( $body, $stock );
	}

	/**
	 * Every product and variation ID, to show a refused create saved nothing.
	 *
	 * @return int[]
	 */
	private function record_ids(): array {
		return get_posts( array( 'post_type' => array( 'product', 'product_variation' ), 'post_status' => 'any', 'numberposts' => -1, 'fields' => 'ids', 'orderby' => 'ID', 'order' => 'ASC' ) );
	}

	/**
	 * Dispatch with the current user's WCPOS bearer token.
	 *
	 * @param WP_REST_Request $request Request to dispatch.
	 */
	private function dispatch_with_token( WP_REST_Request $request ): WP_REST_Response {
		$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . Auth::instance()->generate_access_token( wp_get_current_user() );
		global $current_user;
		$current_user = null;

		$response = $this->server->dispatch( $request );
		unset( $_SERVER['HTTP_AUTHORIZATION'] );

		return $response;
	}

	/**
	 * Dispatch a WCPOS PUT with the current user's WCPOS bearer token.
	 *
	 * @param string $route Route.
	 * @param array  $body  Body params.
	 */
	private function put( string $route, array $body ): WP_REST_Response {
		$request = $this->wp_rest_post_request( $route );
		$request->set_method( 'PUT' );
		$request->set_body_params( $body );

		return $this->dispatch_with_token( $request );
	}

	/**
	 * Dispatch a WCPOS POST with the current user's WCPOS bearer token.
	 *
	 * @param string $route Route.
	 * @param array  $body  Body params.
	 */
	private function post( string $route, array $body ): WP_REST_Response {
		$request = $this->wp_rest_post_request( $route );
		$request->set_body_params( $body );

		return $this->dispatch_with_token( $request );
	}

	/**
	 * Assert the stock refusal.
	 *
	 * @param WP_REST_Response $response Response.
	 */
	private function assert_refused( WP_REST_Response $response ): void {
		$this->assertSame( 403, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$this->assertSame( 'wcpos_cannot_edit_stock', $response->get_data()['code'] );
	}

	/**
	 * The stored quantity, read fresh.
	 *
	 * @param WC_Product $product Product or variation.
	 *
	 * @return int|float|null
	 */
	private function stock( WC_Product $product ) {
		wp_cache_flush();

		return wc_get_product( $product->get_id() )->get_stock_quantity();
	}
}
