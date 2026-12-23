<?php
/**
 * POS Auth API.
 *
 * @author   Paul Kilmurray <paul@kilbot.com>
 *
 * @see     http://wcpos.com
 * @package WCPOS\WooCommercePOS
 */

namespace WCPOS\WooCommercePOS\API\V1;

use WCPOS\WooCommercePOS\Abstracts\Store;
use WCPOS\WooCommercePOS\Logger;
use WCPOS\WooCommercePOS\Services\Auth as AuthService;
use WCPOS\WooCommercePOS\Services\Cashier as CashierService;
use WCPOS\WooCommercePOS\Services\Cashier_Pin;
use WCPOS\WooCommercePOS\Services\Credential_Lockout;
use WCPOS\WooCommercePOS\Sync\Store_Scope;
use WP_Error;
use WP_REST_Controller;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;
use WP_User;
use const WCPOS\WooCommercePOS\SHORT_NAME;

/**
 * Auth class.
 */
class Auth extends WP_REST_Controller {
	/**
	 * PIN attempts one peer may make per window, across every cashier. The bucket is the POS login
	 * page's own, so PIN and password guesses from one peer share one budget (DESIGN.md Q-B4).
	 */
	private const PIN_PEER_LIMIT = 10;

	/**
	 * PIN attempts per cashier per window, across every peer, so changing peers does not reset the
	 * count: the desk's "locks per cashier server-side" (DESIGN.md Q-B4).
	 */
	private const PIN_CASHIER_LIMIT = 10;

	/** Seconds a PIN failure keeps counting in the peer and cashier buckets, as on the login page (DESIGN.md Q-B4). */
	private const PIN_WINDOW = 900;

	/**
	 * Endpoint namespace.
	 *
	 * @var string
	 */
	protected $namespace = SHORT_NAME . '/v1';

	/**
	 * Route base.
	 *
	 * @var string
	 */
	protected $rest_base = 'auth';

	/**
	 * Stores constructor.
	 */
	public function __construct() {
	}

	/**
	 * Declare routes with special permission-gate handling.
	 *
	 * @return array<string, string[]> Route classifications.
	 */
	public function wcpos_route_classifications(): array {
		return array(
			'public'          => array(
				"/{$this->namespace}/{$this->rest_base}/test",
				"/{$this->namespace}/{$this->rest_base}/refresh",
			),
			'protocol_exempt' => array( "/{$this->namespace}/{$this->rest_base}/" ),
		);
	}

