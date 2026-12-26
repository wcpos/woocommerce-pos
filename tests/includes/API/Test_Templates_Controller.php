<?php
/**
 * Tests for the WCPOS Templates API Controller.
 *
 * Tests the templates REST API endpoints including:
 * - Route registration
 * - Permission checks
 * - Template listing (virtual and database)
 * - Single template retrieval
 * - Active template retrieval
 * - Search/category/modified_after filters
 * - PATCH updates
 * - Batch updates
 * - Copy
 * - Install from gallery
 * - Preview
 * - Gallery listing
 *
 * @package WCPOS\WooCommercePOS\Tests\API
 */

namespace WCPOS\WooCommercePOS\Tests\API;

use Automattic\WooCommerce\RestApi\UnitTests\Helpers\OrderHelper;
use WCPOS\WooCommercePOS\API\V1\Templates_Controller;
use WCPOS\WooCommercePOS\Templates;

/**
 * Test_Templates_Controller class.
 *
 * @internal
 *
 * @coversNothing
 */
class Test_Templates_Controller extends WCPOS_REST_Unit_Test_Case {
	/**
	 * Diagnostic preview HTML preserves rasterized barcode images.
	 */
	public function test_preview_html_keeps_barcode_images(): void {
		// Arrange.
		$post_id = $this->create_template( 'Barcode preview' );
		wp_update_post(
			array(
				'ID'           => $post_id,
				'post_content' => '<div><barcode type="code128" height="40">{{order.number}}</barcode></div>',
			)
		);

		// Act.
		$request  = $this->wp_rest_get_request( '/wcpos/v2/templates/' . $post_id . '/preview' );
		$response = $this->server->dispatch( $request );
		$data     = $response->get_data();

		// Assert.
		$this->assertSame( 200, $response->get_status() );
		$this->assertStringContainsString( '<img', $data['preview_html'] );
		$this->assertStringContainsString( 'data:image/png', $data['preview_html'] );
	}

	/** Both API lanes preview reports without selecting an order. */
	public function test_report_previews_render_grouped_thermal_and_partial_documents(): void {
		// wcpos/v2 inherits the v1 controller; the current lane is the one the till uses.
		foreach ( array( 'report-default', 'thermal-report-80mm', 'plugin-core' ) as $key ) {
			$request = $this->wp_rest_get_request( '/wcpos/v2/templates/' . $key . '/preview' );
			$request->set_param( 'type', 'report' );
			$request->set_param( 'order_id', 999999 );
			$response = $this->server->dispatch( $request );
			$this->assertSame( 200, $response->get_status() );
			$data = $response->get_data();
			$html = 'thermal-report-80mm' === $key
				? ( new \Mustache\Engine() )->render( $data['template_content'], $data['receipt_data'] )
				: $data['preview_html'];
			$this->assertStringContainsString( 'Sales report', $html );
			$this->assertStringContainsString( 'Card payments', $html );
			$request->set_param( 'report', 'cash-movements' );
			$partial_response = $this->server->dispatch( $request );
			$this->assertSame( 200, $partial_response->get_status() );
			$partial = $partial_response->get_data();
			$html = 'thermal-report-80mm' === $key
				? ( new \Mustache\Engine() )->render( $partial['template_content'], $partial['receipt_data'] )
				: $partial['preview_html'];
			$this->assertStringContainsString( 'Offline movements are not included.', $html );
		}
	}

	/**
	 * The Templates controller instance.
	 *
	 * @var Templates_Controller
	 */
	protected $endpoint;

	/**
	 * Set up test fixtures.
	 */
	public function setUp(): void {
		parent::setUp();
		$this->endpoint = new Templates_Controller();
	}

	/**
	 * Tear down test fixtures.
	 */
	public function tearDown(): void {
		parent::tearDown();
		delete_option( 'wcpos_template_order_receipt' );
		delete_option( 'wcpos_template_order_report' );
		delete_option( 'wcpos_template_order_display' );
		delete_option( 'wcpos_disabled_virtual_templates_receipt' );
		delete_option( 'wcpos_disabled_virtual_templates_report' );
		delete_option( 'wcpos_active_template_display' );
		delete_option( 'wcpos_active_template_receipt' );
		delete_option( 'wcpos_disabled_virtual_templates_display' );
		remove_role( 'pos_cashier_test' );
	}

	/**
	 * Create a template post for testing.
	 *
	 * @param string $title  Template title.
	 * @param string $type   Template type slug.
	 * @param string $status Post status.
	 *
	 * @return int Post ID.
	 */
	private function create_template( string $title, string $type = 'receipt', string $status = 'publish' ): int {
		$post_id = $this->factory->post->create(
			array(
				'post_type'   => 'wcpos_template',
				'post_status' => $status,
				'post_title'  => $title,
			)
		);
		wp_set_object_terms( $post_id, $type, 'wcpos_template_type' );

		// Set required meta so get_template works.
		update_post_meta( $post_id, '_template_engine', 'logicless' );
		update_post_meta( $post_id, '_template_output_type', 'html' );
		update_post_meta( $post_id, '_template_language', 'html' );
		update_post_meta( $post_id, '_template_tax_display', 'default' );

		return $post_id;
	}

	/**
	 * Test namespace property.
	 */
	public function test_namespace_property(): void {
		$namespace = $this->get_reflected_property_value( 'namespace' );

		$this->assertEquals( 'wcpos/v1', $namespace );
	}

	/**
	 * Test rest_base property.
	 */
	public function test_rest_base(): void {
		$rest_base = $this->get_reflected_property_value( 'rest_base' );

		$this->assertEquals( 'templates', $rest_base );
	}

	/**
	 * Test route registration.
	 */
	public function test_register_routes(): void {
		$routes = $this->server->get_routes();

		$this->assertArrayHasKey( '/wcpos/v1/templates', $routes );
		$this->assertArrayHasKey( '/wcpos/v1/templates/(?P<id>[\w-]+)', $routes );
		$this->assertArrayHasKey( '/wcpos/v1/templates/active', $routes );
		$this->assertArrayHasKey( '/wcpos/v2/templates/gallery', $routes );
		$this->assertArrayHasKey( '/wcpos/v1/templates/batch', $routes );
		$this->assertArrayHasKey( '/wcpos/v1/templates/install', $routes );
		$this->assertArrayHasKey( '/wcpos/v1/templates/(?P<id>[\d]+)', $routes );
		$this->assertArrayHasKey( '/wcpos/v1/templates/(?P<id>[\d]+)/copy', $routes );
		$this->assertArrayHasKey( '/wcpos/v1/templates/(?P<id>[\w-]+)/preview', $routes );
	}

	/**
	 * Test get_items requires authentication.
	 */
	public function test_get_items_requires_authentication(): void {
		wp_set_current_user( 0 );

		$request  = $this->wp_rest_get_request( '/wcpos/v1/templates' );
		$response = $this->server->dispatch( $request );

		// Baseline gate returns 401 for unauthenticated users.
		$this->assertEquals( 401, $response->get_status() );
	}

	/**
	 * Test get_items requires manage_woocommerce_pos capability.
	 */
	public function test_get_items_requires_capability(): void {
		// Create a user without manage_woocommerce_pos capability.
		$subscriber = $this->factory->user->create(
			array(
				'role' => 'subscriber',
			)
		);
		wp_set_current_user( $subscriber );

		$request  = $this->wp_rest_get_request( '/wcpos/v1/templates' );
		$response = $this->server->dispatch( $request );

		$this->assertEquals( 403, $response->get_status() );

		wp_delete_user( $subscriber );
	}

	/**
	 * Test get_items returns templates for authorized user.
	 */
	public function test_get_items_returns_templates(): void {
		$request  = $this->wp_rest_get_request( '/wcpos/v1/templates' );
		$response = $this->server->dispatch( $request );

		$this->assertEquals( 200, $response->get_status() );

		$data = $response->get_data();
		$this->assertIsArray( $data );
		if ( ! empty( $data ) ) {
			$this->assertArrayHasKey( 'engine', $data[0] );
			$this->assertArrayHasKey( 'output_type', $data[0] );
		}

		// Check headers.
		$headers = $response->get_headers();
		$this->assertArrayHasKey( 'X-WP-Total', $headers );
		$this->assertArrayHasKey( 'X-WP-TotalPages', $headers );
	}

	/**
	 * Test get_items keeps draft database templates in the admin list as inactive.
	 */
	public function test_get_items_includes_draft_database_templates_as_inactive(): void {
		$published_id = $this->create_template( 'Published Template', 'receipt', 'publish' );
		$draft_id     = $this->create_template( 'Draft Template', 'receipt', 'draft' );

		$request  = $this->wp_rest_get_request( '/wcpos/v1/templates' );
		$response = $this->server->dispatch( $request );

		$this->assertEquals( 200, $response->get_status() );

		$data = $response->get_data();
		$templates_by_id = array();
		foreach ( $data as $template ) {
			$templates_by_id[ (string) $template['id'] ] = $template;
		}

		$this->assertArrayHasKey( (string) $published_id, $templates_by_id );
		$this->assertArrayHasKey( (string) $draft_id, $templates_by_id );
		$this->assertSame( 'publish', $templates_by_id[ (string) $published_id ]['status'] );
		$this->assertSame( 'draft', $templates_by_id[ (string) $draft_id ]['status'] );
		$this->assertFalse( $templates_by_id[ (string) $draft_id ]['is_active'] );

		wp_delete_post( $published_id, true );
		wp_delete_post( $draft_id, true );
	}

	/**
	 * Test access-only users do not receive inactive templates in the default list.
	 */
	public function test_get_items_excludes_inactive_templates_for_access_only_users(): void {
		$published_id = $this->create_template( 'Published Template', 'receipt', 'publish' );
		$draft_id     = $this->create_template( 'Draft Template', 'receipt', 'draft' );
		$user_id      = $this->factory->user->create(
			array(
				'role' => 'subscriber',
			)
		);
		$user         = get_user_by( 'id', $user_id );

		$user->add_cap( 'access_woocommerce_pos' );
		\WCPOS\WooCommercePOS\Templates::set_virtual_template_disabled( 'plugin-core', true );
		wp_set_current_user( $user_id );

		$request  = $this->wp_rest_get_request( '/wcpos/v1/templates' );
		$response = $this->server->dispatch( $request );

		$this->assertEquals( 200, $response->get_status() );

		$ids = array_map( 'strval', array_column( $response->get_data(), 'id' ) );

		$this->assertContains( (string) $published_id, $ids );
		$this->assertNotContains( (string) $draft_id, $ids );
		$this->assertNotContains( 'plugin-core', $ids );

		wp_delete_post( $published_id, true );
		wp_delete_post( $draft_id, true );
		wp_delete_user( $user_id );
	}

	/**
	 * Test get_items respects per_page when virtual templates are included.
	 */
	public function test_get_items_respects_per_page_with_virtual_templates(): void {
		$virtual_templates = \WCPOS\WooCommercePOS\Templates::detect_filesystem_templates( 'receipt' );
		if ( empty( $virtual_templates ) ) {
			$this->markTestSkipped( 'No virtual templates available.' );
		}

		$post_id = $this->create_template( 'Per Page Contract Template' );

		$request = $this->wp_rest_get_request( '/wcpos/v1/templates' );
		$request->set_param( 'per_page', 1 );
		$request->set_param( 'page', 1 );
		$response = $this->server->dispatch( $request );

		$this->assertEquals( 200, $response->get_status() );
		$this->assertCount( 1, $response->get_data() );

		wp_delete_post( $post_id, true );
	}

