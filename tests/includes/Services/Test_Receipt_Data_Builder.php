<?php
/**
 * Tests for receipt data builder.
 *
 * @package WCPOS\WooCommercePOS\Tests\Services
 */

namespace WCPOS\WooCommercePOS\Tests\Services;

use Automattic\WooCommerce\RestApi\UnitTests\Helpers\OrderHelper;
use Automattic\WooCommerce\RestApi\UnitTests\Helpers\ProductHelper;
use WCPOS\WooCommercePOS\Payments\Contract\Completion_Stamp;
use WCPOS\WooCommercePOS\Payments\Contract\Ledger;
use WCPOS\WooCommercePOS\Services\Receipt_Data_Builder;
use WCPOS\WooCommercePOS\Services\Closure_Store;
use WCPOS\WooCommercePOS\Services\Fiscal_Record_Store;
use WCPOS\WooCommercePOS\Services\Fiscal_Record_Writers;
use WCPOS\WooCommercePOS\Services\Register_Store;
use WCPOS\WooCommercePOS\Services\Receipt_Date_Formatter;
use WCPOS\WooCommercePOS\Services\Receipt_Data_Schema;
use WCPOS\WooCommercePOS\Services\Receipt_Money_Formatter;
use WCPOS\WooCommercePOS\Tests\Helpers\POSLineItemHelper;
use WCPOS\WooCommercePOS\Tests\Helpers\TaxHelper;
use WC_REST_Unit_Test_Case;
use WCPOS\WooCommercePOS\Tests\Helpers\Ledger_Seed;

/**
 * Test_Receipt_Data_Builder class.
 *
 * @internal
 *
 * @coversNothing
 */
class Test_Receipt_Data_Builder extends WC_REST_Unit_Test_Case {
	use Closure_Test_Fixture {
		tearDown as private tear_down_closure_fixtures;
	}

	/** A hand-over is the live interim document, attributed to the requesting cashier. */
	public function test_handover_document_uses_current_cashier_and_interim_flags(): void {
		$session = $this->closure_session();
		$user = self::factory()->user->create_and_get(
			array(
				'role' => 'administrator',
				'display_name' => 'Alex',
			)
		);
		$user->add_cap( 'access_woocommerce_pos' );
		$user->add_cap( 'view_woocommerce_pos_reports' );
		$user->add_cap( 'view_woocommerce_pos_expected_cash' );
		wp_set_current_user( $user->ID );

		$data = ( new Fiscal_Record_Store() )->resolve_document( 0, 'handover:' . $session['id'] );

		$this->assertIsArray( $data );
		$this->assertTrue( $data['fiscal']['is_handover'] );
		$this->assertTrue( $data['fiscal']['is_x_report'] );
		$this->assertTrue( $data['fiscal']['is_closure_document'] );
		$this->assertSame( 'handover', $data['fiscal']['document_type'] );
		$this->assertSame( 'Alex', $data['closure']['breakdowns']['labels']['cashier_name'] );
	}

	/** Stored labels survive reprints; older closures and live reports use the current user. */
	public function test_closure_cashier_label_preserves_stored_value_and_defaults_to_current_user(): void {
		$user = self::factory()->user->create( array( 'display_name' => 'Alex' ) );
		wp_set_current_user( $user );
		$session = $this->closure_session();
		$row = ( new Closure_Store() )->create( $this->closure_fields( $session ) );
		foreach ( array( false, true ) as $xreport ) {
			$data = $this->builder->build_closure_document( $xreport ? $session : $row, $xreport );
			$this->assertFalse( $data['fiscal']['is_handover'] );
			$this->assertSame( 'Alex', $data['closure']['breakdowns']['labels']['cashier_name'] );
		}
		foreach ( array( 'Original cashier', '' ) as $name ) {
			$row['breakdowns']['labels']['cashier_name'] = $name;
			$data = $this->builder->build_closure_document( $row );
			$this->assertFalse( $data['fiscal']['is_handover'] );
			$this->assertSame( $name, $data['closure']['breakdowns']['labels']['cashier_name'] );
		}
	}

	/** An unsigned preview does not invent a printed-by name. */
	public function test_closure_cashier_label_without_logged_in_user_is_empty(): void {
		wp_set_current_user( 0 );
		$data = $this->builder->build_closure_document( $this->closure_fields( $this->closure_session() ) );
		$this->assertSame( '', $data['closure']['breakdowns']['labels']['cashier_name'] );
	}

	/** Older snapshots omit the new content, even with malformed optional arrays. */
	public function test_closure_legacy_breakdowns_have_false_optional_flags(): void {
		foreach ( array(
			array(),
			array(
				'denominations' => 'old',
				'discounts' => null,
			),
		) as $breakdowns ) {
			$row = $this->builder->build_closure_document(
				array(
					'number' => 1,
					'breakdowns' => $breakdowns,
				)
			)['closure'];
			$this->assertFalse( $row['has_discounts'] );
			$this->assertFalse( $row['has_variance_note'] );
			$this->assertFalse( $row['has_denominations'] );
		}
	}

	/** Stored strings are formatted directly, and counts become integers. */
	public function test_closure_new_breakdowns_format_money_and_cast_counts(): void {
		$input = array(
			'number' => 1,
			'breakdowns' => array(
				'currency' => 'GBP',
				'discounts' => array(
					'count' => '3',
					'amount' => '12.5000',
				),
				'items_sold' => '47',
				'average_sale' => '20.8333',
				'drawer_openings' => '2',
				'variance_note' => 'Two £5 notes found under the drawer',
				'denominations' => array(
					array(
						'value' => '5.0000',
						'pieces' => 2,
						'amount' => '10.0000',
					),
				),
			),
		);
		$row = $this->builder->build_closure_document( $input )['closure'];
		$this->assertTrue( $row['has_discounts'] );
		$this->assertTrue( $row['has_variance_note'] );
		$this->assertTrue( $row['has_denominations'] );
		$this->assertSame( 3, $row['breakdowns']['discounts']['count'] );
		$this->assertSame( '47', $row['breakdowns']['items_sold'] );
		$this->assertSame( 2, $row['breakdowns']['drawer_openings'] );
		$this->assertSame( '£12.50', $row['breakdowns']['discounts']['amount_display'] );
		$this->assertSame( '£20.83', $row['breakdowns']['average_sale_display'] );
		$this->assertSame( '£5.00', $row['breakdowns']['denominations'][0]['value_display'] );
		$this->assertSame( '£10.00', $row['breakdowns']['denominations'][0]['amount_display'] );
		$this->assertSame( $input['breakdowns']['variance_note'], $row['breakdowns']['variance_note'] );
		foreach ( array(
			array(
				'count' => 0,
				'amount' => '0.0000',
			),
			array(
				'count' => 0,
				'amount' => '0.0001',
			),
			array(
				'count' => 1,
				'amount' => '0.0000',
			),
		) as $discounts ) {
			$input['breakdowns']['discounts'] = $discounts;
			$this->assertSame( 0 !== $discounts['count'] || '0.0000' !== $discounts['amount'], $this->builder->build_closure_document( $input )['closure']['has_discounts'] );
		}
	}

	/**
	 * Stored quantities remain decimals independently of the money precision.
	 *
	 * @param mixed  $quantity Stored quantity.
	 * @param string $expected Trimmed quantity.
	 * @testWith [47, "47"]
	 *           [47.5, "47.5"]
	 *           ["47.5000", "47.5"]
	 *           ["0.5000", "0.5"]
	 *           ["0.0000", "0"]
	 *           ["20", "20"]
	 */
	public function test_closure_items_sold_normalizes_decimal_strings_and_numbers( $quantity, string $expected ): void {
		$row = $this->builder->build_closure_document(
			array(
				'number' => 1,
				'breakdowns' => array( 'items_sold' => $quantity ),
			)
		)['closure'];
		$this->assertSame( $expected, $row['breakdowns']['items_sold'] );
	}

	/**
	 * Rate labels use rate precision, not the currency's decimal places.
	 *
	 * @param string $rate Stored rate.
	 * @param int    $decimals Currency precision.
	 * @param string $expected Expected label.
	 * @testWith ["9.9750", 2, "VAT 9.975%"]
	 *           ["7.5000", 0, "VAT 7.5%"]
	 */
	public function test_closure_tax_rate_label_preserves_rate_precision( string $rate, int $decimals, string $expected ): void {
		$original = get_option( 'woocommerce_price_num_decimals' );
		update_option( 'woocommerce_price_num_decimals', $decimals );
		$id = TaxHelper::create_tax_rate(
			array(
				'name' => 'VAT',
				'rate' => $rate,
			)
		);
		try {
			$row = $this->builder->build_closure_document(
				array(
					'number' => 1,
					'breakdowns' => array(
						'tax_rates' => array(
							$id => array(
								'net' => '10',
								'tax' => '0',
								'gross' => '10',
							),
						),
					),
				)
			)['closure'];
			$this->assertSame( $expected, $row['breakdowns']['tax_rates'][0]['name'] );
		} finally {
			update_option( 'woocommerce_price_num_decimals', $original );
			\WC_Tax::_delete_tax_rate( $id );
		}
	}

	/** Names missing from the app's keyed maps resolve before building the tender table. */
	public function test_closure_unnamed_tenders_and_tax_rates_resolve_store_labels(): void {
		$id = TaxHelper::create_tax_rate(
			array(
				'name' => 'VAT',
				'rate' => '20.0000',
			)
		);
		try {
			$row = $this->builder->build_closure_document(
				array(
					'number' => 1,
					'expected' => array(
						'cod' => '12',
						'cash' => '1',
					),
					'breakdowns' => array(
						'payment_methods' => array(
							'cod' => array(
								'sales' => '12',
								'refunds' => '0',
							),
							'cash' => array(
								'name' => '',
								'sales' => '1',
							),
							'unknown' => array( 'sales' => '0' ),
						),
						'tax_rates' => array(
							$id => array(
								'net' => '10',
								'tax' => '2',
								'gross' => '12',
							),
						),
					),
				)
			)['closure'];
			$title = WC()->payment_gateways()->payment_gateways()['cod']->get_title();
			$this->assertSame( $title, $row['breakdowns']['payment_methods'][0]['name'] );
			$this->assertSame( 'cod', $row['breakdowns']['payment_methods'][0]['method'] );
			$this->assertSame( $title, $row['tenders'][0]['label'] );
			$this->assertSame( 'Cash', $row['tenders'][1]['label'] );
			$this->assertSame( 'Unknown', $row['breakdowns']['payment_methods'][2]['name'] );
			$this->assertSame( 'VAT 20%', $row['breakdowns']['tax_rates'][0]['name'] );
		} finally {
			\WC_Tax::_delete_tax_rate( $id );
		}
	}

	/** Live reports supply breakdowns and totals, but never the cashier's count-pane content. */
	public function test_xreport_supplies_breakdowns_without_count_pane_content(): void {
		$session = $this->closure_session();
		$this->closure_ledger( $session );
		$session['breakdowns'] = array(
			'variance_note' => 'Do not copy',
			'denominations' => array(
				array(
					'value' => '1',
					'pieces' => 1,
					'amount' => '1',
				),
			),
		);
		$row = $this->builder->build_closure_document( $session, true )['closure'];
		$this->assertCount( 2, $row['breakdowns']['payment_methods'] );
		$this->assertSame( array(), $row['breakdowns']['tax_rates'] );
		$this->assertSame( '80.0000', $row['period_sales_total'] );
		$this->assertSame( '0.0000', $row['period_refunds_total'] );
		$this->assertSame( '80.0000', $row['breakdowns']['average_sale'] );
		$this->assertNotEmpty( $row['breakdowns']['average_sale_display'] );
		$this->assertNotEmpty( $row['breakdowns']['discounts']['amount_display'] );
		$this->assertSame( '0', $row['breakdowns']['items_sold'] );
		$this->assertSame( 0, $row['breakdowns']['drawer_openings'] );
		$this->assertFalse( $row['has_variance_note'] );
		$this->assertFalse( $row['has_denominations'] );
		$this->assertArrayNotHasKey( 'variance_note', $row['breakdowns'] );
		$session['period_sales_total'] = '123.0000';
		$this->assertSame( '123.0000', $this->builder->build_closure_document( $session, true )['closure']['period_sales_total'] );
	}

	/** Every report cell collection exposes its first entry to logic-less templates. */
	public function test_report_document_marks_first_columns_and_cells(): void {
		$core = ( new \WCPOS\WooCommercePOS\Services\Receipt_Preview_Fixture_Loader() )->build( 'report', 'sales' );
		$core['report']['rows'] = $core['report']['groups'][0]['rows'];
		$scope = array(
			'mode' => 'range',
			'store_id' => 0,
			'timezone' => 'UTC',
			'register_id' => null,
			'register_name' => '',
			'from' => '2026-09-01',
			'to' => '2026-09-02',
			'business_day' => '2026-09-02',
		);
		$seen_key = null;
		$observe = static function ( $document, $key ) use ( &$seen_key ) {
			$seen_key = $key;
			return $document;
		};
		add_filter( 'wcpos_report_data', $observe, 10, 2 );
		try {
			$document = $this->builder->build_report_document( 'sales', 'Sales', $scope, $core );
		} finally {
			remove_filter( 'wcpos_report_data', $observe, 10 );
		}
		$this->assertSame( 'sales', $seen_key );
		$report = $document['report'];
		$collections = array( $report['columns'], $report['totals']['cells'], $report['groups'][0]['subtotal']['cells'] );
		foreach ( array_merge( $report['rows'], $report['groups'][0]['rows'] ) as $row ) {
			$collections[] = $row['cells'];
		}
		foreach ( $collections as $entries ) {
			foreach ( $entries as $index => $entry ) {
				$this->assertSame( 0 === $index, $entry['is_first'] );
			}
		}
		// A first cell that repeats the row heading is marked so a narrow template may omit it;
		// one that carries its own value (a time on a movements row) is not.
		$first_row = $report['groups'][0]['rows'][0];
		$this->assertTrue( $first_row['cells'][0]['is_label'] );
		$this->assertFalse( $first_row['cells'][1]['is_label'] );
		$this->assertTrue( $report['totals']['cells'][0]['is_label'] );
		$moved = $core;
		$moved['report']['groups'][0]['rows'][0]['label'] = 'Petty cash';
		$document_moved = $this->builder->build_report_document( 'sales', 'Sales', $scope, $moved );
		$this->assertFalse( $document_moved['report']['groups'][0]['rows'][0]['cells'][0]['is_label'] );
		$this->assertTrue( \WCPOS\WooCommercePOS\Services\Report_Document_Validator::validate( $document ) );
	}

	/** Provenance uses the sale zone, not UTC or the current store zone. */
	public function test_build_provenance_in_both_modes(): void {
		$order = OrderHelper::create_order();
		$id = $this->create_register( array( 'name' => 'Front till' ) )['id'];
		foreach ( array(
			'register' => $id,
			'app_version' => '1.8.7',
			'app_build' => '42',
			'sale_time' => '2024-01-15T10:30:00Z',
			'sale_tz' => 'Europe/Madrid',
			'sale_counter' => '0',
			'sale_received_gmt' => '2024-01-15T10:35:00Z',
		) as $key => $value ) {
			$order->update_meta_data( '_wcpos_' . $key, $value );
		}
		$order->save();
		$store = new class() {
			/** Store timezone for date assertions. */
			public function get_timezone(): string {
				return 'America/New_York';
			}
		};
		foreach ( array( 'live', 'fiscal' ) as $mode ) {
			$data = $this->builder->build( $order, $mode, $store );
			$this->assertSame(
				array(
					'id' => $id,
					'name' => 'Front till',
				),
				$data['register']
			);
			$this->assertSame(
				array(
					'name' => 'WCPOS',
					'plugin_version' => \WCPOS\WooCommercePOS\VERSION,
					'app_version' => '1.8.7',
					'app_build' => '42',
					'platform' => '',
				),
				$data['software']
			);
			$this->assertStringContainsString( '11:30', $data['fiscal']['sale_time']['time'] );
			$this->assertStringNotContainsString( '10:30', $data['fiscal']['sale_time']['time'] );
			$this->assertStringContainsString( '5:35', $data['fiscal']['received_at']['time'] );
			$this->assertSame( 'Europe/Madrid', $data['fiscal']['sale_tz'] );
			$this->assertSame( 0, $data['fiscal']['sale_counter'] );
			$this->assertSame( 'sale', $data['fiscal']['document_type'] );
			$this->assertTrue( $data['fiscal']['is_sale_document'] );
		}
		foreach ( array( '', 'Invalid/Zone' ) as $zone ) {
			$order->update_meta_data( '_wcpos_sale_tz', $zone );
			$data = $this->builder->build( $order, 'live', $store );
			$this->assertStringContainsString( '5:30', $data['fiscal']['sale_time']['time'] );
			$this->assertSame( $zone, $data['fiscal']['sale_tz'] );
		}
	}

	/** Missing provenance keeps empty identity; a register nobody holds prints its display name. */
	public function test_build_without_provenance_uses_defaults(): void {
		$order = OrderHelper::create_order();
		foreach ( array( '', wp_generate_uuid4() ) as $id ) {
			$order->update_meta_data( '_wcpos_register', $id );
			foreach ( array( 'live', 'fiscal' ) as $mode ) {
				$data = $this->builder->build( $order, $mode );
				$this->assertSame(
					array(
						'id' => '',
						'name' => '' === $id ? '' : 'Register',
					),
					$data['register']
				);
				$this->assertSame(
					array(
						'name' => 'WCPOS',
						'plugin_version' => \WCPOS\WooCommercePOS\VERSION,
						'app_version' => '',
						'app_build' => '',
						'platform' => '',
					),
					$data['software']
				);
				foreach ( array( 'sale_time', 'received_at', 'sale_counter', 'sequence' ) as $key ) {
					$this->assertNull( $data['fiscal'][ $key ] );
				}
				foreach ( array( 'sale_tz', 'corrects', 'immutable_id', 'receipt_number', 'qr_payload' ) as $key ) {
					$this->assertSame( '', $data['fiscal'][ $key ] );
				}
			}
		}
	}

