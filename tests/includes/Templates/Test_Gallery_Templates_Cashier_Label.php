<?php
/**
 * Tests for gallery templates with and without a cashier discount label.
 *
 * @package WCPOS\WooCommercePOS\Tests\Templates
 */

namespace WCPOS\WooCommercePOS\Tests\Templates;

use Automattic\WooCommerce\RestApi\UnitTests\Helpers\OrderHelper;
use Mustache\Engine as Mustache_Engine;
use WCPOS\WooCommercePOS\Services\Receipt_Data_Builder;
use WCPOS\WooCommercePOS\Services\Receipt_Money_Formatter;
use WCPOS\WooCommercePOS\Templates\Renderers\Logicless_Renderer;
use WC_REST_Unit_Test_Case;

/**
 * @internal
 *
 * @coversNothing
 */
class Test_Gallery_Templates_Cashier_Label extends WC_REST_Unit_Test_Case {
	private const TEMPLATES = array(
		'standard-receipt.html',
		'standard-receipt-rtl.html',
		'detailed-receipt.html',
		'minimal-receipt.html',
		'quote.html',
		'invoice.html',
		'thermal-simple-58mm.xml',
		'thermal-simple-80mm.xml',
		'thermal-simple-80mm-rtl.xml',
		'thermal-detailed-58mm.xml',
		'thermal-detailed-80mm.xml',
		'receipt.php',
	);

	public function test_labelled_quick_discount_prints_label_alone_in_every_receipt_template(): void {
		$order        = $this->create_discount_order( array( 'label' => 'Staff discount' ) );
		$receipt_data = ( new Receipt_Data_Builder() )->build( $order, 'live' );

		foreach ( self::TEMPLATES as $filename ) {
			$output = 'receipt.php' === $filename ? $this->render_legacy( $order, $receipt_data ) : $this->render_gallery_template( $filename, $order, $receipt_data );
			$this->assertStringContainsString( 'Staff discount (10%)', $output, $filename );
			$this->assertStringNotContainsString( 'pos-discount', $output, $filename );
			$this->assertDoesNotMatchRegularExpression( '/Discount\s*(·|&middot;|&#183;|:)\s*Staff discount/u', $output, $filename );
		}
	}

	public function test_unlabelled_discount_row_keeps_prefix_in_every_receipt_template(): void {
		$order        = $this->create_discount_order( array() );
		$receipt_data = ( new Receipt_Data_Builder() )->build( $order, 'live' );

		foreach ( self::TEMPLATES as $filename ) {
			$output = 'receipt.php' === $filename ? $this->render_legacy( $order, $receipt_data ) : $this->render_gallery_template( $filename, $order, $receipt_data );
			if ( 'invoice.html' === $filename ) {
				$this->assertStringContainsString( 'Discount (pos-discount)', $output, $filename );
			} else {
				$this->assertMatchesRegularExpression( '/Discount(<\/strong>)?\s*(·|&middot;|&#183;|:)\s*Discount \(10%\)/u', $output, $filename );
			}
			if ( in_array( $filename, array( 'detailed-receipt.html', 'quote.html', 'thermal-detailed-58mm.xml', 'thermal-detailed-80mm.xml', 'receipt.php' ), true ) ) {
				$this->assertStringContainsString( 'pos-discount', $output, $filename );
			}
		}
	}

	private function create_discount_order( array $label ): \WC_Order {
		$order = OrderHelper::create_order();
		$item  = new \WC_Order_Item_Coupon();
		$item->set_code( 'pos-discount' );
		$item->set_discount( 1 );
		$item->add_meta_data( '_wcpos_quick_discount', array( 'discount_type' => 'percent', 'amount' => '10' ) + $label );
		$order->add_item( $item );
		$order->save();
		return $order;
	}

	private function render_legacy( $order, array $receipt_data ): string {
		ob_start();
		include \WCPOS\WooCommercePOS\PLUGIN_PATH . 'templates/receipt.php';
		return (string) ob_get_clean();
	}

	/**
	 * Render HTML through the logicless renderer and XML through raw Mustache.
	 *
	 * @param string    $filename     Gallery template filename.
	 * @param \WC_Order $order        Order object.
	 * @param array     $receipt_data Canonical receipt payload.
	 *
	 * @return string
	 */
	private function render_gallery_template( string $filename, $order, array $receipt_data ): string {
		$path = \WCPOS\WooCommercePOS\PLUGIN_PATH . 'templates/gallery/' . $filename;
		$this->assertFileExists( $path );

		if ( 'xml' === pathinfo( $filename, PATHINFO_EXTENSION ) ) {
			// Keep empty barcodes visible: kses and thermal emitters would discard them.
			$data      = Receipt_Money_Formatter::format( $receipt_data, $receipt_data['order']['currency'] ?? 'USD' );
			$data['t'] = true;
			$flags     = ENT_QUOTES | ENT_SUBSTITUTE;
			$mustache  = new Mustache_Engine(
				array(
					'entity_flags' => $flags,
					'escape'       => function ( $value ) use ( $flags ) {
						return \is_array( $value ) ? '' : htmlspecialchars( (string) $value, $flags, 'UTF-8' );
					},
				)
			);

			return $mustache->render( file_get_contents( $path ), $data );
		}

		$renderer = new Logicless_Renderer();
		ob_start();
		$renderer->render( array( 'content' => file_get_contents( $path ) ), $order, $receipt_data );

		return (string) ob_get_clean();
	}
}

