<?php
/**
 * Cashier PIN record tests.
 *
 * @package WCPOS\WooCommercePOS\Tests\Services
 */

namespace WCPOS\WooCommercePOS\Tests\Services;

use WC_Logger_Interface;
use WCPOS\WooCommercePOS\Activator;
use WCPOS\WooCommercePOS\Logger;
use WCPOS\WooCommercePOS\Services\Cashier_Pin;
use WP_UnitTestCase;

/**
 * Exercises the `_wcpos_pin` record: set, verify, clear, verifier and tamper handling.
 *
 * @covers \WCPOS\WooCommercePOS\Services\Cashier_Pin
 */
class Test_Cashier_Pin extends WP_UnitTestCase {
	/**
	 * Cashier the PIN belongs to.
	 *
	 * @var int
	 */
	private $cashier;

	/**
	 * Administrator who sets the PIN.
	 *
	 * @var int
	 */
	private $admin;

	/**
	 * Captured log rows.
	 *
	 * @var array
	 */
	private $rows = array();

	/**
	 * Original logger.
	 *
	 * @var WC_Logger_Interface|null
	 */
	private $original_logger;

	/**
	 * Original log level.
	 *
	 * @var string|null
	 */
	private $original_log_level;

	/**
	 * Whether this test replaced the logger.
	 *
	 * @var bool
	 */
	private $captured = false;

	/** Create a cashier and an administrator. */
	public function setUp(): void {
		parent::setUp();
		( new Activator() )->single_activate( false );
		$this->cashier = self::factory()->user->create( array( 'role' => 'cashier' ) );
		$this->admin   = self::factory()->user->create( array( 'role' => 'administrator' ) );
	}

