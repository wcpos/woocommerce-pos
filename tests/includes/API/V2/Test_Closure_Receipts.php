<?php
/**
 * Closure receipt documents.
 *
 * @package WCPOS\WooCommercePOS\Tests\API\V2
 */

namespace WCPOS\WooCommercePOS\Tests\API\V2;

use WCPOS\WooCommercePOS\Gateways;
use WCPOS\WooCommercePOS\Payments\Contract\Ledger;
use WCPOS\WooCommercePOS\Services\Closure_Store;
use WCPOS\WooCommercePOS\Services\Receipt_Data_Builder;
use WCPOS\WooCommercePOS\Services\Receipt_Preview_Fixture_Loader;
use WCPOS\WooCommercePOS\Services\Register_Session_Store;
use WCPOS\WooCommercePOS\Services\Session_Carry;
use WCPOS\WooCommercePOS\Services\Session_Figures;
use WCPOS\WooCommercePOS\Services\Store_Reach;
use WCPOS\WooCommercePOS\Templates;
use WCPOS\WooCommercePOS\Templates\Renderers\Legacy_Php_Renderer;
use WCPOS\WooCommercePOS\Templates\Renderers\Logicless_Renderer;
use WCPOS\WooCommercePOS\Tests\Services\Closure_Test_Fixture;
use WCPOS\WooCommercePOS\Tests\API\WCPOS_REST_Unit_Test_Case;
use WCPOS\WooCommercePOS\Tests\Helpers\Ledger_Seed;

/** Stored figures, live sessions and independent print bookkeeping. */
class Test_Closure_Receipts extends WCPOS_REST_Unit_Test_Case {
	use Closure_Test_Fixture;

	/** The administrator reads register documents, which carry the expected cash. */
	public function setUp(): void {
		parent::setUp();
		wp_get_current_user()->add_cap( 'view_woocommerce_pos_expected_cash' );
	}

	/** An unreadable restriction must not coerce into an unassigned closure's store. */
	public function test_document_unreadable_store_restriction_denies_an_unassigned_closure(): void {
		// Arrange.
		global $wpdb;
		$store = new Closure_Store();
		$row = $store->create( $this->closure_fields( $this->closure_session() ) );
		$wpdb->update( ( new Register_Session_Store() )->table_name(), array( 'store_id' => null ), array( 'id' => $row['session_id'] ) );
		$filter = static function () {
			return array( 'store_id' => array( 'invalid' ) );
		};
		add_filter( Store_Reach::FILTER, $filter );
		try {
			// Act.
			$absent = $this->document( 'closure:' . wp_generate_uuid4() );
			$response = $this->document( 'closure:' . $row['id'] );
			// Assert.
			$this->assertSame( $absent->get_status(), $response->get_status() );
			$this->assertSame( $absent->get_data()['code'], $response->get_data()['code'] );
		} finally {
			remove_filter( Store_Reach::FILTER, $filter );
		}
	}

	/** Read a document without requiring an unrelated order.
	 *
	 * @param string      $document Selector.
	 * @param string|null $intent Print intent.
	 */
	private function document( string $document, ?string $intent = null ) {
		$request = $this->wp_rest_get_request( '/wcpos/v2/receipts/0' );
		$request->set_param( 'document', $document );
		if ( $intent ) {
			$request->set_param( 'intent', $intent );
		}
		return $this->server->dispatch( $request );
	}

	/** Render with the retained legacy PHP template.
	 *
	 * @param array $data Payload.
	 */
	private function html( array $data ): string {
		ob_start();
		( new Legacy_Php_Renderer() )->render( array( 'file_path' => \WCPOS\WooCommercePOS\PLUGIN_PATH . 'templates/closure.php' ), null, $data );
		return ob_get_clean();
	}

	/** An unmarked closure keeps the original bytes between the title and opening time. */
	public function test_closure_without_incomplete_mark_prints_no_warning(): void {
		$row = ( new Closure_Store() )->create( $this->closure_fields( $this->closure_session() ) );
		$data = ( new Receipt_Data_Builder() )->build_closure_document( $row );

		$this->assertStringContainsString( "</h1>\n\t\t\t<p>Opened: ", $this->html( $data ) );
	}

	/** A missing-sales mark survives storage, but the sale IDs stay off the page. */
	public function test_closure_with_stored_missing_sales_prints_incomplete_warning(): void {
		$store = new Closure_Store();
		$fields = $this->closure_fields( $this->closure_session() );
		$fields['breakdowns']['incomplete'] = array(
			'reason' => 'missing',
			'ids' => array( 'missing-sale-id' ),
			'final' => true,
		);

		$data = ( new Receipt_Data_Builder() )->build_closure_document( $store->get( $store->create( $fields )['id'] ) );
		$html = $this->html( $data );

		$this->assertStringContainsString( "</h1>\n<p><strong>Some sales of this session are missing, so these figures are incomplete.</strong></p>", $html );
		$this->assertStringNotContainsString( 'missing-sale-id', $html );
	}

	/** An unanswered request does not establish that sales are missing. */
	public function test_closure_with_no_answer_prints_unconfirmed_warning(): void {
		$row = ( new Closure_Store() )->create( $this->closure_fields( $this->closure_session() ) );
		$data = ( new Receipt_Data_Builder() )->build_closure_document( $row );
		$data['closure']['breakdowns']['incomplete'] = array(
			'reason' => 'no_answer',
			'final' => true,
		);

		$this->assertStringContainsString( "</h1>\n<p><strong>The store did not confirm these figures.</strong></p>", $this->html( $data ) );
	}

	/** Unknown reasons still flag incomplete figures. */
	public function test_closure_with_unknown_reason_prints_incomplete_warning(): void {
		$row = ( new Closure_Store() )->create( $this->closure_fields( $this->closure_session() ) );
		$data = ( new Receipt_Data_Builder() )->build_closure_document( $row );
		$data['closure']['breakdowns']['incomplete'] = array( 'reason' => 'unknown' );

		$this->assertStringContainsString( "</h1>\n<p><strong>Some sales of this session are missing, so these figures are incomplete.</strong></p>", $this->html( $data ) );
	}

	/** Scalar marks leave the entire page unchanged. */
	public function test_closure_with_non_array_incomplete_mark_prints_no_warning(): void {
		$row = ( new Closure_Store() )->create( $this->closure_fields( $this->closure_session() ) );
		$data = ( new Receipt_Data_Builder() )->build_closure_document( $row );
		$plain = $this->html( $data );

		foreach ( array( true, 'missing' ) as $mark ) {
			$data['closure']['breakdowns']['incomplete'] = $mark;
			$this->assertSame( $plain, $this->html( $data ) );
		}
	}

	/** Frozen rows, not later ledger edits, supply every Z figure. */
	public function test_closure_frozen_render_and_once_only_copy_count(): void {
		$session = $this->closure_session();
		$fields = $this->closure_fields( $session, 7 );
		$fixture = ( new Receipt_Preview_Fixture_Loader() )->build( 'closure' );
		$fields['breakdowns'] = $fixture['closure']['breakdowns'];
		$fields['unsynced_count'] = 2;
		$fields['unsynced_total'] = '12.0000';
		$store = new Closure_Store();
		$row = $store->create( $fields );
		$this->closure_ledger( $session );
		foreach ( array( null, 'print', null, 'print' ) as $index => $intent ) {
			$response = $this->document( 'closure:' . $row['id'], $intent );
			$this->assertSame( 200, $response->get_status() );
			$data = $response->get_data()['data'];
			$this->assertSame( $row['expected'], $data['closure']['expected'] );
			$this->assertSame( $row['period_sales_total'], $data['closure']['period_sales_total'] );
			$html = $this->html( $data );
			foreach ( array( 'Closure 7 · Closure fixture', '101.0000', '100.0000', '1.0000', '2 sales not yet on the server · 12.0000', 'Petty cash', 'Voided' ) as $text ) {
				$this->assertStringContainsString( $text, $html );
			}
			// Store before register, the order every gallery closure prints (Paul, 2026-10-31).
			$store_name = esc_html( (string) $data['store']['name'] );
			$this->assertNotSame( '', $store_name );
			$store_at   = strpos( $html, $store_name );
			$heading_at = strpos( $html, 'Closure 7 · Closure fixture' );
			$this->assertNotFalse( $store_at, 'the fallback prints the store name' );
			$this->assertNotFalse( $heading_at );
			$this->assertLessThan( $heading_at, $store_at );
			$this->assertSame( array( 0, 1, 1, 2 )[ $index ], $store->get( $row['id'] )['print_count'] );
			$this->assertSame( 3 === $index, $data['fiscal']['is_reprint'] );
		}
		$this->assertStringContainsString( 'COPY 1', $html );
	}

