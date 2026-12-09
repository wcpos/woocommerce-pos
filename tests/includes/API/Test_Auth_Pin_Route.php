<?php
/**
 * Cashier PIN verify route: POST /wcpos/v1/auth/pin (roadmap#634).
 *
 * @package WCPOS\WooCommercePOS\Tests\API
 */

namespace WCPOS\WooCommercePOS\Tests\API;

use WCPOS\WooCommercePOS\Logger;
use WCPOS\WooCommercePOS\Services\Auth as AuthService;
use WCPOS\WooCommercePOS\Services\Cashier_Pin;
use WP_REST_Response;
use WP_User;

/**
 * Desk condition 1: a PIN is never a credential on its own.
 *
 * @covers \WCPOS\WooCommercePOS\API\V1\Auth
 */
class Test_Auth_Pin_Route extends WCPOS_REST_Unit_Test_Case {
	/** The connecting peer every attempt comes from unless a test changes it. */
	private const PEER = '203.0.113.10';

	/** Cashier B's PIN. */
	private const PIN = '2468';

	/** A PIN of the right format that is not B's. */
	private const WRONG_PIN = '1357';

	/**
	 * Original request globals.
	 *
	 * @var array
	 */
	private $globals;

	/**
	 * Cashier A, signed in on the till.
	 *
	 * @var WP_User
	 */
	private $caller;

	/**
	 * Cashier B, the one the till hands over to.
	 *
	 * @var WP_User
	 */
	private $target;

	/** Two POS cashiers, B with a PIN, Cashier PINs on, one peer. */
	public function setUp(): void {
		parent::setUp();
		$this->globals          = $_SERVER;
		$_SERVER['REMOTE_ADDR'] = self::PEER;
		$this->clear_lockout_rows();
		$this->caller = $this->pos_user();
		$this->target = $this->pos_user();
		$this->assertTrue( Cashier_Pin::set( $this->target->ID, self::PIN, $this->user ) );
		update_option( 'woocommerce_pos_settings_checkout', array( 'till_cashier_pins' => true ) );
	}

	/** Drop the counter rows and restore request globals. */
	public function tearDown(): void {
		$this->clear_lockout_rows();
		$_SERVER = $this->globals;
		unset( $_COOKIE['wcpos_web_session_jti'] );
		parent::tearDown();
	}

	/** Right PIN: a session for B, with B's verifier and no secret beyond it. */
	public function test_pin_route_right_pin_returns_target_session(): void {
		$response = $this->pin_as( $this->caller, $this->target->ID, self::PIN );

		$this->assertSame( 200, $response->get_status() );
		$data = $response->get_data();
		$this->assertSame( $this->target->ID, $data['id'] );
		$decoded = AuthService::instance()->validate_token( $data['access_token'], 'access' );
		$this->assertNotWPError( $decoded );
		$this->assertSame( $this->target->ID, (int) $decoded->data->user->id );
		$this->assertArrayHasKey( 'pin_verifier', $data );
		$this->assertSame( 'pbkdf2-sha256', $data['pin_verifier']['alg'] );

		$record = get_user_meta( $this->target->ID, Cashier_Pin::META_KEY, true );
		$json   = (string) wp_json_encode( $data );
		$this->assertStringNotContainsString( $record['mac'], $json );
		$this->assertStringNotContainsString( Cashier_Pin::META_KEY, $json );
		// The stored hash travels only inside B's own verifier.
		$without_verifier = $data;
		unset( $without_verifier['pin_verifier'] );
		$this->assertStringNotContainsString( $record['hash'], (string) wp_json_encode( $without_verifier ) );
		// Tokens, uuid, avatar hash and expiry are random or numeric and may hold any digit run.
		$fixed = array_diff_key( $data, array_flip( array( 'access_token', 'refresh_token', 'uuid', 'avatar_url', 'expires_at', 'pin_verifier' ) ) );
		$this->assertStringNotContainsString( self::PIN, (string) wp_json_encode( $fixed ) );
		$this->assertNotContains( self::PIN, $data['pin_verifier'] );
	}

