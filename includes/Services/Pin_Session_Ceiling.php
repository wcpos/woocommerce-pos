<?php
/**
 * Capability ceiling for a session minted by Cashier PIN (#2998).
 *
 * @package WCPOS\WooCommercePOS\Services
 */

namespace WCPOS\WooCommercePOS\Services;

use WP_User;

/**
 * A PIN sign-in proves "may run a till as this person", not "may administer".
 *
 * While the request is authenticated by a PIN-marked WCPOS token, the token's user holds
 * at most the plugin's registered cashier defaults plus the two manager till overrides,
 * in every namespace. Nothing here widens a grant; both filters only remove.
 */
final class Pin_Session_Ceiling {
	/**
	 * Meta caps refused under the ceiling whatever they map to: user management of
	 * anyone, and application passwords, which would outlive the PIN session uncapped.
	 * `edit_user` is listed separately, because only the self case is refused outright.
	 */
	private const ALWAYS_DENIED = array(
		'promote_user',
		'remove_user',
		'delete_user',
		'create_app_password',
		'list_app_passwords',
		'read_app_password',
		'edit_app_password',
		'delete_app_password',
		'delete_app_passwords',
	);

	/**
	 * The ceiling, memoised for this request only.
	 *
	 * @var string[]|null
	 */
	private static $capabilities = null;

	/**
	 * True while current_user_can_uncapped() runs its check.
	 *
	 * @var bool
	 */
	private static $suspended = false;

	/**
	 * The capabilities a PIN session may hold: the registered cashier defaults (never the
	 * live role, so a widened store role does not widen the ceiling), the POS entry caps,
	 * and the manager till overrides (variance approval at close, reassigning a sale).
	 *
	 * @return string[]
	 */
	public static function capabilities(): array {
		if ( null === self::$capabilities ) {
			self::$capabilities = array_values(
				array_unique(
					array_merge(
						Permission_Registry::defaults_for_role( 'cashier' ),
						array( 'access_woocommerce_pos', 'read', 'exist', 'manage_woocommerce_pos_closures', 'reassign_woocommerce_pos_sales' )
					)
				)
			);
		}

		return self::$capabilities;
	}

	/**
	 * Whether the ceiling applies to this user in this request.
	 *
	 * @param int $user_id User being checked.
	 */
	public static function active_for( int $user_id ): bool {
		if ( self::$suspended || $user_id < 1 ) {
			return false;
		}
		$auth = Auth::instance();

		return $user_id === $auth->token_user_id() && $auth->token_is_pin();
	}

	/**
	 * `user_has_cap` at PHP_INT_MAX: turn off every grant outside the ceiling. Never adds one.
	 *
	 * @param array   $allcaps All capabilities of the user.
	 * @param array   $caps    Required primitive caps.
	 * @param array   $args    Requested cap, user id, extra args.
	 * @param WP_User $user    The user.
	 *
	 * @return array
	 */
	public static function filter_user_has_cap( $allcaps, $caps, $args, $user ) {
		if ( ! \is_array( $allcaps ) || ! $user instanceof WP_User || ! self::active_for( (int) $user->ID ) ) {
			return $allcaps;
		}
		$ceiling = array_flip( self::capabilities() );
		foreach ( array_keys( $allcaps ) as $cap ) {
			if ( ! isset( $ceiling[ $cap ] ) ) {
				$allcaps[ $cap ] = false;
			}
		}

		return $allcaps;
	}

	/**
	 * `map_meta_cap` at PHP_INT_MAX: append `do_not_allow` when a mapped primitive is outside
	 * the ceiling. This is the check a multisite super admin cannot skip, and it also catches
	 * role-name checks. User management and application passwords are refused whatever they
	 * map to, since self-edits map to no primitive at all.
	 *
	 * @param array  $caps    Mapped primitive caps.
	 * @param string $cap     Requested capability.
	 * @param int    $user_id User being checked.
	 * @param array  $args    Extra args.
	 *
	 * @return array
	 */
	public static function filter_map_meta_cap( $caps, $cap, $user_id, $args ) {
		if ( ! \is_array( $caps ) || ! self::active_for( (int) $user_id ) ) {
			return $caps;
		}
		// `edit_users` on one's own id is how WooCommerce's REST checks a self edit.
		$self_edit = \in_array( $cap, array( 'edit_user', 'edit_users' ), true ) && isset( $args[0] ) && (int) $args[0] === (int) $user_id;
		if ( $self_edit || \in_array( $cap, self::ALWAYS_DENIED, true ) || array() !== array_diff( $caps, self::capabilities() ) ) {
			$caps[] = 'do_not_allow';
		}

		return $caps;
	}

	/**
	 * `current_user_can()` with the ceiling suspended for the one check.
	 *
	 * For READ-ONLY decisions about which store or till a person may open, and nothing else
	 * (desk ruling 2026-12-09). Callers, both in WCPOS Pro:
	 * - `includes/API/V1/Stores.php`, the store detail read bypass on `manage_woocommerce_pos`;
	 * - `includes/Registers.php`, the unassigned-register reach on `manage_options`.
	 * Any write stays capped.
	 *
	 * @param string $cap     Capability.
	 * @param mixed  ...$args Extra args, as for current_user_can().
	 */
	public static function current_user_can_uncapped( string $cap, ...$args ): bool {
		$previous        = self::$suspended;
		self::$suspended = true;
		try {
			return current_user_can( $cap, ...$args );
		} finally {
			self::$suspended = $previous;
		}
	}
}
