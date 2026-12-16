<?php
/**
 * Cashier PIN record: set, verify and serve the offline verifier.
 *
 * @package WCPOS\WooCommercePOS\Services
 */

namespace WCPOS\WooCommercePOS\Services;

use WCPOS\WooCommercePOS\Logger;

/**
 * One user meta record, `_wcpos_pin`, used both by the server check and as the offline verifier.
 *
 * The record is bound to its user with an HMAC under wp_salt( 'auth' ), so a record written by
 * anything other than this class (a REST meta write, a plugin, a copied row) fails the check and
 * reads as no PIN: the cashier signs in with their WordPress password instead. The PIN itself is
 * never stored or logged.
 */
final class Cashier_Pin {
	/**
	 * PBKDF2 iterations. Set by the native app, which runs a pure-JS PBKDF2 (Hermes has no native
	 * one) on every offline unlock; the verifier carries the count so it can rise later.
	 * See the #634 VERIFIER.md format, accepted by the desk on 8 Dec 2026.
	 */
	public const ITERATIONS = 100000;

	/** User meta key of the record. Protected (`_`), and never registered for REST. */
	public const META_KEY = '_wcpos_pin';

	/** User meta key of the consecutive wrong-PIN count. */
	public const FAILURES_META_KEY = '_wcpos_pin_failures';

	/** User meta key of the time the PIN was turned off for too many wrong attempts. */
	public const DISABLED_META_KEY = '_wcpos_pin_disabled';

	/**
	 * Wrong PINs in a row that turn the PIN off until its user next signs in with a password.
	 * Ten guesses at a 4-digit PIN succeed one time in a thousand (#2998).
	 */
	public const MAX_CONSECUTIVE_FAILURES = 10;

	/** Algorithm name in the record and the verifier. */
	private const ALG = 'pbkdf2-sha256';

	/** Record format version. */
	private const VERSION = 1;

	/**
	 * Cashier PINs ship dormant in 2.1.0 and are announced in 2.1.1 (2.1.0 gap list C1, M7): until this is true the
	 * settings API cannot turn them on, /wcpos/v1/auth/pin refuses and no pin_verifier is served, whatever a store reports.
	 */
	private const RELEASED = false;

	/**
	 * Test seam over RELEASED; null follows the constant.
	 *
	 * @var bool|null
	 */
	private static $released_for_tests = null;

	/** Whether Cashier PINs are released in this version. */
	public static function released(): bool {
		return self::$released_for_tests ?? self::RELEASED;
	}

	/**
	 * Test seam: force the release switch; null restores RELEASED.
	 *
	 * @param bool|null $released Forced value, or null.
	 */
	public static function set_released_for_tests( ?bool $released ): void {
		self::$released_for_tests = $released;
	}

	/**
	 * Whether a PIN is 4 to 6 ASCII digits, untrimmed.
	 *
	 * @param string $pin PIN as typed.
	 */
	public static function is_valid_format( string $pin ): bool {
		return 1 === preg_match( '/\A[0-9]{4,6}\z/', $pin );
	}

