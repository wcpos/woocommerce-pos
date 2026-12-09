<?php

namespace WCPOS\WooCommercePOS\Tests\Services;

// phpcs:disable Squiz.Commenting, Generic.Commenting -- Compact pin scenarios.

use WCPOS\WooCommercePOS\Services\Selling\Line_Port;
use WCPOS\WooCommercePOS\Services\Selling\Tax_State;
use WCPOS\WooCommercePOS\Tests\Sync\Sync_REST_Store_Test_Case;

/**
 * Selling_Guard's two-phase money judgement (#2986): Phase 1 judges tax and builds one Tax_State; Phase 2 judges the
 * money against the stored line or the app's own line maths (Line_Port).
 */
class Test_Selling_Guard_Two_Phase extends Sync_REST_Store_Test_Case {
	private const VECTORS = __DIR__ . '/../../fixtures/selling-guard/compute-line-item-vectors.json';

	public function test_port_matches_app_vectors(): void {
		// Arrange: the app's own computeLineItem outputs, grouped by rate set.
		$fixture = json_decode( (string) file_get_contents( self::VECTORS ), true );
		$this->assertGreaterThan( 400, count( $fixture['vectors'] ) );
		$sets = array();
		foreach ( $fixture['vectors'] as $vector ) {
			$sets[ $vector['rate_set'] ][] = $vector;
		}
		update_option( 'woocommerce_calc_taxes', 'yes' );
		$checked = 0;
		foreach ( $sets as $set => $vectors ) {
			$ids = array();
			foreach ( $vectors[0]['rates'] as $rate ) {
				$ids[] = \WC_Tax::_insert_tax_rate(
					array(
						'tax_rate_country'  => '',
						'tax_rate'          => $rate['rate'],
						'tax_rate_name'     => 'VAT ' . $rate['id'],
						'tax_rate_priority' => $rate['priority'],
						'tax_rate_compound' => $rate['compound'] ? 1 : 0,
						'tax_rate_shipping' => 1,
						'tax_rate_order'    => 0,
						'tax_rate_class'    => '',
					)
				);
			}
			foreach ( $vectors as $vector ) {
				$state = new Tax_State(
					array(
						'country'  => 'US',
						'state'    => '',
						'postcode' => '',
						'city'     => '',
					),
					'base',
					$vector['exempt'],
					$vector['incl'],
					$vector['dp']
				);

				// Act.
				$money = Line_Port::money( $state, $vector['price'], $vector['quantity'], '', $vector['tax_status'] );

				// Assert.
				$label = $set . ' ' . wp_json_encode( array_diff_key( $vector, array_flip( array( 'rates', 'subtotal', 'total' ) ) ) );
				$this->assertSame( wc_format_decimal( $vector['subtotal'], false, true ), wc_format_decimal( $money, false, true ), 'subtotal ' . $label );
				$this->assertSame( wc_format_decimal( $vector['total'], false, true ), wc_format_decimal( $money, false, true ), 'total ' . $label );
				++$checked;
			}
			array_map( array( \WC_Tax::class, '_delete_tax_rate' ), $ids );
		}
		$this->assertSame( count( $fixture['vectors'] ), $checked );
	}
}
