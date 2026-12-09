<?php
/**
 * Order payments contract controller.
 *
 * @package WCPOS\WooCommercePOS\API\V2
 */

namespace WCPOS\WooCommercePOS\API\V2;

\defined( 'ABSPATH' ) || die;

use WC_Order;
use WC_REST_Controller;
use WCPOS\WooCommercePOS\Payments\Contract\Command_Log;
use WCPOS\WooCommercePOS\Payments\Contract\Ledger;
use WCPOS\WooCommercePOS\Payments\Contract\Descriptor_Builder;
use WCPOS\WooCommercePOS\Payments\Contract\Gateway_Submission;
use WCPOS\WooCommercePOS\Payments\Contract\Ledger_Persistence_Exception;
use WCPOS\WooCommercePOS\Payments\Contract\Money;
use WCPOS\WooCommercePOS\Payments\Contract\Money_Command;
use WCPOS\WooCommercePOS\Payments\Contract\Order_Lock;
use WCPOS\WooCommercePOS\Payments\Contract\Payment_Veto;
use WCPOS\WooCommercePOS\Services\Fiscal_Record_Writers;
use WCPOS\WooCommercePOS\Services\Permission_Rules;
use WCPOS\WooCommercePOS\Services\Sale_Action_Guard;
use WCPOS\WooCommercePOS\Sync\Order_Serializer;
use WP_Error;
use WP_REST_Request;
use WP_REST_Server;

/** Exposes the locked order payment route family. */
class Payments_Controller extends WC_REST_Controller {
	/**
	 * REST namespace.
	 *
	 * @var string
	 */
	protected $namespace = 'wcpos/v2';

	/**
	 * REST base.
	 *
	 * @var string
	 */
	protected $rest_base = 'orders';

	/**
	 * The money command each handler runs (ADR 0040 rules 5 and 6): every one carries the order
	 * revision it was built against, and every one but `record` (whose row id is its command id) a
	 * `command_id`. The status poll is not a command.
	 *
	 * @var array<string, string>
	 */
	private const COMMANDS = array(
		'create_item'  => 'record',
		'intent_item'  => 'intent',
		'capture_item' => 'capture',
		'void_item'    => 'void',
		'correct_item' => 'correct',
		'refund_item'  => 'refund',
		'submit_item'  => 'submit',
		'cancel_item'  => 'cancel',
		'close_item'   => 'close',
	);

