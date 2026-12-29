<?php
/**
 * Loads the POS Payment Gateways.
 *
 * @author   Paul Kilmurray <paul@kilbot.com>
 *
 * @see     https://wcpos.com
 * @package WCPOS\WooCommercePOS
 */

namespace WCPOS\WooCommercePOS;

/**
 * Gateways class.
 */
class Gateways {
	/**
	 * The gateway registry this class has already rebuilt, compared by identity.
	 *
	 * @var object|null
	 */
	private static $rebuilt_registry = null;

	/**
	 * Constructor.
	 */
	public function __construct() {
		self::register_pos_gateways();
		add_filter( 'woocommerce_available_payment_gateways', array( $this, 'available_payment_gateways' ), 99 );
	}

	/** Add the POS gateways to WooCommerce's gateway list. Idempotent; called from Activator's constructor, which both this plugin's file and Pro's run at plugin load, and again from this class's constructor. */
	public static function register_pos_gateways(): void {
		if ( false === has_filter( 'woocommerce_payment_gateways', array( self::class, 'payment_gateways' ) ) ) {
			add_filter( 'woocommerce_payment_gateways', array( self::class, 'payment_gateways' ) );
		}
	}

	/**
	 * WooCommerce's registered gateways keyed by id, rebuilt once when the cached list predates the POS filter.
	 *
	 * @return array
	 */
	public static function registered(): array {
		$registry = WC()->payment_gateways();
		$gateways = $registry->payment_gateways();

		if ( ( ! isset( $gateways['pos_cash'] ) || ! isset( $gateways['pos_card'] ) )
			&& ! self::should_suppress_pos_gateways( is_admin(), $GLOBALS['plugin_page'] ?? null )
			&& self::$rebuilt_registry !== $registry ) {
			self::$rebuilt_registry = $registry;
			$registry->init();
			$gateways = $registry->payment_gateways();
		}

		return $gateways;
	}

	/**
	 * Add POS gateways
	 * BEWARE: some gateways/themes/plugins call this very early on every page!!
	 * We cannot guarantee that $wp is set, so we cannot use wcpos_request.
	 *
	 * @param array $gateways The registered payment gateways.
	 *
	 * @return array
	 */
	public static function payment_gateways( array $gateways ): array {
		global $plugin_page;

		// Early exit for WooCommerce settings, ie: don't show POS gateways.
		if ( self::should_suppress_pos_gateways( is_admin(), $plugin_page ) ) {
			return $gateways;
		}

		// All other cases, the default POS gateways are added.
		return array_merge(
			$gateways,
			array(
				'WCPOS\WooCommercePOS\Gateways\Cash',
				'WCPOS\WooCommercePOS\Gateways\Card',
			)
		);
	}

	/**
	 * Decide whether the POS gateways should be withheld from registration.
	 *
	 * Pure policy function: all ambient state is passed in, so it makes no
	 * WordPress calls and reads no globals.
	 *
	 * NOTE: the loose `==` comparison is carried over verbatim from the inline
	 * implementation this was extracted from. `$plugin_page` is a WordPress
	 * global that is commonly `null`, and on PHP 7.4 a loose comparison against
	 * a non-empty string behaves differently from PHP 8 for some falsy values,
	 * so the comparison operator is preserved rather than tightened.
	 *
	 * @param bool  $is_admin    Result of is_admin() for the current request.
	 * @param mixed $plugin_page The WordPress `$plugin_page` global.
	 *
	 * @return bool True when the POS gateways must not be registered.
	 */
	public static function should_suppress_pos_gateways( bool $is_admin, $plugin_page ): bool {
		return $is_admin && 'wc-settings' == $plugin_page;
	}

	/**
	 * Whether this request comes from a cashier: its user may open the POS, or its URL carries a valid cashier token for the order.
	 *
	 * On the pay page the current user is the order's customer, so only the token can tell. Not cached: the
	 * list is also asked for before WordPress has parsed the order id.
	 *
	 * @param int $order_id The order being paid, or 0 when there is none.
	 */
	public static function is_cashier_request( int $order_id ): bool {
		$user = wp_get_current_user();
		if ( $user->exists() && Services\Cashier::instance()->can_open_pos( $user ) ) {
			return true;
		}

		$order = $order_id > 0 ? wc_get_order( $order_id ) : false;

		return $order instanceof \WC_Order && '' === Form_Handler::cashier_token_status( $order );
	}

