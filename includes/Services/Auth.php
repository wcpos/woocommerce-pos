<?php
/**
 * Auth.
 *
 * @package WCPOS\WooCommercePOS
 */

namespace WCPOS\WooCommercePOS\Services;

use Exception;
use WCPOS\Vendor\Firebase\JWT\JWT;
use WCPOS\Vendor\Firebase\JWT\Key;
use WCPOS\WooCommercePOS\Abstracts\Store;
use WCPOS\WooCommercePOS\Services\Settings\Access_Section;
use WP_Error;
use WP_User;
use const DAY_IN_SECONDS;
use const HOUR_IN_SECONDS;

/**
 * Auth Service class.
 */
class Auth {
	/**
	 * Replace a session about to expire so the page's refresh token does not die within the hour.
	 */
	private const WEB_SESSION_REUSE_MIN_REMAINING = DAY_IN_SECONDS;

	/**
	 * Longest life of a PIN-minted refresh token: one shift. The till lock already re-asks
	 * for the PIN when idle, and a re-PIN costs seconds (#2998).
	 */
	private const PIN_REFRESH_TTL = 12 * HOUR_IN_SECONDS;

	/** Longest life of a PIN-minted access token, whatever a filter asks for (#2998). */
	private const PIN_ACCESS_TTL = 30 * MINUTE_IN_SECONDS;

	/** The `amr` claim value, and the session registry `auth` value, of a PIN-minted session. */
	private const PIN_MARK = 'pin';

	/**
	 * The single instance of the class.
	 *
	 * @var null|Auth
	 */
	private static $instance = null;

	/**
	 * Session storage.
	 *
	 * @var Session_Registry
	 */
	private $sessions;

	/**
	 * User id last authenticated from a WCPOS token; 0 when none.
	 *
	 * @var int
	 */
	private $token_user_id = 0;

	/**
	 * Whether the token last authenticated is PIN-marked (claim or session entry).
	 *
	 * @var bool
	 */
	private $token_is_pin = false;

	/**
	 * The parent session (refresh JTI) of the token last authenticated; '' when none.
	 *
	 * @var string
	 */
	private $token_refresh_jti = '';

	/**
	 * Constructor is private to prevent direct instantiation.
	 * Or Auth::instance() instead.
	 */
	public function __construct() {
		$this->sessions = new Session_Registry();
	}

	/**
	 * Get the session registry.
	 *
	 * @return Session_Registry
	 */
	public function sessions(): Session_Registry {
		return $this->sessions;
	}

	/**
	 * Gets the singleton instance.
	 *
	 * @return Auth
	 */
	public static function instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * On `wp_logout`: end the web POS session named by this browser's cookie.
	 *
	 * Sessions of native apps and other browsers stay live. The cookie itself is left alone.
	 *
	 * @param mixed $user_id ID of the user logging out.
	 */
	public static function revoke_web_session_on_logout( $user_id ): void {
		if ( absint( $user_id ) > 0 ) {
			self::instance()->cleanup_previous_web_session( absint( $user_id ) );
		}
	}

	/**
	 * On `password_reset`: end every POS session of the user.
	 *
	 * @param mixed $user User whose password is being reset.
	 */
	public static function revoke_sessions_on_password_reset( $user ): void {
		if ( $user instanceof WP_User ) {
			self::instance()->revoke_all_refresh_tokens( $user->ID );
		}
	}

	/**
	 * On `profile_update`: end every POS session of the user when the password changed.
	 *
	 * @param mixed $user_id       ID of the updated user.
	 * @param mixed $old_user_data User data before the update.
	 */
	public static function revoke_sessions_on_password_change( $user_id, $old_user_data = null ): void {
		$user = get_userdata( absint( $user_id ) );

		if ( $old_user_data instanceof WP_User && $user instanceof WP_User && $old_user_data->user_pass !== $user->user_pass ) {
			self::instance()->revoke_all_refresh_tokens( $user->ID );
		}
	}

	/**
	 * Extract a WCPOS token from an authorization value.
	 *
	 * @param mixed $auth_value Authorization value.
	 *
	 * @return null|string
	 */
	public function extract_token( $auth_value ): ?string {
		if ( ! \is_string( $auth_value ) || '' === $auth_value ) {
			return null;
		}

		// Match the old sscanf( 'Bearer %s' ) semantics exactly: any run of
		// whitespace after the scheme, token = the next non-whitespace run.
		if ( 1 === preg_match( '/^Bearer\s+(\S+)/', $auth_value, $matches ) ) {
			return $matches[1];
		}

		return 1 === preg_match( '/^[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+$/', $auth_value ) ? $auth_value : null;
	}

	/**
	 * Authenticate the current request from its WCPOS token.
	 *
	 * @return false|int|WP_Error User ID, validation error, or false when no WCPOS token is present.
	 */
	public function authenticate_request() {
		$this->token_user_id     = 0;
		$this->token_is_pin      = false;
		$this->token_refresh_jti = '';
		$auth_header             = $this->get_auth_header();
		$token                   = $this->extract_token( $auth_header );
		if ( null === $token ) {
			return false;
		}

		$decoded_token = $this->validate_token( $token );
		if ( is_wp_error( $decoded_token ) ) {
			return $decoded_token;
		}

		$this->token_user_id     = absint( $decoded_token->data->user->id );
		$this->token_refresh_jti = isset( $decoded_token->refresh_jti ) ? (string) $decoded_token->refresh_jti : '';
		// Either mark is enough (fail closed): the signed claim, or the server-side entry.
		$this->token_is_pin = $this->has_pin_claim( $decoded_token )
			|| ( isset( $decoded_token->refresh_jti ) && $this->is_pin_session( $this->token_user_id, (string) $decoded_token->refresh_jti ) );

		return $this->token_user_id;
	}

	/**
	 * Whether the token last authenticated was minted by a Cashier PIN (#2998).
	 */
	public function token_is_pin(): bool {
		return $this->token_is_pin;
	}

