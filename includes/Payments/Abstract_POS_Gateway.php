<?php
/**
 * Base class for POS payment gateway adapters.
 *
 * @package WCPOS\WooCommercePOS\Payments
 */

namespace WCPOS\WooCommercePOS\Payments;

\defined( 'ABSPATH' ) || die;

use WC_Order;
use WC_Payment_Gateway;
use WCPOS\WooCommercePOS\Gateways;
use WCPOS\WooCommercePOS\Services\Receipt_Data_Builder;
use WP_REST_Request;

/**
 * WC gateway base that also exposes the POS gateway adapter interface.
 */
abstract class Abstract_POS_Gateway extends WC_Payment_Gateway implements Gateway_Adapter_Interface {
	/**
	 * Register the legacy public filter contract for compatibility.
	 */
	protected function register_pos_gateway_contract_hooks(): void {
		add_filter( 'wcpos_payment_gateway_provider', array( $this, 'wcpos_provider' ), 10, 3 );
		add_filter( 'wcpos_payment_gateway_pos_type', array( $this, 'wcpos_pos_type' ), 10, 3 );
		add_filter( 'wcpos_payment_gateway_provider_data', array( $this, 'wcpos_provider_data' ), 10, 3 );
		add_filter( 'wcpos_payment_gateway_bootstrap', array( $this, 'wcpos_bootstrap' ), 10, 4 );
		add_filter( 'wcpos_process_checkout_action_' . $this->id, array( $this, 'wcpos_process_checkout_action' ), 10, 5 );
	}

	/**
	 * Refuse a form payment that does not come from a cashier.
	 *
	 * @param int $order_id The order being paid.
	 *
	 * @return array|null The gateway's failure result, or null when a cashier is paying.
	 */
	protected function refuse_without_cashier( int $order_id ): ?array {
		if ( Gateways::is_cashier_request( $order_id ) ) {
			return null;
		}

		/* translators: Checkout error shown when a payment method requires a cashier. */
		wc_add_notice( __( 'This payment method can only be used by a cashier.', 'woocommerce-pos' ), 'error' );

		return array(
			'result'   => 'failure',
			'redirect' => '',
		);
	}

	/**
	 * Symbol position for the pay page fields: the order's POS store, else the site.
	 *
	 * @param WC_Order|false|null $order The order being paid, if any.
	 */
	protected function pay_page_currency_position( $order ): string {
		$store    = $order ? Receipt_Data_Builder::resolve_pos_store( $order ) : null;
		$position = $store && method_exists( $store, 'get_currency_position' ) ? (string) $store->get_currency_position() : '';

		return '' !== $position ? $position : (string) get_option( 'woocommerce_currency_pos' );
	}

	/**
	 * Note that a refund outside WCPOS was recorded without sending money.
	 *
	 * @param int                   $order_id Order ID.
	 * @param float|int|string|null $amount   Refund amount.
	 */
	protected function add_recorded_refund_note( $order_id, $amount ): void {
		if ( wcpos_request() ) {
			return;
		}

		$order = wc_get_order( $order_id );
		if ( ! $order instanceof WC_Order ) {
			return;
		}

		if ( is_numeric( $amount ) ) {
			$note = sprintf(
				/* translators: %s: refund amount in the order currency. */
				__( 'Refund of %s recorded only. Nothing was sent to a payment provider: return the money to the customer outside WCPOS.', 'woocommerce-pos' ),
				wc_price( $amount, array( 'currency' => $order->get_currency() ) )
			);
		} else {
			/* translators: Manual refund recorded without a specified amount. */
			$note = __( 'Refund recorded only. Nothing was sent to a payment provider: return the money to the customer outside WCPOS.', 'woocommerce-pos' );
		}

		$order->add_order_note( $note, 0, true );
	}

	/**
	 * Provider family identifier.
	 *
	 * @param WP_REST_Request|null $request Request object.
	 */
	public function get_pos_provider( ?WP_REST_Request $request = null ): string {
		return $this->id;
	}

	/**
	 * POS handling type.
	 *
	 * @param WP_REST_Request|null $request Request object.
	 */
	public function get_pos_type( ?WP_REST_Request $request = null ): string {
		return 'manual';
	}

	/**
	 * Provider-specific public metadata.
	 *
	 * @param WP_REST_Request|null $request Request object.
	 */
	public function get_pos_provider_data( ?WP_REST_Request $request = null ): array {
		return array();
	}