	/** Live receipts without a recorded sale cannot invent fiscal identity. */
	public function test_build_live_without_sale_row_keeps_empty_identity(): void {
		$order = OrderHelper::create_order();
		$order->set_created_via( 'woocommerce-pos' );
		$order->save();
		$this->assertNull( ( new Fiscal_Record_Store() )->find_sale( $order->get_id() ) );

		$data = $this->builder->build( $order, 'live' );

		$this->assertSame( '', $data['fiscal']['immutable_id'] );
		$this->assertSame( '', $data['fiscal']['receipt_number'] );
		$this->assertSame( '', $data['fiscal']['hash'] );
		$this->assertNull( $data['fiscal']['sequence'] );
	}

	/** Only the identity allowlist freezes; order and provenance remain live. */
	public function test_live_build_preserves_snapshot_identity_after_edits(): void {
		$order = OrderHelper::create_order();
		$registers = new Register_Store();
		$id = $this->create_register( array( 'name' => 'Original till' ) )['id'];
		global $wpdb;
		$order->update_meta_data( '_wcpos_register', $id );
		$order->update_meta_data( '_wcpos_app_version', '1.8.7' );
		$order->save();
		$order->set_created_via( 'woocommerce-pos' );
		$order->save();
		$enrich = static function ( array $snapshot ) {
			foreach ( array( 'hash', 'qr_payload', 'tax_agency_code', 'signed_at', 'signature_excerpt', 'document_label' ) as $key ) {
				$snapshot['fiscal'][ $key ] = 'Frozen-' . $key;
			}
			$snapshot['fiscal']['extra_fields'] = array(
				array(
					'label' => 'Code',
					'value' => 'Frozen',
				),
			);
			return $snapshot;
		};
		add_filter( 'wcpos_fiscal_snapshot_enrich', $enrich );
		try {
			Completion_Fixture::sale( $order );
		} finally {
			remove_filter( 'wcpos_fiscal_snapshot_enrich', $enrich );
		}
		$store = new Fiscal_Record_Store();
		$sale = $store->find_sale( $order->get_id() );
		$snapshot = $sale['payload'];
		$order = wc_get_order( $order->get_id() );
		$order->set_customer_note( 'Edited note' );
		$order->update_meta_data( '_wcpos_app_version', 'changed' );
		$order->update_meta_data( '_wcpos_sale_counter', '7' );
		$order->save();
		$registers->update( $id, array( 'name' => 'Renamed till' ) );
		$data = $this->builder->build( $order, 'live' );
		foreach ( array( 'immutable_id', 'receipt_number', 'sequence', 'hash', 'qr_payload', 'tax_agency_code', 'signed_at', 'signature_excerpt', 'document_label', 'extra_fields' ) as $key ) {
			$this->assertSame( $snapshot['fiscal'][ $key ], $data['fiscal'][ $key ] );
		}
		$this->assertSame( $snapshot['register'], $data['register'] );
		$this->assertSame( $snapshot['software'], $data['software'] );
		$this->assertSame( 'Edited note', $data['order']['customer_note'] );
		$this->assertSame( 7, $data['fiscal']['sale_counter'] );
		// An extension recomputing identity live through the receipt-data filter
		// must not beat the frozen snapshot; its non-identity edits still land.
		$rebuild = static function ( array $data ) {
			$data['fiscal']['qr_payload']  = 'Recomputed-live';
			$data['fiscal']['extra_fields'] = array();
			$data['order']['customer_note'] = 'Filtered note';
			return $data;
		};
		add_filter( 'wcpos_receipt_data', $rebuild );
		try {
			$data = $this->builder->build( $order, 'live' );
		} finally {
			remove_filter( 'wcpos_receipt_data', $rebuild );
		}
		$this->assertSame( 'Frozen-qr_payload', $data['fiscal']['qr_payload'] );
		$this->assertSame( $snapshot['fiscal']['extra_fields'], $data['fiscal']['extra_fields'] );
		$this->assertSame( 'Filtered note', $data['order']['customer_note'] );
		$fiscal = $this->builder->build( $order, 'fiscal' );
		$this->assertSame( '', $fiscal['fiscal']['immutable_id'] );
		$this->assertSame( 'Renamed till', $fiscal['register']['name'] );
		$this->assertSame( 'changed', $fiscal['software']['app_version'] );
		unset( $snapshot['register'], $snapshot['software'], $snapshot['fiscal']['qr_payload'] );
		$wpdb->update( $store->table_name(), array( 'payload' => wp_json_encode( $snapshot ) ), array( 'id' => $sale['id'] ) );
		$data = $this->builder->build( $order, 'live' );
		$this->assertSame( $fiscal['register'], $data['register'] );
		$this->assertSame( $fiscal['software'], $data['software'] );
		$this->assertSame( '', $data['fiscal']['qr_payload'] );
	}

	/**
	 * Customer greetings use the billing first name, not the full name.
	 */
	public function test_build_customer_with_billing_first_name_returns_first_name(): void {
		// Arrange.
		$order = OrderHelper::create_order();
		$order->set_billing_first_name( 'Ada' );
		$order->set_billing_last_name( 'Lovelace' );
		$order->save();

		// Act.
		$payload = $this->builder->build( $order, 'live' );

		// Assert.
		$this->assertSame( 'Ada', $payload['customer']['first_name'] );
	}

	/**
	 * Missing billing first names remain empty for logicless greeting guards.
	 */
	public function test_build_customer_without_billing_first_name_returns_empty_string(): void {
		// Arrange.
		$order = OrderHelper::create_order();
		$order->set_billing_first_name( '' );
		$order->save();

		// Act.
		$payload = $this->builder->build( $order, 'live' );

		// Assert.
		$this->assertSame( '', $payload['customer']['first_name'] );
	}

	/** Split ledger rows become ordered receipt payment entries and totals. */
	public function test_build_payments_reads_split_ledger_rows(): void {
		// Arrange.
		$order = OrderHelper::create_order();
		$order->set_created_via( 'woocommerce-pos' );
		$order->set_status( 'pos-open' );
		$order->set_total( '92.95' );
		$order->save();
		Ledger::instance()->record(
			$order,
			array(
				'id'        => wp_generate_uuid4(),
				'method_id' => 'pos_cash',
				'amount'    => '30.00',
				'currency'  => 'USD',
				'tendered'  => '35.00',
			)
		);
		Ledger::instance()->record(
			$order,
			array(
				'id'        => wp_generate_uuid4(),
				'method_id' => 'pos_card',
				'amount'    => '62.95',
				'currency'  => 'USD',
			)
		);

		// Act.
		$payload = $this->builder->build( $order, 'live' );

		// Assert.
		$this->assertCount( 2, $payload['payments'] );
		$this->assertSame( 'pos_cash', $payload['payments'][0]['method_id'] );
		$this->assertSame( 30.0, $payload['payments'][0]['amount'] );
		$this->assertSame( 35.0, $payload['payments'][0]['tendered'] );
		$this->assertSame( 5.0, $payload['payments'][0]['change'] );
		$this->assertSame( 'pos_card', $payload['payments'][1]['method_id'] );
		$this->assertSame( 62.95, $payload['payments'][1]['amount'] );
		$this->assertSame( 92.95, $payload['totals']['paid_total'] );
		$this->assertSame( 5.0, $payload['totals']['change_total'] );
	}

	/** Orders without counting ledger rows keep the legacy single payment. */
	public function test_build_payments_falls_back_to_order_fields_without_ledger(): void {
		// Arrange.
		$order = OrderHelper::create_order();
		$order->set_payment_method( 'pos_cash' );
		$order->set_payment_method_title( 'Cash' );
		$order->set_transaction_id( 'txn_123' );
		$order->update_meta_data( '_pos_cash_amount_tendered', '100.00' );
		$order->update_meta_data( '_pos_cash_change', '7.05' );
		$order->save();

		// Act.
		$payload = $this->builder->build( $order, 'live' );

		// Assert.
		$this->assertCount( 1, $payload['payments'] );
		$this->assertSame( 'pos_cash', $payload['payments'][0]['method_id'] );
		$this->assertSame( 'Cash', $payload['payments'][0]['method_title'] );
		$this->assertSame( (float) $order->get_total(), $payload['payments'][0]['amount'] );
		$this->assertSame( 100.0, $payload['payments'][0]['tendered'] );
		$this->assertSame( 7.05, $payload['payments'][0]['change'] );
		$this->assertSame( 'txn_123', $payload['payments'][0]['transaction_id'] );
	}

	/** A ledger with no counting rows suppresses legacy payment projections. */
	public function test_build_payments_does_not_fall_back_when_ledger_has_only_failed_rows(): void {
		// Arrange.
		$order = OrderHelper::create_order();
		$order->set_payment_method( 'pos_cash' );
		$order->set_payment_method_title( 'Cash' );
		$order->set_total( '92.95' );
		$order->save();
		Ledger_Seed::rows(
			$order,
			array(
				array(
					'id'        => wp_generate_uuid4(),
					'method_id' => 'pos_cash',
					'amount'    => '92.95',
					'status'    => 'failed',
				),
			)
		);

		// Act.
		$payload = $this->builder->build( $order, 'live' );

		// Assert.
		$this->assertSame( array(), $payload['payments'] );
		$this->assertSame( 0.0, $payload['totals']['paid_total'] );
	}

	/**
	 * Builder instance.
	 *
	 * @var Receipt_Data_Builder
	 */
	private $builder;

	/**
	 * Set up test fixtures.
	 */
	public function setUp(): void {
		parent::setUp();
		$this->builder = new Receipt_Data_Builder();
	}

	/**
	 * A sale record's document carries the till tuple of the completion it records, whole; a first
	 * completion's live receipt reads the order's till meta (ADR 0040 rule 1c).
	 */
	public function test_sale_record_reads_the_completion_tuple_and_live_reads_the_till_for_completion_one(): void {
		// Arrange.
		$order = OrderHelper::create_order();
		$order->update_meta_data( '_wcpos_sale_counter', '4' );
		$order->update_meta_data( '_wcpos_sale_tz', 'Europe/Madrid' );
		$order->update_meta_data(
			Completion_Stamp::META_KEY,
			wp_json_encode(
				array(
					array(
						'id'              => wp_generate_uuid4(),
						'n'               => 1,
						'at_gmt'          => '2026-10-22T09:00:00+00:00',
						'sale_time'       => null,
						'sale_tz'         => 'UTC',
						'register'        => null,
						'session'         => null,
						'counter'         => null,
						'total'           => $order->get_total(),
						'payment_ids'     => array(),
						'reopened_at_gmt' => null,
					),
				)
			)
		);
		$order->save();
		$order = wc_get_order( $order->get_id() );

		// Act.
		Fiscal_Record_Writers::instance()->record_sale( $order );
		$fiscal = ( new Fiscal_Record_Store() )->find_sale( $order->get_id() )['payload'];
		$live   = $this->builder->build( $order, 'live' );

		// Assert.
		$this->assertNull( $fiscal['fiscal']['sale_counter'] );
		$this->assertSame( 'UTC', $fiscal['fiscal']['sale_tz'] );
		$this->assertSame( 4, $live['fiscal']['sale_counter'] );
		$this->assertSame( 'Europe/Madrid', $live['fiscal']['sale_tz'] );
	}

	/**
	 * Remove the closure fixtures.
	 */
	public function tearDown(): void {
		$this->tear_down_closure_fixtures();
	}

	/**
	 * Create an order with a taxable product for tax-setting assertions.
	 *
	 * @param string $tax_display_mode Tax display mode option.
	 * @param string $prices_include_tax Whether catalog prices include tax.
	 *
	 * @return \WC_Order
	 */
	private function create_taxed_order( string $tax_display_mode = 'itemized', string $prices_include_tax = 'no' ) {
		update_option( 'woocommerce_calc_taxes', 'yes' );
		update_option( 'woocommerce_tax_based_on', 'base' );
		update_option( 'woocommerce_default_country', 'US:CA' );
		update_option( 'woocommerce_tax_total_display', $tax_display_mode );
		update_option( 'woocommerce_prices_include_tax', $prices_include_tax );

		TaxHelper::create_tax_rate(
			array(
				'country'  => 'US',
				'rate'     => '10.000',
				'name'     => 'US Tax',
				'priority' => 1,
				'compound' => false,
				'shipping' => true,
			)
		);

		$product = new \WC_Product_Simple();
		$product->set_name( 'Taxed Product' );
		$product->set_regular_price( '11.00' );
		$product->set_tax_status( 'taxable' );
		$product->save();

		$order = wc_create_order();
		$order->add_product( $product, 1 );
		$order->calculate_totals( true );
		$order->save();

		return $order;
	}


	/**
	 * Reset tax options for deterministic tax-summary fixtures.
	 *
	 * @param string $prices_include_tax Whether prices include tax.
	 */
	private function set_tax_fixture_options( string $prices_include_tax = 'no' ): void {
		update_option( 'woocommerce_calc_taxes', 'yes' );
		update_option( 'woocommerce_tax_based_on', 'base' );
		update_option( 'woocommerce_default_country', 'US:CA' );
		update_option( 'woocommerce_prices_include_tax', $prices_include_tax );
		update_option( 'woocommerce_tax_display_cart', 'excl' );
		update_option( 'woocommerce_tax_total_display', 'itemized' );
	}

	/**
	 * Create a taxable simple product with the supplied regular price.
	 *
	 * @param string $price Product price.
	 *
	 * @return \WC_Product_Simple
	 */
	private function create_taxable_product_with_price( string $price ): \WC_Product_Simple {
		$product = new \WC_Product_Simple();
		$product->set_name( 'Tax Fixture Product' );
		$product->set_regular_price( $price );
		$product->set_price( $price );
		$product->set_tax_status( 'taxable' );
		$product->save();

		return $product;
	}

	/**
	 * Create a deterministic POS order item with recorded selling/regular prices.
	 *
	 * @param string      $selling_price    Recorded pre-coupon selling price.
	 * @param string      $regular_price    Recorded regular price.
	 * @param float       $qty              Item quantity.
	 * @param string|null $final_total      Stored post-discount line total.
	 * @param string      $pos_data_override Raw POS metadata override.
	 *
	 * @return \WC_Order
	 */
	private function create_pos_price_order(
		string $selling_price,
		string $regular_price,
		float $qty = 1.0,
		?string $final_total = null,
		string $pos_data_override = ''
	): \WC_Order {
		$product = new \WC_Product_Simple();
		$product->set_name( 'Savings Test Product' );
		$product->set_regular_price( $regular_price );
		$product->set_tax_status( 'none' );
		$product->save();

		$item = new \WC_Order_Item_Product();
		$item->set_product( $product );
		$item->set_quantity( $qty );
		$item->set_subtotal( (float) $selling_price * $qty );
		$item->set_total( null === $final_total ? (float) $selling_price * $qty : (float) $final_total );
		$item->add_meta_data(
			'_woocommerce_pos_data',
			'' !== $pos_data_override
				? $pos_data_override
				: wp_json_encode(
					array(
						'price'         => $selling_price,
						'regular_price' => $regular_price,
						'tax_status'    => 'none',
					)
				)
		);

		$order = wc_create_order();
		$order->set_created_via( 'woocommerce-pos' );
		$order->update_meta_data( '_pos', '1' );
		$order->add_item( $item );
		$order->calculate_totals( false );
		$order->save();

		return $order;
	}

	/**
	 * Create a taxable POS order with prices entered inclusive of 10% tax.
	 *
	 * @param string     $selling_price Recorded tax-inclusive selling price.
	 * @param string     $regular_price Recorded tax-inclusive regular price.
	 * @param float      $subtotal_excl Stored tax-exclusive line subtotal.
	 * @param float      $subtotal_tax  Stored line subtotal tax.
	 * @param float|null $total_excl    Stored tax-exclusive line total, defaults to the subtotal.
	 * @param float|null $total_tax     Stored line total tax, defaults to the subtotal tax.
	 *
	 * @return \WC_Order
	 */
	private function create_tax_inclusive_pos_price_order(
		string $selling_price,
		string $regular_price,
		float $subtotal_excl,
		float $subtotal_tax,
		?float $total_excl = null,
		?float $total_tax = null
	): \WC_Order {
		$product = new \WC_Product_Simple();
		$product->set_name( 'Taxed Savings Test Product' );
		$product->set_regular_price( $regular_price );
		$product->set_tax_status( 'taxable' );
		$product->save();

		$item = new \WC_Order_Item_Product();
		$item->set_product( $product );
		$item->set_quantity( 1 );
		$item->set_subtotal( $subtotal_excl );
		$item->set_subtotal_tax( $subtotal_tax );
		$item->set_total( $total_excl ?? $subtotal_excl );
		$item->set_total_tax( $total_tax ?? $subtotal_tax );
		$item->add_meta_data(
			'_woocommerce_pos_data',
			wp_json_encode(
				array(
					'price'         => $selling_price,
					'regular_price' => $regular_price,
					'tax_status'    => 'taxable',
				)
			)
		);

		$order = wc_create_order();
		$order->set_created_via( 'woocommerce-pos' );
		$order->update_meta_data( '_pos', '1' );
		$order->set_prices_include_tax( true );
		$order->add_item( $item );
		$order->calculate_totals( false );
		$order->save();

		return $order;
	}

	/**
	 * Get a tax summary row by rate id.
	 *
	 * @param array<int,array<string,mixed>> $summary Tax summary rows.
	 * @param int                            $rate_id Rate ID.
	 *
	 * @return array<string,mixed>
	 */
	private function get_tax_summary_row_by_rate_id( array $summary, int $rate_id ): array {
		foreach ( $summary as $row ) {
			if ( (string) $rate_id === (string) $row['code'] ) {
				return $row;
			}
		}

		$this->fail( 'Missing tax summary row for rate ' . $rate_id );
	}

