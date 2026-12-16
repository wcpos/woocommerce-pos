<?php
/**
 * Checkout Settings Section.
 *
 * @package WCPOS\WooCommercePOS
 */

namespace WCPOS\WooCommercePOS\Services\Settings;

use WCPOS\WooCommercePOS\Services\Cashier_Pin;

/**
 * The Checkout Settings Section: receipt mode, email toggles, POS
 * checkout-page asset dequeues, and the store-wide till settings and locks.
 */
class Checkout_Section extends Abstract_Section {
	/** The most quick discount keys a store keeps; the app's keypad and wire reader use the same limit. */
	public const MAX_QUICK_DISCOUNTS = 8;

	/**
	 * Section id.
	 */
	public function id(): string {
		return 'checkout';
	}

	/**
	 * Section defaults.
	 */
	public function defaults(): array {
		return array(
			'receipt_default_mode' => 'fiscal',
			'prevent_overselling'   => false,
			'admin_emails'    => array(
				'enabled'         => true,
				'new_order'       => true,
				'cancelled_order' => true,
				'failed_order'    => true,
			),
			'customer_emails' => array(
				'enabled'                   => true,
				'customer_on_hold_order'    => true,
				'customer_processing_order' => true,
				'customer_completed_order'  => true,
				'customer_refunded_order'   => true,
				'customer_failed_order'     => true,
			),
			'cashier_emails'  => array(
				'enabled'   => false,
				'new_order' => true,
			),
			// this is used in the POS, not in WP Admin (at the moment).
			'dequeue_script_handles' => array(
				'admin-bar',
				'wc-add-to-cart',
			),
			'dequeue_style_handles' => array(
				'admin-bar',
				'woocommerce-general',
				'woocommerce-inline',
				'woocommerce-layout',
				'woocommerce-smallscreen',
				'woocommerce-blocktheme',
				'wp-block-library',
			),
			'disable_wp_head'   => false,
			'disable_wp_footer' => false,
			// Store-wide till settings and locks (roadmap#629). Defaults match the
			// app's bundled defaults and every lock starts open, so an existing
			// install changes nothing on a till until the owner sets one.
			'till_auto_show_receipt'  => true,
			'till_auto_print_receipt' => false,
			'till_quick_discounts'    => array( 5, 10, 15 ),
			'till_locks'              => self::till_lock_defaults(),
			// Cashier PINs and Lock the till (roadmap#634). Store-only: a cashier
			// never overrides them, so they are not in till_locks. Off and `never`
			// by default, so a store that has not opted in changes nothing.
			'till_cashier_pins'       => false,
			'till_lock_after'         => 'never',
		);
	}

	/**
	 * The Lock the till values, as the app reads them: never, after each sale,
	 * or after this many idle minutes.
	 *
	 * @return string[]
	 */
	public static function till_lock_after_values(): array {
		return array( 'never', 'after_sale', '1', '5', '15', '30' );
	}

	/**
	 * The six till locks, all open. `true` means the store's value is locked.
	 *
	 * @return array<string,bool>
	 */
	public static function till_lock_defaults(): array {
		return array(
			'auto_show_receipt'  => false,
			'auto_print_receipt' => false,
			'quick_discounts'    => false,
			'default_customer'   => false,
			'currency_format'    => false,
			'tax_display'        => false,
		);
	}

	/**
	 * Replace the quick discount list whole on PATCH; everything else,
	 * including the locks, keeps the default recursive merge.
	 *
	 * @param array $existing Existing settings view.
	 * @param array $patch    Incoming partial payload.
	 *
	 * @return array
	 */
	public function merge( array $existing, array $patch ): array {
		// WordPress skips validate_callback for null, so null leaves the stored value unchanged.
		foreach ( array( 'till_auto_show_receipt', 'till_auto_print_receipt', 'till_quick_discounts', 'till_locks', 'till_cashier_pins', 'till_lock_after' ) as $key ) {
			if ( ! isset( $patch[ $key ] ) ) {
				unset( $patch[ $key ] );
			}
		}

		if ( \array_key_exists( 'till_quick_discounts', $patch ) ) {
			unset( $existing['till_quick_discounts'] );
		}

		return parent::merge( $existing, $patch );
	}

	/**
	 * Migrate legacy boolean email settings to array format, in memory only.
	 * The stored boolean becomes the `enabled` flag over the default subkeys.
	 *
	 * @param array $raw Raw option value.
	 */
	protected function migrate( array $raw ): array {
		$defaults = $this->defaults();
		foreach ( array( 'admin_emails', 'customer_emails' ) as $key ) {
			if ( isset( $raw[ $key ] ) && \is_bool( $raw[ $key ] ) ) {
				$migrated            = $defaults[ $key ];
				$migrated['enabled'] = $raw[ $key ];
				$raw[ $key ]         = $migrated;
			}
		}

		return $raw;
	}