	/**
	 * Whether the gateway supports the POS checkout flow.
	 *
	 * @param WP_REST_Request|null $request Request object.
	 */
	public function supports_pos_checkout( ?WP_REST_Request $request = null ): bool {
		return true;
	}

	/**
	 * Whether POS may initiate automatic refunds for this gateway.
	 *
	 * @param WP_REST_Request|null $request Request object.
	 */
	public function supports_pos_automatic_refunds( ?WP_REST_Request $request = null ): bool {
		return false;
	}

	/**
	 * Whether POS may initiate provider refunds for this gateway.
	 *
	 * @param WP_REST_Request|null $request Request object.
	 */
	public function supports_pos_provider_refunds( ?WP_REST_Request $request = null ): bool {
		return false;
	}

	/**
	 * Bootstrap response for the POS app.
	 *
	 * @param array                $context Bootstrap context.
	 * @param WP_REST_Request|null $request Request object.
	 */
	public function get_pos_bootstrap_response( array $context, ?WP_REST_Request $request = null ): array {
		return array(
			'gateway_id'    => $this->id,
			'status'        => 'ready',
			'expires_at'    => null,
			'provider_data' => $this->get_pos_provider_data( $request ),
		);
	}

	/**
	 * Legacy provider filter callback.
	 *
	 * @param string $provider Provider value.
	 * @param mixed  $gateway  Gateway object.
	 * @param mixed  $request  REST request.
	 */
	public function wcpos_provider( $provider, $gateway, $request = null ) {
		if ( $this->matches_gateway( $gateway ) ) {
			return $this->get_pos_provider( $request instanceof WP_REST_Request ? $request : null );
		}

		return $provider;
	}

	/**
	 * Legacy POS type filter callback.
	 *
	 * @param string $pos_type POS type.
	 * @param mixed  $gateway  Gateway object.
	 * @param mixed  $request  REST request.
	 */
	public function wcpos_pos_type( $pos_type, $gateway, $request = null ) {
		if ( $this->matches_gateway( $gateway ) ) {
			return $this->get_pos_type( $request instanceof WP_REST_Request ? $request : null );
		}

		return $pos_type;
	}

	/**
	 * Legacy provider-data filter callback.
	 *
	 * @param array $provider_data Provider data.
	 * @param mixed $gateway       Gateway object.
	 * @param mixed $request       REST request.
	 */
	public function wcpos_provider_data( $provider_data, $gateway, $request = null ) {
		if ( $this->matches_gateway( $gateway ) ) {
			return $this->get_pos_provider_data( $request instanceof WP_REST_Request ? $request : null );
		}

		return $provider_data;
	}

	/**
	 * Legacy bootstrap filter callback.
	 *
	 * @param array  $response   Bootstrap response.
	 * @param string $gateway_id Gateway ID.
	 * @param array  $context    Bootstrap context.
	 * @param mixed  $request    REST request.
	 */
	public function wcpos_bootstrap( $response, $gateway_id, $context = array(), $request = null ) {
		if ( $this->id === $gateway_id ) {
			return $this->get_pos_bootstrap_response( $context, $request instanceof WP_REST_Request ? $request : null );
		}

		return $response;
	}

	/**
	 * Legacy checkout-action filter callback.
	 *
	 * @param array|\WP_Error $state        Checkout state.
	 * @param string          $action       Checkout action.
	 * @param array           $payment_data Payment data.
	 * @param WC_Order        $order        Order object.
	 * @param mixed           $request      REST request.
	 *
	 * @return array|\WP_Error
	 */
	public function wcpos_process_checkout_action( $state, $action, $payment_data, $order, $request = null ) {
		if ( is_wp_error( $state ) ) {
			return $state;
		}

		if ( ! is_array( $state ) || ( $state['gateway_id'] ?? '' ) !== $this->id || ! $order instanceof WC_Order ) {
			return $state;
		}

		return $this->process_pos_checkout_action(
			$state,
			(string) $action,
			$payment_data,
			$order,
			$request instanceof WP_REST_Request ? $request : null
		);
	}

	/**
	 * Whether the filtered gateway is this adapter's gateway.
	 *
	 * @param mixed $gateway Gateway object.
	 */
	private function matches_gateway( $gateway ): bool {
		return $gateway instanceof WC_Payment_Gateway && $this->id === $gateway->id;
	}
}
