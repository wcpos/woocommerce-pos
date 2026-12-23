<?php
/**
 * WCPOS cashier PIN field on the WP Admin user profile.
 *
 * @package WCPOS\WooCommercePOS\Admin
 */

namespace WCPOS\WooCommercePOS\Admin;

use WCPOS\WooCommercePOS\Services\Cashier;
use WCPOS\WooCommercePOS\Services\Cashier_Pin;
use WP_Error;
use WP_User;

/**
 * Lets an administrator set, replace or clear a POS user's PIN. Loaded only on the profile and
 * user-edit screens. WordPress checks the `update-user_<id>` nonce and `edit_user` before the
 * update hooks fire; the handlers re-check the full gate. The PIN is never echoed back.
 */
class User_Profile_Pin {
	/** Register the field and its save handlers. */
	public function __construct() {
		add_action( 'show_user_profile', array( $this, 'render' ) );
		add_action( 'edit_user_profile', array( $this, 'render' ) );
		add_action( 'personal_options_update', array( $this, 'save' ) );
		add_action( 'edit_user_profile_update', array( $this, 'save' ) );
		add_action( 'user_profile_update_errors', array( $this, 'validate' ), 10, 3 );
	}

	/**
	 * Who may set a PIN. `edit_user` alone is not enough: cashiers hold `edit_users`.
	 *
	 * @param int $target_id User whose PIN would change.
	 */
	private function can_set( int $target_id ): bool {
		return current_user_can( 'edit_user', $target_id ) && current_user_can( 'manage_woocommerce_pos' );
	}

	/**
	 * Print the section for a POS user, when the viewer may set their PIN.
	 * Show the field only while Cashier PINs are released.
	 *
	 * @param WP_User $user User being edited.
	 */
	public function render( $user ): void {
		if ( ! Cashier_Pin::released() || ! $user instanceof WP_User || ! $this->can_set( $user->ID ) || ! Cashier::instance()->can_open_pos( $user ) ) {
			return;
		}
		$set_at = Cashier_Pin::set_at( $user->ID );
		?>
		<h2><?php esc_html_e( 'WCPOS cashier PIN', 'woocommerce-pos' ); ?></h2>
		<table class="form-table" role="presentation">
			<tr>
				<th><label for="wcpos_pin"><?php esc_html_e( 'PIN', 'woocommerce-pos' ); ?></label></th>
				<td>
					<input type="password" name="wcpos_pin" id="wcpos_pin" value="" class="regular-text" inputmode="numeric" autocomplete="new-password" pattern="[0-9]{4,6}" maxlength="6" />
					<p class="description">
						<?php
						if ( null === $set_at ) {
							esc_html_e( 'No PIN set.', 'woocommerce-pos' );
						} else {
							/* translators: %s: date the PIN was set. */
							echo esc_html( sprintf( __( 'A PIN is set (since %s).', 'woocommerce-pos' ), wp_date( get_option( 'date_format' ), $set_at ) ) );
						}
						?>
					</p>
					<?php if ( null !== $set_at ) : ?>
						<label for="wcpos_pin_remove"><input type="checkbox" name="wcpos_pin_remove" id="wcpos_pin_remove" value="1" /> <?php esc_html_e( 'Remove PIN', 'woocommerce-pos' ); ?></label>
					<?php endif; ?>
					<p class="description"><?php esc_html_e( '4 to 6 digits. Used to take over or unlock a shared till. It is never shown again.', 'woocommerce-pos' ); ?></p>
				</td>
			</tr>
		</table>
		<?php
	}

	/**
	 * Refuse a non-blank PIN that is not 4 to 6 digits, before WordPress saves the user.
	 *
	 * @param WP_Error $errors Profile errors.
	 * @param bool     $update Whether an existing user is being updated.
	 * @param object   $user   User data being saved.
	 */
	public function validate( $errors, $update, $user ): void {
		if ( ! $update || ! $errors instanceof WP_Error || empty( $user->ID ) || ! $this->can_set( (int) $user->ID ) || $this->posted_remove() ) {
			return;
		}
		$pin = $this->posted_pin();
		if ( '' !== $pin && ! Cashier_Pin::is_valid_format( $pin ) ) {
			$errors->add( 'wcpos_pin_invalid', __( 'The PIN must be 4 to 6 digits.', 'woocommerce-pos' ) );
		}
	}

	/**
	 * Apply the posted PIN: remove when ticked, set when valid, otherwise leave it.
	 *
	 * @param int $user_id User being saved.
	 */
	public function save( $user_id ): void {
		$user_id = (int) $user_id;
		if ( ! $this->can_set( $user_id ) ) {
			return;
		}
		if ( $this->posted_remove() ) {
			Cashier_Pin::clear( $user_id, get_current_user_id() );
			return;
		}
		$pin = $this->posted_pin();
		if ( Cashier_Pin::is_valid_format( $pin ) ) {
			Cashier_Pin::set( $user_id, $pin, get_current_user_id() );
		}
	}

	/** Whether "Remove PIN" was ticked. */
	private function posted_remove(): bool {
		return ! empty( $_POST['wcpos_pin_remove'] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- WordPress checked update-user_<id> before these hooks.
	}

	/**
	 * The posted PIN, unslashed and untrimmed; it is validated before any use and never stored.
	 */
	private function posted_pin(): string {
		$pin = isset( $_POST['wcpos_pin'] ) ? wp_unslash( $_POST['wcpos_pin'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Nonce checked by WordPress; sanitizing would trim, and the value is only matched against 4-6 digits.

		return \is_string( $pin ) ? $pin : '';
	}
}