	/**
	 * Test canonical payload includes required top-level keys.
	 */
	public function test_build_includes_required_top_level_keys(): void {
		$order   = OrderHelper::create_order();
		$payload = $this->builder->build( $order, 'live' );

		foreach ( Receipt_Data_Schema::REQUIRED_KEYS as $key ) {
			$this->assertArrayHasKey( $key, $payload );
		}

		$this->assertArrayNotHasKey( 'meta', $payload );
		$this->assertArrayNotHasKey( 'receipt', $payload );
		$this->assertArrayHasKey( 'wc_status', $payload['order'] );
		$this->assertArrayHasKey( 'status_label', $payload['order'] );
		$this->assertArrayHasKey( 'created_via', $payload['order'] );
		$this->assertSame( ! empty( $payload['tax_summary'] ), $payload['has_tax_summary'] );
	}

	/**
	 * Test order date sections use store timezone when available.
	 */
	public function test_build_formats_order_dates_in_store_timezone(): void {
		$order = wc_create_order();
		$order->set_date_created( strtotime( '2026-05-07 00:30:00 UTC' ) );
		$order->save();

		$pos_store = new class() {
			/** Return the fixture timezone. */
			public function get_timezone(): string {
				return 'America/New_York';
			}
		};

		$payload = $this->builder->build( $order, 'live', $pos_store );

		$this->assertSame( '2026-05-06', $payload['order']['created']['date_ymd'] );
		$this->assertSame( 'America/New_York', $payload['presentation_hints']['timezone'] );
	}

	/**
	 * Test status_label is populated using wc_get_order_status_name().
	 */
	public function test_build_populates_status_label_from_wc_helper(): void {
		$order = OrderHelper::create_order();
		$order->set_status( 'on-hold' );
		$order->save();

		$payload = $this->builder->build( $order, 'live' );

		$this->assertSame( 'on-hold', $payload['order']['wc_status'] );
		$this->assertSame( wc_get_order_status_name( 'on-hold' ), $payload['order']['status_label'] );
	}

	/**
	 * Test totals include tax inclusive and exclusive fields.
	 */
	public function test_build_totals_include_inclusive_and_exclusive_fields(): void {
		$order   = OrderHelper::create_order();
		$payload = $this->builder->build( $order, 'live' );
		$nullable_totals = array(
			'sale_savings_total',
			'sale_savings_total_incl',
			'sale_savings_total_excl',
			'total_saved',
			'total_saved_incl',
			'total_saved_excl',
		);

		foreach ( Receipt_Data_Schema::TOTAL_MONEY_KEYS as $key ) {
			$this->assertArrayHasKey( $key, $payload['totals'] );
			if ( in_array( $key, $nullable_totals, true ) ) {
				$this->assertTrue( null === $payload['totals'][ $key ] || is_numeric( $payload['totals'][ $key ] ) );
			} else {
				$this->assertIsNumeric( $payload['totals'][ $key ] );
			}
		}
	}

	/**
	 * Test totals include item-count summaries.
	 *
	 * `totals.total_qty` and `totals.line_count` give packing-slip / kitchen-ticket
	 * templates the per-order quantity summary they can't compute in Mustache.
	 */
	public function test_build_totals_include_item_count_summaries(): void {
		$order   = OrderHelper::create_order();
		$payload = $this->builder->build( $order, 'live' );

		$this->assertArrayHasKey( 'total_qty', $payload['totals'] );
		$this->assertArrayHasKey( 'line_count', $payload['totals'] );
		$this->assertIsNumeric( $payload['totals']['total_qty'] );
		$this->assertIsInt( $payload['totals']['line_count'] );

		$expected_qty   = array_sum( array_column( $payload['lines'], 'qty' ) );
		$expected_count = \count( $payload['lines'] );
		$this->assertEquals( $expected_qty, $payload['totals']['total_qty'] );
		$this->assertEquals( $expected_count, $payload['totals']['line_count'] );
	}

	/**
	 * Test line items include tax inclusive and exclusive values.
	 */
	public function test_build_line_items_include_inclusive_and_exclusive_values(): void {
		$order   = OrderHelper::create_order();
		$payload = $this->builder->build( $order, 'live' );

		$this->assertNotEmpty( $payload['lines'] );

		$line = $payload['lines'][0];
		$this->assertArrayHasKey( 'unit_price_incl', $line );
		$this->assertArrayHasKey( 'unit_price_excl', $line );
		$this->assertArrayHasKey( 'line_total_incl', $line );
		$this->assertArrayHasKey( 'line_total_excl', $line );
	}

	/**
	 * Recorded prices expose savings independently from WooCommerce discounts.
	 */
	public function test_build_exposes_recorded_prices_and_savings_without_changing_discounts(): void {
		$order   = $this->create_pos_price_order( '15.00', '20.00', 2.0, '27.00' );
		$payload = $this->builder->build( $order, 'live' );
		$line    = $payload['lines'][0];

		$this->assertArrayHasKey( 'regular_price', $line );
		$this->assertEquals( 20.0, $line['regular_price'] );
		$this->assertEquals( 15.0, $line['selling_price'] );
		$this->assertEquals( 5.0, $line['unit_savings'] );
		$this->assertEquals( 40.0, $line['line_regular_total'] );
		$this->assertEquals( 30.0, $line['line_selling_total'] );
		$this->assertEquals( 10.0, $line['line_savings'] );
		$this->assertEquals( 3.0, $line['discounts'] );
		$this->assertFalse( $line['savings_in_discounts'] );
	}

	/**
	 * Order totals combine current-shape POS savings with WooCommerce discounts.
	 */
	public function test_build_total_saved_combines_current_savings_and_discounts(): void {
		$order   = $this->create_pos_price_order( '15.00', '20.00', 2.0, '27.00' );
		$payload = $this->builder->build( $order, 'live' );
		$totals  = $payload['totals'];

		$this->assertTrue( $totals['total_saved_complete'] );
		$this->assertEquals( 10.0, $totals['sale_savings_total'] );
		$this->assertEquals( 10.0, $totals['sale_savings_total_incl'] );
		$this->assertEquals( 10.0, $totals['sale_savings_total_excl'] );
		$this->assertEquals( 13.0, $totals['total_saved'] );
		$this->assertEquals( 13.0, $totals['total_saved_incl'] );
		$this->assertEquals( 13.0, $totals['total_saved_excl'] );
	}

	/**
	 * Price increases keep both recorded prices but never create negative savings.
	 */
	public function test_build_price_increase_clamps_savings_to_zero(): void {
		$line = $this->builder->build( $this->create_pos_price_order( '25.00', '20.00' ), 'live' )['lines'][0];

		$this->assertArrayHasKey( 'regular_price', $line );
		$this->assertEquals( 20.0, $line['regular_price'] );
		$this->assertEquals( 25.0, $line['selling_price'] );
		$this->assertEquals( 0.0, $line['unit_savings'] );
		$this->assertEquals( 0.0, $line['line_savings'] );
		$this->assertFalse( $line['savings_in_discounts'] );
	}

	/**
	 * Invalid historical metadata must not fabricate a regular price.
	 */
	public function test_build_malformed_pos_data_keeps_only_order_derived_selling_price(): void {
		$line = $this->builder->build(
			$this->create_pos_price_order( '15.00', '20.00', 1.0, null, '{invalid-json' ),
			'live'
		)['lines'][0];

		$this->assertArrayHasKey( 'regular_price', $line );
		$this->assertNull( $line['regular_price'] );
		$this->assertEquals( 15.0, $line['selling_price'] );
		$this->assertNull( $line['unit_savings'] );
		$this->assertNull( $line['line_savings'] );
		$this->assertFalse( $line['savings_in_discounts'] );
	}

	/**
	 * Tax status is required because it determines whether historical conversion is safe.
	 */
	public function test_build_partial_pos_data_without_tax_status_does_not_fabricate_savings(): void {
		$pos_data = wp_json_encode(
			array(
				'price'         => '15.00',
				'regular_price' => '20.00',
			)
		);
		$line     = $this->builder->build(
			$this->create_pos_price_order( '15.00', '20.00', 1.0, null, $pos_data ),
			'live'
		)['lines'][0];

		$this->assertArrayHasKey( 'regular_price', $line );
		$this->assertNull( $line['regular_price'] );
		$this->assertEquals( 15.0, $line['selling_price'] );
		$this->assertNull( $line['unit_savings'] );
		$this->assertFalse( $line['savings_in_discounts'] );
	}

	/**
	 * Pre-1.9 line shape already contains the recorded savings in discounts.
	 */
	public function test_build_pre_1_9_line_marks_savings_already_in_discounts(): void {
		$order = $this->create_pos_price_order( '15.00', '20.00', 2.0, '27.00' );
		$item  = array_values( $order->get_items( 'line_item' ) )[0];
		$item->set_subtotal( 40.00 );
		$item->save();
		$order->calculate_totals( false );
		$order->save();

		$line = $this->builder->build( $order, 'live' )['lines'][0];

		$this->assertArrayHasKey( 'line_savings', $line );
		$this->assertEquals( 13.0, $line['discounts'] );
		$this->assertEquals( 10.0, $line['line_savings'] );
		$this->assertTrue( $line['savings_in_discounts'] );
	}

	/**
	 * Legacy POS savings are already part of WooCommerce's discount total.
	 */
	public function test_build_total_saved_does_not_double_count_pre_1_9_savings(): void {
		$order = $this->create_pos_price_order( '15.00', '20.00', 2.0, '27.00' );
		$item  = array_values( $order->get_items( 'line_item' ) )[0];
		$item->set_subtotal( 40.00 );
		$item->save();
		$order->calculate_totals( false );
		$order->save();

		$totals = $this->builder->build( $order, 'live' )['totals'];

		$this->assertTrue( $totals['total_saved_complete'] );
		$this->assertEquals( 10.0, $totals['sale_savings_total'] );
		$this->assertEquals( 13.0, $totals['discount_total'] );
		$this->assertEquals( 13.0, $totals['total_saved'] );
	}

	/**
	 * A precise aggregate is unavailable when historical line price data is missing.
	 */
	public function test_build_total_saved_is_null_when_line_savings_are_unknown(): void {
		$order   = $this->create_pos_price_order( '15.00', '20.00', 1.0, '12.00', '{invalid-json' );
		$totals  = $this->builder->build( $order, 'live' )['totals'];

		$this->assertFalse( $totals['total_saved_complete'] );
		$this->assertNull( $totals['sale_savings_total'] );
		$this->assertNull( $totals['sale_savings_total_incl'] );
		$this->assertNull( $totals['sale_savings_total_excl'] );
		$this->assertNull( $totals['total_saved'] );
		$this->assertNull( $totals['total_saved_incl'] );
		$this->assertNull( $totals['total_saved_excl'] );
	}

	/**
	 * Pre-1.9 tax-inclusive lines detect legacy overlap despite WooCommerce tax rounding.
	 */
	public function test_build_pre_1_9_tax_inclusive_line_marks_savings_already_in_discounts(): void {
		// Legacy shape at 10% tax: subtotal stored at the recorded regular price
		// (gross 20.00), total at the recorded selling price (gross 15.00). The
		// stored exclusive amounts carry WooCommerce's 2dp rounding, so the
		// derived exclusive discount (4.54) undershoots the derived exclusive
		// savings (4.545) — the recorded inclusive basis must decide instead.
		$order = $this->create_tax_inclusive_pos_price_order( '15.00', '20.00', 18.18, 1.82, 13.64, 1.36 );

		$line = $this->builder->build( $order, 'live' )['lines'][0];

		$this->assertEqualsWithDelta( 5.0, $line['line_savings_incl'], 0.001 );
		$this->assertTrue( $line['savings_in_discounts'] );
	}

	/**
	 * A regular-price subtotal alone is insufficient proof that discounts contain savings.
	 */
	public function test_build_regular_subtotal_without_covering_discount_does_not_mark_legacy_overlap(): void {
		$order = $this->create_pos_price_order( '15.00', '20.00', 1.0, '20.00' );
		$item  = array_values( $order->get_items( 'line_item' ) )[0];
		$item->set_subtotal( 20.00 );
		$item->save();
		$order->calculate_totals( false );
		$order->save();

		$payload = $this->builder->build( $order, 'live' );
		$line    = $payload['lines'][0];

		$this->assertArrayHasKey( 'line_savings', $line );
		$this->assertEquals( 0.0, $line['discounts'] );
		$this->assertEquals( 5.0, $line['line_savings'] );
		$this->assertFalse( $line['savings_in_discounts'] );
		$this->assertFalse( $payload['totals']['total_saved_complete'] );
		$this->assertNull( $payload['totals']['total_saved'] );
	}

	/**
	 * Tax-inclusive recorded prices derive their exclusive counterparts from order history.
	 */
	public function test_build_tax_basis_derives_recorded_price_counterparts_from_stored_line_ratio(): void {
		$order = $this->create_tax_inclusive_pos_price_order( '16.50', '22.00', 15.00, 1.50 );
		$line  = $this->builder->build( $order, 'live' )['lines'][0];

		$this->assertArrayHasKey( 'regular_price_incl', $line );
		$this->assertEqualsWithDelta( 22.0, $line['regular_price_incl'], 0.001 );
		$this->assertEqualsWithDelta( 20.0, $line['regular_price_excl'], 0.001 );
		$this->assertEqualsWithDelta( 16.5, $line['selling_price_incl'], 0.001 );
		$this->assertEqualsWithDelta( 15.0, $line['selling_price_excl'], 0.001 );
		$this->assertEqualsWithDelta( 5.5, $line['unit_savings_incl'], 0.001 );
		$this->assertEqualsWithDelta( 5.0, $line['unit_savings_excl'], 0.001 );
	}

	/**
	 * A taxable zero-price line cannot prove the opposite basis for its regular price.
	 */
	public function test_build_zero_selling_price_keeps_only_provable_recorded_price_basis(): void {
		$order = $this->create_tax_inclusive_pos_price_order( '0.00', '22.00', 0.00, 0.00 );
		$line  = $this->builder->build( $order, 'live' )['lines'][0];

		$this->assertArrayHasKey( 'regular_price_incl', $line );
		$this->assertEquals( 22.0, $line['regular_price_incl'] );
		$this->assertNull( $line['regular_price_excl'] );
		$this->assertEquals( 0.0, $line['selling_price_incl'] );
		$this->assertEquals( 0.0, $line['selling_price_excl'] );
		$this->assertEquals( 22.0, $line['unit_savings_incl'] );
		$this->assertNull( $line['unit_savings_excl'] );
	}

	/**
	 * Test line items expose product attributes separately from formatted order-item meta.
	 */
	public function test_build_line_items_separate_product_attributes_from_order_item_meta(): void {
		$product       = ProductHelper::create_variation_product();
		$variation_ids = $product->get_children();
		$variation     = wc_get_product( $variation_ids[0] );
		$order         = OrderHelper::create_order( array( 'product' => $variation ) );
		$item          = array_values( $order->get_items( 'line_item' ) )[0];

		$item->add_meta_data( 'Gift wrap', '+$5.00', true );
		$item->save();

		$payload = $this->builder->build( $order, 'live' );
		$line    = $payload['lines'][0];

		$this->assertArrayHasKey( 'attributes', $line );
		$this->assertNotEmpty( $line['attributes'] );
		$this->assertContains( 'Gift wrap', array_column( $line['meta'], 'key' ) );
		$this->assertNotContains( 'Gift wrap', array_column( $line['attributes'], 'key' ) );
	}

	/**
	 * Test line-item receipt meta excludes private/internal order item meta.
	 */
	public function test_build_line_items_exclude_private_order_item_meta(): void {
		$product = ProductHelper::create_simple_product();
		$order   = OrderHelper::create_order( array( 'product' => $product ) );
		$item    = array_values( $order->get_items( 'line_item' ) )[0];

		$item->add_meta_data( 'Gift wrap', '+$5.00', true );
		$item->add_meta_data( '_woocommerce_pos_data', '{"price":"35","regular_price":"45","tax_status":"taxable"}', true );
		$item->add_meta_data( '_woocommerce_pos_uuid', 'ee59a549-7d74-492d-80d7-b9735d539a5b', true );
		$item->save();

		$payload   = $this->builder->build( $order, 'live' );
		$meta_keys = array_column( $payload['lines'][0]['meta'], 'key' );

		$this->assertContains( 'Gift wrap', $meta_keys );
		$this->assertNotContains( '_woocommerce_pos_data', $meta_keys );
		$this->assertNotContains( '_woocommerce_pos_uuid', $meta_keys );
	}

	/**
	 * Test presentation hints follow WooCommerce tax display settings.
	 */
	public function test_build_presentation_hints_reflect_tax_settings(): void {
		$order   = $this->create_taxed_order( 'itemized', 'yes' );
		$payload = $this->builder->build( $order, 'live' );

		$this->assertArrayNotHasKey( 'display_tax', $payload['presentation_hints'] );
		$this->assertSame( 'excl', $payload['tax']['display'] );
		$this->assertFalse( $payload['tax']['display_incl'] );
		$this->assertTrue( $payload['tax']['display_excl'] );
		$this->assertSame( 'itemized', $payload['tax']['breakdown'] );
		$this->assertTrue( $payload['tax']['breakdown_itemized'] );
		$this->assertTrue( $payload['presentation_hints']['prices_entered_with_tax'] );
	}


	/**
	 * Test tax section exposes branchable hidden/single/itemized states.
	 */
	public function test_build_tax_section_reflects_tax_breakdown_modes(): void {
		$order = $this->create_taxed_order( 'single', 'no' );

		$single = $this->builder->build( $order, 'live' );
		$this->assertSame( 'single', $single['tax']['breakdown'] );
		$this->assertTrue( $single['tax']['breakdown_single'] );
		$this->assertFalse( $single['tax']['breakdown_hidden'] );
		$this->assertFalse( $single['tax']['breakdown_itemized'] );

		update_option( 'woocommerce_tax_total_display', 'itemized' );
		$itemized = $this->builder->build( $order, 'live' );
		$this->assertSame( 'itemized', $itemized['tax']['breakdown'] );
		$this->assertTrue( $itemized['tax']['breakdown_itemized'] );

		update_option( 'woocommerce_calc_taxes', 'no' );
		$hidden = $this->builder->build( $order, 'live' );
		$this->assertSame( 'hidden', $hidden['tax']['breakdown'] );
		$this->assertTrue( $hidden['tax']['breakdown_hidden'] );
	}