	/** Closure formatting preserves recorded amounts and uses the store-local date shape. */
	public function test_closure_document_formats_money_dates_and_movement_labels(): void {
		$timezone = get_option( 'timezone_string' );
		update_option( 'timezone_string', 'Europe/Madrid' );
		try {
			$fields = $this->closure_fields( $this->closure_session() );
			$fields['breakdowns'] = array(
				'payment_methods' => array(
					'cash' => array(
						'name' => 'Cash drawer',
						'sales' => '10.0000',
						'refunds' => '0.0000',
					),
				),
				'tax_rates' => array(
					'VAT' => array(
						'net' => '8.0000',
						'tax' => '2.0000',
						'gross' => '10.0000',
					),
				),
				'movements' => array(
					array(
						'type' => 'paid_out',
						'amount' => '5.0000',
						'created_at_gmt' => '2026-09-11 10:00:00',
						'voided_by' => 'void-id',
					),
				),
			);
			$row = ( new Closure_Store() )->create( $fields );
			$data = $this->document( 'closure:' . $row['id'] )->get_data()['data']['closure'];
			$this->assertSame( '0.0000', $data['period_sales_total'] );
			$this->assertNotEmpty( $data['period_sales_total_display'] );
			$this->assertNotEmpty( $data['tenders'][0]['counted_display'] );
			$this->assertSame( 'Over', $data['tenders'][0]['variance_label'] );
			$this->assertSame( 'Cash drawer', $data['tenders'][0]['label'] );
			$this->assertTrue( $data['tenders'][0]['has_variance'] );
			$this->assertSame( $data['tenders'][0]['variance_display'], $data['tenders'][0]['variance_absolute_display'] );
			$this->assertSame( '2026-09-11 08:00:00', $data['opened_at_gmt'] );
			$this->assertSame( '2026-09-11', $data['opened_at']['date_ymd'] );
			$this->assertStringContainsString( '10:00', $data['opened_at']['time'] );
			$this->assertNotEmpty( $data['closed_at']['datetime'] );
			$this->assertSame( 'Cash drawer', $data['breakdowns']['payment_methods'][0]['name'] );
			$this->assertNotEmpty( $data['breakdowns']['payment_methods'][0]['refunds_display'] );
			$this->assertSame( 'VAT', $data['breakdowns']['tax_rates'][0]['name'] );
			$this->assertNotEmpty( $data['breakdowns']['tax_rates'][0]['net_display'] );
			$movement = $data['breakdowns']['movements'][0];
			$this->assertSame( 'Paid out', $movement['type_label'] );
			$this->assertTrue( $movement['voided'] );
			$this->assertSame( '5.0000', $movement['amount'] );
			$this->assertNotEmpty( $movement['amount_display'] );
			$this->assertStringContainsString( '12:00', $movement['created_at']['time'] );
		} finally {
			update_option( 'timezone_string', $timezone );
		}
	}

	/** A frozen currency and list-form tender label survive store changes. */
	public function test_closure_currency_snapshot_and_list_labels_survive_store_changes(): void {
		// Closure writes commit transactions; option writes here would escape test isolation.
		$currency = 'EUR';
		$currency_filter = static function () use ( &$currency ) {
			return $currency;
		};
		add_filter( 'pre_option_woocommerce_currency', $currency_filter );
		try {
			$fields = $this->closure_fields( $this->closure_session() );
			$fixture = json_decode( file_get_contents( \WCPOS\WooCommercePOS\PLUGIN_PATH . 'templates/gallery/preview-data/closure.json' ), true );
			$fields['breakdowns'] = $fixture['closure']['breakdowns'];
			$fields['breakdowns']['payment_methods'][0]['name'] = 'Cash drawer';
			$row = ( new Closure_Store() )->create( $fields );
			$this->assertSame( 'EUR', $row['breakdowns']['currency'] );
			$currency = 'USD';
			$data = $this->document( 'closure:' . $row['id'] )->get_data()['data'];
			$this->assertSame( 'EUR', $data['order']['currency'] );
			$this->assertStringContainsString( '€', $data['closure']['tenders'][0]['counted_display'] );
			$this->assertSame( 'Cash drawer', $data['closure']['tenders'][0]['label'] );
			$this->assertSame( 'Closure', $data['i18n']['closure'] );
			$this->assertTrue( $data['closure']['has_tax_rates'] );
		} finally {
			remove_filter( 'pre_option_woocommerce_currency', $currency_filter );
		}
	}

	/** The field schema exposes the recorded formatting object and its numeric precision. */
	public function test_closure_schema_exposes_money_format_snapshot(): void {
		$tree = \WCPOS\WooCommercePOS\Services\Receipt_Data_Schema::get_field_tree( 'closure' );
		$format = $tree['closure']['fields']['breakdowns.money_format'];
		$this->assertSame( 'object', $format['type'] );
		$this->assertSame( 'number', $format['fields']['price_num_decimals']['type'] );
		foreach ( array( 'currency_position', 'currency_symbol', 'price_decimal_separator', 'price_thousand_separator' ) as $field ) {
			$this->assertSame( 'string', $format['fields'][ $field ]['type'] );
		}
	}

	/** Money formatting is frozen for stored closures, but live for X-reports and legacy rows. */
	public function test_closure_money_format_snapshot_survives_store_changes(): void {
		$options = array(
			'woocommerce_currency' => 'EUR',
			'woocommerce_price_num_decimals' => 4,
			'woocommerce_price_decimal_sep' => ',',
			'woocommerce_price_thousand_sep' => '.',
			'woocommerce_currency_pos' => 'right_space',
		);
		$filters = array();
		foreach ( $options as $key => $value ) {
			$filters[ $key ] = static function () use ( &$options, $key ) {
				return $options[ $key ];
			};
			add_filter( 'pre_option_' . $key, $filters[ $key ] );
		}
		try {
			$session = $this->closure_session();
			$fields = $this->closure_fields( $session );
			$fields['counted']['cash'] = '1101.5678';
			$fields['breakdowns']['movements'] = array(
				array(
					'type' => 'paid_in',
					'amount' => '1234.5678',
				),
			);
			// Untrusted client hints must be replaced by the resolver snapshot.
			$fields['breakdowns']['money_format'] = array( 'price_num_decimals' => 1 );
			$store = new Closure_Store();
			$row = $store->create( $fields );
			$row = $store->get( $row['id'] );
			$this->assertSame( 'EUR', $row['breakdowns']['currency'] );
			$snapshot = array(
				'currency_position' => 'right_space',
				'currency_symbol' => get_woocommerce_currency_symbol( 'EUR' ),
				'price_thousand_separator' => '.',
				'price_decimal_separator' => ',',
				'price_num_decimals' => 4,
			);
			$this->assertSame( $snapshot, $row['breakdowns']['money_format'] );
			$options['woocommerce_price_num_decimals'] = 2;
			$options['woocommerce_price_decimal_sep'] = '.';
			$options['woocommerce_price_thousand_sep'] = ',';
			$options['woocommerce_currency_pos'] = 'left';
			$builder = new Receipt_Data_Builder();
			$data = $builder->build_closure_document( $row );
			$this->assertSame( $snapshot, array_intersect_key( $data['presentation_hints'], $snapshot ) );
			$this->assertSame( '1.101,5678 €', $data['closure']['tenders'][0]['counted_display'] );
			$this->assertSame( '1.234,5678 €', $data['closure']['breakdowns']['movements'][0]['amount_display'] );
			$this->assertSame( '0,0000 €', $data['closure']['period_sales_total_display'] );
			// Even an input session carrying a snapshot must remain live in X-report mode.
			$session['breakdowns']['money_format'] = $snapshot;
			$live = $builder->build_closure_document( $session, true );
			$this->assertSame( 2, $live['presentation_hints']['price_num_decimals'] );
			$this->assertSame( '€100.00', $live['closure']['breakdowns']['opening_float']['counted_display'] );
			unset( $row['breakdowns']['money_format'] );
			$legacy = $builder->build_closure_document( $row );
			$this->assertSame( '€1,101.57', $legacy['closure']['tenders'][0]['counted_display'] );
			$this->assertSame( 2, $legacy['presentation_hints']['price_num_decimals'] );
			$row['breakdowns']['money_format'] = $snapshot;
			unset( $row['id'] );
			$preview = $builder->build_closure_document( $row );
			$this->assertSame( '€1,101.57', $preview['closure']['tenders'][0]['counted_display'] );
		} finally {
			foreach ( $filters as $key => $filter ) {
				remove_filter( 'pre_option_' . $key, $filter );
			}
		}
	}

	/** Reprints use the timezone recorded at closure; older rows use the live timezone. */
	public function test_closure_timezone_snapshot_survives_store_timezone_change(): void {
		$timezone = 'Europe/Madrid';
		$timezone_filter = static function () use ( &$timezone ) {
			return $timezone;
		};
		add_filter( 'woocommerce_store_get_timezone', $timezone_filter );
		try {
			$fields = $this->closure_fields( $this->closure_session() );
			$fields['breakdowns']['timezone'] = 'UTC'; // Client values do not override the store snapshot.
			$fields['breakdowns']['movements'] = array(
				array(
					'type' => 'paid_in',
					'amount' => '5.0000',
					'created_at_gmt' => $fields['opened_at_gmt'],
				),
			);
			$row = ( new Closure_Store() )->create( $fields );
			$this->assertSame( 'Europe/Madrid', $row['breakdowns']['timezone'] );
			$original = $this->document( 'closure:' . $row['id'], 'print' )->get_data()['data']['closure'];
			$this->assertStringContainsString( '10:00', $original['opened_at']['time'] );
			$timezone = 'America/New_York';

			$reprint = $this->document( 'closure:' . $row['id'], 'print' )->get_data()['data']['closure'];

			$this->assertSame( $original['opened_at'], $reprint['opened_at'] );
			$this->assertSame( $original['closed_at'], $reprint['closed_at'] );
			$this->assertSame( $original['breakdowns']['movements'][0]['created_at'], $reprint['breakdowns']['movements'][0]['created_at'] );
			unset( $row['breakdowns']['timezone'] );
			$legacy = ( new Receipt_Data_Builder() )->build_closure_document( $row );
			$this->assertNotSame( $original['opened_at']['time'], $legacy['closure']['opened_at']['time'] );
		} finally {
			remove_filter( 'woocommerce_store_get_timezone', $timezone_filter );
		}
	}