	/**
	 * Test virtual template metadata defaults.
	 */
	public function test_virtual_template_includes_engine_and_output_type(): void {
		$template = \WCPOS\WooCommercePOS\Templates::get_virtual_template( 'plugin-core', 'receipt' );
		if ( ! $template ) {
			$this->markTestSkipped( 'No core virtual receipt template found.' );
		}

		$this->assertEquals( 'legacy-php', $template['engine'] );
		$this->assertEquals( 'html', $template['output_type'] );
	}

	/**
	 * Test get_items can filter by type.
	 */
	public function test_get_items_filter_by_type(): void {
		$request = $this->wp_rest_get_request( '/wcpos/v1/templates' );
		$request->set_param( 'type', 'receipt' );
		$response = $this->server->dispatch( $request );

		$this->assertEquals( 200, $response->get_status() );
	}

	/**
	 * Test display templates are isolated from receipt listings.
	 */
	public function test_get_items_filters_display_templates_by_type(): void {
		$post_id = $this->create_template( 'Customer Display', 'display' );

		$display_request = $this->wp_rest_get_request( '/wcpos/v2/templates' );
		$display_request->set_param( 'type', 'display' );
		$display_response = $this->server->dispatch( $display_request );

		$receipt_request = $this->wp_rest_get_request( '/wcpos/v2/templates' );
		$receipt_request->set_param( 'type', 'receipt' );
		$receipt_response = $this->server->dispatch( $receipt_request );

		$this->assertContains( $post_id, array_column( $display_response->get_data(), 'id' ) );
		$this->assertNotContains( $post_id, array_column( $receipt_response->get_data(), 'id' ) );

		wp_delete_post( $post_id, true );
	}

	/**
	 * Test a display template can be retrieved by ID.
	 */
	public function test_get_item_returns_display_template(): void {
		$post_id = $this->create_template( 'Customer Display', 'display' );
		$request = $this->wp_rest_get_request( '/wcpos/v2/templates/' . $post_id );
		$request->set_param( 'type', 'display' );
		$response = $this->server->dispatch( $request );

		$this->assertEquals( 200, $response->get_status() );
		$this->assertEquals( 'display', $response->get_data()['type'] );

		wp_delete_post( $post_id, true );
	}

	/**
	 * Test get_items with invalid type filter returns error.
	 */
	public function test_get_items_with_invalid_type(): void {
		$request = $this->wp_rest_get_request( '/wcpos/v1/templates' );
		$request->set_param( 'type', 'invalid-type-xyz' );
		$response = $this->server->dispatch( $request );

		// Invalid type should return 400 (bad request).
		$this->assertEquals( 400, $response->get_status() );
	}

	/**
	 * Test get_items with per_page of 0.
	 */
	public function test_get_items_with_per_page_zero(): void {
		$request = $this->wp_rest_get_request( '/wcpos/v1/templates' );
		$request->set_param( 'per_page', 0 );
		$response = $this->server->dispatch( $request );

		// per_page=0 should be treated as invalid - either returns 400 or uses default.
		$this->assertContains( $response->get_status(), array( 200, 400 ) );
	}

	/**
	 * Test get_items with invalid context.
	 */
	public function test_get_items_with_invalid_context(): void {
		$request = $this->wp_rest_get_request( '/wcpos/v1/templates' );
		$request->set_param( 'context', 'invalid-context' );
		$response = $this->server->dispatch( $request );

		// Invalid context should fail validation.
		$this->assertEquals( 400, $response->get_status() );
	}

	/**
	 * Test get_item requires authentication.
	 */
	public function test_get_item_requires_authentication(): void {
		wp_set_current_user( 0 );

		$request  = $this->wp_rest_get_request( '/wcpos/v1/templates/default-receipt' );
		$response = $this->server->dispatch( $request );

		// Baseline gate returns 401 for unauthenticated users.
		$this->assertEquals( 401, $response->get_status() );
	}

	/**
	 * Test get_item rejects path traversal in the template type.
	 */
	public function test_get_item_with_path_traversal_type_returns_bad_request(): void {
		$request = $this->wp_rest_get_request( '/wcpos/v1/templates/plugin-core' );
		$request->set_param( 'type', '../../../../wp-config' );
		$request->set_param( 'context', 'edit' );
		$response = $this->server->dispatch( $request );

		$this->assertEquals( 400, $response->get_status() );
		$this->assertEquals( 'rest_invalid_param', $response->get_data()['code'] );
	}

	/**
	 * Test direct virtual template lookups reject unsupported types.
	 */
	public function test_get_virtual_template_path_with_unsupported_type_returns_null(): void {
		$path = Templates::get_virtual_template_path( Templates::TEMPLATE_PLUGIN_CORE, 'auth' );

		$this->assertNull( $path );
	}

	/**
	 * Test virtual template paths cannot escape through a symlink.
	 */
	public function test_get_virtual_template_path_with_symlink_outside_templates_returns_null(): void {
		// Every type now ships a core file, so the guard is exercised through the theme
		// override directory, which the resolver trusts by the same realpath rule.
		$theme_dir    = get_stylesheet_directory() . '/woocommerce-pos/';
		$symlink_path = $theme_dir . 'report.html';

		if ( ! wp_mkdir_p( $theme_dir ) || file_exists( $symlink_path ) || is_link( $symlink_path ) ) {
			$this->markTestSkipped( 'Unable to create an isolated symlink fixture.' );
		}

		$outside_path = tempnam( sys_get_temp_dir(), 'wcpos-template-' );
		if ( false === $outside_path ) {
			$this->markTestSkipped( 'Unable to create an external template fixture.' );
		}

		try {
			file_put_contents( $outside_path, '<?php return "outside";' );
			if ( ! symlink( $outside_path, $symlink_path ) ) {
				$this->markTestSkipped( 'Symlinks are not available in this test environment.' );
			}

			$path = Templates::get_virtual_template_path( Templates::TEMPLATE_THEME, 'report' );

			$this->assertNull( $path );
		} finally {
			if ( is_link( $symlink_path ) ) {
				unlink( $symlink_path );
			}
			if ( file_exists( $outside_path ) ) {
				unlink( $outside_path );
			}
		}
	}

	/**
	 * Test get_item returns 404 for non-existent template.
	 */
	public function test_get_item_returns_404_for_non_existent(): void {
		$request  = $this->wp_rest_get_request( '/wcpos/v1/templates/non-existent-template-id' );
		$response = $this->server->dispatch( $request );

		$this->assertEquals( 404, $response->get_status() );
	}

	/**
	 * Test get_active requires authentication.
	 */
	public function test_get_active_requires_authentication(): void {
		wp_set_current_user( 0 );

		$request  = $this->wp_rest_get_request( '/wcpos/v1/templates/active' );
		$response = $this->server->dispatch( $request );

		// Baseline gate returns 401 for unauthenticated users.
		$this->assertEquals( 401, $response->get_status() );
	}

	/**
	 * Test get_active returns active template.
	 */
	public function test_get_active_returns_template(): void {
		$request  = $this->wp_rest_get_request( '/wcpos/v1/templates/active' );
		$response = $this->server->dispatch( $request );

		// Either returns a template (200) or no active template (404).
		$this->assertContains( $response->get_status(), array( 200, 404 ) );

		if ( 200 === $response->get_status() ) {
			$data = $response->get_data();
			$this->assertArrayHasKey( 'id', $data );
			$this->assertTrue( $data['is_active'] );
		}
	}

	/**
	 * Test get_active can filter by type.
	 */
	public function test_get_active_filter_by_type(): void {
		$request = $this->wp_rest_get_request( '/wcpos/v1/templates/active' );
		$request->set_param( 'type', 'receipt' );
		$response = $this->server->dispatch( $request );

		// Either returns a template (200) or no active template (404).
		$this->assertContains( $response->get_status(), array( 200, 404 ) );
	}

	/**
	 * Test collection params include expected parameters.
	 */
	public function test_collection_params(): void {
		$params = $this->endpoint->get_collection_params();

		$this->assertArrayHasKey( 'page', $params );
		$this->assertArrayHasKey( 'per_page', $params );
		$this->assertArrayHasKey( 'type', $params );
		$this->assertArrayHasKey( 'context', $params );
		$this->assertArrayHasKey( 'search', $params );
		$this->assertArrayHasKey( 'category', $params );
		$this->assertArrayHasKey( 'modified_after', $params );
	}

	/**
	 * Test type parameter has correct enum values.
	 */
	public function test_type_enum_values(): void {
		$params = $this->endpoint->get_collection_params();

		$this->assertEquals( Templates::SUPPORTED_TYPES, $params['type']['enum'] );
	}

	/**
	 * Test context parameter has correct enum values.
	 */
	public function test_context_enum_values(): void {
		$params = $this->endpoint->get_collection_params();

		$this->assertEquals( array( 'view', 'edit' ), $params['context']['enum'] );
	}

	/**
	 * Test default type is receipt.
	 */
	public function test_default_type_is_receipt(): void {
		$params = $this->endpoint->get_collection_params();

		$this->assertEquals( 'receipt', $params['type']['default'] );
	}

	/**
	 * Test shop_manager can access templates.
	 */
	public function test_shop_manager_can_access_templates(): void {
		// shop_manager should have manage_woocommerce_pos through custom caps.
		$manager_id = $this->factory->user->create(
			array(
				'role' => 'shop_manager',
			)
		);
		$manager = get_user_by( 'id', $manager_id );
		$manager->add_cap( 'manage_woocommerce_pos' );
		wp_set_current_user( $manager_id );

		$request  = $this->wp_rest_get_request( '/wcpos/v1/templates' );
		$response = $this->server->dispatch( $request );

		$this->assertEquals( 200, $response->get_status() );

		wp_delete_user( $manager_id );
	}

	// ---- Cashier permission matrix tests ----

	/**
	 * Create a user with cashier-equivalent capabilities (access but not manage).
	 *
	 * Uses a temporary role so capability caching works reliably in tests.
	 *
	 * @return int User ID.
	 */
	private function create_cashier_user(): int {
		// Ensure a disposable 'pos_cashier_test' role exists with only access cap.
		delete_option( 'wcpos_active_template_display' );
		delete_option( 'wcpos_active_template_receipt' );
		delete_option( 'wcpos_disabled_virtual_templates_display' );
		remove_role( 'pos_cashier_test' );
		add_role(
			'pos_cashier_test',
			'POS Cashier Test',
			array(
				'read'                    => true,
				'access_woocommerce_pos'  => true,
			)
		);

		return $this->factory->user->create( array( 'role' => 'pos_cashier_test' ) );
	}

	/**
	 * Test cashier can list templates with view context.
	 */
	public function test_cashier_can_list_templates_view_context(): void {
		$cashier_id = $this->create_cashier_user();
		wp_set_current_user( $cashier_id );

		$request = $this->wp_rest_get_request( '/wcpos/v1/templates' );
		$request->set_param( 'context', 'view' );
		$response = $this->server->dispatch( $request );

		$this->assertEquals( 200, $response->get_status() );

		wp_delete_user( $cashier_id );
	}

	/**
	 * Test cashier cannot list templates with edit context.
	 */
	public function test_cashier_cannot_list_templates_edit_context(): void {
		$cashier_id = $this->create_cashier_user();
		wp_set_current_user( $cashier_id );

		$request = $this->wp_rest_get_request( '/wcpos/v1/templates' );
		$request->set_param( 'context', 'edit' );
		$response = $this->server->dispatch( $request );

		$this->assertEquals( 403, $response->get_status() );

		wp_delete_user( $cashier_id );
	}