	/**
	 * Existing-order receipts keep the order's currency (financial record)
	 * but should use the store's locale for date/number formatting so the
	 * presentation matches the store's region rather than the site default.
	 */
	public function test_build_uses_store_locale_when_store_provides_one(): void {
		$order = $this->create_taxed_order( 'itemized', 'yes' );
		$pos_store = new class() {
			/** Return the fixture locale. */
			public function get_locale(): string {
				return 'fr_FR';
			}
		};

		$payload = $this->builder->build( $order, 'live', $pos_store );

		$this->assertEquals( 'fr_FR', $payload['presentation_hints']['locale'] );
		// Currency stays from the order, not the store.
		$this->assertEquals( $order->get_currency(), $payload['order']['currency'] );
	}


	/**
	 * Existing-order receipt dates should use the store locale, not the site locale.
	 */
	public function test_build_formats_order_dates_with_store_locale(): void {
		// The WordPress time_format setting controls the clock convention
		// (see #1396); configure 24-hour like a typical Spanish site so this
		// test keeps guarding against English AM/PM leaking into es_ES text.
		update_option( 'time_format', 'H:i' );

		$order = wc_create_order();
		$order->set_date_created( strtotime( '2026-01-15 10:30:00 UTC' ) );
		$order->save();

		$pos_store = new class() {
			/** Return the fixture locale. */
			public function get_locale(): string {
				return 'es_ES';
			}

			/** Return the fixture timezone. */
			public function get_timezone(): string {
				return 'Europe/Madrid';
			}
		};

		$payload = $this->builder->build( $order, 'live', $pos_store );
		$expected_created = Receipt_Date_Formatter::from_timestamp(
			$order->get_date_created()->getTimestamp(),
			new \DateTimeZone( 'Europe/Madrid' ),
			'es_ES'
		);

		$this->assertEquals( 'es_ES', $payload['presentation_hints']['locale'] );
		$this->assertEquals( $expected_created, $payload['order']['created'] );
		$normalized_time = strtolower( $payload['order']['created']['time'] );
		$this->assertStringNotContainsString( 'am', $normalized_time );
		$this->assertStringNotContainsString( 'pm', $normalized_time );
	}

	/**
	 * A receipt must not mix time conventions: the opening hours and the order
	 * timestamps are rendered by the same helper, in the same store locale.
	 *
	 * @see https://github.com/wcpos/woocommerce-pos/issues/1399
	 */
	public function test_build_renders_opening_hours_in_the_same_convention_as_order_dates(): void {
		update_option( 'time_format', 'g:i a' );

		$order = wc_create_order();
		$order->set_date_created( strtotime( '2026-07-29 09:00:00 UTC' ) );
		$order->save();

		$pos_store = new class() {
			/**
			 * Store locale.
			 */
			public function get_locale(): string {
				return 'nl_NL';
			}

			/**
			 * Store timezone.
			 */
			public function get_timezone(): string {
				return 'UTC';
			}

			/**
			 * Structured opening hours.
			 *
			 * @return array<string, array<int, string>>
			 */
			public function get_opening_hours(): array {
				return array( '0' => array( '09:00', '17:00' ) );
			}
		};

		$payload = $this->builder->build( $order, 'live', $pos_store );

		$utc   = new \DateTimeZone( 'UTC' );
		$hours = (string) $payload['store']['opening_hours_vertical'];

		// Both halves of the line come from the renderer the order timestamps
		// use, in the store locale — not from date_i18n() and the site locale.
		$this->assertStringStartsWith(
			Receipt_Date_Formatter::weekday_short( (int) strtotime( '2024-01-01 UTC' ), $utc, 'nl_NL' ),
			$hours
		);
		$this->assertStringContainsString(
			Receipt_Date_Formatter::time( (int) strtotime( '2000-01-01 09:00 UTC' ), $utc, 'nl_NL' ),
			$hours
		);
		$this->assertStringContainsString(
			Receipt_Date_Formatter::time( (int) strtotime( '2000-01-01 17:00 UTC' ), $utc, 'nl_NL' ),
			$hours
		);
	}

	/**
	 * Order date fields should respect the WordPress time_format setting even
	 * when the store locale would default to 12-hour AM/PM output.
	 */
	public function test_build_respects_wordpress_time_format_for_order_dates(): void {
		update_option( 'time_format', 'H:i' );

		$order = wc_create_order();
		$order->set_date_created( strtotime( '2026-07-29 13:42:00 UTC' ) );
		$order->set_date_paid( strtotime( '2026-07-29 13:42:00 UTC' ) );
		$order->set_date_completed( strtotime( '2026-07-29 13:42:00 UTC' ) );
		$order->save();

		$pos_store = new class() {
			/**
			 * Store locale.
			 */
			public function get_locale(): string {
				return 'en_US';
			}

			/**
			 * Store timezone.
			 */
			public function get_timezone(): string {
				return 'Europe/Amsterdam';
			}
		};

		$payload = $this->builder->build( $order, 'live', $pos_store );

		foreach ( array( 'created', 'paid', 'completed' ) as $field ) {
			$this->assertEquals( '15:42', $payload['order'][ $field ]['time'], "order.{$field}.time should be 24-hour" );
			$this->assertStringContainsString( '15:42', $payload['order'][ $field ]['datetime'] );
		}

		$printed_time = strtolower( $payload['order']['printed']['time'] );
		$this->assertStringNotContainsString( 'am', $printed_time );
		$this->assertStringNotContainsString( 'pm', $printed_time );
	}

	/**
	 * Existing-order receipts should keep the order currency while taking
	 * price-formatting and tax-presentation hints from the selected store.
	 */
	public function test_build_uses_store_price_and_tax_presentation_settings(): void {
		$order = $this->create_taxed_order( 'itemized', 'no' );
		$pos_store = new class() {
			/** Return the fixture locale. */
			public function get_locale(): string {
				return 'de_DE';
			}

			/** Return the fixture currency position. */
			public function get_currency_position(): string {
				return 'right_space';
			}

			/** Return the fixture price thousand separator. */
			public function get_price_thousand_separator(): string {
				return '.';
			}

			/** Return the fixture price decimal separator. */
			public function get_price_decimal_separator(): string {
				return ',';
			}

			/** Return the fixture price number of decimals. */
			public function get_price_number_of_decimals(): int {
				return 3;
			}

			/** Return the fixture price display suffix. */
			public function get_price_display_suffix(): string {
				return 'inkl. MwSt.';
			}

			/** Return the fixture tax display cart. */
			public function get_tax_display_cart(): string {
				return 'incl';
			}

			/** Return the fixture tax total display. */
			public function get_tax_total_display(): string {
				return 'single';
			}

			/** Return the fixture tax round at subtotal. */
			public function get_tax_round_at_subtotal(): string {
				return 'yes';
			}

			/** Return the fixture prices include tax. */
			public function get_prices_include_tax(): string {
				return 'yes';
			}
		};

		$payload = $this->builder->build( $order, 'live', $pos_store );
		$hints   = $payload['presentation_hints'];

		$this->assertEquals( $order->get_currency(), $payload['order']['currency'] );
		$this->assertEquals( get_woocommerce_currency_symbol( $order->get_currency() ), $hints['currency_symbol'] );
		$this->assertEquals( 'right_space', $hints['currency_position'] );
		$this->assertEquals( '.', $hints['price_thousand_separator'] );
		$this->assertEquals( ',', $hints['price_decimal_separator'] );
		$this->assertEquals( 3, $hints['price_num_decimals'] );
		$this->assertEquals( 'inkl. MwSt.', $hints['price_display_suffix'] );
		$this->assertArrayNotHasKey( 'display_tax', $hints );
		$this->assertSame( 'incl', $payload['tax']['display'] );
		$this->assertTrue( $payload['tax']['display_incl'] );
		$this->assertSame( 'single', $payload['tax']['breakdown'] );
		$this->assertTrue( $payload['tax']['breakdown_single'] );
		$this->assertTrue( $hints['prices_entered_with_tax'] );
		$this->assertEquals( 'yes', $hints['rounding_mode'] );
		$this->assertArrayNotHasKey( 'order_barcode_type', $hints );
	}

	/**
	 * Explicit blank store formatting values should override non-empty globals.
	 */
	public function test_build_preserves_empty_store_price_formatting_overrides(): void {
		$order                 = $this->create_taxed_order( 'itemized', 'no' );
		$original_thousand_sep = get_option( 'woocommerce_price_thousand_sep' );
		$original_price_suffix = get_option( 'woocommerce_price_display_suffix' );
		$pos_store             = new class() {
			/** Return the fixture price thousand separator. */
			public function get_price_thousand_separator(): string {
				return '';
			}

			/** Return the fixture price display suffix. */
			public function get_price_display_suffix(): string {
				return '';
			}
		};

		try {
			update_option( 'woocommerce_price_thousand_sep', ',' );
			update_option( 'woocommerce_price_display_suffix', ' including tax' );

			$payload = $this->builder->build( $order, 'live', $pos_store );
			$hints   = $payload['presentation_hints'];

			$this->assertSame( '', $hints['price_thousand_separator'] );
			$this->assertSame( '', $hints['price_display_suffix'] );
			$this->assertArrayNotHasKey( 'order_barcode_type', $hints );
		} finally {
			update_option( 'woocommerce_price_thousand_sep', $original_thousand_sep );
			update_option( 'woocommerce_price_display_suffix', $original_price_suffix );
		}
	}

	/**
	 * Empty store option values should fall back to WooCommerce defaults.
	 */
	public function test_build_falls_back_for_empty_store_option_values(): void {
		$original_calc_taxes        = get_option( 'woocommerce_calc_taxes' );
		$original_tax_display_cart  = get_option( 'woocommerce_tax_display_cart' );
		$original_tax_total_display = get_option( 'woocommerce_tax_total_display' );
		$original_tax_rounding      = get_option( 'woocommerce_tax_round_at_subtotal' );
		$original_prices_tax        = get_option( 'woocommerce_prices_include_tax' );
		$original_currency_pos      = get_option( 'woocommerce_currency_pos' );
		$order                      = $this->create_taxed_order( 'single', 'yes' );
		$pos_store                  = new class() {
			/** Return the fixture calc taxes. */
			public function get_calc_taxes(): string {
				return '';
			}

			/** Return the fixture tax display cart. */
			public function get_tax_display_cart(): string {
				return '';
			}

			/** Return the fixture tax total display. */
			public function get_tax_total_display(): string {
				return '';
			}

			/** Return the fixture tax round at subtotal. */
			public function get_tax_round_at_subtotal(): string {
				return '';
			}

			/** Return the fixture prices include tax. */
			public function get_prices_include_tax(): string {
				return '';
			}

			/** Return the fixture currency position. */
			public function get_currency_position(): string {
				return '';
			}
		};

		try {
			update_option( 'woocommerce_calc_taxes', 'yes' );
			update_option( 'woocommerce_tax_display_cart', 'incl' );
			update_option( 'woocommerce_tax_total_display', 'single' );
			update_option( 'woocommerce_tax_round_at_subtotal', 'yes' );
			update_option( 'woocommerce_prices_include_tax', 'yes' );
			update_option( 'woocommerce_currency_pos', 'right' );

			$payload = $this->builder->build( $order, 'live', $pos_store );
			$hints   = $payload['presentation_hints'];

			$this->assertArrayNotHasKey( 'display_tax', $hints );
			$this->assertSame( 'incl', $payload['tax']['display'] );
			$this->assertTrue( $payload['tax']['display_incl'] );
			$this->assertSame( 'single', $payload['tax']['breakdown'] );
			$this->assertTrue( $payload['tax']['breakdown_single'] );
			$this->assertTrue( $hints['prices_entered_with_tax'] );
			$this->assertEquals( 'yes', $hints['rounding_mode'] );
			$this->assertEquals( 'right', $hints['currency_position'] );
		} finally {
			update_option( 'woocommerce_calc_taxes', $original_calc_taxes );
			update_option( 'woocommerce_tax_display_cart', $original_tax_display_cart );
			update_option( 'woocommerce_tax_total_display', $original_tax_total_display );
			update_option( 'woocommerce_tax_round_at_subtotal', $original_tax_rounding );
			update_option( 'woocommerce_prices_include_tax', $original_prices_tax );
			update_option( 'woocommerce_currency_pos', $original_currency_pos );
		}
	}

	/**
	 * Store display decimals should not round numeric line-item payload values.
	 */
	public function test_build_uses_calculation_precision_for_unit_values(): void {
		$original_num_decimals = get_option( 'woocommerce_price_num_decimals' );
		$pos_store             = new class() {
			/** Return the fixture price number of decimals. */
			public function get_price_number_of_decimals(): int {
				return 0;
			}
		};

		try {
			update_option( 'woocommerce_price_num_decimals', '2' );

			$product = new \WC_Product_Simple();
			$product->set_name( 'Calculation Precision Product' );
			$product->set_regular_price( '10.99' );
			$product->set_price( '10.99' );
			$product->save();

			$order = wc_create_order();
			$order->add_product( $product, 2 );
			$order->calculate_totals( true );
			$order->save();

			$payload = $this->builder->build( $order, 'live', $pos_store );
			$line    = $payload['lines'][0];

			$this->assertEquals( 0, $payload['presentation_hints']['price_num_decimals'] );
			$this->assertEquals( 10.99, (float) $line['unit_price_excl'] );
			$this->assertEquals( 10.99, (float) $line['unit_subtotal_excl'] );
		} finally {
			update_option( 'woocommerce_price_num_decimals', $original_num_decimals );
		}
	}

	/**
	 * Falls back to the site locale when the store does not expose
	 * get_locale or returns an empty value.
	 */
	public function test_build_falls_back_to_site_locale_when_store_lacks_locale(): void {
		$order = $this->create_taxed_order( 'itemized', 'yes' );
		$pos_store = new class() {
			/** Return the fixture locale. */
			public function get_locale(): string {
				return '';
			}
		};

		$payload = $this->builder->build( $order, 'live', $pos_store );

		$this->assertEquals( get_locale(), $payload['presentation_hints']['locale'] );
	}

	/**
	 * Test tax summary uses real net base for tax-inclusive prices.
	 */
	public function test_build_tax_summary_uses_real_net_base_for_tax_inclusive_prices(): void {
		$this->set_tax_fixture_options( 'yes' );
		$rate_id = TaxHelper::create_tax_rate(
			array(
				'country'  => 'US',
				'rate'     => '10.000',
				'name'     => 'US Tax',
				'priority' => 1,
				'compound' => false,
				'shipping' => true,
			)
		);
		$product = $this->create_taxable_product_with_price( '45.00' );
		$order   = wc_create_order();
		$order->add_product( $product, 1 );
		$order->calculate_totals( true );

		$payload = $this->builder->build( $order, 'live' );
		$row     = $this->get_tax_summary_row_by_rate_id( $payload['tax_summary'], $rate_id );

		$this->assertTrue( $payload['has_tax_summary'] );
		$this->assertEqualsWithDelta( 40.91, (float) $row['taxable_amount_excl'], 0.01 );
		$this->assertNotEqualsWithDelta( (float) $row['tax_amount'] / 0.10, (float) $row['taxable_amount_excl'], 0.001 );
	}

	/**
	 * Test tax summary uses post-discount line totals as taxable base.
	 */
	public function test_build_tax_summary_uses_post_discount_line_base(): void {
		$this->set_tax_fixture_options( 'no' );
		$rate_id = TaxHelper::create_tax_rate(
			array(
				'country'  => 'US',
				'rate'     => '10.000',
				'name'     => 'US Tax',
				'priority' => 1,
				'compound' => false,
				'shipping' => true,
			)
		);
		$product = $this->create_taxable_product_with_price( '100.00' );
		$coupon  = new \WC_Coupon();
		$coupon->set_code( 'twenty-off' );
		$coupon->set_discount_type( 'fixed_cart' );
		$coupon->set_amount( 20 );
		$coupon->save();
		$order = wc_create_order();
		$order->add_product( $product, 1 );
		$order->apply_coupon( $coupon );
		$order->calculate_totals( true );

		$payload = $this->builder->build( $order, 'live' );
		$row     = $this->get_tax_summary_row_by_rate_id( $payload['tax_summary'], $rate_id );

		$this->assertEqualsWithDelta( 80.00, (float) $row['taxable_amount_excl'], 0.01 );
	}

	/**
	 * Test each rate receives the full line base when multiple rates apply.
	 */
	public function test_build_tax_summary_counts_full_line_base_for_each_rate(): void {
		$this->set_tax_fixture_options( 'no' );
		$rate_a = TaxHelper::create_tax_rate(
			array(
				'country' => 'US',
				'rate' => '10.000',
				'name' => 'State Tax',
				'priority' => 1,
				'compound' => false,
				'shipping' => true,
			)
		);
		$rate_b = TaxHelper::create_tax_rate(
			array(
				'country' => 'US',
				'rate' => '5.000',
				'name' => 'Local Tax',
				'priority' => 2,
				'compound' => false,
				'shipping' => true,
			)
		);
		$product = $this->create_taxable_product_with_price( '100.00' );
		$order   = wc_create_order();
		$order->add_product( $product, 1 );
		$order->calculate_totals( true );

		$payload = $this->builder->build( $order, 'live' );

		$this->assertEqualsWithDelta( 100.00, (float) $this->get_tax_summary_row_by_rate_id( $payload['tax_summary'], $rate_a )['taxable_amount_excl'], 0.01 );
		$this->assertEqualsWithDelta( 100.00, (float) $this->get_tax_summary_row_by_rate_id( $payload['tax_summary'], $rate_b )['taxable_amount_excl'], 0.01 );
	}