	/** Register the order payment route family. */
	public function register_routes(): void {
		$payment_path = '/' . $this->rest_base . '/(?P<id>[\d]+)/payments';
		$method_path = '/' . $this->rest_base . '/(?P<id>[\d]+)/payment-methods/(?P<method>[\w-]+)';
		$routes       = array(
			$method_path . '/submit' => array( WP_REST_Server::CREATABLE, 'submit_item' ),
			$method_path . '/cancel' => array( WP_REST_Server::CREATABLE, 'cancel_item' ),
			$payment_path => array( WP_REST_Server::CREATABLE, 'create_item' ),
			'/' . $this->rest_base . '/(?P<id>[\d]+)/close' => array( WP_REST_Server::CREATABLE, 'close_item' ),
			$payment_path . '/(?P<uuid>[0-9a-fA-F-]{36})/status' => array( WP_REST_Server::READABLE, 'get_status' ),
			$payment_path . '/(?P<uuid>[0-9a-fA-F-]{36})/intent' => array( WP_REST_Server::CREATABLE, 'intent_item' ),
			$payment_path . '/(?P<uuid>[0-9a-fA-F-]{36})/capture' => array( WP_REST_Server::CREATABLE, 'capture_item' ),
			$payment_path . '/(?P<uuid>[0-9a-fA-F-]{36})/refund' => array( WP_REST_Server::CREATABLE, 'refund_item' ),
			$payment_path . '/(?P<uuid>[0-9a-fA-F-]{36})/void' => array( WP_REST_Server::CREATABLE, 'void_item' ),
			$payment_path . '/(?P<uuid>[0-9a-fA-F-]{36})/correct' => array(
				WP_REST_Server::CREATABLE,
				'correct_item',
				array(
					'method_id' => array(
						'type'     => 'string',
						'required' => true,
					),
					'reference' => array( 'type' => 'string' ),
				),
			),
		);
		foreach ( $routes as $route => $definition ) {
			register_rest_route(
				$this->namespace,
				$route,
				array(
					array(
						'methods'             => $definition[0],
						'callback'            => function ( $request ) use ( $definition ) {
							// Each body fetches its order only after acquiring the lock, including GET status.
							return Order_Lock::instance()->with_lock(
								(int) $request['id'],
								function () use ( $request, $definition ) {
									$kind    = null; // The status poll returns before these are set, and its write can throw into the catch.
									$command = null;
									try {
										if ( 'get_status' === $definition[1] ) {
											return $this->answer( $this->get_status( $request ), null, (int) $request['id'] ); // The status poll is not a command.
										}
										$kind    = self::COMMANDS[ $definition[1] ];
										$order   = $this->get_order( (int) $request['id'] );
										$command = is_wp_error( $order ) ? $order : Money_Command::parse( $kind, $request );
										if ( is_wp_error( $command ) ) {
											return $command;
										}
										$handler = fn( ?Money_Command $c ) => $this->{$definition[1]}( $request, $c );
										// A record with no row id is no command: its handler answers the 400. The command's origin
										// (its body's provenance) names the register that completes the sale, if it does; a replay's heal too.
										$gate   = in_array( $kind, Payment_Veto::KINDS, true ) && ( 'capture' === $kind || has_filter( 'wcpos_payment_pre_capture' ) )
											? fn() => Payment_Veto::check(
												$order,
												$kind,
												$this->veto_context( $kind, $request, $order ),
												'capture' === $kind ? fn() => Payment_Veto::settled( $order, strtolower( (string) $request['uuid'] ) ) : null,
												'capture' === $kind ? strtolower( (string) $request['uuid'] ) : null
											)
											: null;
										$result = null === $command ? $handler( null ) : Command_Log::run( $order, $command, $handler, $gate );
										return $this->answer( $result, $kind, (int) $request['id'] );
									} catch ( Ledger_Persistence_Exception $error ) {
										// The payment and paid transition were stored before a listener moved the order, so the till gets the stored payment.
										$order = 'record' === $kind && $command instanceof Money_Command && 'paid' === $error->stage && $error->transitioned ? wc_get_order( (int) $request['id'] ) : null;
										$row   = $order instanceof WC_Order ? Ledger::instance()->find( $order, $command->id() ) : null;
										if ( is_array( $row ) && 'captured' === $row['status'] ) {
											return $this->answer( $this->payment_response( $row, $order ), $kind, (int) $request['id'] );
										}
										// The payment was not stored: a retryable conflict, never an acknowledgement.
										return new WP_Error( 'woo_rxdb_sync_record_locked', $error->getMessage(), array( 'status' => 409 ) );
									}
								}
							);
						},
						'permission_callback' => array( $this, 'payments_permissions_check' ),
						'args'                => $definition[2] ?? array(),
					),
				)
			);
		}
	}

	/**
	 * Describe the proposed payment to the pre-capture filter.
	 * Only `record` includes the `recorded_offline` claim.
	 *
	 * @param string          $kind    Command kind.
	 * @param WP_REST_Request $request Request object.
	 * @param WC_Order        $order   Order read under the lock.
	 */
	private function veto_context( string $kind, WP_REST_Request $request, WC_Order $order ): array {
		$payment = null;
		$method  = null;
		$amount  = null;
		if ( 'record' === $kind || 'intent' === $kind ) {
			$params  = $request->get_json_params();
			$params  = is_array( $params ) ? $params : $request->get_body_params();
			$payment = $params['payment'] ?? null;
		} elseif ( 'capture' === $kind ) {
			$payment = Ledger::instance()->find( $order, strtolower( (string) $request['uuid'] ) );
		} elseif ( 'submit' === $kind ) {
			$method = (string) $request['method'];
		}
		if ( is_array( $payment ) ) {
			$amount = is_scalar( $payment['amount'] ?? null ) && is_numeric( $payment['amount'] ) ? Money::minor( $payment['amount'] ) : null;
			$method = is_string( $payment['method_id'] ?? null ) && '' !== $payment['method_id'] ? $payment['method_id'] : null;
		}
		$context = array(
			'amount'     => $amount,
			'method'     => $method,
			'cashier_id' => get_current_user_id(),
		);
		if ( 'record' === $kind ) {
			// The till's own claim, cast as the stored row casts it.
			$context['recorded_offline'] = is_array( $payment ) && (bool) ( $payment['recorded_offline'] ?? false );
		}
		return $context;
	}

	/**
	 * Check access to payment routes.
	 *
	 * @param WP_REST_Request $request Request object.
	 *
	 * @return bool|\WP_Error
	 */
	public function payments_permissions_check( $request ) {
		return current_user_can( 'publish_shop_orders' )
			? true
			: new WP_Error( 'rest_forbidden', __( 'Sorry, you cannot manage order payments.', 'woocommerce-pos' ), array( 'status' => rest_authorization_required_code() ) );
	}