	/**
	 * Get available payment POS gateways,
	 * - Order and set default order
	 * - Also going to remove icons from the gateways.
	 *
	 * - NOTE: lots of plugins/themes call this filter and I can't guarantee that $gateways is an array
	 *
	 * @param null|array $gateways The available payment gateways.
	 *
	 * @return null|array The available payment gateways.
	 */
	public function available_payment_gateways( ?array $gateways ): ?array {
		// early exit.
		if ( ! wcpos_request() ) {
			return $gateways;
		}

		if ( ! self::is_cashier_request( absint( $GLOBALS['wp']->query_vars['order-pay'] ?? 0 ) ) ) {
			return $gateways;
		}

		// use POS settings.
		$settings = wcpos_get_settings( 'payment_gateways' );

		/*
		 * Get all payment gateways.
		 *
		 * NOTE: this reads the public `payment_gateways` property directly rather
		 * than calling the `payment_gateways()` accessor. Preserved verbatim - the
		 * two are not interchangeable in every WooCommerce version.
		 */
		$all_gateways = WC()->payment_gateways->payment_gateways;

		return self::order_gateways( $all_gateways, $settings );
	}

	/**
	 * Apply the POS gateway availability, presentation and ordering policy.
	 *
	 * Selects the gateways enabled in the POS `payment_gateways` settings,
	 * overrides each one's title, blanks its icon, forces it enabled and marks the
	 * configured `default_gateway` as chosen, then sorts the result by the
	 * per-gateway `order` setting.
	 * A disabled or unknown default yields the first enabled gateway as chosen,
	 * so a pay form with enabled gateways never renders without a selection.
	 *
	 * Free of ambient state - it makes no WordPress calls and reads no globals, so
	 * it can be exercised directly in unit tests. It is NOT side-effect free: the
	 * gateway objects are mutated in place, which in production means the live
	 * `WC()->payment_gateways->payment_gateways` singletons. That is the existing
	 * mechanism (Admin\Orders\Single_Order::add_available_gateways() relies on the
	 * same singleton mutation) and is preserved deliberately.
	 *
	 * NOTE: neither parameter carries a native typehint. Lots of plugins/themes
	 * call the `woocommerce_available_payment_gateways` filter and neither the
	 * gateway list nor the settings shape is guaranteed; a native `array` here
	 * would turn today's warning into an uncatchable TypeError on the payment
	 * path. Behaviour for unexpected shapes is preserved exactly as it was inline.
	 *
	 * @param array $gateways All registered payment gateway objects.
	 * @param array $settings The POS `payment_gateways` settings blob.
	 *
	 * @return array The enabled gateways, keyed by gateway id, in settings order.
	 */
	public static function order_gateways( $gateways, $settings ): array {
		$_available_gateways = array();

		foreach ( $gateways as $gateway ) {
			if ( isset( $settings['gateways'][ $gateway->id ] ) && $settings['gateways'][ $gateway->id ]['enabled'] ) {
				if ( isset( $settings['gateways'][ $gateway->id ]['title'] ) ) {
					$gateway->title = $settings['gateways'][ $gateway->id ]['title'];
				}

				/*
				 * There is an issue over-writing the description field because some gateways use this for info,
				 * eg: Account Funds uses it to show the current balance.
				 */
				// if ( isset( $settings['gateways'][ $gateway->id ]['description'] ) ) {
				// $gateway->description = $settings['gateways'][ $gateway->id ]['description'];
				// }.

				$gateway->icon    = '';
				$gateway->enabled = 'yes';
				$gateway->chosen  = $gateway->id === $settings['default_gateway'];

				$_available_gateways[ $gateway->id ] = $gateway;
			}
		}

		/*
		 * Order the available gateways according to the settings.
		 *
		 * Gateways without an explicit order sort after configured gateways.
		 */
		uksort(
			$_available_gateways,
			function ( $a, $b ) use ( $settings ) {
				return ( $settings['gateways'][ $a ]['order'] ?? PHP_INT_MAX ) <=> ( $settings['gateways'][ $b ]['order'] ?? PHP_INT_MAX );
			}
		);

		if ( $_available_gateways && ! in_array( true, array_column( $_available_gateways, 'chosen' ), true ) ) {
			$_available_gateways[ array_key_first( $_available_gateways ) ]->chosen = true;
		}

		return $_available_gateways;
	}
}