	/**
	 * Test taxable fees and shipping contribute to the tax summary base.
	 */
	public function test_build_tax_summary_includes_taxable_fees_and_shipping(): void {
		$this->set_tax_fixture_options( 'no' );
		$rate_id = TaxHelper::create_tax_rate(
			array(
				'country' => 'US',
				'rate' => '10.000',
				'name' => 'US Tax',
				'priority' => 1,
				'compound' => false,
				'shipping' => true,
			)
		);
		$product = $this->create_taxable_product_with_price( '100.00' );
		$order   = wc_create_order();
		$order->add_product( $product, 1 );

		$fee = new \WC_Order_Item_Fee();
		$fee->set_name( 'Taxed Fee' );
		$fee->set_amount( 2.50 );
		$fee->set_total( 2.50 );
		$fee->set_tax_status( 'taxable' );
		$order->add_item( $fee );

		$shipping = new \WC_Order_Item_Shipping();
		$shipping->set_method_title( 'Taxed Shipping' );
		$shipping->set_method_id( 'flat_rate' );
		$shipping->set_total( 10.00 );
		$order->add_item( $shipping );
		$order->calculate_totals( true );

		$payload = $this->builder->build( $order, 'live' );
		$row     = $this->get_tax_summary_row_by_rate_id( $payload['tax_summary'], $rate_id );

		$this->assertEqualsWithDelta( 112.50, (float) $row['taxable_amount_excl'], 0.01 );
	}

	/**
	 * Test compound tax rows use pure pre-tax net base for v1.
	 */
	public function test_build_tax_summary_compound_rate_uses_pre_tax_net_base(): void {
		$this->set_tax_fixture_options( 'no' );
		TaxHelper::create_tax_rate(
			array(
				'country' => 'US',
				'rate' => '10.000',
				'name' => 'Base Tax',
				'priority' => 1,
				'compound' => false,
				'shipping' => true,
			)
		);
		$compound_rate = TaxHelper::create_tax_rate(
			array(
				'country' => 'US',
				'rate' => '5.000',
				'name' => 'Compound Tax',
				'priority' => 2,
				'compound' => true,
				'shipping' => true,
			)
		);
		$product = $this->create_taxable_product_with_price( '100.00' );
		$order   = wc_create_order();
		$order->add_product( $product, 1 );
		$order->calculate_totals( true );

		$payload = $this->builder->build( $order, 'live' );
		$row     = $this->get_tax_summary_row_by_rate_id( $payload['tax_summary'], $compound_rate );

		$this->assertTrue( $row['compound'] );
		$this->assertEqualsWithDelta( 100.00, (float) $row['taxable_amount_excl'], 0.01 );
	}

	/**
	 * Test inclusive and exclusive line totals are distinct when tax is enabled.
	 */
	public function test_build_line_totals_reflect_tax_inclusive_and_exclusive_values(): void {
		$order   = $this->create_taxed_order( 'itemized', 'no' );
		$payload = $this->builder->build( $order, 'live' );

		$this->assertNotEmpty( $payload['lines'] );
		$line = $payload['lines'][0];

		$this->assertGreaterThan( (float) $line['line_total_excl'], (float) $line['line_total_incl'] );
		$this->assertGreaterThan( 0, (float) $payload['totals']['tax_total'] );
	}

	/**
	 * Test zero-quantity lines do not force quantity to one.
	 */
	public function test_build_keeps_zero_quantity_and_avoids_division_by_zero(): void {
		$product = new \WC_Product_Simple();
		$product->set_name( 'Zero Qty Product' );
		$product->set_regular_price( '10.00' );
		$product->save();

		$order = wc_create_order();
		$order->add_product( $product, 1 );
		$order->calculate_totals( true );
		$order->save();
		$item = array_values( $order->get_items() )[0];
		wc_update_order_item_meta( $item->get_id(), '_qty', 0 );
		$order = wc_get_order( $order->get_id() );

		$payload = $this->builder->build( $order, 'live' );
		$line    = $payload['lines'][0];

		$this->assertEquals( 0.0, (float) $line['qty'] );
		$this->assertEquals( 0.0, (float) $line['unit_price_incl'] );
		$this->assertEquals( 0.0, (float) $line['unit_price_excl'] );
	}

	/**
	 * Test a returned (negative) line keeps its signed quantity and a positive unit price.
	 */
	public function test_build_negative_line_keeps_signed_quantity_and_unit_price(): void {
		// Arrange: 2 sold at 10.00 and 1 returned at 10.00, taxes off.
		update_option( 'woocommerce_calc_taxes', 'no' );
		$product = new \WC_Product_Simple();
		$product->set_name( 'Sold Product' );
		$product->set_regular_price( '10.00' );
		$product->save();

		$order = wc_create_order();
		$order->add_product( $product, 2 );
		$returned = new \WC_Order_Item_Product();
		$returned->set_name( 'Returned Product' );
		$returned->set_quantity( -1 );
		$returned->set_subtotal( -10 );
		$returned->set_total( -10 );
		$order->add_item( $returned );
		$order->save();
		$order = wc_get_order( $order->get_id() );

		// Act.
		$payload = $this->builder->build( $order, 'live' );

		// Assert.
		$sold_line     = $payload['lines'][0];
		$returned_line = $payload['lines'][1];
		$this->assertSame( -1.0, $returned_line['qty'] );
		$this->assertEqualsWithDelta( 10.0, $returned_line['unit_price_incl'], 0.001 );
		$this->assertEqualsWithDelta( 10.0, $returned_line['unit_price_excl'], 0.001 );
		$this->assertEqualsWithDelta( 10.0, $returned_line['unit_subtotal_incl'], 0.001 );
		$this->assertEqualsWithDelta( -10.0, $returned_line['line_total_incl'], 0.001 );
		$this->assertSame( 2.0, $sold_line['qty'] );
		$this->assertEqualsWithDelta( 10.0, $sold_line['unit_price_incl'], 0.001 );
		$this->assertSame( 1.0, $payload['totals']['total_qty'] );
	}

	/**
	 * A returned on-sale line shows no savings, and nets the sale's savings to zero.
	 */
	public function test_build_returned_line_with_pos_sale_price_has_no_line_savings(): void {
		// Arrange: one sold and one returned at 15.00, regular 18.00.
		$order = $this->create_signed_pos_price_order(
			array(
				array( 1, 15.0, '15', '18' ),
				array( -1, -15.0, '15', '18' ),
			)
		);

		// Act.
		$payload = $this->builder->build( $order, 'live' );

		// Assert.
		$sold_line     = $payload['lines'][0];
		$returned_line = $payload['lines'][1];
		$this->assertSame( 0.0, $returned_line['line_savings'] );
		$this->assertSame( 0.0, $returned_line['line_savings_incl'] );
		$this->assertSame( 0.0, $returned_line['line_savings_excl'] );
		$this->assertSame( -1.0, $returned_line['qty'] );
		foreach ( array( 'line_regular_total', 'line_regular_total_incl', 'line_regular_total_excl', 'line_selling_total', 'line_selling_total_incl', 'line_selling_total_excl' ) as $key ) {
			$this->assertSame( 0.0, $returned_line[ $key ], $key );
		}
		$this->assertSame( 15.0, $returned_line['unit_price'] );
		$this->assertSame( -15.0, $returned_line['line_total'] );
		$this->assertSame( 3.0, $sold_line['line_savings'] );
		$this->assertSame( 0.0, $payload['totals']['sale_savings_total'] );
		$this->assertSame( 0.0, $payload['totals']['total_saved'] );
	}

	/**
	 * A full-price sale with an on-sale return never reports a negative saved total.
	 */
	public function test_build_full_price_sale_with_on_sale_return_never_saves_a_negative_total(): void {
		// Arrange: sold at full price 20.00, returned at 15.00 against regular 18.00.
		$order = $this->create_signed_pos_price_order(
			array(
				array( 1, 20.0, '20', '20' ),
				array( -1, -15.0, '15', '18' ),
			)
		);

		// Act.
		$totals = $this->builder->build( $order, 'live' )['totals'];

		// Assert.
		foreach ( array( 'total_saved', 'total_saved_incl', 'total_saved_excl', 'sale_savings_total', 'sale_savings_total_incl', 'sale_savings_total_excl' ) as $key ) {
			$this->assertSame( 0.0, $totals[ $key ], $key );
		}
	}

	/**
	 * WooCommerce raises a returned line's legacy subtotal (below its total) to the total
	 * on every read, so the builder never sees the pre-1.9 shape on a return.
	 */
	public function test_build_returned_line_stored_in_pre_1_9_shape_is_read_back_clamped_to_its_total(): void {
		// Arrange.
		update_option( 'woocommerce_calc_taxes', 'no' );
		$order = wc_create_order();
		$order->set_created_via( 'woocommerce-pos' );
		$order->update_meta_data( '_pos', '1' );
		$item = new \WC_Order_Item_Product();
		$item->set_name( 'Returned Product' );
		$item->set_quantity( -1 );
		$item->set_total( -15.0 );
		$item->set_subtotal( -18.0 );
		POSLineItemHelper::add_pos_data_to_item(
			$item,
			array(
				'price'         => '15',
				'regular_price' => '18',
				'tax_status'    => 'none',
			)
		);
		$order->add_item( $item );
		$order->save();
		$this->assertSame( -18.0, (float) wc_get_order_item_meta( $item->get_id(), '_line_subtotal', true ) );

		// Act.
		$read      = wc_get_order( $order->get_id() );
		$read_item = array_values( $read->get_items( 'line_item' ) )[0];
		$line      = $this->builder->build( $read, 'live' )['lines'][0];

		// Assert.
		$this->assertSame( -15.0, (float) $read_item->get_subtotal() );
		$this->assertSame( -15.0, (float) $read_item->get_total() );
		$this->assertSame( -15.0, $line['line_subtotal_excl'] );
		$this->assertFalse( $line['savings_in_discounts'] );
	}

	/**
	 * Create a taxless POS order whose lines carry signed quantities and recorded prices.
	 *
	 * @param array $lines Rows of array( qty, line total, recorded price, recorded regular price ).
	 *
	 * @return \WC_Order
	 */
	private function create_signed_pos_price_order( array $lines ): \WC_Order {
		update_option( 'woocommerce_calc_taxes', 'no' );
		$order = wc_create_order();
		$order->set_created_via( 'woocommerce-pos' );
		$order->update_meta_data( '_pos', '1' );
		foreach ( $lines as $row ) {
			list( $qty, $total, $price, $regular_price ) = $row;
			$item = new \WC_Order_Item_Product();
			$item->set_name( $qty < 0 ? 'Returned Product' : 'Sold Product' );
			$item->set_quantity( $qty );
			$item->set_subtotal( $total );
			$item->set_total( $total );
			POSLineItemHelper::add_pos_data_to_item(
				$item,
				array(
					'price'         => $price,
					'regular_price' => $regular_price,
					'tax_status'    => 'none',
				)
			);
			$order->add_item( $item );
		}
		$order->calculate_totals( false );
		$order->save();

		return wc_get_order( $order->get_id() );
	}

	/**
	 * Test build includes new store fields.
	 */
	public function test_build_includes_new_store_fields(): void {
		$order   = OrderHelper::create_order();
		$payload = $this->builder->build( $order, 'live' );
		$store   = $payload['store'];

		$this->assertArrayHasKey( 'logo', $store );
		$this->assertArrayHasKey( 'opening_hours', $store );
		$this->assertArrayHasKey( 'opening_hours_vertical', $store );
		$this->assertArrayHasKey( 'opening_hours_inline', $store );
		$this->assertArrayHasKey( 'opening_hours_notes', $store );
		$this->assertArrayHasKey( 'personal_notes', $store );
		$this->assertArrayHasKey( 'policies_and_conditions', $store );
		$this->assertArrayHasKey( 'footer_imprint', $store );
	}

	/**
	 * Test missing historical store IDs do not mix in current store details.
	 */
	public function test_build_does_not_hydrate_default_store_for_missing_historical_store(): void {
		$missing_store_id      = 987654;
		$original_store_address = get_option( 'woocommerce_store_address' );
		$order                 = OrderHelper::create_order();
		$order->update_meta_data( '_pos_store', $missing_store_id );
		$order->save();

		$store_filter = static function ( $store, $the_store ) use ( $missing_store_id ) {
			if ( $missing_store_id === (int) $the_store ) {
				return false;
			}

			return $store;
		};

		try {
			update_option( 'woocommerce_store_address', '1 Current Store Road' );
			add_filter( 'wcpos_get_store', $store_filter, 10, 3 );

			$payload = $this->builder->build( $order, 'live' );
			$store   = $payload['store'];

			$this->assertSame( $missing_store_id, $store['id'] );
			// translators: %d: Historical POS store ID that no longer exists.
			$expected_store_name = sprintf( __( 'Store #%d', 'woocommerce-pos' ), $missing_store_id );
			$this->assertSame( $expected_store_name, $store['name'] );
			$this->assertSame( '', $store['address']['address_1'] );
		} finally {
			remove_filter( 'wcpos_get_store', $store_filter, 10 );
			update_option( 'woocommerce_store_address', $original_store_address );
		}
	}

	/**
	 * Test the order section includes rich date data for created/paid/completed/printed.
	 */
	public function test_build_includes_order_date_sections(): void {
		$order   = wc_get_order( OrderHelper::create_order() );
		$payload = $this->builder->build( $order, 'live' );

		$this->assertArrayHasKey( 'order', $payload );
		$this->assertSame( (string) $order->get_order_number(), $payload['order']['number'] );
		$this->assertSame( (string) $order->get_currency(), $payload['order']['currency'] );
		$this->assertSame( (string) $order->get_customer_note(), $payload['order']['customer_note'] );

		foreach ( array( 'created', 'paid', 'completed', 'printed' ) as $field ) {
			$this->assertArrayHasKey( $field, $payload['order'] );
			$this->assertArrayHasKey( 'datetime_full', $payload['order'][ $field ] );
			$this->assertArrayHasKey( 'date_ymd', $payload['order'][ $field ] );
			$this->assertArrayHasKey( 'weekday_short', $payload['order'][ $field ] );
		}

		$this->assertNotSame( '', $payload['order']['created']['datetime'] );
	}

	/**
	 * Test missing paid and completed dates return blank display fields.
	 */
	public function test_build_blanks_missing_paid_and_completed_dates(): void {
		$order = wc_create_order();
		$order->set_currency( 'USD' );
		$order->set_customer_note( 'No payment yet' );
		$order->save();

		$payload = $this->builder->build( $order, 'live' );

		$this->assertSame( '', $payload['order']['paid']['datetime'] );
		$this->assertSame( '', $payload['order']['paid']['date_long'] );
		$this->assertSame( '', $payload['order']['completed']['datetime'] );
		$this->assertSame( '', $payload['order']['completed']['weekday_long'] );
	}

	/**
	 * Test order.printed is populated at render time even when paid/completed are blank.
	 */
	public function test_build_order_printed_is_render_time(): void {
		$order = wc_create_order();
		$order->set_currency( 'USD' );
		$order->save();

		$payload = $this->builder->build( $order, 'live' );

		// Printed has data despite the order having no paid/completed dates,
		// proving it's render-time rather than derived from order metadata.
		$this->assertArrayHasKey( 'printed', $payload['order'] );
		$this->assertNotSame( '', $payload['order']['printed']['datetime'] );
		$this->assertNotSame( '', $payload['order']['printed']['date_ymd'] );
		$this->assertSame( '', $payload['order']['paid']['datetime'] );
		$this->assertSame( '', $payload['order']['completed']['datetime'] );
	}

	/**
	 * Build an order with a non-zero total and a given status — WC's
	 * needs_payment() requires both `total > 0` and a valid status, so the
	 * empty-order helper isn't enough to exercise the new field.
	 *
	 * @param string $status WC order status (e.g. 'pending', 'completed').
	 *
	 * @return \WC_Order
	 */
	private function create_order_with_total( string $status ): \WC_Order {
		$product = new \WC_Product_Simple();
		$product->set_name( 'Test Product' );
		$product->set_regular_price( '12.00' );
		$product->save();

		$order = wc_create_order();
		$order->add_product( $product, 1 );
		$order->calculate_totals();
		$order->set_status( $status );
		$order->save();

		return $order;
	}

	/**
	 * Test order.needs_payment is true when the order is in a status that needs payment.
	 */
	public function test_build_order_needs_payment_is_true_for_pending_order(): void {
		$order = $this->create_order_with_total( 'pending' );

		$payload = $this->builder->build( $order, 'live' );

		$this->assertArrayHasKey( 'needs_payment', $payload['order'] );
		$this->assertTrue( $payload['order']['needs_payment'] );
	}

	/**
	 * Test order.needs_payment is false when the order is in a status that does not need payment.
	 */
	public function test_build_order_needs_payment_is_false_for_completed_order(): void {
		$order = $this->create_order_with_total( 'completed' );

		$payload = $this->builder->build( $order, 'live' );

		$this->assertArrayHasKey( 'needs_payment', $payload['order'] );
		$this->assertFalse( $payload['order']['needs_payment'] );
	}

	/**
	 * Test order.payment_url is the WC order-pay URL and is populated regardless of status.
	 */
	public function test_build_order_payment_url_is_wc_checkout_payment_url(): void {
		$order = $this->create_order_with_total( 'pending' );

		$payload = $this->builder->build( $order, 'live' );

		$this->assertArrayHasKey( 'payment_url', $payload['order'] );
		$this->assertSame( $order->get_checkout_payment_url(), $payload['order']['payment_url'] );
		// The order-pay endpoint always tacks on the pay_for_order flag and the
		// order's payment key — without these the WC checkout-pay handler 404s.
		$this->assertStringContainsString( 'pay_for_order=true', $payload['order']['payment_url'] );
		$this->assertStringContainsString( 'key=' . $order->get_order_key(), $payload['order']['payment_url'] );
	}