	/**
	 * Record money already taken by a manual payment method.
	 *
	 * @param WP_REST_Request    $request Request object.
	 * @param Money_Command|null $command The command; its id is the row id.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function create_item( $request, ?Money_Command $command = null ) {
		$order = $this->get_order( (int) $request['id'] );
		if ( is_wp_error( $order ) ) {
			return $order;
		}
		$params  = $request->get_json_params();
		$params  = is_array( $params ) ? $params : $request->get_body_params();
		$payment = $params['payment'] ?? null;
		if ( ! is_array( $payment ) ) {
			return new WP_Error( 'rest_invalid_param', __( 'Payment must be an object.', 'woocommerce-pos' ), array( 'status' => 400 ) );
		}

		$context = array( 'cashier_id' => get_current_user_id() );
		if ( isset( $payment['store_id'] ) ) {
			$context['store_id'] = (int) $payment['store_id'];
		}
		$row = Ledger::instance()->record( $order, $payment, $context, $command );
		if ( is_wp_error( $row ) ) {
			return $row;
		}
		$refusal = Ledger::instance()->refusal_error( $row, $order );
		if ( $refusal ) {
			return $refusal;
		}
		return $this->payment_response( $row, $order );
	}

	/**
	 * Close a sale: no money moves; a covered order completes (ADR 0040 rule 1, D2).
	 *
	 * @param WP_REST_Request    $request Request object.
	 * @param Money_Command|null $command The command.
	 * @return \WP_REST_Response|WP_Error
	 */
	public function close_item( $request, ?Money_Command $command = null ) {
		$order = $this->get_order( (int) $request['id'] );
		if ( is_wp_error( $order ) ) {
			return $order;
		}
		$result = Ledger::instance()->close( $order, $command );
		return is_wp_error( $result ) ? $result : rest_ensure_response( $result );
	}

	/**
	 * Submit a gateway's declared fields.
	 *
	 * @param WP_REST_Request    $request Request object.
	 * @param Money_Command|null $command The command.
	 * @return \WP_REST_Response|WP_Error
	 */
	public function submit_item( $request, ?Money_Command $command = null ) {
		return $this->gateway_item( $request, 'submit', $command );
	}

	/**
	 * Cancel an awaiting-customer outcome.
	 *
	 * @param WP_REST_Request    $request Request object.
	 * @param Money_Command|null $command The command.
	 * @return \WP_REST_Response|WP_Error
	 */
	public function cancel_item( $request, ?Money_Command $command = null ) {
		return $this->gateway_item( $request, 'cancel', $command );
	}

	/**
	 * Dispatch a gateway operation inside the route lock.
	 *
	 * @param WP_REST_Request    $request   Request object.
	 * @param string             $operation Submit or cancel.
	 * @param Money_Command|null $command   The command.
	 * @return \WP_REST_Response|WP_Error
	 */
	private function gateway_item( WP_REST_Request $request, string $operation, ?Money_Command $command = null ) {
		$order = $this->get_order( (int) $request['id'] );
		if ( is_wp_error( $order ) ) {
			return $order;
		}
		$descriptor = Descriptor_Builder::instance()->get( (string) $request['method'] );
		if ( ! $descriptor ) {
			return new WP_Error( 'wcpos_payment_method_not_found', __( 'Payment method not found.', 'woocommerce-pos' ), array( 'status' => 404 ) );
		}
		$params = $request->get_json_params();
		$params = is_array( $params ) ? $params : $request->get_body_params();
		if ( 'submit' === $operation ) {
			if ( ! is_array( $params['values'] ?? null ) || ! is_string( $params['attempt_id'] ?? null ) ) {
				return new WP_Error( 'rest_invalid_param', __( 'Values must be an object and attempt ID a UUID.', 'woocommerce-pos' ), array( 'status' => 400 ) );
			}
			$result = Gateway_Submission::submit( $order, $descriptor, $params['attempt_id'], $params['values'], $command );
		} else {
			if ( ! is_string( $params['attempt_id'] ?? null ) ) {
				return new WP_Error( 'rest_invalid_param', __( 'Attempt ID must name the sent attempt to cancel.', 'woocommerce-pos' ), array( 'status' => 400 ) );
			}
			$result = Gateway_Submission::cancel( $order, $descriptor, $params['attempt_id'], sanitize_text_field( $params['reason'] ?? '' ), $command );
		}
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		if ( isset( $result['payment'] ) ) {
			$result['payment'] = Ledger::to_wire( $result['payment'] );
		}
		return rest_ensure_response( $result );
	}

