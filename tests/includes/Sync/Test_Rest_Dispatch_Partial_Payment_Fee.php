<?php
/**
 * Recalculation of WCPOS 1.x Cash partial payments through v2 push and WP Admin.
 *
 * @package WCPOS\WooCommercePOS\Tests\Sync
 */

namespace WCPOS\WooCommercePOS\Tests\Sync;

use Automattic\WooCommerce\Internal\Orders\TaxesController;
use Automattic\WooCommerce\RestApi\UnitTests\Helpers\ProductHelper;
use WC_Order_Item_Fee;
use WC_Tax;
use WCPOS\WooCommercePOS\Sync\Api;
use WCPOS\WooCommercePOS\Sync\Meta_Normalizer;
use WCPOS\WooCommercePOS\Sync\Order_Serializer;
use WP_REST_Request;

/**
 * Distinguish a saved partial cash payment from an ordinary negative fee.
 *
 * @covers \WCPOS\WooCommercePOS\Orders::fee_after_calculate_taxes
 */
class Test_Rest_Dispatch_Partial_Payment_Fee extends Sync_REST_Store_Test_Case {
	private const RECORD_UUID = '91f1a7c0-7c0e-4f17-9cc9-0f2ee4052001';

	/**
	 * Mutation sequence for the push envelope.
	 *
	 * @var int
	 */
	private $mutation_sequence = 0;

	/** Set up the POS request and base tax location. */
	public function setUp(): void {
		parent::setUp();
		wp_set_current_user( $this->factory->user->create( array( 'role' => 'administrator' ) ) );
		$_SERVER['HTTP_X_WCPOS'] = '1';
		update_option( 'woocommerce_calc_taxes', 'yes' );
		update_option( 'woocommerce_default_country', 'ES' );
		update_option( 'woocommerce_tax_based_on', 'base' );
	}

	/** Restore the request and tax settings. */
	public function tearDown(): void {
		unset( $_SERVER['HTTP_X_WCPOS'] );
		update_option( 'woocommerce_calc_taxes', 'no' );
		update_option( 'woocommerce_prices_include_tax', 'no' );
		update_option( 'woocommerce_tax_based_on', 'shipping' );
		parent::tearDown();
	}

	/**
	 * Configure the store's price basis and standard Spanish tax rate.
	 *
	 * @param string $prices_include_tax Whether catalog prices include tax.
	 * @param string $rate               VAT percentage.
	 */
	private function configure_store( string $prices_include_tax, string $rate ): void {
		update_option( 'woocommerce_prices_include_tax', $prices_include_tax );
		WC_Tax::_insert_tax_rate(
			array(
				'tax_rate_country'  => 'ES',
				'tax_rate'          => $rate,
				'tax_rate_name'     => 'IVA',
				'tax_rate_priority' => 1,
				'tax_rate_order'    => 0,
				'tax_rate_class'    => '',
			)
		);
	}

	/**
	 * Save each tender as the 1.x Cash gateway did, without recalculating taxes.
	 *
	 * @param string $price            Catalog price of the product.
	 * @param array  $tendered_amounts Successive partial payments.
	 * @return \WC_Order
	 */
	private function create_v1_partial_order( string $price, array $tendered_amounts ): \WC_Order {
		$product = ProductHelper::create_simple_product(
			array(
				'regular_price' => $price,
				'price'         => $price,
			)
		);
		$order   = wc_create_order();
		$order->add_product( $product, 1 );
		$order->set_billing_country( 'ES' );
		$order->set_created_via( 'woocommerce-pos' );
		$order->update_meta_data( '_woocommerce_pos_uuid', self::RECORD_UUID );
		$order->calculate_totals( true );
		$order->save();

		foreach ( $tendered_amounts as $tendered ) {
			$fee = new WC_Order_Item_Fee();
			$fee->set_props(
				array(
					'name'      => 'Partial Payment',
					'tax_class' => 0,
					'amount'    => '-' . $tendered,
					'total'     => '-' . $tendered,
					'total_tax' => 0,
				)
			);
			$fee->add_meta_data( 'date_paid_gmt', gmdate( 'Y-m-d\TH:i:s' ), true );
			$fee->set_order_id( $order->get_id() );
			$fee->save();
			$order->add_item( $fee );
			$order->set_total( wc_format_decimal( floatval( $order->get_total() ) - floatval( $tendered ) ) );
			$order->update_status( 'wc-pos-partial' );
		}

		return wc_get_order( $order->get_id() );
	}