	/**
	 * Test legacy string opening hours remain available in live receipt payloads.
	 */
	public function test_build_preserves_legacy_string_opening_hours_without_notes_getter(): void {
		$order        = OrderHelper::create_order();
		$legacy_hours = 'Mon-Fri 09:00-17:00';

		$store_filter = static function () use ( $legacy_hours ) {
			return new class( $legacy_hours ) {
				/** Fixture value.
				 *
				 * @var string
				 */
				private string $legacy_hours;

				/**
				 * Initialize the store fixture.
				 *
				 * @param string $legacy_hours Fixture value.
				 */
				public function __construct( string $legacy_hours ) {
					// phpcs:ignore PHPCompatibility.FunctionDeclarations.NewClosure.ThisFoundInStatic -- $this belongs to the anonymous class, not its enclosing static factory.
					$this->legacy_hours = $legacy_hours;
				}

				/** Return the fixture opening hours. */
				public function get_opening_hours(): string {
					// phpcs:ignore PHPCompatibility.FunctionDeclarations.NewClosure.ThisFoundInStatic -- $this belongs to the anonymous class, not its enclosing static factory.
					return $this->legacy_hours;
				}

				/** Return the fixture personal notes. */
				public function get_personal_notes(): string {
					return '';
				}

				/** Return the fixture policies and conditions. */
				public function get_policies_and_conditions(): string {
					return '';
				}

				/** Return the fixture footer imprint. */
				public function get_footer_imprint(): string {
					return '';
				}
			};
		};

		try {
			add_filter( 'wcpos_get_store', $store_filter );

			$payload = $this->builder->build( $order, 'live' );
			$store   = $payload['store'];

			$this->assertSame( $legacy_hours, $store['opening_hours'] );
			$this->assertNull( $store['opening_hours_vertical'] );
			$this->assertNull( $store['opening_hours_inline'] );
			$this->assertNull( $store['opening_hours_notes'] );
		} finally {
			remove_filter( 'wcpos_get_store', $store_filter );
		}
	}

	/**
	 * Test site logo fallback is exposed when not explicitly disabled.
	 */
	public function test_build_uses_site_logo_when_available_and_not_opted_out(): void {
		$order    = OrderHelper::create_order();
		$store_id = $this->factory->post->create();
		$logo_url = 'https://example.com/site-logo.png';
		$logo_id  = 987654;

		$image_downsize_filter = static function ( $out, $id ) use ( $logo_id, $logo_url ) {
			if ( $logo_id !== (int) $id ) {
				return $out;
			}

			return array( $logo_url, 320, 120, true );
		};

		$store_filter = static function () use ( $store_id ) {
			return new class( $store_id ) {
				/** Fixture value.
				 *
				 * @var int
				 */
				private int $id;

				/**
				 * Initialize the store fixture.
				 *
				 * @param int $id Fixture value.
				 */
				public function __construct( int $id ) {
					// phpcs:ignore PHPCompatibility.FunctionDeclarations.NewClosure.ThisFoundInStatic -- $this belongs to the anonymous class, not its enclosing static factory.
					$this->id = $id;
				}

				/** Return the fixture id. */
				public function get_id(): int {
					// phpcs:ignore PHPCompatibility.FunctionDeclarations.NewClosure.ThisFoundInStatic -- $this belongs to the anonymous class, not its enclosing static factory.
					return $this->id;
				}

				/**
				 * Return the fixture logo image src.
				 *
				 * @param string $size Requested image size.
				 */
				public function get_logo_image_src( $size = 'full' ) {
					return false;
				}

				/** Return the fixture opening hours. */
				public function get_opening_hours(): array {
					return array();
				}

				/** Return the fixture personal notes. */
				public function get_personal_notes(): string {
					return '';
				}

				/** Return the fixture policies and conditions. */
				public function get_policies_and_conditions(): string {
					return '';
				}

				/** Return the fixture footer imprint. */
				public function get_footer_imprint(): string {
					return '';
				}
			};
		};

		try {
			set_theme_mod( 'custom_logo', $logo_id );
			add_filter( 'image_downsize', $image_downsize_filter, 10, 3 );
			add_filter( 'wcpos_get_store', $store_filter );

			$payload = $this->builder->build( $order, 'live' );
			$this->assertSame( $logo_url, $payload['store']['logo'] );
		} finally {
			remove_filter( 'wcpos_get_store', $store_filter );
			remove_filter( 'image_downsize', $image_downsize_filter, 10 );
			remove_theme_mod( 'custom_logo' );
		}
	}

	/**
	 * Test site logo fallback is hidden when store opts out.
	 */
	public function test_build_hides_site_logo_when_store_opts_out(): void {
		$order    = OrderHelper::create_order();
		$store_id = $this->factory->post->create();
		$logo_url = 'https://example.com/site-logo-optout.png';
		$logo_id  = 987655;

		update_post_meta( $store_id, '_use_site_logo', 'no' );

		$image_downsize_filter = static function ( $out, $id ) use ( $logo_id, $logo_url ) {
			if ( $logo_id !== (int) $id ) {
				return $out;
			}

			return array( $logo_url, 320, 120, true );
		};

		$store_filter = static function () use ( $store_id ) {
			return new class( $store_id ) {
				/** Fixture value.
				 *
				 * @var int
				 */
				private int $id;

				/**
				 * Initialize the store fixture.
				 *
				 * @param int $id Fixture value.
				 */
				public function __construct( int $id ) {
					// phpcs:ignore PHPCompatibility.FunctionDeclarations.NewClosure.ThisFoundInStatic -- $this belongs to the anonymous class, not its enclosing static factory.
					$this->id = $id;
				}

				/** Return the fixture id. */
				public function get_id(): int {
					// phpcs:ignore PHPCompatibility.FunctionDeclarations.NewClosure.ThisFoundInStatic -- $this belongs to the anonymous class, not its enclosing static factory.
					return $this->id;
				}

				/**
				 * Return the fixture logo image src.
				 *
				 * @param string $size Requested image size.
				 */
				public function get_logo_image_src( $size = 'full' ) {
					return false;
				}

				/** Return the fixture opening hours. */
				public function get_opening_hours(): array {
					return array();
				}

				/** Return the fixture personal notes. */
				public function get_personal_notes(): string {
					return '';
				}

				/** Return the fixture policies and conditions. */
				public function get_policies_and_conditions(): string {
					return '';
				}

				/** Return the fixture footer imprint. */
				public function get_footer_imprint(): string {
					return '';
				}
			};
		};

		try {
			set_theme_mod( 'custom_logo', $logo_id );
			add_filter( 'image_downsize', $image_downsize_filter, 10, 3 );
			add_filter( 'wcpos_get_store', $store_filter );

			$payload = $this->builder->build( $order, 'live' );
			$this->assertNull( $payload['store']['logo'] );
		} finally {
			remove_filter( 'wcpos_get_store', $store_filter );
			remove_filter( 'image_downsize', $image_downsize_filter, 10 );
			remove_theme_mod( 'custom_logo' );
		}
	}

	/**
	 * Test store block includes tax_ids array sourced from WCPOS general settings.
	 */
	public function test_store_block_includes_tax_ids_array_from_settings(): void {
		update_option(
			'woocommerce_pos_settings_general',
			array(
				'store_tax_ids' => array(
					array(
						'type'    => 'eu_vat',
						'value'   => 'DE123456789',
						'country' => 'DE',
					),
				),
			)
		);
		$order   = OrderHelper::create_order();
		$payload = $this->builder->build( $order, 'live' );

		$this->assertArrayHasKey( 'tax_ids', $payload['store'] );
		$this->assertCount( 1, $payload['store']['tax_ids'] );
		$this->assertSame( 'eu_vat', $payload['store']['tax_ids'][0]['type'] );
		$this->assertSame( 'DE123456789', $payload['store']['tax_ids'][0]['value'] );
		$this->assertSame( 'DE', $payload['store']['tax_ids'][0]['country'] );
		$this->assertSame( 'VAT ID', $payload['store']['tax_ids'][0]['label'] );

		$this->assertArrayNotHasKey( 'tax_id', $payload['store'] );
	}

	/**
	 * Test store block emits empty tax_ids when settings are blank.
	 */
	public function test_store_block_emits_empty_tax_ids_when_settings_blank(): void {
		delete_option( 'woocommerce_pos_settings_general' );
		$order   = OrderHelper::create_order();
		$payload = $this->builder->build( $order, 'live' );

		$this->assertSame( array(), $payload['store']['tax_ids'] );
		$this->assertArrayNotHasKey( 'tax_id', $payload['store'] );
	}

	/**
	 * Test explicit store logo is preserved when site logo is disabled.
	 */
	public function test_build_preserves_explicit_logo_when_site_logo_is_disabled(): void {
		$order         = OrderHelper::create_order();
		$store_id      = $this->factory->post->create();
		$logo_url      = 'https://example.com/store-logo.png';
		$logo_id       = $this->factory->post->create(
			array(
				'post_type' => 'attachment',
			)
		);
		$site_logo_url = 'https://example.com/site-logo-disabled.png';
		$site_logo_id  = $this->factory->post->create(
			array(
				'post_type' => 'attachment',
			)
		);

		update_post_meta( $store_id, '_use_site_logo', 'no' );
		update_post_meta( $store_id, '_thumbnail_id', $logo_id );

		$image_downsize_filter = static function ( $out, $id ) use ( $logo_id, $logo_url, $site_logo_id, $site_logo_url ) {
			if ( $logo_id === (int) $id ) {
				return array( $logo_url, 320, 120, true );
			}

			if ( $site_logo_id !== (int) $id ) {
				return $out;
			}

			return array( $site_logo_url, 320, 120, true );
		};

		$store_filter = static function () use ( $store_id ) {
			return new class( $store_id ) {
				/** Fixture value.
				 *
				 * @var int
				 */
				private int $id;

				/**
				 * Initialize the store fixture.
				 *
				 * @param int $id Fixture value.
				 */
				public function __construct( int $id ) {
					// phpcs:ignore PHPCompatibility.FunctionDeclarations.NewClosure.ThisFoundInStatic -- $this belongs to the anonymous class, not its enclosing static factory.
					$this->id = $id;
				}

				/** Return the fixture id. */
				public function get_id(): int {
					// phpcs:ignore PHPCompatibility.FunctionDeclarations.NewClosure.ThisFoundInStatic -- $this belongs to the anonymous class, not its enclosing static factory.
					return $this->id;
				}

				/**
				 * Return the fixture logo image src.
				 *
				 * @param string $size Requested image size.
				 */
				public function get_logo_image_src( $size = 'full' ) {
					return false;
				}

				/** Return the fixture opening hours. */
				public function get_opening_hours(): array {
					return array();
				}

				/** Return the fixture personal notes. */
				public function get_personal_notes(): string {
					return '';
				}

				/** Return the fixture policies and conditions. */
				public function get_policies_and_conditions(): string {
					return '';
				}

				/** Return the fixture footer imprint. */
				public function get_footer_imprint(): string {
					return '';
				}
			};
		};

		try {
			set_theme_mod( 'custom_logo', $site_logo_id );
			add_filter( 'image_downsize', $image_downsize_filter, 10, 3 );
			add_filter( 'wcpos_get_store', $store_filter );

			$payload = $this->builder->build( $order, 'live' );
			$this->assertSame( $logo_url, $payload['store']['logo'] );
		} finally {
			remove_filter( 'wcpos_get_store', $store_filter );
			remove_filter( 'image_downsize', $image_downsize_filter, 10 );
			remove_theme_mod( 'custom_logo' );
		}
	}

	/**
	 * Test payments use transaction_id (not deprecated reference) and wire it from the order.
	 */
	public function test_build_payments_use_transaction_id_from_order(): void {
		$order = OrderHelper::create_order();
		$order->set_transaction_id( 'txn_12345' );
		$order->save();

		$payload = $this->builder->build( $order, 'live' );

		$this->assertNotEmpty( $payload['payments'] );
		$payment = $payload['payments'][0];
		$this->assertArrayHasKey( 'transaction_id', $payment );
		$this->assertArrayNotHasKey( 'reference', $payment );
		$this->assertSame( 'txn_12345', $payment['transaction_id'] );
	}

	/**
	 * Test tax summary entries include the compound flag.
	 */
	public function test_build_tax_summary_includes_compound_flag(): void {
		$order   = $this->create_taxed_order( 'itemized', 'no' );
		$payload = $this->builder->build( $order, 'live' );

		$this->assertNotEmpty( $payload['tax_summary'] );
		foreach ( $payload['tax_summary'] as $row ) {
			$this->assertArrayHasKey( 'compound', $row );
			$this->assertIsBool( $row['compound'] );
		}
	}

	/**
	 * Test line tax rows expose a human-readable label and numeric rate when WC_Tax can resolve them.
	 */
	public function test_build_line_taxes_resolve_label_and_rate(): void {
		$order   = $this->create_taxed_order( 'itemized', 'no' );
		$payload = $this->builder->build( $order, 'live' );

		$this->assertNotEmpty( $payload['lines'] );
		$line = $payload['lines'][0];
		$this->assertNotEmpty( $line['taxes'] );
		$tax = $line['taxes'][0];
		$this->assertSame( 'US Tax', $tax['label'] );
		$this->assertNotNull( $tax['rate'] );
		$this->assertEqualsWithDelta( 10.0, (float) $tax['rate'], 0.001 );
	}

	/**
	 * Test line tax rows keep the label and rate charged before a rate rename.
	 */
	public function test_build_line_taxes_keep_charged_label_after_rate_renamed(): void {
		// Arrange.
		$order   = $this->create_taxed_order();
		$rate_id = array_values( $order->get_items( 'tax' ) )[0]->get_rate_id();
		\WC_Tax::_update_tax_rate(
			$rate_id,
			array(
				'tax_rate_name' => 'City Tax',
				'tax_rate'      => '0.0000',
			)
		);

		// Act.
		$payload = $this->builder->build( wc_get_order( $order->get_id() ), 'live' );

		// Assert.
		$this->assertSame( 'US Tax', $payload['lines'][0]['taxes'][0]['label'] );
		$this->assertEqualsWithDelta( 10.0, $payload['lines'][0]['taxes'][0]['rate'], 0.001 );
		\WC_Tax::_delete_tax_rate( $rate_id );
	}

	/**
	 * Test refund line tax rows keep the parent's charged label and rate after a rate rename.
	 */
	public function test_build_refund_line_taxes_keep_charged_label_after_rate_renamed(): void {
		// Arrange.
		$order   = $this->create_taxed_order();
		$rate_id = array_values( $order->get_items( 'tax' ) )[0]->get_rate_id();
		\WC_Tax::_update_tax_rate(
			$rate_id,
			array(
				'tax_rate_name' => 'City Tax',
				'tax_rate'      => '0.0000',
			)
		);
		$line_item    = array_values( $order->get_items() )[0];
		$line_item_id = $line_item->get_id();
		$line_taxes   = $line_item->get_taxes();
		$refund       = wc_create_refund(
			array(
				'amount'     => '12.10',
				'reason'     => 'Customer changed mind',
				'order_id'   => $order->get_id(),
				'line_items' => array(
					$line_item_id => array(
						'qty'          => 1,
						'refund_total' => 11.00,
						'refund_tax'   => $line_taxes['total'],
					),
				),
			)
		);
		// WooCommerce caches rate rows for the request, so this refund's tax item still has the old label.
		// In production, the refund is made in a later request and stores the renamed row.
		// Write that renamed row into the fixture.
		foreach ( $refund->get_items( 'tax' ) as $tax_item ) {
			$tax_item->set_label( 'City Tax' );
			$tax_item->set_rate_percent( 0.0 );
			$tax_item->save();
		}

		$this->assertSame(
			'City Tax',
			array_values( wc_get_order( $refund->get_id() )->get_items( 'tax' ) )[0]->get_label()
		);

		// Act.
		$payload = $this->builder->build( wc_get_order( $order->get_id() ), 'live' );

		// Assert.
		$this->assertSame( 'US Tax', $payload['refunds'][0]['lines'][0]['taxes'][0]['label'] );
		$this->assertEqualsWithDelta( 10.0, $payload['refunds'][0]['lines'][0]['taxes'][0]['rate'], 0.001 );
		\WC_Tax::_delete_tax_rate( $rate_id );
	}

	/**
	 * Test line tax rows use the current rate when the order has no stored tax item.
	 */
	public function test_build_line_taxes_fall_back_to_rate_row_without_stored_tax_item(): void {
		// Arrange.
		$order   = $this->create_taxed_order();
		$rate_id = array_values( $order->get_items( 'tax' ) )[0]->get_rate_id();
		$order->remove_order_items( 'tax' );
		$order->save();
		\WC_Tax::_update_tax_rate(
			$rate_id,
			array(
				'tax_rate_name' => 'City Tax',
				'tax_rate'      => '0.0000',
			)
		);

		// Act.
		$payload = $this->builder->build( wc_get_order( $order->get_id() ), 'live' );

		// Assert.
		$this->assertSame( 'City Tax', $payload['lines'][0]['taxes'][0]['label'] );
		$this->assertEqualsWithDelta( 0.0, $payload['lines'][0]['taxes'][0]['rate'], 0.001 );
		\WC_Tax::_delete_tax_rate( $rate_id );
	}