	/**
	 * Whether a decoded token carries the PIN `amr` claim.
	 *
	 * @param object $decoded Decoded token.
	 */
	private function has_pin_claim( $decoded ): bool {
		return isset( $decoded->amr ) && self::PIN_MARK === $decoded->amr;
	}

	/**
	 * Whether the stored session entry is marked as PIN-minted.
	 *
	 * @param int    $user_id User ID.
	 * @param string $jti     Refresh token JTI.
	 */
	private function is_pin_session( int $user_id, string $jti ): bool {
		return '' !== $jti && self::PIN_MARK === ( $this->sessions->entry( $user_id, $jti )['auth'] ?? '' );
	}

	/**
	 * Put the PIN `amr` claim on a payload, after every before-sign filter so none can drop it.
	 *
	 * @param mixed $payload Filtered payload.
	 *
	 * @return mixed
	 */
	private function mark_pin_payload( $payload ) {
		if ( \is_object( $payload ) ) {
			$payload->amr = self::PIN_MARK;
		} else {
			$payload        = (array) $payload;
			$payload['amr'] = self::PIN_MARK;
		}

		return $payload;
	}

	/**
	 * The user the last authenticate_request() verified a WCPOS token for, or 0.
	 */
	public function token_user_id(): int {
		return $this->token_user_id;
	}

	/**
	 * Get authorization header/param value.
	 *
	 * Checks multiple sources for the authorization token:
	 * 1. HTTP_AUTHORIZATION server variable (standard)
	 * 2. REDIRECT_HTTP_AUTHORIZATION (Apache CGI workaround)
	 * 3. authorization query parameter, on REST requests only (for hosts that strip auth headers; never a page load)
	 *
	 * @return false|string The authorization value or false if not found.
	 */
	public function get_auth_header() {
		// Check HTTP_AUTHORIZATION (not empty - htaccess SetEnvIf can set empty value).
		if ( ! empty( $_SERVER['HTTP_AUTHORIZATION'] ) ) {
			return sanitize_text_field( wp_unslash( $_SERVER['HTTP_AUTHORIZATION'] ) );
		}

		// Check REDIRECT_HTTP_AUTHORIZATION (Apache CGI).
		if ( ! empty( $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ) ) {
			return sanitize_text_field( wp_unslash( $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ) );
		}

		// Query param: REST requests only. A token in a page URL must never sign a browser in.
		if ( ! empty( $_GET['authorization'] ) && $this->is_rest_request() ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a bearer credential, not a form.
			return sanitize_text_field( wp_unslash( $_GET['authorization'] ) );
		}

		return false;
	}

