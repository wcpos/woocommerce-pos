<?php
/**
 * The offline PIN verifier in the login payload (roadmap#634).
 *
 * @package WCPOS\WooCommercePOS\Tests\Services
 */

namespace WCPOS\WooCommercePOS\Tests\Services;

use WCPOS\WooCommercePOS\Services\Auth;
use WCPOS\WooCommercePOS\Services\Cashier_Pin;
use WP_UnitTestCase;
use WP_User;

/**
 * Auth::get_user_data() carries pin_verifier.
 *
 * @covers \WCPOS\WooCommercePOS\Services\Auth::get_user_data
 */
class Test_Auth_Pin_Verifier extends WP_UnitTestCase {
	/**
	 * Administrator who sets PINs.
	 *
	 * @var int
	 */
	private $admin;

	/** An administrator to set PINs. */
	public function setUp(): void {
		parent::setUp();
		Cashier_Pin::set_released_for_tests( true );
		$this->admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
	}

	/** Put the release switch back. */
	public function tearDown(): void {
		Cashier_Pin::set_released_for_tests( null );
		parent::tearDown();
	}

	/** A store override cannot expose an existing verifier before release. */
	public function test_user_data_pin_verifier_null_while_unreleased_even_when_the_store_reports_pins_on(): void {
		Cashier_Pin::set_released_for_tests( false );
		$cashier = $this->cashier();
		Cashier_Pin::set( $cashier->ID, '2468', $this->admin );
		$enable_pins = static function ( $settings ) {
			$settings['till_cashier_pins'] = true;
			return $settings;
		};
		add_filter( 'wcpos_checkout_settings', $enable_pins );
		try {
			$this->assertTrue( wcpos_get_store()->get_cashier_pins() );
			$this->assertNotNull( Cashier_Pin::verifier( $cashier->ID ) );

			$data = Auth::instance()->get_user_data( $cashier );

			$this->assertArrayHasKey( 'pin_verifier', $data );
			$this->assertNull( $data['pin_verifier'] );
		} finally {
			remove_filter( 'wcpos_checkout_settings', $enable_pins );
		}
	}

	/** No PIN, or PINs off for every store: the key is present and null. */
	public function test_user_data_pin_verifier_null_without_pin_or_feature(): void {
		$cashier = $this->cashier();

		$this->set_cashier_pins( true );
		$data = Auth::instance()->get_user_data( $cashier );
		$this->assertArrayHasKey( 'pin_verifier', $data );
		$this->assertNull( $data['pin_verifier'] );

		Cashier_Pin::set( $cashier->ID, '2468', $this->admin );
		$this->set_cashier_pins( false );
		$data = Auth::instance()->get_user_data( $cashier );
		$this->assertArrayHasKey( 'pin_verifier', $data );
		$this->assertNull( $data['pin_verifier'] );
	}

	/** A PIN and PINs on: the record's verifier. */
	public function test_user_data_pin_verifier_matches_record_when_feature_on(): void {
		$cashier = $this->cashier();
		Cashier_Pin::set( $cashier->ID, '2468', $this->admin );
		$this->set_cashier_pins( true );

		$data = Auth::instance()->get_user_data( $cashier );

		$this->assertNotNull( Cashier_Pin::verifier( $cashier->ID ) );
		$this->assertSame( Cashier_Pin::verifier( $cashier->ID ), $data['pin_verifier'] );
	}

	/** A's payload never carries B's verifier. */
	public function test_pin_verifier_only_in_own_payload(): void {
		$a = $this->cashier();
		$b = $this->cashier();
		Cashier_Pin::set( $b->ID, '2468', $this->admin );
		$this->set_cashier_pins( true );
		$record = get_user_meta( $b->ID, Cashier_Pin::META_KEY, true );

		$data = Auth::instance()->get_user_data( $a );

		$this->assertArrayHasKey( 'pin_verifier', $data );
		$this->assertNull( $data['pin_verifier'] );
		$json = (string) wp_json_encode( $data );
		$this->assertStringNotContainsString( $record['salt'], $json );
		$this->assertStringNotContainsString( $record['hash'], $json );
	}

	/** A POS cashier. */
	private function cashier(): WP_User {
		$user = self::factory()->user->create_and_get( array( 'role' => 'subscriber' ) );
		$user->add_cap( 'access_woocommerce_pos' );
		$user->add_cap( 'publish_shop_orders' );

		return $user;
	}

	/**
	 * Switch Cashier PINs on the Free store.
	 *
	 * @param bool $on Whether PINs are on.
	 */
	private function set_cashier_pins( bool $on ): void {
		update_option( 'woocommerce_pos_settings_checkout', array( 'till_cashier_pins' => $on ) );
	}
}