	/** Malformed breakdown entries cannot reach the typed money formatter. */
	public function test_closure_document_non_array_breakdown_rows_are_skipped(): void {
		$fields = $this->closure_fields( $this->closure_session() );
		$fields['breakdowns'] = array(
			'payment_methods' => array( 'cash' ),
			'tax_rates' => array( null, 42 ),
			'movements' => array(
				false,
				'paid_out',
				array(
					'type' => 'paid_in',
					'amount' => '5.0000',
				),
			),
		);
		$row = ( new Closure_Store() )->create( $fields );

		$response = $this->document( 'closure:' . $row['id'] );

		$this->assertSame( 200, $response->get_status() );
		$data = $response->get_data()['data']['closure'];
		$this->assertSame( array(), $data['breakdowns']['payment_methods'] );
		$this->assertSame( array(), $data['breakdowns']['tax_rates'] );
		$this->assertFalse( $data['has_payment_methods'] );
		$this->assertFalse( $data['has_tax_rates'] );
		$this->assertTrue( $data['has_movements'] );
		$this->assertCount( 1, $data['breakdowns']['movements'] );
		$this->assertSame( '5.0000', $data['breakdowns']['movements'][0]['amount'] );
		$this->assertNotEmpty( $data['breakdowns']['movements'][0]['amount_display'] );
	}

	/** Scalar sections never reach array-only breakdown operations. */
	public function test_closure_document_scalar_sections_are_skipped(): void {
		$row = $this->closure_fields( $this->closure_session() );
		foreach ( array(
			'payment_methods' => 'cash',
			'tax_rates' => 42,
			'movements' => false,
			'opening_float' => 5,
		) as $section => $value ) {
			$row['breakdowns'] = array( $section => $value );
			$data = ( new Receipt_Data_Builder() )->build_closure_document( $row )['closure'];
			$this->assertSame( array(), $data['breakdowns'][ $section ] );
		}
	}

	/** Presentation hints expose the same clock convention as server dates. */
	public function test_closure_document_time_format_controls_hour12_hint(): void {
		$row = $this->closure_fields( $this->closure_session() );
		$original = get_option( 'time_format' );
		try {
			foreach ( array(
				'H:i' => false,
				'g:i a' => true,
			) as $format => $hour12 ) {
				update_option( 'time_format', $format );
				$data = ( new Receipt_Data_Builder() )->build_closure_document( $row );
				$this->assertSame( $hour12, $data['presentation_hints']['hour12'] );
			}
		} finally {
			update_option( 'time_format', $original );
		}
	}

	/** Decimal strings retain cents and round with carry without a float conversion. */
	public function test_closure_document_decimal_strings_format_exactly(): void {
		$row = $this->closure_fields( $this->closure_session() );
		$row['breakdowns'] = array( 'currency' => 'USD' );
		$options = array(
			'woocommerce_price_num_decimals' => 2,
			'woocommerce_price_thousand_sep' => ',',
			'woocommerce_price_decimal_sep' => '.',
			'woocommerce_currency_pos' => 'left',
		);
		$original = array();
		foreach ( $options as $key => $value ) {
			$original[ $key ] = get_option( $key );
			update_option( $key, $value );
		}
		try {
			foreach ( array(
				'999999999999999.9900' => '$999,999,999,999,999.99',
				'999999999999999.9950' => '$1,000,000,000,000,000.00',
				'-999999999999999.9950' => '-$1,000,000,000,000,000.00',
				'1.0050' => '$1.01',
			) as $value => $expected ) {
				$row['period_sales_total'] = $value;
				$data = ( new Receipt_Data_Builder() )->build_closure_document( $row )['closure'];
				$this->assertSame( $value, $data['period_sales_total'] );
				$this->assertSame( $expected, $data['period_sales_total_display'] );
			}
		} finally {
			foreach ( $original as $key => $value ) {
				update_option( $key, $value );
			}
		}
	}

	/** Reprints retain the recorded store identity; older documents use the live store. */
	public function test_closure_store_snapshot_survives_store_rename(): void {
		$name = 'Recorded shop';
		$address = '1 Recorded Street';
		$name_filter = static function () use ( &$name ) {
			return $name;
		};
		$address_filter = static function () use ( &$address ) {
			return $address;
		};
		add_filter( 'woocommerce_store_get_name', $name_filter );
		add_filter( 'woocommerce_store_get_store_address', $address_filter );
		try {
			$fields = $this->closure_fields( $this->closure_session() );
			$fields['breakdowns']['store'] = array(
				'name' => 'Client supplied name',
				'address_lines' => array(),
			);
			$row = ( new Closure_Store() )->create( $fields );
			$this->assertSame( 'Recorded shop', $row['breakdowns']['store']['name'] );
			$this->assertContains( '1 Recorded Street', $row['breakdowns']['store']['address_lines'] );
			$name = 'Renamed shop';
			$address = '2 New Street';

			$data = $this->document( 'closure:' . $row['id'], 'print' )->get_data()['data'];

			$this->assertSame( 'Recorded shop', $data['store']['name'] );
			$this->assertSame( $row['breakdowns']['store']['address_lines'], $data['store']['address_lines'] );
			unset( $row['breakdowns']['store'] );
			$legacy = ( new Receipt_Data_Builder() )->build_closure_document( $row );
			$this->assertSame( 'Renamed shop', $legacy['store']['name'] );
			$this->assertContains( '2 New Street', $legacy['store']['address_lines'] );
			$row['breakdowns']['store'] = array(
				'name' => '',
				'address_lines' => array(),
			);
			$empty = ( new Receipt_Data_Builder() )->build_closure_document( $row );
			$this->assertSame( '', $empty['store']['name'] );
			$this->assertSame( array(), $empty['store']['address_lines'] );
		} finally {
			remove_filter( 'woocommerce_store_get_name', $name_filter );
			remove_filter( 'woocommerce_store_get_store_address', $address_filter );
		}
	}

	/** Hand-overs resolve the same live figures as X-reports without closing the session. */
	public function test_handover_open_and_counting_sessions_resolve_but_closed_sessions_are_refused(): void {
		foreach ( array( 'open', 'counting' ) as $status ) {
			$session = $this->closure_session( null, $status );
			$this->closure_ledger( $session );
			$response = $this->document( 'handover:' . $session['id'], 'print' );
			$this->assertSame( 200, $response->get_status() );
			$data = $response->get_data()['data'];
			$this->assertSame( 'handover', $data['fiscal']['document_type'] );
			$this->assertTrue( $data['fiscal']['is_handover'] );
			$this->assertTrue( $data['fiscal']['is_x_report'] );
			$this->assertSame( $this->document( 'xreport:' . $session['id'] )->get_data()['data']['closure'], $data['closure'] );
			$this->assertSame( $status, ( new Register_Session_Store() )->get( $session['id'] )['status'] );
			$this->assertNull( ( new Closure_Store() )->for_session( $session['id'] ) );
		}
		$closed = $this->closure_session( null, 'closed' );
		$this->assertSame( 404, $this->document( 'handover:' . $closed['id'] )->get_status() );
	}