	/**
	 * Strip the legacy global order_status key on save — but ONLY once its
	 * seed is reflected in the payment_gateways option. Gateway reads are
	 * pure (they apply the legacy seed in memory without persisting), so
	 * stripping earlier would destroy the seed before any payment-gateways
	 * save persists per-gateway statuses, silently reverting them to
	 * defaults on pre-1.9 sites.
	 * This guard can become an unconditional unset once every active site has saved payment-gateways settings under the per-gateway-status schema (post-1.10 migration window).
	 *
	 * @param array $settings Settings about to be saved.
	 */
	protected function sanitize( array $settings ): array {
		unset( $settings['auto_print_receipt'], $settings['default_gateway'], $settings['gateways'] );
		if ( \array_key_exists( 'prevent_overselling', $settings ) ) {
			$settings['prevent_overselling'] = rest_sanitize_boolean( $settings['prevent_overselling'] );
		}
		if ( \array_key_exists( 'till_quick_discounts', $settings ) && \is_array( $settings['till_quick_discounts'] ) ) {
			$rounded = array_map(
				function ( $value ) {
					return \is_int( $value ) ? $value : round( (float) $value, 2 );
				},
				$settings['till_quick_discounts']
			);
			$unique  = array_unique( $rounded, SORT_NUMERIC );
			sort( $unique, SORT_NUMERIC );
			$settings['till_quick_discounts'] = array_values( $unique );
		}
		if ( \array_key_exists( 'till_locks', $settings ) && \is_array( $settings['till_locks'] ) ) {
			$locks = array();
			foreach ( array_keys( self::till_lock_defaults() ) as $lock ) {
				if ( \array_key_exists( $lock, $settings['till_locks'] ) ) {
					$locks[ $lock ] = (bool) $settings['till_locks'][ $lock ];
				}
			}
			$settings['till_locks'] = $locks;
		}
		if ( ! Cashier_Pin::released() ) {
			$settings['till_cashier_pins'] = false;
		} elseif ( \array_key_exists( 'till_cashier_pins', $settings ) ) {
			$settings['till_cashier_pins'] = rest_sanitize_boolean( $settings['till_cashier_pins'] );
		}
		if ( \array_key_exists( 'till_lock_after', $settings ) && ! \in_array( $settings['till_lock_after'], self::till_lock_after_values(), true ) ) {
			$settings['till_lock_after'] = 'never';
		}

		if ( \array_key_exists( 'order_status', $settings ) ) {
			$gateways_option = get_option( self::DB_PREFIX . 'payment_gateways', array() );
			$seed_reflected  = false;
			if ( \is_array( $gateways_option ) && isset( $gateways_option['gateways'] ) && \is_array( $gateways_option['gateways'] ) ) {
				foreach ( $gateways_option['gateways'] as $gateway ) {
					if ( \is_array( $gateway ) && isset( $gateway['order_status'] ) ) {
						$seed_reflected = true;
						break;
					}
				}
			}
			if ( $seed_reflected ) {
				unset( $settings['order_status'] );
			}
		}

		return $settings;
	}

	/**
	 * Keep previously enabled PINs off until release.
	 *
	 * @param array $settings Merged settings.
	 * @return array
	 */
	protected function compose( array $settings ): array {
		if ( ! Cashier_Pin::released() ) {
			$settings['till_cashier_pins'] = false;
		}
		return $settings;
	}

	/**
	 * REST endpoint args for checkout updates. Payment-gateway update
	 * validation lives in Payment_Gateways_Section.
	 */
	public function endpoint_args(): array {
		return array(
			'prevent_overselling' => array(
				'validate_callback' => function ( $param, $request, $key ) {
					return \is_bool( $param );
				},
			),
			'receipt_default_mode' => array(
				'validate_callback' => function ( $param, $request, $key ) {
					return \is_string( $param ) && \in_array( $param, array( 'fiscal', 'live' ), true );
				},
			),
			'admin_emails' => array(
				'validate_callback' => function ( $param, $request, $key ) {
					return \is_array( $param );
				},
			),
			'customer_emails' => array(
				'validate_callback' => function ( $param, $request, $key ) {
					return \is_array( $param );
				},
			),
			'cashier_emails' => array(
				'validate_callback' => function ( $param, $request, $key ) {
					return \is_array( $param );
				},
			),
			'till_auto_show_receipt' => array(
				'validate_callback' => function ( $param, $request, $key ) {
					return \is_bool( $param );
				},
			),
			'till_auto_print_receipt' => array(
				'validate_callback' => function ( $param, $request, $key ) {
					return \is_bool( $param );
				},
			),
			'till_quick_discounts' => array(
				'validate_callback' => function ( $param, $request, $key ) {
					if ( ! \is_array( $param ) || \count( $param ) > self::MAX_QUICK_DISCOUNTS ) {
						return false;
					}
					foreach ( $param as $value ) {
						if ( ! ( \is_int( $value ) || \is_float( $value ) ) || round( (float) $value, 2 ) <= 0 || $value > 100 ) {
							return false;
						}
					}

					return true;
				},
			),
			'till_locks' => array(
				'validate_callback' => function ( $param, $request, $key ) {
					if ( ! \is_array( $param ) ) {
						return false;
					}
					$known = self::till_lock_defaults();
					foreach ( $param as $lock => $value ) {
						if ( ! \array_key_exists( $lock, $known ) || ! \is_bool( $value ) ) {
							return false;
						}
					}

					return true;
				},
			),
			'till_cashier_pins' => array(
				'validate_callback' => function ( $param, $request, $key ) {
					return \is_bool( $param );
				},
			),
			'till_lock_after' => array(
				'validate_callback' => function ( $param, $request, $key ) {
					return \is_string( $param ) && \in_array( $param, self::till_lock_after_values(), true );
				},
			),
		);
	}
}
