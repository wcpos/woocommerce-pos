<?php
/**
 * The upgrade's capability grant is per site on a network.
 *
 * @package WCPOS\WooCommercePOS\Tests
 */

namespace WCPOS\WooCommercePOS\Tests;

use WCPOS\WooCommercePOS\Activator;
use WCPOS\WooCommercePOS\Services\Sale_Action_Guard;
use WP_UnitTestCase;

/**
 * A 2.1 to 2.2 upgrade grants the sale-action capabilities on the site it runs on, and only there.
 *
 * @group multisite
 * @expectedDeprecated wpmu_new_blog
 */
class Test_Activator_Role_Grant_Multisite extends WP_UnitTestCase {
	/** Last synced role capability names, with the `_introduced` marker. */
	private const ROLE_CAPS_SYNCED_OPTION = 'woocommerce_pos_role_caps_synced';

	/** Role capabilities fingerprint option key. */
	private const ROLE_CAPS_FINGERPRINT_OPTION = 'woocommerce_pos_role_caps_fingerprint';

	/** The four sale-action capabilities (roadmap#626). */
	private const SALE_ACTION_CAPS = array(
		Sale_Action_Guard::VOID,
		Sale_Action_Guard::REFUND,
		Sale_Action_Guard::REOPEN,
		Sale_Action_Guard::ORDER_STATUS,
	);

	/**
	 * Second site created by the test.
	 *
	 * @var int
	 */
	private $site_id = 0;

	/** Leave the main site current, drop the second site, and reset role and option state. */
	public function tearDown(): void {
		while ( ms_is_switched() ) {
			restore_current_blog();
		}
		if ( $this->site_id ) {
			wpmu_delete_blog( $this->site_id, true );
		}
		delete_option( self::ROLE_CAPS_FINGERPRINT_OPTION );
		delete_option( self::ROLE_CAPS_SYNCED_OPTION );
		unset( $GLOBALS['wp_user_roles'] );
		global $wp_roles;
		$wp_roles = new \WP_Roles(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- restoring role state after capability tests.
		parent::tearDown();
	}

	/** Upgrading site 1 leaves site 2 ungranted until site 2 upgrades too. */
	public function test_version_upgrade_grants_sale_action_caps_only_on_the_upgraded_site(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Needs a network: run with .phpunit.multisite.xml.dist.' );
		}

		// Arrange: two sites, each a 2.1 install.
		$this->site_id = self::factory()->blog->create();
		$main_id       = get_current_blog_id();
		$activator     = new Activator();
		$this->arrange_two_point_one_install( $activator );
		switch_to_blog( $this->site_id );
		$this->arrange_two_point_one_install( $activator );
		restore_current_blog();

		// Act: upgrade site 1 only.
		$activator->single_activate( false, false );

		// Assert: site 1 holds and records the four capabilities.
		$this->assertSame( $main_id, get_current_blog_id() );
		$this->assert_site_grant( true );

		// Assert: site 2 neither holds nor records them yet.
		switch_to_blog( $this->site_id );
		$this->assert_site_grant( false );

		// Act: upgrade site 2.
		$activator->single_activate( false, false );

		// Assert: site 2 now holds and records them.
		$this->assert_site_grant( true );
		restore_current_blog();
	}

	/**
	 * Assert the current site's cashier holds the four sale-action capabilities and its marker
	 * records them, or that neither does.
	 *
	 * @param bool $granted Whether the grant is expected on the current site.
	 */
	private function assert_site_grant( bool $granted ): void {
		$marker = get_option( self::ROLE_CAPS_SYNCED_OPTION )['_introduced'];
		foreach ( self::SALE_ACTION_CAPS as $capability ) {
			$label = 'site ' . get_current_blog_id() . ': ' . $capability;
			$this->assertSame( $granted, get_role( 'cashier' )->has_cap( $capability ), $label );
			$this->assertSame( $granted, isset( $marker[ $capability ] ), $label );
		}
	}

	/**
	 * A 2.1 site on the current blog: roles synced, with no grants or markers yet for the 2.2.0
	 * capabilities. The minimal arrangement of Test_Activator::arrange_two_point_one_install().
	 *
	 * @param Activator $activator Activator.
	 */
	private function arrange_two_point_one_install( Activator $activator ): void {
		$activator->single_activate( false );
		$synced   = get_option( self::ROLE_CAPS_SYNCED_OPTION );
		$new_caps = array_keys( $synced['_introduced'], '2.2.0', true );
		foreach ( $new_caps as $capability ) {
			unset( $synced['_introduced'][ $capability ] );
		}
		foreach ( array( 'administrator', 'shop_manager', 'cashier' ) as $role ) {
			// A new site may lack WooCommerce's shop_manager role, so its snapshot may hold only the marker.
			foreach ( get_role( $role ) ? $new_caps : array() as $capability ) {
				get_role( $role )->remove_cap( $capability );
			}
			if ( isset( $synced[ $role ] ) ) {
				$synced[ $role ] = array_values( array_diff( $synced[ $role ], $new_caps ) );
			}
		}
		update_option( self::ROLE_CAPS_SYNCED_OPTION, $synced );
		update_option( self::ROLE_CAPS_FINGERPRINT_OPTION, 'stale' );
		foreach ( self::SALE_ACTION_CAPS as $capability ) {
			$this->assertContains( $capability, $new_caps );
			$this->assertFalse( get_role( 'cashier' )->has_cap( $capability ), $capability );
		}
	}
}