	/** A live X-report needs no closure, number or count, and carries the session tenders. */
	public function test_xreport_live_session_and_missing_or_scoped_documents(): void {
		$session = $this->closure_session();
		$order = $this->closure_ledger( $session );
		$response = $this->document( 'xreport:' . $session['id'], 'print' );
		$this->assertSame( 200, $response->get_status() );
		$data = $response->get_data()['data'];
		$this->assertSame( 'xreport', $data['fiscal']['document_type'] );
		$this->assertTrue( $data['closure']['has_sales'] );
		$this->assertFalse( $data['closure']['has_tax_rates'] );
		$this->assertFalse( $data['closure']['has_perpetual'] );
		// The live X-report carries the session's tenders, as the stored closure does.
		$this->assertTrue( $data['closure']['has_payment_methods'] );
		$this->assertTrue( $data['fiscal']['is_closure_document'] );
		$this->assertTrue( $data['fiscal']['is_x_report'] );
		$this->assertSame( '', $data['fiscal']['receipt_number'] );
		$this->assertSame( '150.0000', $data['closure']['expected']['cash'] );
		$this->assertSame( 'Cash', $data['closure']['tenders'][0]['label'] );
		$this->assertSame( 1, $data['closure']['breakdowns']['transaction_count'] );
		$this->assertSame( 0, $data['closure']['breakdowns']['refund_count'] );
		$this->assertStringContainsString( 'X-report · Closure fixture', $this->html( $data ) );
		$this->assertStringNotContainsString( 'sales not yet on the server', $this->html( $data ) );
		$this->assertNull( ( new Closure_Store() )->for_session( $session['id'] ) );
		$this->assertSame( '', wc_get_order( $order->get_id() )->get_meta( '_wcpos_receipt_print_count' ) );
		$row = ( new Closure_Store() )->create( $this->closure_fields( $session ) );
		$this->assertSame( 404, $this->document( 'xreport:' . $session['id'] )->get_status() );
		$this->assertStringNotContainsString( 'sales not yet on the server', $this->html( $this->document( 'closure:' . $row['id'] )->get_data()['data'] ) );
		foreach ( array( 'closure:', 'xreport:', 'handover:' ) as $prefix ) {
			$this->assertSame( 404, $this->document( $prefix . wp_generate_uuid4() )->get_status() );
		}
		$scope = static function ( $args ) {
			$args['store_id'] = array( 999 );
			return $args;
		};
		add_filter( 'wcpos_closures_list_args', $scope );
		try {
			$this->assertSame( 404, $this->document( 'closure:' . $row['id'], 'print' )->get_status() );
			$open = $this->closure_session();
			$this->assertSame( 404, $this->document( 'xreport:' . $open['id'] )->get_status() );
			$this->assertSame( 404, $this->document( 'handover:' . $open['id'] )->get_status() );
			$this->assertSame( 0, ( new Closure_Store() )->get( $row['id'] )['print_count'] );
		} finally {
			remove_filter( 'wcpos_closures_list_args', $scope );
		}
	}
	/** A blind cashier can neither read an X-report nor a written closure. */
	public function test_blind_cashier_cannot_read_register_documents(): void {
		$session = $this->closure_session();
		$row = ( new Closure_Store() )->create( $this->closure_fields( $session, 3 ) );
		$open = $this->closure_session( null, 'open' );
		$blind = self::factory()->user->create_and_get( array( 'role' => 'subscriber' ) );
		$blind->add_cap( 'access_woocommerce_pos' );
		wp_set_current_user( $blind->ID );
		foreach ( array( 'closure:' . $row['id'], 'xreport:' . $open['id'], 'handover:' . $open['id'] ) as $document ) {
			$response = $this->document( $document );
			$this->assertSame( 403, $response->get_status(), $document );
			$this->assertSame( 'rest_forbidden', $response->get_data()['code'], $document );
		}
		$blind->add_cap( 'view_woocommerce_pos_reports' );
		$blind->add_cap( 'view_woocommerce_pos_expected_cash' );
		// wp_set_current_user() is a no-op for the same id; re-set so the cached caps reload.
		wp_set_current_user( 0 );
		wp_set_current_user( $blind->ID );
		$this->assertSame( 200, $this->document( 'closure:' . $row['id'] )->get_status() );
	}

	/** Register documents carry the expected figures, so reports alone do not read them. */
	public function test_register_documents_with_reports_without_expected_cash_are_forbidden(): void {
		// Arrange.
		$row = ( new Closure_Store() )->create( $this->closure_fields( $this->closure_session(), 3 ) );
		$open = $this->closure_session( null, 'open' );
		$reader = self::factory()->user->create_and_get( array( 'role' => 'subscriber' ) );
		$reader->add_cap( 'access_woocommerce_pos' );
		$reader->add_cap( 'view_woocommerce_pos_reports' );
		wp_set_current_user( $reader->ID );
		$documents = array( 'closure:' . $row['id'], 'xreport:' . $open['id'], 'handover:' . $open['id'] );

		// Act / Assert: reports alone are refused with the existing code.
		foreach ( $documents as $document ) {
			$response = $this->document( $document );
			$this->assertSame( 403, $response->get_status(), $document );
			$this->assertSame( 'rest_forbidden', $response->get_data()['code'], $document );
		}
		$reader->add_cap( 'view_woocommerce_pos_expected_cash' );
		// wp_set_current_user() is a no-op for the same id; re-set so the cached caps reload.
		wp_set_current_user( 0 );
		wp_set_current_user( $reader->ID );
		foreach ( $documents as $document ) {
			$this->assertSame( 200, $this->document( $document )->get_status(), $document );
		}
	}

	/** Refund counts use captured session payment rows, not orders or pending rows. */
	public function test_xreport_refund_count_uses_live_session_ledger(): void {
		$session = $this->closure_session();
		$this->assertSame( 0, $this->document( 'xreport:' . $session['id'] )->get_data()['data']['closure']['breakdowns']['refund_count'] );
		$order = $this->closure_ledger( $session );
		$ledger = \WCPOS\WooCommercePOS\Payments\Contract\Ledger::instance();
		$rows = $ledger->read( $order );
		$rows[1]['amount'] = '-5';
		$rows[2]['refunded_amount'] = '10'; // Pending: excluded.
		$rows[3]['refunded_amount'] = '10'; // Another session: excluded.
		$refund = $rows[0];
		$refund['id'] = wp_generate_uuid4();
		$refund['kind'] = 'refund';
		$refund['refunded_amount'] = '0';
		$rows[] = $refund;
		Ledger_Seed::replace( $order, $rows, false );
		$data = $this->document( 'xreport:' . $session['id'] )->get_data()['data'];
		$this->assertSame( 2, $data['closure']['breakdowns']['refund_count'] );
		$stamp = static function ( $refund ) use ( $session ) {
			$refund->update_meta_data( '_wcpos_session', $session['id'] );
		};
		add_action( 'woocommerce_create_refund', $stamp );
		try {
			$refund = wc_create_refund(
				array(
					'order_id' => $order->get_id(),
					'amount' => '10',
				)
			);
			$this->assertInstanceOf( \WC_Order_Refund::class, $refund );
		} finally {
			remove_action( 'woocommerce_create_refund', $stamp );
		}
		$data = $this->document( 'xreport:' . $session['id'] )->get_data()['data'];
		$this->assertSame( 3, $data['closure']['breakdowns']['refund_count'] );
		$this->assertSame( 1, $data['closure']['breakdowns']['transaction_count'] );
	}

	/** PDFs use the same document count, including on the virtual default. */
	public function test_closure_pdf_count_and_failed_render_rollback(): void {
		$row = ( new Closure_Store() )->create( $this->closure_fields( $this->closure_session() ) );
		$request = $this->wp_rest_get_request( '/wcpos/v2/receipts/0/pdf' );
		$request->set_query_params(
			array(
				'document' => 'closure:' . $row['id'],
				'template_id' => 'plugin-core',
				'intent' => 'print',
			)
		);
		foreach ( array( 1, 2 ) as $count ) {
			$response = $this->server->dispatch( $request );
			$this->assertSame( 200, $response->get_status() );
			$this->assertSame( $count, ( new Closure_Store() )->get( $row['id'] )['print_count'] );
		}
		$request->set_param( 'intent', null );
		$this->assertSame( 200, $this->server->dispatch( $request )->get_status() );
		$data = $this->document( 'closure:' . $row['id'] )->get_data()['data'];
		$counter = new \WCPOS\WooCommercePOS\Services\Closure_Print_Counter();
		$this->assertSame(
			'',
			$counter->count_after(
				$data,
				static function () {
					return '';
				}
			)
		);
		try {
			$counter->count_after(
				$data,
				static function () {
					throw new \RuntimeException( 'test render failure' );
				}
			);
			$this->fail( 'Expected render failure.' );
		} catch ( \RuntimeException $error ) {
			$this->assertSame( 'test render failure', $error->getMessage() );
		}
		$this->assertSame( 2, ( new Closure_Store() )->get( $row['id'] )['print_count'] );
	}

	/** Closure PDFs reject database templates of every unrelated type before counting. */
	public function test_closure_pdf_non_closure_template_returns_type_mismatch(): void {
		$row = ( new Closure_Store() )->create( $this->closure_fields( $this->closure_session() ) );
		foreach ( array( 'receipt', 'report', 'display' ) as $type ) {
			$id = self::factory()->post->create(
				array(
					'post_type' => 'wcpos_template',
					'post_status' => 'publish',
					'post_content' => '<p>Wrong layout</p>',
				)
			);
			wp_set_object_terms( $id, $type, 'wcpos_template_type' );
			update_post_meta( $id, '_template_engine', 'logicless' );
			$request = $this->wp_rest_get_request( '/wcpos/v2/receipts/0/pdf' );
			$request->set_query_params(
				array(
					'document' => 'closure:' . $row['id'],
					'template_id' => $id,
					'intent' => 'print',
				)
			);
			$response = $this->server->dispatch( $request );
			$this->assertSame( 400, $response->get_status() );
			$this->assertSame( 'wcpos_template_type_mismatch', $response->get_data()['code'] );
			$this->assertSame( 0, ( new Closure_Store() )->get( $row['id'] )['print_count'] );
		}
	}