	/**
	 * Test discounts emit one row per coupon code instead of a single synthetic row.
	 */
	public function test_build_emits_per_coupon_discount_rows(): void {
		$product = new \WC_Product_Simple();
		$product->set_name( 'Item' );
		$product->set_regular_price( '50.00' );
		$product->save();

		$coupon_a = new \WC_Coupon();
		$coupon_a->set_code( 'CODE_A' );
		$coupon_a->set_amount( 5 );
		$coupon_a->set_discount_type( 'fixed_cart' );
		$coupon_a->set_description( 'Band discount 25–75' );
		$coupon_a->save();

		$coupon_b = new \WC_Coupon();
		$coupon_b->set_code( 'CODE_B' );
		$coupon_b->set_amount( 10 );
		$coupon_b->set_discount_type( 'fixed_cart' );
		$coupon_b->save();

		$coupon_c = new \WC_Coupon();
		$coupon_c->set_code( 'CODE_C' );
		$coupon_c->set_amount( 7 );
		$coupon_c->set_discount_type( 'fixed_cart' );
		$coupon_c->set_description( 'CODE_C' );
		$coupon_c->save();

		$order = wc_create_order();
		$order->add_product( $product, 1 );
		$order->apply_coupon( 'CODE_A' );
		$order->apply_coupon( 'CODE_B' );
		$order->apply_coupon( 'CODE_C' );
		$order->calculate_totals();
		$order->save();

		$payload = $this->builder->build( $order, 'live' );

		$this->assertCount( 3, $payload['discounts'] );
		foreach ( $payload['discounts'] as $discount ) {
			$this->assertArrayHasKey( 'code', $discount );
			$this->assertArrayHasKey( 'discount_type', $discount );
			$this->assertSame( '', $discount['cashier_label'] );
			$this->assertArrayNotHasKey( 'codes', $discount );
		}

		$discounts_by_code = array_column( $payload['discounts'], null, 'code' );
		$this->assertArrayHasKey( wc_format_coupon_code( 'CODE_A' ), $discounts_by_code );
		$this->assertArrayHasKey( wc_format_coupon_code( 'CODE_B' ), $discounts_by_code );
		$this->assertArrayHasKey( wc_format_coupon_code( 'CODE_C' ), $discounts_by_code );
		$this->assertSame( 'Band discount 25–75', $discounts_by_code[ wc_format_coupon_code( 'CODE_A' ) ]['label'] );
		$this->assertSame( wc_format_coupon_code( 'CODE_B' ), $discounts_by_code[ wc_format_coupon_code( 'CODE_B' ) ]['label'] );
		$this->assertSame( wc_format_coupon_code( 'CODE_C' ), $discounts_by_code[ wc_format_coupon_code( 'CODE_C' ) ]['label'] );
	}

	/**
	 * Test discount rows expose the WooCommerce coupon type, or an empty string once the coupon is gone.
	 */
	public function test_build_exposes_discount_type_per_coupon_row(): void {
		$product = new \WC_Product_Simple();
		$product->set_name( 'Item' );
		$product->set_regular_price( '50.00' );
		$product->save();

		$fixed = new \WC_Coupon();
		$fixed->set_code( 'FIXED5' );
		$fixed->set_amount( 5 );
		$fixed->set_discount_type( 'fixed_cart' );
		$fixed->save();

		$percent = new \WC_Coupon();
		$percent->set_code( 'TEN_PERCENT' );
		$percent->set_amount( 10 );
		$percent->set_discount_type( 'percent' );
		$percent->save();

		$deleted = new \WC_Coupon();
		$deleted->set_code( 'GONE' );
		$deleted->set_amount( 1 );
		$deleted->set_discount_type( 'fixed_cart' );
		$deleted->save();

		$order = wc_create_order();
		$order->add_product( $product, 1 );
		$order->apply_coupon( 'FIXED5' );
		$order->apply_coupon( 'TEN_PERCENT' );
		$order->apply_coupon( 'GONE' );
		$order->calculate_totals();
		$order->save();

		$deleted->delete( true );

		$payload           = $this->builder->build( $order, 'live' );
		$discounts_by_code = array_column( $payload['discounts'], null, 'code' );

		$this->assertSame( 'fixed_cart', $discounts_by_code[ wc_format_coupon_code( 'FIXED5' ) ]['discount_type'] );
		$this->assertSame( 'percent', $discounts_by_code[ wc_format_coupon_code( 'TEN_PERCENT' ) ]['discount_type'] );
		$this->assertSame( '', $discounts_by_code[ wc_format_coupon_code( 'GONE' ) ]['discount_type'] );
		$this->assertSame( wc_format_coupon_code( 'GONE' ), $discounts_by_code[ wc_format_coupon_code( 'GONE' ) ]['label'] );
	}

	/**
	 * Virtual fixed-cart discounts have a human label without a shop_coupon post.
	 */
	public function test_build_virtual_fixed_cart_discount_has_type_and_label(): void {
		$order = wc_create_order();
		$item = new \WC_Order_Item_Coupon();
		$item->set_code( 'pos-discount' );
		$item->add_meta_data(
			'_wcpos_quick_discount',
			array(
				'discount_type' => 'fixed_cart',
				'amount' => '10',
			)
		);
		$order->add_item( $item );
		$order->save();

		$payload = $this->builder->build( $order, 'live' );

		$this->assertSame( 'fixed_cart', $payload['discounts'][0]['discount_type'] );
		$this->assertSame( 'Discount', $payload['discounts'][0]['label'] );
		$this->assertSame( '', $payload['discounts'][0]['cashier_label'] );
	}