	/** Restore the logger and in-memory role state. */
	public function tearDown(): void {
		if ( $this->captured ) {
			Logger::reset_dedup_state();
			Logger::$logger    = $this->original_logger;
			Logger::$log_level = $this->original_log_level;
		}
		unset( $GLOBALS['wp_user_roles'] );
		global $wp_roles;
		$wp_roles = new \WP_Roles(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restore role state after activation.
		parent::tearDown();
	}

	/** The right PIN verifies; a wrong one does not. */
	public function test_cashier_pin_set_then_verify_accepts_right_pin_and_rejects_wrong(): void {
		$this->assertTrue( Cashier_Pin::set( $this->cashier, '4821', $this->admin ) );

		$this->assertTrue( Cashier_Pin::has_pin( $this->cashier ) );
		$this->assertTrue( Cashier_Pin::verify( $this->cashier, '4821' ) );
		$this->assertFalse( Cashier_Pin::verify( $this->cashier, '4822' ) );
		$this->assertFalse( Cashier_Pin::verify( $this->cashier, '48210' ) );
		$this->assertFalse( Cashier_Pin::verify( $this->admin, '4821' ) );
	}

	/** Anything other than 4 to 6 ASCII digits, untrimmed, is refused and writes nothing. */
	public function test_cashier_pin_rejects_bad_format(): void {
		foreach ( array( '123', '1234567', 'abcd', ' 1234', '12 34', "1234\n", '' ) as $bad ) {
			$this->assertFalse( Cashier_Pin::is_valid_format( $bad ), var_export( $bad, true ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Assertion message.
			$this->assertFalse( Cashier_Pin::set( $this->cashier, $bad, $this->admin ), var_export( $bad, true ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Assertion message.
		}
		foreach ( array( '1234', '12345', '123456', '0000' ) as $good ) {
			$this->assertTrue( Cashier_Pin::is_valid_format( $good ), $good );
		}

		$this->assertFalse( Cashier_Pin::has_pin( $this->cashier ) );
		$this->assertSame( '', get_user_meta( $this->cashier, Cashier_Pin::META_KEY, true ) );
	}

	/** The verifier is the VERIFIER.md object and matches a reference PBKDF2 run. */
	public function test_cashier_pin_verifier_matches_hash_pbkdf2_reference(): void {
		Cashier_Pin::set( $this->cashier, '905172', $this->admin );

		$verifier = Cashier_Pin::verifier( $this->cashier );

		$this->assertSame( array( 'alg', 'iterations', 'salt', 'hash' ), array_keys( $verifier ) );
		$this->assertSame( 'pbkdf2-sha256', $verifier['alg'] );
		$this->assertSame( 100000, $verifier['iterations'] );
		$salt = base64_decode( $verifier['salt'], true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Verifier format is base64.
		$hash = base64_decode( $verifier['hash'], true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Verifier format is base64.
		$this->assertSame( 16, \strlen( $salt ) );
		$this->assertSame( 32, \strlen( $hash ) );
		$this->assertSame( hash_pbkdf2( 'sha256', '905172', $salt, $verifier['iterations'], 32, true ), $hash );
		$this->assertNull( Cashier_Pin::verifier( $this->admin ) );
	}

	/** Setting the same PIN again makes a new salt, so the state token moves. */
	public function test_cashier_pin_set_rotates_salt(): void {
		Cashier_Pin::set( $this->cashier, '1357', $this->admin );
		$first       = Cashier_Pin::verifier( $this->cashier );
		$first_token = Cashier_Pin::state_token( $this->cashier );

		Cashier_Pin::set( $this->cashier, '1357', $this->admin );

		$this->assertNotSame( '', $first_token );
		$this->assertNotSame( $first['salt'], Cashier_Pin::verifier( $this->cashier )['salt'] );
		$this->assertNotSame( $first_token, Cashier_Pin::state_token( $this->cashier ) );
		$this->assertTrue( Cashier_Pin::verify( $this->cashier, '1357' ) );
	}

	/** A record changed outside the service, or one with no mac, reads as no PIN. */
	public function test_cashier_pin_tampered_record_reads_as_no_pin(): void {
		Cashier_Pin::set( $this->cashier, '2468', $this->admin );
		$record = get_user_meta( $this->cashier, Cashier_Pin::META_KEY, true );
		$forged = $record;
		// A well-formed hash for a PIN the attacker chose, under the stored salt.
		$forged['hash'] = base64_encode( hash_pbkdf2( 'sha256', '0000', base64_decode( $record['salt'] ), (int) $record['iter'], 32, true ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode, WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Record format is base64.
		update_user_meta( $this->cashier, Cashier_Pin::META_KEY, $forged );

		$this->assertFalse( Cashier_Pin::has_pin( $this->cashier ) );
		$this->assertFalse( Cashier_Pin::verify( $this->cashier, '0000' ) );
		$this->assertFalse( Cashier_Pin::verify( $this->cashier, '2468' ) );
		$this->assertNull( Cashier_Pin::verifier( $this->cashier ) );
		$this->assertSame( '', Cashier_Pin::state_token( $this->cashier ) );

		$no_mac = $record;
		unset( $no_mac['mac'] );
		update_user_meta( $this->cashier, Cashier_Pin::META_KEY, $no_mac );

		$this->assertFalse( Cashier_Pin::has_pin( $this->cashier ) );
		$this->assertFalse( Cashier_Pin::verify( $this->cashier, '2468' ) );
		$this->assertNull( Cashier_Pin::verifier( $this->cashier ) );

		// The same record moved onto another user fails its user binding.
		update_user_meta( $this->admin, Cashier_Pin::META_KEY, $record );
		$this->assertFalse( Cashier_Pin::has_pin( $this->admin ) );
		$this->assertFalse( Cashier_Pin::verify( $this->admin, '2468' ) );
	}

	/** Clearing deletes the record. */
	public function test_cashier_pin_clear_removes_record(): void {
		Cashier_Pin::set( $this->cashier, '8642', $this->admin );

		Cashier_Pin::clear( $this->cashier, $this->admin );

		$this->assertFalse( Cashier_Pin::has_pin( $this->cashier ) );
		$this->assertFalse( Cashier_Pin::verify( $this->cashier, '8642' ) );
		$this->assertNull( Cashier_Pin::verifier( $this->cashier ) );
		$this->assertSame( '', Cashier_Pin::state_token( $this->cashier ) );
		$this->assertFalse( metadata_exists( 'user', $this->cashier, Cashier_Pin::META_KEY ) );
	}

	/** Set, verify and clear log the actor and target, never the PIN. */
	public function test_cashier_pin_never_logs_pin(): void {
		$this->capture_log();
		$pin = '739154';

		Cashier_Pin::set( $this->cashier, $pin, $this->admin );
		Cashier_Pin::verify( $this->cashier, $pin );
		Cashier_Pin::verify( $this->cashier, '739155' );
		Cashier_Pin::clear( $this->cashier, $this->admin );

		$this->assertNotEmpty( $this->rows );
		$logged = wp_json_encode( $this->rows );
		$this->assertStringContainsString( 'PIN set for user ' . $this->cashier . ' by ' . $this->admin, $logged );
		$this->assertStringNotContainsString( $pin, $logged );
		$this->assertStringNotContainsString( '739155', $logged );
	}

	/** Route Logger writes into $this->rows. */
	private function capture_log(): void {
		$this->captured           = true;
		$this->original_logger    = Logger::$logger;
		$this->original_log_level = Logger::$log_level;
		Logger::reset_dedup_state();
		Logger::$logger = $this->createMock( WC_Logger_Interface::class );
		Logger::$logger->method( 'log' )->willReturnCallback(
			function ( $level, $message, $context ) {
				$this->rows[] = compact( 'level', 'message', 'context' );
			}
		);
	}

	/** C10: setting a new PIN clears the failure count and turns the PIN back on (#2998). */
	public function test_cashier_pin_set_clears_failure_keys(): void {
		Cashier_Pin::set( $this->cashier, '4821', $this->admin );
		for ( $i = 0; $i < Cashier_Pin::MAX_CONSECUTIVE_FAILURES; $i++ ) {
			Cashier_Pin::record_failure( $this->cashier );
		}
		$this->assertTrue( Cashier_Pin::is_disabled( $this->cashier ) );

		$this->assertTrue( Cashier_Pin::set( $this->cashier, '1357', $this->admin ) );

		$this->assertSame( '', get_user_meta( $this->cashier, Cashier_Pin::FAILURES_META_KEY, true ) );
		$this->assertSame( '', get_user_meta( $this->cashier, Cashier_Pin::DISABLED_META_KEY, true ) );
		$this->assertFalse( Cashier_Pin::is_disabled( $this->cashier ) );
	}
}
