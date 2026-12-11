<?php
/**
 * Pins the PHP payments constants to the shared payments vocabulary.
 *
 * @package WCPOS\WooCommercePOS\Tests\Payments
 */

namespace WCPOS\WooCommercePOS\Tests\Payments;

use WCPOS\WooCommercePOS\API\V2\Writers\Pushable_Document;
use WCPOS\WooCommercePOS\Payments\Contract\Capture_Mode_Registry;
use WCPOS\WooCommercePOS\Payments\Contract\Ledger;
use WCPOS\WooCommercePOS\Payments\Contract\Payment_Veto;
use WCPOS\WooCommercePOS\Payments\Gateway_Contract;
use WCPOS\WooCommercePOS\Services\Pos_Order_Audit;
use WP_UnitTestCase;

/**
 * `vocabulary/payments-vocabulary.json` is the one list of payment and order-status
 * words the server and the app share; the app keeps a byte-exact copy and pins its
 * TypeScript to it. These tests pin the PHP side, so a constant cannot move alone.
 *
 * @internal
 *
 * @coversNothing
 */
class Test_Payments_Vocabulary extends WP_UnitTestCase {
	/**
	 * Read the vocabulary file.
	 *
	 * @return array<string, array<string, string[]>>
	 */
	private static function vocabulary(): array {
		return json_decode( (string) file_get_contents( __DIR__ . '/vocabulary/payments-vocabulary.json' ), true, 512, JSON_THROW_ON_ERROR );
	}

	/**
	 * Each PHP constant and the vocabulary entry it is pinned to.
	 *
	 * @return array<string, array{string[], string, string}>
	 */
	public function constants(): array {
		return array(
			'Ledger::STATUSES'                       => array( Ledger::STATUSES, 'payment', 'statuses' ),
			'Ledger::LIVE_STATUSES'                  => array( Ledger::LIVE_STATUSES, 'payment', 'live_statuses' ),
			'Ledger::COUNTING_STATUSES'              => array( Ledger::COUNTING_STATUSES, 'payment', 'counting_statuses' ),
			'Ledger::KINDS'                          => array( Ledger::KINDS, 'payment', 'kinds' ),
			'Ledger::SOURCES'                        => array( Ledger::SOURCES, 'payment', 'sources' ),
			'Ledger::IN_PROGRESS_STATUSES'           => array( Ledger::IN_PROGRESS_STATUSES, 'order', 'in_progress' ),
			'Pushable_Document::STATUSES'            => array( Pushable_Document::STATUSES, 'order', 'pushable' ),
			'Gateway_Contract::NEVER_SETTLED'        => array( Gateway_Contract::NEVER_SETTLED_STATUSES, 'order', 'never_settled' ),
			'Pos_Order_Audit::SERVER_MONEY_FIELDS'   => array( Pos_Order_Audit::SERVER_MONEY_FIELDS, 'server_owned_order', 'fields' ),
			'Pos_Order_Audit::SERVER_MONEY_META_KEYS' => array( Pos_Order_Audit::SERVER_MONEY_META_KEYS, 'server_owned_order', 'meta_keys' ),
		);
	}

	/**
	 * Each constant equals its vocabulary entry, in order.
	 *
	 * @dataProvider constants
	 *
	 * @param string[] $constant The PHP constant.
	 * @param string   $group    Vocabulary group.
	 * @param string   $entry    Vocabulary entry.
	 */
	public function test_payments_vocabulary_constant_equals_its_entry( array $constant, string $group, string $entry ): void {
		// Arrange.
		$vocabulary = self::vocabulary();

		// Assert.
		$this->assertSame( $vocabulary[ $group ][ $entry ], $constant );
	}

	/**
	 * A store veto may never carry a code the till re-sends.
	 */
	public function test_payments_vocabulary_reserved_codes_contain_resendable_codes(): void {
		// Arrange.
		$resendable = self::vocabulary()['money_commands']['resendable_codes'];

		// Assert.
		foreach ( $resendable as $code ) {
			$this->assertContains( $code, Payment_Veto::RESERVED_CODES );
		}
	}

	/**
	 * Core registers every core capture mode; Pro and extensions may add more.
	 */
	public function test_payments_vocabulary_core_capture_modes_are_registered(): void {
		// Arrange.
		$core = self::vocabulary()['payment']['core_capture_modes'];

		// Act.
		$modes = Capture_Mode_Registry::instance()->modes();

		// Assert.
		foreach ( $core as $mode ) {
			$this->assertContains( $mode, $modes );
		}
	}

	/**
	 * A stored never-settled status, with or without the wc- prefix, gives no settled status.
	 */
	public function test_payments_vocabulary_never_settled_status_is_never_a_settled_order_status(): void {
		// Arrange: lift the free plugin's cash/card-only restriction, as Pro does.
		remove_all_filters( 'option_woocommerce_pos_settings_payment_gateways' );
		$contract = new Gateway_Contract();

		foreach ( self::vocabulary()['order']['never_settled'] as $status ) {
			foreach ( array( $status, 'wc-' . $status ) as $stored ) {
				update_option(
					'woocommerce_pos_settings_payment_gateways',
					array(
						'default_gateway' => 'pos_cash',
						'gateways'        => array(
							'bacs' => array(
								'order'        => 0,
								'enabled'      => true,
								'order_status' => $stored,
							),
						),
					)
				);

				// Act.
				$settled = $contract->get_settled_order_status( 'bacs' );

				// Assert.
				$this->assertSame( '', $settled, $stored );
			}
		}
	}
}
