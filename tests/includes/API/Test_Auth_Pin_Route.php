<?php
/**
 * Cashier PIN verify route: POST /wcpos/v2/auth/pin (roadmap#634).
 *
 * @package WCPOS\WooCommercePOS\Tests\API
 */

namespace WCPOS\WooCommercePOS\Tests\API;

use WCPOS\WooCommercePOS\Logger;
use WCPOS\WooCommercePOS\Services\Auth as AuthService;
use WCPOS\WooCommercePOS\Services\Cashier_Pin;
use WCPOS\WooCommercePOS\Services\Credential_Lockout;
use WCPOS\WooCommercePOS\Templates\Auth as Auth_Template;
use ReflectionMethod;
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
		Cashier_Pin::set_released_for_tests( true );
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
		Cashier_Pin::set_released_for_tests( null );
		$_SERVER = $this->globals;
		unset( $_COOKIE['wcpos_web_session_jti'] );
		parent::tearDown();
		// After the rollback: its COMMIT would keep this test's settings writes.
		$this->clear_lockout_rows();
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
		$request = $this->wp_rest_post_request( '/wcpos/v2/auth/pin' );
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

	/** A store override cannot open the route before release. */
	public function test_pin_route_refuses_while_unreleased_even_when_the_store_reports_pins_on(): void {
		Cashier_Pin::set_released_for_tests( false );
		$enable_pins = static function ( $settings ) {
			$settings['till_cashier_pins'] = true;
			return $settings;
		};
		add_filter( 'wcpos_checkout_settings', $enable_pins );
		try {
			$this->assertTrue( wcpos_get_store()->get_cashier_pins() );

			$response = $this->pin_as( $this->caller, $this->target->ID, self::PIN );

			$this->assert_error( 403, 'wcpos_pin_disabled', $response );
			$this->assert_nothing_counted();
		} finally {
			remove_filter( 'wcpos_checkout_settings', $enable_pins );
		}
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

	/** A wrong PIN is refused and counted in the peer and cashier buckets, never the password's (C8). */
	public function test_pin_route_wrong_pin_is_refused_and_counts(): void {
		$response = $this->pin_as( $this->caller, $this->target->ID, self::WRONG_PIN );

		$this->assert_error( 403, 'wcpos_pin_refused', $response );
		$this->assertSame( 1, $this->bucket_count( $this->cashier_bucket( $this->target->ID ) ) );
		$this->assertSame( 1, $this->bucket_count( $this->peer_bucket( self::PEER ) ) );
		$this->assertNull( $this->bucket_count( $this->account_bucket( $this->target->ID, self::PEER ) ) );
	}

	/** Ten failures from ten peers lock the cashier, even for the right PIN from a new peer; the 10th wrong PIN turns the PIN off. */
	public function test_pin_route_locks_per_cashier_across_peers(): void {
		for ( $i = 1; $i <= 10; $i++ ) {
			$_SERVER['REMOTE_ADDR'] = '203.0.113.' . ( 20 + $i );
			if ( 10 === $i ) {
				$this->assert_error( 423, 'wcpos_pin_disabled', $this->pin_as( $this->caller, $this->target->ID, self::WRONG_PIN ) );
			} else {
				$this->assert_error( 403, 'wcpos_pin_refused', $this->pin_as( $this->caller, $this->target->ID, self::WRONG_PIN ) );
			}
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

	/** The right PIN leaves the password's account lockout untouched. */
	public function test_pin_route_right_pin_leaves_account_lockout_untouched(): void {
		// Two wrong passwords, counted as the login page counts them.
		for ( $i = 0; $i < 2; $i++ ) {
			$this->assertNotNull( Credential_Lockout::reserve_attempt( $this->target->user_login ) );
			Credential_Lockout::record_failure( $this->target->user_login );
		}
		$this->assertSame( 2, $this->bucket_count( $this->account_bucket( $this->target->ID, self::PEER ) ) );

		$response = $this->pin_as( $this->caller, $this->target->ID, self::PIN );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 2, $this->bucket_count( $this->account_bucket( $this->target->ID, self::PEER ) ) );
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

	/** A right PIN whose session cannot be minted is a 500 that carries no token and records no session. */
	public function test_pin_route_session_mint_failure_answers_500_without_tokens(): void {
		// Arrange: a refresh token already expired at signing fails its own validation.
		$expired = static function ( $token ) {
			$token        = (array) $token;
			$token['exp'] = time() - HOUR_IN_SECONDS;

			return $token;
		};
		$sessions = AuthService::instance()->sessions();
		$count    = \count( $sessions->entries( $this->target->ID ) );
		add_filter( 'wcpos_jwt_refresh_token_before_sign', $expired );

		try {
			// Act.
			$response = $this->pin_as( $this->caller, $this->target->ID, self::PIN );
		} finally {
			remove_filter( 'wcpos_jwt_refresh_token_before_sign', $expired );
		}

		// Assert.
		$this->assert_error( 500, 'wcpos_pin_session_failed', $response );
		$json = (string) wp_json_encode( $response->get_data() );
		foreach ( array( 'access_token', 'refresh_token', 'eyJ' ) as $secret ) {
			$this->assertStringNotContainsString( $secret, $json );
		}
		$this->assertCount( $count, $sessions->entries( $this->target->ID ) );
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

	/** C1–C3: nine wrong PINs are refused, the tenth turns the PIN off, and the right PIN then mints nothing. */
	public function test_pin_route_ten_wrong_pins_disable_pin(): void {
		$auth  = AuthService::instance();
		$count = count( $auth->get_user_sessions( $this->target->ID ) );
		for ( $i = 1; $i <= 9; $i++ ) {
			$this->assert_error( 403, 'wcpos_pin_refused', $this->pin_as( $this->caller, $this->target->ID, self::WRONG_PIN ) );
		}

		$message = $this->assert_error( 423, 'wcpos_pin_disabled', $this->pin_as( $this->caller, $this->target->ID, self::WRONG_PIN ) );
		$this->drop_lockout_rows(); // The 15-minute buckets have run out; the PIN stays off.
		$right = $this->pin_as( $this->caller, $this->target->ID, self::PIN );

		$this->assertSame( 'This PIN is turned off after too many wrong attempts. Sign in with your password to turn it back on.', $message );
		$this->assert_error( 423, 'wcpos_pin_disabled', $right );
		$this->assertTrue( Cashier_Pin::is_disabled( $this->target->ID ) );
		$this->assertSame( $count, count( $auth->get_user_sessions( $this->target->ID ) ) );
	}

	/** C3b: failures a parallel request wrote after this one primed its cache still count, so the 10th turns the PIN off. */
	public function test_pin_route_failure_count_ignores_stale_cache(): void {
		global $wpdb;
		$this->assert_error( 403, 'wcpos_pin_refused', $this->pin_as( $this->caller, $this->target->ID, self::WRONG_PIN ) );
		$stored = function () use ( $wpdb ) {
			return $wpdb->get_var( $wpdb->prepare( "SELECT meta_value FROM {$wpdb->usermeta} WHERE user_id = %d AND meta_key = %s", $this->target->ID, Cashier_Pin::FAILURES_META_KEY ) );
		};
		$this->assertSame( '1', $stored() );
		get_user_meta( $this->target->ID ); // Prime the cache, as has_pin() does before the slow verify.
		$where = array(
			'user_id'  => $this->target->ID,
			'meta_key' => Cashier_Pin::FAILURES_META_KEY, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- One user's row.
		);
		$wpdb->update( $wpdb->usermeta, array( 'meta_value' => '9' ), $where ); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- The parallel request's write.
		$this->assertSame( '1', get_user_meta( $this->target->ID, Cashier_Pin::FAILURES_META_KEY, true ) );

		$response = $this->pin_as( $this->caller, $this->target->ID, self::WRONG_PIN );

		$this->assert_error( 423, 'wcpos_pin_disabled', $response );
		$this->assertSame( '10', $stored() );
		$this->assertTrue( Cashier_Pin::is_disabled( $this->target->ID ) );
	}

	/** C3c: a right PIN whose verify ends after a parallel request turned the PIN off mints nothing and keeps the count. */
	public function test_pin_route_right_pin_after_parallel_disable_is_refused(): void {
		global $wpdb;
		$stamp    = (string) time();
		$seen     = false;
		$done     = false;
		$parallel = function ( $query ) use ( &$seen, &$done, $wpdb, $stamp ) {
			if ( $done ) {
				return $query;
			}
			if ( ! $seen ) {
				// The route's first is_disabled() read; the next query comes after the slow verify.
				$seen = 0 === strpos( $query, 'SELECT MAX' ) && false !== strpos( $query, "'" . Cashier_Pin::DISABLED_META_KEY . "'" );

				return $query;
			}
			$done = true;
			// The parallel request's tenth wrong PIN, written straight to the table.
			$rows = array(
				Cashier_Pin::FAILURES_META_KEY => '10',
				Cashier_Pin::DISABLED_META_KEY => $stamp,
			);
			foreach ( $rows as $key => $value ) {
				$row = array(
					'user_id'    => $this->target->ID,
					'meta_key'   => $key, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- One user's row.
					'meta_value' => $value, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- The parallel request's write.
				);
				$wpdb->insert( $wpdb->usermeta, $row );
			}

			return $query;
		};
		$stored   = function ( string $key ) use ( $wpdb ) {
			return $wpdb->get_var( $wpdb->prepare( "SELECT meta_value FROM {$wpdb->usermeta} WHERE user_id = %d AND meta_key = %s", $this->target->ID, $key ) );
		};
		add_filter( 'query', $parallel );

		$response = $this->pin_as( $this->caller, $this->target->ID, self::PIN );
		remove_filter( 'query', $parallel );

		$this->assertTrue( $done );
		$this->assert_error( 423, 'wcpos_pin_disabled', $response );
		$this->assertArrayNotHasKey( 'access_token', $response->get_data() );
		$this->assertSame( '10', $stored( Cashier_Pin::FAILURES_META_KEY ) );
		$this->assertSame( $stamp, $stored( Cashier_Pin::DISABLED_META_KEY ) );
		$this->assertTrue( Cashier_Pin::is_disabled( $this->target->ID ) );
	}

	/** C4: a password sign-in's user data carries no PIN verifier while the PIN is off. */
	public function test_pin_route_disabled_pin_has_no_verifier(): void {
		$this->disable_pin( $this->target->ID );

		$data = AuthService::instance()->get_user_data( $this->target );

		$this->assertNull( $data['pin_verifier'] );
	}

	/** C5: a WordPress password sign-in turns the PIN back on. */
	public function test_pin_route_wp_login_resets_failures(): void {
		$this->disable_pin( $this->target->ID );

		do_action( 'wp_login', $this->target->user_login, $this->target ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WP core hook.

		$this->assert_counter_clear( $this->target->ID );
		$this->assertSame( 200, $this->pin_as( $this->caller, $this->target->ID, self::PIN )->get_status() );
	}

	/** C6: the POS sign-in form's password check turns the PIN back on. */
	public function test_pin_route_pos_form_password_sign_in_resets_failures(): void {
		wp_set_password( 'right-Password-1!', $this->target->ID );
		$this->disable_pin( $this->target->ID );
		$form   = new Auth_Template();
		$method = new ReflectionMethod( Auth_Template::class, 'authenticate_direct' );
		wcpos_tests_reflection_access( $method );

		$user = $method->invoke( $form, $this->target->user_login, 'right-Password-1!' );

		$this->assertInstanceOf( WP_User::class, $user );
		$this->assert_counter_clear( $this->target->ID );
	}

	/** C5b: after ten wrong PINs, a WordPress password sign-in empties the cashier's bucket, so the right PIN works from another peer. */
	public function test_pin_route_wp_login_empties_cashier_bucket(): void {
		$this->ten_wrong_pins_from_one_peer();

		do_action( 'wp_login', $this->target->user_login, $this->target ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WP core hook.

		$this->assertNull( $this->bucket_count( $this->cashier_bucket( $this->target->ID ) ) );
		$_SERVER['REMOTE_ADDR'] = '198.51.100.20';
		$this->assertSame( 200, $this->pin_as( $this->caller, $this->target->ID, self::PIN )->get_status() );
	}

	/** C6b: the POS sign-in form's password check empties the cashier's bucket too. */
	public function test_pin_route_pos_form_password_sign_in_empties_cashier_bucket(): void {
		wp_set_password( 'right-Password-1!', $this->target->ID );
		$this->ten_wrong_pins_from_one_peer();
		$form   = new Auth_Template();
		$method = new ReflectionMethod( Auth_Template::class, 'authenticate_direct' );
		wcpos_tests_reflection_access( $method );

		$user = $method->invoke( $form, $this->target->user_login, 'right-Password-1!' );

		$this->assertInstanceOf( WP_User::class, $user );
		$this->assertNull( $this->bucket_count( $this->cashier_bucket( $this->target->ID ) ) );
		$_SERVER['REMOTE_ADDR'] = '198.51.100.21';
		$this->assertSame( 200, $this->pin_as( $this->caller, $this->target->ID, self::PIN )->get_status() );
	}

	/** C5c: a password sign-in leaves the peer bucket full, so that peer's 11th attempt is still refused. */
	public function test_pin_route_password_sign_in_keeps_peer_bucket(): void {
		$this->ten_wrong_pins_from_one_peer();

		do_action( 'wp_login', $this->target->user_login, $this->target ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WP core hook.

		$this->assert_error( 429, 'wcpos_pin_locked', $this->pin_as( $this->caller, $this->target->ID, self::PIN ) );
		$this->assertSame( 10, $this->bucket_count( $this->peer_bucket( self::PEER ) ) );
	}

	/** C7: the right PIN resets the count, so nine more wrong ones do not turn it off. */
	public function test_pin_route_right_pin_resets_count(): void {
		for ( $i = 0; $i < 5; $i++ ) {
			$this->assert_error( 403, 'wcpos_pin_refused', $this->pin_as( $this->caller, $this->target->ID, self::WRONG_PIN ) );
		}
		$this->assertSame( 200, $this->pin_as( $this->caller, $this->target->ID, self::PIN )->get_status() );
		$this->assertSame( '', get_user_meta( $this->target->ID, Cashier_Pin::FAILURES_META_KEY, true ) );
		$this->drop_lockout_rows();

		for ( $i = 0; $i < 9; $i++ ) {
			$this->assert_error( 403, 'wcpos_pin_refused', $this->pin_as( $this->caller, $this->target->ID, self::WRONG_PIN ) );
		}

		$this->assertFalse( Cashier_Pin::is_disabled( $this->target->ID ) );
	}

	/** C8: ten wrong PINs leave the WordPress password sign-in unlocked. */
	public function test_pin_route_wrong_pins_never_lock_password(): void {
		for ( $i = 1; $i <= 10; $i++ ) {
			$peer                   = '203.0.113.' . ( 60 + $i );
			$_SERVER['REMOTE_ADDR'] = $peer;
			$this->pin_as( $this->caller, $this->target->ID, self::WRONG_PIN );
			$this->assertNull( $this->bucket_count( $this->account_bucket( $this->target->ID, $peer ) ) );
		}

		$attempt = Credential_Lockout::reserve_attempt( $this->target->user_login );

		$this->assertNotNull( $attempt );
		Credential_Lockout::release_attempt( $this->target->user_login, $attempt );
	}

	/**
	 * Turn a PIN off through ten recorded failures.
	 *
	 * @param int $user_id PIN owner.
	 */
	private function disable_pin( int $user_id ): void {
		for ( $i = 0; $i < Cashier_Pin::MAX_CONSECUTIVE_FAILURES; $i++ ) {
			Cashier_Pin::record_failure( $user_id );
		}
		$this->assertTrue( Cashier_Pin::is_disabled( $user_id ) );
	}

	/** Ten wrong PINs for B through the route from PEER: both buckets full, the PIN off. */
	private function ten_wrong_pins_from_one_peer(): void {
		for ( $i = 1; $i <= 10; $i++ ) {
			$this->pin_as( $this->caller, $this->target->ID, self::WRONG_PIN );
		}
		$this->assertSame( 10, $this->bucket_count( $this->cashier_bucket( $this->target->ID ) ) );
		$this->assertSame( 10, $this->bucket_count( $this->peer_bucket( self::PEER ) ) );
		$this->assertTrue( Cashier_Pin::is_disabled( $this->target->ID ) );
	}

	/**
	 * Both counter keys are gone.
	 *
	 * @param int $user_id PIN owner.
	 */
	private function assert_counter_clear( int $user_id ): void {
		$this->assertSame( '', get_user_meta( $user_id, Cashier_Pin::FAILURES_META_KEY, true ) );
		$this->assertSame( '', get_user_meta( $user_id, Cashier_Pin::DISABLED_META_KEY, true ) );
		$this->assertFalse( Cashier_Pin::is_disabled( $user_id ) );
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

		$request = $this->wp_rest_post_request( '/wcpos/v2/auth/pin' );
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
	 * The WordPress password's account-and-peer lockout bucket, which a PIN attempt never touches.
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
		$this->drop_lockout_rows();
		$wpdb->query( 'COMMIT' );
	}

	/** Remove lockout rows mid-test, uncommitted, so the test's other writes still roll back. */
	private function drop_lockout_rows(): void {
		global $wpdb;
		$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '%wcpos\_auth\_%'" );
	}
}