	/**
	 * Test cashier can read a single template with view context.
	 */
	public function test_cashier_can_read_template_view_context(): void {
		$cashier_id = $this->create_cashier_user();
		wp_set_current_user( $cashier_id );

		$post_id = $this->create_template( 'Cashier View Template' );

		$request = $this->wp_rest_get_request( '/wcpos/v1/templates/' . $post_id );
		$request->set_param( 'context', 'view' );
		$response = $this->server->dispatch( $request );

		$this->assertEquals( 200, $response->get_status() );

		wp_delete_post( $post_id, true );
		wp_delete_user( $cashier_id );
	}

	/**
	 * Test cashier cannot read a single template with edit context.
	 */
	public function test_cashier_cannot_read_template_edit_context(): void {
		$cashier_id = $this->create_cashier_user();
		wp_set_current_user( $cashier_id );

		$post_id = $this->create_template( 'Cashier Edit Template' );

		$request = $this->wp_rest_get_request( '/wcpos/v1/templates/' . $post_id );
		$request->set_param( 'context', 'edit' );
		$response = $this->server->dispatch( $request );

		$this->assertEquals( 403, $response->get_status() );

		wp_delete_post( $post_id, true );
		wp_delete_user( $cashier_id );
	}

	/**
	 * Test cashier cannot preview a template.
	 */
	public function test_cashier_cannot_preview_template(): void {
		$cashier_id = $this->create_cashier_user();
		wp_set_current_user( $cashier_id );

		$post_id = $this->create_template( 'Cashier Preview Template' );

		$request  = $this->wp_rest_get_request( '/wcpos/v1/templates/' . $post_id . '/preview' );
		$response = $this->server->dispatch( $request );

		$this->assertEquals( 403, $response->get_status() );

		wp_delete_post( $post_id, true );
		wp_delete_user( $cashier_id );
	}

	/**
	 * Test admin can list templates with edit context.
	 */
	public function test_admin_can_list_templates_edit_context(): void {
		$request = $this->wp_rest_get_request( '/wcpos/v1/templates' );
		$request->set_param( 'context', 'edit' );
		$response = $this->server->dispatch( $request );

		$this->assertEquals( 200, $response->get_status() );
	}

	/**
	 * Test admin can read a single template with edit context.
	 */
	public function test_admin_can_read_template_edit_context(): void {
		$post_id = $this->create_template( 'Admin Edit Template' );

		$request = $this->wp_rest_get_request( '/wcpos/v1/templates/' . $post_id );
		$request->set_param( 'context', 'edit' );
		$response = $this->server->dispatch( $request );

		$this->assertEquals( 200, $response->get_status() );

		wp_delete_post( $post_id, true );
	}

	/**
	 * Test admin can preview a template.
	 */
	public function test_admin_can_preview_template(): void {
		$post_id = $this->create_template( 'Admin Preview Template' );
		$order   = \Automattic\WooCommerce\RestApi\UnitTests\Helpers\OrderHelper::create_order();
		$order->set_created_via( 'woocommerce-pos' );
		$order->save();

		$request  = $this->wp_rest_get_request( '/wcpos/v1/templates/' . $post_id . '/preview' );
		$response = $this->server->dispatch( $request );

		$this->assertEquals( 200, $response->get_status() );

		wp_delete_post( $post_id, true );
		wp_delete_post( $order->get_id(), true );
	}

	/**
	 * Test template response excludes content in view context.
	 */
	public function test_template_excludes_content_in_view_context(): void {
		$request = $this->wp_rest_get_request( '/wcpos/v1/templates' );
		$request->set_param( 'context', 'view' );
		$response = $this->server->dispatch( $request );

		$this->assertEquals( 200, $response->get_status() );

		$data = $response->get_data();
		if ( ! empty( $data ) ) {
			$first_template = $data[0];
			$this->assertArrayNotHasKey( 'content', $first_template );
		}
	}

	// ---- Task 5: Search and filter tests ----

	/**
	 * Test search filters templates by title.
	 */
	public function test_search_filters_templates_by_title(): void {
		$id_alpha = $this->create_template( 'Alpha Receipt' );
		$id_beta  = $this->create_template( 'Beta Invoice' );

		$request = $this->wp_rest_get_request( '/wcpos/v1/templates' );
		$request->set_param( 'search', 'Alpha' );
		$response = $this->server->dispatch( $request );

		$this->assertEquals( 200, $response->get_status() );

		$data   = $response->get_data();
		$titles = array_column( $data, 'title' );

		$this->assertContains( 'Alpha Receipt', $titles );
		$this->assertNotContains( 'Beta Invoice', $titles );

		wp_delete_post( $id_alpha, true );
		wp_delete_post( $id_beta, true );
	}

	/**
	 * Test search filters templates by description meta.
	 */
	public function test_search_filters_templates_by_description(): void {
		$id_match = $this->create_template( 'Description Match Template' );
		$id_other = $this->create_template( 'Description Other Template' );

		update_post_meta( $id_match, '_template_description', 'Contains zebra keyword' );
		update_post_meta( $id_other, '_template_description', 'Contains unrelated keyword' );

		$request = $this->wp_rest_get_request( '/wcpos/v1/templates' );
		$request->set_param( 'search', 'zebra' );
		$response = $this->server->dispatch( $request );

		$this->assertEquals( 200, $response->get_status() );

		$data   = $response->get_data();
		$titles = array_column( $data, 'title' );

		$this->assertContains( 'Description Match Template', $titles );
		$this->assertNotContains( 'Description Other Template', $titles );

		wp_delete_post( $id_match, true );
		wp_delete_post( $id_other, true );
	}

	/**
	 * Test category filter returns matching templates.
	 */
	public function test_category_filter_returns_matching_templates(): void {
		$id_receipt = $this->create_template( 'Category Receipt A' );
		$id_gift    = $this->create_template( 'Category Gift B' );

		wp_set_object_terms( $id_receipt, 'receipt', 'wcpos_template_category' );
		wp_set_object_terms( $id_gift, 'gift-receipt', 'wcpos_template_category' );

		$request = $this->wp_rest_get_request( '/wcpos/v1/templates' );
		$request->set_param( 'category', 'gift-receipt' );
		$response = $this->server->dispatch( $request );

		$this->assertEquals( 200, $response->get_status() );

		$data   = $response->get_data();
		$titles = array_column( $data, 'title' );

		$this->assertContains( 'Category Gift B', $titles );
		$this->assertNotContains( 'Category Receipt A', $titles );

		wp_delete_post( $id_receipt, true );
		wp_delete_post( $id_gift, true );
	}

	// ---- Task 6: PATCH tests ----

	/**
	 * Test PATCH template updates status.
	 */
	public function test_patch_template_updates_status(): void {
		$post_id = $this->create_template( 'Status Test Template' );

		$request = $this->wp_rest_patch_request( '/wcpos/v1/templates/' . $post_id );
		$request->set_body_params( array( 'status' => 'draft' ) );
		$response = $this->server->dispatch( $request );

		$this->assertEquals( 200, $response->get_status() );

		$post = get_post( $post_id );
		$this->assertEquals( 'draft', $post->post_status );

		wp_delete_post( $post_id, true );
	}

	/**
	 * Test PATCH template updates menu_order.
	 */
	public function test_patch_template_updates_menu_order(): void {
		$post_id = $this->create_template( 'Order Test Template' );

		$request = $this->wp_rest_patch_request( '/wcpos/v1/templates/' . $post_id );
		$request->set_body_params( array( 'menu_order' => 5 ) );
		$response = $this->server->dispatch( $request );

		$this->assertEquals( 200, $response->get_status() );

		$post = get_post( $post_id );
		$this->assertEquals( 5, $post->menu_order );

		wp_delete_post( $post_id, true );
	}

	// ---- Task 7: Batch tests ----

	// The display-activation cases below dispatch on wcpos/v2, the lane the app calls; V2 inherits
	// this controller unchanged (tests/lane-coverage/README.md).
	/**
	 * Batch activation accepts enabled display IDs and is a non-update operation.
	 */
	public function test_batch_active_display_sets_option_and_survives_failed_updates(): void {
		$post_id = $this->create_template( 'Active Display', 'display' );
		$request = $this->wp_rest_post_request( '/wcpos/v2/templates/batch' );
		$request->set_body_params(
			array(
				'type' => 'display',
				'active' => $post_id,
				'update' => array( array( 'id' => 999999 ) ),
			)
		);

		$response = $this->server->dispatch( $request );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( $post_id, get_option( 'wcpos_active_template_display' ) );
		$this->assertSame( $post_id, $response->get_data()['active'] );
		$this->assertArrayHasKey( 'error', $response->get_data()['update'][0] );
	}

	/**
	 * Disabled, unknown and wrong-type active IDs leave the saved choice alone.
	 */
	public function test_batch_active_invalid_display_returns_400_without_changing_option(): void {
		$active_id = $this->create_template( 'Active Display', 'display' );
		$draft_id  = $this->create_template( 'Disabled Display', 'display', 'draft' );
		$receipt_id = $this->create_template( 'Receipt' );
		Templates::set_active_template_id( $active_id, 'display' );

		foreach ( array( (string) $draft_id, 'unknown-template', (string) $receipt_id ) as $invalid_id ) {
			$request = $this->wp_rest_post_request( '/wcpos/v2/templates/batch' );
			$request->set_body_params(
				array(
					'type' => 'display',
					'active' => $invalid_id,
				)
			);
			$response = $this->server->dispatch( $request );

			$this->assertSame( 400, $response->get_status() );
			$this->assertSame( 'wcpos_template_invalid_active', $response->get_data()['code'] );
			$this->assertSame( $active_id, get_option( 'wcpos_active_template_display' ) );
		}
	}

	/**
	 * Virtual activation validates the enabled state after batch toggles.
	 */
	public function test_batch_active_virtual_template_requires_enabled_state(): void {
		// Projected state: enabling and activating in one request works even when the
		// template is disabled going in.
		Templates::set_virtual_template_disabled( 'plugin-core', true );
		$request = $this->wp_rest_post_request( '/wcpos/v2/templates/batch' );
		$request->set_body_params(
			array(
				'active' => 'plugin-core',
				'enable_virtual' => array( 'plugin-core' ),
			)
		);
		$response = $this->server->dispatch( $request );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'plugin-core', $response->get_data()['active'] );
		$this->assertSame( 'plugin-core', get_option( 'wcpos_active_template_receipt' ) );