	/** Both template preview and merchant-created templates accept the new type. */
	public function test_closure_template_preview_listing_and_custom_save(): void {
		$request = $this->wp_rest_get_request( '/wcpos/v2/templates/plugin-core/preview' );
		$request->set_query_params(
			array(
				'type' => 'closure',
				'order_id' => 'latest',
			)
		);
		$response = $this->server->dispatch( $request );
		$this->assertSame( 200, $response->get_status() );
		$data = $response->get_data();
		$text = wp_strip_all_tags( $data['preview_html'] );
		$this->assertStringContainsString( 'Closure 42', $text );
		$this->assertStringContainsString( 'Main register', $text );
		$this->assertMatchesRegularExpression( '/\b178\.00\b/', $text );
		$this->assertStringNotContainsString( 'COPY', $text );
		$this->assertArrayNotHasKey( 'requires_order', $data );
		$this->assertSame( 'closure', $data['receipt_data']['fiscal']['document_type'] );
		$request = $this->wp_rest_get_request( '/wcpos/v2/templates' );
		$request->set_param( 'type', 'closure' );
		$response = $this->server->dispatch( $request );
		$this->assertSame( 200, $response->get_status() );
		$this->assertContains( 'plugin-core', array_column( $response->get_data(), 'id' ) );
		$this->assertSame( 404, $this->server->dispatch( $this->wp_rest_patch_request( '/wcpos/v2/templates/plugin-core' ) )->get_status() );
		$id = self::factory()->post->create(
			array(
				'post_type' => 'wcpos_template',
				'post_status' => 'draft',
				'post_content' => '<p>{{closure.number}}</p>',
			)
		);
		wp_set_object_terms( $id, 'closure', 'wcpos_template_type' );
		update_post_meta( $id, '_template_engine', 'logicless' );
		$request = $this->wp_rest_patch_request( '/wcpos/v2/templates/' . $id );
		$request->set_body_params( array( 'status' => 'publish' ) );
		$response = $this->server->dispatch( $request );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'closure', $response->get_data()['type'] );
		$this->assertSame( 'publish', get_post_status( $id ) );
	}

	/** Live cashiers come from captured ledger rows, not the session opener. */
	public function test_xreport_ledger_cashiers_and_live_movements(): void {
		$session = $this->closure_session( null, 'open' );
		$order = $this->closure_ledger( $session );
		$cashier = self::factory()->user->create( array( 'display_name' => 'Ledger cashier' ) );
		$ledger = \WCPOS\WooCommercePOS\Payments\Contract\Ledger::instance();
		$rows = $ledger->read( $order );
		$rows[0]['cashier_id'] = $cashier;
		Ledger_Seed::rows( $order, $rows, false );
		( new \WCPOS\WooCommercePOS\Services\Cash_Movement_Store() )->create(
			array(
				'id' => wp_generate_uuid4(),
				'session_id' => $session['id'],
				'type' => 'paid_in',
				'amount' => '7.0000',
				'reason' => 'Live movement',
				'actor' => get_current_user_id(),
				'created_at_gmt' => '2026-09-11 09:00:00',
			)
		);
		$reads = array(
			'orders' => 0,
			'movements' => 0,
		);
		$observe = static function ( $sql ) use ( &$reads ) {
			if ( false !== strpos( $sql, 'SELECT DISTINCT' ) && false !== strpos( $sql, \WCPOS\WooCommercePOS\Payments\Contract\Ledger::SESSION_META_KEY ) ) {
				++$reads['orders'];
			}
			if ( 0 === strpos( $sql, 'SELECT movements FROM ' . ( new Register_Session_Store() )->table_name() ) ) {
				++$reads['movements'];
			}
			return $sql;
		};
		add_filter( 'query', $observe );
		try {
			$data = $this->document( 'xreport:' . $session['id'], 'print' )->get_data()['data'];
		} finally {
			remove_filter( 'query', $observe );
		}
		$this->assertSame(
			array(
				'orders' => 1,
				'movements' => 1,
			),
			$reads
		);
		$this->assertSame( '157.0000', $data['closure']['expected']['cash'] );
		$this->assertNotEmpty( $data['closure']['tenders'][0]['expected_display'] );
		$this->assertNotEmpty( $data['closure']['opened_at']['datetime'] );
		$this->assertSame( 'Paid in', $data['closure']['breakdowns']['movements'][0]['type_label'] );
		$this->assertFalse( $data['closure']['breakdowns']['movements'][0]['voided'] );
		$this->assertSame( 'Ledger cashier', $data['closure']['breakdowns']['cashiers'][0]['name'] );
		$this->assertStringContainsString( 'Live movement', $this->html( $data ) );
		// The fixture's register is named "Closure fixture"; only the heading must not say Closure.
		$this->assertStringNotContainsString( '<h1>Closure', $this->html( $data ) );
	}
	/**
	 * Exercise checkout routing and get_template(), stopping at its completion hook before exit.
	 *
	 * @param int   $order_id Requested order.
	 * @param array $params Query parameters.
	 * @throws \Error When rendering fails unexpectedly.
	 */
	private function render_receipt_page( int $order_id, array $params ): array {
		global $wp;
		$original_vars = $wp->query_vars;
		$wp->query_vars['wcpos-receipt'] = $order_id;
		$original_get = $_GET;
		$buffer_level = ob_get_level();
		$page = array(
			'output' => '',
			'error' => null,
			'title' => null,
			'status' => null,
		);
		$stop = static function () {
			throw new \Error( 'Receipt page stopped for test.' );
		};
		$die = static function () use ( &$page, $stop ) {
			return static function ( $message, $title = '', $args = array() ) use ( &$page, $stop ) {
				$page['error'] = $message;
				$page['title'] = $title;
				$page['status'] = $args['response'] ?? null;
				$stop();
			};
		};
		add_action( 'wcpos_after_template_render', $stop );
		add_filter( 'wp_die_handler', $die );
		$_GET = $params;
		ob_start();
		try {
			$router = new \ReflectionClass( \WCPOS\WooCommercePOS\Template_Router::class );
			$dispatch = $router->getMethod( 'load_checkout_template' );
			wcpos_tests_reflection_access( $dispatch );
			$dispatch->invoke( $router->newInstanceWithoutConstructor(), array( 'wcpos-receipt' => \WCPOS\WooCommercePOS\Templates\Receipt::class ) );
		} catch ( \Error $e ) {
			if ( 'Receipt page stopped for test.' !== $e->getMessage() ) {
				throw $e;
			}
			$page['output'] = (string) ob_get_contents();
		} finally {
			while ( ob_get_level() > $buffer_level ) {
				ob_end_clean();
			}
			$_GET = $original_get;
			$wp->query_vars = $original_vars;
			remove_action( 'wcpos_after_template_render', $stop );
			remove_filter( 'wp_die_handler', $die );
		}
		return $page;
	}

	/** A closure without an enabled template must not render or count a sale receipt. */
	public function test_storefront_closure_without_enabled_template_is_refused_and_not_counted(): void {
		$row  = ( new Closure_Store() )->create( $this->closure_fields( $this->closure_session() ) );
		$user = wp_set_current_user( self::factory()->user->create() );
		$user->add_cap( 'access_woocommerce_pos' );
		$user->add_cap( 'manage_woocommerce_pos' );
		$user->add_cap( 'manage_woocommerce_pos_cash' );
		$user->add_cap( 'view_woocommerce_pos_reports' );
		$user->add_cap( 'view_woocommerce_pos_expected_cash' );
		Templates::set_virtual_template_disabled( Templates::TEMPLATE_PLUGIN_CORE, true, 'closure' );
		try {
			$page = $this->render_receipt_page(
				0,
				array(
					'document' => 'closure:' . $row['id'],
					'intent'   => 'print',
				)
			);
			$this->assertSame( 404, $page['status'] );
			$this->assertSame( 0, ( new Closure_Store() )->get( $row['id'] )['print_count'] );
		} finally {
			Templates::set_virtual_template_disabled( Templates::TEMPLATE_PLUGIN_CORE, false, 'closure' );
		}
	}

	/** A storefront PDF preview must not enter closure print bookkeeping. */
	public function test_storefront_closure_pdf_preview_does_not_start_print_counting(): void {
		$row = ( new Closure_Store() )->create( $this->closure_fields( $this->closure_session() ) );
		$user = wp_set_current_user( self::factory()->user->create() );
		$user->add_cap( 'access_woocommerce_pos' );
		$user->add_cap( 'manage_woocommerce_pos' );
		$user->add_cap( 'manage_woocommerce_pos_cash' );
		$user->add_cap( 'view_woocommerce_pos_reports' );
		$user->add_cap( 'view_woocommerce_pos_expected_cash' );
		$queries = array();
		$observe = static function ( $query ) use ( &$queries ) {
			$queries[] = $query;
			return $query;
		};
		$native_template = static function () {
			return array( 'id' => 'wp-overnight-invoice' );
		};
		add_filter( 'query', $observe );
		add_filter( 'wcpos_storefront_receipt_template', $native_template );
		try {
			$page = $this->render_receipt_page(
				0,
				array(
					'document' => 'closure:' . $row['id'],
					'intent' => 'print',
					'format' => 'pdf',
					'wcpos_preview_template' => 1,
				)
			);
		} finally {
			remove_filter( 'query', $observe );
			remove_filter( 'wcpos_storefront_receipt_template', $native_template );
		}
		$this->assertSame( 500, $page['status'] );
		$this->assertNotContains( 'START TRANSACTION', $queries );
		$this->assertSame( 0, ( new Closure_Store() )->get( $row['id'] )['print_count'] );
	}

	/** All orderless storefront selectors resolve before the order-key gate. */
	public function test_storefront_orderless_documents_and_permissions(): void {
		$session = $this->closure_session();
		$row = ( new Closure_Store() )->create( $this->closure_fields( $this->closure_session() ) );
		$viewer = wp_set_current_user( self::factory()->user->create() );
		$viewer->add_cap( 'access_woocommerce_pos' );
		$viewer->add_cap( 'view_woocommerce_pos_reports' );
		$viewer->add_cap( 'view_woocommerce_pos_expected_cash' );
		foreach ( array(
			'closure:' . $row['id'] => 'Closure 1',
			'xreport:' . $session['id'] => 'X-report',
			'handover:' . $session['id'] => 'Hand-over slip',
		) as $document => $heading ) {
			$page = $this->render_receipt_page( 0, array( 'document' => $document ) );
			$this->assertNull( $page['error'] );
			$this->assertStringContainsString( $heading, wp_strip_all_tags( $page['output'] ) );
			$this->assertStringNotContainsString( 'COPY', $page['output'] );
			if ( 'closure:' . $row['id'] === $document ) {
				$this->assertMatchesRegularExpression( '/\b101\.00\b/', wp_strip_all_tags( $page['output'] ) );
			}
		}
		foreach ( array( 'closure:', 'xreport:' ) as $prefix ) {
			$page = $this->render_receipt_page( 0, array( 'document' => $prefix . wp_generate_uuid4() ) );
			$this->assertSame( 404, $page['status'] );
		}
		foreach ( array( '', 'pdf' ) as $format ) {
			$page = $this->render_receipt_page(
				0,
				array(
					'document' => 'closure:' . $row['id'],
					'intent' => 'print',
					'format' => $format,
				)
			);
			$this->assertSame( 403, $page['status'] );
			$this->assertSame( '', $page['title'] );
			$this->assertSame( 0, ( new Closure_Store() )->get( $row['id'] )['print_count'] );
		}
		$viewer->add_cap( 'manage_woocommerce_pos_cash' );
		foreach ( array( 1, 2 ) as $count ) {
			$page = $this->render_receipt_page(
				0,
				array(
					'document' => 'closure:' . $row['id'],
					'intent' => 'print',
				)
			);
			$this->assertNull( $page['error'] );
			$this->assertSame( $count, ( new Closure_Store() )->get( $row['id'] )['print_count'] );
		}
		$this->assertStringContainsString( 'COPY 1', $page['output'] );
		$viewer->remove_cap( 'access_woocommerce_pos' );
		$this->assertSame( 403, $this->render_receipt_page( 0, array( 'document' => 'closure:' . $row['id'] ) )['status'] );
	}

	/** Read access alone cannot mutate the closure's print audit on either REST GET. */
	public function test_closure_get_print_requires_cash_capability(): void {
		$row = ( new Closure_Store() )->create( $this->closure_fields( $this->closure_session() ) );
		$viewer = wp_set_current_user( self::factory()->user->create() );
		$viewer->add_cap( 'access_woocommerce_pos' );
		$viewer->add_cap( 'view_woocommerce_pos_reports' );
		$viewer->add_cap( 'view_woocommerce_pos_expected_cash' );
		foreach ( array( '', '/pdf' ) as $suffix ) {
			$request = $this->wp_rest_get_request( '/wcpos/v2/receipts/0' . $suffix );
			$request->set_query_params(
				array(
					'document' => 'closure:' . $row['id'],
					'template_id' => 'plugin-core',
				)
			);
			$this->assertSame( 200, $this->server->dispatch( $request )->get_status() );
			$request->set_param( 'intent', 'print' );
			$response = $this->server->dispatch( $request );
			$this->assertSame( 403, $response->get_status() );
			$this->assertSame( 'rest_forbidden', $response->get_data()['code'] );
			$this->assertSame( 0, ( new Closure_Store() )->get( $row['id'] )['print_count'] );
		}
		$viewer->add_cap( 'manage_woocommerce_pos_cash' );
		$this->assertSame( 200, $this->server->dispatch( $request )->get_status() );
		$this->assertSame( 200, $this->document( 'closure:' . $row['id'], 'print' )->get_status() );
		$this->assertSame( 2, ( new Closure_Store() )->get( $row['id'] )['print_count'] );
	}

	/** Copies keep server-snapshotted register and operator labels after renames. */
	public function test_closure_copy_preserves_labels_and_uncounted_tenders(): void {
		$session = $this->closure_session();
		// The opener may not approve their own session, so a second person signs it off.
		$manager = self::factory()->user->create_and_get(
			array(
				'role' => 'subscriber',
				'display_name' => 'Approving manager',
			)
		);
		$sessions = new \WCPOS\WooCommercePOS\Services\Register_Session_Store();
		$session = $sessions->transition( $session, array( 'status' => 'counting' ) );
		$this->assertIsArray( $session );
		$this->closure_ledger( $session );
		$fields = $this->closure_fields( $session );
		// An approval is bound to the count and expected the manager saw; one that does not match
		// the closed count is dropped from the closure, so approve exactly what will be closed.
		$session = $sessions->approve( $session, $manager->ID, $fields['counted'] );
		$this->assertIsArray( $session );
		$fields['breakdowns']['labels'] = array( 'register_name' => 'Untrusted client label' );
		$row = ( new Closure_Store() )->create( $fields );
		$this->assertSame( 'Closure fixture', $row['breakdowns']['labels']['register_name'] );
		$original_name = wp_get_current_user()->display_name;
		foreach ( array( 'opened_by_name', 'closed_by_name' ) as $key ) {
			$this->assertSame( $original_name, $row['breakdowns']['labels'][ $key ] );
		}
		$this->assertSame( 'Approving manager', $row['breakdowns']['labels']['approved_by_name'] );
		$this->document( 'closure:' . $row['id'], 'print' );
		( new \WCPOS\WooCommercePOS\Services\Register_Store() )->update( $session['register_id'], array( 'name' => 'Renamed register' ) );
		wp_update_user(
			array(
				'ID' => get_current_user_id(),
				'display_name' => 'Renamed operator',
			)
		);
		$data = $this->document( 'closure:' . $row['id'], 'print' )->get_data()['data'];
		$html = $this->html( $data );
		$this->assertTrue( $data['fiscal']['is_reprint'] );
		$this->assertStringContainsString( 'Closure 1 · Closure fixture', $html );
		$this->assertStringContainsString( $original_name, $html );
		$this->assertStringNotContainsString( 'Renamed', $html );
		$this->assertArrayNotHasKey( 'card', $data['closure']['counted'] );
		$this->assertStringContainsString( '<td>card</td><td></td><td>' . $row['expected']['card'] . '</td>', $html );
		unset( $row['breakdowns']['labels'] ); // Rows predating label snapshots still resolve live names.
		$legacy = $this->html( ( new \WCPOS\WooCommercePOS\Services\Receipt_Data_Builder() )->build_closure_document( $row ) );
		$this->assertStringContainsString( 'Renamed register', $legacy );
		$this->assertStringContainsString( 'Renamed operator', $legacy );
	}
	/** The closure document respects the explicit unassigned key. */
	public function test_unassigned_closure_document_is_reachable_only_with_the_unassigned_key(): void {
		// Arrange.
		global $wpdb;
		$store = new Closure_Store();
		$row = $store->create( $this->closure_fields( $this->closure_session() ) );
		$wpdb->update( ( new Register_Session_Store() )->table_name(), array( 'store_id' => null ), array( 'id' => $row['session_id'] ) );
		foreach ( array( true, false ) as $unassigned ) {
			$filter = static function () use ( $unassigned ) {
				return array( 'store_id' => array( 789 ) ) + ( $unassigned ? array( 'unassigned' => true ) : array() );
			};
			add_filter( Store_Reach::FILTER, $filter );
			try {
				// Act.
				$response = $this->document( 'closure:' . $row['id'] );
				// Assert.
				$this->assertSame( $unassigned ? 200 : 404, $response->get_status() );
				if ( ! $unassigned ) {
					$absent = $this->document( 'closure:' . wp_generate_uuid4() );
					$this->assertSame( $absent->get_status(), $response->get_status() );
					$this->assertSame( $absent->get_data()['code'], $response->get_data()['code'] );
				}
			} finally {
				remove_filter( Store_Reach::FILTER, $filter );
			}
		}
	}

	/** A 12.00 POS sale in the session, its tender then corrected (#3647).
	 *
	 * @param array  $session Session row.
	 * @param string $from Method the sale was taken on.
	 * @param string $to Method it is corrected to.
	 */
	private function corrected_sale( array $session, string $from, string $to ): void {
		$order = new \WC_Order();
		$order->set_created_via( 'woocommerce-pos' );
		// Not in progress, so correctable; not completed, so no fiscal sale outlives Closure_Store's transaction.
		$order->set_status( 'on-hold' );
		$order->set_total( '12' );
		$order->save();
		$id = wp_generate_uuid4();
		$row = array(
			'id' => $id,
			'method_id' => $from,
			'kind' => 'pos_cash' === $from ? 'cash' : 'card',
			'capture_mode' => 'manual',
			'source' => 'app',
			'amount' => '12.00',
			'currency' => 'USD',
			'status' => 'captured',
			'session_id' => $session['id'],
		);
		Ledger_Seed::rows( $order, array( $row ), false );
		$this->assertIsArray( Ledger::instance()->correct( wc_get_order( $order->get_id() ), $id, $to ) );
	}

	/** Index the document's payment-method rows by tender key.
	 *
	 * @param array $data Closure document.
	 */
	private function methods( array $data ): array {
		$rows = $data['closure']['breakdowns']['payment_methods'];
		// A stored row the server appended carries the app's key (pos_card); the X-report's carries the tender key.
		return array_combine( array_map( array( Session_Figures::class, 'tender_key' ), $rows ), $rows );
	}

	/** Render a shipped gallery closure.
	 *
	 * @param array  $data Closure document.
	 * @param string $file Gallery template file name.
	 */
	private function gallery_html( array $data, string $file = 'closure-default.html' ): string {
		ob_start();
		( new Logicless_Renderer() )->render( array( 'content' => file_get_contents( \WCPOS\WooCommercePOS\PLUGIN_PATH . 'templates/gallery/' . $file ) ), null, $data );
		return ob_get_clean();
	}

	/** Tender corrections in both directions, with the app's net-form rows. */
	public function tender_correction_provider(): array {
		return array(
			'cash to card' => array(
				'pos_cash',
				'pos_card',
				array(
					'cash' => array(
						'method' => 'cash',
						'sales' => '0.0000',
						'refunds' => '0.0000',
					),
					// The app keys a card row by its gateway id, not the tender key.
					'pos_card' => array(
						'method' => 'pos_card',
						'name' => 'Card',
						'sales' => '12.0000',
						'refunds' => '0.0000',
					),
				),
			),
			'cash to card, app sent no card row' => array(
				'pos_cash',
				'pos_card',
				array(
					'cash' => array(
						'method' => 'cash',
						'sales' => '0.0000',
						'refunds' => '0.0000',
					),
				),
			),
			'card to cash' => array(
				'pos_card',
				'pos_cash',
				array(
					'cash' => array(
						'method' => 'cash',
						'name' => 'Cash',
						'sales' => '12.0000',
						'refunds' => '0.0000',
					),
				),
			),
		);
	}

	/**
	 * The stored closure's tender rows agree with the session terms (gross form), and the server owns corrections.
	 *
	 * @dataProvider tender_correction_provider
	 *
	 * @param string $from Method the sale was taken on.
	 * @param string $to Method it is corrected to.
	 * @param array  $sent The app's net-form payment methods.
	 */
	public function test_closure_create_with_tender_correction_stores_session_terms_per_method( string $from, string $to, array $sent ): void {
		// Arrange.
		$session = $this->closure_session();
		$this->corrected_sale( $session, $from, $to );
		$figures = \WCPOS\WooCommercePOS\Services\Session_Figures::for_session( $session );
		$terms = $figures->payment_methods();
		$cash_corrections = $figures->terms()['cash_corrections'];
		$fields = $this->closure_fields( $session );
		$fields['breakdowns']['payment_methods'] = $sent + array(
			'pos_cheque' => array(
				'method' => 'pos_cheque',
				'sales' => '0.0000',
				'refunds' => '0.0000',
				'corrections' => '5.0000',
			),
		);
		$store = new Closure_Store();

		// Act.
		$methods = $store->get( $store->create( $fields )['id'] )['breakdowns']['payment_methods'];

		// Assert.
		// The app keys a card row by its gateway id, so a card row the server appends does too.
		$keys = array(
			'cash' => 'cash',
			'card' => 'pos_card',
		);
		foreach ( $keys as $key => $stored ) {
			foreach ( array( 'sales', 'refunds', 'corrections' ) as $field ) {
				$this->assertSame( $terms[ $key ][ $field ], $methods[ $stored ][ $field ], $key . ' ' . $field );
			}
		}
		$from_key = 'pos_cash' === $from ? 'cash' : 'card';
		$to_key = 'cash' === $from_key ? 'card' : 'cash';
		$this->assertSame( array( '12.0000', '-12.0000' ), array( $methods[ $keys[ $from_key ] ]['sales'], $methods[ $keys[ $from_key ] ]['corrections'] ) );
		$this->assertSame( array( '0.0000', '12.0000' ), array( $methods[ $keys[ $to_key ] ]['sales'], $methods[ $keys[ $to_key ] ]['corrections'] ) );
		$this->assertSame( $cash_corrections, $methods['cash']['corrections'] );
		$this->assertSame( 'pos_card', $methods['pos_card']['method'] );
		$this->assertArrayNotHasKey( 'card', $methods );
		// The app's name when it sent the row; else the registered pos_card gateway's title.
		$card_name = $sent['pos_card']['name'] ?? Gateways::registered()['pos_card']->get_title();
		$this->assertNotSame( '', $card_name );
		$this->assertSame( $card_name, $methods['pos_card']['name'] );
		if ( isset( $sent['cash']['name'] ) ) {
			$this->assertSame( $sent['cash']['name'], $methods['cash']['name'] );
		}
		$this->assertArrayNotHasKey( 'corrections', $methods['pos_cheque'] );
	}

	/** A list-shaped payment_methods stays a list: the corrected tender the app did not send is appended. */
	public function test_closure_create_with_list_payment_methods_appends_corrected_tender(): void {
		// Arrange.
		$session = $this->closure_session();
		$this->corrected_sale( $session, 'pos_cash', 'pos_card' );
		$fields = $this->closure_fields( $session );
		$fields['breakdowns']['payment_methods'] = array(
			array(
				'method' => 'cash',
				'sales' => '0.0000',
				'refunds' => '0.0000',
			),
		);
		$store = new Closure_Store();

		// Act.
		$methods = $store->get( $store->create( $fields )['id'] )['breakdowns']['payment_methods'];

		// Assert.
		$this->assertSame( array( 0, 1 ), array_keys( $methods ) );
		$this->assertSame( array( 'cash', '12.0000', '-12.0000' ), array( $methods[0]['method'], $methods[0]['sales'], $methods[0]['corrections'] ) );
		$this->assertSame( array( 'pos_card', '0.0000', '12.0000' ), array( $methods[1]['method'], $methods[1]['sales'], $methods[1]['corrections'] ) );
	}

	/** A list that already holds the app's pos_card row has it stamped in place, never a second card row. */
	public function test_closure_create_with_list_payment_methods_stamps_the_app_card_row_in_place(): void {
		// Arrange.
		$session = $this->closure_session();
		$this->corrected_sale( $session, 'pos_cash', 'pos_card' );
		$fields = $this->closure_fields( $session );
		$fields['breakdowns']['payment_methods'] = array(
			array_combine( array( 'method', 'sales', 'refunds' ), array( 'cash', '0.0000', '0.0000' ) ),
			array_combine( array( 'method', 'name', 'sales', 'refunds' ), array( 'pos_card', 'Card (app)', '12.0000', '0.0000' ) ),
		);
		$store = new Closure_Store();

		// Act.
		$methods = $store->get( $store->create( $fields )['id'] )['breakdowns']['payment_methods'];

		// Assert.
		$this->assertSame( array( 0, 1 ), array_keys( $methods ) );
		$this->assertSame( array( 'pos_card', 'Card (app)', '0.0000', '12.0000' ), array( $methods[1]['method'], $methods[1]['name'], $methods[1]['sales'], $methods[1]['corrections'] ) );
		$this->assertSame( array( 'cash', '12.0000', '-12.0000' ), array( $methods[0]['method'], $methods[0]['sales'], $methods[0]['corrections'] ) );
	}

	/** A session without a correction stores the client's payment methods as sent, minus any client corrections. */
	public function test_closure_create_without_tender_correction_keeps_payment_methods_as_sent(): void {
		// Arrange.
		$session = $this->closure_session();
		$this->closure_ledger( $session );
		$fields = $this->closure_fields( $session );
		$sent = array(
			'cash' => array(
				'sales' => '50.0000',
				'refunds' => '10.0000',
			),
			'card' => array(
				'name' => 'Card',
				'sales' => '30.0000',
				'refunds' => '0.0000',
				'corrections' => '5.0000',
			),
		);
		$fields['breakdowns']['payment_methods'] = $sent;
		$store = new Closure_Store();

		// Act.
		$row = $store->get( $store->create( $fields )['id'] );

		// Assert.
		$this->assertArrayNotHasKey( 'corrections', $row['breakdowns']['payment_methods']['card'] );
		unset( $sent['card']['corrections'] );
		$this->assertSame( $sent, $row['breakdowns']['payment_methods'] );
	}

	/** A 50.00 POS sale on bacs in the session, never corrected.
	 *
	 * @param array $session Session row.
	 */
	private function uncorrected_bacs_sale( array $session ): void {
		$order = new \WC_Order();
		$order->set_created_via( 'woocommerce-pos' );
		$order->set_status( 'on-hold' );
		$order->set_total( '50' );
		$order->save();
		$row = array(
			'id' => wp_generate_uuid4(),
			'method_id' => 'bacs',
			'kind' => 'card',
			'capture_mode' => 'manual',
			'source' => 'app',
			'amount' => '50.00',
			'currency' => 'USD',
			'status' => 'captured',
			'session_id' => $session['id'],
		);
		Ledger_Seed::rows( $order, array( $row ), false );
	}

	/** A closer that sent no tender rows: the key absent, or an empty table. */
	public function no_client_tender_rows_provider(): array {
		return array(
			'no table' => array( false ),
			'empty table' => array( true ),
		);
	}

	/**
	 * A corrected session closed without client tender rows stores none, not a table of the corrected tenders alone.
	 *
	 * @dataProvider no_client_tender_rows_provider
	 *
	 * @param bool $send_empty Whether the client sends an empty payment_methods.
	 */
	public function test_closure_create_without_client_tender_rows_stores_no_partial_tender_table( bool $send_empty ): void {
		// Arrange.
		$session = $this->closure_session();
		$this->corrected_sale( $session, 'pos_cash', 'pos_card' );
		$this->uncorrected_bacs_sale( $session );
		$fields = $this->closure_fields( $session );
		if ( $send_empty ) {
			$fields['breakdowns']['payment_methods'] = array();
		}
		$store = new Closure_Store();

		// Act.
		$row = $store->get( $store->create( $fields )['id'] );
		$data = ( new Receipt_Data_Builder() )->build_closure_document( $row );

		// Assert.
		$expected = array(
			'cash' => '100.0000',
			'bacs' => '50.0000',
			'card' => '12.0000',
		);
		$this->assertSame( count( $expected ), count( $row['expected'] ) );
		foreach ( $expected as $tender => $amount ) {
			$this->assertSame( $amount, $row['expected'][ $tender ] ?? null, $tender );
		}
		$this->assertSame( array(), $row['breakdowns']['payment_methods'] ?? array() );
		$this->assertFalse( $data['closure']['has_payment_methods'] );
		$this->assertFalse( $data['closure']['has_corrections_line'] );
	}

	/** A store-switch carry of a corrected session stores no tender rows, as the carry sent none. */
	public function test_carry_of_a_corrected_session_stores_no_partial_tender_table(): void {
		// Arrange.
		$source = $this->closure_session( null, 'open' );
		$this->corrected_sale( $source, 'pos_cash', 'pos_card' );
		$this->uncorrected_bacs_sale( $source );
		$this->use_multi_register_repository();
		$target = $this->create_register( array( 'store_id' => 789 ) );
		$this->closure_registers[] = $target['id'];
		$ids = array(
			'closure_id' => wp_generate_uuid4(),
			'session_id' => wp_generate_uuid4(),
		);

		// Act.
		$result = ( new Session_Carry() )->carry( $source, $target, $ids, '2026-09-11 12:00:00' );

		// Assert.
		$this->assertNotWPError( $result );
		$closure = $result['closure'];
		$data = ( new Receipt_Data_Builder() )->build_closure_document( $closure );
		$this->assertSame( 'store_switch', $closure['reason'] );
		$this->assertSame( '50.0000', $closure['expected']['bacs'] );
		$this->assertSame( array(), $closure['breakdowns']['payment_methods'] ?? array() );
		$this->assertFalse( $data['closure']['has_payment_methods'] );
		$this->assertFalse( $data['closure']['has_corrections_line'] );
	}

	/** Each tender's printed lines add up to its expected figure, live and stored. */
	public function test_closure_document_with_tender_correction_adds_up_to_expected(): void {
		// Arrange.
		$session = $this->closure_session();
		$this->corrected_sale( $session, 'pos_card', 'pos_cash' );
		$fields = $this->closure_fields( $session );
		$fields['breakdowns']['opening_float'] = array(
			'expected' => '100.0000',
			'counted' => '100.0000',
			'variance' => '0.0000',
		);
		// The app's net form: the corrected sale shows under cash only.
		$fields['breakdowns']['payment_methods'] = array(
			'cash' => array(
				'sales' => '12.0000',
				'refunds' => '0.0000',
			),
		);
		$store = new Closure_Store();
		$builder = new Receipt_Data_Builder();

		// Act.
		$documents = array(
			'xreport' => $builder->build_closure_document( $session, true ),
			'closure' => $builder->build_closure_document( $store->get( $store->create( $fields )['id'] ) ),
		);

		// Assert.
		foreach ( $documents as $label => $data ) {
			$methods = $this->methods( $data );
			$cash = array( $data['closure']['breakdowns']['opening_float']['counted'], $methods['cash']['sales'], '-' . $methods['cash']['refunds'], $methods['cash']['corrections'] );
			foreach ( $data['closure']['breakdowns']['movements'] as $movement ) {
				if ( empty( $movement['voided_by'] ) && in_array( $movement['type'], array( 'paid_in', 'paid_out' ), true ) ) {
					$cash[] = ( 'paid_out' === $movement['type'] ? '-' : '' ) . $movement['amount'];
				}
			}
			$this->assertSame( '112.0000', $data['closure']['expected']['cash'], $label );
			$this->assertSame( $data['closure']['expected']['cash'], Closure_Store::sum( $cash ), $label );
			$this->assertSame( $data['closure']['expected']['card'], Closure_Store::sum( array( $methods['card']['sales'], '-' . $methods['card']['refunds'], $methods['card']['corrections'] ) ), $label );
			$this->assertTrue( $methods['cash']['has_corrections'], $label );
			$this->assertTrue( $methods['card']['has_corrections'], $label );
			$this->assertTrue( $data['closure']['has_corrections_line'], $label );
		}
	}

	/** The gallery and legacy closures print a Corrections line only under a corrected tender. */
	public function test_closure_templates_print_corrections_line_only_for_corrected_tenders(): void {
		// Arrange.
		$store = new Closure_Store();
		$builder = new Receipt_Data_Builder();
		$corrected = $this->closure_session();
		$this->corrected_sale( $corrected, 'pos_cash', 'pos_card' );
		$corrected_fields = $this->closure_fields( $corrected );
		// The app's net form: the corrected sale shows under card only. A closure sent no rows stores none.
		$corrected_fields['breakdowns']['payment_methods'] = array(
			'cash' => array(
				'sales' => '0.0000',
				'refunds' => '0.0000',
			),
		);
		$plain = $this->closure_session();
		$this->closure_ledger( $plain );
		$plain_fields = $this->closure_fields( $plain );
		$plain_fields['breakdowns']['payment_methods'] = array(
			'cash' => array(
				'sales' => '50.0000',
				'refunds' => '10.0000',
			),
			'card' => array(
				'sales' => '30.0000',
				'refunds' => '0.0000',
			),
		);

		// Act.
		$data = $builder->build_closure_document( $store->get( $store->create( $corrected_fields )['id'] ) );
		// The X-report's rows carry corrections '0.0000', which must print no line.
		$plain_xreport = $builder->build_closure_document( $plain, true );
		$plain_data = $builder->build_closure_document( $store->get( $store->create( $plain_fields )['id'] ) );

		// Assert.
		$display = $this->methods( $data )['cash']['corrections_display'];
		$this->assertStringContainsString( '12', $display );
		$this->assertStringContainsString( '-', $display );
		$this->assertSame( '0.0000', $this->methods( $plain_xreport )['cash']['corrections'] );
		$this->assertFalse( $plain_xreport['closure']['has_corrections_line'] );
		$this->assertFalse( $plain_data['closure']['has_corrections_line'] );
		$this->assertStringContainsString( 'Corrections', $this->html( $data ) );
		$this->assertStringContainsString( '-12.0000', $this->html( $data ) );
		foreach ( array( $this->html( $plain_xreport ), $this->html( $plain_data ) ) as $html ) {
			$this->assertStringNotContainsString( 'Corrections', $html );
			$this->assertStringNotContainsString( '-12.0000', $html );
		}
		foreach ( array( 'closure-default.html', 'closure-detailed.html', 'thermal-closure-80mm.xml', 'thermal-closure-58mm.xml', 'thermal-closure-80mm-rtl.xml' ) as $file ) {
			$this->assertStringContainsString( 'Corrections', $this->gallery_html( $data, $file ), $file );
			$this->assertStringContainsString( esc_html( $display ), $this->gallery_html( $data, $file ), $file );
			foreach ( array( $this->gallery_html( $plain_xreport, $file ), $this->gallery_html( $plain_data, $file ) ) as $html ) {
				$this->assertStringNotContainsString( 'Corrections', $html, $file );
				$this->assertStringNotContainsString( esc_html( $display ), $html, $file );
			}
		}
	}
}