	/**
	 * Dispatch a mutation through the registered v2 route.
	 *
	 * @param string      $operation     Mutation operation.
	 * @param array       $payload       Order document.
	 * @param string|null $base_revision Current revision for updates.
	 * @return \WP_REST_Response
	 */
	private function push_envelope( string $operation, array $payload, $base_revision = null ) {
		$envelope = array(
			'mutationId'   => sprintf( '91f1a7c0-7c0e-4f17-9cc9-%012d', ++$this->mutation_sequence ),
			'operation'    => $operation,
			'collection'   => 'orders',
			'recordId'     => self::RECORD_UUID,
			'baseRevision' => $base_revision,
			'payload'      => $payload,
		);
		$request  = $this->wp_rest_post_request( '/' . Api::ROUTE_NAMESPACE . '/push/orders' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( (string) wp_json_encode( $envelope ) );

		return $this->server->dispatch( $request );
	}

	/**
	 * Read the normalized document used to calculate the push revision.
	 *
	 * @param int $order_id Saved order ID.
	 * @return array
	 */
	private function order_document( int $order_id ): array {
		$request = new WP_REST_Request( 'GET', '/wc/v3/orders/' . $order_id );
		$request->set_param( 'dp', '6' );
		$response = rest_do_request( $request );
		$data     = Meta_Normalizer::normalize( $response->get_data() );

		return Order_Serializer::add_pos_links( $data, wc_get_order( $order_id ) );
	}

	/**
	 * Compute the current revision before pushing an update.
	 *
	 * @param int $order_id Saved order ID.
	 * @return string
	 */
	private function order_revision( int $order_id ): string {
		return Order_Serializer::canonical_revision( $this->order_document( $order_id ) );
	}

	/**
	 * Push the reopened order back to the server.
	 *
	 * @param int $order_id Saved order ID.
	 * @return \WP_REST_Response
	 */
	private function push_reopened( int $order_id ) {
		$payload           = $this->order_document( $order_id );
		$payload['status'] = 'pending';
		$response          = $this->push_envelope( 'update', $payload, $this->order_revision( $order_id ) );
		$this->assertSame( 200, $response->get_status() );

		return $response;
	}

	/**
	 * Check each partial payment's persisted tax amount, allocation and status.
	 *
	 * @param \WC_Order $order Reloaded partial order.
	 */
	private function assert_partial_fees_untaxed( \WC_Order $order ): void {
		foreach ( $order->get_items( 'fee' ) as $fee ) {
			$this->assertNotSame( '', (string) $fee->get_meta( 'date_paid_gmt', true ) );
			$this->assertSame( '0.00', wc_format_decimal( $fee->get_total_tax(), 2 ) );
			foreach ( $fee->get_taxes()['total'] as $rate_tax ) {
				$this->assertSame( 0.0, (float) $rate_tax );
			}
			$this->assertSame( 'none', $fee->get_tax_status() );
		}
	}

	/**
	 * Stores, payments and expected saved totals.
	 *
	 * @return array
	 */
	public static function partial_fee_stores(): array {
		return array(
			'inclusive 21'   => array( 'yes', '21.0000', '39.60', '20.00', '19.60', '6.87' ),
			'exclusive 21'   => array( 'no', '21.0000', '20.00', '10.00', '14.20', '4.20' ),
			'inclusive zero' => array( 'yes', '0.0000', '20.00', '10.00', '10.00', '0.00' ),
			'exclusive zero' => array( 'no', '0.0000', '20.00', '10.00', '10.00', '0.00' ),
		);
	}

	/**
	 * Reopening does not tax the saved payment or change the balance due.
	 *
	 * @dataProvider partial_fee_stores
	 * @param string $include  Whether prices include tax.
	 * @param string $rate     VAT percentage.
	 * @param string $price    Catalog price.
	 * @param string $tendered Partial payment.
	 * @param string $total    Remaining balance.
	 * @param string $tax      Original order tax.
	 */
	public function test_v1_partial_payment_fee_keeps_saved_totals_through_v2_push( string $include, string $rate, string $price, string $tendered, string $total, string $tax ): void {
		// Arrange.
		$this->configure_store( $include, $rate );
		$order = $this->create_v1_partial_order( $price, array( $tendered ) );
		$this->assertSame( $total, wc_format_decimal( $order->get_total(), 2 ) );
		$this->assertSame( $tax, wc_format_decimal( $order->get_total_tax(), 2 ) );

		// Act.
		$this->push_reopened( $order->get_id() );

		// Assert.
		$order = wc_get_order( $order->get_id() );
		$this->assertSame( $total, wc_format_decimal( $order->get_total(), 2 ) );
		$this->assertSame( $tax, wc_format_decimal( $order->get_total_tax(), 2 ) );
		$fees = array_values( $order->get_items( 'fee' ) );
		$this->assertCount( 1, $fees );
		$this->assertSame( '-' . $tendered, wc_format_decimal( $fees[0]->get_total(), 2 ) );
		$this->assert_partial_fees_untaxed( $order );
	}

	/** WP Admin recalculates without a POS request marker. */
	public function test_v1_partial_payment_fee_keeps_saved_totals_through_admin_recalculate(): void {
		// Arrange.
		$this->configure_store( 'yes', '21.0000' );
		$order = $this->create_v1_partial_order( '39.60', array( '20.00' ) );
		unset( $_SERVER['HTTP_X_WCPOS'] );

		// Act.
		wc_get_container()->get( TaxesController::class )->calc_line_taxes(
			array(
				'order_id' => $order->get_id(),
				'country'  => 'ES',
				'state'    => '',
				'postcode' => '',
				'city'     => '',
				'items'    => '',
			)
		);

		// Assert.
		$order = wc_get_order( $order->get_id() );
		$this->assertSame( '19.60', wc_format_decimal( $order->get_total(), 2 ) );
		$this->assertSame( '6.87', wc_format_decimal( $order->get_total_tax(), 2 ) );
		$this->assert_partial_fees_untaxed( $order );
	}

	/** Each tender on the same order remains untaxed. */
	public function test_two_v1_partial_payment_fees_keep_saved_totals_through_v2_push(): void {
		// Arrange.
		$this->configure_store( 'yes', '21.0000' );
		$order = $this->create_v1_partial_order( '39.60', array( '20.00', '10.00' ) );
		$this->assertSame( '9.60', wc_format_decimal( $order->get_total(), 2 ) );
		$this->assertSame( '6.87', wc_format_decimal( $order->get_total_tax(), 2 ) );

		// Act.
		$this->push_reopened( $order->get_id() );

		// Assert.
		$order = wc_get_order( $order->get_id() );
		$this->assertSame( '9.60', wc_format_decimal( $order->get_total(), 2 ) );
		$this->assertSame( '6.87', wc_format_decimal( $order->get_total_tax(), 2 ) );
		$this->assertCount( 2, $order->get_items( 'fee' ) );
		$this->assert_partial_fees_untaxed( $order );
	}

	/** An ordinary taxable discount still reduces order tax. */
	public function test_negative_taxable_fee_without_date_paid_meta_is_still_taxed(): void {
		// Arrange.
		$this->configure_store( 'no', '21.0000' );
		$order = $this->create_v1_partial_order( '20.00', array() );
		$fee   = new WC_Order_Item_Fee();
		$fee->set_props(
			array(
				'name'       => 'Discount',
				'tax_status' => 'taxable',
				'tax_class'  => '',
				'total'      => '-5.00',
			)
		);
		$order->add_item( $fee );
		$order->save();

		// Act.
		$order->calculate_totals( true );
		$order->save();

		// Assert.
		$order = wc_get_order( $order->get_id() );
		$fee   = $order->get_item( $fee->get_id() );
		$this->assertSame( '-1.05', wc_format_decimal( $fee->get_total_tax(), 2 ) );
		$this->assertSame( 'taxable', $fee->get_tax_status() );
		$this->assertSame( '3.15', wc_format_decimal( $order->get_total_tax(), 2 ) );
		$this->assertSame( '18.15', wc_format_decimal( $order->get_total(), 2 ) );
	}

	/** A non-taxable discount still carries no tax. */
	public function test_negative_fee_with_tax_status_none_stays_untaxed(): void {
		// Arrange.
		$this->configure_store( 'no', '21.0000' );
		$order = $this->create_v1_partial_order( '20.00', array() );
		$fee   = new WC_Order_Item_Fee();
		$fee->set_props(
			array(
				'name'       => 'Discount',
				'tax_status' => 'none',
				'tax_class'  => '',
				'total'      => '-5.00',
			)
		);
		$order->add_item( $fee );
		$order->save();

		// Act.
		$order->calculate_totals( true );
		$order->save();

		// Assert.
		$order = wc_get_order( $order->get_id() );
		$fee   = $order->get_item( $fee->get_id() );
		$this->assertSame( '0.00', wc_format_decimal( $fee->get_total_tax(), 2 ) );
		$this->assertSame( 'none', $fee->get_tax_status() );
		$this->assertSame( '4.20', wc_format_decimal( $order->get_total_tax(), 2 ) );
		$this->assertSame( '19.20', wc_format_decimal( $order->get_total(), 2 ) );
	}
}