	/**
	 * Whether the current request is served by the REST API.
	 *
	 * `?authorization=` is the till's fallback for hosts that strip the Authorization
	 * header, so it is a REST credential only. Identity is usually resolved from
	 * WP::init(), before parse_request defines REST_REQUEST, so the URL is matched the
	 * way core's rest_api_loaded() will route it. Every test here is strict. A REST
	 * request this misses is still authenticated by API::rest_authentication_errors()
	 * once REST_REQUEST is defined; a page load it wrongly accepted would be signed in.
	 *
	 * @return bool
	 */
	private function is_rest_request(): bool {
		if ( \defined( 'REST_REQUEST' ) && REST_REQUEST ) {
			return true;
		}

		// Only the theme front controller (index.php) routes to REST: never wp-admin,
		// admin-ajax.php, wp-login.php, xmlrpc.php or wp-cron.php.
		if ( ! wp_using_themes() ) {
			return false;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- routing marker only.
		if ( ! empty( $_GET['rest_route'] ) && \is_string( $_GET['rest_route'] ) ) {
			return true;
		}

		// The /wp-json/ path form exists only as a rewrite rule.
		if ( '' === (string) get_option( 'permalink_structure' ) ) {
			return false;
		}

		$uri       = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_unslash( $_SERVER['REQUEST_URI'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- only matched against a prefix.
		$path      = trim( (string) wp_parse_url( $uri, PHP_URL_PATH ), '/' );
		$home_path = trim( (string) wp_parse_url( home_url(), PHP_URL_PATH ), '/' );
		if ( '' !== $home_path ) {
			$path = trim( (string) preg_replace( '|^' . preg_quote( $home_path, '|' ) . '|i', '', $path ), '/' );
		}

		return 1 === preg_match( '#^(?:index\.php/)?' . preg_quote( rest_get_url_prefix(), '#' ) . '(?:/|$)#', $path );
	}

	/**
	 * Generate a secret key if it doesn't exist, or return the existing one.
	 *
	 * @return string
	 */
	public function get_secret_key(): string {
		$secret_key = get_option( 'woocommerce_pos_secret_key' );
		if ( false === $secret_key || empty( $secret_key ) ) {
			$secret_key = wp_generate_password( 64, true, true );
			update_option( 'woocommerce_pos_secret_key', $secret_key );
		}

		return $secret_key;
	}

	/**
	 * Get refresh token secret key (separate from access token key for security).
	 *
	 * @return string
	 */
	public function get_refresh_secret_key(): string {
		$secret_key = get_option( 'woocommerce_pos_refresh_secret_key' );
		if ( false === $secret_key || empty( $secret_key ) ) {
			$secret_key = wp_generate_password( 64, true, true );
			update_option( 'woocommerce_pos_refresh_secret_key', $secret_key );
		}

		return $secret_key;
	}

	/**
	 * Validate the provided JWT token.
	 *
	 * @param string $token      The JWT token.
	 * @param string $token_type The token type: 'access' or 'refresh'.
	 *
	 * @return object|WP_Error
	 */
	public function validate_token( $token = '', $token_type = 'access' ) {
		try {
			$secret_key    = 'refresh' === $token_type ? $this->get_refresh_secret_key() : $this->get_secret_key();
			$decoded_token = JWT::decode( $token, new Key( $secret_key, 'HS256' ) ); // @phpstan-ignore-line

			// The Token is decoded now validate the iss.
			if ( get_bloginfo( 'url' ) != $decoded_token->iss ) {
				// The iss do not match, return error.
				return new WP_Error(
					'woocommmerce_pos_auth_bad_iss',
					'The iss do not match with this server',
					array( 'status' => 403 )
				);
			}

			// Validate token type.
			if ( ! isset( $decoded_token->type ) || $decoded_token->type !== $token_type ) {
				return new WP_Error(
					'woocommmerce_pos_auth_invalid_token_type',
					'Invalid token type',
					array( 'status' => 403 )
				);
			}

			// So far so good, validate the user id in the token.
			if ( ! isset( $decoded_token->data->user->id ) ) {
				// No user id in the token, abort!!
				return new WP_Error(
					'woocommmerce_pos_auth_bad_request',
					'User ID not found in the token',
					array(
						'status' => 403,
					)
				);
			}

			// Check if access token is blacklisted (for instant revocation)
			// We check both the access token's own JTI and its parent refresh_jti.
			if ( 'access' === $token_type ) {
				// Check if this specific access token is blacklisted.
				if ( isset( $decoded_token->jti ) && $this->is_token_blacklisted( $decoded_token->jti ) ) {
					return new WP_Error(
						'woocommerce_pos_auth_token_revoked',
						'Access token has been revoked',
						array( 'status' => 403 )
					);
				}

				// Check if the parent session (refresh token) is blacklisted
				// This catches ALL access tokens for a revoked session.
				if ( isset( $decoded_token->refresh_jti ) && $this->is_token_blacklisted( $decoded_token->refresh_jti ) ) {
					return new WP_Error(
						'woocommerce_pos_auth_session_revoked',
						'Session has been revoked',
						array( 'status' => 403 )
					);
				}

				// The session registry is authoritative; the blacklist transient above is only a
				// fast path that can be evicted or purged. Once the session is live, record that,
				// so eviction can tell a device working right now from one unseen for a week.
				if ( isset( $decoded_token->refresh_jti ) ) {
					$user_id     = absint( $decoded_token->data->user->id );
					$refresh_jti = (string) $decoded_token->refresh_jti;

					if ( ! $this->sessions->is_live( $user_id, $refresh_jti ) ) {
						return new WP_Error(
							'woocommerce_pos_auth_session_revoked',
							'Session has been revoked',
							array( 'status' => 403 )
						);
					}

					$this->sessions->touch( $user_id, $refresh_jti );
				}
			}

			// Everything looks good return the decoded token.
			return $decoded_token;
		} catch ( \WCPOS\Vendor\Firebase\JWT\ExpiredException $e ) {
			return new WP_Error(
				'woocommerce_pos_auth_token_expired',
				'Token expired',
				array( 'status' => 403 )
			);
		} catch ( Exception $e ) {
			// Something is wrong trying to decode the token, send back the error.
			return new WP_Error(
				'woocommmerce_pos_auth_invalid_token',
				$e->getMessage(),
				array(
					'status' => 403,
				)
			);
		}
	}

	/**
	 * Generate an access token for the provided user (short-lived).
	 *
	 * @param WP_User $user        The user object.
	 * @param string  $refresh_jti Optional refresh token JTI to link access token to session.
	 *
	 * @return string|WP_Error
	 */
	public function generate_access_token( WP_User $user, string $refresh_jti = '' ) {
		$token_data = $this->generate_access_token_data( $user, $refresh_jti );

		if ( is_wp_error( $token_data ) ) {
			return $token_data;
		}

		return $token_data['token'];
	}

	/**
	 * Generate an access token and return the token metadata used by callers.
	 *
	 * @param WP_User $user        The user object.
	 * @param string  $refresh_jti Optional refresh token JTI to link access token to session.
	 * @param bool    $pin         Whether the session was minted by a Cashier PIN.
	 *
	 * @return array|WP_Error
	 */
	private function generate_access_token_data( WP_User $user, string $refresh_jti = '', bool $pin = false ) {
		// First thing, check the secret key if not exist return a error.
		if ( ! $this->get_secret_key() ) {
			return new WP_Error(
				'woocommerce_pos_jwt_auth_bad_config',
				__( 'JWT is not configured properly, please contact the admin', 'woocommerce-pos' ),
				array(
					'status' => 403,
				)
			);
		}

		/** Valid credentials, the user exists create the according Token */
		$issued_at = time();
		$expire    = $this->get_access_token_expire( $issued_at );

		// Generate unique JTI for access token.
		$jti = wp_generate_uuid4();

		$token = array(
			'iss'  => get_bloginfo( 'url' ),
			'iat'  => $issued_at,
			'exp'  => $expire,
			'jti'  => $jti,
			'type' => 'access',
			'data' => array(
				'user' => array(
					'id' => $user->data->ID,
				),
			),
		);

		// Link to refresh token if provided.
		if ( ! empty( $refresh_jti ) ) {
			$token['refresh_jti'] = $refresh_jti;
		}

		/*
		 * Let the user modify the access token data before the sign.
		 *
		 * @param {array} $token
		 * @param {WP_User} $user
		 *
		 * @returns {array} Token
		 *
		 * @since 1.8.0
		 *
		 * @hook wcpos_jwt_access_token_before_sign
		 */
		$payload = apply_filters( 'wcpos_jwt_access_token_before_sign', $token, $user );
		$payload = apply_filters_deprecated( 'woocommerce_pos_jwt_access_token_before_sign', array( $payload, $user ), '2.0.0', 'wcpos_jwt_access_token_before_sign' );
		if ( $pin ) {
			// After every filter: the mark, 30 minutes at most, and the link to the 12-hour
			// session, which validate_token() needs to check the session is still live.
			if ( '' === $refresh_jti ) {
				return new WP_Error( 'woocommerce_pos_auth_session_not_stored', __( 'The sign-in could not be saved, please try again.', 'woocommerce-pos' ), array( 'status' => 503 ) );
			}
			$payload = $this->mark_pin_payload( $payload );
			$exp     = $this->get_payload_claim( $payload, 'exp' );
			$exp     = min( null === $exp ? $expire : (int) $exp, $issued_at + self::PIN_ACCESS_TTL );
			if ( \is_object( $payload ) ) {
				$payload->exp         = $exp;
				$payload->refresh_jti = $refresh_jti;
			} else {
				$payload['exp']         = $exp;
				$payload['refresh_jti'] = $refresh_jti;
			}
		}
		$token = JWT::encode( $payload, $this->get_secret_key(), 'HS256' );

		$expires_at        = $this->get_payload_claim( $payload, 'exp' );
		$access_jti        = $this->get_payload_claim( $payload, 'jti' );
		$linked_refresh_jti = $this->get_payload_claim( $payload, 'refresh_jti' );

		$expires_at = null === $expires_at ? $expire : (int) $expires_at;
		$access_jti = null === $access_jti ? $jti : (string) $access_jti;

		if ( null !== $linked_refresh_jti ) {
			$linked_refresh_jti = (string) $linked_refresh_jti;
			$this->sessions->record_access_expiry( $user->ID, $linked_refresh_jti, $expires_at );
		}

		return array(
			'token'       => $token,
			'expires_at'  => $expires_at,
			'jti'         => $access_jti,
			'refresh_jti' => $linked_refresh_jti,
		);
	}

	/**
	 * Generate a refresh token for the provided user (long-lived).
	 *
	 * @param WP_User $user The user object.
	 *
	 * @return string|WP_Error
	 */
	public function generate_refresh_token( WP_User $user ) {
		return $this->issue_refresh_token( $user );
	}

	/**
	 * Sign a new refresh token or reissue one for an existing session.
	 *
	 * @param WP_User     $user       The user object.
	 * @param string      $jti        Existing session JTI, or empty to create one.
	 * @param int         $expire     Existing session expiry.
	 * @param string|null $issued_jti JTI recorded by this issuance, null when none was.
	 * @param bool        $pin        Whether a new session is minted by a Cashier PIN.
	 *
	 * @return string|WP_Error
	 */
	private function issue_refresh_token( WP_User $user, string $jti = '', int $expire = 0, ?string &$issued_jti = null, bool $pin = false ) {
		$issued_jti = null;
		// First thing, check the secret key if not exist return a error.
		if ( ! $this->get_refresh_secret_key() ) {
			return new WP_Error(
				'woocommerce_pos_jwt_auth_bad_config',
				__( 'JWT is not configured properly, please contact the admin', 'woocommerce-pos' ),
				array(
					'status' => 403,
				)
			);
		}

		/** Valid credentials, the user exists create the according Token */
		$issued_at = time();
		$reuse     = '' !== $jti;
		$expire    = $reuse ? $expire : $this->get_refresh_token_expire( $issued_at );
		if ( $reuse ) {
			// A reused PIN session keeps its mark and never outlives its stored expiry.
			$entry = $this->sessions->entry( $user->ID, $jti );
			if ( self::PIN_MARK === ( $entry['auth'] ?? '' ) ) {
				$pin    = true;
				$expire = min( $expire, (int) $entry['expires'] );
			}
		} elseif ( $pin ) {
			$expire = min( $expire, $issued_at + self::PIN_REFRESH_TTL );
		}

		// Generate unique JTI (JWT ID) for refresh token tracking.
		$jti = $reuse ? $jti : wp_generate_uuid4();

		$token = array(
			'iss'  => get_bloginfo( 'url' ),
			'iat'  => $issued_at,
			'exp'  => $expire,
			'jti'  => $jti,
			'type' => 'refresh',
			'data' => array(
				'user' => array(
					'id' => $user->data->ID,
				),
			),
		);

		/**
		 * Let the user modify the refresh token data before the sign.
		 *
		 * @param array $token
		 * @param WP_User $user
		 *
		 * @returns array Token
		 *
		 * @since 1.8.0
		 *
		 * @hook wcpos_jwt_refresh_token_before_sign
		 */
		$token = apply_filters( 'wcpos_jwt_refresh_token_before_sign', $token, $user );
		$token = apply_filters_deprecated( 'woocommerce_pos_jwt_refresh_token_before_sign', array( $token, $user ), '2.0.0', 'wcpos_jwt_refresh_token_before_sign' );
		if ( $pin ) {
			$token = $this->mark_pin_payload( $token );
		}
		$token = JWT::encode( $token, $this->get_refresh_secret_key(), 'HS256' );

		if ( $reuse ) {
			$this->sessions->touch( $user->ID, $jti );

			return $token;
		}

		// Store refresh token JTI for potential revocation.
		$evicted   = $this->sessions->record( $user->ID, $jti, $expire, Session_Context::from_request(), $pin );
		if ( null === $evicted ) {
			return new WP_Error(
				'woocommerce_pos_auth_session_not_stored',
				__( 'The sign-in could not be saved, please try again.', 'woocommerce-pos' ),
				array( 'status' => 503 )
			);
		}
		$issued_jti = $jti;
		$issued_at = time();
		foreach ( $evicted as $evicted_jti => $token_data ) {
			/*
			 * Blacklist ONLY a session that can still hold a live access token. An eviction
			 * is not a revoke: clearing a bloated row can drop thousands of long-dead
			 * sessions at once, and a transient for each would guard nothing — an expired
			 * access token is already rejected on its own `exp` claim, and the refresh token
			 * dies with the meta entry (`is_live()` requires the entry). This
			 * also bounds each transient this path writes to one access-token lifetime,
			 * rather than the refresh-token expiry `get_access_token_blacklist_ttl()` falls
			 * back to for a session with no recorded access-token expiry.
			 */
			$horizon = $this->access_token_horizon( $token_data );
			if ( $horizon > $issued_at ) {
				$this->blacklist_token( $evicted_jti, $horizon - $issued_at );
			}
		}

		return $token;
	}

	/**
	 * Generate both access and refresh tokens.
	 *
	 * @param WP_User $user The user object.
	 * @param bool    $pin  Whether the pair is minted by a Cashier PIN: marked, and its refresh capped at 12 h.
	 *
	 * @throws \Throwable When token validation or access signing fails.
	 *
	 * @return array|WP_Error
	 */
	public function generate_token_pair( WP_User $user, bool $pin = false ) {
		// Generate refresh token first to get its JTI.
		$issued_jti    = null;
		$refresh_token = $this->issue_refresh_token( $user, '', 0, $issued_jti, $pin );
		if ( is_wp_error( $refresh_token ) ) {
			return $refresh_token;
		}

		try {
			$decoded_refresh = $this->validate_token( $refresh_token, 'refresh' );
			if ( is_wp_error( $decoded_refresh ) ) {
				return $this->discard_issued_session( $user, $issued_jti, $decoded_refresh );
			}
			$access_token_data = $this->generate_access_token_data( $user, $decoded_refresh->jti ?? '', $pin );
			if ( is_wp_error( $access_token_data ) ) {
				return $this->discard_issued_session( $user, $issued_jti, $access_token_data );
			}
		} catch ( \Throwable $failure ) {
			$this->discard_issued_session( $user, $issued_jti, null );
			throw $failure;
		}

		return array(
			'access_token'  => $access_token_data['token'],
			'refresh_token' => $refresh_token,
			'token_type'    => 'Bearer',
			'expires_at'    => (int) $access_token_data['expires_at'],
		);
	}

	/**
	 * Drop the session entry a failed pair issuance just recorded.
	 *
	 * The refresh token is signed and its session recorded before the access token
	 * exists, so a failure after that point would otherwise leave a session the
	 * Sessions screen lists for up to the refresh lifetime with no token behind it.
	 * Only the entry this call allocated goes; a reused session or another tab's
	 * grant is never touched. Removal uses the JTI the service generated, not a
	 * token a filter may have altered.
	 *
	 * @param WP_User       $user       The user.
	 * @param string|null   $issued_jti JTI recorded by this issuance, null when none was.
	 * @param WP_Error|null $error      The failure to hand back.
	 *
	 * @return WP_Error|null
	 */
	private function discard_issued_session( WP_User $user, ?string $issued_jti, ?WP_Error $error ): ?WP_Error {
		if ( null !== $issued_jti && '' !== $issued_jti ) {
			$this->sessions->revoke( $user->ID, $issued_jti );
		}

		return $error;
	}

	/**
	 * Get user's data (minimal set for security).
	 *
	 * @param WP_User $user The user object.
	 * @param bool    $is_web_frontend Whether this is the web frontend context.
	 *                                 When true, manages web session cookie to prevent
	 *                                 session proliferation on page refresh.
	 * @param bool    $pin             Whether the session is minted by a Cashier PIN (the PIN route).
	 *                                 Also true whenever this request is itself authenticated by a
	 *                                 PIN-marked token of this user, so no mint path drops the mark.
	 *
	 * @return array
	 */
	public function get_user_data( WP_User $user, bool $is_web_frontend = false, bool $pin = false ): array {
		// Inherited from this request's PIN token, not the PIN route: its own live parent session or nothing (#2998).
		$inherited = ! $pin && $this->token_is_pin() && $user->ID === $this->token_user_id();
		$pin       = $pin || $inherited;
		$jti       = $inherited ? $this->token_refresh_jti : ( $is_web_frontend && isset( $_COOKIE['wcpos_web_session_jti'] ) ? sanitize_text_field( wp_unslash( $_COOKIE['wcpos_web_session_jti'] ) ) : '' );
		$session   = '' !== $jti && $this->sessions->is_live( $user->ID, $jti ) ? $this->sessions->entry( $user->ID, $jti ) : array();
		// A PIN session never reuses a session that is not itself PIN-marked.
		if ( $pin && self::PIN_MARK !== ( $session['auth'] ?? '' ) ) {
			$session = array();
		}
		if ( $inherited && empty( $session ) ) {
			return array();
		}
		if ( ! empty( $session ) && ( $inherited || $session['expires'] > time() + self::WEB_SESSION_REUSE_MIN_REMAINING ) ) {
			$reused  = self::PIN_MARK === ( $session['auth'] ?? '' );
			$refresh = $this->issue_refresh_token( $user, $jti, (int) $session['expires'] );
			$access  = $this->generate_access_token_data( $user, $jti, $reused );
			if ( is_wp_error( $refresh ) || is_wp_error( $access ) ) {
				return array();
			}
			$tokens = array(
				'access_token'  => $access['token'],
				'refresh_token' => $refresh,
				'token_type'    => 'Bearer',
				'expires_at'    => (int) $access['expires_at'],
			);
		} else {
			$tokens = $this->generate_token_pair( $user, $pin );
		}

		if ( is_wp_error( $tokens ) ) {
			return array();
		}
		$capabilities = Access_Section::effective_capabilities( $user );
		if ( $pin ) {
			// The PIN route's own credential is the caller's, so the ceiling filter is not active for the target here.
			$capabilities = array_values( array_intersect( $capabilities, Pin_Session_Ceiling::capabilities() ) );
		}

		// Track the browser session for page-load reuse and WordPress logout.
		if ( $is_web_frontend ) {
			$this->set_web_session_cookie( $tokens['refresh_token'] );
		}

		return array(
			'uuid'         => Cashier::instance()->get_cashier_uuid( $user ),
			'id'           => $user->ID,
			'username'     => $user->user_login,
			'email'        => $user->user_email,
			'first_name'   => $user->user_firstname,
			'last_name'    => $user->user_lastname,
			'nice_name'    => $user->user_nicename,
			'display_name' => $user->display_name,
			'roles'        => array_values( $user->roles ),
			// The helper reports effective grants, including role-editor denies.
			'capabilities' => $capabilities,
			// The offline PIN unlock verifier, or null (roadmap#634, DESIGN.md contract 1).
			'pin_verifier' => $this->pin_verifier( $user ),
			'avatar_url'   => get_avatar_url( $user->ID ),
			// Token data.
			'access_token'  => $tokens['access_token'],
			'refresh_token' => $tokens['refresh_token'],
			'token_type'    => $tokens['token_type'],
			'expires_at'    => $tokens['expires_at'],
		);
	}

	/**
	 * Get minimal user data for redirect (security-focused).
	 *
	 * @param WP_User $user The user object.
	 *
	 * @return array
	 */
	public function get_redirect_data( WP_User $user ): array {
		$tokens = $this->generate_token_pair( $user );
		if ( is_wp_error( $tokens ) ) {
			return array();
		}

		// Only return essential data for redirect URL.
		return array(
			'access_token'  => $tokens['access_token'],
			'refresh_token' => $tokens['refresh_token'],
			'token_type'    => $tokens['token_type'],
			'expires_at'    => $tokens['expires_at'],
			// Get basic user data for display, other data will be fetched from the server.
			'uuid'          => Cashier::instance()->get_cashier_uuid( $user ),
			'id'            => $user->ID,
			'display_name'  => $user->display_name,
		);
	}

	/**
	 * Refresh an access token using a valid refresh token.
	 *
	 * @param string $refresh_token The refresh token.
	 *
	 * @return array|WP_Error
	 */
	public function refresh_access_token( string $refresh_token ) {
		$decoded = $this->validate_token( $refresh_token, 'refresh' );
		if ( is_wp_error( $decoded ) ) {
			return $decoded;
		}

		/*
		 * Before the first row read on this path. A refresh loads the whole session row —
		 * `is_live()` below, then `refresh_activity()` — so it needs
		 * the same protection a login has against a row too large to read (#1776).
		 * Validating an ACCESS token READS the row through `is_live()` but never writes it,
		 * and runs no guard because `guard_row()` can write; the read primes the user meta
		 * cache that WordPress fills anyway to read the user's capabilities, so it adds no query.
		 */
		$this->sessions->guard_row( absint( $decoded->data->user->id ) );

		// Check if refresh token is still valid (not revoked).
		if ( ! $this->sessions->is_live( $decoded->data->user->id, $decoded->jti ?? '' ) ) {
			return new WP_Error(
				'woocommerce_pos_auth_refresh_token_revoked',
				'Refresh token has been revoked',
				array( 'status' => 403 )
			);
		}

		$user = get_user_by( 'id', $decoded->data->user->id );
		if ( ! $user ) {
			return new WP_Error(
				'woocommerce_pos_auth_user_not_found',
				'User not found',
				array( 'status' => 404 )
			);
		}

		// The session is kept, so the same token works again if the right is given back.
		if ( ! user_can( $user, 'access_woocommerce_pos' ) ) {
			return new WP_Error(
				'woocommerce_pos_auth_no_pos_access',
				'User does not have access to the POS',
				array( 'status' => 403 )
			);
		}

		// Update last_active timestamp for this session.
		$this->update_session_activity( $decoded->data->user->id, $decoded->jti ?? '' );

		// Generate new access token with link to refresh token (refresh token stays the same).
		// It keeps the PIN mark: copied from the claim, or from the session entry.
		$pin                   = $this->has_pin_claim( $decoded ) || $this->is_pin_session( (int) $user->ID, (string) ( $decoded->jti ?? '' ) );
		$new_access_token_data = $this->generate_access_token_data( $user, $decoded->jti ?? '', $pin );
		if ( is_wp_error( $new_access_token_data ) ) {
			return $new_access_token_data;
		}

		return array(
			'access_token' => $new_access_token_data['token'],
			'token_type'   => 'Bearer',
			'expires_at'   => (int) $new_access_token_data['expires_at'],
		);
	}

	/**
	 * Revoke JWT Token by JTI.
	 *
	 * @param int    $user_id The user ID.
	 * @param string $jti            The token JTI.
	 *
	 * @return bool
	 */
	public function revoke_refresh_token( int $user_id, string $jti ): bool {
		return $this->sessions->revoke( $user_id, $jti );
	}

	/**
	 * Revoke all refresh tokens for a user.
	 *
	 * @param int $user_id The user ID.
	 *
	 * @return bool
	 */
	/**
	 * Revoke all refresh tokens for a user with blacklisting.
	 *
	 * @param int $user_id The user ID.
	 *
	 * @return bool
	 */
	public function revoke_all_refresh_tokens( int $user_id ): bool {
		$refresh_tokens = $this->sessions->entries( $user_id );

		// Blacklist all sessions for instant access token invalidation. The expiry
		// policy is only consulted when there is something to blacklist.
		if ( array() !== $refresh_tokens ) {
			$issued_at     = time();
			$access_expire = $this->get_access_token_expire( $issued_at );

			foreach ( $refresh_tokens as $jti => $token_data ) {
				$ttl = $this->get_access_token_blacklist_ttl( $token_data, $issued_at, $access_expire );
				$this->blacklist_token( $jti, $ttl );
			}
		}

		return $this->sessions->revoke_all( $user_id );
	}

	/**
	 * Get all active sessions for a user.
	 *
	 * @param int $user_id The user ID.
	 *
	 * @return array
	 */
	public function get_user_sessions( int $user_id ): array {
		return $this->sessions->list( $user_id );
	}

	/**
	 * Revoke a specific session by JTI (alias for revoke_refresh_token for clarity).
	 *
	 * @param int    $user_id The user ID.
	 * @param string $jti            The token JTI.
	 *
	 * @return bool
	 */
	public function revoke_session( int $user_id, string $jti ): bool {
		return $this->revoke_refresh_token( $user_id, $jti );
	}

	/**
	 * Revoke all sessions except the current one.
	 *
	 * @param int    $user_id The user ID.
	 * @param string $current_jti The current token JTI.
	 *
	 * @return bool
	 */
	/**
	 * Revoke all sessions except the current one, with blacklisting.
	 *
	 * @param int    $user_id The user ID.
	 * @param string $current_jti The current token JTI.
	 *
	 * @return bool
	 */
	public function revoke_all_sessions_except( int $user_id, string $current_jti ): bool {
		$refresh_tokens = $this->sessions->entries( $user_id );
		if ( array() === $refresh_tokens ) {
			// No row (or nothing in it): nothing to blacklist, nothing to rewrite.
			return false;
		}

		// Blacklist all sessions except current for instant access token invalidation.
		$issued_at     = time();
		$access_expire = $this->get_access_token_expire( $issued_at );

		foreach ( $refresh_tokens as $jti => $token_data ) {
			if ( $jti !== $current_jti ) {
				$ttl = $this->get_access_token_blacklist_ttl( $token_data, $issued_at, $access_expire );
				$this->blacklist_token( $jti, $ttl );
			}
		}

		return $this->sessions->keep_only( $user_id, $current_jti );
	}

	/**
	 * Update last_active timestamp for a session.
	 *
	 * @param int    $user_id The user ID.
	 * @param string $jti            The token JTI.
	 *
	 * @return bool
	 */
	public function update_session_activity( int $user_id, string $jti ): bool {
		return $this->sessions->refresh_activity( $user_id, $jti );
	}

	/**
	 * Check if the current user can manage sessions for the target user.
	 *
	 * @param int $target_user_id The target user ID.
	 *
	 * @return bool
	 */
	public function can_manage_user_sessions( int $target_user_id ): bool {
		$current_user_id = get_current_user_id();

		// User can manage their own sessions.
		if ( $current_user_id === $target_user_id ) {
			return true;
		}

		// Administrators can manage anyone's sessions.
		if ( current_user_can( 'manage_options' ) ) {
			return true;
		}

		// Shop managers manage everyone's sessions except an administrator's:
		// the staff rule (#1918) — WooCommerce likewise refuses a manager acting on an administrator.
		if ( current_user_can( 'manage_woocommerce' ) ) {
			return ! $this->is_administrator_anywhere( $target_user_id );
		}

		return false;
	}

	/**
	 * Whether a user administers this site or, on a network, any site.
	 *
	 * POS sessions are one network-wide user-meta row with no site id, so a manager on one
	 * subsite must not reach the sessions of a user who is an administrator on another.
	 *
	 * @param int $user_id The user to check.
	 */
	private function is_administrator_anywhere( int $user_id ): bool {
		if ( user_can( $user_id, 'manage_options' ) ) {
			return true;
		}
		if ( ! is_multisite() ) {
			return false;
		}
		if ( is_super_admin( $user_id ) ) {
			return true;
		}
		// Every site the user belongs to, archived, spam and deleted ones included: an administrator
		// of a parked site still must not be reachable by a manager elsewhere on the network.
		foreach ( array_keys( get_blogs_of_user( $user_id, true ) ) as $blog_id ) {
			// A WP_User built for a site id carries that site's capabilities; no blog switch needed.
			if ( ( new \WP_User( $user_id, '', (int) $blog_id ) )->has_cap( 'manage_options' ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Blacklist a token JTI (for instant revocation).
	 *
	 * Can be used for access token JTIs or refresh token JTIs (session).
	 * When a refresh_jti is blacklisted, all access tokens linked to it
	 * become invalid.
	 *
	 * @param string $jti Token JTI to blacklist.
	 * @param int    $ttl Time to live in seconds.
	 *
	 * @return bool
	 */
	public function blacklist_token( string $jti, int $ttl ): bool {
		if ( empty( $jti ) ) {
			return false;
		}

		// Use transient with TTL matching token expiration.
		return set_transient( "wcpos_blacklist_{$jti}", true, $ttl );
	}

	/**
	 * Revoke session and blacklist it for instant access token invalidation.
	 *
	 * By blacklisting the refresh_jti, ALL access tokens linked to this session
	 * become immediately invalid (they contain refresh_jti in their payload).
	 *
	 * @param int    $user_id The user ID.
	 * @param string $refresh_jti Refresh token JTI (session identifier).
	 *
	 * @return bool
	 */
	public function revoke_session_with_blacklist( int $user_id, string $refresh_jti ): bool {
		$session_data = $this->sessions->entry( $user_id, $refresh_jti );
		$ttl          = $this->get_access_token_blacklist_ttl( $session_data );

		// Revoke the refresh token (session) from user meta.
		$revoked = $this->revoke_session( $user_id, $refresh_jti );

		if ( $revoked ) {
			// Blacklist the session JTI - this invalidates ALL access tokens for this session
			// TTL covers the current policy and any access token expiry recorded for the session.
			$this->blacklist_token( $refresh_jti, $ttl );
		}

		return $revoked;
	}

	/**
	 * The last moment an access token minted against a session can still validate.
	 *
	 * @param array $token_data Stored session record.
	 *
	 * @return int Unix timestamp; 0 when the session carries no usable timestamp at all.
	 */
	private function access_token_horizon( array $token_data ): int {
		if ( isset( $token_data['access_expires'] ) ) {
			return (int) $token_data['access_expires'];
		}

		// Rows written before `access_expires` was recorded. The newest access token such a
		// session can hold was minted no later than its last recorded activity, so one
		// access-token lifetime past that moment is the outside limit.
		$last_seen = (int) ( $token_data['last_active'] ?? $token_data['created'] ?? 0 );

		return $last_seen > 0 ? $this->get_access_token_expire( $last_seen ) : 0;
	}

	/**
	 * Filters the JWT access token expire time.
	 * Default: 30 minutes for access tokens.
	 *
	 * @param int $issued_at Token issued timestamp.
	 *
	 * @return int Expire time.
	 *
	 * @since 1.8.0
	 *
	 * @hook wcpos_jwt_access_token_expire
	 */
	private function get_access_token_expire( int $issued_at ): int {
		$filtered = apply_filters( 'wcpos_jwt_access_token_expire', $issued_at + ( HOUR_IN_SECONDS / 2 ), $issued_at );
		return (int) apply_filters_deprecated( 'woocommerce_pos_jwt_access_token_expire', array( $filtered, $issued_at ), '2.0.0', 'wcpos_jwt_access_token_expire' );
	}

	/**
	 * Filters the JWT refresh token expire time.
	 * Default: 30 days for refresh tokens.
	 *
	 * @param int $issued_at Token issued timestamp.
	 *
	 * @return int Expire time.
	 *
	 * @since 1.8.0
	 *
	 * @hook wcpos_jwt_refresh_token_expire
	 */
	private function get_refresh_token_expire( int $issued_at ): int {
		$filtered = apply_filters( 'wcpos_jwt_refresh_token_expire', $issued_at + ( DAY_IN_SECONDS * 30 ), $issued_at );
		return (int) apply_filters_deprecated( 'woocommerce_pos_jwt_refresh_token_expire', array( $filtered, $issued_at ), '2.0.0', 'wcpos_jwt_refresh_token_expire' );
	}

	/**
	 * Read a top-level claim from a JWT payload array/object.
	 *
	 * @param mixed  $payload The filtered JWT payload.
	 * @param string $claim   The claim name.
	 *
	 * @return mixed|null
	 */
	private function get_payload_claim( $payload, string $claim ) {
		if ( \is_array( $payload ) && array_key_exists( $claim, $payload ) ) {
			return $payload[ $claim ];
		}

		if ( \is_object( $payload ) && isset( $payload->{$claim} ) ) {
			return $payload->{$claim};
		}

		return null;
	}

	/**
	 * Calculate blacklist TTL for a session.
	 *
	 * @param array    $session_data  Session metadata.
	 * @param null|int $issued_at     Current timestamp.
	 * @param null|int $access_expire Current access token expiry policy value.
	 *
	 * @return int
	 */
	private function get_access_token_blacklist_ttl(
		array $session_data = array(),
		?int $issued_at = null,
		?int $access_expire = null
	): int {
		$issued_at     = null === $issued_at ? time() : $issued_at;
		$access_expire = null === $access_expire ? $this->get_access_token_expire( $issued_at ) : $access_expire;

		if ( isset( $session_data['access_expires'] ) ) {
			$access_expire = max( $access_expire, (int) $session_data['access_expires'] );
		} elseif ( isset( $session_data['expires'] ) ) {
			$access_expire = max( $access_expire, (int) $session_data['expires'] );
		}

		return max( 0, $access_expire - $issued_at );
	}

	/**
	 * Check if a token JTI is blacklisted.
	 *
	 * Works for both access token JTIs and refresh token JTIs (sessions).
	 *
	 * @param string $jti Token JTI to check.
	 *
	 * @return bool
	 */
	private function is_token_blacklisted( string $jti ): bool {
		if ( empty( $jti ) ) {
			return false;
		}

		// Check transient.
		return false !== get_transient( "wcpos_blacklist_{$jti}" );
	}

	/**
	 * Revoke this browser's web session on WordPress logout.
	 *
	 * @param int $user_id The user ID.
	 */
	private function cleanup_previous_web_session( int $user_id ): void {
		$cookie_name = 'wcpos_web_session_jti';

		if ( ! isset( $_COOKIE[ $cookie_name ] ) ) {
			return;
		}

		$previous_jti = sanitize_text_field( wp_unslash( $_COOKIE[ $cookie_name ] ) );

		if ( empty( $previous_jti ) ) {
			return;
		}

		// Revoke the previous session (silently - don't care if it fails).
		$this->revoke_session( $user_id, $previous_jti );
	}

	/**
	 * The user's own offline PIN verifier, served only when a store they can open has Cashier
	 * PINs on and Cashier PINs are released; otherwise null, and the app offers no offline unlock for them.
	 *
	 * @param WP_User $user The user the payload is for.
	 *
	 * @return array{alg: string, iterations: int, salt: string, hash: string}|null
	 */
	private function pin_verifier( WP_User $user ): ?array {
		if ( ! Cashier_Pin::released() ) {
			return null;
		}
		$verifier = Cashier_Pin::verifier( $user->ID );
		if ( null === $verifier ) {
			return null;
		}
		foreach ( Cashier::instance()->get_accessible_stores( $user ) as $store ) {
			if ( $store instanceof Store && $store->get_cashier_pins() ) {
				return $verifier;
			}
		}

		return null;
	}

	/**
	 * Set a cookie to track the current web session JTI.
	 *
	 * @param string $refresh_token The refresh token to extract JTI from.
	 */
	private function set_web_session_cookie( string $refresh_token ): void {
		if ( headers_sent() ) {
			return;
		}

		$decoded = $this->validate_token( $refresh_token, 'refresh' );

		if ( is_wp_error( $decoded ) || empty( $decoded->jti ) ) {
			return;
		}

		$cookie_name = 'wcpos_web_session_jti';
		$jti         = $decoded->jti;
		$expires     = $decoded->exp ?? ( time() + DAY_IN_SECONDS * 30 );

		// Set cookie with same expiry as refresh token
		// Use httponly for security, but not secure flag as POS may run on localhost.
		setcookie(
			$cookie_name,
			$jti,
			array(
				'expires'  => $expires,
				'path'     => \defined( 'COOKIEPATH' ) ? COOKIEPATH : '/', // @phpstan-ignore-line
				'domain'   => \defined( 'COOKIE_DOMAIN' ) ? COOKIE_DOMAIN : '', // @phpstan-ignore-line
				'secure'   => is_ssl(),
				'httponly' => true,
				'samesite' => 'Lax',
			)
		);
	}
}
