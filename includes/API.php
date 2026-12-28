<?php
/**
 * WCPOS REST API class.
 *
 * @author   Paul Kilmurray <paul@kilbot.com>
 *
 * @see     http://wcpos.com
 * @package WCPOS\WooCommercePOS
 */

namespace WCPOS\WooCommercePOS;

use WCPOS\WooCommercePOS\API\Controller_Registry;
use WCPOS\WooCommercePOS\Services\Auth;
use WCPOS\WooCommercePOS\Services\Client_Signal;
use WCPOS\WooCommercePOS\Services\Permissions_Stamp;
use WCPOS\WooCommercePOS\Services\Protocol_Gate;
use WCPOS\WooCommercePOS\Services\Tax_Id_Detector;
use WCPOS\WooCommercePOS\Sync\Collection_Rules;
use WP_HTTP_Response;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * API class.
 */
class API {
	/**
	 * WCPOS REST API namespaces.
	 */
	public const ROUTE_NAMESPACES = array( 'wcpos/v1', 'wcpos/v2' );

	/**
	 * Controller instances and route attribution.
	 *
	 * @var Controller_Registry
	 */
	protected Controller_Registry $registry;

	/**
	 * Route permission-gate classifier.
	 *
	 * @var API\Route_Classifier
	 */
	protected $route_classifier;

	/**
	 * Flag to check if authentication has been checked.
	 *
	 * @var bool
	 */
	protected $is_auth_checked = false;

	/**
	 * Validation error for a token presented during this request.
	 *
	 * @var \WP_Error|null
	 */
	private $auth_error = null;

	/**
	 * Flag to track whether WCPOS successfully authenticated the current request
	 * via its own Bearer token. Used to suppress errors from third-party JWT
	 * plugins that inspected the same Authorization header but could not validate
	 * a WCPOS-issued token with their own secret.
	 *
	 * @var bool
	 */
	protected $authenticated_via_wcpos = false;

	/**
	 * WCPOS answers on rest_dispatch_request, keyed by request because rest_do_request() can nest.
	 *
	 * @var \SplObjectStorage
	 */
	private $short_circuits;

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->short_circuits = new \SplObjectStorage();
		$this->register_routes();

		/*
		 * Adds authentication to for JWT bearer tokens
		 * - We run determine_current_user at 20 to allow other plugins to run first
		 */
		add_filter( 'determine_current_user', array( $this, 'determine_current_user' ), 20 );
		add_filter( 'rest_authentication_errors', array( $this, 'rest_authentication_errors' ), 50, 1 );

		// Adds info about the WordPress install.
		add_filter( 'rest_index', array( $this, 'rest_index' ), 10, 1 );

