<?php
/**
 * The direct-user grant of an introduced capability on a network.
 *
 * @package WCPOS\WooCommercePOS\Tests
 */

namespace WCPOS\WooCommercePOS\Tests;

use WCPOS\WooCommercePOS\Activator;
use WCPOS\WooCommercePOS\Services\Permission_Registry;
use WP_UnitTestCase;

/**
 * Each site grants an introduced capability only to its own direct holders.
 *
 * @group multisite
 * @expectedDeprecated wpmu_new_blog
 */
class Test_Activator_Direct_Grant_Multisite extends WP_UnitTestCase {
	/** Drop the test capability. */
	public function tearDown(): void {
		Permission_Registry::reset_test_entries();
		parent::tearDown();
	}

	/** Each site grants a user only the access that user holds directly on that site, and records it in its own marker. */
	public function test_direct_grant_upgrade_on_each_site_grants_only_where_the_user_holds_pos_access(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Needs a network: run with .phpunit.multisite.xml.dist.' );
		}

		// Arrange.
		$site1     = get_current_blog_id();
		$site2     = self::factory()->blog->create();
		$user_id   = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$activator = new Activator();
		add_user_to_blog( $site2, $user_id, 'subscriber' );
		foreach ( array( $site1, $site2 ) as $site ) {
			switch_to_blog( $site );
			$activator->single_activate( false );
			restore_current_blog();
		}
		switch_to_blog( $site2 );
		( new \WP_User( $user_id ) )->add_cap( 'access_woocommerce_pos' );
		restore_current_blog();
		Permission_Registry::add_test_entry( array( 'capability' => 'wcpos_test_network_cap' ) );

		// Act.
		foreach ( array( $site1, $site2 ) as $site ) {
			switch_to_blog( $site );
			update_option( 'woocommerce_pos_role_caps_fingerprint', 'stale' );
			$activator->single_activate( false, false );
			restore_current_blog();
		}

		// Assert.
		$this->assertFalse( ( new \WP_User( $user_id, '', $site1 ) )->has_cap( 'wcpos_test_network_cap' ) );
		$this->assertTrue( ( new \WP_User( $user_id, '', $site2 ) )->has_cap( 'wcpos_test_network_cap' ) );
		foreach ( array( $site1, $site2 ) as $site ) {
			$this->assertSame( '2.1.0', get_blog_option( $site, 'woocommerce_pos_role_caps_synced' )['_introduced']['wcpos_test_network_cap'], (string) $site );
		}
	}

	/** A site that loses the upgrade lock shows its pending grant on itself only, never on another site. */
	public function test_upgrade_lock_loser_overlay_leaves_another_sites_capabilities_alone(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Needs a network: run with .phpunit.multisite.xml.dist.' );
		}

		// Arrange: the user holds POS access directly on both sites.
		remove_all_actions( 'init' );
		$site1     = get_current_blog_id();
		$site2     = self::factory()->blog->create();
		$user_id   = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$activator = new Activator();
		add_user_to_blog( $site2, $user_id, 'subscriber' );
		foreach ( array( $site1, $site2 ) as $site ) {
			switch_to_blog( $site );
			$activator->single_activate( false );
			( new \WP_User( $user_id ) )->add_cap( 'access_woocommerce_pos' );
			restore_current_blog();
		}
		Permission_Registry::add_test_entry( array( 'capability' => 'wcpos_test_cross_site_cap' ) );

		// Arrange: site 2 grants the capability, then the owner removes it there.
		switch_to_blog( $site2 );
		update_option( 'woocommerce_pos_role_caps_fingerprint', 'stale' );
		$activator->single_activate( false, false );
		$granted = user_can( $user_id, 'wcpos_test_cross_site_cap' );
		( new \WP_User( $user_id ) )->remove_cap( 'wcpos_test_cross_site_cap' );
		restore_current_blog();

		// Act: site 1 loses the lock with the capability pending.
		update_option( 'woocommerce_pos_role_caps_fingerprint', 'stale' );
		update_option( 'woocommerce_pos_db_version', '1.10.0' );
		update_option( 'woocommerce_pos_db_upgrade_lock.lock', time(), false );
		$version_check = ( new \ReflectionClass( $activator ) )->getMethod( 'version_check' );
		wcpos_tests_reflection_access( $version_check );
		$version_check->invoke( $activator );

		// Assert.
		$this->assertTrue( $granted );
		$this->assertTrue( user_can( $user_id, 'wcpos_test_cross_site_cap' ) );
		$this->assertFalse( user_can_for_site( $user_id, $site2, 'wcpos_test_cross_site_cap' ) );
	}

	/** A lock loser shows its pending grant to a user built for this site, never to one built for another site without switching. */
	public function test_upgrade_lock_loser_overlay_skips_a_user_built_for_another_site_without_switching(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Needs a network: run with .phpunit.multisite.xml.dist.' );
		}

		// Arrange: the user is a cashier on both sites.
		remove_all_actions( 'init' );
		$site1     = get_current_blog_id();
		$site2     = self::factory()->blog->create();
		$activator = new Activator();
		foreach ( array( $site1, $site2 ) as $site ) {
			switch_to_blog( $site );
			$activator->single_activate( false );
			restore_current_blog();
		}
		$user_id = self::factory()->user->create( array( 'role' => 'cashier' ) );
		add_user_to_blog( $site2, $user_id, 'cashier' );
		Permission_Registry::add_test_entry( array( 'capability' => 'wcpos_test_unswitched_cap' ) );

		// Arrange: site 2 grants the capability to its cashier role, then the owner removes it there.
		switch_to_blog( $site2 );
		update_option( 'woocommerce_pos_role_caps_fingerprint', 'stale' );
		$activator->single_activate( false, false );
		get_role( 'cashier' )->remove_cap( 'wcpos_test_unswitched_cap' );
		restore_current_blog();

		// Act: site 1 loses the lock with the capability pending.
		update_option( 'woocommerce_pos_role_caps_fingerprint', 'stale' );
		update_option( 'woocommerce_pos_db_version', '1.10.0' );
		update_option( 'woocommerce_pos_db_upgrade_lock.lock', time(), false );
		$version_check = ( new \ReflectionClass( $activator ) )->getMethod( 'version_check' );
		wcpos_tests_reflection_access( $version_check );
		$version_check->invoke( $activator );

		// Assert.
		$this->assertFalse( user_can_for_site( $user_id, $site2, 'wcpos_test_unswitched_cap' ) );
		$this->assertFalse( ( new \WP_User( $user_id, '', $site2 ) )->has_cap( 'wcpos_test_unswitched_cap' ) );
		$this->assertTrue( ( new \WP_User( $user_id ) )->has_cap( 'wcpos_test_unswitched_cap' ) );
	}
}
