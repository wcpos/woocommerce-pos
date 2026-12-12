<?php
/**
 * The app's ex-tax line money.
 *
 * @package WCPOS\WooCommercePOS\Services\Selling
 */

namespace WCPOS\WooCommercePOS\Services\Selling;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A line-for-line port of the subtotal and total the app's computeLineItem writes for a product line (wcpos/monorepo
 * 2eab27d5, packages/order-math/src/cart-line.ts L303-349 and L393-396; the line path has no discount input, so
 * total = subtotal), with internal/money/calculate-taxes.ts calcInclusiveTax and calculateTaxes and
 * internal/money/precision.ts roundHalfUp, addNumberPrecision and removeNumberPrecision. Pinned by
 * tests/fixtures/selling-guard/compute-line-item-vectors.json.
 */
final class Line_Port {
	/**
	 * The ex-tax money of $qty at unit $price, at the state's location for the line's tax class and status.
	 *
	 * @param Tax_State        $state  The sale's tax state.
	 * @param int|float|string $price  The unit price (pos_data price).
	 * @param int|float|string $qty    The quantity.
	 * @param string           $class  The line's effective tax class.
	 * @param string           $status The line's effective tax status.
	 */
	public static function money( Tax_State $state, $price, $qty, string $class, string $status ): string {
		$rates  = ! $state->exempt() && wc_tax_enabled() && 'taxable' === $status ? \WC_Tax::find_rates( array( 'tax_class' => $class ) + $state->location() ) : array();
		$dp     = $state->dp();
		$rp     = max( $dp + 2, 6 ); // getRoundingPrecision.
		$amount = (float) $price * (float) $qty; // cart-line.ts L311-312.
		// calculateTaxes (inclusive): the amount through addNumberPrecision / removeNumberPrecision, each rate rounded at dp + rp, the sum too.
		$taxes = $state->prices_include_tax() ? self::inclusive( self::round_half_up( $amount * 10 ** $dp, $rp - $dp ) / 10 ** $dp, $rates ) : array();
		$tax   = self::round_half_up( array_sum( array_map( static fn( $one ) => self::round_half_up( $one, $dp + $rp ), $taxes ) ), $dp + $rp );
		$result = self::round_half_up( $amount - $tax, $rp );
		// cart-line.ts L348-349, L395-396: String(roundHalfUp(…, rp)); a negative (return) line keeps its sign, a zero is '0'.
		return ( $result < 0 ? '-' : '' ) . self::shortest( abs( $result ) );
	}

	/**
	 * Calculate-taxes.ts calcInclusiveTax: compound rates backwards, then the regular rates on what is left.
	 *
	 * @param float $amount The tax-inclusive amount.
	 * @param array $rates  WC_Tax::find_rates() rates, in WooCommerce's priority order.
	 */
	private static function inclusive( float $amount, array $rates ): array {
		$taxes   = array();
		$rest    = $amount;
		$regular = array_map( static fn( $rate ) => (float) $rate['rate'] / 100, array_filter( $rates, static fn( $rate ) => 'yes' !== $rate['compound'] ) );
		foreach ( array_reverse( array_filter( $rates, static fn( $rate ) => 'yes' === $rate['compound'] ) ) as $rate ) {
			$taxes[] = $rest - $rest / ( 1 + (float) $rate['rate'] / 100 );
			$rest   -= end( $taxes );
		}
		foreach ( $regular as $rate ) {
			$taxes[] = $amount - ( $amount - $rate / ( 1 + array_sum( $regular ) ) * $rest );
		}
		return $taxes;
	}

	/**
	 * Precision.ts roundHalfUp: half up on the binary value, and up when the shortest decimal form ends in exactly 5.
	 *
	 * @param float $value     The value.
	 * @param int   $precision Decimals.
	 */
	public static function round_half_up( float $value, int $precision ): float {
		if ( 0.0 === $value || ! is_finite( $value ) ) {
			return $value;
		}
		$factor  = (float) 10 ** $precision;
		$shifted = abs( $value ) * $factor;
		$result  = floor( $shifted + 0.5 );
		$text    = self::shortest( abs( $value ) );
		$decimal = false === strpos( $text, '.' ) ? '' : substr( $text, strpos( $text, '.' ) + 1 );
		if ( $precision < strlen( $decimal ) && '5' === $decimal[ $precision ] && '' === trim( (string) substr( $decimal, $precision + 1 ), '0' ) ) {
			$result = floor( $shifted ) + 1;
		}
		return ( $value < 0 ? -1 : 1 ) * $result / $factor;
	}

	/**
	 * JavaScript's String(n) for a non-negative number, or toFixed(20) where it would use an exponent (precision.ts toDecimalString).
	 *
	 * @param float $abs A non-negative number.
	 */
	private static function shortest( float $abs ): string {
		if ( $abs < 1e-6 || $abs >= 1e21 ) {
			return 0.0 === $abs ? '0' : sprintf( '%.20F', $abs );
		}
		for ( $p = 0; $p < 17 && (float) sprintf( '%.' . $p . 'e', $abs ) !== $abs; $p++ ) {
			continue;
		}
		list( $mantissa, $exp ) = explode( 'e', sprintf( '%.' . $p . 'e', $abs ) );
		$digits                 = str_replace( '.', '', $mantissa );
		$point                  = (int) $exp + 1;
		if ( $point <= 0 ) {
			return '0.' . str_repeat( '0', -$point ) . $digits;
		}
		return $point >= strlen( $digits ) ? $digits . str_repeat( '0', $point - strlen( $digits ) ) : substr( $digits, 0, $point ) . '.' . substr( $digits, $point );
	}
}