	/** No auth is 401, a caller without POS access is 403, and neither counts an attempt. */
	public function test_pin_route_requires_authenticated_pos_caller(): void {
		wp_set_current_user( 0 );
		$request = $this->wp_rest_post_request( '/wcpos/v1/auth/pin' );
		$request->set_body_params(
			array(
				'user_id' => $this->target->ID,
				'pin'     => self::PIN,
			)
		);
		$this->assertSame( 401, $this->server->dispatch( $request )->get_status() );

		$no_pos = self::factory()->user->create_and_get( array( 'role' => 'subscriber' ) );
		$this->assertSame( 403, $this->pin_as( $no_pos, $this->target->ID, self::PIN )->get_status() );

		// Past the namespace gate (access_woocommerce_pos) but not a cashier: the route's own check refuses.
		$no_cashier = self::factory()->user->create_and_get( array( 'role' => 'subscriber' ) );
		$no_cashier->add_cap( 'access_woocommerce_pos' );
		$this->assert_error( 403, 'rest_forbidden', $this->pin_as( $no_cashier, $this->target->ID, self::PIN ) );

		$this->assert_nothing_counted();
	}

	/** Cashier PINs off: 403 wcpos_pin_disabled, no attempt counted. */
	public function test_pin_route_refuses_when_feature_off(): void {
		update_option( 'woocommerce_pos_settings_checkout', array( 'till_cashier_pins' => false ) );

		$response = $this->pin_as( $this->caller, $this->target->ID, self::PIN );

		$this->assert_error( 403, 'wcpos_pin_disabled', $response );
		$this->assert_nothing_counted();
	}

	/** Every target refusal is one code and one message, so the route names no check. */
	public function test_pin_route_refuses_target_without_store_access_with_one_code(): void {
		$messages = array();
		$deny     = function ( $user_id ) {
			return function ( $stores, $user ) use ( $user_id ) {
				return $user->ID === $user_id ? array() : $stores;
			};
		};

		$target_denied = $deny( $this->target->ID );
		add_filter( 'wcpos_cashier_accessible_stores', $target_denied, 10, 2 );
		$messages[] = $this->assert_error( 403, 'wcpos_pin_forbidden', $this->pin_as( $this->caller, $this->target->ID, self::PIN ) );
		remove_filter( 'wcpos_cashier_accessible_stores', $target_denied, 10 );

		$no_pos = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		Cashier_Pin::set( $no_pos, self::PIN, $this->user );
		$messages[] = $this->assert_error( 403, 'wcpos_pin_forbidden', $this->pin_as( $this->caller, $no_pos, self::PIN ) );

		$messages[] = $this->assert_error( 403, 'wcpos_pin_forbidden', $this->pin_as( $this->caller, 999999, self::PIN ) );

		$caller_denied = $deny( $this->caller->ID );
		add_filter( 'wcpos_cashier_accessible_stores', $caller_denied, 10, 2 );
		$messages[] = $this->assert_error( 403, 'wcpos_pin_forbidden', $this->pin_as( $this->caller, $this->target->ID, self::PIN ) );
		remove_filter( 'wcpos_cashier_accessible_stores', $caller_denied, 10 );

		$this->assertCount( 1, array_unique( $messages ) );
		$this->assert_nothing_counted();
	}

	/** A target without a PIN: 409, nothing counted. */
	public function test_pin_route_not_set_is_409_and_counts_nothing(): void {
		Cashier_Pin::clear( $this->target->ID, $this->user );

		$response = $this->pin_as( $this->caller, $this->target->ID, self::PIN );

		$this->assert_error( 409, 'wcpos_pin_not_set', $response );
		$this->assert_nothing_counted();
	}

	/** A PIN that is not 4 to 6 digits, untrimmed, is 400. */
	public function test_pin_route_invalid_format_is_400(): void {
		foreach ( array( '12', '1234567', '12a4', ' 2468' ) as $pin ) {
			$this->assert_error( 400, 'wcpos_pin_invalid', $this->pin_as( $this->caller, $this->target->ID, $pin ) );
		}
		$this->assert_nothing_counted();
	}

