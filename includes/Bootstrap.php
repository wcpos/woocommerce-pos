<?php
/**
 * The bootstrap both WCPOS plugins run once their own constants and autoloader are in place.
 *
 * Free calls it from woocommerce-pos.php after its Pro-is-active bail-out, and Pro
 * calls the copy it bundles. Paths resolve from this file's own directory, so each
 * copy loads its own prefixed vendor libraries and polyfills.
 *
 * @package WCPOS\WooCommercePOS
 */

namespace WCPOS\WooCommercePOS;

/**
 * Boots the shared plugin stack for a host plugin file.
 */
final class Bootstrap {
	/**
	 * Whether boot() has run in this request.
	 *
	 * @var bool
	 */
	private static $booted = false;

	/**
	 * Everything both hosts do once their own constants and autoloader are in place. Idempotent per request.
	 *
	 * @param string $host_file The host plugin's main file (its __FILE__).
	 */
	public static function boot( string $host_file ): void {
		if ( self::$booted ) {
			return;
		}
		self::$booted = true;

		// Minimum requirements.
		if ( ! \defined( __NAMESPACE__ . '\WC_MIN_VERSION' ) ) {
			\define( __NAMESPACE__ . '\WC_MIN_VERSION', '9.0' );
		}
		if ( ! \defined( __NAMESPACE__ . '\PHP_MIN_VERSION' ) ) {
			\define( __NAMESPACE__ . '\PHP_MIN_VERSION', '7.4' );
		}
		if ( ! \defined( __NAMESPACE__ . '\MIN_PRO_VERSION' ) ) {
			\define( __NAMESPACE__ . '\MIN_PRO_VERSION', '1.8.7' );
		}

		// Prefixed vendor libraries, and the shims for PHP functions php-scoper prefixed by mistake.
		if ( file_exists( \dirname( __DIR__ ) . '/vendor_prefixed/autoload.php' ) ) {
			require_once \dirname( __DIR__ ) . '/vendor_prefixed/autoload.php';
			require_once __DIR__ . '/Vendor_Prefixed_Polyfills.php';
		}

		if ( \defined( 'WP_CLI' ) && WP_CLI ) {
			if ( ! class_exists( Services\Anon_ID::class ) ) {
				require_once __DIR__ . '/Services/Anon_ID.php';
			}
			if ( ! class_exists( CLI\Anon_ID_Command::class ) ) {
				require_once __DIR__ . '/CLI/Anon_ID_Command.php';
			}

			// @phpstan-ignore-next-line -- WP_CLI exists only under the wp-cli runtime.
			\WP_CLI::add_command( 'wcpos anon-id', CLI\Anon_ID_Command::class );
			if ( ! class_exists( CLI\User_Identity_Command::class ) ) {
				require_once __DIR__ . '/CLI/User_Identity_Command.php';
			}
			// @phpstan-ignore-next-line -- WP_CLI exists only under the wp-cli runtime.
			\WP_CLI::add_command( 'wcpos user-identity', CLI\User_Identity_Command::class );
		}

		// Environment variables.
		self::load_env( \dirname( $host_file ) . '/.env' );

		// Activate plugin.
		new Activator();

		// Deactivate plugin.
		new Deactivator();

		// Declare WooCommerce feature compatibility.
		add_action(
			'before_woocommerce_init',
			static function () use ( $host_file ): void {
				if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
					\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', $host_file, true );
					\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'product_instance_caching', $host_file, true );
				}
			}
		);

		// Caching can cause all sorts of issues with the POS, so we attempt to disable caching for POS templates.
		add_action( 'plugins_loaded', array( self::class, 'disable_page_cache' ), 0 );
	}

	/**
	 * Disable page caching for the POS auth and checkout pages. Hooked at plugins_loaded@0.
	 */
	public static function disable_page_cache(): void {
		// The auth page renders a per-request CSRF state and must never be served from a page cache.
		if ( self::current_request_is_uncacheable() ) {
			// 1) Hard kill all LSCache features (cache + optimisation).
			if ( ! \defined( 'LITESPEED_DISABLE_ALL' ) ) {
				\define( 'LITESPEED_DISABLE_ALL', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- third-party constant.
			}

			// 2) Belt-and-braces: mark the response non-cacheable for older LSCache versions.
			if ( ! \defined( 'LSCACHE_NO_CACHE' ) ) {
				\define( 'LSCACHE_NO_CACHE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- third-party constant.
			}

			// 3) Disable W3 Total Cache minify
			if ( ! \defined( 'DONOTMINIFY' ) ) {
				\define( 'DONOTMINIFY', 'true' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- third-party constant.
			}

			// 4) Disable WP Super Cache
			if ( ! \defined( 'DONOTCACHEPAGE' ) ) {
				\define( 'DONOTCACHEPAGE', 'true' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- third-party constant.
			}
		}
	}

	/**
	 * Check whether the request path must bypass page caching.
	 *
	 * @param string $request_uri Raw request URI.
	 * @param string $home_path   Site home URL path.
	 * @return bool
	 */
	public static function is_uncacheable_request( string $request_uri, string $home_path ): bool {
		// Decode both sides so an encoded (/caf%C3%A9) or raw (/café) home path matches either request form.
		$path      = rawurldecode( (string) wp_parse_url( $request_uri, PHP_URL_PATH ) );
		$home_path = '/' . trim( rawurldecode( $home_path ), '/' );

		if ( '/' !== $home_path && 0 === stripos( $path, $home_path . '/' ) ) {
			$path = substr( $path, strlen( $home_path ) );
		}

		return 1 === preg_match( '#^(wcpos-auth|wcpos-checkout)(/|$)#i', trim( $path, '/' ) );
	}

	/**
	 * Check whether the current request must bypass page caching.
	 *
	 * @return bool
	 */
	private static function current_request_is_uncacheable(): bool {
		if ( ! isset( $_SERVER['REQUEST_URI'] ) ) {
			return false;
		}

		// Not sanitised: sanitize_text_field() strips percent-encoded octets, so an encoded home path would never match.
		$request_uri = (string) wp_unslash( $_SERVER['REQUEST_URI'] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- matched against a fixed pattern only, never output or stored.

		return self::is_uncacheable_request( $request_uri, (string) wp_parse_url( home_url(), PHP_URL_PATH ) );
	}

	/**
	 * Load .env flags for development. Skips comments and lines without `=`; never overrides a set variable.
	 *
	 * @param string $file The path to the .env file.
	 */
	private static function load_env( string $file ): void {
		if ( ! file_exists( $file ) ) {
			return;
		}

		$lines = file( $file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES );
		if ( false === $lines ) {
			return;
		}

		foreach ( $lines as $line ) {
			$line = trim( $line );
			if ( '' === $line || 0 === strpos( $line, '#' ) || false === strpos( $line, '=' ) ) {
				continue;
			}

			list($name, $value) = explode( '=', $line, 2 );
			$name               = trim( $name );
			$value              = trim( $value );

			if (
				! \array_key_exists( $name, $_SERVER )
				&& ! \array_key_exists( $name, $_ENV )
				&& false === \getenv( $name )
			) {
				putenv( \sprintf( '%s=%s', $name, $value ) );
				$_ENV[ $name ] = $value;
			}
		}
	}
}