		// These filters allow changes to the WC REST API response.
		add_filter( 'rest_dispatch_request', array( $this, 'rest_dispatch_request' ), 10, 4 );
		add_filter( 'rest_dispatch_request', array( $this, 'rest_dispatch_wcpos_callback' ), PHP_INT_MAX, 4 );
		// First, so telemetry, the error reporter and every other listener see the answer the client will get.
		add_filter( 'rest_request_after_callbacks', array( $this, 'restore_short_circuit' ), PHP_INT_MIN, 3 );
		add_filter( 'rest_pre_dispatch', array( $this, 'rest_pre_dispatch' ), 10, 3 );
		add_filter( 'rest_pre_dispatch', array( $this, 'clear_third_party_jwt_error' ), 50, 3 );
		add_filter( 'rest_post_dispatch', array( $this, 'rest_post_dispatch' ), 10, 3 );
		add_filter( 'rest_pre_serve_request', array( $this, 'rest_pre_serve_request' ), 10, 3 );
	}

	/**
	 * Get the WCPOS REST API namespaces.
	 *
	 * @return string[] REST API namespaces.
	 */
	public function get_route_namespaces(): array {
		/**
		 * Filter the list of namespaces used in the WCPOS REST API.
		 *
		 * This filter is strictly additive: plugins can register additional WCPOS REST
		 * API namespaces, but the core namespaces cannot be removed — the central
		 * permission gate must keep covering every registered core route. Controllers
		 * remain responsible for declaring any special route classifications within
		 * added namespaces.
		 *
		 * @since 1.10.0
		 *
		 * @param string[] $namespaces REST API namespaces.
		 */
		$namespaces = apply_filters( 'wcpos_rest_namespaces', self::ROUTE_NAMESPACES );
		$namespaces = apply_filters_deprecated( 'woocommerce_pos_rest_namespaces', array( $namespaces ), '2.0.0', 'wcpos_rest_namespaces' );

		return array_values( array_unique( array_merge( self::ROUTE_NAMESPACES, (array) $namespaces ) ) );
	}

	/**
	 * Register routes for all controllers.
	 */
	public function register_routes(): void {
		$route_namespaces       = $this->get_route_namespaces();
		$this->route_classifier = new API\Route_Classifier( $route_namespaces );

		$this->registry = new Controller_Registry();
		$this->registry->register( $this->route_classifier );

		// Sync classifications are independent of feature-gated route registration.
		$this->route_classifier->merge( Sync\Api::route_classifications() );
	}

	/**
	 * Check request for any login tokens.
	 *
	 * Runs at priority 20, after other plugins (e.g. third-party JWT plugins at
	 * priority 10) have had a chance to authenticate the user. If another plugin
	 * already returned a valid user ID, we trust it. Otherwise we attempt our own
	 * WCPOS Bearer-token authentication.
	 *
	 * Note: some JWT plugins pass a WP_Error through this filter when they fail to
	 * validate a Bearer token. We treat that the same as false so we can still
	 * authenticate the request with our own JWT.
	 *
	 * Note: this filter may not be called at all when WordPress has already cached
	 * the current user (WooCommerce issue #26847). The rest_authentication_errors
	 * fallback below handles that scenario.
	 *
	 * @param false|int|\WP_Error $user_id User ID if one has been determined, false otherwise.
	 *
	 * @return false|int
	 */
	public function determine_current_user( $user_id ) {
		$this->is_auth_checked = true;

		// Trust a valid user ID set by another plugin (e.g. JWT plugin with its own token).
		// Treat a WP_Error the same as false — another plugin rejected its own token,
		// but we should still attempt authentication with our Bearer token.
		if ( ! empty( $user_id ) && ! is_wp_error( $user_id ) ) {
			return $user_id;
		}

		$result = $this->authenticate( false );
		if ( $result && ! is_wp_error( $result ) ) {
			$this->authenticated_via_wcpos = true;
			return $result;
		}

		// If neither we nor another plugin authenticated the user, return false
		// (not authenticated) rather than a WP_Error from $user_id. WordPress core
		// expects determine_current_user to return false|int, not WP_Error.
		// The JWT plugin's error will surface via rest_authentication_errors instead.
		return is_wp_error( $user_id ) ? false : $user_id;
	}

	/**
	 * Handles two distinct failure modes:
	 *
	 * 1. WooCommerce issue #26847: determine_current_user may not be called when
	 *    WordPress has already cached the current user. We attempt auth here as a
	 *    fallback.
	 *
	 * 2. JWT plugin conflict: a third-party JWT plugin sees our Bearer token, fails
	 *    to validate it with its own secret, and returns a WP_Error via
	 *    rest_authentication_errors at priority 10. We run at priority 50 and attempt
	 *    our own Bearer-token validation. If it succeeds, we clear the stale error —
	 *    our authentication wins. (jwt-authentication-for-wp-rest-api surfaces its
	 *    error through rest_pre_dispatch instead; see clear_third_party_jwt_error().)
	 *
	 * @param mixed $errors Authentication errors.
	 *
	 * @return mixed
	 */
	public function rest_authentication_errors( $errors ) {
		// If there is already an error from a previous filter (e.g. a JWT plugin that
		// rejected our Bearer token), attempt WCPOS authentication before passing it
		// through. This covers the case where determine_current_user was skipped
		// (WC #26847) or where the JWT plugin ran at a higher priority.
		if ( ! empty( $errors ) ) {
			// Only clear errors that originate from JWT authentication plugins. Errors
			// from other mechanisms (maintenance locks, IP restrictions, etc.) should
			// be passed through even when the WCPOS Bearer token is valid.
			if ( $this->is_third_party_jwt_error( $errors ) && $this->ensure_authenticated_via_wcpos() ) {
				return null;
			}

			return $errors;
		}

		// check if determine_current_user has been called.
		if ( ! $this->is_auth_checked && $this->ensure_authenticated_via_wcpos() ) {
			// Authentication hadn't occurred during `determine_current_user`, but our token is valid.
			return true;
		}

		return $errors;
	}

	/**
	 * Clear a third-party JWT plugin's stale error from the dispatch result.
	 *
	 * The plugin jwt-authentication-for-wp-rest-api (verified at 1.5.0) validates every
	 * Bearer token in determine_current_user (priority 10) with its own secret. Ours fails,
	 * so it stores a `jwt_auth_invalid_token` WP_Error and returns the user untouched;
	 * our priority-20 filter then authenticates the request. The plugin later returns
	 * that stored error from rest_pre_dispatch (priority 10, registered at
	 * plugins_loaded), which replaces the dispatch result with a 403.
	 *
	 * Priority 50: after the plugin's callback, and after our own priority-10
	 * permission gate, whose `woocommerce_pos_rest_*` errors must pass through untouched.
	 *
	 * Unlike rest_authentication_errors(), this never switches the current user: the
	 * priority-10 gate and the core-order audit guard have already judged the user in
	 * scope, so the error is cleared only when our token resolves to that same user.
	 *
	 * @param mixed           $result  Dispatch result, or null to not hijack the request.
	 * @param WP_REST_Server  $server  Server instance.
	 * @param WP_REST_Request $request Request used to generate the response.
	 *
	 * @return mixed
	 */
	public function clear_third_party_jwt_error( $result, $server, $request ) {
		if ( ! $this->is_third_party_jwt_error( $result ) ) {
			return $result;
		}

		if ( ! $this->authenticated_via_wcpos ) {
			$user_id = $this->authenticate( false );
			if ( $user_id && ! is_wp_error( $user_id ) && get_current_user_id() === (int) $user_id ) {
				$this->authenticated_via_wcpos = true;
			}
		}

		return $this->authenticated_via_wcpos ? null : $result;
	}

	/**
	 * Whether a value is a WP_Error raised by a third-party JWT plugin (`jwt_auth_*`).
	 *
	 * @param mixed $maybe_error Value to inspect.
	 *
	 * @return bool
	 */
	private function is_third_party_jwt_error( $maybe_error ): bool {
		return is_wp_error( $maybe_error ) && 0 === strpos( $maybe_error->get_error_code(), 'jwt_auth_' );
	}

	/**
	 * Authenticate the request with its WCPOS Bearer token if that hasn't happened yet.
	 *
	 * @return bool True when the request is authenticated via a WCPOS-issued token.
	 */
	private function ensure_authenticated_via_wcpos(): bool {
		if ( ! $this->authenticated_via_wcpos ) {
			$user_id = $this->authenticate( false );
			if ( $user_id && ! is_wp_error( $user_id ) ) {
				wp_set_current_user( $user_id );
				$this->authenticated_via_wcpos = true;
			}
		}

		return $this->authenticated_via_wcpos;
	}

	/**
	 * Adds info to the WP REST API index response.
	 * - UUID
	 * - Version Info.
	 *
	 * @param WP_REST_Response $response Response data.
	 *
	 * @return WP_REST_Response
	 */
	public function rest_index( WP_REST_Response $response ): WP_REST_Response {
		$uuid                               = wcpos_get_site_uuid();
		$response->data['uuid']             = $uuid;
		$response->data['wp_version']       = get_bloginfo( 'version' );
		$response->data['wc_version']       = WC()->version;
		$response->data['wcpos_version']    = VERSION;
		// Connected tills refresh their site row from this index at launch (use-site-info):
		// a filter added after connect reaches them here, not only at the next connect.
		$response->data['search_meta_keys'] = Collection_Rules::client_search_meta_keys();
		$response->data['tax_id_meta_keys'] = Tax_Id_Detector::published_meta_keys();

		// Add WCPOS authentication endpoint to the response.
		$response->data['authentication']['wcpos'] = array(
			'endpoints' => array(
				'authorization' => Template_Router::get_auth_url(),
			),
		);

		/**
		 * Remove the routes from the response.
		 *
		 * Some wordpress sites have a huge number of routes, like 2MB of data. It shouldn;t matter, but it seems
		 * to cause issues with the desktop application sometimes. We don't use the routes at the moment, so we
		 * can remove them from the response.
		 */
		$data = $response->get_data();
		unset( $data['routes'] );
		$response->set_data( $data );

		return $response;
	}

	/**
	 * Filters the pre-calculated result of a REST API dispatch request.
	 *
	 * Allow hijacking the request before dispatching by returning a non-empty. The returned value
	 * will be used to serve the request instead.
	 *
	 * @param mixed           $result  Response to replace the requested version with. Can be anything
	 *                                 a normal endpoint can return, or null to not hijack the request.
	 * @param WP_REST_Server  $server  Server instance.
	 * @param WP_REST_Request $request Request used to generate the response.
	 *
	 * @return mixed
	 */
	public function rest_pre_dispatch( $result, $server, $request ) {
		if ( ! $this->route_classifier->in_wcpos_namespace( $request->get_route() ) ) {
			return $result;
		}

		// The protocol gate's scope (free#1752, #1868): the wcpos/v2 surface minus
		// the classifier's carve-outs. Computed once — the telemetry below and the
		// gate itself must agree on exactly which requests are in play.
		$is_gated_v2_route = 0 === stripos( $request->get_route(), '/' . Sync\Api::ROUTE_NAMESPACE . '/' )
			&& ! $this->route_classifier->is_protocol_exempt( $request->get_route() );

		// Marker-gated on purpose (query var or header, NOT the rest_route arm,
		// which matches this namespace by construction): every real POS client,
		// old or new, carries the marker, while unmarked scanner traffic would
		// otherwise inflate the `channel: none` tail this telemetry exists to
		// measure (free#1752). The protocol gate's carve-outs are excluded for the
		// same reason: a protocol-2 client's connect-time probes deliberately carry
		// no signal — counting them would stamp every modern client with a daily
		// false `none` row. The gate owns the marker predicate too, so the
		// telemetry counts exactly the requests the gate can refuse, including the
		// refused tail it exists to watch.
		if ( $is_gated_v2_route && Protocol_Gate::is_marked( $request ) ) {
			try {
				Client_Signal::record( $request );
			} catch ( \Throwable $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- Telemetry failures are deliberately ignored.
				// Telemetry must never interrupt a POS request.
			}
		}

		// Latch the till's store scope for the whole request (pro#425). Set
		// unconditionally — including to null — so a scope never leaks from one
		// dispatch into the next. Inner `wc/v3` forwards do not reach this line
		// (they are outside the WCPOS namespace), which is exactly right: the
		// OUTER request owns the scope and stamps it onto the inner ones.
		\WCPOS\WooCommercePOS\Sync\Store_Scope::set_current(
			\WCPOS\WooCommercePOS\Sync\Store_Scope::resolve( $request )
		);

		// CORS preflights carry no credentials (browsers strip Authorization from OPTIONS),
		// so the permission gate must never answer them with 401 — a non-2xx preflight blocks
		// every cross-origin standalone client from the entire namespace. WP core serves
		// OPTIONS with route metadata and Rest_Cors::rest_pre_serve_request adds the CORS headers.
		if ( 'OPTIONS' === $request->get_method() ) {
			return $result;
		}

		// The 2.0.0 protocol gate: a POS client whose protocol signal predates the
		// boundary gets a deliberate "update required" refusal instead of bytes it
		// cannot parse. It runs BEFORE the permission gate: authentication has
		// already been attempted by this point, and a stale client's only
		// actionable answer is "update" whatever its auth state — a 401 would send
		// it into token recovery instead. `/auth/*` is a carve-out, so refresh and
		// login still work for a client that is about to be told to update.
		if ( $is_gated_v2_route ) {
			$refusal = Protocol_Gate::refusal( $request );
			if ( null !== $refusal ) {
				return $refusal;
			}
		}

		// Baseline permission gate: POS endpoints require access_woocommerce_pos; the three
		// sync admin operations instead use their route-level manage_woocommerce check.
		// Exempt public auth, printer-token polling, and authenticated receipt denials that need
		// the receipt-specific error code.
		$route                               = $request->get_route();
		$has_route_specific_permission_error = is_user_logged_in() && $this->route_classifier->is_permission_error_passthrough( $route );
		$is_public_auth_route                = $this->route_classifier->is_public( $route );
		$is_printer_token_route              = $this->route_classifier->is_printer_token( $route );
		$is_sync_admin_route                 = is_user_logged_in() && current_user_can( 'manage_woocommerce' ) && $this->route_classifier->is_admin_op( $route );

		if ( ! $is_public_auth_route && ! $has_route_specific_permission_error && ! $is_printer_token_route && ! $is_sync_admin_route ) {
			if ( ! current_user_can( 'access_woocommerce_pos' ) ) {
				if ( ! is_user_logged_in() ) {
					$data = array( 'status' => 401 );
					if ( null !== $this->auth_error ) {
						$data['reason'] = $this->auth_error->get_error_code();
						if ( 'woocommerce_pos_auth_token_expired' !== $data['reason'] ) {
							Logger::warning(
								'POS request refused: ' . $data['reason'] . ' — ' . $this->auth_error->get_error_message(),
								array(
									'route'  => $route,
									'method' => $request->get_method(),
									'reason' => $data['reason'],
								)
							);
						}
					}

					return new \WP_Error(
						'woocommerce_pos_rest_unauthorized',
						__( 'Authentication required.', 'woocommerce-pos' ),
						$data
					);
				}

				return new \WP_Error(
					'woocommerce_pos_rest_forbidden',
					__( 'You do not have permission to access the POS.', 'woocommerce-pos' ),
					array( 'status' => 403 )
				);
			}
		}

		$max_length = 10000;

		// The sync sub-surface speaks its own wire contract (include = raw id
		// list validated by its controllers); the wcpos_include/exclude rewrite
		// below is a legacy extended-WC-controller workaround and must not
		// mangle sync routes.
		if ( $this->route_classifier->is_rewrite_exempt( $route ) ) {
			return $result;
		}

		// Process 'include' parameter.
		$include = $request->get_param( 'include' );
		if ( $include ) {
			$processed_include = $this->shorten_param_array( $include, $max_length );
			$request->set_param( 'wcpos_include', $processed_include );
			unset( $request['include'] );
		}

		// Process 'exclude' parameter.
		$exclude = $request->get_param( 'exclude' );
		if ( $exclude ) {
			$processed_exclude = $this->shorten_param_array( $exclude, $max_length );
			$request->set_param( 'wcpos_exclude', $processed_exclude );
			unset( $request['exclude'] );
		}

		return $result;
	}

	/**
	 * Add the server pressure bucket and signed-in user's permissions stamp to WCPOS REST responses.
	 *
	 * @param mixed           $response REST response.
	 * @param WP_REST_Server  $server   REST server.
	 * @param WP_REST_Request $request  REST request.
	 *
	 * @return mixed
	 */
	public function rest_post_dispatch( $response, $server, $request ) {
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		try {
			if ( ! $response instanceof WP_HTTP_Response || ! $this->route_classifier->in_wcpos_namespace( $request->get_route() ) ) {
				return $response;
			}
			$pressure_bucket = API\V2\Ping::pressure_bucket();
			if ( null !== $pressure_bucket ) {
				$response->header( 'X-WCPOS-Pressure', $pressure_bucket );
			}
			if ( get_current_user_id() > 0 && $response->get_status() < 400 ) {
				$response->header( Permissions_Stamp::HEADER, Permissions_Stamp::for_user( wp_get_current_user() ) );
			}
		} catch ( \Throwable $e ) {
			return $response;
		}

		return $response;
	}

	/**
	 * The app reads tax ID keys from the anonymous index, so the first logged-in POS request refills a lost cache.
	 * Internal dispatches such as the order-received page's can grant POS access to visitors
	 * but never reach this hook.
	 *
	 * @param bool            $served  Whether the response has already been served.
	 * @param mixed           $result  REST response.
	 * @param WP_REST_Request $request REST request.
	 *
	 * @return bool
	 */
	public function rest_pre_serve_request( $served, $result, $request ) {
		if ( $this->route_classifier->in_wcpos_namespace( $request->get_route() ) ) {
			Tax_Id_Detector::cached_order_scan();
		}

		return $served;
	}

	/**
	 * Filters the REST API dispatch request result.
	 *
	 * @param mixed           $dispatch_result Dispatch result, will be used if not empty.
	 * @param WP_REST_Request $request         Request used to generate the response.
	 * @param string          $route           Route matched for the request.
	 * @param array           $handler         Route handler used for the request.
	 *
	 * @throws \Error Any Error other than a WCPOS file missing mid-update, unchanged.
	 *
	 * @return mixed
	 */
	public function rest_dispatch_request( $dispatch_result, $request, $route, $handler ) {
		// Only process mapped WCPOS routes.
		$controller = $this->registry->controller_for_route( $route );
		if ( null === $controller ) {
			return $dispatch_result;
		}

		/*
		 * POS-specific PHP settings to prevent errors in JSON and float weirdness.
		 *
		 * - error_reporting(0) - Turn off error reporting
		 * - ini_set('display_errors', 0) - Turn off error display
		 * - ini_set('precision', 10) - Set the precision of floating point numbers
		 * - ini_set('serialize_precision', 10) - Set the precision of floating point numbers for serialization
		 *
		 * This is to prevent any PHP errors from being displayed in the response.
		 *
		 * The precision settings are to prevent floating point weirdness, eg: stock_quantity 3.6 becomes 3.6000000000000001
		 */
		error_reporting( 0 );
		@ini_set( 'display_errors', '0' ); // phpcs:ignore WordPress.PHP.IniSet.display_errors_Disallowed -- intentionally disabling error display for POS API responses.
		@ini_set( 'precision', '10' );
		@ini_set( 'serialize_precision', '10' );

		if ( method_exists( $controller, 'wcpos_dispatch_request' ) ) {
			try {
				$result = $controller->wcpos_dispatch_request( $dispatch_result, $request, $route, $handler );
			} catch ( \Error $error ) {
				return self::unavailable_or_rethrow( $error );
			}

			// A later listener returning null (WP Activity Log does, at PHP_INT_MAX) makes core run
			// the paginated callback; keep this GET answer for restore_short_circuit(). Never writes.
			if ( 'GET' === $request->get_method() && $result instanceof WP_REST_Response && $result !== $dispatch_result ) {
				$this->short_circuits[ $request ] = $result;
			}

			return $result;
		}

		return $dispatch_result;
	}

	/**
	 * Put back the answer a WCPOS controller made on rest_dispatch_request.
	 *
	 * When a later listener nulls that answer, core runs the paginated callback and the
	 * POS would sync one page as the whole catalogue. Runs first on
	 * rest_request_after_callbacks, so WCPOS telemetry, the error reporter and every
	 * other listener see the restored answer and may still change it. A WP_Error or an
	 * error-status WP_REST_Response is never replaced: a later listener refused the
	 * request (a 429, say), or the callback failed. A 2xx is still replaced, because it
	 * may be the paginated callback's single page. The entry is always removed.
	 *
	 * @param mixed           $response Result after the callbacks ran.
	 * @param array           $handler  Route handler used for the request.
	 * @param WP_REST_Request $request  Request used to generate the response.
	 *
	 * @return mixed
	 */
	public function restore_short_circuit( $response, $handler, $request ) {
		if ( ! \is_object( $request ) || ! isset( $this->short_circuits[ $request ] ) ) {
			return $response;
		}

		$remembered = $this->short_circuits[ $request ];
		unset( $this->short_circuits[ $request ] );

		if ( is_wp_error( $response ) || ( $response instanceof WP_REST_Response && $response->is_error() ) ) {
			return $response;
		}

		return $remembered;
	}

	/**
	 * Run a WCPOS route's callback at the update-window boundary.
	 *
	 * Core's respond_to_request() calls the callback with no try/catch, so a WCPOS
	 * class an in-place update has moved aside fatals the request. Running last on
	 * rest_dispatch_request, after every other listener has had its chance to
	 * answer or halt, this calls the callback itself and answers 503 +
	 * Retry-After for that one failure so the POS retries. Every other Error is
	 * rethrown untouched; non-WCPOS routes are never touched.
	 *
	 * @param mixed           $dispatch_result Dispatch result from earlier listeners.
	 * @param WP_REST_Request $request         Request used to generate the response.
	 * @param string          $route           Route matched for the request.
	 * @param array           $handler         Route handler used for the request.
	 *
	 * @throws \Error Any Error other than a WCPOS file missing mid-update, unchanged.
	 *
	 * @return mixed
	 */
	public function rest_dispatch_wcpos_callback( $dispatch_result, $request, $route, $handler ) {
		if ( null !== $dispatch_result || null === $this->registry->controller_for_route( (string) $route ) || ! isset( $handler['callback'] ) || ! \is_callable( $handler['callback'] ) ) {
			return $dispatch_result;
		}
		try {
			// Never hand null back: core would run the callback a second time.
			return \call_user_func( $handler['callback'], $request ) ?? new WP_REST_Response( null );
		} catch ( \Error $error ) {
			return self::unavailable_or_rethrow( $error );
		}
	}

	/**
	 * The 503 for a WCPOS file missing mid-update, or the error rethrown.
	 *
	 * @param \Error $error Error thrown by a WCPOS route.
	 *
	 * @throws \Error The same error, when it is anything else.
	 *
	 * @return WP_REST_Response
	 */
	private static function unavailable_or_rethrow( \Error $error ): WP_REST_Response {
		$unavailable = Load_Integrity::rest_unavailable( $error );
		if ( null === $unavailable ) {
			throw $error;
		}
		return $unavailable;
	}

	/**
	 * Some servers have a limit on the number of include/exclude we can use in a request.
	 * Worst thing is there is often no error message, the request returns an empty response.
	 *
	 * For example, WP Engine has a limit of 1024 characters?
	 * https://wpengine.com/support/using-dev-tools/#Long_Queries_in_wp_db
	 *
	 * @TODO - For long queries, I should find a better solution than this.
	 *
	 * @param array|string $param_value The parameter value.
	 * @param int          $max_length  The maximum length.
	 *
	 * @return array
	 */
	private function shorten_param_array( $param_value, $max_length ) {
		$param_array  = \is_array( $param_value ) ? $param_value : explode( ',', $param_value );
		$param_string = implode( ',', $param_array );

		if ( \strlen( $param_string ) > $max_length ) {
			shuffle( $param_array ); // Shuffle to randomize.

			$new_param_string   = '';
			$random_param_array = array();

			foreach ( $param_array as $id ) {
				if ( \strlen( $new_param_string . $id ) < $max_length ) {
					$new_param_string .= $id . ',';
					$random_param_array[] = $id;
				} else {
					break; // Stop when maximum length is reached.
				}
			}

			return $random_param_array;
		}

		return $param_array;
	}

	/**
	 * Check the Authorization header for a Bearer token.
	 *
	 * @param false|int $user_id User ID if one has been determined, false otherwise.
	 *
	 * @return false|int|\WP_Error
	 */
	private function authenticate( $user_id ) {
		// Per-request: never let a previous authentication's verdict describe this one.
		$this->auth_error = null;
		$authenticated_user_id = Auth::instance()->authenticate_request();

		if ( is_wp_error( $authenticated_user_id ) ) {
			$this->auth_error = $authenticated_user_id;
			return false === $user_id ? $authenticated_user_id : $user_id;
		}

		return false === $authenticated_user_id ? $user_id : $authenticated_user_id;
	}
}