	/** A wrong PIN is refused and counted in all three buckets. */
	public function test_pin_route_wrong_pin_is_refused_and_counts(): void {
		$response = $this->pin_as( $this->caller, $this->target->ID, self::WRONG_PIN );

		$this->assert_error( 403, 'wcpos_pin_refused', $response );
		$this->assertSame( 1, $this->bucket_count( $this->cashier_bucket( $this->target->ID ) ) );
		$this->assertSame( 1, $this->bucket_count( $this->peer_bucket( self::PEER ) ) );
		$this->assertSame( 1, $this->bucket_count( $this->account_bucket( $this->target->ID, self::PEER ) ) );
	}

	/** Ten failures from ten peers lock the cashier, even for the right PIN from a new peer. */
	public function test_pin_route_locks_per_cashier_across_peers(): void {
		for ( $i = 1; $i <= 10; $i++ ) {
			$_SERVER['REMOTE_ADDR'] = '203.0.113.' . ( 20 + $i );
			$this->assert_error( 403, 'wcpos_pin_refused', $this->pin_as( $this->caller, $this->target->ID, self::WRONG_PIN ) );
		}

		$_SERVER['REMOTE_ADDR'] = '198.51.100.7';
		$response               = $this->pin_as( $this->caller, $this->target->ID, self::PIN );

		$this->assert_error( 429, 'wcpos_pin_locked', $response );
		// The refused attempt gave back the new peer's reservation.
		$this->assertSame( 0, $this->bucket_count( $this->peer_bucket( '198.51.100.7' ) ) );
	}

	/** Ten failures from one peer, across two cashiers, lock that peer for every cashier. */
	public function test_pin_route_locks_per_peer(): void {
		$other = $this->pos_user();
		$third = $this->pos_user();
		Cashier_Pin::set( $other->ID, self::PIN, $this->user );
		Cashier_Pin::set( $third->ID, self::PIN, $this->user );
		for ( $i = 0; $i < 10; $i++ ) {
			$target = 0 === $i % 2 ? $this->target->ID : $other->ID;
			$this->assert_error( 403, 'wcpos_pin_refused', $this->pin_as( $this->caller, $target, self::WRONG_PIN ) );
		}

		$this->assert_error( 429, 'wcpos_pin_locked', $this->pin_as( $this->caller, $this->target->ID, self::PIN ) );
		$this->assert_error( 429, 'wcpos_pin_locked', $this->pin_as( $this->caller, $other->ID, self::PIN ) );
		// A cashier with no failures is refused from that peer too: only the peer bucket is full.
		$this->assert_error( 429, 'wcpos_pin_locked', $this->pin_as( $this->caller, $third->ID, self::PIN ) );

		$_SERVER['REMOTE_ADDR'] = '198.51.100.8';
		$this->assertSame( 200, $this->pin_as( $this->caller, $third->ID, self::PIN )->get_status() );
	}

	/** The right PIN after two wrong ones clears the account bucket. */
	public function test_pin_route_right_pin_clears_account_lockout(): void {
		$this->pin_as( $this->caller, $this->target->ID, self::WRONG_PIN );
		$this->pin_as( $this->caller, $this->target->ID, self::WRONG_PIN );
		$this->assertSame( 2, $this->bucket_count( $this->account_bucket( $this->target->ID, self::PEER ) ) );

		$response = $this->pin_as( $this->caller, $this->target->ID, self::PIN );

		$this->assertSame( 200, $response->get_status() );
		$this->assertNull( $this->bucket_count( $this->account_bucket( $this->target->ID, self::PEER ) ) );
	}