	/**
	 * Return current status for one payment row.
	 *
	 * @param WP_REST_Request $request Request object.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_status( $request ) {
		$order = $this->get_order( (int) $request['id'] );
		if ( is_wp_error( $order ) ) {
			return $order;
		}
		$row = Ledger::instance()->status( $order, strtolower( (string) $request['uuid'] ) );
		if ( is_wp_error( $row ) ) {
			return $row;
		}
		$prompt = $row['prompt'] ?? null;
		unset( $row['prompt'] );
		$response = $this->payment_response( $row, $order );
		$response->set_data( array_merge( $response->get_data(), array( 'prompt' => $prompt ) ) );
		return $response;
	}

	/**
	 * Void one pending or authorized payment row.
	 *
	 * @param WP_REST_Request    $request Request object.
	 * @param Money_Command|null $command The command.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function void_item( $request, ?Money_Command $command = null ) {
		$order = $this->get_order( (int) $request['id'] );
		if ( is_wp_error( $order ) ) {
			return $order;
		}
		$params = $request->get_json_params();
		$params = is_array( $params ) ? $params : $request->get_body_params();
		$reason = sanitize_text_field( (string) ( $params['reason'] ?? '' ) );
		$row    = Ledger::instance()->void( $order, strtolower( (string) $request['uuid'] ), $reason, $command );
		if ( is_wp_error( $row ) ) {
			return $row;
		}
		return $this->payment_response( $row, $order );
	}

	/**
	 * Correct a captured manual payment's tender: answers R+, the money on the target method (#3647).
	 *
	 * @param WP_REST_Request    $request Request object.
	 * @param Money_Command|null $command The command; its entry rides the corrected row.
	 * @return \WP_REST_Response|WP_Error
	 */
	public function correct_item( $request, ?Money_Command $command = null ) {
		$order = $this->get_order( (int) $request['id'] );
		if ( is_wp_error( $order ) ) {
			return $order;
		}
		$row = Ledger::instance()->correct( $order, strtolower( (string) $request['uuid'] ), (string) $request['method_id'], $command, (string) $request['reference'] );
		if ( is_wp_error( $row ) ) {
			return $row;
		}
		return $this->payment_response( $row, $order );
	}

	/**
	 * Create a payment intent and return its transient handoff.
	 *
	 * @param WP_REST_Request    $request Request object.
	 * @param Money_Command|null $command The command.
	 * @return \WP_REST_Response|WP_Error
	 */
	public function intent_item( $request, ?Money_Command $command = null ) {
		return $this->provider_item( $request, 'intent', $command );
	}

	/**
	 * Capture a payment through its handler.
	 *
	 * @param WP_REST_Request    $request Request object.
	 * @param Money_Command|null $command The command.
	 * @return \WP_REST_Response|WP_Error
	 */
	public function capture_item( $request, ?Money_Command $command = null ) {
		return $this->provider_item( $request, 'capture', $command );
	}

	/**
	 * Allocate a refund through its handler, once the current user may refund (roadmap#626).
	 *
	 * This runs inside Command_Log::run(), after its conflict, replay and stale checks, and a
	 * refusal stores no entry. So a replay of a refund already made answers its stored result
	 * even after the capability is removed: that is the command contract, not a bypass.
	 *
	 * @param WP_REST_Request    $request Request object.
	 * @param Money_Command|null $command The command.
	 * @return \WP_REST_Response|WP_Error
	 */
	public function refund_item( $request, ?Money_Command $command = null ) {
		$order = $this->get_order( (int) $request['id'] );
		if ( ! is_wp_error( $order ) ) {
			$refusal = Sale_Action_Guard::refund_refusal( $order );
			if ( $refusal ) {
				return $refusal;
			}
		}
		return $this->provider_item( $request, 'refund', $command );
	}