	/**
	 * Store a new record for the PIN, with a fresh salt.
	 *
	 * @param int    $user_id  User the PIN belongs to.
	 * @param string $pin      PIN as typed.
	 * @param int    $actor_id User setting it.
	 */
	public static function set( int $user_id, string $pin, int $actor_id ): bool {
		if ( $user_id < 1 || ! self::is_valid_format( $pin ) ) {
			return false;
		}
		$salt          = random_bytes( 16 );
		$record        = array(
			'v'      => self::VERSION,
			'alg'    => self::ALG,
			'iter'   => self::ITERATIONS,
			'salt'   => base64_encode( $salt ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- VERIFIER.md format.
			'hash'   => base64_encode( hash_pbkdf2( 'sha256', $pin, $salt, self::ITERATIONS, 32, true ) ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- VERIFIER.md format.
			'set_at' => time(),
			'set_by' => $actor_id,
		);
		$record['mac'] = self::mac( $user_id, $record );
		if ( false === update_user_meta( $user_id, self::META_KEY, $record ) ) {
			return false;
		}
		self::reset_failures( $user_id );
		Logger::log( sprintf( 'PIN set for user %d by %d', $user_id, $actor_id ) );

		return true;
	}

	/**
	 * Delete the user's record.
	 *
	 * @param int $user_id  User whose PIN is cleared.
	 * @param int $actor_id User clearing it.
	 */
	public static function clear( int $user_id, int $actor_id ): void {
		delete_user_meta( $user_id, self::META_KEY );
		Logger::log( sprintf( 'PIN cleared for user %d by %d', $user_id, $actor_id ) );
	}

	/**
	 * Whether the user has a valid record.
	 *
	 * @param int $user_id User ID.
	 */
	public static function has_pin( int $user_id ): bool {
		return null !== self::record( $user_id );
	}

	/**
	 * Check a PIN against the user's record in constant time.
	 *
	 * @param int    $user_id User ID.
	 * @param string $pin     PIN as typed.
	 */
	public static function verify( int $user_id, string $pin ): bool {
		if ( ! self::is_valid_format( $pin ) ) {
			return false;
		}
		$record = self::record( $user_id );
		if ( null === $record ) {
			return false;
		}

		return hash_equals( $record['hash_raw'], hash_pbkdf2( 'sha256', $pin, $record['salt_raw'], $record['iter'], 32, true ) );
	}

	/**
	 * The offline verifier in the VERIFIER.md format, or null without a valid record.
	 *
	 * @param int $user_id User ID.
	 *
	 * @return array{alg: string, iterations: int, salt: string, hash: string}|null
	 */
	public static function verifier( int $user_id ): ?array {
		$record = self::record( $user_id );
		if ( null === $record || self::is_disabled( $user_id ) ) {
			return null;
		}

		return array(
			'alg'        => self::ALG,
			'iterations' => $record['iter'],
			'salt'       => $record['salt'],
			'hash'       => $record['hash'],
		);
	}

	/**
	 * When the valid record was set, for the profile screen.
	 *
	 * @param int $user_id User ID.
	 */
	public static function set_at( int $user_id ): ?int {
		$record = self::record( $user_id );

		return null === $record ? null : $record['set_at'];
	}

	/**
	 * The record's salt, or '' without a PIN; new on every set, so the permissions stamp moves.
	 * A PIN turned off reads differently, so apps refetch and drop the offline verifier.
	 *
	 * @param int $user_id User ID.
	 */
	public static function state_token( int $user_id ): string {
		$record = self::record( $user_id );
		if ( null === $record ) {
			return '';
		}

		return self::is_disabled( $user_id ) ? $record['salt'] . ':off' : $record['salt'];
	}

	/**
	 * Count one wrong PIN; at the limit, turn the PIN off.
	 *
	 * @param int $user_id User ID.
	 *
	 * @return bool Whether the PIN is now turned off.
	 */
	public static function record_failure( int $user_id ): bool {
		global $wpdb;
		if ( $user_id < 1 ) {
			return false;
		}
		// One SQL increment, then a read past the object cache: parallel wrong PINs each count,
		// though each primed the cache before its slow verify (#2998). Two parallel first
		// failures can both add a row; every increment hits every row, so the highest is the count.
		add_user_meta( $user_id, self::FAILURES_META_KEY, 0, true );
		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->usermeta} SET meta_value = meta_value + 1 WHERE user_id = %d AND meta_key = %s", $user_id, self::FAILURES_META_KEY ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Atomic increment; the cache is cleared below.
		wp_cache_delete( $user_id, 'user_meta' );
		$failures = self::stored_int( $user_id, self::FAILURES_META_KEY );
		if ( $failures < self::MAX_CONSECUTIVE_FAILURES ) {
			return false;
		}
		if ( ! self::is_disabled( $user_id ) ) {
			update_user_meta( $user_id, self::DISABLED_META_KEY, time() );
			Logger::log( sprintf( 'PIN turned off for user %d after %d wrong attempts', $user_id, $failures ) );
		}

		return true;
	}

	/**
	 * A right PIN ends the run of wrong ones.
	 *
	 * @param int $user_id User ID.
	 */
	public static function record_success( int $user_id ): void {
		delete_user_meta( $user_id, self::FAILURES_META_KEY );
	}

	/**
	 * Whether the PIN is turned off after too many wrong attempts.
	 * Reads the stored count, which a parallel request may change between two calls.
	 *
	 * @phpstan-impure
	 *
	 * @param int $user_id User ID.
	 */
	public static function is_disabled( int $user_id ): bool {
		return $user_id > 0 && self::stored_int( $user_id, self::DISABLED_META_KEY ) > 0;
	}

	/**
	 * A counter key read past the object cache, which a parallel request may have left stale.
	 *
	 * @param int    $user_id User ID.
	 * @param string $key     Meta key.
	 */
	private static function stored_int( int $user_id, string $key ): int {
		global $wpdb;

		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT MAX(CAST(meta_value AS UNSIGNED)) FROM {$wpdb->usermeta} WHERE user_id = %d AND meta_key = %s", $user_id, $key ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Deliberately uncached, see above.
	}

	/**
	 * Clear the count, empty the cashier's PIN bucket and turn the PIN back on: a password sign-in, or a new PIN.
	 *
	 * @param int $user_id User ID.
	 */
	public static function reset_failures( int $user_id ): void {
		if ( $user_id < 1 ) {
			return;
		}
		delete_user_meta( $user_id, self::FAILURES_META_KEY );
		delete_user_meta( $user_id, self::DISABLED_META_KEY );
		Credential_Lockout::clear_bucket( self::rate_bucket( $user_id ) );
	}

	/**
	 * The per-cashier bucket the PIN route counts attempts in (the peer bucket is separate).
	 *
	 * @param int $user_id User ID.
	 */
	public static function rate_bucket( int $user_id ): string {
		return md5( 'pin:' . $user_id );
	}

	/**
	 * On `wp_login` (wp-login.php and anything calling wp_signon): a password sign-in turns the PIN back on.
	 *
	 * @param mixed $user_login Login name.
	 * @param mixed $user       The user signing in.
	 */
	public static function reset_on_login( $user_login, $user = null ): void {
		if ( $user instanceof \WP_User ) {
			self::reset_failures( (int) $user->ID );
		}
	}

	/**
	 * Read and check the record. Anything malformed or failing the mac is no PIN.
	 *
	 * @param int $user_id User ID.
	 *
	 * @return array|null The record plus decoded salt_raw and hash_raw, or null.
	 */
	private static function record( int $user_id ): ?array {
		$record = $user_id > 0 ? get_user_meta( $user_id, self::META_KEY, true ) : null;
		if ( ! \is_array( $record ) ) {
			return null;
		}
		foreach ( array( 'v', 'alg', 'iter', 'salt', 'hash' ) as $field ) {
			if ( ! isset( $record[ $field ] ) || ! \is_scalar( $record[ $field ] ) ) {
				return null;
			}
		}
		if ( ! isset( $record['mac'] ) || ! \is_string( $record['mac'] ) || ! hash_equals( self::mac( $user_id, $record ), $record['mac'] ) ) {
			return null;
		}
		$salt = base64_decode( (string) $record['salt'], true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- VERIFIER.md format.
		$hash = base64_decode( (string) $record['hash'], true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- VERIFIER.md format.
		if ( self::VERSION !== (int) $record['v'] || self::ALG !== $record['alg'] || (int) $record['iter'] < 1 || false === $salt || 16 !== \strlen( $salt ) || false === $hash || 32 !== \strlen( $hash ) ) {
			return null;
		}

		return array(
			'iter'     => (int) $record['iter'],
			'salt'     => (string) $record['salt'],
			'hash'     => (string) $record['hash'],
			'salt_raw' => $salt,
			'hash_raw' => $hash,
			'set_at'   => (int) ( $record['set_at'] ?? 0 ),
		);
	}

	/**
	 * HMAC binding the record to its user, under the site's auth salt.
	 *
	 * @param int   $user_id User ID.
	 * @param array $record  Record fields.
	 */
	private static function mac( int $user_id, array $record ): string {
		return hash_hmac( 'sha256', implode( '|', array( $user_id, $record['v'], $record['alg'], $record['iter'], $record['salt'], $record['hash'] ) ), wp_salt( 'auth' ) );
	}
}