	/** A success gives back its peer reservation, so the peer still has its full budget left. */
	public function test_pin_route_success_releases_peer_reservation(): void {
		$other = $this->pos_user();
		$third = $this->pos_user();
		Cashier_Pin::set( $other->ID, self::PIN, $this->user );
		Cashier_Pin::set( $third->ID, self::PIN, $this->user );
		$this->assert_error( 403, 'wcpos_pin_refused', $this->pin_as( $this->caller, $this->target->ID, self::WRONG_PIN ) );

		$response = $this->pin_as( $this->caller, $this->target->ID, self::PIN );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 1, $this->bucket_count( $this->peer_bucket( self::PEER ) ) );
		$this->assertSame( 1, $this->bucket_count( $this->cashier_bucket( $this->target->ID ) ) );
		// Nine more failures make ten from this peer; only the next attempt is locked.
		$targets = array( $this->target->ID, $other->ID, $third->ID );
		for ( $i = 0; $i < 9; $i++ ) {
			$this->assert_error( 403, 'wcpos_pin_refused', $this->pin_as( $this->caller, $targets[ $i % 3 ], self::WRONG_PIN ) );
		}
		$this->assert_error( 429, 'wcpos_pin_locked', $this->pin_as( $this->caller, $third->ID, self::PIN ) );
	}

	/** An account lock gives back the peer and cashier reservations it made. */
	public function test_pin_route_account_lock_releases_cashier_reservation(): void {
		for ( $i = 0; $i < 5; $i++ ) {
			$this->assert_error( 403, 'wcpos_pin_refused', $this->pin_as( $this->caller, $this->target->ID, self::WRONG_PIN ) );
		}

		$response = $this->pin_as( $this->caller, $this->target->ID, self::PIN );

		$this->assert_error( 429, 'wcpos_pin_locked', $response );
		$this->assertSame( 5, $this->bucket_count( $this->peer_bucket( self::PEER ) ) );
		$this->assertSame( 5, $this->bucket_count( $this->cashier_bucket( $this->target->ID ) ) );
	}

	/** A web-session cookie naming a live session of the target is neither read nor reused. */
	public function test_pin_route_ignores_web_session_cookie_mints_new_session(): void {
		$auth  = AuthService::instance();
		$pair  = $auth->generate_token_pair( $this->target );
		$jti   = $auth->validate_token( $pair['refresh_token'], 'refresh' )->jti;
		$count = count( $auth->get_user_sessions( $this->target->ID ) );
		$this->assertTrue( $auth->sessions()->is_live( $this->target->ID, $jti ) );
		$_COOKIE['wcpos_web_session_jti'] = $jti;
		$cookies                          = $_COOKIE;

		$response = $this->pin_as( $this->caller, $this->target->ID, self::PIN );

		$this->assertSame( 200, $response->get_status() );
		$returned = $auth->validate_token( $response->get_data()['refresh_token'], 'refresh' );
		$this->assertNotWPError( $returned );
		$this->assertNotSame( $jti, $returned->jti );
		$this->assertTrue( $auth->sessions()->is_live( $this->target->ID, $returned->jti ) );
		$this->assertSame( $count + 1, count( $auth->get_user_sessions( $this->target->ID ) ) );
		$this->assertSame( $cookies, $_COOKIE );
	}

	/** Refused, ok, forbidden and invalid outcomes are each logged with their code and never the PIN. */
	public function test_pin_route_logs_outcome_codes_without_pin(): void {
		$pin   = '7351';
		$wrong = '8642';
		$bad   = '7351a';
		foreach ( array( $this->caller->ID, $this->target->ID ) as $id ) {
			$this->assertStringNotContainsString( $pin, (string) $id );
			$this->assertStringNotContainsString( $wrong, (string) $id );
		}
		$this->assertTrue( Cashier_Pin::set( $this->target->ID, $pin, $this->user ) );
		$lines   = array();
		$capture = function ( $should_log, $message ) use ( &$lines ) {
			$lines[] = $message;

			return false;
		};
		Logger::reset_dedup_state();
		add_filter( 'wcpos_logging', $capture, 10, 2 );

		$this->assert_error( 403, 'wcpos_pin_refused', $this->pin_as( $this->caller, $this->target->ID, $wrong ) );
		$this->assertSame( 200, $this->pin_as( $this->caller, $this->target->ID, $pin )->get_status() );
		$this->assert_error( 403, 'wcpos_pin_forbidden', $this->pin_as( $this->caller, 999999, $pin ) );
		$this->assert_error( 400, 'wcpos_pin_invalid', $this->pin_as( $this->caller, $this->target->ID, $bad ) );
		remove_filter( 'wcpos_logging', $capture, 10 );
		Logger::reset_dedup_state();

		$outcomes = array();
		foreach ( $lines as $line ) {
			$this->assertStringNotContainsString( $pin, $line );
			$this->assertStringNotContainsString( $wrong, $line );
			if ( preg_match( '/PIN sign-in by user \d+ for user \d+ at store \d+: (\S+)$/', $line, $match ) ) {
				$outcomes[] = $match[1];
			}
		}
		$this->assertSame( array( 'wcpos_pin_refused', 'ok', 'wcpos_pin_forbidden', 'wcpos_pin_invalid' ), $outcomes );
	}

	/**
	 * Post a PIN as a caller signed in with a WCPOS access token.
	 *
	 * @param WP_User $caller  Signed-in till user.
	 * @param int     $user_id Target cashier.
	 * @param string  $pin     PIN as typed.
	 */
	private function pin_as( WP_User $caller, int $user_id, string $pin ): WP_REST_Response {
		$token = AuthService::instance()->generate_access_token( $caller );
		$this->assertIsString( $token );
		$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $token;
		global $current_user;
		$current_user = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Re-run token auth for this request.

		$request = $this->wp_rest_post_request( '/wcpos/v1/auth/pin' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body(
			(string) wp_json_encode(
				array(
					'user_id' => $user_id,
					'pin'     => $pin,
				)
			)
		);
		$response = $this->server->dispatch( $request );
		unset( $_SERVER['HTTP_AUTHORIZATION'] );

		return $response;
	}

	/**
	 * Assert an error response and return its message.
	 *
	 * @param int              $status   Expected status.
	 * @param string           $code     Expected code.
	 * @param WP_REST_Response $response Response.
	 */
	private function assert_error( int $status, string $code, WP_REST_Response $response ): string {
		$data = $response->get_data();
		$this->assertSame( $status, $response->get_status(), (string) wp_json_encode( $data ) );
		$this->assertSame( $code, $data['code'] );

		return (string) $data['message'];
	}

	/** Neither the peer, the cashier nor the account bucket holds an attempt. */
	private function assert_nothing_counted(): void {
		$this->assertNull( $this->bucket_count( $this->peer_bucket( self::PEER ) ) );
		$this->assertNull( $this->bucket_count( $this->cashier_bucket( $this->target->ID ) ) );
		$this->assertNull( $this->bucket_count( $this->account_bucket( $this->target->ID, self::PEER ) ) );
	}

	/** A user who clears both POS entry gates. */
	private function pos_user(): WP_User {
		$user = self::factory()->user->create_and_get( array( 'role' => 'subscriber' ) );
		$user->add_cap( 'access_woocommerce_pos' );
		$user->add_cap( 'publish_shop_orders' );

		return $user;
	}

	/**
	 * Attempts in a counter row, or null without one.
	 *
	 * @param string $bucket Bucket key.
	 */
	private function bucket_count( string $bucket ): ?int {
		global $wpdb;
		$value = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", 'wcpos_auth_attempts_' . $bucket ) );

		return null === $value ? null : (int) $value;
	}

	/**
	 * The login page's per-peer bucket.
	 *
	 * @param string $ip Peer.
	 */
	private function peer_bucket( string $ip ): string {
		return md5( 'peer:' . $ip );
	}

	/**
	 * The per-cashier PIN bucket.
	 *
	 * @param int $user_id Cashier.
	 */
	private function cashier_bucket( int $user_id ): string {
		return md5( 'pin:' . $user_id );
	}

	/**
	 * The shared account-and-peer lockout bucket.
	 *
	 * @param int    $user_id Account.
	 * @param string $ip      Peer.
	 */
	private function account_bucket( int $user_id, string $ip ): string {
		return md5( 'user:' . $user_id . '|' . $ip );
	}

	/** Remove lockout rows and locks, committed so no other test inherits a count. */
	private function clear_lockout_rows(): void {
		global $wpdb;
		$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '%wcpos\_auth\_%'" );
		$wpdb->query( 'COMMIT' );
	}
}
