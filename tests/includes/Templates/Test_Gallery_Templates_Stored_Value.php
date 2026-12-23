<?php
/**
 * Tests that gallery templates keep stored value out of the "Discount" figure.
 *
 * Pro (R3) adds `totals.stored_value` when a receipt carries a gift card or
 * store credit row; its `discount_total*` is the Discount figure without the
 * stored value. Free only reads the key; no test here adds a
 * `wcpos_receipt_data` filter, so every render is the Pro-absent path.
 *
 * @package WCPOS\WooCommercePOS\Tests\Templates
 */

namespace WCPOS\WooCommercePOS\Tests\Templates;

use Automattic\WooCommerce\RestApi\UnitTests\Helpers\OrderHelper;
use WCPOS\WooCommercePOS\Services\Receipt_Data_Builder;
use WCPOS\WooCommercePOS\Templates\Renderers\Logicless_Renderer;
use WCPOS\WooCommercePOS\Templates\Thermal\Thermal_Renderer;
use WC_REST_Unit_Test_Case;

/**
 * Gallery templates with and without `totals.stored_value`.
 *
 * @internal
 *
 * @coversNothing
 */
class Test_Gallery_Templates_Stored_Value extends WC_REST_Unit_Test_Case {
	/**
	 * Template => git blob of that template at 95a9592b, before the stored-value blocks.
	 */
	private const TEMPLATES = array(
		'detailed-receipt.html'     => '5a7b540290a8d2ee383e67d5ddb896627830c1a1',
		'quote.html'                => 'c082f94a5bfdcacf51add3fc213d7abdc3cb4f78',
		'thermal-detailed-58mm.xml' => '82d9df54eb81863c08c3a93d07becfea13bb182f',
		'thermal-detailed-80mm.xml' => '64e92a61fc9340d1fb37d6b15d3751d637f04867',
	);

	private const GIFT_CARD = 'Gift card ••••H3TB';

	/**
	 * Template => the variant its Discount row prints, as a position in array( basis, incl, excl ).
	 */
	private const VARIANTS = array(
		'detailed-receipt.html'     => 1,
		'quote.html'                => 0,
		'thermal-detailed-58mm.xml' => 2,
		'thermal-detailed-80mm.xml' => 2,
	);

	/**
	 * Without `totals.stored_value` (Pro absent) each template renders exactly as it did at 95a9592b.
	 */
	public function test_receipt_without_stored_value_renders_byte_identical_to_previous_template(): void {
		foreach ( array( 5, 0 ) as $discount ) {
			$order = $this->create_order( $discount );
			$data  = ( new Receipt_Data_Builder() )->build( $order, 'live' );
			$this->assertArrayNotHasKey( 'stored_value', $data['totals'] );

			foreach ( self::TEMPLATES as $filename => $blob ) {
				$current  = $this->template( $filename );
				$previous = $this->without_stored_value_blocks( $current );
				// Proves $previous is byte-for-byte the template at 95a9592b. A later edit to the
				// template elsewhere changes this blob: re-pin it after checking the blocks below.
				$this->assertSame( $blob, sha1( 'blob ' . \strlen( $previous ) . "\0" . $previous ), $filename );
				$output = $this->render( $filename, $current, $order, $data );
				$this->assertSame( $this->render( $filename, $previous, $order, $data ), $output, "$filename discount $discount" );
				$this->assertSame( $discount ? array( '$5.00' ) : array(), $this->discount_figures( $filename, $output ), $filename );
			}
		}
	}

	/**
	 * Net 5/6/7 (basis/incl/excl) plus a gift card prints the template's own net variant and the gift card row.
	 */
	public function test_stored_value_receipt_prints_net_discount_and_gift_card_row(): void {
		$order = $this->create_order( 5 );
		$net   = array( 5, 6, 7 );
		$data  = $this->with_stored_value( ( new Receipt_Data_Builder() )->build( $order, 'live' ), array( 30, 31, 32 ), $net );

		foreach ( self::VARIANTS as $filename => $variant ) {
			$output = $this->render( $filename, $this->template( $filename ), $order, $data );
			$this->assertSame( array( '$' . $net[ $variant ] . '.00' ), $this->discount_figures( $filename, $output ), $filename );
			foreach ( array( '$35.00', '$37.00', '$39.00' ) as $aggregate ) {
				$this->assertStringNotContainsString( $aggregate, $output, $filename );
			}
			$this->assertStringContainsString( self::GIFT_CARD, $output, $filename );
		}
	}

