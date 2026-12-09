<?php
/**
 * Core /wp/v2/users withholds other users' email from a POS-token cashier without
 * view_woocommerce_pos_customer_details (#2980), and leaves every other auth alone.
 *
 * @package WCPOS\WooCommercePOS\Tests\API
 */

namespace WCPOS\WooCommercePOS\Tests\API;

require_once __DIR__ . '/../../Helpers/Withheld_Fields_Walk.php';

use WCPOS\WooCommercePOS\Tests\Helpers\Withheld_Fields_Walk;
use WCPOS\WooCommercePOS\Tests\Sync\Sync_REST_Store_Test_Case;
use WP_REST_Request;

/**
 * Reads, searches and orders /wp/v2/users as the app's token and as a cookie session.
 */
class Test_Withheld_Customer_Details_Wp_Users extends Sync_REST_Store_Test_Case {
	use Withheld_Fields_Walk;

	/** The roadmap 633 customer. */
	public function setUp(): void {
		parent::setUp();
		$this->create_contact_customer();
	}

	/** Restore auth and roles. */
	public function tearDown(): void {
		$this->restore_withheld_state();
		parent::tearDown();
	}

	/** Edit context serves no customer email to the restricted cashier, single or listed. */
	public function test_wp_users_restricted_token_edit_context_has_no_email(): void {
		// Arrange.
		$cashier = $this->contact_restricted_cashier();
		$this->sign_in_with_token( $cashier );
		// Act.
		list( $status, $body )           = $this->serve( $this->users_request( '/wp/v2/users/' . $this->ids['customer'], array( 'context' => 'edit' ) ) );
		list( $list_status, $list_body ) = $this->serve( $this->users_request( '/wp/v2/users', array( 'context' => 'edit' ) ) );
		// Assert.
		$this->assertSame( 200, $status, wp_json_encode( $body ) );
		$this->assertSame( 'walk633', $body['username'] );
		$this->assertArrayNotHasKey( 'email', $body );
		$this->assertSame( 200, $list_status, wp_json_encode( $list_body ) );
		$this->assertContains( $this->ids['customer'], array_column( $list_body, 'id' ) );
		$this->assertSame( array(), $this->ids_with_email( $list_body, $cashier ) );
	}

	/** Search keeps working by name, but never matches by email. */
	public function test_wp_users_restricted_token_search_does_not_match_email(): void {
		// Arrange.
		$this->sign_in_with_token( $this->contact_restricted_cashier() );
		// Act.
		$exact  = $this->user_ids( array( 'search' => 'walk633@example.test' ) );
		$prefix = $this->user_ids( array( 'search' => 'walk633@' ) );
		$login  = $this->user_ids( array( 'search' => 'walk633' ) );
		$column = $this->user_ids(
			array(
				'search'         => 'example.test',
				'search_columns' => array( 'email' ),
			)
		);
		// Assert.
		$this->assertSame( array(), $exact );
		$this->assertSame( array(), $prefix );
		$this->assertSame( array( $this->ids['customer'] ), $login );
		$this->assertSame( array(), $column );
	}

	/** A name containing "@" is still found: withholding the email column leaves name search working. */
	public function test_wp_users_restricted_token_search_finds_at_sign_in_display_name(): void {
		// Arrange.
		$shop = self::factory()->user->create(
			array(
				'role'         => 'customer',
				'user_login'   => 'shopcorner',
				'display_name' => 'Shop@Corner',
				'user_email'   => 'owner@elsewhere.test',
			)
		);
		$this->sign_in_with_token( $this->contact_restricted_cashier() );
		// Act.
		$ids = $this->user_ids( array( 'search' => 'Shop@Corner' ) );
		// Assert.
		$this->assertSame( array( $shop ), $ids );
	}

	/** Ordering by email is ignored: the order is the default order by name. */
	public function test_wp_users_restricted_token_orderby_email_falls_back_to_name(): void {
		// Arrange.
		$first  = $this->named_customer( 'Aaron Order', 'zz-order@example.test' );
		$second = $this->named_customer( 'Zoe Order', 'aa-order@example.test' );
		$this->sign_in_with_token( $this->contact_restricted_cashier() );
		// Act.
		$by_email = $this->user_ids( array( 'orderby' => 'email' ) );
		$default  = $this->user_ids( array() );
		// Assert.
		$this->assertSame( $default, $by_email );
		$this->assertLessThan( array_search( $second, $by_email, true ), array_search( $first, $by_email, true ) );
	}

	/** The include, slug and roles listings carry no other user's email; who=authors is refused. */
	public function test_wp_users_restricted_token_listings_have_no_email(): void {
		// Arrange.
		$cashier = $this->contact_restricted_cashier();
		$this->sign_in_with_token( $cashier );
		$queries = array(
			'include' => array( 'include' => array( $this->ids['customer'] ) ),
			'slug'    => array( 'slug' => array( 'walk633' ) ),
			'roles'   => array( 'roles' => array( 'customer' ) ),
		);
		foreach ( $queries as $label => $query ) {
			// Act.
			list( $status, $body ) = $this->serve( $this->users_request( '/wp/v2/users', $query + array( 'context' => 'edit' ) ) );
			// Assert.
			$this->assertSame( 200, $status, $label . ' ' . wp_json_encode( $body ) );
			$this->assertContains( $this->ids['customer'], array_column( $body, 'id' ), $label );
			$this->assertSame( array(), $this->ids_with_email( $body, $cashier ), $label );
		}
		// Core refuses who=authors to a cashier, who edits no post type that has authors.
		list( $status, $body ) = $this->serve( $this->users_request( '/wp/v2/users', array( 'who' => 'authors' ) ) );
		$this->assertSame( 403, $status );
		$this->assertSame( 'rest_forbidden_who', $body['code'] );
	}