	/**
	 * Dispatch the new provider operations, inside the route's order lock.
	 *
	 * @param WP_REST_Request    $request   Request object.
	 * @param string             $operation Ledger operation.
	 * @param Money_Command|null $command   The command.
	 * @return \WP_REST_Response|WP_Error
	 */
	private function provider_item( WP_REST_Request $request, string $operation, ?Money_Command $command = null ) {
		$order = $this->get_order( (int) $request['id'] );
		if ( is_wp_error( $order ) ) {
			return $order;
		}
		$params = $request->get_json_params();
		$params = is_array( $params ) ? $params : $request->get_body_params();
		$context = $params['context'] ?? array();
		// Money is a decimal string on the wire, but a client that sends the JSON number
		// is not wrong enough to refuse — the ledger validates the value either way.
		if ( ! is_array( $context ) || ( 'intent' === $operation && ! is_array( $params['payment'] ?? null ) ) || ( 'refund' === $operation && ( ! is_scalar( $params['amount'] ?? null ) || ! is_numeric( $params['amount'] ) || ! isset( $params['refund_id'] ) || ! is_numeric( $params['refund_id'] ) || (int) $params['refund_id'] != $params['refund_id'] ) ) ) {
			return new WP_Error( 'rest_invalid_param', __( 'Invalid payment operation parameters.', 'woocommerce-pos' ), array( 'status' => 400 ) );
		}
		$context['cashier_id'] = get_current_user_id();
		$id = strtolower( (string) $request['uuid'] );
		$ledger = Ledger::instance();
		if ( 'intent' === $operation ) {
			$result = $ledger->intent( $order, $id, $params['payment'], $context, $command );
		} elseif ( 'capture' === $operation ) {
			$result = $ledger->capture( $order, $id, $context, $command );
		} else {
			$result = $ledger->refund( $order, $id, (int) $params['refund_id'], (string) $params['amount'], $command );
		}
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		if ( 'refund' === $operation ) {
			return rest_ensure_response( array( 'payment' => Ledger::to_wire( $result ) ) );
		}
		$response = $this->payment_response( 'intent' === $operation ? $result['payment'] : $result, $order );
		if ( 'intent' === $operation ) {
			$response->set_data( array_merge( $response->get_data(), array( 'handoff' => empty( $result['handoff'] ) ? new \stdClass() : $result['handoff'] ) ) );
		}
		return $response;
	}

	/**
	 * Finish a route answer: keep the command maps out of the wire (`Ledger::to_answer()`), recover a parked sale record,
	 * and give every 2xx command answer the revision after it, read once recovery has run (§5.3).
	 * The status poll's answer carries it too, so a void or capture after a poll that settled the
	 * row goes out under the current revision instead of meeting a stale 409 and re-sending.
	 *
	 * @param mixed       $result   Handler, refusal or replay answer.
	 * @param string|null $kind     Command kind; null for the status poll, whose failed read answers no revision.
	 * @param int         $order_id Order id.
	 * @return \WP_REST_Response|WP_Error
	 */
	private function answer( $result, ?string $kind, int $order_id ) {
		if ( is_wp_error( $result ) ) {
			$data = $result->get_error_data();
			if ( is_array( $data ) && is_array( $data['payment'] ?? null ) ) {
				$data['payment'] = Ledger::to_answer( $data['payment'] );
				$result->add_data( $data );
			}
			return $result;
		}
		$response = rest_ensure_response( $result );
		$order    = wc_get_order( $order_id );
		if ( $order instanceof WC_Order ) {
			// A sale record whose insert failed is written by the next money command (§4.7).
			Fiscal_Record_Writers::instance()->recover( $order );
		}
		$data = $response->get_data();
		if ( is_array( $data ) ) {
			if ( is_array( $data['payment'] ?? null ) ) {
				$data['payment'] = Ledger::to_answer( $data['payment'] );
			}
			$state = $response->get_status() < 300 && $order ? Order_Serializer::current_state( $order_id ) : null;
			if ( is_wp_error( $state ) && null !== $kind ) {
				return $state; // The command's effect stands and its entry is kept: the retry replays it.
			}
			if ( is_array( $state ) ) {
				$data['revision'] = $state['revision'];
			}
			$response->set_data( $data );
		}
		return $response;
	}

	/**
	 * Build the standard payment and order response.
	 *
	 * @param array    $row   Payment row.
	 * @param WC_Order $order Order object.
	 */
	private function payment_response( array $row, WC_Order $order ): \WP_REST_Response {
		return rest_ensure_response(
			array(
				'payment' => Ledger::to_wire( $row ),
				'order'   => Ledger::instance()->summary( $order ),
			)
		);
	}

	/**
	 * Get an order or the standard missing-order error.
	 *
	 * @param int $order_id Order ID.
	 *
	 * @return WC_Order|\WP_Error
	 */
	private function get_order( int $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof WC_Order ) {
			return new WP_Error( 'wcpos_order_not_found', __( 'Order not found.', 'woocommerce-pos' ), array( 'status' => 404 ) );
		}
		// Payments on an order need the right to edit that order.
		if ( true !== Permission_Rules::verdict( 'orders', 'edit', $order_id, 0, 'v2' ) ) {
			return new WP_Error( 'wcpos_rest_cannot_edit_order', __( 'Sorry, you are not allowed to edit this order.', 'woocommerce-pos' ), array( 'status' => rest_authorization_required_code() ) );
		}
		return $order;
	}
}