	/**
	 * A gift card alone (net discount 0) prints no Discount line.
	 */
	public function test_stored_value_receipt_with_net_zero_discount_prints_no_discount_line(): void {
		$order = $this->create_order( 0 );
		$data  = $this->with_stored_value( ( new Receipt_Data_Builder() )->build( $order, 'live' ), array( 30, 31, 32 ), array( 0, 0, 0 ) );

		foreach ( array_keys( self::TEMPLATES ) as $filename ) {
			$output = $this->render( $filename, $this->template( $filename ), $order, $data );
			$this->assertSame( array(), $this->discount_figures( $filename, $output ), $filename );
			$this->assertStringContainsString( self::GIFT_CARD, $output, $filename );
		}
	}

	/**
	 * Add a gift card row and the Pro R3 `totals.stored_value` block.
	 *
	 * On each side the aggregate Discount figure is stored + net; the net figure excludes stored value.
	 *
	 * @param array $data   Receipt data from the builder.
	 * @param int[] $stored Stored value as array( basis, incl, excl ).
	 * @param int[] $net    Discount figure without stored value as array( basis, incl, excl ).
	 *
	 * @return array
	 */
	private function with_stored_value( array $data, array $stored, array $net ): array {
		list( $stored_basis, $stored_incl, $stored_excl ) = $stored;
		list( $net_basis, $net_incl, $net_excl )          = $net;

		$data['discounts'][] = array(
			'label'         => self::GIFT_CARD,
			'cashier_label' => self::GIFT_CARD,
			'code'          => 'H3TB',
			'stored_value'  => true,
			'total'         => $stored_basis,
			'total_incl'    => $stored_incl,
			'total_excl'    => $stored_excl,
		);
		$data['totals']      = array_merge(
			$data['totals'],
			array(
				'discount_total'      => $stored_basis + $net_basis,
				'discount_total_incl' => $stored_incl + $net_incl,
				'discount_total_excl' => $stored_excl + $net_excl,
				'stored_value'        => array(
					'total'               => $stored_basis,
					'total_incl'          => $stored_incl,
					'total_excl'          => $stored_excl,
					'discount_total'      => $net_basis,
					'discount_total_incl' => $net_incl,
					'discount_total_excl' => $net_excl,
				),
			)
		);

		return $data;
	}

	/**
	 * Figures printed on the aggregate Discount row, not on per-discount rows. A row with no figure is captured as ''.
	 *
	 * @param string $filename Gallery template filename.
	 * @param string $output   Rendered output.
	 *
	 * @return string[]
	 */
	private function discount_figures( string $filename, string $output ): array {
		$pattern = 'xml' === pathinfo( $filename, PATHINFO_EXTENSION )
			? '/^Discount +-(\S*)$/mu'
			: '/>Discount<\/span><span[^>]*>-([^<]*)</u';
		preg_match_all( $pattern, $output, $matches );

		return $matches[1];
	}

	/**
	 * Strip the stored-value lines this change added, leaving the 95a9592b template.
	 *
	 * @param string $content Current template content.
	 *
	 * @return string
	 */
	private function without_stored_value_blocks( string $content ): string {
		$content = preg_replace( '/^[ \t]*\{\{#totals\.stored_value\.(\w+)\}\}.*?\{\{\/totals\.stored_value\.\1\}\}[ \t]*\n/msu', '', $content );

		return preg_replace( '/^[ \t]*\{\{[\^\/]totals\.stored_value\}\}[ \t]*\n/mu', '', $content );
	}

	/**
	 * Create an order, with a fixed-amount coupon line when $discount is non-zero.
	 *
	 * @param int $discount Order discount total.
	 *
	 * @return \WC_Order
	 */
	private function create_order( int $discount ): \WC_Order {
		$order = OrderHelper::create_order();
		if ( $discount > 0 ) {
			$item = new \WC_Order_Item_Coupon();
			$item->set_code( 'staff' );
			$item->set_discount( $discount );
			$order->add_item( $item );
			$order->set_discount_total( $discount );
		}
		$order->save();

		return $order;
	}

	/**
	 * Read a gallery template from disk.
	 *
	 * @param string $filename Gallery template filename.
	 *
	 * @return string
	 */
	private function template( string $filename ): string {
		return (string) file_get_contents( \WCPOS\WooCommercePOS\PLUGIN_PATH . 'templates/gallery/' . $filename );
	}

	/**
	 * Render HTML through Logicless_Renderer and XML through Thermal_Renderer's text emitter.
	 *
	 * @param string    $filename Gallery template filename.
	 * @param string    $content  Template content.
	 * @param \WC_Order $order    Order object.
	 * @param array     $data     Receipt data.
	 *
	 * @return string
	 */
	private function render( string $filename, string $content, \WC_Order $order, array $data ): string {
		if ( 'xml' === pathinfo( $filename, PATHINFO_EXTENSION ) ) {
			return ( new Thermal_Renderer() )->render_with_control( array( 'content' => $content ), $order, 'text', array(), $data )['body'];
		}

		ob_start();
		( new Logicless_Renderer() )->render( array( 'content' => $content ), $order, $data );

		return (string) ob_get_clean();
	}
}