	/**
	 * Register the routes for the auth controller.
	 */
	public function register_routes(): void {
		// Test authorization method support (public endpoint).
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/test',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'test_authorization' ),
				'permission_callback' => '__return_true', // Public endpoint - no authentication required.
			)
		);

		// Refresh access token using refresh token.
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/refresh',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'refresh_token' ),
				'permission_callback' => '__return_true', // Public endpoint - validates refresh token internally.
				'args'                => array(
					'refresh_token' => array(
						'description' => __( 'The refresh token to use for generating a new access token.', 'woocommerce-pos' ),
						'type'        => 'string',
						'required'    => true,
					),
				),
			)
		);

		// Get user sessions.
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/sessions',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_sessions' ),
				'permission_callback' => array( $this, 'check_session_permissions' ),
				'args'                => array(
					'user_id' => array(
						'description'       => __( 'The user ID to get sessions for. Defaults to current user.', 'woocommerce-pos' ),
						'type'              => 'integer',
						'required'          => false,
						'validate_callback' => function ( $param ) {
							return is_numeric( $param );
						},
					),
				),
			)
		);

		// Delete all sessions or all except current.
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/sessions',
			array(
				'methods'             => WP_REST_Server::DELETABLE,
				'callback'            => array( $this, 'delete_all_sessions' ),
				'permission_callback' => array( $this, 'check_session_permissions' ),
				'args'                => array(
					'user_id'        => array(
						'description'       => __( 'The user ID to delete sessions for.', 'woocommerce-pos' ),
						'type'              => 'integer',
						'required'          => true,
						'validate_callback' => function ( $param ) {
							return is_numeric( $param );
						},
					),
					'except_current' => array(
						'description' => __( 'Whether to keep the current session.', 'woocommerce-pos' ),
						'type'        => 'boolean',
						'required'    => false,
						'default'     => false,
					),
				),
			)
		);

		// Delete specific session by JTI.
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/sessions/(?P<jti>[a-f0-9\-]+)',
			array(
				'methods'             => WP_REST_Server::DELETABLE,
				'callback'            => array( $this, 'delete_session' ),
				'permission_callback' => array( $this, 'check_session_permissions' ),
				'args'                => array(
					'jti'     => array(
						'description'       => __( 'The session JTI to delete.', 'woocommerce-pos' ),
						'type'              => 'string',
						'required'          => true,
						'validate_callback' => function ( $param ) {
							// Validate UUID format.
							return preg_match( '/^[a-f0-9\-]{36}$/i', $param );
						},
					),
					'user_id' => array(
						'description'       => __( 'The user ID that owns the session.', 'woocommerce-pos' ),
						'type'              => 'integer',
						'required'          => true,
						'validate_callback' => function ( $param ) {
							return is_numeric( $param );
						},
					),
				),
			)
		);

		// Get all users with active sessions (admin/manager only).
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/users/sessions',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_all_users_sessions' ),
				'permission_callback' => array( $this, 'check_admin_permissions' ),
			)
		);

		// Sign another cashier of this store in on the till by PIN (roadmap#634).
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/pin',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'verify_pin' ),
				'permission_callback' => array( $this, 'check_pin_permissions' ),
				'args'                => array(
					'user_id' => array(
						'description' => __( 'The cashier to sign in.', 'woocommerce-pos' ),
						'type'        => 'integer',
						'minimum'     => 1,
						'required'    => true,
					),
					'pin'     => array(
						'description'       => __( 'The cashier\'s PIN as typed.', 'woocommerce-pos' ),
						'type'              => 'string',
						'required'          => true,
						// The PIN is checked exactly as typed: never trimmed or otherwise sanitised.
						'validate_callback' => static function ( $param ) {
							return \is_string( $param );
						},
						'sanitize_callback' => static function ( $param ) {
							return $param;
						},
					),
				),
			)
		);
	}

	/**
	 * Sign another cashier in on this till by their PIN, as a new session for that cashier.
	 *
	 * Refusals before the PIN is checked count no attempt; the target refusal is one code and
	 * message for every reason, so the route never says which check failed. The PIN is never
	 * echoed or logged.
	 *
	 * @param WP_REST_Request $request The REST request object.
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public function verify_pin( WP_REST_Request $request ) {
		$cashier   = CashierService::instance();
		$caller    = wp_get_current_user();
		$target_id = (int) $request->get_param( 'user_id' );
		$pin       = (string) $request->get_param( 'pin' );
		$store_id  = Store_Scope::resolve( $request ) ?? 0;
		$store     = $store_id > 0 ? wcpos_get_store( $store_id ) : wcpos_get_store();
		$refuse    = function ( string $code, string $message, int $status ) use ( $caller, $target_id, $store_id ): WP_Error {
			$this->log_pin_outcome( $caller->ID, $target_id, $store_id, $code );

			return new WP_Error( $code, $message, array( 'status' => $status ) );
		};

		if ( ! Cashier_Pin::released() || ! $store instanceof Store || ! $store->get_cashier_pins() ) {
			return $refuse( 'wcpos_pin_disabled', __( 'Cashier PINs are off for this store.', 'woocommerce-pos' ), 403 );
		}

		$target = get_userdata( $target_id );
		if ( ! $target instanceof WP_User || ! $cashier->can_open_pos( $target ) || ! $cashier->has_store_access( $target, $store_id ) || ! $cashier->has_store_access( $caller, $store_id ) ) {
			return $refuse( 'wcpos_pin_forbidden', __( 'This cashier cannot be signed in here.', 'woocommerce-pos' ), 403 );
		}

		if ( ! Cashier_Pin::has_pin( $target_id ) ) {
			return $refuse( 'wcpos_pin_not_set', __( 'This cashier has no PIN. Sign in with a password.', 'woocommerce-pos' ), 409 );
		}

		if ( ! Cashier_Pin::is_valid_format( $pin ) ) {
			return $refuse( 'wcpos_pin_invalid', __( 'A PIN is 4 to 6 digits.', 'woocommerce-pos' ), 400 );
		}

		// Count the attempt in the peer and cashier buckets before the PIN is checked (CWE-307).
		// The WordPress password bucket is not touched: a wrong PIN must not lock the password out.
		$peer            = md5( 'peer:' . Credential_Lockout::client_ip() );
		$per_cashier     = Cashier_Pin::rate_bucket( $target_id );
		$peer_attempt    = Credential_Lockout::reserve_bucket_attempt( $peer, self::PIN_PEER_LIMIT, self::PIN_WINDOW );
		$cashier_attempt = null === $peer_attempt ? null : Credential_Lockout::reserve_bucket_attempt( $per_cashier, self::PIN_CASHIER_LIMIT, self::PIN_WINDOW );
		$release         = static function () use ( $peer, $peer_attempt, $per_cashier, $cashier_attempt ): void {
			if ( null !== $peer_attempt ) {
				Credential_Lockout::release_bucket_attempt( $peer, $peer_attempt );
			}
			if ( null !== $cashier_attempt ) {
				Credential_Lockout::release_bucket_attempt( $per_cashier, $cashier_attempt );
			}
		};
		if ( null === $cashier_attempt ) {
			$release();

			return $refuse( 'wcpos_pin_locked', __( 'Too many PIN attempts. Try again later.', 'woocommerce-pos' ), 429 );
		}

		$disabled_message = __( 'This PIN is turned off after too many wrong attempts. Sign in with your password to turn it back on.', 'woocommerce-pos' );
		if ( Cashier_Pin::is_disabled( $target_id ) ) {
			$release();

			return $refuse( 'wcpos_pin_disabled', $disabled_message, 423 );
		}

		// As on the login page, a failure keeps every attempt it counted.
		if ( ! Cashier_Pin::verify( $target_id, $pin ) ) {
			$now_disabled = Cashier_Pin::record_failure( $target_id );
			Credential_Lockout::record_bucket_failure( $peer, self::PIN_WINDOW );
			Credential_Lockout::record_bucket_failure( $per_cashier, self::PIN_WINDOW );

			return $now_disabled
				? $refuse( 'wcpos_pin_disabled', $disabled_message, 423 )
				: $refuse( 'wcpos_pin_refused', __( 'That PIN is not right.', 'woocommerce-pos' ), 403 );
		}

		// A parallel wrong PIN may have turned the PIN off during the slow verify; off means no sign-in.
		if ( Cashier_Pin::is_disabled( $target_id ) ) {
			$release();

			return $refuse( 'wcpos_pin_disabled', $disabled_message, 423 );
		}

		Cashier_Pin::record_success( $target_id );
		$release();

		// Never the web-session path: the browser's web-session cookie belongs to the user signed in
		// to WordPress, and a PIN handover must not rebind it to the target.
		// PIN-marked: the session carries the target's identity under the till ceiling (#2998).
		$data = AuthService::instance()->get_user_data( $target, false, true );
		if ( array() === $data ) {
			return $refuse( 'wcpos_pin_session_failed', __( 'Could not start a session for this cashier.', 'woocommerce-pos' ), 500 );
		}
		$this->log_pin_outcome( $caller->ID, $target_id, $store_id, 'ok' );

		return rest_ensure_response( $data );
	}


	/**
	 * Test authorization method endpoint.
	 *
	 * This public endpoint tests whether the server supports Authorization headers
	 * or requires query parameters for authorization. This is important because
	 * some servers block Authorization headers for security reasons.
	 *
	 * @param WP_REST_Request $request The REST request object.
	 *
	 * @return WP_REST_Response
	 */
	public function test_authorization( WP_REST_Request $request ): WP_REST_Response {
		// Check for Authorization header.
		$header_auth     = $request->get_header( 'authorization' );
		$has_header_auth = ! empty( $header_auth );

		// Check for authorization query parameter.
		$param_auth     = $request->get_param( 'authorization' );
		$has_param_auth = ! empty( $param_auth );

		// Only return success if we received authorization via at least one method.
		if ( ! $has_header_auth && ! $has_param_auth ) {
			return rest_ensure_response(
				array(
					'status'  => 'error',
					'message' => 'No authorization token detected',
				)
			);
		}

		$response_data = array(
			'status'     => 'success',
			'message'    => 'Authorization token detected successfully',
		);

		// Add authorization details (mask values to avoid leaking tokens in logs).
		$response_data['received_header_auth'] = $has_header_auth;
		if ( $has_header_auth ) {
			$response_data['header_length'] = \strlen( $header_auth );
		}

		$response_data['received_param_auth'] = $has_param_auth;
		if ( $has_param_auth ) {
			$response_data['param_length'] = \strlen( $param_auth );
		}

		// Indicate which method was used.
		if ( $has_header_auth && $has_param_auth ) {
			$response_data['auth_method'] = 'both';
		} elseif ( $has_header_auth ) {
			$response_data['auth_method'] = 'header';
		} else {
			$response_data['auth_method'] = 'param';
		}

		return rest_ensure_response( $response_data );
	}

	/**
	 * Refresh access token using a valid refresh token.
	 *
	 * This endpoint allows clients to obtain a new access token using a valid refresh token.
	 * Compatible with the axios-auth-refresh library and follows OAuth 2.0 refresh token flow.
	 *
	 * @param WP_REST_Request $request The REST request object.
	 *
	 * @return WP_REST_Response
	 */
	public function refresh_token( WP_REST_Request $request ): WP_REST_Response {
		$refresh_token = $request->get_param( 'refresh_token' );

		if ( empty( $refresh_token ) ) {
			return new WP_REST_Response(
				array(
					'error'             => 'invalid_request',
					'error_description' => 'Missing refresh_token parameter',
				),
				400
			);
		}

		$auth_service = AuthService::instance();
		$result       = $auth_service->refresh_access_token( $refresh_token );

		if ( is_wp_error( $result ) ) {
			$error_msg = $result->get_error_message();
			$status    = $result->get_error_data()['status'] ?? 400;

			return new WP_REST_Response(
				array(
					'error'             => 'invalid_grant', // OAuth 2.0: every refresh-token failure is invalid_grant; the status code carries the detail.
					'error_description' => $error_msg,
				),
				$status
			);
		}

		// Calculate expires_in for axios-auth-refresh compatibility.
		$current_time = time();
		$expires_in   = max( 0, $result['expires_at'] - $current_time );

		// Return response in format compatible with axios-auth-refresh.
		$response_data = array(
			'access_token' => $result['access_token'],
			'token_type'   => $result['token_type'],
			'expires_in'   => $expires_in,
			'expires_at'   => $result['expires_at'],
		);

		return rest_ensure_response( $response_data );
	}

	/**
	 * Get sessions for a user.
	 *
	 * @param WP_REST_Request $request The REST request object.
	 *
	 * @return WP_REST_Response
	 */
	public function get_sessions( WP_REST_Request $request ): WP_REST_Response {
		$user_id = $request->get_param( 'user_id' );

		// Default to current user if not specified.
		if ( empty( $user_id ) ) {
			$user_id = get_current_user_id();
		}

		$auth_service = AuthService::instance();
		$sessions     = $auth_service->get_user_sessions( (int) $user_id );

		// Get current JTI if available from the request token.
		$current_jti = $this->get_current_jti_from_request( $request );

		// Mark the current session.
		foreach ( $sessions as &$session ) {
			$session['is_current'] = ( ! empty( $current_jti ) && $session['jti'] === $current_jti );
		}

		return rest_ensure_response(
			array(
				'user_id'  => $user_id,
				'sessions' => $sessions,
			)
		);
	}

	/**
	 * Delete a specific session.
	 *
	 * @param WP_REST_Request $request The REST request object.
	 *
	 * @return WP_REST_Response
	 */
	public function delete_session( WP_REST_Request $request ): WP_REST_Response {
		$jti     = $request->get_param( 'jti' );
		$user_id = $request->get_param( 'user_id' );

		if ( empty( $jti ) || empty( $user_id ) ) {
			return new WP_REST_Response(
				array(
					'success' => false,
					'message' => /* translators: REST API schema field label or error message. */ __( 'Missing required parameters.', 'woocommerce-pos' ),
				),
				400
			);
		}

		$auth_service = AuthService::instance();

		// Revoke session and blacklist it - this invalidates all access tokens for this session.
		$result = $auth_service->revoke_session_with_blacklist( (int) $user_id, $jti );

		if ( $result ) {
			return rest_ensure_response(
				array(
					'success' => true,
					'message' => /* translators: REST API schema field label or error message. */ __( 'Session revoked successfully.', 'woocommerce-pos' ),
				)
			);
		}

		return new WP_REST_Response(
			array(
				'success' => false,
				'message' => __( 'Failed to revoke session.', 'woocommerce-pos' ),
			),
			404
		);
	}

	/**
	 * Delete all sessions for a user.
	 *
	 * @param WP_REST_Request $request The REST request object.
	 *
	 * @return WP_REST_Response
	 */
	public function delete_all_sessions( WP_REST_Request $request ): WP_REST_Response {
		$user_id        = $request->get_param( 'user_id' );
		$except_current = $request->get_param( 'except_current' );

		if ( empty( $user_id ) ) {
			return new WP_REST_Response(
				array(
					'success' => false,
					'message' => /* translators: REST API schema field label or error message. */ __( 'Missing user_id parameter.', 'woocommerce-pos' ),
				),
				400
			);
		}

		$auth_service = AuthService::instance();

		if ( $except_current ) {
			// Get current JTI from request.
			$current_jti = $this->get_current_jti_from_request( $request );

			if ( empty( $current_jti ) ) {
				return new WP_REST_Response(
					array(
						'success' => false,
						'message' => __( 'Could not determine current session.', 'woocommerce-pos' ),
					),
					400
				);
			}

			$result = $auth_service->revoke_all_sessions_except( (int) $user_id, $current_jti );
		} else {
			$result = $auth_service->revoke_all_refresh_tokens( (int) $user_id );
		}

		if ( $result ) {
			return rest_ensure_response(
				array(
					'success' => true,
					'message' => /* translators: REST API schema field label or error message. */ __( 'Sessions revoked successfully.', 'woocommerce-pos' ),
				)
			);
		}

		return new WP_REST_Response(
			array(
				'success' => false,
				'message' => __( 'Failed to revoke sessions.', 'woocommerce-pos' ),
			),
			500
		);
	}

	/**
	 * Get all users with active sessions (admin/manager only).
	 *
	 * @param WP_REST_Request $request The REST request object.
	 *
	 * @return WP_REST_Response
	 */
	public function get_all_users_sessions( WP_REST_Request $request ): WP_REST_Response {
		$auth_service = AuthService::instance();

		// Get all users who have refresh tokens.
		$user_ids = $auth_service->sessions()->users_with_sessions();

		$users_data = array();

		// Get current JTI if available from the request token.
		$current_jti = $this->get_current_jti_from_request( $request );

		foreach ( $user_ids as $user_id ) {
			$user = get_user_by( 'id', $user_id );
			if ( ! $user ) {
				continue;
			}

			// Only rows the caller may manage: a shop manager does not see administrators' sessions.
			if ( ! $auth_service->can_manage_user_sessions( (int) $user_id ) ) {
				continue;
			}

			$sessions = $auth_service->get_user_sessions( (int) $user_id );

			// Only include users with active sessions.
			if ( empty( $sessions ) ) {
				continue;
			}

			// Mark the current session and find the most recent activity.
			$last_active = 0;
			foreach ( $sessions as &$session ) {
				$session['is_current'] = ( ! empty( $current_jti ) && $session['jti'] === $current_jti );
				if ( $session['last_active'] > $last_active ) {
					$last_active = $session['last_active'];
				}
			}
			unset( $session );

			$users_data[] = array(
				'user_id'       => (int) $user_id,
				'username'      => $user->user_login,
				'display_name'  => $user->display_name,
				'avatar_url'    => get_avatar_url( $user_id, array( 'size' => 96 ) ),
				'session_count' => \count( $sessions ),
				'last_active'   => $last_active,
				'sessions'      => $sessions,
			);
		}

		// Sort by last_active descending (most recent first).
		usort(
			$users_data,
			function ( $a, $b ) {
				return $b['last_active'] - $a['last_active'];
			}
		);

		return rest_ensure_response(
			array(
				'users' => $users_data,
				'total' => \count( $users_data ),
			)
		);
	}

	/**
	 * Check session management permissions.
	 *
	 * @param WP_REST_Request $request The REST request object.
	 *
	 * @return bool
	 */
	public function check_session_permissions( WP_REST_Request $request ): bool {
		// User must be logged in.
		if ( ! is_user_logged_in() ) {
			return false;
		}

		$target_user_id = $request->get_param( 'user_id' );

		// Default to current user if not specified (for GET requests).
		if ( empty( $target_user_id ) ) {
			$target_user_id = get_current_user_id();
		}

		$auth_service = AuthService::instance();

		return $auth_service->can_manage_user_sessions( (int) $target_user_id );
	}

	/**
	 * Check the PIN route's caller: a signed-in user who can open the POS. A PIN is never a
	 * credential on its own (desk condition 1, roadmap#634).
	 *
	 * @param WP_REST_Request $request The REST request object.
	 *
	 * @return bool
	 */
	public function check_pin_permissions( WP_REST_Request $request ): bool {
		return is_user_logged_in() && CashierService::instance()->can_open_pos( wp_get_current_user() );
	}

	/**
	 * Log one PIN route outcome: who asked, for whom, at which store. Never the PIN.
	 *
	 * @param int    $caller_id Signed-in till user.
	 * @param int    $target_id Cashier asked for.
	 * @param int    $store_id  Store, 0 for the Free store.
	 * @param string $outcome   Error code, or 'ok'.
	 */
	private function log_pin_outcome( int $caller_id, int $target_id, int $store_id, string $outcome ): void {
		Logger::log( \sprintf( 'WCPOS Auth: PIN sign-in by user %d for user %d at store %d: %s', $caller_id, $target_id, $store_id, $outcome ) );
	}

	/**
	 * Check admin/manager permissions.
	 *
	 * @param WP_REST_Request $request The REST request object.
	 *
	 * @return bool
	 */
	public function check_admin_permissions( WP_REST_Request $request ): bool {
		// Only administrators and shop managers.
		return current_user_can( 'manage_options' ) || current_user_can( 'manage_woocommerce' );
	}

	/**
	 * Get current JTI from the request's authorization token.
	 *
	 * @param WP_REST_Request $request The REST request object.
	 *
	 * @return null|string
	 */
	private function get_current_jti_from_request( WP_REST_Request $request ): ?string {
		// Try to get the token from Authorization header.
		$auth_header = $request->get_header( 'authorization' );

		if ( empty( $auth_header ) ) {
			// Try query parameter.
			$auth_header = $request->get_param( 'authorization' );
		}

		if ( empty( $auth_header ) ) {
			return null;
		}

		$auth_service = AuthService::instance();
		$token        = $auth_service->extract_token( $auth_header );

		if ( null === $token ) {
			return null;
		}

		// Try to decode as refresh token first.
		$decoded = $auth_service->validate_token( $token, 'refresh' );

		if ( ! is_wp_error( $decoded ) ) {
			return $decoded->jti ?? null;
		}

		// Fallback: access tokens carry the session link as refresh_jti.
		$decoded = $auth_service->validate_token( $token, 'access' );

		if ( is_wp_error( $decoded ) ) {
			return null;
		}

		return $decoded->refresh_jti ?? null;
	}
}
