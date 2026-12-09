<?php
/**
 * The shared order money oracle, run against the plugin's serializer.
 *
 * @package WCPOS\WooCommercePOS\Tests\Sync
 */

namespace WCPOS\WooCommercePOS\Tests\Sync;

use Automattic\WooCommerce\RestApi\UnitTests\Helpers\ProductHelper;
use WCPOS\WooCommercePOS\Sync\Order_Serializer;
use WCPOS\WooCommercePOS\Tests\Helpers\TaxHelper;
use WP_REST_Request;

/**
 * Builds the scenario of `write-contract/fixtures/order-money-oracle.json`, pushes the order
 * with no money on the wire (ADR 0040: WooCommerce computes it), and asserts the pull lane's
 * document carries the oracle's `server6dp` money. The app's comparator argues against the
 * same file, so a red here is a serializer defect or a scenario mismatch: never edit the
 * oracle to match.
 *
 * @covers \WCPOS\WooCommercePOS\Sync\Order_Serializer
 */
class Test_Order_Money_Oracle extends Sync_REST_Store_Test_Case {
	/**
	 * Store options the scenario sets, with their values before the test.
	 *
	 * @var array<string, mixed>
	 */
	private $previous_options = array();

	/**
	 * The decoded oracle.
	 *
	 * @var array
	 */
	private $oracle;

	/**
	 * Read the oracle and pin the store settings its scenario names.
	 */
	public function setUp(): void {
		$path         = __DIR__ . '/write-contract/fixtures/order-money-oracle.json';
		$this->oracle = json_decode( (string) file_get_contents( $path ), true, 512, JSON_THROW_ON_ERROR ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local fixture.
		$scenario     = $this->oracle['scenario'];

		// The oracle's rates are GB VAT; the store base location selects them.
		$options = array(
			'woocommerce_default_country'          => 'GB',
			'woocommerce_currency'                 => $scenario['currency'],
			'woocommerce_prices_include_tax'       => $scenario['pricesIncludeTax'] ? 'yes' : 'no',
			'woocommerce_price_num_decimals'       => $scenario['priceDecimals'],
			'woocommerce_tax_round_at_subtotal'    => $scenario['taxRoundAtSubtotal'] ? 'yes' : 'no',
			'woocommerce_calc_taxes'               => 'yes',
			'woocommerce_tax_based_on'             => 'base',
		);
		foreach ( $options as $name => $value ) {
			$this->previous_options[ $name ] = get_option( $name, null );
			update_option( $name, $value );
		}
		parent::setUp();
		$_SERVER['HTTP_X_WCPOS'] = '1';
	}

	/**
	 * Restore the store settings changed by the test, after the parent's rollback so the
	 * restore is not itself rolled back (the settings were written before the transaction).
	 */
	public function tearDown(): void {
		unset( $_SERVER['HTTP_X_WCPOS'] );
		parent::tearDown();
		foreach ( $this->previous_options as $name => $value ) {
			if ( null === $value ) {
				delete_option( $name );
			} else {
				update_option( $name, $value );
			}
		}
	}

	/**
	 * The pull lane serves the oracle's order with exactly the `server6dp` money.
	 */
	public function test_pushed_oracle_order_serializes_to_server6dp_money(): void {
		// Arrange.
		$expected = $this->oracle['server6dp'];
		$line     = $this->oracle['scenario']['lines'][0];
		$rate_ids = array();
		foreach ( $this->oracle['scenario']['rates'] as $priority => $rate ) {
			$rate_ids[ $rate['id'] ] = TaxHelper::create_tax_rate(
				array(
					'country'  => 'GB',
					'rate'     => $rate['rate'],
					'name'     => $rate['label'],
					'priority' => $priority + 1,
					'compound' => $rate['compound'],
					'shipping' => true,
				)
			);
		}
		$product = ProductHelper::create_simple_product(
			array(
				'name'          => $expected['line_items'][0]['name'],
				'regular_price' => $line['price'],
				'price'         => $line['price'],
				'tax_status'    => 'taxable',
				'tax_class'     => '',
			)
		);
		$envelope = array(
			'mutationId'   => '10000000-0000-4000-8000-000000000701',
			'operation'    => 'create',
			'collection'   => 'orders',
			'recordId'     => '20000000-0000-4000-8000-000000000701',
			'baseRevision' => null,
			'payload'      => array(
				'line_items' => array(
					array(
						'product_id' => $product->get_id(),
						'quantity'   => $line['quantity'],
						'meta_data'  => $expected['line_items'][0]['meta_data'],
					),
				),
				'meta_data'  => array(
					array(
						'key'   => '_woocommerce_pos_uuid',
						'value' => '20000000-0000-4000-8000-000000000701',
					),
				),
			),
		);
		$request = $this->wp_rest_post_request( '/wcpos/v2/push/orders' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_header( 'Idempotency-Key', $envelope['mutationId'] );
		$request->set_body( (string) wp_json_encode( $envelope ) );

		// The oracle names rates by id; this database numbers them itself.
		foreach ( $expected['line_items'][0]['taxes'] as $i => $tax ) {
			$expected['line_items'][0]['taxes'][ $i ]['id'] = $rate_ids[ $tax['id'] ];
		}
		foreach ( $expected['tax_lines'] as $i => $tax_line ) {
			$expected['tax_lines'][ $i ]['rate_id'] = $rate_ids[ $tax_line['rate_id'] ];
		}
		// Status and identity meta are not money; the push carries an open status (ADR 0040).
		unset( $expected['status'], $expected['line_items'][0]['meta_data'] );

		// Act.
		$response = $this->server->dispatch( $request );
		$this->assertSame( 201, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$document = ( new Order_Serializer() )->serialize_order( (int) $response->get_data()['document']['id'], new WP_REST_Request() );

		// Assert.
		$this->assertSame( $expected, $this->project( $expected, $document ) );
	}

	/**
	 * The actual document cut to the expected keys, so the diff names each wrong or absent field.
	 * A list keeps every actual entry, so an extra line or tax line still fails.
	 *
	 * @param mixed $expected Expected shape.
	 * @param mixed $actual   Served value.
	 *
	 * @return mixed
	 */
	private function project( $expected, $actual ) {
		if ( ! is_array( $expected ) || ! is_array( $actual ) ) {
			return $actual;
		}
		if ( array_keys( $actual ) === range( 0, count( $actual ) - 1 ) ) {
			$out = array();
			foreach ( $actual as $i => $entry ) {
				$out[] = array_key_exists( $i, $expected ) ? $this->project( $expected[ $i ], $entry ) : $entry;
			}

			return $out;
		}
		$out = array();
		foreach ( $expected as $key => $value ) {
			$out[ $key ] = array_key_exists( $key, $actual ) ? $this->project( $value, $actual[ $key ] ) : '<absent>';
		}

		return $out;
	}
}