		// Disabling and activating the same template is rejected before anything is written:
		// the template stays enabled and the option is untouched.
		$request->set_body_params(
			array(
				'active' => 'plugin-core',
				'disable_virtual' => array( 'plugin-core' ),
			)
		);
		$response = $this->server->dispatch( $request );
		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'wcpos_template_invalid_active', $response->get_data()['code'] );
		$this->assertNotContains( 'plugin-core', Templates::get_disabled_virtual_templates( 'receipt' ) );
		$this->assertSame( 'plugin-core', get_option( 'wcpos_active_template_receipt' ) );

		Templates::set_virtual_template_disabled( 'plugin-core', true );
		$request->set_body_params( array( 'active' => 'plugin-core' ) );
		$response = $this->server->dispatch( $request );
		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'plugin-core', get_option( 'wcpos_active_template_receipt' ) );
	}

	/**
	 * Ordering and virtual toggles echo the resolved display selection.
	 */
	public function test_batch_non_update_operations_echo_active_display(): void {
		$post_id = $this->create_template( 'Display', 'display' );
		foreach ( array( 'order', 'disable_virtual', 'enable_virtual' ) as $operation ) {
			$request = $this->wp_rest_post_request( '/wcpos/v2/templates/batch' );
			$request->set_body_params(
				array(
					'type' => 'display',
					$operation => array(),
				)
			);
			$response = $this->server->dispatch( $request );
			$this->assertSame( 200, $response->get_status() );
			$this->assertSame( $post_id, $response->get_data()['active'] );
		}
	}

	/**
	 * Unfiltered and filtered display lists mark exactly the selected item active.
	 */
	public function test_get_items_display_marks_exactly_one_active_template(): void {
		$this->create_template( 'Display One', 'display' );
		$active_id = $this->create_template( 'Display Two', 'display' );
		Templates::set_active_template_id( $active_id, 'display' );

		foreach ( array( '', 'Display' ) as $search ) {
			$request = $this->wp_rest_get_request( '/wcpos/v2/templates' );
			$request->set_query_params(
				array(
					'type' => 'display',
					'search' => $search,
				)
			);
			$response = $this->server->dispatch( $request );
			$this->assertSame( 200, $response->get_status() );
			$active_count = 0;
			foreach ( $response->get_data() as $item ) {
				$this->assertSame( (string) $active_id === (string) $item['id'], $item['is_active'] );
				$active_count += $item['is_active'] ? 1 : 0;
			}
			$this->assertSame( 1, $active_count );
		}
	}

	/**
	 * A store without an override shows the global Live display, not the first enabled one.
	 */
	public function test_get_items_store_scoped_display_marks_global_live_active(): void {
		$first  = $this->create_template( 'Display A', 'display' );
		$second = $this->create_template( 'Display B', 'display' );
		Templates::save_template_order( array( $first, $second ), 'display' );
		Templates::set_active_template_id( $second, 'display' );
		$store_id = $this->factory->post->create(
			array(
				'post_type'   => 'wcpos_store',
				'post_status' => 'publish',
			)
		);

		$request = $this->wp_rest_get_request( '/wcpos/v2/templates' );
		$request->set_param( 'type', 'display' );
		$request->set_param( 'store_id', $store_id );
		$response = $this->server->dispatch( $request );

		$this->assertSame( 200, $response->get_status() );
		$items = array_column( $response->get_data(), null, 'id' );
		$this->assertTrue( $items[ $second ]['is_active'] );
		$this->assertFalse( $items[ $first ]['is_active'] );
	}

	/**
	 * A store's enabled choice takes precedence over the global Live display.
	 */
	public function test_get_items_store_scoped_display_marks_the_stores_own_choice_active(): void {
		$first  = $this->create_template( 'Display A', 'display' );
		$second = $this->create_template( 'Display B', 'display' );
		Templates::save_template_order( array( $first, $second ), 'display' );
		Templates::set_active_template_id( $second, 'display' );
		$store_id = $this->factory->post->create(
			array(
				'post_type'   => 'wcpos_store',
				'post_status' => 'publish',
			)
		);
		update_post_meta( $store_id, '_wcpos_active_display_templates', wp_json_encode( array( $first ) ) );

		$request = $this->wp_rest_get_request( '/wcpos/v2/templates' );
		$request->set_param( 'type', 'display' );
		$request->set_param( 'store_id', $store_id );
		$response = $this->server->dispatch( $request );

		$this->assertSame( 200, $response->get_status() );
		$items = array_column( $response->get_data(), null, 'id' );
		$this->assertTrue( $items[ $first ]['is_active'] );
		$this->assertFalse( isset( $items[ $second ] ) );
	}

	/**
	 * An unavailable store choice falls back to global Live, not the first enabled display.
	 */
	public function test_get_items_store_scoped_display_with_only_disabled_overrides_marks_global_live_active(): void {
		$first    = $this->create_template( 'Display A', 'display' );
		$second   = $this->create_template( 'Display B', 'display' );
		$disabled = $this->create_template( 'Display C', 'display', 'draft' );
		Templates::save_template_order( array( $first, $second ), 'display' );
		Templates::set_active_template_id( $second, 'display' );
		$store_id = $this->factory->post->create(
			array(
				'post_type'   => 'wcpos_store',
				'post_status' => 'publish',
			)
		);
		update_post_meta( $store_id, '_wcpos_active_display_templates', wp_json_encode( array( $disabled ) ) );

		$request = $this->wp_rest_get_request( '/wcpos/v2/templates' );
		$request->set_param( 'type', 'display' );
		$request->set_param( 'store_id', $store_id );
		$response = $this->server->dispatch( $request );

		$this->assertSame( 200, $response->get_status() );
		$items = array_column( $response->get_data(), null, 'id' );
		$this->assertTrue( $items[ $second ]['is_active'] );
		$this->assertFalse( $items[ $first ]['is_active'] );
		$this->assertFalse( isset( $items[ $disabled ] ) );
	}

	/**
	 * Store-scoped receipts still select the first enabled template rather than Live.
	 */
	public function test_get_items_store_scoped_receipt_still_marks_first_enabled_active(): void {
		$first  = $this->create_template( 'Receipt A' );
		$second = $this->create_template( 'Receipt B' );
		Templates::save_template_order( array( $first, $second ), 'receipt' );
		Templates::set_active_template_id( $second, 'receipt' );
		$store_id = $this->factory->post->create(
			array(
				'post_type'   => 'wcpos_store',
				'post_status' => 'publish',
			)
		);

		$request = $this->wp_rest_get_request( '/wcpos/v2/templates' );
		$request->set_param( 'type', 'receipt' );
		$request->set_param( 'store_id', $store_id );
		$response = $this->server->dispatch( $request );

		$this->assertSame( 200, $response->get_status() );
		$items = array_column( $response->get_data(), null, 'id' );
		$this->assertTrue( $items[ $first ]['is_active'] );
		$this->assertFalse( $items[ $second ]['is_active'] );
	}

	/**
	 * "First enabled" means oldest created, whatever the post dates say: two
	 * templates saved in the same second tie on post_date, and the fallback
	 * that becomes Live must not depend on which one MySQL returns first.
	 */
	public function test_get_items_display_fallback_is_the_oldest_template_regardless_of_post_date(): void {
		// Arrange: the older template (lower id) carries the EARLIER date, so
		// post_date DESC — get_posts()'s default — would put the newer one first.
		delete_option( 'wcpos_active_template_display' );
		$first  = $this->create_template( 'First', 'display' );
		$second = $this->create_template( 'Second', 'display' );
		wp_update_post(
			array(
				'ID'            => $first,
				'post_date'     => '2026-01-01 10:00:00',
				'post_date_gmt' => '2026-01-01 10:00:00',
			)
		);
		wp_update_post(
			array(
				'ID'            => $second,
				'post_date'     => '2026-01-01 11:00:00',
				'post_date_gmt' => '2026-01-01 11:00:00',
			)
		);

		// Act.
		$request = $this->wp_rest_get_request( '/wcpos/v2/templates' );
		$request->set_param( 'type', 'display' );
		$response = $this->server->dispatch( $request );

		// Assert.
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( $first, (int) get_option( 'wcpos_active_template_display' ) );
		$ids = array_map(
			static function ( $item ) {
				return $item['id'];
			},
			array_values(
				array_filter(
					$response->get_data(),
					static function ( $item ) use ( $first, $second ) {
						return \in_array( (int) $item['id'], array( $first, $second ), true );
					}
				)
			)
		);
		$this->assertSame( array( $first, $second ), array_map( 'intval', $ids ) );
	}

	/**
	 * The admin display list pins the first-enabled fallback so the Live radio stays put.
	 */
	public function test_get_items_display_pins_the_fallback_as_live(): void {
		delete_option( 'wcpos_active_template_display' );
		$post_id = $this->create_template( 'First', 'display' );
		$this->create_template( 'Second', 'display' );

		$request = $this->wp_rest_get_request( '/wcpos/v2/templates' );
		$request->set_param( 'type', 'display' );
		$this->server->dispatch( $request );

		$this->assertSame( $post_id, (int) get_option( 'wcpos_active_template_display' ) );
	}

	/**
	 * A display batch cannot make a receipt id live by publishing it in the same request,
	 * and the last status for an id in the update list is the one the projection uses.
	 */
	public function test_batch_active_projection_respects_type_and_update_order(): void {
		$receipt_id = $this->create_template( 'Receipt', 'receipt' );
		$display_id = $this->create_template( 'Display', 'display', 'draft' );

		$request = $this->wp_rest_post_request( '/wcpos/v2/templates/batch' );
		$request->set_body_params(
			array(
				'type'   => 'display',
				'active' => $receipt_id,
				'update' => array(
					array(
						'id' => $receipt_id,
						'status' => 'publish',
					),
				),
			)
		);
		$response = $this->server->dispatch( $request );
		$this->assertSame( 400, $response->get_status() );
		$this->assertFalse( get_option( 'wcpos_active_template_display' ) );

		$request->set_body_params(
			array(
				'type'   => 'display',
				'active' => $display_id,
				'update' => array(
					array(
						'id' => $display_id,
						'status' => 'draft',
					),
					array(
						'id' => $display_id,
						'status' => 'publish',
					),
				),
			)
		);
		$response = $this->server->dispatch( $request );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( $display_id, (int) get_option( 'wcpos_active_template_display' ) );
	}

	/**
	 * Test batch update multiple templates.
	 */
	public function test_batch_update_multiple_templates(): void {
		$id1 = $this->create_template( 'Batch A' );
		$id2 = $this->create_template( 'Batch B' );
		$id3 = $this->create_template( 'Batch C' );

		$request = $this->wp_rest_post_request( '/wcpos/v1/templates/batch' );
		$request->set_body_params(
			array(
				'update' => array(
					array(
						'id' => $id1,
						'status' => 'draft',
						'menu_order' => 1,
					),
					array(
						'id' => $id2,
						'status' => 'publish',
						'menu_order' => 2,
					),
					array(
						'id' => $id3,
						'menu_order' => 3,
					),
				),
			)
		);
		$response = $this->server->dispatch( $request );

		$this->assertEquals( 200, $response->get_status() );

		$data = $response->get_data();
		$this->assertArrayHasKey( 'update', $data );
		$this->assertCount( 3, $data['update'] );

		$this->assertEquals( 'draft', get_post( $id1 )->post_status );
		$this->assertEquals( 'publish', get_post( $id2 )->post_status );
		$this->assertEquals( 3, get_post( $id3 )->menu_order );

		wp_delete_post( $id1, true );
		wp_delete_post( $id2, true );
		wp_delete_post( $id3, true );
	}

	/**
	 * Test batch update item validation for missing ids.
	 */
	public function test_batch_update_with_missing_id_returns_item_error(): void {
		$request = $this->wp_rest_post_request( '/wcpos/v1/templates/batch' );
		$request->set_body_params(
			array(
				'update' => array(
					array( 'menu_order' => 20 ),
				),
			)
		);
		$response = $this->server->dispatch( $request );

		$this->assertEquals( 400, $response->get_status() );
	}

	/**
	 * Test batch reorder saves ordered template IDs including virtual.
	 */
	public function test_batch_reorder_saves_order_with_virtual_ids(): void {
		$id1 = $this->create_template( 'Reorder A' );
		$id2 = $this->create_template( 'Reorder B' );

		$request = $this->wp_rest_post_request( '/wcpos/v1/templates/batch' );
		$request->set_body_params(
			array(
				'order' => array( 'plugin-core', $id2, $id1 ),
			)
		);
		$response = $this->server->dispatch( $request );

		$this->assertEquals( 200, $response->get_status() );

		$stored = \WCPOS\WooCommercePOS\Templates::get_template_order( 'receipt' );
		$this->assertEquals( array( 'plugin-core', $id2, $id1 ), $stored );

		wp_delete_post( $id1, true );
		wp_delete_post( $id2, true );
	}

	/**
	 * Test display batch ordering uses the display-specific option.
	 */
	public function test_batch_reorder_saves_display_order(): void {
		$post_id = $this->create_template( 'Display Order', 'display' );
		$request = $this->wp_rest_post_request( '/wcpos/v2/templates/batch' );
		$request->set_body_params(
			array(
				'type'  => 'display',
				'order' => array( $post_id ),
			)
		);
		$response = $this->server->dispatch( $request );

		$this->assertEquals( 200, $response->get_status() );
		$this->assertEquals( array( $post_id ), get_option( 'wcpos_template_order_display' ) );

		wp_delete_post( $post_id, true );
	}

	/**
	 * Test batch toggle virtual template disabled state.
	 */
	public function test_batch_toggle_virtual_template(): void {
		$request = $this->wp_rest_post_request( '/wcpos/v1/templates/batch' );
		$request->set_body_params(
			array(
				'disable_virtual' => array( 'plugin-core' ),
			)
		);
		$response = $this->server->dispatch( $request );

		$this->assertEquals( 200, $response->get_status() );
		$this->assertTrue( \WCPOS\WooCommercePOS\Templates::is_virtual_template_disabled( 'plugin-core' ) );

		// Now re-enable.
		$request2 = $this->wp_rest_post_request( '/wcpos/v1/templates/batch' );
		$request2->set_body_params(
			array(
				'enable_virtual' => array( 'plugin-core' ),
			)
		);
		$response2 = $this->server->dispatch( $request2 );

		$this->assertEquals( 200, $response2->get_status() );
		$this->assertFalse( \WCPOS\WooCommercePOS\Templates::is_virtual_template_disabled( 'plugin-core' ) );
	}

	// ---- Task 8: Copy and Install tests ----

	/**
	 * Test copy template creates a new post.
	 */
	public function test_copy_template_creates_new_post(): void {
		$original_id = $this->create_template( 'Original Template' );
		wp_update_post(
			array(
				'ID'           => $original_id,
				'post_content' => '<p>Template content here</p>',
			)
		);

		$request  = $this->wp_rest_post_request( '/wcpos/v1/templates/' . $original_id . '/copy' );
		$response = $this->server->dispatch( $request );

		$this->assertEquals( 201, $response->get_status() );

		$data = $response->get_data();
		$this->assertStringContainsString( 'Copy of Original Template', $data['title'] );
		$this->assertNotEquals( $original_id, $data['id'] );

		// The copy should be a draft.
		$copy_post = get_post( $data['id'] );
		$this->assertEquals( 'draft', $copy_post->post_status );

		wp_delete_post( $original_id, true );
		wp_delete_post( $data['id'], true );
	}

	/**
	 * One engine saved by wp_insert_post() alone, and one whose content is written again raw.
	 *
	 * @return array<string,array{0:string}>
	 */
	public static function copied_template_engines(): array {
		return array(
			'legacy-php' => array( 'legacy-php' ),
			'logicless'  => array( 'logicless' ),
		);
	}

	/**
	 * A copy keeps the backslashes in the title, content and description.
	 *
	 * @dataProvider copied_template_engines
	 *
	 * @param string $engine Template engine.
	 */
	public function test_copy_template_with_backslashes_keeps_text_identical( string $engine ): void {
		// Arrange.
		$source = array(
			'title'       => 'Till\\1',
			'content'     => 'legacy-php' === $engine
				? '<?php echo esc_html( \\strtoupper( \'a\\b\' ) ); ?>'
				: '<p>C:\\receipts {{order.number}}</p>',
			'description' => 'Desk\\2',
		);

		$source_id = $this->create_template( 'Source' );
		update_post_meta( $source_id, '_template_engine', $engine );
		if ( 'legacy-php' === $engine ) {
			update_post_meta( $source_id, '_template_output_type', 'html' );
			update_post_meta( $source_id, '_template_language', 'php' );
		}
		wp_update_post(
			wp_slash(
				array(
					'ID'           => $source_id,
					'post_title'   => $source['title'],
					'post_content' => $source['content'],
				)
			)
		);
		update_post_meta( $source_id, '_template_description', wp_slash( $source['description'] ) );
		$this->assertSame( $source, $this->read_template_text( $source_id ), 'The source before copying.' );

		// Act.
		$response = $this->server->dispatch( $this->wp_rest_post_request( '/wcpos/v2/templates/' . $source_id . '/copy' ) );

		// Assert.
		$this->assertSame( 201, $response->get_status() );
		$this->assertSame(
			array_merge( $source, array( 'title' => 'Copy of Till\\1' ) ),
			$this->read_template_text( $response->get_data()['id'] )
		);
	}

	/**
	 * The stored title, content and description of a template.
	 *
	 * @param int $post_id Template post ID.
	 *
	 * @return array<string,string>
	 */
	private function read_template_text( int $post_id ): array {
		$post = get_post( $post_id );

		return array(
			'title'       => $post->post_title,
			'content'     => $post->post_content,
			'description' => get_post_meta( $post_id, '_template_description', true ),
		);
	}

	/**
	 * Test install gallery template via API.
	 */
	public function test_install_gallery_template_via_api(): void {
		// Check if gallery templates are available.
		$gallery = \WCPOS\WooCommercePOS\Templates::get_gallery_templates();
		if ( empty( $gallery ) ) {
			$this->markTestSkipped( 'No gallery templates available.' );
		}

		$first_key = $gallery[0]['key'];

		$request = $this->wp_rest_post_request( '/wcpos/v1/templates/install' );
		$request->set_body_params( array( 'gallery_key' => $first_key ) );
		$response = $this->server->dispatch( $request );

		$this->assertEquals( 201, $response->get_status() );

		$data = $response->get_data();
		$this->assertArrayHasKey( 'id', $data );
		$this->assertTrue( is_numeric( $data['id'] ) );

		wp_delete_post( $data['id'], true );
	}

	/** Closure previews ignore order selectors, including invalid and non-POS orders. */
	public function test_preview_closure_ignores_order_and_returns_sample_data(): void {
		$non_pos = OrderHelper::create_order();
		$pos = OrderHelper::create_order();
		$pos->set_created_via( 'woocommerce-pos' );
		$pos->save();
		foreach ( array( 'logicless', 'thermal' ) as $engine ) {
			$id = $this->create_template( 'Closure preview', 'closure' );
			update_post_meta( $id, '_template_engine', $engine );
			foreach ( array( 'latest', 999999999, $non_pos->get_id(), $pos->get_id() ) as $order_id ) {
				$request = $this->wp_rest_get_request( '/wcpos/v2/templates/' . $id . '/preview' );
				$request->set_param( 'order_id', $order_id );
				$response = $this->server->dispatch( $request );
				$this->assertSame( 200, $response->get_status() );
				$data = $response->get_data();
				$this->assertSame( 0, $data['order_id'] );
				$this->assertSame( $engine, $data['engine'] );
				$this->assertSame( 'closure', $data['receipt_data']['fiscal']['document_type'] );
				foreach ( array( 'lines', 'totals', 'payments', 'customer', 'tax_summary' ) as $section ) {
					$this->assertArrayNotHasKey( $section, $data['receipt_data'] );
				}
				$tree = \WCPOS\WooCommercePOS\Services\Receipt_Data_Schema::get_field_tree( 'closure' );
				$this->assertArrayHasKey( 'closure', $tree );
				foreach ( array( 'lines', 'totals', 'payments', 'customer', 'tax_summary', 'order.created' ) as $section ) {
					$this->assertArrayNotHasKey( $section, $tree );
				}
				$this->assertSame( array( 'currency' ), array_keys( $tree['order']['fields'] ) );
				$this->assertArrayHasKey( 'store_id', $tree['register']['fields'] );
				foreach ( array( 'number', 'printed_number', 'breakdowns.transaction_count', 'breakdowns.refund_count', 'unsynced_count', 'print_count' ) as $field ) {
					$this->assertSame( 'number', $tree['closure']['fields'][ $field ]['type'] );
				}
				$this->assertSame( 'string', $tree['closure']['fields']['register_id']['type'] );
				foreach ( array( 'counted.cash', 'counted.card', 'expected.cash', 'expected.card', 'variance.cash', 'variance.card', 'breakdowns.opening_float.expected', 'breakdowns.opening_float.counted', 'breakdowns.opening_float.variance', 'unsynced_total', 'period_sales_total', 'period_refunds_total', 'perpetual_sales_total', 'perpetual_refunds_total' ) as $field ) {
					$this->assertSame( 'money', $tree['closure']['fields'][ $field ]['type'] );
				}
				foreach ( array( 'number', 'printed_number', 'register_id', 'opened_at_gmt', 'closed_at_gmt', 'counted.cash', 'expected.cash', 'variance.cash', 'breakdowns.payment_methods', 'breakdowns.tax_rates', 'breakdowns.movements', 'unsynced_count', 'perpetual_sales_total', 'software_version', 'printed_at_gmt' ) as $field ) {
					$this->assertArrayHasKey( $field, $tree['closure']['fields'] );
				}
			}
		}
	}

	/** Closure defaults render the fixture without an order in both preview lanes. */
	public function test_closure_defaults_preview_fixture_and_x_report_copy(): void {
		foreach ( array( 'v1', 'v2' ) as $lane ) {
			foreach ( array( 'plugin-core', 'closure-default', 'thermal-closure-80mm' ) as $key ) {
				$request = 'v2' === $lane
					? $this->wp_rest_get_request( '/wcpos/v2/templates/' . $key . '/preview' )
					: $this->wp_rest_get_request( '/wcpos/v1/templates/' . $key . '/preview' );
				$request->set_param( 'type', 'closure' );
				$request->set_param( 'order_id', 999999999 );
				$response = $this->server->dispatch( $request );
				$this->assertSame( 200, $response->get_status() );
				$data = $response->get_data();
				$this->assertSame( 0, $data['order_id'] );
				$this->assertNotEmpty( $data['receipt_data']['store']['name'] );
				$this->assertSame(
					array(
						array(
							'name' => 'cash',
							'expected' => '180.0000',
							'counted' => '178.0000',
							'variance' => '-2.0000',
						),
						array(
							'name' => 'card',
							'expected' => '120.0000',
							'counted' => '120.0000',
							'variance' => '0.0000',
						),
					),
					array_map(
						static function ( $tender ) {
							return array_intersect_key( $tender, array_flip( array( 'name', 'expected', 'counted', 'variance' ) ) ); },
						$data['receipt_data']['closure']['tenders']
					)
				);
				$html = $data['preview_html'] ?? ( new \Mustache\Engine() )->render( $data['template_content'], $data['receipt_data'] );
				foreach ( array( 'Closure 42', 'Main register', 'Alex', 'Opening float', 'Short', 'Paid out', 'Petty cash', 'Voided', 'VAT 20%', 'WCPOS' ) as $text ) {
					$this->assertStringContainsString( $text, $html );
				}
				if ( 'thermal-closure-80mm' !== $key ) {
					$this->assertStringContainsString( 'Exact', $html );
				}
				$this->assertSame( 'Cash', $data['receipt_data']['closure']['tenders'][0]['label'] );
				$this->assertNotEmpty( $data['receipt_data']['closure']['tenders'][0]['counted_display'] );
				$this->assertNotEmpty( $data['receipt_data']['closure']['opened_at']['datetime'] );
				$this->assertStringNotContainsString( '178.0000', $html );
				$copy = $data['receipt_data'];
				$copy['fiscal']['is_x_report'] = true;
				$copy['fiscal']['is_reprint'] = true;
				$copy['fiscal']['reprint_count'] = 2;
				$copy['closure']['corrections'] = array( array( 'reason' => 'CORRECTION MUST NOT PRINT' ) );
				$html = ( new \Mustache\Engine() )->render( $data['template_content'], $copy );
				$this->assertStringContainsString( 'X-report', $html );
				$this->assertStringContainsString( 'COPY 2', $html );
				$this->assertStringNotContainsString( 'Closure 42', $html );
				$this->assertStringNotContainsString( 'CORRECTION MUST NOT PRINT', $html );
			}
		}
	}

	// ---- Task 9: Preview tests ----

	/**
	 * Test preview returns sample data when no order_id is provided.
	 */
	public function test_preview_returns_sample_data_without_order_id(): void {
		$post_id = $this->create_template( 'Preview Template' );
		wp_update_post(
			array(
				'ID'           => $post_id,
				'post_content' => '<div>{{order.number}}</div>',
			)
		);

		$request  = $this->wp_rest_get_request( '/wcpos/v1/templates/' . $post_id . '/preview' );
		$response = $this->server->dispatch( $request );

		$this->assertEquals( 200, $response->get_status() );

		$data = $response->get_data();
		$this->assertEquals( 'logicless', $data['engine'] );
		$this->assertArrayHasKey( 'template_content', $data );
		$this->assertArrayHasKey( 'receipt_data', $data );
		$this->assertArrayHasKey( 'order_id', $data );
		$this->assertArrayHasKey( 'template_id', $data );
		$this->assertArrayHasKey( 'preview_html', $data );
		$this->assertStringContainsString( '<div>', $data['preview_html'] );
		$this->assertEquals( '<div>{{order.number}}</div>', $data['template_content'] );
		$this->assertEquals( 0, $data['order_id'] );
		$this->assertEquals( $post_id, $data['template_id'] );
		$this->assertArrayHasKey( 'order', $data['receipt_data'] );
		$this->assertArrayNotHasKey( 'meta', $data['receipt_data'] );
		$this->assertArrayNotHasKey( 'receipt', $data['receipt_data'] );
		$this->assertArrayHasKey( 'lines', $data['receipt_data'] );

		wp_delete_post( $post_id, true );
	}

	/**
	 * Test preview data exposes the tax-summary guard from the receipt contract.
	 */
	public function test_preview_tax_summary_uses_contract_helper(): void {
		$original_calc_taxes = get_option( 'woocommerce_calc_taxes' );
		$post_id = $this->create_template( 'Preview Template' );

		try {
			update_option( 'woocommerce_calc_taxes', 'yes' );
			wp_update_post(
				array(
					'ID'           => $post_id,
					'post_content' => '{{#has_tax_summary}}contract helper{{/has_tax_summary}}',
				)
			);

			$request  = $this->wp_rest_get_request( '/wcpos/v1/templates/' . $post_id . '/preview' );
			$response = $this->server->dispatch( $request );

			$this->assertEquals( 200, $response->get_status() );

			$data = $response->get_data();
			$this->assertArrayHasKey( 'receipt_data', $data );
			$this->assertArrayHasKey( 'has_tax_summary', $data['receipt_data'] );
			$this->assertTrue( $data['receipt_data']['has_tax_summary'] );
			$this->assertStringContainsString( 'contract helper', $data['preview_html'] );
		} finally {
			update_option( 'woocommerce_calc_taxes', $original_calc_taxes );
			wp_delete_post( $post_id, true );
		}
	}

	/**
	 * Test logicless preview can include temporary Phase 1 legacy HTML diagnostics.
	 */
	public function test_preview_logicless_can_include_legacy_html_diagnostic(): void {
		$post_id = $this->create_template( 'Preview Template' );
		wp_update_post(
			array(
				'ID'           => $post_id,
				'post_content' => '<div>{{order.number}}</div>',
			)
		);

		$request = $this->wp_rest_get_request( '/wcpos/v1/templates/' . $post_id . '/preview' );
		$request->set_param( 'include_legacy_html', true );
		$response = $this->server->dispatch( $request );

		$this->assertEquals( 200, $response->get_status() );

		$data = $response->get_data();
		$this->assertEquals( 'logicless', $data['engine'] );
		$this->assertArrayHasKey( 'template_content', $data );
		$this->assertArrayHasKey( 'receipt_data', $data );
		$this->assertArrayHasKey( 'preview_html', $data );
		$this->assertStringContainsString( '<div>', $data['preview_html'] );
		$this->assertEquals( $post_id, $data['template_id'] );

		wp_delete_post( $post_id, true );
	}

	/**
	 * Test legacy-php preview without a real order returns the requires_order flag.
	 *
	 * Legacy-php templates execute arbitrary PHP that expects a real WC_Order in
	 * scope; sample receipt data cannot stand in for one. The editor must prompt
	 * for a POS order rather than render with a null order.
	 */
	public function test_preview_legacy_php_without_order_returns_requires_order(): void {
		// Arrange.
		$post_id = $this->create_template( 'Legacy PHP Preview Template' );
		update_post_meta( $post_id, '_template_engine', 'legacy-php' );

		// Act.
		$request = $this->wp_rest_get_request( '/wcpos/v1/templates/' . $post_id . '/preview' );
		$request->set_param( 'order_id', 'latest' );
		$response = $this->server->dispatch( $request );

		// Assert.
		$this->assertEquals( 200, $response->get_status() );

		$data = $response->get_data();
		$this->assertEquals( 'legacy-php', $data['engine'] );
		$this->assertTrue( $data['requires_order'] );
		$this->assertEquals( 0, $data['order_id'] );
		$this->assertEquals( $post_id, $data['template_id'] );
		$this->assertArrayNotHasKey( 'preview_html', $data );

		wp_delete_post( $post_id, true );
	}

	/**
	 * Test preview returns a URL when order_id is provided.
	 */
	public function test_preview_returns_url_with_order_id(): void {
		$post_id = $this->create_template( 'Preview Template' );
		update_post_meta( $post_id, '_template_engine', 'legacy-php' );
		$order   = OrderHelper::create_order();
		$order->set_created_via( 'woocommerce-pos' );
		$order->save();

		$request = $this->wp_rest_get_request( '/wcpos/v1/templates/' . $post_id . '/preview' );
		$request->set_param( 'order_id', $order->get_id() );
		$response = $this->server->dispatch( $request );

		$this->assertEquals( 200, $response->get_status() );

		$data = $response->get_data();
		$this->assertArrayHasKey( 'preview_url', $data );
		$this->assertArrayHasKey( 'order_id', $data );
		$this->assertArrayHasKey( 'template_id', $data );
		$this->assertStringContainsString( '/wcpos-checkout/wcpos-receipt/' . $order->get_id(), $data['preview_url'] );

		$query = wp_parse_url( $data['preview_url'], PHP_URL_QUERY );
		parse_str( (string) $query, $query_params );
		$this->assertEquals( $order->get_order_key(), $query_params['key'] ?? '' );
		$this->assertEquals( (string) $post_id, (string) ( $query_params['wcpos_preview_template'] ?? '' ) );
		$this->assertEquals( $order->get_id(), $data['order_id'] );

		wp_delete_post( $post_id, true );
		wp_delete_post( $order->get_id(), true );
	}

	/**
	 * Test preview returns sample data for a gallery template key.
	 */
	/**
	 * Test invoice gallery preview uses unpaid invoice fixture data.
	 */
	public function test_preview_invoice_gallery_template_uses_unpaid_fixture_data(): void {
		$request  = $this->wp_rest_get_request( '/wcpos/v1/templates/invoice/preview' );
		$response = $this->server->dispatch( $request );

		$this->assertEquals( 200, $response->get_status() );

		$data = $response->get_data();
		$this->assertArrayHasKey( 'receipt_data', $data );
		$this->assertEquals( 'INV-2048', $data['receipt_data']['order']['number'] );
		$this->assertEquals( 'pending', $data['receipt_data']['order']['wc_status'] );
		$this->assertTrue( $data['receipt_data']['order']['needs_payment'] );
		$this->assertEquals( array(), $data['receipt_data']['payments'] );
		$this->assertEquals( 'FAKE SAMPLE IBAN', $data['receipt_data']['invoice']['bank_details']['iban'] );
	}

	/**
	 * Display gallery listings preserve the absence of a receipt preview profile.
	 */
	public function test_gallery_display_templates_have_null_preview_profiles(): void {
		$request = $this->wp_rest_get_request( '/wcpos/v2/templates/gallery' );
		$request->set_param( 'type', 'display' );

		$response = $this->server->dispatch( $request );

		$this->assertSame( 200, $response->get_status() );
		$templates = $response->get_data();
		// Gallery order: screen-fit first (Ledger, then the screen-specific pair), then general, seasonal, and promotion.
		$expected = array(
			'display-ledger'            => 'general',
			'display-pocket'            => 'general',
			'display-marquee'           => 'general',
			'display-carousel'          => 'general',
			'display-specials'          => 'general',
			'display-follow'            => 'general',
			'display-seasons-greetings' => 'seasonal',
			'display-lunar-new-year'    => 'seasonal',
			'display-eid'               => 'seasonal',
			'display-diwali'            => 'seasonal',
			'display-valentines'        => 'seasonal',
			'display-mothers-day'       => 'seasonal',
			'display-fathers-day'       => 'seasonal',
			'display-easter'            => 'seasonal',
			'display-halloween'         => 'seasonal',
			'display-thanksgiving'      => 'seasonal',
			'display-hanukkah'          => 'seasonal',
			'display-new-year'          => 'seasonal',
			'display-nowruz'            => 'seasonal',
			'display-sale'              => 'promotion',
			'display-black-friday'      => 'promotion',
		);
		$this->assertSame( array_keys( $expected ), array_column( $templates, 'key' ) );
		$screens = array(
			'display-pocket' => 'small-screen',
			'display-marquee' => 'large-screen',
		);
		foreach ( $templates as $template ) {
			$this->assertArrayHasKey( 'screen', $template );
			$this->assertSame( $screens[ $template['key'] ] ?? 'responsive', $template['screen'] );
			$this->assertSame( 'display', $template['type'] );
			$this->assertSame( $expected[ $template['key'] ], $template['category'] );
			$this->assertArrayHasKey( 'preview_data', $template );
			$this->assertNull( $template['preview_data'] );
		}
	}

	/**
	 * Gallery and installed display previews accept null profiles, including cache hits.
	 */
	public function test_preview_display_templates_with_null_profiles_returns_sample_data(): void {
		foreach ( array( 'display-pocket', 'display-marquee' ) as $key ) {
			$post_id = Templates::install_gallery_template( $key );
			$this->assertIsInt( $post_id );

			try {
				foreach ( array( $key, $post_id, $post_id ) as $id ) {
					$request  = $this->wp_rest_get_request( '/wcpos/v2/templates/' . $id . '/preview' );
					$response = $this->server->dispatch( $request );

					$this->assertSame( 200, $response->get_status() );
					$data = $response->get_data();
					$this->assertIsArray( $data['receipt_data'] );
					$this->assertSame( 'logicless', $data['engine'] );
				}
				$template = Templates::get_template( $post_id );
				$this->assertArrayHasKey( 'preview_data', $template );
				$this->assertNull( $template['preview_data'] );
			} finally {
				wp_delete_post( $post_id, true );
			}
		}
	}

	/**
	 * Test installed invoice preview keeps the gallery fixture profile.
	 */
	public function test_preview_installed_invoice_template_uses_unpaid_fixture_data(): void {
		$post_id = \WCPOS\WooCommercePOS\Templates::install_gallery_template( 'invoice' );

		try {
			$request  = $this->wp_rest_get_request( '/wcpos/v1/templates/' . $post_id . '/preview' );
			$response = $this->server->dispatch( $request );

			$this->assertEquals( 200, $response->get_status() );

			$data = $response->get_data();
			$this->assertArrayHasKey( 'receipt_data', $data );
			$this->assertEquals( 'INV-2048', $data['receipt_data']['order']['number'] );
			$this->assertTrue( $data['receipt_data']['order']['needs_payment'] );
			$this->assertEquals( array(), $data['receipt_data']['payments'] );
		} finally {
			wp_delete_post( $post_id, true );
		}
	}

	/**
	 * Test RTL gallery preview uses localized RTL fixture data.
	 */
	public function test_preview_rtl_gallery_template_uses_rtl_fixture_data(): void {
		$request  = $this->wp_rest_get_request( '/wcpos/v1/templates/standard-receipt-rtl/preview' );
		$response = $this->server->dispatch( $request );

		$this->assertEquals( 200, $response->get_status() );

		$data = $response->get_data();
		$this->assertArrayHasKey( 'receipt_data', $data );
		$this->assertEquals( 'rtl', $data['receipt_data']['presentation_hints']['direction'] );
		$this->assertEquals( 'ar', $data['receipt_data']['presentation_hints']['locale'] );
		$this->assertEquals( 'وحش القهوة', $data['receipt_data']['store']['name'] );
		$this->assertEquals( 'ليلى أحمد', $data['receipt_data']['customer']['name'] );
		$this->assertEquals( 'حبوب إسبرسو منزلية', $data['receipt_data']['lines'][0]['name'] );
	}

	/**
	 * Previewing a gallery template returns the receipt data envelope.
	 */
	public function test_preview_returns_data_for_gallery_template(): void {
		$gallery = \WCPOS\WooCommercePOS\Templates::get_gallery_templates();
		if ( empty( $gallery ) ) {
			$this->markTestSkipped( 'No gallery templates available.' );
		}

		// Find a non-thermal gallery template (logicless or legacy-php).
		$target = null;
		foreach ( $gallery as $t ) {
			if ( 'thermal' !== ( $t['engine'] ?? '' ) ) {
				$target = $t;
				break;
			}
		}
		if ( ! $target ) {
			$this->markTestSkipped( 'No non-thermal gallery templates available.' );
		}

		$gallery_key = $target['key'];
		$request     = $this->wp_rest_get_request( '/wcpos/v1/templates/' . $gallery_key . '/preview' );
		$response    = $this->server->dispatch( $request );

		$this->assertEquals( 200, $response->get_status() );

		$data = $response->get_data();
		// Without order_id, legacy-php requires a real order; other engines return data for JS consumers.
		if ( 'legacy-php' === ( $target['engine'] ?? 'legacy-php' ) ) {
			$this->assertTrue( $data['requires_order'] );
			$this->assertArrayNotHasKey( 'preview_html', $data );
		} else {
			$this->assertArrayHasKey( 'template_content', $data );
			$this->assertArrayHasKey( 'receipt_data', $data );
		}
		$this->assertEquals( $gallery_key, $data['template_id'] );
	}

	/**
	 * Test preview returns server-rendered HTML for logicless template with a real order.
	 *
	 * Regression test for #726: logicless order preview used to return raw receipt_data
	 * without preview_html, causing "No preview available" in the gallery modal.
	 */
	public function test_preview_returns_html_for_logicless_template_with_order(): void {
		$gallery = \WCPOS\WooCommercePOS\Templates::get_gallery_templates( 'receipt' );

		$logicless = null;
		foreach ( $gallery as $t ) {
			if ( 'logicless' === ( $t['engine'] ?? '' ) ) {
				$logicless = $t;
				break;
			}
		}

		if ( ! $logicless ) {
			$this->markTestSkipped( 'No logicless gallery templates available.' );
		}

		$order = OrderHelper::create_order( array( 'total' => 50 ) );
		$order->set_created_via( 'woocommerce-pos' );
		$order->save();

		try {
			$request = $this->wp_rest_get_request( '/wcpos/v1/templates/' . $logicless['key'] . '/preview' );
			$request->set_param( 'order_id', $order->get_id() );
			$response = $this->server->dispatch( $request );

			$this->assertEquals( 200, $response->get_status() );

			$data = $response->get_data();
			$this->assertArrayHasKey( 'preview_html', $data, 'Logicless order preview must return preview_html' );
			$this->assertArrayHasKey( 'receipt_data', $data, 'Logicless order preview must return receipt_data for editor' );
			$this->assertArrayHasKey( 'template_content', $data, 'Logicless order preview must return source content for JS renderers' );
			$this->assertEquals( $order->get_id(), $data['order_id'] );
			$this->assertEquals( $logicless['key'], $data['template_id'] );
		} finally {
			wp_delete_post( $order->get_id(), true );
		}
	}

	/**
	 * Test preview returns thermal data for thermal gallery template.
	 */
	public function test_preview_returns_thermal_data_for_thermal_template(): void {
		$gallery = \WCPOS\WooCommercePOS\Templates::get_gallery_templates( 'receipt' );
		$thermal = null;

		foreach ( $gallery as $t ) {
			if ( 'thermal' === ( $t['engine'] ?? '' ) ) {
				$thermal = $t;
				break;
			}
		}

		if ( ! $thermal ) {
			$this->markTestSkipped( 'No thermal gallery templates available.' );
		}

		$order = OrderHelper::create_order( array( 'total' => 50 ) );
		$order->set_created_via( 'woocommerce-pos' );
		$order->save();

		try {
			$request  = $this->wp_rest_get_request( '/wcpos/v1/templates/' . $thermal['key'] . '/preview' );
			$response = $this->server->dispatch( $request );

			$this->assertEquals( 200, $response->get_status() );

			$data = $response->get_data();
			$this->assertEquals( 'thermal', $data['engine'] );
			$this->assertArrayNotHasKey( 'preview_html', $data );
			$this->assertArrayHasKey( 'template_content', $data );
			$this->assertArrayHasKey( 'receipt_data', $data );
			$this->assertArrayHasKey( 'paper_width', $data );
			$this->assertSame( $thermal['paper_width'] ?? null, $data['paper_width'] );
			$this->assertEquals( $thermal['content'], $data['template_content'] );
			$this->assertArrayHasKey( 'order', $data['receipt_data'] );
			$this->assertArrayNotHasKey( 'meta', $data['receipt_data'] );
			$this->assertArrayNotHasKey( 'receipt', $data['receipt_data'] );
			$this->assertArrayHasKey( 'lines', $data['receipt_data'] );
			// Money fields: bare keys carry the numeric value, `<key>_display`
			// holds the locale-formatted currency string. Mirrors the JS
			// `formatReceiptData` contract — see Receipt_Money_Formatter::format().
			$this->assertIsNumeric( $data['receipt_data']['totals']['total_incl'] );
			$this->assertIsString( $data['receipt_data']['totals']['total_incl_display'] );
		} finally {
			wp_delete_post( $order->get_id(), true );
		}
	}

	/**
	 * Test preview returns thermal data with mock data when no orders exist.
	 */
	public function test_preview_thermal_with_no_orders_uses_mock_data(): void {
		$gallery = \WCPOS\WooCommercePOS\Templates::get_gallery_templates( 'receipt' );
		$thermal = null;

		foreach ( $gallery as $t ) {
			if ( 'thermal' === ( $t['engine'] ?? '' ) ) {
				$thermal = $t;
				break;
			}
		}

		if ( ! $thermal ) {
			$this->markTestSkipped( 'No thermal gallery templates available.' );
		}

		$request  = $this->wp_rest_get_request( '/wcpos/v1/templates/' . $thermal['key'] . '/preview' );
		$response = $this->server->dispatch( $request );

		$this->assertEquals( 200, $response->get_status() );

		$data = $response->get_data();
		$this->assertEquals( 'thermal', $data['engine'] );
		$this->assertArrayNotHasKey( 'preview_html', $data );
		$this->assertArrayHasKey( 'receipt_data', $data );
		$this->assertArrayHasKey( 'paper_width', $data );
		$this->assertSame( $thermal['paper_width'] ?? null, $data['paper_width'] );
		$this->assertArrayHasKey( 'order', $data['receipt_data'] );
		$this->assertArrayHasKey( 'id', $data['receipt_data']['order'] );
		// Mock data has order id 1234.
		$this->assertEquals( 1234, $data['receipt_data']['order']['id'] );
	}

	/**
	 * Test preview resolves "latest" to the most recent POS order.
	 */
	public function test_preview_resolves_latest_order_id(): void {
		$post_id = $this->create_template( 'Preview Template' );
		update_post_meta( $post_id, '_template_engine', 'thermal' );

		$order = OrderHelper::create_order( array( 'total' => 50 ) );
		$order->set_created_via( 'woocommerce-pos' );
		$order->save();

		try {
			$request = $this->wp_rest_get_request( '/wcpos/v1/templates/' . $post_id . '/preview' );
			$request->set_param( 'order_id', 'latest' );
			$response = $this->server->dispatch( $request );

			$this->assertEquals( 200, $response->get_status() );

			$data = $response->get_data();
			$this->assertGreaterThan( 0, $data['order_id'] );
			$this->assertArrayHasKey( 'receipt_data', $data );
		} finally {
			wp_delete_post( $post_id, true );
			wp_delete_post( $order->get_id(), true );
		}
	}

	/**
	 * Test preview with "latest" falls back to sample data when no POS orders exist.
	 */
	public function test_preview_latest_falls_back_to_sample_when_no_orders(): void {
		$post_id = $this->create_template( 'Preview Template' );
		update_post_meta( $post_id, '_template_engine', 'thermal' );

		try {
			$request = $this->wp_rest_get_request( '/wcpos/v1/templates/' . $post_id . '/preview' );
			$request->set_param( 'order_id', 'latest' );
			$response = $this->server->dispatch( $request );

			$this->assertEquals( 200, $response->get_status() );

			$data = $response->get_data();
			$this->assertEquals( 0, $data['order_id'] );
			$this->assertArrayHasKey( 'receipt_data', $data );
		} finally {
			wp_delete_post( $post_id, true );
		}
	}

	// ---- DELETE tests ----

	/**
	 * Test deleting a custom template permanently removes it.
	 */
	public function test_delete_custom_template(): void {
		$post_id = $this->create_template( 'Deletable Template' );

		$request = new \WP_REST_Request( 'DELETE', '/wcpos/v1/templates/' . $post_id );
		$request->set_header( 'X-WCPOS', '1' );
		$response = $this->server->dispatch( $request );

		$this->assertEquals( 200, $response->get_status() );

		$data = $response->get_data();
		$this->assertTrue( $data['deleted'] );
		$this->assertEquals( $post_id, $data['id'] );

		// Confirm the post is actually gone.
		$this->assertNull( get_post( $post_id ) );
	}

	/**
	 * Test deleting a premade (non-virtual) template succeeds.
	 */
	public function test_delete_premade_template_succeeds(): void {
		$post_id = $this->create_template( 'Premade Template' );
		update_post_meta( $post_id, '_template_is_premade', '1' );

		$request = new \WP_REST_Request( 'DELETE', '/wcpos/v1/templates/' . $post_id );
		$request->set_header( 'X-WCPOS', '1' );
		$response = $this->server->dispatch( $request );

		$this->assertEquals( 200, $response->get_status() );

		$data = $response->get_data();
		$this->assertTrue( $data['deleted'] );
		$this->assertEquals( $post_id, $data['id'] );

		// Confirm the post is actually gone.
		$this->assertNull( get_post( $post_id ) );
	}

	/**
	 * Test deleting a nonexistent template returns 404.
	 */
	public function test_delete_nonexistent_template_returns_404(): void {
		$request = new \WP_REST_Request( 'DELETE', '/wcpos/v1/templates/999999' );
		$request->set_header( 'X-WCPOS', '1' );
		$response = $this->server->dispatch( $request );

		$this->assertEquals( 404, $response->get_status() );
	}

	// ---- Sorted order and disabled state tests ----

	/**
	 * Test get_items returns templates sorted by stored order.
	 */
	public function test_get_items_sorted_by_stored_order(): void {
		$id1 = $this->create_template( 'Template A' );
		$id2 = $this->create_template( 'Template B' );
		$id3 = $this->create_template( 'Template C' );

		// Store custom order: C, A, B.
		\WCPOS\WooCommercePOS\Templates::save_template_order(
			array( $id3, $id1, $id2 ),
			'receipt'
		);

		$request  = $this->wp_rest_get_request( '/wcpos/v1/templates' );
		$response = $this->server->dispatch( $request );

		$this->assertEquals( 200, $response->get_status() );

		$data = $response->get_data();
		$db_templates = array_values(
			array_filter(
				$data,
				function ( $t ) use ( $id1, $id2, $id3 ) {
					return \in_array( $t['id'], array( $id1, $id2, $id3 ), true );
				}
			)
		);

		$this->assertCount( 3, $db_templates );
		$this->assertEquals( $id3, $db_templates[0]['id'] );
		$this->assertEquals( $id1, $db_templates[1]['id'] );
		$this->assertEquals( $id2, $db_templates[2]['id'] );

		wp_delete_post( $id1, true );
		wp_delete_post( $id2, true );
		wp_delete_post( $id3, true );
	}

	/**
	 * Test admin get_items keeps disabled virtual templates visible.
	 *
	 * The admin list must keep inactive rows visible so users can toggle the
	 * template back on without leaving the list.
	 */
	public function test_get_items_includes_disabled_virtual_template_for_admin_list(): void {
		\WCPOS\WooCommercePOS\Templates::set_virtual_template_disabled( 'plugin-core', true );

		$request  = $this->wp_rest_get_request( '/wcpos/v1/templates' );
		$response = $this->server->dispatch( $request );

		$this->assertEquals( 200, $response->get_status() );

		$data = $response->get_data();
		$core = null;
		foreach ( $data as $t ) {
			if ( 'plugin-core' === ( $t['id'] ?? '' ) ) {
				$core = $t;
				break;
			}
		}

		$this->assertNotNull( $core, 'Disabled virtual template should remain in the admin response' );
		$this->assertFalse( $core['is_active'] );
		$this->assertTrue( $core['is_disabled'] );
	}

	/**
	 * Test runtime/store get_items excludes disabled virtual templates.
	 *
	 * Store requests still use the enabled-template pipeline so inactive
	 * templates are not returned to POS runtime consumers.
	 */
	public function test_get_items_excludes_disabled_virtual_template_for_store_list(): void {
		\WCPOS\WooCommercePOS\Templates::set_virtual_template_disabled( 'plugin-core', true );

		$request = $this->wp_rest_get_request( '/wcpos/v1/templates' );
		$request->set_param( 'store_id', 123 );
		$response = $this->server->dispatch( $request );

		$this->assertEquals( 200, $response->get_status() );

		$data = $response->get_data();
		$core = null;
		foreach ( $data as $t ) {
			if ( 'plugin-core' === ( $t['id'] ?? '' ) ) {
				$core = $t;
				break;
			}
		}

		$this->assertNull( $core, 'Disabled virtual template should not appear in store response' );
	}

	/**
	 * Test templates not in stored order are appended at end.
	 */
	public function test_templates_not_in_order_appended(): void {
		$id1 = $this->create_template( 'Ordered Template' );
		$id2 = $this->create_template( 'Unordered Template' );

		// Only id1 is in the stored order.
		\WCPOS\WooCommercePOS\Templates::save_template_order(
			array( 'plugin-core', $id1 ),
			'receipt'
		);

		$request  = $this->wp_rest_get_request( '/wcpos/v1/templates' );
		$response = $this->server->dispatch( $request );

		$data = $response->get_data();
		$ids  = array_column( $data, 'id' );

		// id1 should appear before id2.
		$pos1 = array_search( $id1, $ids, true );
		$pos2 = array_search( $id2, $ids, true );
		$this->assertNotFalse( $pos1 );
		$this->assertNotFalse( $pos2 );
		$this->assertLessThan( $pos2, $pos1 );

		wp_delete_post( $id1, true );
		wp_delete_post( $id2, true );
	}

	// ---- UUID tests ----

	/**
	 * Test database template response includes a valid UUID v4.
	 */
	public function test_database_template_has_uuid(): void {
		$post_id = $this->create_template( 'UUID Test Template' );

		$request  = $this->wp_rest_get_request( '/wcpos/v1/templates/' . $post_id );
		$response = $this->server->dispatch( $request );

		$this->assertEquals( 200, $response->get_status() );

		$data = $response->get_data();
		$this->assertArrayHasKey( 'uuid', $data );
		$this->assertTrue( \Ramsey\Uuid\Uuid::isValid( $data['uuid'] ) );
		$this->assertEquals( 4, \Ramsey\Uuid\Uuid::fromString( $data['uuid'] )->getVersion() );

		wp_delete_post( $post_id, true );
	}

	/**
	 * Test database template UUID is persisted and stable across requests.
	 */
	public function test_database_template_uuid_is_stable(): void {
		$post_id = $this->create_template( 'Stable UUID Template' );

		$request1  = $this->wp_rest_get_request( '/wcpos/v1/templates/' . $post_id );
		$response1 = $this->server->dispatch( $request1 );
		$uuid1     = $response1->get_data()['uuid'];

		$request2  = $this->wp_rest_get_request( '/wcpos/v1/templates/' . $post_id );
		$response2 = $this->server->dispatch( $request2 );
		$uuid2     = $response2->get_data()['uuid'];

		$this->assertEquals( $uuid1, $uuid2 );

		wp_delete_post( $post_id, true );
	}

	/**
	 * Test different database templates get different UUIDs.
	 */
	public function test_database_templates_have_unique_uuids(): void {
		$post_id1 = $this->create_template( 'UUID Unique Template 1' );
		$post_id2 = $this->create_template( 'UUID Unique Template 2' );

		$request1  = $this->wp_rest_get_request( '/wcpos/v1/templates/' . $post_id1 );
		$response1 = $this->server->dispatch( $request1 );

		$request2  = $this->wp_rest_get_request( '/wcpos/v1/templates/' . $post_id2 );
		$response2 = $this->server->dispatch( $request2 );

		$this->assertNotEquals( $response1->get_data()['uuid'], $response2->get_data()['uuid'] );

		wp_delete_post( $post_id1, true );
		wp_delete_post( $post_id2, true );
	}

	/**
	 * Test virtual template response includes a valid UUID v5.
	 */
	public function test_virtual_template_has_uuid(): void {
		$request  = $this->wp_rest_get_request( '/wcpos/v1/templates/plugin-core' );
		$response = $this->server->dispatch( $request );

		$this->assertEquals( 200, $response->get_status() );

		$data = $response->get_data();
		$this->assertArrayHasKey( 'uuid', $data );
		$this->assertTrue( \Ramsey\Uuid\Uuid::isValid( $data['uuid'] ) );
		$this->assertEquals( 5, \Ramsey\Uuid\Uuid::fromString( $data['uuid'] )->getVersion() );
	}

	/**
	 * Test virtual template UUID is deterministic (same ID always gives same UUID).
	 */
	public function test_virtual_template_uuid_is_deterministic(): void {
		$request1  = $this->wp_rest_get_request( '/wcpos/v1/templates/plugin-core' );
		$response1 = $this->server->dispatch( $request1 );

		$this->assertEquals( 200, $response1->get_status() );

		$request2  = $this->wp_rest_get_request( '/wcpos/v1/templates/plugin-core' );
		$response2 = $this->server->dispatch( $request2 );

		$this->assertEquals( $response1->get_data()['uuid'], $response2->get_data()['uuid'] );
	}

	/**
	 * Test templates listing includes UUID for every template.
	 */
	public function test_get_items_includes_uuid_for_all_templates(): void {
		$post_id = $this->create_template( 'UUID Listing Template' );

		$request  = $this->wp_rest_get_request( '/wcpos/v1/templates' );
		$response = $this->server->dispatch( $request );

		$this->assertEquals( 200, $response->get_status() );

		$data = $response->get_data();
		foreach ( $data as $template ) {
			$this->assertArrayHasKey( 'uuid', $template, "Template '{$template['id']}' missing uuid" );
			$this->assertTrue(
				\Ramsey\Uuid\Uuid::isValid( $template['uuid'] ),
				"Template '{$template['id']}' has invalid uuid: {$template['uuid']}"
			);
		}

		wp_delete_post( $post_id, true );
	}

	// ---- Gallery listing tests ----

	/**
	 * Test gallery endpoint returns premade templates.
	 */
	public function test_gallery_endpoint_returns_premade_templates(): void {
		$request  = $this->wp_rest_get_request( '/wcpos/v2/templates/gallery' );
		$response = $this->server->dispatch( $request );

		$this->assertEquals( 200, $response->get_status() );

		$data = $response->get_data();
		$this->assertIsArray( $data );

		if ( ! empty( $data ) ) {
			$keys = array_column( $data, 'key' );
			$this->assertContains( 'standard-receipt', $keys );

			// Verify content_file is stripped from the response.
			foreach ( $data as $template ) {
				$this->assertArrayNotHasKey( 'content_file', $template );
			}
		}
	}

	/**
	 * Test gallery includes both RTL templates with direction="rtl".
	 */
	public function test_gallery_includes_rtl_templates(): void {
		$request  = $this->wp_rest_get_request( '/wcpos/v2/templates/gallery' );
		$response = $this->server->dispatch( $request );

		$this->assertEquals( 200, $response->get_status() );

		$data = $response->get_data();
		$this->assertIsArray( $data );

		$by_key = array();
		foreach ( $data as $template ) {
			$by_key[ $template['key'] ] = $template;
		}

		$this->assertArrayHasKey( 'standard-receipt-rtl', $by_key );
		$this->assertArrayHasKey( 'thermal-simple-80mm-rtl', $by_key );
		$this->assertEquals( 'rtl', $by_key['standard-receipt-rtl']['direction'] );
		$this->assertEquals( 'rtl', $by_key['thermal-simple-80mm-rtl']['direction'] );
	}

	/**
	 * Test legacy gallery templates default to direction="ltr".
	 */
	public function test_gallery_legacy_templates_default_to_ltr_direction(): void {
		$request  = $this->wp_rest_get_request( '/wcpos/v2/templates/gallery' );
		$response = $this->server->dispatch( $request );

		$this->assertEquals( 200, $response->get_status() );

		$data = $response->get_data();
		$this->assertIsArray( $data );

		$standard_receipt = null;
		foreach ( $data as $template ) {
			if ( 'standard-receipt' === $template['key'] ) {
				$standard_receipt = $template;
				break;
			}
		}

		$this->assertNotNull( $standard_receipt );
		$this->assertEquals( 'ltr', $standard_receipt['direction'] );
	}
}
