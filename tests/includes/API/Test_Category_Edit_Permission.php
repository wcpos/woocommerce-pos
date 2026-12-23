<?php
/**
 * Tests for the "Manage categories" Access row on category writes.
 *
 * WooCommerce checks manage_product_terms for a category read and
 * edit_product_terms for create and edit, so the row grants both (#2989).
 * The rows dispatch on wc/v3, the lane the app writes categories to.
 *
 * @package WCPOS\WooCommercePOS\Tests\API
 */

namespace WCPOS\WooCommercePOS\Tests\API;

use WCPOS\WooCommercePOS\Services\Permission_Registry;
use WCPOS\WooCommercePOS\Services\Settings\Access_Section;

/**
 * Test_Category_Edit_Permission class.
 *
 * @internal
 *
 * @coversNothing
 */
class Test_Category_Edit_Permission extends WCPOS_REST_Unit_Test_Case {
	/**
	 * Cashier user ID, holding the plugin's default cashier role.
	 *
	 * @var int
	 */
	private $cashier;

	/**
	 * Category term ID.
	 *
	 * @var int
	 */
	private $category;

	/**
	 * Create a default cashier and a category.
	 */
	public function setUp(): void {
		parent::setUp();
		$this->cashier  = $this->factory->user->create( array( 'role' => 'cashier' ) );
		$this->category = (int) wp_insert_term( 'Snacks', 'product_cat' )['term_id'];
	}

	/**
	 * Restore the role objects after a test that wrote Access.
	 *
	 * Access_Section::write() edits the in-memory $wp_roles and the wp_user_roles
	 * option. The rollback restores only the option row, and the runtime cache
	 * keeps the written value until the next setUp, so the roles are rebuilt
	 * after the rollback from a flushed cache.
	 */
	public function tearDown(): void {
		wp_delete_user( $this->cashier );
		parent::tearDown();
		self::flush_cache();
		unset( $GLOBALS['wp_user_roles'] );
		global $wp_roles;
		$wp_roles = new \WP_Roles(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- restoring role state after capability-mutation tests.
	}

	/**
	 * Send a rename of the category as the current user.
	 *
	 * @return \WP_REST_Response
	 */
	private function rename_category() {
		$request = $this->wp_rest_post_request( '/wc/v3/products/categories/' . $this->category );
		$request->set_method( 'PUT' );
		$request->set_body_params( array( 'name' => 'Crisps' ) );
		return $this->server->dispatch( $request );
	}

	/** A default cashier renames a category: WooCommerce checks edit_product_terms. */
	public function test_cashier_with_manage_categories_can_edit_a_category(): void {
		// Arrange.
		wp_set_current_user( $this->cashier );

		// Act.
		$response = $this->rename_category();

		// Assert.
		$this->assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$this->assertSame( 'Crisps', get_term( $this->category, 'product_cat' )->name );
	}

	/** A default cashier creates a category: WooCommerce checks edit_product_terms. */
	public function test_cashier_with_manage_categories_can_create_a_category(): void {
		// Arrange.
		wp_set_current_user( $this->cashier );
		$request = $this->wp_rest_post_request( '/wc/v3/products/categories' );
		$request->set_body_params( array( 'name' => 'Drinks' ) );

		// Act.
		$response = $this->server->dispatch( $request );

		// Assert.
		$this->assertSame( 201, $response->get_status(), wp_json_encode( $response->get_data() ) );
	}

	/** Delete stays out of the row, so a default cashier cannot delete a category. */
	public function test_cashier_with_manage_categories_cannot_delete_a_category(): void {
		// Arrange.
		wp_set_current_user( $this->cashier );
		$request = $this->wp_rest_post_request( '/wc/v3/products/categories/' . $this->category );
		$request->set_method( 'DELETE' );
		$request->set_query_params( array( 'force' => true ) );

		// Act.
		$response = $this->server->dispatch( $request );

		// Assert.
		$this->assertSame( 403, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$this->assertInstanceOf( \WP_Term::class, get_term( $this->category, 'product_cat' ) );
	}

	/** Turning the row off in Access removes category edit from the role. */
	public function test_access_write_turning_manage_categories_off_removes_category_edit(): void {
		// Arrange: switch off every capability the row carries, as the Access screen does.
		$rows = array_column( Permission_Registry::access_screen()['rows'], null, 'id' );
		wp_set_current_user( $this->user );
		( new Access_Section() )->write(
			array(
				'cashier' => array(
					'capabilities' => array(
						'wc' => array_fill_keys( $rows['manage_categories']['capabilities'], false ),
					),
				),
			)
		);
		wp_set_current_user( $this->cashier );

		// Act.
		$response = $this->rename_category();

		// Assert.
		$this->assertSame( 403, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$this->assertFalse( get_role( 'cashier' )->has_cap( 'manage_product_terms' ) );
		$this->assertFalse( get_role( 'cashier' )->has_cap( 'edit_product_terms' ) );
	}
}