	/** A post embedding the customer as its author carries no contact. */
	public function test_wp_users_restricted_token_embedded_author_has_no_email(): void {
		// Arrange.
		$post = self::factory()->post->create(
			array(
				'post_author' => $this->ids['customer'],
				'post_status' => 'publish',
			)
		);
		$this->sign_in_with_token( $this->contact_restricted_cashier() );
		// Act.
		list( $status, $body ) = $this->serve( new WP_REST_Request( 'GET', '/wp/v2/posts/' . $post ), true );
		// Assert.
		$this->assertSame( 200, $status, wp_json_encode( $body ) );
		$this->assertSame( $this->ids['customer'], $body['_embedded']['author'][0]['id'] );
		$this->assertArrayNotHasKey( 'email', $body['_embedded']['author'][0] );
		$this->assertSame( array(), $this->contact_paths( $body ) );
	}

	/** The cashier's own record keeps their own email. */
	public function test_wp_users_restricted_token_me_keeps_own_email(): void {
		// Arrange.
		$cashier = $this->contact_restricted_cashier();
		$this->sign_in_with_token( $cashier );
		// Act.
		list( $status, $body ) = $this->serve( $this->users_request( '/wp/v2/users/me', array( 'context' => 'edit' ) ) );
		// Assert.
		$this->assertSame( 200, $status, wp_json_encode( $body ) );
		$this->assertSame( get_userdata( $cashier )->user_email, $body['email'] );
	}

	/** A cashier holding the permission still sees and searches the customer's email. */
	public function test_wp_users_granted_token_sees_email(): void {
		// Arrange.
		$cashier = self::factory()->user->create( array( 'role' => 'cashier' ) );
		get_userdata( $cashier )->add_cap( 'view_woocommerce_pos_customer_details' );
		$this->assertTrue( user_can( $cashier, 'view_woocommerce_pos_customer_details' ) );
		$this->sign_in_with_token( $cashier );
		// Act.
		list( $status, $body ) = $this->serve( $this->users_request( '/wp/v2/users/' . $this->ids['customer'], array( 'context' => 'edit' ) ) );
		$found                 = $this->user_ids( array( 'search' => 'walk633@example.test' ) );
		// Assert.
		$this->assertSame( 200, $status, wp_json_encode( $body ) );
		$this->assertSame( 'walk633@example.test', $body['email'] ?? null );
		$this->assertSame( array( $this->ids['customer'] ), $found );
	}

	/** Cookie sessions keep core's behaviour: the admin and the same cashier read and search email. */
	public function test_wp_users_cookie_sessions_keep_email(): void {
		// Arrange.
		$first   = $this->named_customer( 'Aaron Order', 'zz-order@example.test' );
		$second  = $this->named_customer( 'Zoe Order', 'aa-order@example.test' );
		$cashier = $this->contact_restricted_cashier();
		// A POS-token request first, so the users filters are live when the cookie requests run.
		$this->sign_in_with_token( $cashier );
		$this->assertSame( array(), $this->user_ids( array( 'search' => 'walk633@' ) ) );
		foreach ( array( $this->user, $cashier ) as $user_id ) {
			$this->sign_in_with_cookie( $user_id );
			// Act.
			list( $status, $body ) = $this->serve( $this->users_request( '/wp/v2/users/' . $this->ids['customer'], array( 'context' => 'edit' ) ) );
			$found                 = $this->user_ids( array( 'search' => 'walk633@' ) );
			$by_email              = $this->user_ids( array( 'orderby' => 'email' ) );
			// Assert.
			$this->assertSame( 200, $status, wp_json_encode( $body ) );
			$this->assertSame( 'walk633@example.test', $body['email'] ?? null, 'user ' . $user_id );
			$this->assertSame( array( $this->ids['customer'] ), $found, 'user ' . $user_id );
			$this->assertLessThan( array_search( $first, $by_email, true ), array_search( $second, $by_email, true ), 'user ' . $user_id );
		}
	}

	/**
	 * A plain GET on a users route, as a client sends it: no WCPOS header.
	 *
	 * @param string $path  Route.
	 * @param array  $query Query parameters.
	 */
	private function users_request( string $path, array $query ): WP_REST_Request {
		$request = new WP_REST_Request( 'GET', $path );
		$request->set_query_params( $query );
		return $request;
	}

	/**
	 * Ids /wp/v2/users lists for a query, in the order served.
	 *
	 * @param array $query Query parameters.
	 * @return int[]
	 */
	private function user_ids( array $query ): array {
		list( $status, $body ) = $this->serve( $this->users_request( '/wp/v2/users', $query ) );
		$this->assertSame( 200, $status, wp_json_encode( $body ) );
		return array_column( $body, 'id' );
	}

	/**
	 * Ids of listed users that carry an `email` key, other than $self.
	 *
	 * @param array $body Listed users.
	 * @param int   $self The requester, whose own email may be listed.
	 * @return int[]
	 */
	private function ids_with_email( array $body, int $self = 0 ): array {
		$ids = array();
		foreach ( $body as $user ) {
			if ( array_key_exists( 'email', $user ) && $self !== $user['id'] ) {
				$ids[] = $user['id'];
			}
		}
		return $ids;
	}

	/**
	 * A customer whose name and email sort in opposite orders.
	 *
	 * @param string $name  Display name.
	 * @param string $email Email.
	 */
	private function named_customer( string $name, string $email ): int {
		return self::factory()->user->create(
			array(
				'role'         => 'customer',
				'display_name' => $name,
				'user_email'   => $email,
			)
		);
	}
}