	/**
	 * Ruled 2026-12-23: a discount recorded for a coupon the store refused reads "Discount (save10)", a discount naming the code,
	 * printed alone as a store-built row: never the coupon's own row. An ordinary quick discount and a real coupon keep their rows.
	 */
	public function test_build_names_the_refused_coupon_on_its_recorded_discount_row(): void {
		$product = new \WC_Product_Simple();
		$product->set_regular_price( '50.00' );
		$product->save();
		$real = new \WC_Coupon();
		$real->set_code( 'valid5' );
		$real->set_amount( 5 );
		$real->set_discount_type( 'fixed_cart' );
		$real->save();

		$order = wc_create_order();
		$order->add_product( $product, 1 );
		$named = array( 'code' => 'save10', 'reason' => 'Coupon "save10" has expired.' ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
		$rows  = array(
			'pos-discount'   => array( $named, array() ),
			'pos-discount-2' => array( null, array() ),
			// A cashier label the till set on the row is printed alone, as for any labelled discount.
			'pos-discount-3' => array( $named, array( 'label' => 'Staff' ) ),
		);
		foreach ( $rows as $code => list( $refused, $label ) ) {
			$item = new \WC_Order_Item_Coupon();
			$item->set_props( array( 'code' => $code, 'discount' => '1.6' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
			$item->add_meta_data( '_wcpos_quick_discount', array( 'discount_type' => 'fixed_cart', 'amount' => '1.6' ) + $label ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
			if ( $refused ) {
				$item->add_meta_data( '_wcpos_refused_coupon', $refused );
			}
			$order->add_item( $item );
		}
		$order->apply_coupon( 'valid5' );
		$order->save();

		$payload = $this->builder->build( $order, 'live' );
		$this->assertIsArray( $payload['cashier'] ); // The rows never overwrite the order's cashier.
		$this->assertArrayHasKey( 'id', $payload['cashier'] );
		$rows = array();
		foreach ( $payload['discounts'] as $row ) {
			$rows[] = array( $row['label'], $row['code'], $row['discount_type'], $row['cashier_label'] );
		}

		$this->assertSame(
			array(
				array( 'Discount (save10)', 'pos-discount', 'fixed_cart', 'Discount (save10)' ),
				array( 'Discount', 'pos-discount-2', 'fixed_cart', '' ),
				array( 'Staff', 'pos-discount-3', 'fixed_cart', 'Staff' ),
				array( 'valid5', 'valid5', 'fixed_cart', '' ),
			),
			$rows
		);
	}

	public function test_build_labelled_fixed_discount_exposes_cashier_label(): void {
		$order = wc_create_order();
		$item = new \WC_Order_Item_Coupon();
		$item->set_code( 'pos-discount' );
		$item->add_meta_data( '_wcpos_quick_discount', array( 'discount_type' => 'fixed_cart', 'amount' => '10', 'label' => 'Staff discount' ) );
		$order->add_item( $item );
		$order->save();

		$payload = $this->builder->build( $order, 'live' );
		$this->assertSame( 'Staff discount', $payload['discounts'][0]['cashier_label'] );
	}

	public function test_build_labelled_percent_discount_includes_rate_in_cashier_label(): void {
		$order = wc_create_order();
		$item = new \WC_Order_Item_Coupon();
		$item->set_code( 'pos-discount' );
		$item->add_meta_data( '_wcpos_quick_discount', array( 'discount_type' => 'percent', 'amount' => '10', 'label' => 'Staff discount' ) );
		$order->add_item( $item );
		$order->save();

		$payload = $this->builder->build( $order, 'live' );
		$this->assertSame( 'Staff discount (10%)', $payload['discounts'][0]['cashier_label'] );
		$this->assertSame( $payload['discounts'][0]['label'], $payload['discounts'][0]['cashier_label'] );
	}

	public function test_build_virtual_discounts_use_cashier_label(): void {
		// Arrange
		$order = wc_create_order();
		$discounts = array(
			'pos-discount' => array( 'fixed_cart', '10' ),
			'pos-discount-2' => array( 'percent', '12.50' ),
		);
		foreach ( $discounts as $code => list( $type, $amount ) ) {
			$item = new \WC_Order_Item_Coupon();
			$item->set_code( $code );
			$item->add_meta_data( '_wcpos_quick_discount', array( 'discount_type' => $type, 'amount' => $amount, 'label' => 'Staff' ) );
			$order->add_item( $item );
		}
		$order->save();

		// Act
		$payload = $this->builder->build( $order, 'live' );

		// Assert
		$labels = array_column( $payload['discounts'], 'label', 'code' );
		$this->assertSame( 'Staff', $labels['pos-discount'] );
		$this->assertSame( 'Staff (12.5%)', $labels['pos-discount-2'] );
	}

	/**
	 * Virtual percent labels trim decimal zeroes, retaining the coupon type.
	 */
	public function test_build_virtual_percent_discount_has_trimmed_label(): void {
		$order = wc_create_order();
		$item = new \WC_Order_Item_Coupon();
		$item->set_code( 'pos-discount' );
		$item->add_meta_data(
			'_wcpos_quick_discount',
			array(
				'discount_type' => 'percent',
				'amount' => '10.00',
			)
		);
		$order->add_item( $item );
		$order->save();

		$payload = $this->builder->build( $order, 'live' );

		$this->assertSame( 'percent', $payload['discounts'][0]['discount_type'] );
		$this->assertSame( 'Discount (10%)', $payload['discounts'][0]['label'] );
	}

	/**
	 * Persisted quick-discount intent wins over a later store coupon's label and type.
	 */
	public function test_build_quick_discount_intent_precedes_store_coupon_description(): void {
		$order = wc_create_order();
		$item = new \WC_Order_Item_Coupon();
		$item->set_code( 'pos-discount' );
		$item->add_meta_data(
			'_wcpos_quick_discount',
			array(
				'discount_type' => 'percent',
				'amount' => '10',
			)
		);
		$order->add_item( $item );
		$order->save();
		$real = new \WC_Coupon();
		$real->set_code( 'pos-discount' );
		$real->set_discount_type( 'fixed_cart' );
		$real->set_amount( '50' );
		$real->set_description( 'Later store promotion' );
		$real->save();
		try {
			$payload = $this->builder->build( $order, 'live' );
			$this->assertSame( 'Discount (10%)', $payload['discounts'][0]['label'] );
			$this->assertSame( 'percent', $payload['discounts'][0]['discount_type'] );
		} finally {
			$real->delete( true );
		}
	}

	/**
	 * Test extensions can reshape the receipt payload through wcpos_receipt_data.
	 */
	public function test_build_applies_receipt_data_filter_with_order_and_mode(): void {
		$product = new \WC_Product_Simple();
		$product->set_name( 'Item' );
		$product->set_regular_price( '50.00' );
		$product->save();

		$coupon = new \WC_Coupon();
		$coupon->set_code( 'FIXED5' );
		$coupon->set_amount( 5 );
		$coupon->set_discount_type( 'fixed_cart' );
		$coupon->save();

		$order = wc_create_order();
		$order->add_product( $product, 1 );
		$order->apply_coupon( 'FIXED5' );
		$order->calculate_totals();
		$order->save();

		$seen   = array();
		$filter = static function ( array $data, $filtered_order, string $mode ) use ( &$seen ): array {
			$seen = array(
				'order_id' => $filtered_order->get_id(),
				'mode'     => $mode,
			);
			$data['discounts'][0]['gift_card'] = true;
			$data['discounts'][0]['label']     = 'Gift Card';

			return $data;
		};

		add_filter( 'wcpos_receipt_data', $filter, 10, 3 );
		try {
			$payload = $this->builder->build( $order, 'fiscal' );
		} finally {
			remove_filter( 'wcpos_receipt_data', $filter, 10 );
		}

		$this->assertSame(
			array(
				'order_id' => $order->get_id(),
				'mode'     => 'fiscal',
			),
			$seen
		);
		$this->assertTrue( $payload['discounts'][0]['gift_card'] );
		$this->assertSame( 'Gift Card', $payload['discounts'][0]['label'] );
		$this->assertSame( 'fixed_cart', $payload['discounts'][0]['discount_type'] );
	}

	/**
	 * Test shipping emits one row per shipping method, with method_id, taxes and meta.
	 */
	public function test_build_emits_per_shipping_method_rows(): void {
		$product = new \WC_Product_Simple();
		$product->set_name( 'Shippable' );
		$product->set_regular_price( '20.00' );
		$product->save();

		$order = wc_create_order();
		$order->add_product( $product, 1 );

		$ship_a = new \WC_Order_Item_Shipping();
		$ship_a->set_method_title( 'Standard' );
		$ship_a->set_method_id( 'flat_rate' );
		$ship_a->set_total( 5 );
		$order->add_item( $ship_a );

		$ship_b = new \WC_Order_Item_Shipping();
		$ship_b->set_method_title( 'Express' );
		$ship_b->set_method_id( 'flat_rate' );
		$ship_b->set_total( 12 );
		$order->add_item( $ship_b );

		$order->calculate_totals();
		$order->save();

		$payload = $this->builder->build( $order, 'live' );

		$this->assertCount( 2, $payload['shipping'] );
		$labels = array_column( $payload['shipping'], 'label' );
		$this->assertContains( 'Standard', $labels );
		$this->assertContains( 'Express', $labels );
		foreach ( $payload['shipping'] as $row ) {
			$this->assertArrayHasKey( 'method_id', $row );
			$this->assertArrayHasKey( 'taxes', $row );
			$this->assertArrayHasKey( 'meta', $row );
		}
	}

	/**
	 * Test fees emit meta and taxes alongside the totals.
	 */
	public function test_build_fees_emit_meta_and_taxes(): void {
		$product = new \WC_Product_Simple();
		$product->set_name( 'Item' );
		$product->set_regular_price( '20.00' );
		$product->save();

		$order = wc_create_order();
		$order->add_product( $product, 1 );

		$fee = new \WC_Order_Item_Fee();
		$fee->set_name( 'Service Fee' );
		$fee->set_amount( '3.00' );
		$fee->set_total( '3.00' );
		$order->add_item( $fee );

		$order->calculate_totals();
		$order->save();

		$payload = $this->builder->build( $order, 'live' );

		$this->assertCount( 1, $payload['fees'] );
		$this->assertArrayHasKey( 'meta', $payload['fees'][0] );
		$this->assertArrayHasKey( 'taxes', $payload['fees'][0] );
		$this->assertIsArray( $payload['fees'][0]['meta'] );
		$this->assertIsArray( $payload['fees'][0]['taxes'] );
	}

	/**
	 * Test refunds[] block is emitted with line items and amounts.
	 */
	public function test_build_includes_refunds_block_with_line_items(): void {
		$order = $this->create_taxed_order();

		$line_item    = array_values( $order->get_items() )[0];
		$line_item_id = $line_item->get_id();
		$line_taxes   = $line_item->get_taxes();

		wc_create_refund(
			array(
				'amount'     => '12.10',
				'reason'     => 'Customer changed mind',
				'order_id'   => $order->get_id(),
				'line_items' => array(
					$line_item_id => array(
						'qty'          => 1,
						'refund_total' => 11.00,
						'refund_tax'   => $line_taxes['total'],
					),
				),
			)
		);

		$payload = $this->builder->build( wc_get_order( $order->get_id() ), 'live' );

		$this->assertNotEmpty( $payload['refunds'] );
		$refund = $payload['refunds'][0];
		$this->assertArrayHasKey( 'id', $refund );
		$this->assertArrayHasKey( 'amount', $refund );
		$this->assertArrayHasKey( 'reason', $refund );
		$this->assertArrayHasKey( 'lines', $refund );
		$this->assertSame( 'Customer changed mind', $refund['reason'] );
		$this->assertEqualsWithDelta( 12.10, (float) $refund['amount'], 0.001 );
		$this->assertNotEmpty( $refund['lines'] );
		$this->assertEqualsWithDelta( 1.0, (float) $refund['lines'][0]['qty'], 0.001 );

		// Schema v1.4.0: per-line tax sides + taxes[] passthrough.
		$this->assertArrayHasKey( 'total_incl', $refund['lines'][0] );
		$this->assertArrayHasKey( 'total_excl', $refund['lines'][0] );
		$this->assertArrayHasKey( 'taxes', $refund['lines'][0] );
		$this->assertNotEmpty( $refund['lines'][0]['taxes'] );
		$this->assertEqualsWithDelta( 1.10, (float) $refund['lines'][0]['taxes'][0]['amount'], 0.001 );

		// Schema v1.4.0: refund-level totals.
		$this->assertArrayHasKey( 'subtotal', $refund );
		$this->assertArrayHasKey( 'tax_total', $refund );
		$this->assertArrayHasKey( 'shipping_total', $refund );
		$this->assertArrayHasKey( 'shipping_tax', $refund );

		// Schema v1.4.0: refunded fee/shipping arrays exist (may be empty here).
		$this->assertArrayHasKey( 'fees', $refund );
		$this->assertArrayHasKey( 'shipping', $refund );

		// Schema v1.4.0: Pro audit fields exist (empty strings when no Pro meta).
		$this->assertArrayHasKey( 'destination', $refund );
		$this->assertArrayHasKey( 'gateway_id', $refund );
		$this->assertArrayHasKey( 'gateway_title', $refund );
		$this->assertArrayHasKey( 'processing_mode', $refund );
	}

	/**
	 * Test that refunded fee and shipping rows surface in refunds[].fees[] / refunds[].shipping[]
	 * with the new schema v1.4.0 fields (label, total, total_incl, total_excl, taxes, method_id).
	 */
	public function test_build_refund_includes_fee_and_shipping_rows(): void {
		$product = new \WC_Product_Simple();
		$product->set_name( 'Refundable' );
		$product->set_regular_price( '10.00' );
		$product->save();

		$order = wc_create_order();
		$order->add_product( $product, 1 );

		$fee = new \WC_Order_Item_Fee();
		$fee->set_name( 'Booking fee' );
		$fee->set_total( '5.00' );
		$order->add_item( $fee );

		$shipping = new \WC_Order_Item_Shipping();
		$shipping->set_method_title( 'Flat rate' );
		$shipping->set_method_id( 'flat_rate' );
		$shipping->set_total( '3.00' );
		$order->add_item( $shipping );

		$order->calculate_totals();
		$order->save();

		$items       = $order->get_items( array( 'line_item', 'fee', 'shipping' ) );
		$line_id     = 0;
		$fee_id      = 0;
		$shipping_id = 0;
		foreach ( $items as $item ) {
			if ( $item instanceof \WC_Order_Item_Product ) {
				$line_id = $item->get_id();
			} elseif ( $item instanceof \WC_Order_Item_Fee ) {
				$fee_id = $item->get_id();
			} elseif ( $item instanceof \WC_Order_Item_Shipping ) {
				$shipping_id = $item->get_id();
			}
		}

		wc_create_refund(
			array(
				'amount'     => '18.00',
				'order_id'   => $order->get_id(),
				'line_items' => array(
					$line_id     => array(
						'qty'          => 1,
						'refund_total' => 10.00,
						'refund_tax'   => array(),
					),
					$fee_id      => array(
						'refund_total' => 5.00,
						'refund_tax'   => array(),
					),
					$shipping_id => array(
						'refund_total' => 3.00,
						'refund_tax'   => array(),
					),
				),
			)
		);

		$payload = $this->builder->build( wc_get_order( $order->get_id() ), 'live' );
		$refund  = $payload['refunds'][0];

		$this->assertNotEmpty( $refund['fees'] );
		$fee_row = $refund['fees'][0];
		$this->assertSame( 'Booking fee', $fee_row['label'] );
		$this->assertEqualsWithDelta( 5.00, (float) $fee_row['total'], 0.001 );
		$this->assertEqualsWithDelta( 5.00, (float) $fee_row['total_excl'], 0.001 );
		$this->assertEqualsWithDelta( 5.00, (float) $fee_row['total_incl'], 0.001 );
		$this->assertSame( array(), $fee_row['taxes'] );

		$this->assertNotEmpty( $refund['shipping'] );
		$ship_row = $refund['shipping'][0];
		$this->assertSame( 'Flat rate', $ship_row['label'] );
		$this->assertSame( 'flat_rate', $ship_row['method_id'] );
		$this->assertEqualsWithDelta( 3.00, (float) $ship_row['total'], 0.001 );
		$this->assertEqualsWithDelta( 3.00, (float) $ship_row['total_excl'], 0.001 );
		$this->assertEqualsWithDelta( 3.00, (float) $ship_row['total_incl'], 0.001 );
		$this->assertSame( array(), $ship_row['taxes'] );
	}

	/**
	 * Test refund Pro audit meta is surfaced when present on the refund.
	 */
	public function test_build_refunds_include_pro_audit_meta(): void {
		$product = new \WC_Product_Simple();
		$product->set_name( 'Refundable' );
		$product->set_regular_price( '10.00' );
		$product->save();

		$order = wc_create_order();
		$order->add_product( $product, 1 );
		$order->calculate_totals();
		$order->save();

		$line_item    = array_values( $order->get_items() )[0];
		$line_item_id = $line_item->get_id();

		$refund = wc_create_refund(
			array(
				'amount'     => '10.00',
				'order_id'   => $order->get_id(),
				'line_items' => array(
					$line_item_id => array(
						'qty'          => 1,
						'refund_total' => 10.00,
						'refund_tax'   => array(),
					),
				),
			)
		);

		$refund->update_meta_data( '_pos_refund_destination', 'cash' );
		$refund->update_meta_data( '_pos_refund_mode', 'manual' );
		$refund->update_meta_data( '_pos_refund_gateway_id', 'cod' );
		$refund->save();

		$payload     = $this->builder->build( wc_get_order( $order->get_id() ), 'live' );
		$out_refund  = $payload['refunds'][0];

		$this->assertSame( 'cash', $out_refund['destination'] );
		$this->assertSame( 'manual', $out_refund['processing_mode'] );
		$this->assertSame( 'cod', $out_refund['gateway_id'] );
		$this->assertSame( 'Cash on delivery', $out_refund['gateway_title'] );
	}

	/**
	 * Test that a persisted _pos_refund_gateway_title snapshot wins over
	 * the live gateway registry, so historical receipts keep their original
	 * audit value when a gateway is renamed or removed.
	 */
	public function test_build_refunds_prefer_persisted_gateway_title(): void {
		$product = new \WC_Product_Simple();
		$product->set_name( 'Refundable' );
		$product->set_regular_price( '10.00' );
		$product->save();

		$order = wc_create_order();
		$order->add_product( $product, 1 );
		$order->calculate_totals();
		$order->save();

		$line_item    = array_values( $order->get_items() )[0];
		$line_item_id = $line_item->get_id();

		$refund = wc_create_refund(
			array(
				'amount'     => '10.00',
				'order_id'   => $order->get_id(),
				'line_items' => array(
					$line_item_id => array(
						'qty'          => 1,
						'refund_total' => 10.00,
						'refund_tax'   => array(),
					),
				),
			)
		);

		$refund->update_meta_data( '_pos_refund_gateway_id', 'cod' );
		$refund->update_meta_data( '_pos_refund_gateway_title', 'Pay on collection' );
		$refund->save();

		$payload    = $this->builder->build( wc_get_order( $order->get_id() ), 'live' );
		$out_refund = $payload['refunds'][0];

		// Snapshot label is preserved even though the live registry would
		// resolve 'cod' to "Cash on delivery".
		$this->assertSame( 'cod', $out_refund['gateway_id'] );
		$this->assertSame( 'Pay on collection', $out_refund['gateway_title'] );
	}

	/**
	 * Test per-line qty_refunded / total_refunded and totals.refund_total are populated.
	 */
	public function test_build_includes_per_line_refund_info_and_refund_total(): void {
		$product = new \WC_Product_Simple();
		$product->set_name( 'Refundable' );
		$product->set_regular_price( '20.00' );
		$product->save();

		$order = wc_create_order();
		$order->add_product( $product, 2 );
		$order->calculate_totals();
		$order->save();

		$line_item    = array_values( $order->get_items() )[0];
		$line_item_id = $line_item->get_id();

		wc_create_refund(
			array(
				'amount'     => '20.00',
				'order_id'   => $order->get_id(),
				'line_items' => array(
					$line_item_id => array(
						'qty'          => 1,
						'refund_total' => 20.00,
						'refund_tax'   => array(),
					),
				),
			)
		);

		$payload = $this->builder->build( wc_get_order( $order->get_id() ), 'live' );

		$this->assertNotEmpty( $payload['lines'] );
		$line = $payload['lines'][0];
		$this->assertArrayHasKey( 'qty_refunded', $line );
		$this->assertArrayHasKey( 'total_refunded', $line );
		$this->assertEqualsWithDelta( 1.0, (float) $line['qty_refunded'], 0.001 );
		$this->assertEqualsWithDelta( 20.00, (float) $line['total_refunded'], 0.001 );

		$this->assertArrayHasKey( 'refund_total', $payload['totals'] );
		$this->assertEqualsWithDelta( 20.00, (float) $payload['totals']['refund_total'], 0.001 );

		// totals.net_total is the customer-facing balance after the refund
		// (order.total - refund_total, clamped to >= 0). The detailed-receipt
		// template renders this alongside the refund total when refunded > 0.
		$this->assertArrayHasKey( 'net_total', $payload['totals'] );
		$expected_net = max( 0.0, (float) $payload['totals']['total_incl'] - 20.00 );
		$this->assertEqualsWithDelta( $expected_net, (float) $payload['totals']['net_total'], 0.001 );
	}

	/**
	 * Test totals.net_total stays at 0 when no refunds exist. The detailed-receipt
	 * section guard `{{#totals.refund_total}}` is what hides the Refunded / Net rows
	 * in the no-refund case, so net_total is never displayed here.
	 */
	public function test_build_net_total_is_zero_when_no_refunds(): void {
		$product = new \WC_Product_Simple();
		$product->set_name( 'No-refund product' );
		$product->set_regular_price( '12.00' );
		$product->save();

		$order = wc_create_order();
		$order->add_product( $product, 1 );
		$order->calculate_totals();
		$order->save();

		$payload = $this->builder->build( wc_get_order( $order->get_id() ), 'live' );

		$this->assertArrayHasKey( 'net_total', $payload['totals'] );
		$this->assertEqualsWithDelta( 0.0, (float) $payload['totals']['net_total'], 0.001 );
	}

	/**
	 * Test that a fully-refunded order produces net_total === 0 AND that the
	 * formatted display string is non-empty. The detailed-receipt template only
	 * gates the Refunded / Net rows on `refund_total`, so a full refund must
	 * still render "Net Total $0.00" rather than an empty span.
	 */
	public function test_build_full_refund_renders_zero_net_total_with_nonempty_display(): void {
		$product = new \WC_Product_Simple();
		$product->set_name( 'Fully refunded' );
		$product->set_regular_price( '15.00' );
		$product->save();

		$order = wc_create_order();
		$order->add_product( $product, 1 );
		$order->calculate_totals();
		$order->save();

		$line_item    = array_values( $order->get_items() )[0];
		$line_item_id = $line_item->get_id();

		wc_create_refund(
			array(
				'amount'     => '15.00',
				'order_id'   => $order->get_id(),
				'line_items' => array(
					$line_item_id => array(
						'qty'          => 1,
						'refund_total' => 15.00,
						'refund_tax'   => array(),
					),
				),
			)
		);

		$payload   = $this->builder->build( wc_get_order( $order->get_id() ), 'live' );
		$currency  = $payload['order']['currency'] ?? 'USD';
		$formatted = Receipt_Money_Formatter::format( $payload, $currency );

		// Full refund: refund_total === total, so net_total clamps to 0.
		$this->assertEqualsWithDelta( 0.0, (float) $payload['totals']['net_total'], 0.001 );
		$this->assertGreaterThan( 0.0, (float) $payload['totals']['refund_total'] );

		// Critically, net_total_display must NOT be blank — otherwise the template
		// renders the "Net Total" label with an empty amount on full refunds.
		$this->assertArrayHasKey( 'net_total_display', $formatted['totals'] );
		$this->assertNotSame( '', $formatted['totals']['net_total_display'] );
	}
	/** Refund documents retain their own amounts and identity. */
	public function test_refund_document_uses_refund_amounts_cashier_and_fiscal_identity(): void {
		$order = OrderHelper::create_order();
		$cashier = $this->factory->user->create( array( 'display_name' => 'Refund operator' ) );
		$refund = new \WC_Order_Refund();
		$refund->set_parent_id( $order->get_id() );
		$refund->set_refunded_by( $cashier );
		$refund->set_date_created( '2026-09-10T12:00:00+00:00' );
		$refund->set_amount( 36 );
		foreach ( array( new \WC_Order_Item_Product(), new \WC_Order_Item_Fee(), new \WC_Order_Item_Shipping() ) as $item ) {
			$item->set_name( 'Refunded item' );
			$item->set_total( -10 );
			$item->set_taxes(
				array(
					'total' => array( 1 => -2 ),
					'subtotal' => array( 1 => -2 ),
				)
			);
			if ( $item instanceof \WC_Order_Item_Product ) {
				$item->set_quantity( -2 );
				$item->set_subtotal( -10 );
			}
			$refund->add_item( $item );
		}
		$tax = new \WC_Order_Item_Tax();
		$tax->set_rate_id( 1 );
		$tax->set_tax_total( -4 );
		$tax->set_shipping_tax_total( -2 );
		$refund->add_item( $tax );
		$refund->set_cart_tax( -4 );
		$refund->set_shipping_tax( -2 );
		$refund->save();
		$modes = array();
		$filter = static function ( $data, $source, $mode ) use ( &$modes ) {
			$modes[] = $mode;
			$data['fiscal']['extra_fields']['extension'] = $source->get_id();
			return $data;
		};
		add_filter( 'wcpos_receipt_data', $filter, 10, 3 );
		try {
			$data = $this->builder->build_refund_document( $order, $refund, 7, 'sale:42' );
		} finally {
			remove_filter( 'wcpos_receipt_data', $filter );
		}
		$this->assertSame( array( 'refund' ), $modes );
		$this->assertSame( $order->get_id(), $data['order']['id'] );
		$this->assertSame( $refund->get_id(), $data['fiscal']['extra_fields']['refund_id'] );
		$this->assertSame( $cashier, $data['cashier']['id'] );
		$this->assertSame( 'Refund operator', $data['cashier']['name'] );
		$this->assertSame( 'refund', $data['fiscal']['document_type'] );
		$this->assertArrayHasKey( 'i18n', $data );
		$copy = $data;
		unset( $copy['i18n'] );
		$copy['fiscal']['hash'] = '';
		$this->assertSame( Fiscal_Record_Store::checksum( wp_json_encode( $copy ) ), $data['fiscal']['hash'] );
		$this->assertSame( \WCPOS\WooCommercePOS\Services\Receipt_I18n_Labels::get_labels( $data['presentation_hints']['locale'] )['document_refund'], $data['fiscal']['document_label'] );
		$this->assertSame( '7', $data['fiscal']['receipt_number'] );
		$this->assertSame( 7, $data['fiscal']['sequence'] );
		$this->assertSame( 'sale:42', $data['fiscal']['corrects'] );
		$this->assertSame( $refund->get_id() . ':7', $data['fiscal']['immutable_id'] );
		$this->assertTrue( $data['fiscal']['is_refund_document'] );
		$this->assertFalse( $data['fiscal']['is_sale_document'] );
		$this->assertFalse( $data['fiscal']['is_reprint'] );
		$this->assertSame( 0, $data['fiscal']['reprint_count'] );
		$this->assertSame( $data['fiscal']['sale_time'], $data['fiscal']['received_at'] );
		$this->assertSame( '2026-09-10', $data['fiscal']['sale_time']['date_ymd'] );
		$this->assertEquals( 2, $data['lines'][0]['qty'] );
		$this->assertEquals( 12, $data['lines'][0]['line_total_incl'] );
		$this->assertEquals( 12, $data['fees'][0]['total_incl'] );
		$this->assertEquals( 12, $data['shipping'][0]['total_incl'] );
		$this->assertEquals( 6, $data['tax_summary'][0]['tax_amount'] );
		$this->assertEquals( 30, $data['totals']['total_excl'] );
		$this->assertEquals( 36, $data['totals']['total_incl'] );
	}

	/**
	 * A refunded negative fee (cash rounding) keeps its minus sign, so the refund
	 * document's lines add up to its total, as the sale's lines add up to the sale's.
	 */
	public function test_refund_of_a_negative_fee_keeps_its_sign_so_lines_reconcile(): void {
		$product = new \WC_Product_Simple();
		$product->set_name( 'Goods' );
		$product->set_regular_price( '10.02' );
		$product->save();

		$order = wc_create_order();
		$order->add_product( $product, 1 );
		$rounding = new \WC_Order_Item_Fee();
		$rounding->set_name( 'Rounding' );
		$rounding->set_total( '-0.02' );
		$rounding->set_tax_status( 'none' );
		$order->add_item( $rounding );
		$order->calculate_totals( false );
		$order->save();
		$this->assertEqualsWithDelta( 10.00, (float) $order->get_total(), 0.001 );

		$line_id = 0;
		$fee_id  = 0;
		foreach ( $order->get_items( array( 'line_item', 'fee' ) ) as $item ) {
			if ( $item instanceof \WC_Order_Item_Product ) {
				$line_id = $item->get_id();
			} elseif ( $item instanceof \WC_Order_Item_Fee ) {
				$fee_id = $item->get_id();
			}
		}
		$refund = wc_create_refund(
			array(
				'amount'     => '10.00',
				'order_id'   => $order->get_id(),
				'line_items' => array(
					$line_id => array(
						'qty'          => 1,
						'refund_total' => '10.02',
						'refund_tax'   => array(),
					),
					$fee_id  => array(
						'refund_total' => '-0.02',
						'refund_tax'   => array(),
					),
				),
			)
		);
		$this->assertInstanceOf( \WC_Order_Refund::class, $refund );
		$order = wc_get_order( $order->get_id() );

		$data = $this->builder->build_refund_document( $order, $refund, 1, null );
		$this->assertSame( 'Rounding', $data['fees'][0]['label'] );
		$this->assertEqualsWithDelta( -0.02, $data['fees'][0]['total'], 0.0001 );
		$this->assertEqualsWithDelta( -0.02, $data['fees'][0]['total_incl'], 0.0001 );
		$this->assertEqualsWithDelta( -0.02, $data['fees'][0]['total_excl'], 0.0001 );
		$this->assertEqualsWithDelta( 10.02, $data['lines'][0]['line_total_incl'], 0.0001 );
		$this->assertEqualsWithDelta( 10.00, $data['totals']['total_incl'], 0.0001 );
		$this->assertEqualsWithDelta(
			$data['totals']['total_incl'],
			array_sum( array_column( $data['lines'], 'line_total_incl' ) ) + array_sum( array_column( $data['fees'], 'total_incl' ) ),
			0.0001
		);

		$embedded = $this->builder->build( $order, 'live' )['refunds'][0];
		$this->assertEqualsWithDelta( -0.02, $embedded['fees'][0]['total_incl'], 0.0001 );
		$this->assertEqualsWithDelta(
			$embedded['amount'],
			array_sum( array_column( $embedded['lines'], 'total_incl' ) ) + array_sum( array_column( $embedded['fees'], 'total_incl' ) ),
			0.0001
		);
	}
}
